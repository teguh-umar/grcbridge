<?php
// src/ConfigSection.php
//
// Section provider for the shared ICT Tools settings page (berkahsuite_config_section).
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
            . 'and the CISO group. risk_sync needs no KRI: it creates the Risk Register risks in '
            . 'grcmanager and keeps them in step (it never deletes there). backup_coverage_push needs '
            . 'none either.', 'grcbridge') . '</p>';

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
            if (in_array($source, Guards::NO_KRI_SOURCES, true)) {
                $target = match ($source) {
                    'risk_sync'          => __('grcmanager risks (created and kept in step)', 'grcbridge'),
                    'backup_report_file' => __('Daily backup report file in the grcmanager evidence folder, sub-folder backup-report', 'grcbridge'),
                    'code_repository'    => __('grcmanager Secure development: empty Code repository, from githubrepos', 'grcbridge'),
                    'product_sbom'       => __('grcmanager Product SBOM: CycloneDX per linked Appliance with a release or tag, from githubrepos', 'grcbridge'),
                    'cve_tickets'        => __('GLPI tickets: one per repository and critical or high vulnerability, from githubrepos', 'grcbridge'),
                    default              => __('grcmanager Backup coverage (Run now only)', 'grcbridge'),
                };
                echo '<label class="form-label">' . __('Target', 'grcbridge') . '</label>';
                echo '<input type="text" class="form-control" value="' . htmlescape($target) . '" readonly>';
                echo '</div>';
            } else {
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
            }

            echo '<div class="col-md-2">';
            echo '<label class="form-label">&nbsp;</label>';
            echo '<div class="form-check">';
            echo sprintf('<input class="form-check-input" type="checkbox" name="is_active" value="1"%s>',
                $active ? ' checked' : '');
            echo '<label class="form-check-label">' . __('Active', 'grcbridge') . '</label>';
            echo '</div>';
            echo '</div>';

            $canUpdate = Session::haveRight(self::RIGHT, UPDATE);
            echo '<div class="col-md-2">';
            echo '<label class="form-label">&nbsp;</label>';
            if ($canUpdate) {
                echo '<button type="submit" name="save" value="1" class="btn btn-secondary w-100 mb-1">'
                    . __('Save', 'grcbridge') . '</button>';
                echo '<button type="submit" name="run" value="1" class="btn btn-primary w-100">'
                    . __('Run now', 'grcbridge') . '</button>';
            }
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

            echo '</form>';
            if ($source === 'code_repository') {
                self::renderCodeRepository();
            }
            if ($source === 'product_sbom') {
                self::renderProductSbom();
            }
            if ($source === 'cve_tickets') {
                self::renderCveTickets();
            }
            echo '</div></div>';
        }

        echo '</div></div>';
    }

    /**
     * code_repository (rc29): the Appliances a person must look at. "Several repositories" get a select
     * (the choice is posted as the repository's id, never as an address: WAF rule, hub §0 rule 11);
     * "differs" and "no usable address" are listed. Filled and already-set rows are not shown.
     */
    private static function renderCodeRepository(): void
    {
        if (!Guards::sourceClasses('code_repository')['ok'] || !Plugin::isPluginActive('grcmanager')) {
            return;
        }
        try {
            $current = CodeRepository::currentPlan();
        } catch (\Throwable $e) {
            echo '<p class="text-danger small mt-2">' . htmlescape('code_repository: ' . $e->getMessage()) . '</p>';
            return;
        }
        if ($current['error'] !== '') {
            echo '<p class="text-danger small mt-2">' . htmlescape('code_repository: ' . $current['error']) . '</p>';
            return;
        }
        $rows = array_filter(
            $current['plan'],
            static fn (array $r): bool => count($r['candidates']) > 1
                || in_array($r['action'], [Aggregate\CodeRepositoryPlan::DIFFERS, Aggregate\CodeRepositoryPlan::SKIP], true)
        );
        if ($rows === []) {
            return;
        }
        $canUpdate = Session::haveRight(self::RIGHT, UPDATE);
        $choices = CodeRepository::choices();
        echo '<h6 class="mt-3">' . __('Appliances to check', 'grcbridge') . '</h6>';
        echo '<table class="table table-sm"><thead><tr><th>' . __('Appliance', 'grcbridge') . '</th><th>'
            . __('Repository to use', 'grcbridge') . '</th><th>' . __('State', 'grcbridge') . '</th></tr></thead><tbody>';
        foreach ($rows as $appliance => $r) {
            echo '<tr><td>' . htmlescape($current['names'][$appliance] ?? ('#' . $appliance)) . '</td><td>';
            if (count($r['candidates']) > 1 && $canUpdate) {
                echo '<form method="post" class="d-flex gap-2" action="' . htmlescape(Plugin::getWebDir('grcbridge') . '/front/coderepo.php') . '">';
                echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]);
                echo Html::hidden('appliances_id', ['value' => (int) $appliance]);
                echo '<select name="repos_id" class="form-select form-select-sm">';
                echo '<option value="0">' . htmlescape(__('First linked repository', 'grcbridge')) . '</option>';
                foreach ($r['candidates'] as $repoId) {
                    $sel = ($choices[$appliance] ?? 0) === $repoId ? ' selected' : '';
                    echo sprintf('<option value="%d"%s>%s</option>', $repoId, $sel,
                        htmlescape((string) ($current['repos'][$repoId]['full_name'] ?? ('#' . $repoId))));
                }
                echo '</select><button type="submit" name="choose" value="1" class="btn btn-sm btn-secondary">'
                    . __('Save', 'grcbridge') . '</button></form>';
            } else {
                echo htmlescape((string) ($current['repos'][$r['repos_id']]['full_name'] ?? ''));
            }
            echo '</td><td>';
            $state = match ($r['action']) {
                Aggregate\CodeRepositoryPlan::DIFFERS => sprintf(__('Differs: grcmanager has %s (left as is)', 'grcbridge'), $r['current']),
                Aggregate\CodeRepositoryPlan::SKIP    => __('No usable address', 'grcbridge') . ': ' . $r['reason'],
                Aggregate\CodeRepositoryPlan::ALREADY => __('Already set', 'grcbridge'),
                default                               => sprintf(__('Will write %s', 'grcbridge'), $r['address']),
            };
            echo htmlescape($state) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /**
     * product_sbom (rc31): one row per link, read from the database only (no document is built and nothing is
     * called while the page is shown): the version that would be imported, or why not, and the last push.
     */
    private static function renderProductSbom(): void
    {
        if (!Guards::sourceClasses('product_sbom')['ok'] || !Plugin::isPluginActive('grcmanager')) {
            return;
        }
        try {
            $links = ProductSbomPush::links();
        } catch (\Throwable $e) {
            echo '<p class="text-danger small mt-2">' . htmlescape('product_sbom: ' . $e->getMessage()) . '</p>';
            return;
        }
        if ($links === []) {
            return;
        }
        echo '<h6 class="mt-3">' . __('Linked Appliances', 'grcbridge') . '</h6>';
        echo '<table class="table table-sm"><thead><tr><th>' . __('Appliance', 'grcbridge') . '</th><th>'
            . __('Repository', 'grcbridge') . '</th><th>' . __('Release', 'grcbridge') . '</th><th>'
            . __('Last import', 'grcbridge') . '</th></tr></thead><tbody>';
        foreach (array_slice($links, 0, 200) as $l) {
            $repo = $l['repo'];
            $release = Aggregate\ProductSbomPlan::hasVersion($repo)
                ? (string) $repo['version_name'] . ((string) ($repo['version_kind'] ?? '') === 'tag' ? ' (' . __('tag', 'grcbridge') . ')' : '')
                : __('No release or tag (not imported)', 'grcbridge');
            $last = $l['last'] === null ? '—' : sprintf(
                __('%1$s: %2$d components, %3$d findings; unmatched alerts: %4$d', 'grcbridge'),
                (string) ($l['last']['pushed_at'] ?? ''), (int) $l['last']['components'],
                (int) $l['last']['vulnerabilities'], (int) $l['last']['unmatched']
            );
            echo '<tr><td>' . htmlescape($l['appliance']) . '</td><td>' . htmlescape((string) ($repo['full_name'] ?? ''))
                . '</td><td>' . htmlescape($release) . '</td><td>' . htmlescape($last) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /**
     * cve_tickets (0.1.5): the ticket category and requester group (ids only in the POST), then the tracked
     * vulnerabilities, read from the database only.
     */
    private static function renderCveTickets(): void
    {
        global $DB;
        if (!$DB->tableExists(CveTickets::TABLE)) {
            return;
        }
        $set = CveTickets::settings();
        echo '<h6 class="mt-3">' . __('Ticket settings', 'grcbridge') . '</h6>';
        echo '<p class="form-text">' . __('No ticket is made until both are set. Critical and high alerts only; at most 50 new tickets per run. '
            . 'An Appliance whose grcmanager VEX statement says not_affected or fixed is left out. GRC Bridge never solves a ticket.', 'grcbridge') . '</p>';
        if (Session::haveRight(self::RIGHT, UPDATE)) {
            echo '<form method="post" class="row g-2 align-items-end" action="' . htmlescape(Plugin::getWebDir('grcbridge') . '/front/cvetickets.php') . '">';
            echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]);
            echo '<div class="col-md-4"><label class="form-label">' . __('Ticket category', 'grcbridge') . '</label>';
            echo \ITILCategory::dropdown(['name' => 'itilcategories_id', 'value' => $set['itilcategories_id'], 'entity' => 0, 'entity_sub' => true, 'display' => false]);
            echo '</div><div class="col-md-4"><label class="form-label">' . __('Requester group', 'grcbridge') . '</label>';
            echo \Group::dropdown(['name' => 'groups_id', 'value' => $set['groups_id'], 'entity' => 0, 'entity_sub' => true,
                'condition' => ['is_requester' => 1], 'display' => false]);
            echo '</div><div class="col-md-2"><button type="submit" name="save_settings" value="1" class="btn btn-secondary w-100">'
                . __('Save', 'grcbridge') . '</button></div></form>';
        } else {
            echo '<p class="small">' . htmlescape(sprintf('%s: %s; %s: %s', __('Ticket category', 'grcbridge'),
                $set['itilcategories_id'] > 0 ? \Dropdown::getDropdownName('glpi_itilcategories', $set['itilcategories_id']) : '-',
                __('Requester group', 'grcbridge'),
                $set['groups_id'] > 0 ? \Dropdown::getDropdownName('glpi_groups', $set['groups_id']) : '-')) . '</p>';
        }

        $rows = CveTickets::tracked(100);
        if ($rows === []) {
            return;
        }
        $done = array_merge(\Ticket::getSolvedStatusArray(), \Ticket::getClosedStatusArray());
        echo '<h6 class="mt-3">' . __('Tracked vulnerabilities', 'grcbridge') . '</h6>';
        echo '<table class="table table-sm"><thead><tr><th>' . __('Repository', 'grcbridge') . '</th><th>' . __('Vulnerability', 'grcbridge')
            . '</th><th>' . __('Severity', 'grcbridge') . '</th><th>' . __('Ticket', 'grcbridge') . '</th><th>' . __('State', 'grcbridge')
            . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $tid = (int) $r['tickets_id'];
            $ticket = $tid <= 0 ? '-' : '<a href="' . htmlescape(\Ticket::getFormURLWithID($tid)) . '">#' . $tid . '</a>'
                . ($r['status'] === null || (int) $r['is_deleted'] === 1 ? ' ' . htmlescape(__('(deleted)', 'grcbridge'))
                    : (in_array((int) $r['status'], $done, true) ? ' ' . htmlescape(__('(solved or closed)', 'grcbridge')) : ''));
            $state = (string) $r['state'] === Aggregate\CveTicketPlan::STATE_GONE ? __('No longer reported', 'grcbridge') : __('Reported', 'grcbridge');
            echo '<tr><td>#' . (int) $r['repos_id'] . '</td><td>' . htmlescape((string) $r['vulnerability_id']) . '</td><td>'
                . htmlescape((string) $r['severity']) . '</td><td>' . $ticket . '</td><td>' . htmlescape($state) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /* ------------------------------------------------------------------ */
    /* Data                                                               */
    /* ------------------------------------------------------------------ */

    /** @return list<array{name:string, version:string, ok:bool, tested:string}> */
    private static function guardRows(): array
    {
        global $DB;

        $rows = [];
        $tested = [
            'grcmanager'   => Guards::TESTED_GRCMANAGER,
            'sac'          => Guards::TESTED_SAC,
            'riskregister' => Guards::TESTED_RISKREGISTER,
            'nvd'          => Guards::TESTED_NVD,
            'backupinfo'   => Guards::TESTED_BACKUPINFO,
            'drillreport'  => Guards::TESTED_DRILLREPORT,
            'sophosinfo'   => array_values(array_unique(array_merge(Guards::TESTED_SOPHOSINFO, Guards::TESTED_SOPHOSINFO_TICKETS))),
            'githubrepos'  => array_values(array_unique(array_merge(Guards::TESTED_GITHUBREPOS, Guards::TESTED_GITHUBREPOS_SBOM))),
        ];
        foreach ($tested as $plugin => $list) {
            $active  = Plugin::isPluginActive($plugin);
            $version = Guards::pluginVersion($plugin);
            $isTested = in_array($version, $list, true);
            // Only the newest three tested versions are shown; the full list stays in Guards.
            $recent = implode(', ', Guards::latest($list));
            $label = $isTested ? 'yes (latest tested: ' . $recent . ')' : 'no (latest tested: ' . $recent . ')';
            // grcmanager MIN_GRCMANAGER or later, not tested: accepted while the contract holds (every source).
            if ($plugin === 'grcmanager' && $active && Guards::grcmanagerByContract($version)) {
                $contract = GrcContract::check(GrcContract::ALL);
                $isTested = $contract['ok'];
                $label = ($contract['ok'] ? 'yes (by contract; ' : 'no (' . $contract['reason'] . '; ')
                    . 'latest tested: ' . $recent . ')';
            }
            // 0.1.3: riskregister / sac at SourceContract::MIN or later, not tested: accepted while their contract holds.
            if (isset(SourceContract::MIN[$plugin]) && $active && SourceContract::byContract($plugin, $version, $list)) {
                $contract = SourceContract::check($plugin, SourceContract::ALL);
                $isTested = $contract['ok'];
                $label = ($contract['ok'] ? 'yes (by contract; ' : 'no (' . $contract['reason'] . '; ')
                    . 'latest tested: ' . $recent . ')';
            }
            // backupinfo with its public Api is accepted by contract revision, not by version.
            if ($plugin === 'backupinfo' && $active && Guards::backupApiAvailable()) {
                $isTested = true;
                $label = 'yes (Api revision ' . Guards::backupApiRevision() . ')';
            }
            // 0.1.4: githubrepos with its public Api (0.3.0-rc3 and later) is accepted by contract revision.
            if ($plugin === 'githubrepos' && $active && GithubSource::apiRevision() >= 1) {
                $isTested = true;
                $label = 'yes (Api revision ' . GithubSource::apiRevision() . ')';
            }
            // sophosinfo with its public Api: coverage sources need revision 1, tickets revision 2.
            if ($plugin === 'sophosinfo' && $active && Guards::sophosApiRevision() >= 1) {
                $isTested = true;
                $label = 'yes (Api revision ' . Guards::sophosApiRevision() . ')';
            }
            $rows[] = [
                'name'    => $plugin,
                'version' => $version,
                'ok'      => $active && $isTested,
                'tested'  => $label,
            ];
        }

        return $rows;
    }

    /** @return list<array> KRIs with source=manual and is_active=1 */
    private static function manualActiveKris(): array
    {
        global $DB;
        $out = [];
        // Autoload on purpose: the class is not loaded yet on this request.
        if (!Plugin::isPluginActive('grcmanager') || !class_exists('\GlpiPlugin\Grcmanager\RiskIndicator')) {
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
