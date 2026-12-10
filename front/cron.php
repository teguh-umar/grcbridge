<?php
// front/cron.php
// POST handler of the GRC Bridge section: "Save" (KRI mapping + Active) and "Run now"
// (same code as the cron). Both need UPDATE on the config right: Run now writes a value
// into grcmanager, so READ alone is not enough.
include('../../../inc/includes.php');

use GlpiPlugin\Grcbridge\Cron;
use GlpiPlugin\Grcbridge\Guards;
use GlpiPlugin\Grcbridge\RightDefinition;

Session::checkRight(RightDefinition::CONFIG, UPDATE);   // throws AccessDenied (HTTP 403) without the right

// GLPI 11: CheckCsrfListener already validated + consumed the CSRF token before
// this legacy front file ran. We must NOT call Session::checkCSRF() ourselves.

$mappingId = (int) ($_POST['mapping_id'] ?? 0);
$web       = Plugin::getWebDir('grcbridge');
$back      = "$web/front/settings.php?section=grcbridge";

if ($mappingId <= 0 || (empty($_POST['run']) && empty($_POST['save']))) {
    Html::redirect($back);
    return;
}

global $DB;
$mapping = $DB->request(['FROM' => 'glpi_plugin_grcbridge_mappings', 'WHERE' => ['id' => $mappingId]])->current();
if (!$mapping) {
    Session::addMessageAfterRedirect(__('GRC Bridge: mapping not found', 'grcbridge'), false, ERROR);
    Html::redirect($back);
    return;
}

if (!empty($_POST['save'])) {
    $kriId  = max(0, (int) ($_POST['kri_id'] ?? 0));
    $active = !empty($_POST['is_active']) ? 1 : 0;
    $error  = '';

    if (in_array($mapping['source'], Guards::NO_KRI_SOURCES, true)) {
        $kriId = 0; // feeds grcmanager directly, no KRI; Active is allowed without one
    } elseif ($kriId > 0) {
        $kri = null;
        if (Plugin::isPluginActive('grcmanager') && class_exists('\GlpiPlugin\Grcmanager\RiskIndicator')) {
            $kri = $DB->request([
                'SELECT' => ['id', 'source', 'is_active'],
                'FROM'   => \GlpiPlugin\Grcmanager\RiskIndicator::getTable(),
                'WHERE'  => ['id' => $kriId],
            ])->current();
        }
        if (!$kri) {
            $error = sprintf(__('KRI #%d does not exist (or grcmanager is not active)', 'grcbridge'), $kriId);
        } elseif ((string) $kri['source'] !== 'manual') {
            $error = sprintf(__('KRI #%d is not a manual KRI', 'grcbridge'), $kriId);
        } elseif ((int) $kri['is_active'] !== 1) {
            $error = sprintf(__('KRI #%d is inactive', 'grcbridge'), $kriId);
        }
    } else {
        $active = 0; // nothing to feed: cannot be active
    }

    if ($error !== '') {
        Session::addMessageAfterRedirect('GRC Bridge: ' . $error, false, ERROR);
    } else {
        $DB->update('glpi_plugin_grcbridge_mappings', [
            'kri_id'   => $kriId,
            'is_active' => $active,
            'date_mod' => date('Y-m-d H:i:s'),
        ], ['id' => $mappingId]);
        Toolbox::logInFile('grcbridge', sprintf(
            "Save mapping id=%d source=%s kri_id=%d active=%d\n", $mappingId, $mapping['source'], $kriId, $active
        ));
        Session::addMessageAfterRedirect(__('GRC Bridge: mapping saved', 'grcbridge'), false, INFO);
    }
    Html::redirect($back);
    return;
}

// Run now: runs the SAVED mapping.
$res = Cron::runMappingById($mappingId);

Toolbox::logInFile('grcbridge', sprintf(
    "Run now mapping id=%d: %s\n", $mappingId, $res['message']
));

Session::addMessageAfterRedirect(
    sprintf(__('GRC Bridge: %s — %s', 'grcbridge'), $res['status'], $res['message']),
    false,
    $res['ok'] ? INFO : ERROR
);

Html::redirect($back);
