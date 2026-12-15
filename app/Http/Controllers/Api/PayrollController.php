<?php

namespace App\Http\Controllers\Api;

use App\Enum\AttendanceStatus;
use App\Enum\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceCorrectionRequest;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\OverTimeRequest;
use App\Models\User;
use App\Models\UserData;
use App\Models\ZktecoAttendance;
use App\Services\LeaveCreditService;
use App\Support\TimeOptions;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Read-only feed for the payroll app, which never writes to the HR app.
 *
 * Every endpoint except `employees` takes `?start=YYYY-MM-DD&end=YYYY-MM-DD`
 * (inclusive, required, no defaults) and sits behind the payroll app's shared
 * token (VerifyPayrollToken). Dates and times are Asia/Manila local, emails are
 * lower-cased and trimmed, and request IDs carry a type prefix (`L-`, `O-`,
 * `C-`) so payroll can record request + date and never pay a day twice. No pay
 * data, government IDs, addresses, birthdays or contacts are exposed.
 */
class PayrollController extends Controller
{
    /** The longest range a holidays call may ask for. */
    public const MAX_HOLIDAY_DAYS = 400;

    /** The longest range a leaves, overtime, corrections or punches call may ask for. */
    public const MAX_DAYS = 62;

    public function __construct(private readonly LeaveCreditService $credits) {}

