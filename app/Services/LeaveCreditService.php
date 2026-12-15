<?php

namespace App\Services;

use App\Enum\AttendanceStatus;
use App\Enum\LeaveType;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Models\UserData;
use App\Settings\GeneralSettings;
use App\Support\TimeOptions;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

class LeaveCreditService
{
    /**
     * Memoized holiday dates ("Y-m-d") for the lifetime of this instance.
     *
     * @var list<string>|null
     */
    private ?array $holidayDates = null;

    /**
     * All holiday dates as "Y-m-d" strings.
     *
     * @return list<string>
     */
    public function holidayDates(): array
    {
        return $this->holidayDates ??= Holiday::query()
            ->active()
            ->orderBy('date')
            ->get(['date'])
            ->map(fn (Holiday $holiday): string => $holiday->date->format('Y-m-d'))
            ->all();
    }

    /**
     * The working dates between two dates (inclusive): days of the week in the
     * general settings' working days, skipping the given holiday dates (all
     * active holidays when none are given).
     *
     * @param  list<string>|null  $holidays  Holiday dates as "Y-m-d" strings.
     * @return list<CarbonImmutable>
     */
    public function workingDatesBetween(CarbonInterface $from, CarbonInterface $to, ?array $holidays = null): array
    {
        /** @var list<int> $workingDays */
        $workingDays = app(GeneralSettings::class)->workingDays;
        $holidayLookup = array_flip($holidays ?? $this->holidayDates());
        $dates = [];

        $last = CarbonImmutable::parse($to)->startOfDay();

        for ($cursor = CarbonImmutable::parse($from)->startOfDay(); $cursor->lessThanOrEqualTo($last); $cursor = $cursor->addDay()) {
            if (in_array($cursor->dayOfWeekIso, $workingDays, true)
                && ! isset($holidayLookup[$cursor->format('Y-m-d')])) {
                $dates[] = $cursor;
            }
        }

        return $dates;
    }

    /**
     * The user_data column holding the quota for a leave type, or null when
     * the type is untracked (no quota / unlimited — e.g. WFH, LWOP).
     */
    public function quotaColumn(LeaveType $type): ?string
    {
        return match ($type) {
            LeaveType::VACATION => 'vacation_leave',
            LeaveType::SICK => 'sick_leave',
            LeaveType::EMERGENCY => 'emergency_leave',
            LeaveType::BEREAVEMENT => 'bereavement_leave',
            LeaveType::MATERNITY => 'maternity_leave',
            LeaveType::PATERNITY => 'paternity_leave',
            default => null,
        };
    }

    /**
     * The length of a standard working day (hours) for the given schedule,
     * derived from time_in/time_out, falling back to 8 hours.
     */
    public function workingHoursFor(?UserData $userData): float
    {
        $default = app(GeneralSettings::class)->standardWorkingHours;

        if ($userData === null) {
            return $default;
        }

        return TimeOptions::durationHours($userData->time_in, $userData->time_out) ?? $default;
    }

    /**
     * The total allotted credit (days) for a leave type, or null when untracked.
     */
    public function totalCredit(User $user, LeaveType $type): ?float
    {
        $column = $this->quotaColumn($type);

        // Untracked type, or no leave balances set up yet → treat as unlimited
        // (we can't enforce a quota that hasn't been defined).
        if ($column === null || $user->userData === null) {
            return null;
        }

        return (float) ($user->userData->{$column} ?? 0);
    }

    /**
     * Days already consumed for a leave type (active requests only).
     * Pass $excludeId to ignore a specific request, e.g. the one being edited.
     * Pass $year to count only requests starting in that calendar year.
     */
    public function usedDays(User $user, LeaveType $type, ?int $excludeId = null, ?int $year = null): float
    {
        $workingHours = $this->workingHoursFor($user->userData);

        $holidays = $this->holidayDates();

        return (float) LeaveRequest::query()
            ->where('user_id', $user->id)
            ->where('request_type', $type->value)
            ->whereNotIn('status', [AttendanceStatus::REJECTED->value, AttendanceStatus::CANCELLED->value])
            ->when($excludeId !== null, fn ($query) => $query->where('id', '!=', $excludeId))
            ->when($year !== null, fn ($query) => $query->whereYear('start_date', $year))
            ->get()
            ->sum(fn (LeaveRequest $request): float => $request->durationInDays($workingHours, $holidays));
    }

    /**
     * Remaining credit (days) for a leave type, or null when untracked/unlimited.
     *
     * Quotas are an annual allotment, so usage is measured within a single
     * calendar year. Pass $year to check the balance of the year a request
     * actually falls in — otherwise a request dated in another year would be
     * checked against, and consume, nothing.
     */
    public function remainingDays(User $user, LeaveType $type, ?int $excludeId = null, ?int $year = null): ?float
    {
        $total = $this->totalCredit($user, $type);

        if ($total === null) {
            return null;
        }

        return max($total - $this->usedDays($user, $type, $excludeId, $year ?? now()->year), 0);
    }

    /**
     * The calendar year a request's balance should be drawn from: the year its
     * leave starts in, falling back to the current year for a blank/unusable
     * date.
     */
    public function balanceYearFor(mixed $startDate): int
    {
        if (blank($startDate)) {
            return now()->year;
        }

        try {
            return CarbonImmutable::parse(is_string($startDate) ? $startDate : (string) $startDate)->year;
        } catch (Throwable) {
            return now()->year;
        }
    }
}
