<?php
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\Payroll;
use MedCare\Units;
use Portal\Request;
$value = static fn (string $key, ?string $saved = null): string => Request::form($key, $saved ?? (string) $settings[$key]);
$percent = static fn (string $key, string $label, string $help = ''): string => field($key, $label, $value($key, Units::formatRate($settings[$key])),
    ['required' => true, 'inputmode' => 'decimal', 'help' => $help]);
$number = static fn (string $key, string $label, string $help = ''): string => field($key, $label, $value($key), ['type' => 'number', 'min' => 0, 'required' => true, 'help' => $help]);
$months = array_map(static fn (int $month): string => date('F', mktime(0, 0, 0, $month, 1)), array_combine(range(1, 12), range(1, 12)));
?>
<div class="page-head"><h1>Settings</h1><a class="btn btn-outline-primary" href="<?= hr_url('/admin/backup') ?>">Download backup</a></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <h2>General</h2>
  <div class="row g-3">
    <?= field('company_name', 'Company name on payslips', $value('company_name'), ['required' => true, 'maxlength' => 60, 'width' => 'col-md-8']) ?>
    <?= field('employee_prefix', 'Letters of new employee IDs', $value('employee_prefix'), ['maxlength' => 8, 'help' => 'ORL gives ORL001, ORL002 …']) ?>
  </div>
  <h2 class="mt-4">Attendance</h2>
  <div class="row g-3">
    <?= choice('week_off', 'Weekly day off of new employees', Employees::WEEK_OFF, $value('week_off'), help: 'Can be changed for each employee. The roster can move the day off in a week.') ?>
    <?= $number('grace_minutes', 'Minutes allowed to be late') ?>
    <?= $number('lates_per_half_day', 'Late days that cost half a day', '3 means: every 3 late days cost half a day. 0 means no cut.') ?>
    <?= choice('count_days', 'What is a full day', Days::COUNTED_BY, $value('count_days'), help: 'With the time, a day with only one punch counts as absent until it is corrected.') ?>
    <?= $number('full_day_percent', 'Full day from (% of the shift)', 'Only when the time decides. 75% of a 6 hour shift are 4:30 hours.') ?>
    <?= $number('half_day_percent', 'Half day from (% of the shift)', 'Only when the time decides. Less than this counts as absent.') ?>
  </div>
  <h2 class="mt-4">Attendance on the phone</h2>
  <div class="row g-3">
    <?= field('office_name', 'Office', $value('office_name'), ['required' => true, 'maxlength' => 100, 'width' => 'col-md-8']) ?>
    <?= $number('office_radius', 'Radius in metres', 'Closer than this is Office, everything else is Remote') ?>
    <?= field('office_latitude', 'Latitude', $value('office_latitude'), ['required' => true, 'inputmode' => 'decimal', 'help' => 'In Google Maps, press long on the hospital: the first number']) ?>
    <?= field('office_longitude', 'Longitude', $value('office_longitude'), ['required' => true, 'inputmode' => 'decimal', 'help' => 'The second number']) ?>
    <div class="col-md-4 d-flex align-items-center"><a href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode("{$settings['office_latitude']},{$settings['office_longitude']}")) ?>" target="_blank" rel="noopener noreferrer">Check the saved place on the map</a></div>
  </div>
  <h2 class="mt-4">Paid leave</h2>
  <div class="row g-3">
    <?= field('leave_per_month', 'Days per month', $value('leave_per_month', days($settings['leave_per_month'])), ['required' => true, 'inputmode' => 'decimal', 'help' => '1.5 per month are 18 per year']) ?>
    <?= $number('leave_wait_months', 'Months after joining without leave') ?>
    <?= choice('leave_backdated', 'Leave of these first months', ['0' => 'Is not given', '1' => 'Is given at once afterwards'], $value('leave_backdated')) ?>
    <?= choice('leave_year_start', 'The leave year starts in', $months, $value('leave_year_start')) ?>
    <?= field('leave_carry', 'Days that can be kept for the next year', $value('leave_carry', days($settings['leave_carry'])), ['required' => true, 'inputmode' => 'decimal', 'help' => '0 means that unused leave lapses']) ?>
    <?= choice('leave_adjusts', 'Absent days', ['1' => 'Use up the leave that is left', '0' => 'Are not paid without a leave request'], $value('leave_adjusts'), help: 'For one employee, it can be changed on the page Leave of the month') ?>
    <?= field('leave_adjusts_from', 'Use up leave from', $value('leave_adjusts_from'), ['type' => 'month', 'required' => true, 'help' => 'Absent days of earlier months stay as they are']) ?>
  </div>
  <h2 class="mt-4">Salary</h2>
  <div class="row g-3">
    <?= choice('salary_days', 'One day of salary is the gross divided by', Payroll::SALARY_DAYS, $value('salary_days')) ?>
    <?= $number('off_work_percent', 'Extra pay for work on a day off or holiday (%)', '0: nothing extra, 100: one more day, 200: double') ?>
    <?= $percent('basic_rate', 'Basic (% of gross)', 'Used when no basic salary is entered') ?>
    <?= $percent('hra_rate', 'HRA (% of basic)', 'The rest of the gross is the special allowance') ?>
    <?= field('pf_esi_from', 'PF and ESIC from', $value('pf_esi_from'), ['type' => 'month', 'required' => true, 'help' => 'Nothing is deducted in earlier months']) ?>
    <?= $percent('pf_rate', 'PF, employee and employer each (% of basic)') ?>
    <?= field('pf_ceiling', 'PF only up to this basic (₹)', $value('pf_ceiling', Units::rupees($settings['pf_ceiling'])), ['required' => true, 'inputmode' => 'decimal', 'help' => '12% of ₹25,000 are ₹3,000']) ?>
    <?= $percent('esi_employee_rate', 'ESIC of the employee (% of gross)') ?>
    <?= $percent('esi_employer_rate', 'ESIC of the employer (% of gross)') ?>
    <?= field('esi_limit', 'ESIC up to this gross (₹)', $value('esi_limit', Units::rupees($settings['esi_limit'])), ['required' => true, 'inputmode' => 'decimal']) ?>
  </div>
  <button class="btn btn-primary mt-4">Save settings</button>
  <p class="form-text mt-2 mb-0">Final months do not change. The salary of this and the last month and the leave balances follow the new rules at once.</p>
</form>
