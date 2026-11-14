<?php
// src/ConfigSection.php
//
// Section provider for the shared PGN Suite settings page (pgnsuite_config_section).
// Shows the guard state and one row per mapping: KRI dropdown, Active checkbox,
// last run/status/value/message, and a "Run now" button that posts to front/cron.php.
namespace GlpiPlugin\Grcbridge;

use \Config;
use \Html;
use \Plugin;
use \Session;
use \Toolbox;

final class ConfigSection
{
    private const RIGHT = 'plugin_grcbridge_config';

    /** @return array|null  null when the viewer lacks the config READ right */
    public static function section(): ?array
    {
        if (!Session::haveRight(self::RIGHT, READ)) {
            return null;
        }

        return [
            'title'  => __('GRC Bridge', 'grcbridge'),
            'icon'   => 'ti ti-shield-check',
            'order'  => 90,
            'render' => self::class . '::render',
        ];
    }

    public static function render(): void
    {
        echo '<div class="card"><div class="card-body">';

        // ---- Guard state ----
        echo '<h5>' . __('Guard state', 'grcbridge') . '</h5>';
        echo '<table class="table table-sm">';
        echo '<thead><tr><th>' . __('Component', 'grcbridge') . '</th>'
            . '<th>' . __('Active', 'grcbridge') . '</th>'
            . '<th>' . __('Version', 'grcbridge') . '</th>'
            . '<th>' . __('Tested', 'grcbridge') . '</th></tr></thead><tbody>';

        $guards = self::guardRows();
        foreach ($guards as $g) {
            $badgeClass = $g['ok'] ? 'bg-success-lt' : 'bg-danger-lt';
            $badgeLabel = $g['ok'] ? __('yes', 'grcbridge') : __('no', 'grcbridge');
            echo '<tr><td>' . htmlescape($g['name']) . '</td>'
                . '<td><span class="badge ' . $badgeClass . '">' . $badgeLabel . '</span></td>'
                . '<td>' . htmlescape($g['version']) . '</td>'
                . '<td>' . htmlescape($g['tested']) . '</td></tr>';
        }
        echo '</tbody></table>';

        // ---- Mappings ----
        echo '<h5>' . __('Mappings', 'grcbridge') . '</h5>';
        echo '<p class="form-text">' . __('Map each SAC/nvd aggregate to a manual KRI created in grcmanager '
            . '(root entity). Set thresholds in grcmanager; a red value can notify the KRI owner '
            . 'and the CISO group.', 'grcbridge') . '</p>';

        $kris = self::manualActiveKris();
        $mappings = self::mappings();

        foreach ($mappings as $m) {
            $source = (string) $m['source'];
            $active = (int) ($m['is_active'] ?? 0) === 1;
            $selected = (int) ($m['kri_id'] ?? 0);

            echo '<div class="card mb-3"><div class="card-body">';
            echo '<form method="post" action="' . htmlescape(
                Plugin::getWebDir('grcbridge') . '/front/cron.php'
            ) . '">';
            echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]);
            echo Html::hidden('mapping_id', ['value' => (int) $m['id']]);

            echo '<div class="row g-3 align-items-end">';
            echo '<div class="col-md-3">';
            echo '<label class="form-label">' . __('Source', 'grcbridge') . '</label>';
            echo '<input type="text" class="form-control" value="' . htmlescape($source) . '" readonly>';
            echo '</div>';

            echo '<div class="col-md-3">';
            echo '<label class="form-label">' . __('KRI (manual, active)', 'grcbridge') . '</label>';
            echo '<select name="kri_id" class="form-select">';
            echo '<option value="0">' . __('— not mapped —', 'grcbridge') . '</option>';
            foreach ($kris as $kri) {
                $sel = (int) $kri['id'] === $selected ? ' selected' : '';
                echo sprintf('<option value="%d"%s>%s (entity %s, %s)</option>',
                    (int) $kri['id'], $sel,
                    htmlescape((string) ($kri['name'] ?? '')),
                    htmlescape((string) ($kri['entities_id'] ?? '0')),
                    htmlescape((string) ($kri['unit'] ?? '')));
            }
            echo '</select>';
            echo '</div>';

            echo '<div class="col-md-2">';
            echo '<label class="form-label">&nbsp;</label>';
            echo '<div class="form-check">';
            echo sprintf('<input class="form-check-input" type="checkbox" name="is_active" value="1"%s>',
                $active ? ' checked' : '');
            echo '<label class="form-check-label">' . __('Active', 'grcbridge') . '</label>';
            echo '</div>';
            echo '</div>';

