<?php
// front/cron.php
// "Run now" handler: CSRF-checked POST, runs one mapping (same code as the cron),
// then redirects back to the shared settings page.
include('../../../inc/includes.php');

use GlpiPlugin\Grcbridge\Cron;
use GlpiPlugin\Grcbridge\RightDefinition;

// Right check: READ on the config right.
if (!Session::haveRight(RightDefinition::CONFIG, READ)) {
    Html::displayRightError();
    return;
}

// GLPI 11: CheckCsrfListener already validated + consumed the CSRF token before
// this legacy front file ran. We must NOT call Session::checkCSRF() ourselves.

$mappingId = (int) ($_POST['mapping_id'] ?? 0);
if ($mappingId <= 0 || empty($_POST['run'])) {
    Html::back();
    return;

}

$res = Cron::runMappingById($mappingId);

Toolbox::logInFile('grcbridge', sprintf(
    "Run now mapping id=%d: %s\n", $mappingId, $res['message']
));

Session::addMessageAfterRedirect(
    sprintf(__('GRC Bridge: %s — %s', 'grcbridge'), $res['status'], $res['message']),
    false,
    $res['ok'] ? OK : ERROR
);

$web = Plugin::getWebDir('grcbridge');
Html::redirect("$web/front/pgnsuite.settings.php?section=grcbridge");
