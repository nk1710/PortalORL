<?php
/** Fields of a leave request, for the employee and for the admin. */
use Attendance\Services\Leaves;
use Portal\Request;
?>
<?= choice('kind', 'Kind of leave', Leaves::KINDS, Request::form('kind'), 'col-md-4') ?>
<?= field('from_day', 'First day', Request::form('from_day'), ['type' => 'date', 'required' => true, 'width' => 'col-6 col-md-4']) ?>
<?= field('to_day', 'Last day', Request::form('to_day'), ['type' => 'date', 'width' => 'col-6 col-md-4', 'help' => 'Leave empty for one day.']) ?>
<div class="col-12"><div class="form-check">
  <input class="form-check-input" type="checkbox" id="half_day" name="half_day"<?= checked(Request::has('half_day')) ?>>
  <label class="form-check-label" for="half_day">Only half a day</label></div></div>
<?= field('reason', 'Reason', Request::form('reason'), ['required' => true, 'maxlength' => 300, 'width' => 'col-12']) ?>
