<?php
// src/SourceContract.php — what grcbridge reads from the source plugins riskregister and sac, checked at
// run time (0.1.3).
//
// A riskregister or sac version that is not in Guards::TESTED_RISKREGISTER / TESTED_SAC but is MIN or later
// is accepted when everything grcbridge uses from it is still there with the same shape: classes, methods,
// the value lists it maps, the marker text it matches and the table columns it reads. Older versions must
// still be in the tested lists. A change of meaning with the same shape is not seen here: the staging test
// of each upgrade covers that.
//
// Not checkable here: the literal 'SAC/eol' that sac's EolScan writes into assessment_ref (a string in
// code, not a constant). The marker it appends when a signal is cleared is a constant (Summary::CLEARED_MARKER)
// and is checked.
namespace GlpiPlugin\Grcbridge;

final class SourceContract
{
    /** Oldest version accepted by contract, per plugin. Older versions must be in the Guards tested lists. */
    public const MIN = [
        'riskregister' => '2.3.3',
        'sac'          => '1.8.1',
    ];

    /** Namespaces of the real plugins (tests pass fakes). */
    public const NS = [
        'riskregister' => '\\GlpiPlugin\\Riskregister\\',
        'sac'          => '\\GlpiPlugin\\Sac\\',
    ];

    /** Pseudo source: the union of every contract of the plugin (settings page). */
    public const ALL = '*';

    /** The sources that read the plugin. */
    public const SOURCES = [
        'riskregister' => ['sac_eol_pct', 'risk_sync'],
        'sac'          => ['sac_eol_pct'],
    ];

    /** The plugin is known here and the version is new enough and not tested: the contract decides. PURE. */
    public static function byContract(string $plugin, string $version, array $tested): bool
    {
        return isset(self::MIN[$plugin])
            && $version !== ''
            && !in_array($version, $tested, true)
            && preg_match('/^\d+(\.\d+)+$/', $version) === 1
            && version_compare($version, self::MIN[$plugin], '>=');
    }

    /** @return list<string> sources of $plugin that $source stands for */
    private static function sourcesOf(string $plugin, string $source): array
    {
        $all = self::SOURCES[$plugin] ?? [];

        return $source === self::ALL ? $all : (in_array($source, $all, true) ? [$source] : []);
    }

