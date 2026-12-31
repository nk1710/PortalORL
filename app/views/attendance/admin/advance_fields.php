<?php
/** Fields of an advance. $advance has the saved values, or is empty for a new one; after a mistake the typed ones are shown. */
use Attendance\Services\Advances;
use MedCare\Units;
use Portal\Request;
$plain = static fn (?int $paise): string => $paise === null ? '' : str_replace('.00', '', Units::rupees($paise));
$value = static fn (string $key, ?string $saved): string => Request::form($key, $saved ?? '');
?>
<?= field('day', 'Date', $value('day', $advance['day'] ?? $today), ['type' => 'date', 'required' => true, 'max' => $today, 'width' => 'col-6 col-md-3']) ?>
<?= field('amount', 'Advance (₹)', $value('amount', $plain($advance['amount'] ?? null)), ['required' => true, 'inputmode' => 'decimal', 'width' => 'col-6 col-md-3']) ?>
<?= field('monthly', 'Deduct per month (₹)', $value('monthly', $plain($advance['monthly'] ?? null)), ['inputmode' => 'decimal', 'width' => 'col-6 col-md-3', 'help' => 'Empty: everything at once']) ?>
<?= field('from_month', 'Deduct from', $value('from_month', $advance['from_month'] ?? null), ['type' => 'month', 'width' => 'col-6 col-md-3', 'help' => 'Empty: the salary of the month of the date']) ?>
<?= field('reason', 'Reason', $value('reason', $advance['reason'] ?? null), ['required' => true, 'maxlength' => Advances::REASON_LENGTH, 'width' => 'col-12', 'help' => 'Why the advance was taken. It is shown in Excel and on the payslip.']) ?>
