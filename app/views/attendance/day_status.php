<?php
/** The status of a day with its remarks. $result */
use Attendance\Services\Days;
$remarks = [];
if ($result['holiday'] !== '') { $remarks[] = $result['holiday']; }
if ($result['late']) { $remarks[] = 'Late by ' . hours($result['late']); }
if ($result['early']) { $remarks[] = 'Left early by ' . hours($result['early']); }
if ($result['correction']) { $remarks[] = 'Corrected: ' . $result['correction']['reason']; }
?>
<?php if ($result['status'] !== ''): ?><span class="day-badge day-<?= strtolower($result['status']) ?>"><?= e(Days::LABELS[$result['status']]) ?></span><?php endif ?>
<?php if ($remarks): ?><span class="small text-secondary ms-1"><?= e(implode(' · ', $remarks)) ?></span><?php endif ?>
