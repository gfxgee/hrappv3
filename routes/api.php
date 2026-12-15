<?php

use App\Http\Controllers\Api\BiometricPunchController;
use App\Http\Controllers\Api\LeaveSummaryController;
use App\Http\Controllers\Api\OnCallController;
use App\Http\Controllers\Api\PayrollController;
use App\Http\Controllers\Api\PortalController;
use App\Http\Controllers\Api\TodaysLeavesController;
use App\Http\Controllers\Api\TodaysWfhController;
use App\Http\Controllers\Api\UpcomingController;
use App\Http\Middleware\VerifyBiometricWebhookSecret;
use App\Http\Middleware\VerifyPayrollToken;
use App\Http\Middleware\VerifyPortalToken;
use Illuminate\Support\Facades\Route;

// Biometric attendance webhook — called by the SharePoint/Power Automate flow
// on each new punch. Stateless JSON, guarded by a shared-secret header.
Route::post('attendance/biometric-punch', BiometricPunchController::class)
    ->middleware(VerifyBiometricWebhookSecret::class)
    ->name('api.attendance.biometric-punch');

// Today's leaves — name and reason of everyone on leave today. Accepts
// ?date=YYYY-MM-DD to inspect any date (e.g. to see the payload on a weekday).
Route::get('leaves/today', TodaysLeavesController::class)
    ->name('api.leaves.today');

// Today's WFH — everyone working from home today (same ?date= override).
Route::get('leaves/wfh', TodaysWfhController::class)
    ->name('api.leaves.wfh');

// Payroll summary — per-active-employee leave/overtime totals for a date range
// (?start=&end=, defaults to the current month). One payload for payslip input.
Route::get('reports/leave-summary', LeaveSummaryController::class)
    ->name('api.reports.leave-summary');

// On-call ("late dev"): `current` is the week's owner; `today` is who is
// effectively covering today (owner, or a stand-in on the owner's leave days).
// Both accept ?date=YYYY-MM-DD.
Route::get('on-call/current', [OnCallController::class, 'current'])
    ->name('api.on-call.current');
Route::get('on-call/today', [OnCallController::class, 'today'])
    ->name('api.on-call.today');

// DF Portal: leaves and holidays in a range (?start=&end=, at most 62 days),
// which the portal counts against the hours people log in monday. Guarded by
// the portal's shared token in the X-Portal-Token header.
Route::middleware(VerifyPortalToken::class)->prefix('portal')->group(function (): void {
    Route::get('leaves', [PortalController::class, 'leaves'])->name('api.portal.leaves');
    Route::get('holidays', [PortalController::class, 'holidays'])->name('api.portal.holidays');
});

// Payroll app (read-only): employees, holidays, per-day leave and overtime,
// attendance corrections and raw biometric punches. Every range endpoint needs
// ?start=&end= (no defaults). Guarded by the payroll app's shared token in the
// X-Payroll-Token header.
Route::middleware(VerifyPayrollToken::class)->prefix('payroll')->group(function (): void {
    Route::get('employees', [PayrollController::class, 'employees'])->name('api.payroll.employees');
    Route::get('holidays', [PayrollController::class, 'holidays'])->name('api.payroll.holidays');
    Route::get('leaves', [PayrollController::class, 'leaves'])->name('api.payroll.leaves');
    Route::get('overtime', [PayrollController::class, 'overtime'])->name('api.payroll.overtime');
    Route::get('corrections', [PayrollController::class, 'corrections'])->name('api.payroll.corrections');
    Route::get('punches', [PayrollController::class, 'punches'])->name('api.payroll.punches');
});

// Upcoming events within a look-ahead window (?days= overrides the default).
Route::get('upcoming/leaves', [UpcomingController::class, 'leaves'])->name('api.upcoming.leaves');
Route::get('upcoming/birthdays', [UpcomingController::class, 'birthdays'])->name('api.upcoming.birthdays');
Route::get('upcoming/anniversaries', [UpcomingController::class, 'anniversaries'])->name('api.upcoming.anniversaries');
Route::get('upcoming/holidays', [UpcomingController::class, 'holidays'])->name('api.upcoming.holidays');
