<?php

use App\Enum\AttendanceCorrectionType;
use App\Enum\AttendanceStatus;
use App\Enum\HolidayDuration;
use App\Enum\HolidayType;
use App\Enum\LeaveType;
use App\Enum\UserStatus;
use App\Models\AttendanceCorrectionRequest;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\OverTimeRequest;
use App\Models\User;
use App\Models\ZktecoAttendance;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

const PAYROLL_TOKEN = 'test-payroll-token';

/** Every range endpoint and its day limit. */
const PAYROLL_RANGE_LIMITS = [
    'api.payroll.holidays' => 400,
    'api.payroll.leaves' => 62,
    'api.payroll.overtime' => 62,
    'api.payroll.corrections' => 62,
    'api.payroll.punches' => 62,
];

/** Fields that must never leave the HR app through the payroll API. */
const PAYROLL_FORBIDDEN_FIELDS = [
    'sss', 'phic', 'hdmf_tin', 'birthday', 'phone', 'permanent_address', 'password',
    'access_token', 'personal_email', 'emergency_contact', 'government_documents',
    'remember_token', 'two_factor_secret', 'payslip_link', 'reason', 'remarks',
];

beforeEach(function () {
    config()->set('services.payroll.token', PAYROLL_TOKEN);
    Http::fake();
});

function payrollGet(string $route, array $query = [], ?string $token = PAYROLL_TOKEN)
{
    $headers = $token === null ? [] : ['X-Payroll-Token' => $token];

    return test()->getJson(route($route, $query), $headers);
}

function payrollLeave(User $user, string $start, string $end, AttendanceStatus $status = AttendanceStatus::APPROVED, array $extra = []): LeaveRequest
{
    return LeaveRequest::factory()->create([
        'user_id' => $user->id,
        'request_type' => LeaveType::VACATION,
        'status' => $status,
        'start_date' => $start,
        'end_date' => $end,
        ...$extra,
    ]);
}

function payrollOvertime(User $user, string $startsAt, float $hours, AttendanceStatus $status = AttendanceStatus::APPROVED): OverTimeRequest
{
    return OverTimeRequest::factory()->create([
        'user_id' => $user->id,
        'request_date' => $startsAt,
        'hours' => $hours,
        'status' => $status,
    ]);
}

function payrollPunch(int $bioId, string $scannedAt): ZktecoAttendance
{
    return ZktecoAttendance::create([
        'sn' => 'TEST-DEVICE',
        'bio_metric_id' => $bioId,
        'scanned_at' => $scannedAt,
    ]);
}

/**
 * A user with every sensitive field filled, to prove none of it is exposed.
 */
function payrollSensitiveUser(array $attributes = []): User
{
    return User::factory()->create([
        'sss' => 'SSS-SECRET-111',
        'phic' => 'PHIC-SECRET-222',
        'hdmf_tin' => 'HDMF-SECRET-333',
        'birthday' => '1990-01-02',
        'phone' => '+63-SECRET-PHONE',
        'permanent_address' => 'SECRET ADDRESS STREET',
        'access_token' => 'SECRET-ACCESS-TOKEN',
        'personal_email' => 'secret.personal@example.com',
        ...$attributes,
    ]);
}

// --- Token -----------------------------------------------------------------

it('refuses a request without the right token', function (string $route) {
    $query = ['start' => '2026-11-01', 'end' => '2026-11-30'];

    payrollGet($route, $query, token: null)->assertUnauthorized();
    payrollGet($route, $query, token: 'wrong')->assertUnauthorized();
    payrollGet($route, $query, token: PAYROLL_TOKEN)->assertOk();
})->with([
    'api.payroll.employees', 'api.payroll.holidays', 'api.payroll.leaves',
    'api.payroll.overtime', 'api.payroll.corrections', 'api.payroll.punches',
]);

it('refuses every request while no token is configured', function (?string $configured) {
    config()->set('services.payroll.token', $configured);

    payrollGet('api.payroll.employees', token: '')->assertUnauthorized();
    payrollGet('api.payroll.employees', token: null)->assertUnauthorized();
    payrollGet('api.payroll.leaves', ['start' => '2026-11-01', 'end' => '2026-11-30'], token: 'anything')
        ->assertUnauthorized();
})->with(['empty string' => '', 'null' => null]);

it('does not take the portal token', function () {
    config()->set('services.portal.token', 'portal-token');

    test()->getJson(route('api.payroll.employees'), ['X-Portal-Token' => 'portal-token'])
        ->assertUnauthorized();
});

