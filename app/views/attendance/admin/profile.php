<?php
use Attendance\Branches;
use Attendance\Services\Documents;
use Attendance\Services\Employees;
use Attendance\Services\MasterData;
use MedCare\Clock;
$id = $employee['id'];
$hasLeft = MasterData::hasLeft($employee);
$address = static fn (string $place): string => implode(' – ', array_filter([$employee["{$place}_address"], $employee["{$place}_pin"]]));
$kinds = array_column($documents, null, 'kind');
$photo = array_values(array_filter($documents, static fn (array $row): bool => $row['kind'] === Documents::PHOTO))[0] ?? null;
$missing = array_diff_key(array_intersect_key(Documents::KINDS, array_flip([Documents::PHOTO, 'AADHAAR', 'PAN', 'BANK'])), $kinds);
$groups = [
    'Work' => ['Employee ID' => $employee['code'], 'Biometric ID' => $employee['device_code'], 'Department' => $employee['department'],
        'Designation' => $employee['designation'], 'Unit' => Branches::label($employee['branch']),
        'Joining date' => Clock::displayDate($employee['joined_on']), 'Last working day' => Clock::displayDate($employee['left_on']),
        'Employment' => Employees::employmentLabel($employee), 'Payroll status' => $employee['payroll_status'], 'Weekly day off' => Employees::WEEK_OFF[$employee['week_off']], 'Monthly off' => Employees::monthlyOffLabel($employee), 'Assets' => $employee['assets']],
    'Person' => ['Gender' => $employee['gender'], 'Date of birth' => Clock::displayDate($employee['born_on']),
        "Father's name" => $employee['father_name'], 'Spouse name' => $employee['spouse_name'], 'Phone' => $employee['phone'],
        'E-mail' => $employee['email'], 'Permanent address' => $address('permanent'), 'Current address' => $address('current')],
    'IDs and bank' => ['Aadhaar number' => trim(chunk_split($employee['aadhaar'], 4, ' ')), 'PAN' => $employee['pan'],
        'UAN (PF)' => $employee['uan'], 'ESIC number' => $employee['esi_no'], 'Bank' => $employee['bank_name'],
        'Account number' => $employee['bank_account'], 'IFSC' => $employee['bank_ifsc']],
    'Salary and leave' => ['Salary per month' => $salary ? html_entity_decode(money($salary['gross'])) : '',
        'PF / ESIC' => ($employee['has_pf'] ? 'PF yes' : 'PF no') . ', ' . ($employee['has_esi'] ? 'ESIC yes' : 'ESIC no'),
        'Paid leave left' => days($leave) . ' days', 'Remarks' => $employee['remarks']],
];
?>
<div class="page-head profile-head">
  <?php if ($photo): ?><img class="profile-photo" src="<?= hr_url("/admin/documents/{$photo['id']}") ?>" alt="Photo of <?= e($employee['name']) ?>">
  <?php else: ?><span class="profile-photo is-empty" aria-hidden="true"><?= e(mb_strtoupper(mb_substr(Employees::nameKey($employee['name']), 0, 1))) ?></span><?php endif ?>
  <div class="flex-grow-1"><h1><?= e($employee['name']) ?></h1>
    <span class="text-secondary"><?= e(implode(' · ', array_filter([$employee['code'], $employee['designation'], $employee['department'], Branches::label($employee['branch'])]))) ?></span>
    <span class="badge text-bg-<?= $hasLeft ? 'secondary' : 'success' ?> ms-1"><?= $hasLeft ? 'Left' : 'Working' ?></span></div>
  <div class="d-flex gap-2 flex-wrap no-print">
    <a class="btn btn-primary" href="<?= hr_url("/admin/employees/$id") ?>">Edit details</a>
    <a class="btn btn-outline-primary" href="<?= hr_url("/admin/attendance/$id") ?>">Attendance</a>
    <a class="btn btn-outline-primary" href="#documents">Documents</a>
    <a class="btn btn-outline-primary" href="<?= hr_url('/admin/master') ?>">All employees</a></div></div>
<div class="row g-3">
  <?php foreach ($groups as $title => $rows): ?>
  <div class="col-lg-6"><div class="panel h-100"><h2><?= e($title) ?></h2>
    <table class="table table-sm profile-table mb-0"><?php foreach ($rows as $label => $value): ?><tr><td class="text-secondary"><?= e($label) ?></td><td><?= $value === '' ? '<span class="text-secondary">–</span>' : e($value) ?></td></tr><?php endforeach ?></table></div></div>
  <?php endforeach ?>
</div>
<div class="panel mt-3" id="documents">
  <h2>Documents</h2>
  <?php if ($missing): ?><p class="text-secondary">Not uploaded yet: <?= e(implode(', ', $missing)) ?>.</p><?php endif ?>
  <?php if ($documents): ?>
  <div class="documents">
    <?php foreach ($documents as $document): $open = hr_url("/admin/documents/{$document['id']}"); $title = Documents::KINDS[$document['kind']] ?? 'Document'; ?>
    <div class="document">
      <a class="document-view" href="<?= $open ?>" target="_blank" rel="noopener"><?php if ($document['type'] === 'pdf'): ?><span>PDF</span><?php else: ?><img src="<?= $open ?>" alt="<?= e($title) ?>" loading="lazy"><?php endif ?></a>
      <strong><?= e($title) ?></strong>
      <?php if ($document['note'] !== ''): ?><div class="small"><?= e($document['note']) ?></div><?php endif ?>
      <div class="small text-secondary"><?= show_date($document['created_at']) ?> by <?= e($document['username']) ?>, <?= max(1, intdiv($document['size'], 1024)) ?> KB</div>
      <div class="d-flex gap-2 mt-1 no-print"><a class="btn btn-sm btn-outline-primary" href="<?= $open ?>" target="_blank" rel="noopener">Open</a>
        <a class="btn btn-sm btn-outline-primary" href="<?= $open ?>?download=1">Download</a>
        <form method="post" action="<?= $open ?>/delete" data-confirm="<?= e("Delete this document ($title)? It cannot be brought back.") ?>"><?= csrf() ?><button class="btn btn-sm btn-outline-danger">Delete</button></form></div>
    </div>
    <?php endforeach ?>
  </div>
  <?php endif ?>
  <form method="post" action="<?= hr_url("/admin/master/$id/documents") ?>" enctype="multipart/form-data" class="row g-3 align-items-end mt-1 no-print"><?= csrf() ?>
    <?= choice('kind', 'Upload', Documents::KINDS, $photo ? 'AADHAAR' : Documents::PHOTO, 'col-md-3') ?>
    <div class="col-md-4"><label class="form-label required" for="files">Files</label><input class="form-control" type="file" id="files" name="files[]" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple required></div>
    <?= field('note', 'Note', '', ['maxlength' => 100, 'width' => 'col-md-3', 'placeholder' => 'Optional']) ?>
    <div class="col-md-2"><button class="btn btn-primary w-100">Upload</button></div>
    <div class="col-12 form-text mt-1">Photos (JPG, PNG, WEBP) or PDF, up to <?= Documents::MAX_MB ?> MB each. You can choose several files at once, such as both sides of a card. Only admins can see them.</div>
  </form>
</div>
