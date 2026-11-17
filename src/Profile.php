<?php
// src/Profile.php
//
// "GRC Bridge" rights tab on the core Setup > Profiles form, so an administrator can give the
// settings right without writing to the database. Same pattern as the other suite plugins.
// The form posts to core front/profile.form.php: Profile::prepareInputForUpdate() already loops over
// every right in ProfileRight::getAllPossibleRights() (ours is there after install) and persists it.
// No handler of our own, no manual CSRF (Html::closeForm() emits the token; core validates it).
namespace GlpiPlugin\Grcbridge;

use CommonGLPI;
use Html;

class Profile extends \Profile
{
    public static function getTypeName($nb = 0)
    {
        return __('GRC Bridge', 'grcbridge');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof \Profile && (int) $item->getID() > 0 && $withtemplate === 0) {
            return self::createTabEntry(self::getTypeName(), 0, $item::class, 'ti ti-arrows-exchange');
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof \Profile && (int) $item->getID() > 0) {
            (new self())->showRightsForm((int) $item->getID());
        }
        return true;
    }

    public function showRightsForm(int $profiles_id): void
    {
        $profile = new \Profile();
        if (!$profile->getFromDB($profiles_id)) {
            return;
        }

        $canedit = self::canUpdate();

        $rights = [];
        foreach (RightDefinition::names() as $name) {
            $rights[] = [
                'itemtype' => '',
                'rights'   => RightDefinition::rightsMatrix($name),
                'label'    => __('Settings, mappings and Run now', 'grcbridge'),
                'field'    => $name,
            ];
        }

        echo "<div class='spaced'>";
        if ($canedit) {
            echo "<form method='post' action='" . htmlescape(\Profile::getFormURL()) . "' data-track-changes='true'>";
        }

        $profile->displayRightsChoiceMatrix($rights, [
            'canedit'       => $canedit,
            'default_class' => 'tab_bg_2',
            'title'         => __('GRC Bridge', 'grcbridge'),
        ]);

        if ($canedit) {
            echo "<div class='center mt-2'>";
            echo Html::hidden('id', ['value' => $profiles_id]);
            echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
            echo "</div>";
            Html::closeForm();
        }
        echo "</div>";
    }
}
