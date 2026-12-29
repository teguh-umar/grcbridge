<?php
// front/cvetickets.php
// POST handler of the cve_tickets settings (0.1.5): the ticket category and the requester group. Ids only, never an
// address (WAF rule, hub §0 rule 11). Needs UPDATE on the config right.
include('../../../inc/includes.php');

use GlpiPlugin\Grcbridge\CveTickets;
use GlpiPlugin\Grcbridge\RightDefinition;

Session::checkRight(RightDefinition::CONFIG, UPDATE);   // throws AccessDenied (HTTP 403) without the right

// GLPI 11: CheckCsrfListener already validated + consumed the CSRF token before this legacy front file ran.

$back = Plugin::getWebDir('grcbridge') . '/front/settings.php?section=grcbridge';
if (empty($_POST['save_settings'])) {
    Html::redirect($back);
    return;
}

$error = CveTickets::saveSettings(max(0, (int) ($_POST['itilcategories_id'] ?? 0)), max(0, (int) ($_POST['groups_id'] ?? 0)));
if ($error === '') {
    Session::addMessageAfterRedirect(__('GRC Bridge: ticket settings saved', 'grcbridge'));
} else {
    Session::addMessageAfterRedirect('GRC Bridge: ' . $error, false, ERROR);
}
Html::redirect($back);
