<?php
/** Office or Remote with the distance to the nearest office and a link to the map. $punch */
use Attendance\Services\MobilePunches;
?>
<span class="day-badge day-<?= $punch['place'] === 'OFFICE' ? 'p' : 'mp' ?>"><?= e(MobilePunches::PLACES[$punch['place']] . ' ' . MobilePunches::KINDS[$punch['kind']]) ?></span>
<div class="small text-secondary"><?= e(MobilePunches::distanceLabel($punch['distance'])) ?> from <?= e($punch['office']) ?> (± <?= e(MobilePunches::distanceLabel($punch['accuracy'])) ?>) ·
  <a href="<?= e(MobilePunches::mapLink($punch)) ?>" target="_blank" rel="noopener noreferrer">Map</a></div>
