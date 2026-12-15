<?php
// front/coderepo.php
// POST handler of the code_repository list (0.1.0-rc29): which linked GitHub repository an Appliance
// with several should get. Ids only (Appliance id, githubrepos repository id), never an address: a URL
// in a POST field trips the production WAF (hub §0 rule 11). Needs UPDATE on the config right.
include('../../../inc/includes.php');

use GlpiPlugin\Grcbridge\CodeRepository;
use GlpiPlugin\Grcbridge\Guards;
use GlpiPlugin\Grcbridge\RightDefinition;

Session::checkRight(RightDefinition::CONFIG, UPDATE);   // throws AccessDenied (HTTP 403) without the right

// GLPI 11: CheckCsrfListener already validated + consumed the CSRF token before this legacy front file ran.

$back = Plugin::getWebDir('grcbridge') . '/front/settings.php?section=grcbridge';
$appliancesId = (int) ($_POST['appliances_id'] ?? 0);
$reposId = max(0, (int) ($_POST['repos_id'] ?? 0));

if (empty($_POST['choose']) || $appliancesId <= 0) {
    Html::redirect($back);
    return;
}
if (!Guards::sourceClasses('code_repository')['ok']) {
    Session::addMessageAfterRedirect(__('GRC Bridge: githubrepos or grcmanager is not available', 'grcbridge'), false, ERROR);
    Html::redirect($back);
    return;
}

if (CodeRepository::choose($appliancesId, $reposId)) {
    Session::addMessageAfterRedirect(__('GRC Bridge: repository choice saved. It is used for an empty Code repository only.', 'grcbridge'));
} else {
    Session::addMessageAfterRedirect(__('GRC Bridge: that repository is not linked to this Appliance', 'grcbridge'), false, ERROR);
}
Html::redirect($back);