// --- Ranges ----------------------------------------------------------------

it('requires a valid start and end', function (string $route, array $query, string $field) {
    payrollGet($route, $query)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field)
        ->assertJsonStructure(['message']);
})->with(array_keys(PAYROLL_RANGE_LIMITS))->with([
    'no range' => [[], 'start'],
    'no start' => [['end' => '2026-11-30'], 'start'],
    'no end' => [['start' => '2026-11-01'], 'end'],
    'bad start' => [['start' => '01/11/2026', 'end' => '2026-11-30'], 'start'],
    'bad end' => [['start' => '2026-11-01', 'end' => '2026-11-31'], 'end'],
    'reversed' => [['start' => '2026-11-30', 'end' => '2026-11-01'], 'end'],
]);

it('caps each range at its limit', function (string $route) {
    $limit = PAYROLL_RANGE_LIMITS[$route];
    $start = now()->setDate(2026, 1, 1)->startOfDay();

    payrollGet($route, ['start' => $start->toDateString(), 'end' => $start->copy()->addDays($limit - 1)->toDateString()])
        ->assertOk();

    payrollGet($route, ['start' => $start->toDateString(), 'end' => $start->copy()->addDays($limit)->toDateString()])
        ->assertUnprocessable()
        ->assertJsonPath('message', "Ask for at most {$limit} days at a time.");
})->with(array_keys(PAYROLL_RANGE_LIMITS));

// --- Employees -------------------------------------------------------------

it('lists every employee in the contract shape', function () {
    $department = Department::create(['name' => 'Development']);

    $ana = payrollSensitiveUser([
        'name' => 'Ana Reyes',
        'display_name' => 'Ana',
        'email' => '  Ana@DigitalFeet.com ',
        'department_id' => $department->id,
        'bio_metric_id' => 101,
        'date_hired' => '2025-12-21',
        'regular_date' => '2026-06-21',
    ]);
    $ana->userData()->create(['time_in' => '9:00', 'time_out' => '18:00:00']);

    payrollGet('api.payroll.employees')
        ->assertOk()
        ->assertExactJson(['employees' => [[
            'id' => $ana->id,
            'email' => 'ana@digitalfeet.com',
            'name' => 'Ana Reyes',
            'display_name' => 'Ana',
            'department' => 'Development',
            'bio_id' => '101',
            'date_hired' => '2025-12-21',
            'regular_date' => '2026-06-21',
            'last_day' => null,
            'status' => 'active',
            'shift_start' => '09:00',
            'shift_end' => '18:00',
            'photo_url' => null,
        ]]]);
});

it('gives the uploaded photo as an absolute URL, and null without one', function () {
    $withPhoto = User::factory()->create(['photo' => 'avatars/ana.jpg']);
    $withoutPhoto = User::factory()->create(['photo' => null]);
    $blankPhoto = User::factory()->create(['photo' => '']);

    $employees = collect(payrollGet('api.payroll.employees')->assertOk()->json('employees'))->keyBy('id');

    expect($employees[$withPhoto->id]['photo_url'])
        ->toBe(Storage::disk('public')->url('avatars/ana.jpg'))
        ->toStartWith('http')
        ->toEndWith('/storage/avatars/ana.jpg')
        ->and($employees[$withoutPhoto->id]['photo_url'])->toBeNull()
        ->and($employees[$blankPhoto->id]['photo_url'])->toBeNull();
});

it('includes inactive and soft-deleted employees as inactive', function () {
    $active = User::factory()->create();
    $inactive = User::factory()->create(['status' => UserStatus::INACTIVE->value, 'last_day' => '2026-10-31']);
    $deleted = User::factory()->create();
    $deleted->delete();

    $employees = collect(payrollGet('api.payroll.employees')->assertOk()->json('employees'))->keyBy('id');

    expect($employees)->toHaveCount(3)
        ->and($employees[$active->id]['status'])->toBe('active')
        ->and($employees[$inactive->id]['status'])->toBe('inactive')
        ->and($employees[$inactive->id]['last_day'])->toBe('2026-10-31')
        ->and($employees[$deleted->id]['status'])->toBe('inactive');
});