            echo '<div class="col-md-2">';
            echo '<label class="form-label">&nbsp;</label>';
            echo '<button type="submit" name="run" class="btn btn-primary w-100">'
                . __('Run now', 'grcbridge') . '</button>';
            echo '</div>';

            echo '<div class="col-md-2">';
            echo '<label class="form-label">&nbsp;</label>';
            $status = (string) ($m['last_status'] ?? '');
            $statusClass = $status === 'ok' ? 'bg-success-lt' : ($status === 'skipped' ? 'bg-warning-lt' : 'bg-danger-lt');
            echo '<span class="badge ' . $statusClass . ' w-100">' . htmlescape($status) . '</span>';
            echo '</div>';

            echo '</div>';

            echo '<div class="row g-2 mt-2 small text-muted">';
            echo '<div class="col-md-3">' . __('Last run', 'grcbridge') . ': '
                . htmlescape((string) ($m['last_run'] ?? '—')) . '</div>';
            echo '<div class="col-md-3">' . __('Last value', 'grcbridge') . ': '
                . htmlescape((string) ($m['last_value'] ?? '—')) . '</div>';
            echo '<div class="col-md-6">' . __('Last message', 'grcbridge') . ': '
                . htmlescape((string) ($m['last_message'] ?? '—')) . '</div>';
            echo '</div>';

            echo '</form></div></div>';
        }

        echo '</div></div>';
    }

    /* ------------------------------------------------------------------ */
    /* Data                                                               */
    /* ------------------------------------------------------------------ */

    /** @return list<array{name:string, version:string, ok:bool, tested:string}> */
    private static function guardRows(): array
    {
        global $DB;

        $rows = [];

        // grcmanager
        $grcActive = Plugin::isPluginActive('grcmanager');
        $grcVersion = self::grcmanagerVersion();
        $grcTested = in_array($grcVersion, Guards::TESTED_GRCMANAGER, true) ? 'yes' : 'no';
        $rows[] = ['name' => 'grcmanager', 'version' => $grcVersion, 'ok' => $grcActive && $grcTested,
            'tested' => $grcTested];

        // sac
        $sacActive = Plugin::isPluginActive('sac');
        $sacVersion = self::pluginVersion('sac');
        $rows[] = ['name' => 'sac', 'version' => $sacVersion, 'ok' => $sacActive,
            'tested' => $sacVersion === '1.8.0' ? 'yes' : 'no'];

        // riskregister
        $rrActive = Plugin::isPluginActive('riskregister');
        $rrVersion = self::pluginVersion('riskregister');
        $rows[] = ['name' => 'riskregister', 'version' => $rrVersion, 'ok' => $rrActive,
            'tested' => $rrVersion === '2.1.0' ? 'yes' : 'no'];

        // nvd
        $nvdActive = Plugin::isPluginActive('nvd');
        $nvdVersion = self::pluginVersion('nvd');
        $rows[] = ['name' => 'nvd', 'version' => $nvdVersion, 'ok' => $nvdActive,
            'tested' => $nvdVersion === '2.6.0' ? 'yes' : 'no'];

        return $rows;
    }

    private static function pluginVersion(string $plugin): string
    {
        $info = Plugin::getInfo($plugin);
        return is_array($info) ? (string) ($info['version'] ?? '') : '';
    }

    private static function grcmanagerVersion(): string
    {
        $info = Plugin::getInfo('grcmanager');
        return is_array($info) ? (string) ($info['version'] ?? '') : '';
    }

    /** @return list<array> KRIs with source=manual and is_active=1 */
    private static function manualActiveKris(): array
    {
        global $DB;
        $out = [];
        if (!class_exists('\GlpiPlugin\Grcmanager\RiskIndicator', false)) {
            return $out;
        }
        $kriTable = \GlpiPlugin\Grcmanager\RiskIndicator::getTable();
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'entities_id', 'unit', 'source', 'is_active'],
            'FROM'   => $kriTable,
            'WHERE'  => ['source' => 'manual', 'is_active' => 1],
        ]) as $row) {
            $out[] = $row;
        }
        return $out;
    }

    /** @return list<array> mapping rows */
    private static function mappings(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request([
            'FROM'  => 'glpi_plugin_grcbridge_mappings',
            'ORDER' => 'source',
        ]) as $row) {
            $out[] = $row;
        }
        return $out;
    }
}
