<?php
use Attendance\Month;
use Attendance\Services\Days;
use Attendance\Services\Employees;
use Attendance\Services\MasterData;
use Attendance\Services\Shifts;
use Attendance\Branches;
use MedCare\Units;
use Portal\Request;
$isNew = $id === null;
$sundays = Days::monthlyOffs(['joined_on' => '', 'left_on' => null, 'monthly_offs' => null], Month::current());
?>
<div class="page-head"><h1><?= $isNew ? 'New employee' : e($employee['name']) ?></h1>
  <?php if (!$isNew): ?><div class="d-flex gap-2"><a class="btn btn-outline-primary" href="<?= hr_url("/admin/master/$id") ?>">Profile and documents</a>
    <a class="btn btn-outline-primary" href="<?= hr_url("/admin/attendance/$id") ?>">Attendance</a></div><?php endif ?></div>
<form method="post" class="panel">
  <?= csrf() ?>
  <h2>Person and work</h2>
  <div class="row g-3">
    <?= field('name', 'Name', $employee['name'], ['required' => true, 'maxlength' => 100]) ?>
    <?= field('code', 'Employee ID', $employee['code'], ['required' => true, 'maxlength' => 20, 'help' => 'Works for the login, like the name and the mobile number']) ?>
    <?= field('device_code', 'Biometric ID', $employee['device_code'], ['maxlength' => 30, 'help' => 'The number of the employee in the biometric machine']) ?>
    <?= choice('branch', 'Branch', ['' => 'Not entered'] + Branches::ALL, $employee['branch']) ?>
    <div class="col-md-4"><label class="form-label required" for="department_id">Department</label>
      <select class="form-select" id="department_id" name="department_id" required data-department><option value="">Please choose</option>
        <?php foreach ($departments as $key => $label): ?><option value="<?= $key ?>"<?= selected((string) $key === (string) $employee['department_id']) ?>><?= e($label) ?></option><?php endforeach ?>
        <option value="new"<?= selected($employee['department_id'] === 'new') ?>>+ Add a new department</option></select>
      <input class="form-control mt-2" id="new_department" name="new_department" value="<?= e(Request::form('new_department')) ?>" maxlength="<?= Shifts::DEPARTMENT_LENGTH ?>" placeholder="Name of the new department" aria-label="Name of the new department"<?= $employee['department_id'] === 'new' ? '' : ' hidden' ?>></div>
    <?= field('designation', 'Designation', $employee['designation'], ['maxlength' => 100]) ?>
    <?= choice('supervisor_id', 'Supervisor', ['' => 'Only the admins'] + array_combine(array_column($supervisors, 'id'), array_map(static fn (array $row): string => "{$row['name']} ({$row['code']})" . ($row['has_left'] ? ', has left' : ''), $supervisors)), $employee['supervisor_id'], help: 'Approves check-ins and leave, and corrects the attendance') ?>
    <?= choice('employment', 'Full time or part time', Employees::EMPLOYMENT, $employee['employment'], help: 'This is printed on the payslip.' . ($usual[0] ? " The punches of the last {$usual[0]} days show " . hours($usual[1]) . ' hours a day.' : '')) ?>
    <?= field('daily_hours', 'Agreed hours per day', Request::form('daily_hours', $employee['daily_minutes'] === null ? '' : (string) round($employee['daily_minutes'] / 60, 2)), ['inputmode' => 'decimal', 'maxlength' => 5, 'data-only' => 'PART', 'data-of' => 'employment', 'help' => 'Only for part time, such as 4 or 4.5']) ?>
    <div class="col-md-4"><label class="form-label" for="shift_id">Usual shift</label>
      <select class="form-select" id="shift_id" name="shift_id"><option value="0">Changes: choose by the first punch</option>
        <?php foreach ($shifts as $key => $shift): if (!$shift['active'] && (string) $key !== (string) $employee['shift_id']) { continue; } ?>
        <option value="<?= $key ?>" data-department="<?= $shift['department_id'] ?>"<?= selected((string) $key === (string) $employee['shift_id']) ?>><?= e($shift['department'] . ': ' . Shifts::label($shift)) ?></option><?php endforeach ?></select></div>
    <?= choice('week_off', 'Weekly day off', Employees::WEEK_OFF, $employee['week_off']) ?>
    <?= field('monthly_offs', 'Monthly off (days)', $employee['monthly_offs'], ['type' => 'number', 'min' => 0, 'max' => 31, 'placeholder' => $sundays, 'help' => "Empty: as many as the month has Sundays, $sundays in " . Month::name(Month::current()) . '. A number, such as 2, counts in every month. For one month only, use the salary table.']) ?>
    <?= field('joined_on', 'Joining date', $employee['joined_on'], ['type' => 'date', 'required' => true]) ?>
    <?php if (!$isNew): ?><?= field('left_on', 'Last working day', $employee['left_on'], ['type' => 'date', 'help' => 'Only when the employee leaves']) ?><?php endif ?>
    <?= field('payroll_status', 'Payroll status', $employee['payroll_status'], ['maxlength' => MasterData::LENGTHS['payroll_status']]) ?>
  </div>
  <h2 class="mt-4">Personal data</h2>
  <div class="row g-3">
    <?= choice('gender', 'Gender', Employees::GENDERS, $employee['gender']) ?>
    <?= field('born_on', 'Date of birth', $employee['born_on'], ['type' => 'date']) ?>
    <?= field('phone', 'Mobile', $employee['phone'], ['inputmode' => 'tel', 'help' => 'For the login. If it is empty, the employee enters it at the first login.']) ?>
    <?= field('email', 'E-mail', $employee['email'], ['type' => 'email', 'maxlength' => 100]) ?>
    <?= field('father_name', "Father's name", $employee['father_name'], ['maxlength' => 100]) ?>
    <?= field('spouse_name', 'Spouse name', $employee['spouse_name'], ['maxlength' => 100]) ?>
    <?= field('permanent_address', 'Permanent address', $employee['permanent_address'], ['maxlength' => 300, 'width' => 'col-md-9']) ?>
    <?= field('permanent_pin', 'PIN', $employee['permanent_pin'], ['maxlength' => 7, 'inputmode' => 'numeric', 'width' => 'col-md-3']) ?>
    <?= field('current_address', 'Current address', $employee['current_address'], ['maxlength' => 300, 'width' => 'col-md-9']) ?>
    <?= field('current_pin', 'PIN', $employee['current_pin'], ['maxlength' => 7, 'inputmode' => 'numeric', 'width' => 'col-md-3']) ?>
    <?= field('aadhaar', 'Aadhaar number', $employee['aadhaar'], ['maxlength' => 14, 'autocomplete' => 'off', 'help' => '12 digits']) ?>
    <?= field('pan', 'PAN', $employee['pan'], ['maxlength' => 10, 'autocomplete' => 'off', 'help' => 'Such as ABCDE1234F']) ?>
  </div>
  <?php if ($isNew): ?>
  <h2 class="mt-4">Salary per month</h2>
  <div class="row g-3">
    <?= field('gross', 'Gross', Request::form('gross'), ['required' => true, 'inputmode' => 'decimal']) ?>
    <?= field('basic', 'Basic', Request::form('basic'), ['inputmode' => 'decimal', 'help' => 'Leave empty for ' . Units::formatRate($settings['basic_rate']) . '% of the gross']) ?>
  </div>
  <?php endif ?>
  <h2 class="mt-4">PF, ESIC and bank</h2>
  <div class="row g-3">
    <div class="col-md-4 d-flex align-items-end gap-4">
      <div class="form-check"><input class="form-check-input" type="checkbox" id="has_pf" name="has_pf"<?= checked((bool) $employee['has_pf']) ?>><label class="form-check-label" for="has_pf">PF</label></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" id="has_esi" name="has_esi"<?= checked((bool) $employee['has_esi']) ?>><label class="form-check-label" for="has_esi">ESIC up to <?= money($settings['esi_limit']) ?></label></div></div>
    <?= field('uan', 'UAN', $employee['uan'], ['maxlength' => 20, 'inputmode' => 'numeric']) ?>
    <?= field('esi_no', 'ESIC number', $employee['esi_no'], ['maxlength' => 20, 'inputmode' => 'numeric']) ?>
    <?= field('bank_name', 'Bank name', $employee['bank_name'], ['maxlength' => 100]) ?>
    <?= field('bank_account', 'Bank account', $employee['bank_account'], ['maxlength' => 30, 'autocomplete' => 'off']) ?>
    <?= field('bank_ifsc', 'IFSC', $employee['bank_ifsc'], ['maxlength' => 11]) ?>
  </div>
  <h2 class="mt-4">Paid leave</h2>
  <?php if ($isNew): ?>
  <div class="row g-3"><?= field('leave_balance', 'Balance in days', Request::form('leave_balance'), ['inputmode' => 'decimal', 'width' => 'col-md-6', 'help' => 'Only for somebody who already works here: what is left now, with the leave of ' . Month::name(Month::current()) . '. Empty counts from the joining date.']) ?></div>
  <?php else: ?><p class="mb-0">Left now: <strong><?= days($balance) ?> days</strong>. It can be changed in the <a href="<?= hr_url('/admin/leave/' . Month::current()) ?>">leave register</a>.</p><?php endif ?>
  <h2 class="mt-4">Other</h2>
  <div class="row g-3">
    <?= field('assets', 'Assets', $employee['assets'], ['maxlength' => 300, 'width' => 'col-md-6', 'help' => 'Such as a laptop, a SIM card or keys']) ?>
    <?= field('remarks', 'Remarks', $employee['remarks'], ['maxlength' => 500, 'width' => 'col-md-6']) ?>
  </div>
  <?php if (!$isNew): ?><div class="form-check mt-4"><input class="form-check-input" type="checkbox" id="login_active" name="login_active"<?= checked((bool) $employee['login_active']) ?>><label class="form-check-label" for="login_active">May log in to the employee portal. The login ends by itself after the last working day.</label></div><?php endif ?>
  <button class="btn btn-primary mt-4"><?= $isNew ? 'Add employee' : 'Save' ?></button>