it('gives null shift, bio id, department and dates when unset', function () {
    $user = User::factory()->create(['bio_metric_id' => null]);
    $user->userData()->create(['time_in' => '0', 'time_out' => '']);

    payrollGet('api.payroll.employees')
        ->assertOk()
        ->assertJsonPath('employees.0.bio_id', null)
        ->assertJsonPath('employees.0.department', null)
        ->assertJsonPath('employees.0.date_hired', null)
        ->assertJsonPath('employees.0.shift_start', null)
        ->assertJsonPath('employees.0.shift_end', null);
});

// --- Holidays --------------------------------------------------------------

it('returns active holidays in the range with type and duration', function () {
    $edsa = Holiday::factory()->create([
        'name' => 'EDSA People Power Revolution Anniversary',
        'date' => '2027-02-25',
        'type' => HolidayType::SPECIAL,
        'duration' => HolidayDuration::FULL_DAY,
    ]);
    $newYear = Holiday::factory()->create(['date' => '2027-01-01', 'type' => HolidayType::REGULAR, 'duration' => HolidayDuration::FIRST_HALF]);
    Holiday::factory()->create(['date' => '2027-01-15', 'is_active' => false]);
    Holiday::factory()->create(['date' => '2028-01-01']);

    payrollGet('api.payroll.holidays', ['start' => '2027-01-01', 'end' => '2027-12-31'])
        ->assertOk()
        ->assertExactJson(['holidays' => [
            ['id' => $newYear->id, 'date' => '2027-01-01', 'name' => $newYear->name, 'type' => 'regular', 'duration' => 'first_half'],
            ['id' => $edsa->id, 'date' => '2027-02-25', 'name' => 'EDSA People Power Revolution Anniversary', 'type' => 'special', 'duration' => 'full_day'],
        ]]);
});

// --- Leaves ----------------------------------------------------------------

it('returns a 3-day leave as 3 rows with the same request id', function () {
    $ana = User::factory()->create(['email' => 'Ana@DigitalFeet.com']);
    $ana->userData()->create(['time_in' => '10:00', 'time_out' => '19:00']);

    // Mon 2 Nov to Wed 4 Nov 2026.
    $leave = payrollLeave($ana, '2026-11-02', '2026-11-04', extra: ['request_type' => LeaveType::SICK]);

    payrollGet('api.payroll.leaves', ['start' => '2026-11-01', 'end' => '2026-11-30'])
        ->assertOk()
        ->assertExactJson(['days' => collect(['2026-11-02', '2026-11-03', '2026-11-04'])->map(fn (string $date): array => [
            'request_id' => "L-{$leave->id}",
            'email' => 'ana@digitalfeet.com',
            'date' => $date,
            'type' => 'sick',
            'hours' => 9.0,
            'start_time' => '10:00',
            'end_time' => '19:00',
            'status' => 'approved',
        ])->all()]);
});

it('skips weekends and holidays inside a leave', function () {
    $user = User::factory()->create();
    Holiday::factory()->create(['date' => '2026-11-30', 'name' => 'Bonifacio Day']);

    // Fri 27 Nov to Mon 30 Nov: Sat and Sun are weekend, Mon is a holiday.
    $leave = payrollLeave($user, '2026-11-27', '2026-11-30');
    // A leave filed only on a weekend has no working day at all.
    payrollLeave($user, '2026-11-21', '2026-11-22');
    // A leave on an inactive holiday still counts.
    Holiday::factory()->create(['date' => '2026-11-16', 'is_active' => false]);
    payrollLeave($user, '2026-11-16', '2026-11-16');

    $days = payrollGet('api.payroll.leaves', ['start' => '2026-11-01', 'end' => '2026-11-30'])
        ->assertOk()
        ->json('days');

    expect(collect($days)->pluck('date')->all())->toBe(['2026-11-16', '2026-11-27'])
        ->and($days[1]['request_id'])->toBe("L-{$leave->id}");
});

it('clips a leave to the range', function () {
    $user = User::factory()->create();

    // Thu 29 Oct to Tue 3 Nov.
    payrollLeave($user, '2026-10-29', '2026-11-03');

    $days = payrollGet('api.payroll.leaves', ['start' => '2026-11-01', 'end' => '2026-11-02'])->json('days');

    expect(collect($days)->pluck('date')->all())->toBe(['2026-11-02']);
});