    /**
     * Everyone, including inactive and soft-deleted people, who still get
     * final pay and appear in reconciliation, with their uploaded photo.
     */
    public function employees(): JsonResponse
    {
        $employees = User::withTrashed()
            ->with(['department:id,name', 'userData:id,user_id,time_in,time_out'])
            ->orderBy('id')
            ->get()
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'email' => $this->email($user),
                'name' => $user->name,
                'display_name' => $user->displayName(),
                'department' => $user->department?->name,
                'bio_id' => $user->bio_metric_id === null ? null : (string) $user->bio_metric_id,
                'date_hired' => $this->dateString($user->date_hired),
                'regular_date' => $this->dateString($user->regular_date),
                'last_day' => $this->dateString($user->last_day),
                'status' => $this->employeeStatus($user),
                'shift_start' => $this->clockTime($user->userData?->time_in),
                'shift_end' => $this->clockTime($user->userData?->time_out),
                'photo_url' => $this->photoUrl($user),
            ])
            ->values();

        return response()->json(['employees' => $employees]);
    }

    /**
     * Active holidays in the range, with their pay class (`regular` or
     * `special`) and duration (`full_day`, `first_half`, `second_half`).
     */
    public function holidays(Request $request): JsonResponse
    {
        [$start, $end] = $this->range($request, self::MAX_HOLIDAY_DAYS);

        $holidays = Holiday::query()
            ->active()
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $end)
            ->orderBy('date')
            ->orderBy('id')
            ->get()
            ->map(fn (Holiday $holiday): array => [
                'id' => $holiday->id,
                'date' => $holiday->date->toDateString(),
                'name' => $holiday->name,
                'type' => $holiday->type?->value,
                'duration' => $holiday->duration?->value,
            ])
            ->values();

        return response()->json(['holidays' => $holidays]);
    }

    /**
     * One row per working day of each leave touching the range, so a 3-day
     * leave is 3 rows with the same request ID. Weekends and holidays are
     * skipped with the same working-day rule the leave summary uses.
     * Cancelled requests are left out.
     */
    public function leaves(Request $request): JsonResponse
    {
        [$start, $end] = $this->range($request, self::MAX_DAYS);

        $holidays = $this->credits->holidayDates();

        $days = LeaveRequest::query()
            ->with(['user' => fn ($query) => $query->withTrashed()->with('userData:id,user_id,time_in,time_out')])
            ->where('status', '!=', AttendanceStatus::CANCELLED->value)
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->orderBy('id')
            ->get()
            ->flatMap(fn (LeaveRequest $leave): array => $this->leaveDays($leave, $start, $end, $holidays))
            ->sortBy([['date', 'asc'], ['id', 'asc']])
            ->map(fn (array $day): array => collect($day)->except('id')->all())
            ->values();

        return response()->json(['days' => $days]);
    }

    /**
     * One row per day of each overtime request in the range. An overtime that
     * runs past midnight is split there: the first day ends at `24:00` and the
     * next starts at `00:00`. Cancelled requests are left out.
     */
    public function overtime(Request $request): JsonResponse
    {
        [$start, $end] = $this->range($request, self::MAX_DAYS);

        // An overtime that starts the evening before the range can still spill
        // into its first day, so look one day further back.
        $days = OverTimeRequest::query()
            ->with(['user' => fn ($query) => $query->withTrashed()])
            ->where('status', '!=', AttendanceStatus::CANCELLED->value)
            ->where('request_date', '>=', $start->subDay())
            ->where('request_date', '<', $end->addDay())
            ->orderBy('id')
            ->get()
            ->flatMap(fn (OverTimeRequest $overtime): array => $this->overtimeDays($overtime))
            ->filter(fn (array $day): bool => $day['date'] >= $start->toDateString() && $day['date'] <= $end->toDateString())
            ->sortBy([['date', 'asc'], ['id', 'asc'], ['start_time', 'asc']])
            ->map(fn (array $day): array => collect($day)->except('id')->all())
            ->values();

        return response()->json(['days' => $days]);
    }

    /**
     * Attendance correction requests whose corrected time falls in the range.
     * Cancelled requests are left out.
     */
    public function corrections(Request $request): JsonResponse
    {
        [$start, $end] = $this->range($request, self::MAX_DAYS);

        $corrections = AttendanceCorrectionRequest::query()
            ->with(['user' => fn ($query) => $query->withTrashed()])
            ->where('status', '!=', AttendanceStatus::CANCELLED->value)
            ->where('corrected_at', '>=', $start)
            ->where('corrected_at', '<', $end->addDay())
            ->orderBy('corrected_at')
            ->orderBy('id')
            ->get()
            ->map(fn (AttendanceCorrectionRequest $correction): array => [
                'request_id' => 'C-'.$correction->id,
                'email' => $this->email($correction->user),
                'date' => $correction->corrected_at->toDateString(),
                'kind' => match ($correction->resolveTargetLogType()) {
                    'clockin' => 'clock_in',
                    'clockout' => 'clock_out',
                    default => 'unspecified',
                },
                'time' => $correction->corrected_at->format('H:i'),
                'status' => $this->requestStatus($correction->status),
            ])
            ->values();

        return response()->json(['corrections' => $corrections]);
    }

    /**
     * Raw biometric punches from the device table, unedited. Each is matched
     * to an employee by bio ID; `email` is null when no one has that ID.
     */
    public function punches(Request $request): JsonResponse
    {
        [$start, $end] = $this->range($request, self::MAX_DAYS);

        $emailsByBioId = $this->emailsByBioId();

        $punches = ZktecoAttendance::query()
            ->where('scanned_at', '>=', $start)
            ->where('scanned_at', '<', $end->addDay())
            ->orderBy('scanned_at')
            ->orderBy('id')
            ->get(['id', 'bio_metric_id', 'scanned_at'])
            ->map(fn (ZktecoAttendance $punch): array => [
                'bio_id' => $punch->bio_metric_id === null ? null : (string) $punch->bio_metric_id,
                'email' => $emailsByBioId[(string) $punch->bio_metric_id] ?? null,
                'date' => $punch->scanned_at->toDateString(),
                'time' => $punch->scanned_at->format('H:i'),
                'source' => 'device',
            ])
            ->values();

        return response()->json(['punches' => $punches]);
    }

    /**
     * The per-day rows of one leave, clipped to the range. A single day filed
     * with times shorter than the employee's working day counts those hours
     * and times; any other day counts a full working day at the employee's
     * shift times (null when no shift is set).
     *
     * @param  list<string>  $holidays
     * @return list<array<string, mixed>>
     */
    private function leaveDays(LeaveRequest $leave, CarbonImmutable $start, CarbonImmutable $end, array $holidays): array
    {
        if ($leave->start_date === null || $leave->end_date === null) {
            return [];
        }

        $leaveStart = CarbonImmutable::parse($leave->start_date)->startOfDay();
        $leaveEnd = CarbonImmutable::parse($leave->end_date)->startOfDay();

        $from = $leaveStart->greaterThan($start) ? $leaveStart : $start;
        $to = $leaveEnd->lessThan($end) ? $leaveEnd : $end;

        if ($from->greaterThan($to)) {
            return [];
        }

        $userData = $leave->user?->userData;
        $workingHours = $this->credits->workingHoursFor($userData);
        $filedHours = TimeOptions::durationHours($leave->start_time, $leave->end_time);
        $isPartialDay = $leaveStart->equalTo($leaveEnd) && $filedHours !== null && $filedHours < $workingHours;

        [$startTime, $endTime] = $isPartialDay
            ? [$this->clockTime($leave->start_time), $this->clockTime($leave->end_time)]
            : $this->shiftTimes($userData);

        $hours = round($isPartialDay ? $filedHours : $workingHours, 2);

        return array_map(fn (CarbonImmutable $date): array => [
            'id' => $leave->id,
            'request_id' => 'L-'.$leave->id,
            'email' => $this->email($leave->user),
            'date' => $date->toDateString(),
            'type' => $leave->request_type?->value,
            'hours' => $hours,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'status' => $this->requestStatus($leave->status),
        ], $this->credits->workingDatesBetween($from, $to, $holidays));
    }

    /**
     * The per-day rows of one overtime request, split at midnight. The request
     * date carries the start time and `hours` the length.
     *
     * @return list<array<string, mixed>>
     */
    private function overtimeDays(OverTimeRequest $overtime): array
    {
        if ($overtime->request_date === null) {
            return [];
        }

        $cursor = CarbonImmutable::parse($overtime->request_date)->startOfMinute();
        $remainingMinutes = max(0, (int) round(((float) $overtime->hours) * 60));
        $remainingHours = max(0.0, (float) $overtime->hours);
        $rows = [];

        do {
            $midnight = $cursor->addDay()->startOfDay();
            $minutes = min($remainingMinutes, (int) $cursor->diffInMinutes($midnight));
            $segmentEnd = $cursor->addMinutes($minutes);
            $remainingMinutes -= $minutes;

            // The last segment takes whatever is left, so the rows always add
            // up to the hours filed.
            $hours = $remainingMinutes > 0 ? round($minutes / 60, 2) : round($remainingHours, 2);
            $remainingHours -= $hours;

            $rows[] = [
                'id' => $overtime->id,
                'request_id' => 'O-'.$overtime->id,
                'email' => $this->email($overtime->user),
                'date' => $cursor->toDateString(),
                'hours' => $hours,
                'start_time' => $cursor->format('H:i'),
                'end_time' => $segmentEnd->equalTo($midnight) ? '24:00' : $segmentEnd->format('H:i'),
                'status' => $this->requestStatus($overtime->status),
            ];

            $cursor = $midnight;
        } while ($remainingMinutes > 0);

        return $rows;
    }

    /**
     * Each bio ID's employee email. When two people share an ID, an active,
     * not-deleted employee wins over an inactive or deleted one, then the
     * newer account.
     *
     * @return array<string, string|null>
     */
    private function emailsByBioId(): array
    {
        return User::withTrashed()
            ->whereNotNull('bio_metric_id')
            ->get(['id', 'email', 'bio_metric_id', 'status', 'deleted_at'])
            ->sortBy(fn (User $user): array => [$this->employeeStatus($user) === 'active' ? 1 : 0, $user->id])
            ->mapWithKeys(fn (User $user): array => [(string) $user->bio_metric_id => $this->email($user)])
            ->all();
    }

    /**
     * Payroll's request status. "Approved" follows the leave summary's payable
     * rule: approved or HR-verified. Waiting requests are pending; anything
     * else is rejected.
     */
    private function requestStatus(?AttendanceStatus $status): string
    {
        return match ($status) {
            AttendanceStatus::APPROVED, AttendanceStatus::APPROVED_AND_VERIFIED => 'approved',
            AttendanceStatus::FOR_APPROVAL => 'pending',
            default => 'rejected',
        };
    }

    /**
     * `active`, or `inactive` for anyone not active or soft-deleted.
     */
    private function employeeStatus(User $user): string
    {
        return ! $user->trashed() && $user->status === UserStatus::ACTIVE->value ? 'active' : 'inactive';
    }

    /**
     * The absolute public URL of the photo HR uploaded (the same file the org
     * chart and the panel avatar show), or null when there is none. Never a
     * generated placeholder: payroll draws its own initials for null.
     */
    private function photoUrl(User $user): ?string
    {
        $url = $user->getFilamentAvatarUrl();

        return $url === null ? null : url($url);
    }

    /**
     * The work email, lower-cased and trimmed, which payroll matches people by.
     */
    private function email(?User $user): ?string
    {
        return $user?->email === null ? null : strtolower(trim($user->email));
    }

    /**
     * The employee's shift as `[start, end]` "HH:MM" times, nulls when unset.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function shiftTimes(?UserData $userData): array
    {
        return [$this->clockTime($userData?->time_in), $this->clockTime($userData?->time_out)];
    }

    /**
     * A stored time ("9:00", "10:00", "10:00:00") as "HH:MM"; null when unset,
     * "0" or unreadable.
     */
    private function clockTime(mixed $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '' || $value === '0' || ! preg_match('/^(\d{1,2}):([0-5]\d)(?::[0-5]\d)?$/', $value, $matches)) {
            return null;
        }

        $hours = (int) $matches[1];

        if ($hours > 24 || ($hours === 24 && $matches[2] !== '00')) {
            return null;
        }

        return sprintf('%02d:%s', $hours, $matches[2]);
    }

    /**
     * A stored date as "YYYY-MM-DD", or null when unset or unreadable.
     */
    private function dateString(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The requested range. Both dates are required, so a wrong call from
     * payroll fails loudly instead of quietly reading the wrong period.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function range(Request $request, int $maxDays): array
    {
        $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);

        $start = CarbonImmutable::parse((string) $request->query('start'))->startOfDay();
        $end = CarbonImmutable::parse((string) $request->query('end'))->startOfDay();

        if ($start->diffInDays($end) + 1 > $maxDays) {
            throw ValidationException::withMessages([
                'end' => "Ask for at most {$maxDays} days at a time.",
            ]);
        }

        return [$start, $end];
    }
}
