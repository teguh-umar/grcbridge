<?php

/**
 * GRC Bridge settings entry. Same place as production: Setup > ICT Tools (the shared
 * ConfigTab page, label "ICT Tools" by default).
 *
 * Normal case: delegate to the shared page. If another plugin loaded an older ConfigTab
 * revision first (no displayPage()), that page would fatal; then draw this plugin's
 * section alone under the same Setup breadcrumb instead of failing.
 */

include('../../../inc/includes.php');

Session::checkLoginUser();

$tab = \GlpiPlugin\Berkahsuite\ConfigTab::class;

if (method_exists($tab, 'displayPage')) {
    $tab::displayPage();
    return;
}

if (!Session::haveRight(\GlpiPlugin\Grcbridge\RightDefinition::CONFIG, READ)) {
    Html::displayRightError();
}

$label = method_exists($tab, 'label') ? $tab::label() : 'ICT Tools';
Html::header($label, '', 'config', strtolower($tab));
\GlpiPlugin\Grcbridge\ConfigSection::render();
Html::footer();