it('gives a partial day its own hours and times', function () {
    $user = User::factory()->create();
    $user->userData()->create(['time_in' => '10:00', 'time_out' => '19:00']);

    payrollLeave($user, '2026-11-04', '2026-11-04', extra: [
        'request_type' => LeaveType::LWOP,
        'start_time' => '10:00',
        'end_time' => '13:00',
    ]);

    payrollGet('api.payroll.leaves', ['start' => '2026-11-01', 'end' => '2026-11-30'])
        ->assertOk()
        ->assertJsonCount(1, 'days')
        ->assertJsonPath('days.0.type', 'lwop')
        ->assertJsonPath('days.0.hours', 3)
        ->assertJsonPath('days.0.start_time', '10:00')
        ->assertJsonPath('days.0.end_time', '13:00');
});

it('falls back to the standard working day when no shift is set', function () {
    payrollLeave(User::factory()->create(), '2026-11-04', '2026-11-04');

    payrollGet('api.payroll.leaves', ['start' => '2026-11-01', 'end' => '2026-11-30'])
        ->assertJsonPath('days.0.hours', 8)
        ->assertJsonPath('days.0.start_time', null)
        ->assertJsonPath('days.0.end_time', null);
});

it('maps leave statuses and leaves out cancelled requests', function () {
    $user = User::factory()->create();

    $approved = payrollLeave($user, '2026-11-02', '2026-11-02', AttendanceStatus::APPROVED);
    $verified = payrollLeave($user, '2026-11-03', '2026-11-03', AttendanceStatus::APPROVED_AND_VERIFIED);
    $pending = payrollLeave($user, '2026-11-04', '2026-11-04', AttendanceStatus::FOR_APPROVAL);
    $rejected = payrollLeave($user, '2026-11-05', '2026-11-05', AttendanceStatus::REJECTED);
    payrollLeave($user, '2026-11-06', '2026-11-06', AttendanceStatus::CANCELLED);

    $statuses = collect(payrollGet('api.payroll.leaves', ['start' => '2026-11-01', 'end' => '2026-11-30'])->json('days'))
        ->pluck('status', 'request_id')
        ->all();

    expect($statuses)->toBe([
        "L-{$approved->id}" => 'approved',
        "L-{$verified->id}" => 'approved',
        "L-{$pending->id}" => 'pending',
        "L-{$rejected->id}" => 'rejected',
    ]);
});

it('keeps leaves of inactive and soft-deleted employees', function () {
    $inactive = User::factory()->create(['status' => UserStatus::INACTIVE->value, 'email' => 'gone@digitalfeet.com']);
    $deleted = User::factory()->create(['email' => 'deleted@digitalfeet.com']);

    payrollLeave($inactive, '2026-11-02', '2026-11-02');
    payrollLeave($deleted, '2026-11-03', '2026-11-03');
    $deleted->delete();

    $emails = collect(payrollGet('api.payroll.leaves', ['start' => '2026-11-01', 'end' => '2026-11-30'])->json('days'))
        ->pluck('email')
        ->all();

    expect($emails)->toBe(['gone@digitalfeet.com', 'deleted@digitalfeet.com']);
});

// --- Overtime --------------------------------------------------------------

it('returns overtime in the contract shape', function () {
    $user = User::factory()->create(['email' => 'ana@digitalfeet.com']);
    $overtime = payrollOvertime($user, '2026-11-07 19:00:00', 1.5);

    payrollGet('api.payroll.overtime', ['start' => '2026-11-01', 'end' => '2026-11-30'])
        ->assertOk()
        ->assertExactJson(['days' => [[
            'request_id' => "O-{$overtime->id}",
            'email' => 'ana@digitalfeet.com',
            'date' => '2026-11-07',
            'hours' => 1.5,
            'start_time' => '19:00',
            'end_time' => '20:30',
            'status' => 'approved',
        ]]]);
});

it('splits overtime that crosses midnight', function () {
    $overtime = payrollOvertime(User::factory()->create(), '2026-11-06 22:00:00', 3.5);

    $days = payrollGet('api.payroll.overtime', ['start' => '2026-11-01', 'end' => '2026-11-30'])->json('days');

    expect($days)->toHaveCount(2)
        ->and($days[0])->toMatchArray(['request_id' => "O-{$overtime->id}", 'date' => '2026-11-06', 'hours' => 2.0, 'start_time' => '22:00', 'end_time' => '24:00'])
        ->and($days[1])->toMatchArray(['request_id' => "O-{$overtime->id}", 'date' => '2026-11-07', 'hours' => 1.5, 'start_time' => '00:00', 'end_time' => '01:30']);
});