    /**
     * Methods used, as [class, method, static]; method '' checks the class only. The methods are inherited
     * from GLPI's CommonDBTM, so only presence, visibility and static-ness are checked.
     *
     * @return list<array{0:string, 1:string, 2:bool}>
     */
    public static function methods(string $plugin, string $source): array
    {
        $out = [];
        foreach (self::sourcesOf($plugin, $source) as $s) {
            $out = array_merge($out, match ($plugin . ':' . $s) {
                'riskregister:sac_eol_pct' => [
                    ['Finding', 'getTable', true],
                    ['Finding_Item', 'getTable', true],
                ],
                'riskregister:risk_sync' => [
                    ['Risk', 'getFromDB', false],
                    ['Risk', 'update', false],
                ],
                // Class presence only (method ''): the EOL scan that writes the findings, and the writer that
                // appends the cleared note.
                'sac:sac_eol_pct' => [
                    ['Eol\\EolScan', '', false],
                    ['FindingWriter', '', false],
                ],
                default => [],
            });
        }

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /**
     * Constants read, as [class, constant, rule, expected]. rule 'has' = the constant is an array that holds
     * every expected value; 'is' = the constant equals the expected value. Private constants are read through
     * Reflection.
     *
     * @return list<array{0:string, 1:string, 2:string, 3:mixed}>
     */
    public static function constants(string $plugin, string $source): array
    {
        $out = [];
        foreach (self::sourcesOf($plugin, $source) as $s) {
            $out = array_merge($out, match ($plugin . ':' . $s) {
                // SacEolPercent skips findings with status 'Closed'.
                'riskregister:sac_eol_pct' => [
                    ['Finding', 'STATUSES', 'has', ['Closed']],
                ],
                // RiskSync maps these values both ways (STATUS_R, TREATMENT).
                'riskregister:risk_sync' => [
                    ['Risk', 'STATUSES', 'has', ['Open', 'In Treatment', 'Closed']],
                    ['Risk', 'TREATMENT_OPTIONS', 'has', ['Mitigate', 'Transfer', 'Avoid', 'Accept']],
                ],
                // SacEolPercent skips findings whose content carries the cleared note.
                'sac:sac_eol_pct' => [
                    ['Summary', 'CLEARED_MARKER', 'is', 'Signal cleared on '],
                ],
                default => [],
            });
        }

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /**
     * Table columns read (riskregister only: sac's data reaches grcbridge through riskregister's findings).
     *
     * @return array<string, list<string>>
     */
    public static function columns(string $plugin, string $source): array
    {
        $out = [];
        foreach (self::sourcesOf($plugin, $source) as $s) {
            foreach (match ($plugin . ':' . $s) {
                'riskregister:sac_eol_pct' => [
                    'glpi_plugin_riskregister_findings'       => ['id', 'content', 'assessment_ref', 'status', 'is_deleted'],
                    'glpi_plugin_riskregister_findings_items' => ['plugin_riskregister_findings_id', 'items_id', 'itemtype'],
                ],
                'riskregister:risk_sync' => [
                    'glpi_plugin_riskregister_risks' => ['id', 'name', 'treatment_option', 'status', 'users_id_manager',
                        'inherent_likelihood', 'inherent_impact', 'residual_likelihood', 'residual_impact',
                        'risk_event', 'risk_cause', 'impact_description', 'plugin_riskregister_riskcategories_id',
                        'is_deleted', 'date_mod', 'entities_id', 'is_recursive'],
                    'glpi_plugin_riskregister_riskcategories' => ['id', 'completename'],
                ],
                default => [],
            } as $table => $cols) {
                $out[$table] = array_values(array_unique(array_merge($out[$table] ?? [], $cols)));
            }
        }

        return $out;
    }

    /**
     * The full contract of one plugin for one source (or ALL).
     *
     * @param callable(string,string):bool|null $fieldExists table, column => exists; null = GLPI's $DB
     * @return array{ok: bool, reason: string}
     */
    public static function check(string $plugin, string $source, ?callable $fieldExists = null, ?string $ns = null): array
    {
        if (!isset(self::MIN[$plugin])) {
            return self::fail($plugin, 'no contract for this plugin');
        }
        if (defined('PLUGIN_GRCBRIDGE_SOURCE_CONTRACT_FAIL')) {
            // Test hook for the staging negative check only (config/local_define.php); never set in production.
            $hook = (string) constant('PLUGIN_GRCBRIDGE_SOURCE_CONTRACT_FAIL');
            if ($hook === $plugin || $hook === '*') {
                return self::fail($plugin, 'test hook');
            }
        }
        $ns ??= self::NS[$plugin];
        try {
            foreach (self::methods($plugin, $source) as [$class, $method, $static]) {
                $fqcn = $ns . $class;
                if (!class_exists($fqcn)) {
                    return self::fail($plugin, sprintf('class %s missing', $class));
                }
                if ($method === '') {
                    continue;
                }
                if (!method_exists($fqcn, $method)) {
                    return self::fail($plugin, sprintf('%s::%s() missing', $class, $method));
                }
                $rm = new \ReflectionMethod($fqcn, $method);
                if (!$rm->isPublic()) {
                    return self::fail($plugin, sprintf('%s::%s() is not public', $class, $method));
                }
                if ($rm->isStatic() !== $static) {
                    return self::fail($plugin, sprintf('%s::%s() is %s, expected %s', $class, $method,
                        $rm->isStatic() ? 'static' : 'not static', $static ? 'static' : 'not static'));
                }
            }
            foreach (self::constants($plugin, $source) as [$class, $const, $rule, $want]) {
                $fqcn = $ns . $class;
                if (!class_exists($fqcn)) {
                    return self::fail($plugin, sprintf('class %s missing', $class));
                }
                $rc = new \ReflectionClass($fqcn);
                if (!$rc->hasConstant($const)) {
                    return self::fail($plugin, sprintf('%s::%s missing', $class, $const));
                }
                $value = $rc->getConstant($const);
                if ($rule === 'is' && $value !== $want) {
                    return self::fail($plugin, sprintf('%s::%s changed', $class, $const));
                }
                if ($rule === 'has') {
                    if (!is_array($value)) {
                        return self::fail($plugin, sprintf('%s::%s is not a list', $class, $const));
                    }
                    foreach ((array) $want as $w) {
                        if (!in_array($w, $value, true)) {
                            return self::fail($plugin, sprintf('%s::%s no longer has "%s"', $class, $const, $w));
                        }
                    }
                }
            }
            $fieldExists ??= self::dbFieldExists(...);
            foreach (self::columns($plugin, $source) as $table => $cols) {
                foreach ($cols as $col) {
                    if (!$fieldExists($table, $col)) {
                        return self::fail($plugin, sprintf('column %s.%s missing', $table, $col));
                    }
                }
            }
        } catch (\Throwable $e) {
            return self::fail($plugin, sprintf('check failed: %s', get_class($e)));
        }

        return ['ok' => true, 'reason' => ''];
    }

    private static function dbFieldExists(string $table, string $column): bool
    {
        global $DB;

        return $DB->tableExists($table) && $DB->fieldExists($table, $column);
    }

    private static function fail(string $plugin, string $why): array
    {
        return ['ok' => false, 'reason' => $plugin . ' contract: ' . $why];
    }
}