</form>
<?php if (!$isNew):
  $editMonth = Request::query('salary');
  $editRow = null;
  foreach ($salaries as $s) { if ($s['from_month'] === $editMonth) { $editRow = $s; break; } }
  $plain = static fn (int $paise): string => rtrim(rtrim(number_format($paise / 100, 2, '.', ''), '0'), '.');
?>
<div class="row g-3">
  <div class="col-lg-8"><form method="post" id="salaryform" action="<?= hr_url("/admin/employees/$id/salary") ?>" class="panel h-100"><?= csrf() ?>
    <h2>Salary per month</h2>
    <p class="text-secondary">The salary stays the same every month until you change it. For a raise, choose its first month and enter the new amount. To correct an entry, click <strong>Edit</strong> on its row.</p>
    <table class="table"><thead><tr><th>From</th><th class="num">Gross</th><th class="num">Basic</th><th></th></tr></thead>
      <?php foreach ($salaries as $salary): ?><tr<?= $salary['from_month'] === $editMonth ? ' class="table-active"' : '' ?>><td><?= e(Month::name($salary['from_month'])) ?></td><td class="num"><?= money($salary['gross']) ?></td><td class="num"><?= money($salary['basic']) ?></td><td class="text-end"><a href="<?= e(hr_url("/admin/employees/$id", ['salary' => $salary['from_month']])) ?>#salaryform">Edit</a></td></tr><?php endforeach ?></table>
    <div class="row g-3 align-items-end">
      <?= field('from_month', $editRow ? 'Salary of' : 'New salary from', Request::form('from_month', $editMonth ?: Month::current()), ['type' => 'month', 'required' => true, 'width' => 'col-6 col-md-4']) ?>
      <?= field('gross', 'Gross', Request::form('gross', $editRow ? $plain($editRow['gross']) : ''), ['required' => true, 'inputmode' => 'decimal', 'width' => 'col-6 col-md-3']) ?>
      <?= field('basic', 'Basic', Request::form('basic', $editRow ? $plain($editRow['basic']) : ''), ['inputmode' => 'decimal', 'width' => 'col-6 col-md-3', 'placeholder' => Units::formatRate($settings['basic_rate']) . '%']) ?>
      <div class="col-6 col-md-2"><button class="btn btn-primary w-100"><?= $editRow ? 'Update' : 'Save' ?></button></div>
    </div></form></div>
  <div class="col-lg-4"><form method="post" action="<?= hr_url("/admin/employees/$id/login") ?>" class="panel h-100"<?= $employee['password_hash'] === null ? '' : ' data-confirm="Make a new password? The old one stops working."' ?>><?= csrf() ?>
    <h2>Login</h2>
    <p class="text-secondary"><?= $employee['password_hash'] === null ? 'This employee has no login yet.' : 'If the password is forgotten, make a new one here. It is the first name in small letters again.' ?></p>
    <button class="btn btn-outline-primary"><?= $employee['password_hash'] === null ? 'Create login' : 'New password' ?></button></form></div>
</div>
<?php endif ?>