it('includes only the in-range part of overtime crossing the range edge', function () {
    payrollOvertime(User::factory()->create(), '2026-10-31 23:00:00', 2);

    payrollGet('api.payroll.overtime', ['start' => '2026-11-01', 'end' => '2026-11-30'])
        ->assertJsonCount(1, 'days')
        ->assertJsonPath('days.0.date', '2026-11-01')
        ->assertJsonPath('days.0.hours', 1)
        ->assertJsonPath('days.0.start_time', '00:00');

    payrollGet('api.payroll.overtime', ['start' => '2026-10-01', 'end' => '2026-10-31'])
        ->assertJsonCount(1, 'days')
        ->assertJsonPath('days.0.date', '2026-10-31')
        ->assertJsonPath('days.0.end_time', '24:00');
});

it('maps overtime statuses and leaves out cancelled requests', function () {
    $user = User::factory()->create();

    $verified = payrollOvertime($user, '2026-11-02 19:00:00', 1, AttendanceStatus::APPROVED_AND_VERIFIED);
    $pending = payrollOvertime($user, '2026-11-03 19:00:00', 1, AttendanceStatus::FOR_APPROVAL);
    $rejected = payrollOvertime($user, '2026-11-04 19:00:00', 1, AttendanceStatus::REJECTED);
    payrollOvertime($user, '2026-11-05 19:00:00', 1, AttendanceStatus::CANCELLED);

    $statuses = collect(payrollGet('api.payroll.overtime', ['start' => '2026-11-01', 'end' => '2026-11-30'])->json('days'))
        ->pluck('status', 'request_id')
        ->all();

    expect($statuses)->toBe([
        "O-{$verified->id}" => 'approved',
        "O-{$pending->id}" => 'pending',
        "O-{$rejected->id}" => 'rejected',
    ]);
});

// --- Corrections -----------------------------------------------------------

it('returns corrections with kind, time and status', function () {
    $user = User::factory()->create(['email' => 'Ana@DigitalFeet.com']);

    $clockIn = AttendanceCorrectionRequest::factory()->create([
        'user_id' => $user->id,
        'correction_type' => AttendanceCorrectionType::MISSING_CLOCK_IN,
        'corrected_at' => '2026-11-03 10:05:00',
        'status' => AttendanceStatus::APPROVED,
    ]);
    $clockOut = AttendanceCorrectionRequest::factory()->create([
        'user_id' => $user->id,
        'correction_type' => AttendanceCorrectionType::WRONG_TIME,
        'target_log_type' => 'clockout',
        'corrected_at' => '2026-11-04 19:10:00',
        'status' => AttendanceStatus::FOR_APPROVAL,
    ]);
    $other = AttendanceCorrectionRequest::factory()->create([
        'user_id' => $user->id,
        'correction_type' => AttendanceCorrectionType::OTHER,
        'corrected_at' => '2026-11-05 12:00:00',
        'status' => AttendanceStatus::REJECTED,
    ]);
    AttendanceCorrectionRequest::factory()->create([
        'user_id' => $user->id,
        'corrected_at' => '2026-11-06 10:00:00',
        'status' => AttendanceStatus::CANCELLED,
    ]);
    AttendanceCorrectionRequest::factory()->create([
        'user_id' => $user->id,
        'corrected_at' => '2026-12-01 10:00:00',
        'status' => AttendanceStatus::APPROVED,
    ]);

    payrollGet('api.payroll.corrections', ['start' => '2026-11-01', 'end' => '2026-11-30'])
        ->assertOk()
        ->assertExactJson(['corrections' => [
            ['request_id' => "C-{$clockIn->id}", 'email' => 'ana@digitalfeet.com', 'date' => '2026-11-03', 'kind' => 'clock_in', 'time' => '10:05', 'status' => 'approved'],
            ['request_id' => "C-{$clockOut->id}", 'email' => 'ana@digitalfeet.com', 'date' => '2026-11-04', 'kind' => 'clock_out', 'time' => '19:10', 'status' => 'pending'],
            ['request_id' => "C-{$other->id}", 'email' => 'ana@digitalfeet.com', 'date' => '2026-11-05', 'kind' => 'unspecified', 'time' => '12:00', 'status' => 'rejected'],
        ]]);
});

// --- Punches ---------------------------------------------------------------

