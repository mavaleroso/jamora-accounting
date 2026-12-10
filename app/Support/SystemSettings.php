<?php

namespace App\Support;

use App\Models\SystemSetting;

/**
 * Company-wide policy the owner changes in Admin › System Settings. A setting never saved there falls
 * back to its default in config. Bound as a scoped singleton, so the table is read once per request / job.
 */
class SystemSettings
{
    /** setting key => config key holding its default */
    public const DEFAULTS = [
        'overtime.break_minutes' => 'people.timekeeping.ot_break_minutes',
        'overtime.ceiling' => 'people.timekeeping.ot_ceiling',
        'leave.min_notice_days' => 'people.leave.min_notice_days',
        'leave.notice_leave_types' => 'people.leave.notice_leave_types',
        'leave.long_leave_days' => 'people.leave.long_leave_days',
        'leave.long_leave_notice_days' => 'people.leave.long_leave_notice_days',
        'accounting.approve_source_documents' => 'accounting.approve_source_documents',
        'accounting.regular_discount_approval_threshold_pct' => 'accounting.regular_discount_approval_threshold_pct',
        'payroll.contribution_schedule' => 'people.payroll.contribution_schedule',
        'payroll.philhealth_mode' => 'people.payroll.philhealth_mode',
    ];

    /** @var array<string, mixed>|null */
    private ?array $stored = null;

    public function get(string $key): mixed
    {
        $this->stored ??= SystemSetting::query()->pluck('value', 'key')->all();

        return array_key_exists($key, $this->stored) ? $this->stored[$key] : config(self::DEFAULTS[$key]);
    }

    /**
     * Save settings, keeping who changed them.
     *
     * @param  array<string, mixed>  $values
     * @return list<string> the keys whose value changed
     */
    public function put(array $values, ?int $userId = null): array
    {
        $changed = array_keys(array_filter($values, fn ($value, $key) => $this->get($key) !== $value, ARRAY_FILTER_USE_BOTH));

        foreach ($values as $key => $value) {
            SystemSetting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $userId]);
        }
        $this->stored = null;

        return $changed;
    }

    /** Unpaid break between the end of regular hours and the start of overtime. */
    public function overtimeBreakMinutes(): int
    {
        return max(0, (int) $this->get('overtime.break_minutes'));
    }

    /** Time of day ("H:i") overtime stops counting, or null for no ceiling. */
    public function overtimeCeiling(): ?string
    {
        $ceiling = $this->get('overtime.ceiling');

        return filled($ceiling) ? (string) $ceiling : null;
    }

    /** Days ahead leave of the covered types must be filed. */
    public function leaveNoticeDays(): int
    {
        return max(0, (int) $this->get('leave.min_notice_days'));
    }

    /** Filings of the covered types spanning more than this many consecutive days need the longer notice. */
    public function longLeaveDays(): int
    {
        return max(1, (int) $this->get('leave.long_leave_days'));
    }

    /** Days ahead a long filing (longLeaveDays) of the covered types must be filed. */
    public function longLeaveNoticeDays(): int
    {
        return max(0, (int) $this->get('leave.long_leave_notice_days'));
    }

    /** Whether entries from source documents wait for approval before they reach the ledger. */
    public function approveSourceDocuments(): bool
    {
        return (bool) $this->get('accounting.approve_source_documents');
    }

    /** Regular discount percentage above which owner approval is required on a sales invoice line. */
    public function regularDiscountApprovalThresholdPct(): float
    {
        return max(0.0, (float) $this->get('accounting.regular_discount_approval_threshold_pct'));
    }

    /** Semi-monthly statutory contribution schedule: "second_cutoff" or "split". */
    public function payrollContributionSchedule(): string
    {
        $val = (string) $this->get('payroll.contribution_schedule');

        return in_array($val, ['second_cutoff', 'split'], true) ? $val : 'second_cutoff';
    }

    /** PhilHealth computation mode: "fixed_250" or "statutory_5pct". */
    public function payrollPhilhealthMode(): string
    {
        $val = (string) $this->get('payroll.philhealth_mode');

        return in_array($val, ['fixed_250', 'statutory_5pct'], true) ? $val : 'fixed_250';
    }

    /**
     * Codes of the leave types the company notice covers (leave that can be planned).
     *
     * @return list<string>
     */
    public function leaveNoticeTypes(): array
    {
        return array_values(array_map('strval', (array) $this->get('leave.notice_leave_types')));
    }
}
