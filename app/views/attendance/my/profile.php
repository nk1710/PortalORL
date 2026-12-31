<?php
use Attendance\Services\Employees;
use Attendance\Branches;
use MedCare\Clock;
$rows = ['Employee ID' => $employee['code'], 'Name' => $employee['name'], 'Branch' => Branches::label($employee['branch']),
    'Department' => $employee['department'], 'Designation' => $employee['designation'], 'Employment' => Employees::employmentLabel($employee), 'Joining date' => Clock::displayDate($employee['joined_on']),
    'Weekly day off' => Employees::WEEK_OFF[$employee['week_off']], 'Monthly off' => Employees::monthlyOffLabel($employee), 'Mobile' => $employee['phone'], 'UAN (PF)' => $employee['uan'],
    'ESIC number' => $employee['esi_no'], 'Bank account' => $employee['bank_account'], 'IFSC' => $employee['bank_ifsc']];
?>
<div class="page-head"><h1>My details</h1></div>
<div class="panel">
  <table class="table mb-2"><?php foreach ($rows as $label => $value): ?>
    <tr><td class="text-secondary"><?= e($label) ?></td><td><?= e($value === '' ? '–' : $value) ?></td></tr><?php endforeach ?></table>
  <p class="form-text mb-0">Is something wrong? Please tell the admin.</p>
</div>