it('returns device punches matched to employees by bio id', function () {
    User::factory()->create(['bio_metric_id' => 101, 'email' => 'Ana@DigitalFeet.com']);

    payrollPunch(101, '2026-11-03 09:58:00');
    payrollPunch(999, '2026-11-03 10:01:00');
    payrollPunch(101, '2026-12-01 09:58:00');

    payrollGet('api.payroll.punches', ['start' => '2026-11-01', 'end' => '2026-11-30'])
        ->assertOk()
        ->assertExactJson(['punches' => [
            ['bio_id' => '101', 'email' => 'ana@digitalfeet.com', 'date' => '2026-11-03', 'time' => '09:58', 'source' => 'device'],
            ['bio_id' => '999', 'email' => null, 'date' => '2026-11-03', 'time' => '10:01', 'source' => 'device'],
        ]]);
});

it('includes the last day of the range in punches', function () {
    payrollPunch(5, '2026-11-30 23:59:00');

    payrollGet('api.payroll.punches', ['start' => '2026-11-30', 'end' => '2026-11-30'])
        ->assertJsonCount(1, 'punches')
        ->assertJsonPath('punches.0.time', '23:59');
});

it('matches a shared bio id to the active employee', function () {
    User::factory()->create(['bio_metric_id' => 24, 'email' => 'current@digitalfeet.com']);
    User::factory()->create(['bio_metric_id' => 24, 'email' => 'former@digitalfeet.com', 'status' => UserStatus::INACTIVE->value]);

    payrollPunch(24, '2026-11-03 09:00:00');

    payrollGet('api.payroll.punches', ['start' => '2026-11-01', 'end' => '2026-11-30'])
        ->assertJsonPath('punches.0.email', 'current@digitalfeet.com');
});

it('matches punches to soft-deleted employees too', function () {
    $user = User::factory()->create(['bio_metric_id' => 77, 'email' => 'left@digitalfeet.com']);
    $user->delete();

    payrollPunch(77, '2026-11-03 09:00:00');

    payrollGet('api.payroll.punches', ['start' => '2026-11-01', 'end' => '2026-11-30'])
        ->assertJsonPath('punches.0.email', 'left@digitalfeet.com');
});

// --- Nothing outside the contract ----------------------------------------

it('exposes no field outside the contract', function (string $route, string $collection, array $keys) {
    $user = payrollSensitiveUser(['bio_metric_id' => 101]);
    $user->userData()->create(['time_in' => '10:00', 'time_out' => '19:00', 'payslip_link' => 'https://secret.example/payslip']);

    Holiday::factory()->create(['date' => '2026-11-30']);
    payrollLeave($user, '2026-11-02', '2026-11-03', extra: ['reason' => 'SECRET-LEAVE-REASON']);
    payrollOvertime($user, '2026-11-02 19:00:00', 1);
    AttendanceCorrectionRequest::factory()->create([
        'user_id' => $user->id,
        'corrected_at' => '2026-11-03 10:00:00',
        'reason' => 'SECRET-CORRECTION-REASON',
    ]);
    payrollPunch(101, '2026-11-03 09:58:00');

    $response = payrollGet($route, ['start' => '2026-11-01', 'end' => '2026-11-30'])->assertOk();

    expect(array_keys($response->json()))->toBe([$collection])
        ->and($response->json($collection))->not->toBeEmpty();

    foreach ($response->json($collection) as $row) {
        expect(array_keys($row))->toBe($keys);
    }

    $body = $response->getContent();

    foreach (PAYROLL_FORBIDDEN_FIELDS as $field) {
        expect($body)->not->toContain("\"{$field}\"");
    }

    expect($body)->not->toContain('SECRET');
})->with([
    'employees' => ['api.payroll.employees', 'employees', ['id', 'email', 'name', 'display_name', 'department', 'bio_id', 'date_hired', 'regular_date', 'last_day', 'status', 'shift_start', 'shift_end', 'photo_url']],
    'holidays' => ['api.payroll.holidays', 'holidays', ['id', 'date', 'name', 'type', 'duration']],
    'leaves' => ['api.payroll.leaves', 'days', ['request_id', 'email', 'date', 'type', 'hours', 'start_time', 'end_time', 'status']],
    'overtime' => ['api.payroll.overtime', 'days', ['request_id', 'email', 'date', 'hours', 'start_time', 'end_time', 'status']],
    'corrections' => ['api.payroll.corrections', 'corrections', ['request_id', 'email', 'date', 'kind', 'time', 'status']],
    'punches' => ['api.payroll.punches', 'punches', ['bio_id', 'email', 'date', 'time', 'source']],
]);
