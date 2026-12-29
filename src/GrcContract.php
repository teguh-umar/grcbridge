<?php
// src/GrcContract.php — what grcbridge uses from grcmanager, checked at run time.
//
// grcmanager (a plugin of another publisher) has no public Api revision. A grcmanager version that is
// not in Guards::TESTED_GRCMANAGER but is MIN_GRCMANAGER or later is accepted when everything grcbridge
// uses for the source is still there with the same shape: classes, public methods (static or not,
// parameter and return types), the value lists risk_sync writes, and the table columns it reads or writes.
// A change of meaning with the same shape is not seen here: the staging test of each upgrade covers that.
namespace GlpiPlugin\Grcbridge;

final class GrcContract
{
    /** Oldest grcmanager accepted by contract. Older versions must be in Guards::TESTED_GRCMANAGER. */
    public const MIN_GRCMANAGER = '2.117.3';

    private const NS = '\\GlpiPlugin\\Grcmanager\\';

    /** Pseudo source: the union of every contract (settings page). */
    public const ALL = '*';

    /**
     * Methods used, as [class, method, static, parameter types or null (not checked), return type or null].
     * Methods inherited from GLPI's CommonDBTM are checked for presence only.
     *
     * @return list<array{0:string, 1:string, 2:bool, 3:list<string>|null, 4:string|null}>
     */
    public static function methods(string $source): array
    {
        $kri = [
            ['RiskIndicator', 'recordValue', false, ['float', 'string', 'string', 'bool'], 'bool'],
            ['RiskIndicator', 'getFromDB', false, null, null],
            ['RiskIndicator', 'getTable', true, null, null],
            ['RiskIndicatorValue', 'deleteByCriteria', false, null, null],
        ];
        $bySource = [
            'risk_sync' => [
                ['Risk', 'add', false, null, null],
                ['Risk', 'update', false, null, null],
                ['Risk', 'getFromDB', false, null, null],
                ['Risk', 'getTable', true, null, null],
            ],
            'backup_coverage_push' => [
                ['BackupCoverage', 'import', true, ['string', 'string'], 'array'],
                ['BackupCoverage', 'canManage', true, [], 'bool'],
            ],
            'backup_report_file' => [
                ['Config\\EvidenceSourceSettings', 'directory', true, [], '?string'],
                ['Config\\EvidenceSourceSettings', 'relativeDir', true, [], 'string'],
                ['Config\\EvidenceSourceSettings', 'base', true, [], 'string'],
                ['Services\\Evidence\\EvidenceSourceFolder', 'ensure', true, ['string', 'string'], '?string'],
            ],
            'code_repository' => [
                ['ApplicationSecurity', 'getForAppliance', true, ['int'], '?array'],
                ['ApplicationSecurity', 'saveFor', true, ['int', 'array'], '?string'],
                ['ApplicationSecurity', 'getTable', true, null, null],
            ],
            'product_sbom' => [
                ['ProductSbom', 'importSbom', true, ['int', 'string', 'string', 'string'], 'array'],
                ['ProductSbom', 'applianceOfSbom', true, ['int'], 'int'],
                ['ProductSbom', 'deleteSbom', true, ['int'], 'void'],
            ],
            // 0.1.5: VEX statements are read (never written) to leave out an Appliance that is not affected.
            'cve_tickets' => [
                ['ProductSbom', 'statements', true, ['int'], 'array'],
            ],
        ];
        if ($source === self::ALL) {
            return array_merge($kri, ...array_values($bySource));
        }
        if (in_array($source, Guards::NO_KRI_SOURCES, true)) {
            return $bySource[$source] ?? [];
        }

        return $kri;
    }

    /**
     * Value lists grcbridge writes into grcmanager, as [class, static method, keys that must be offered].
     *
     * @return list<array{0:string, 1:string, 2:list<string>}>
     */
    public static function values(string $source): array
    {
        if ($source !== 'risk_sync' && $source !== self::ALL) {
            return [];
        }

        return [
            ['Risk', 'getStatuses', ['identified', 'in_treatment', 'closed']],
            ['Risk', 'getTreatments', ['', 'accept', 'mitigate', 'transfer', 'avoid']],
            ['Risk', 'getDefaultProbabilityLabels', ['rare', 'possible', 'probable', 'certain']],
            ['Risk', 'getDefaultImpactLabels', ['low', 'medium', 'high', 'critical']],
            ['Risk', 'getCategories', ['technical']],
        ];
    }

    /**
     * Table columns read or written. Optional columns (risks.entities_id, is_recursive) are tested by
     * RiskSync itself and are not listed.
     *
     * @return array<string, list<string>>
     */
    public static function columns(string $source): array
    {
        $kri = [
            'glpi_plugin_grcmanager_riskindicators'      => ['id', 'name', 'entities_id', 'unit', 'source', 'is_active'],
            'glpi_plugin_grcmanager_riskindicatorvalues' => ['plugin_grcmanager_riskindicators_id', 'value_date', 'is_automatic', 'comment'],
        ];
        $bySource = [
            'risk_sync' => ['glpi_plugin_grcmanager_risks' => ['id', 'title', 'description', 'category', 'probability', 'impact',
                'residual_probability', 'residual_impact', 'treatment', 'status', 'users_id', 'date_mod']],
            'code_repository' => ['glpi_plugin_grcmanager_applicationsecurities' => ['appliances_id', 'repository_url']],
            'cve_tickets'     => ['glpi_plugin_grcmanager_vexstatements' => ['appliances_id', 'product_version', 'vulnerability_id', 'component', 'status']],
        ];
        if ($source === self::ALL) {
            return array_merge($kri, ...array_values($bySource));
        }
        if (in_array($source, Guards::NO_KRI_SOURCES, true)) {
            return $bySource[$source] ?? [];
        }

        return $kri;
    }

    /**
     * The full contract for one source (or ALL).
     *
     * @param callable(string,string):bool|null $fieldExists table, column => exists; null = GLPI's $DB
     * @return array{ok: bool, reason: string}
     */
    public static function check(string $source, ?callable $fieldExists = null, string $ns = self::NS): array
    {
        $g = self::checkMethods(self::methods($source), $ns);
        if (!$g['ok']) {
            return $g;
        }
        $g = self::checkValues(self::values($source), $ns);
        if (!$g['ok']) {
            return $g;
        }

        return self::checkColumns(self::columns($source), $fieldExists ?? self::dbFieldExists(...));
    }

    /** @param list<array{0:string, 1:string, 2:bool, 3:list<string>|null, 4:string|null}> $methods */
    public static function checkMethods(array $methods, string $ns = self::NS): array
    {
        foreach ($methods as [$class, $method, $static, $params, $return]) {
            $fqcn = $ns . $class;
            $name = $class . '::' . $method . '()';
            if (!class_exists($fqcn)) {
                return self::fail(sprintf('class %s missing', $class));
            }
            if (!method_exists($fqcn, $method)) {
                return self::fail(sprintf('%s missing', $name));
            }
            $rm = new \ReflectionMethod($fqcn, $method);
            if (!$rm->isPublic()) {
                return self::fail(sprintf('%s is not public', $name));
            }
            if ($rm->isStatic() !== $static) {
                return self::fail(sprintf('%s is %s, expected %s', $name, $rm->isStatic() ? 'static' : 'not static', $static ? 'static' : 'not static'));
            }
            if ($params !== null) {
                $declared = $rm->getParameters();
                if ($rm->getNumberOfRequiredParameters() > count($params)) {
                    return self::fail(sprintf('%s needs %d parameters, grcbridge passes %d', $name, $rm->getNumberOfRequiredParameters(), count($params)));
                }
                if (count($declared) < count($params) && !$rm->isVariadic()) {
                    return self::fail(sprintf('%s takes %d parameters, grcbridge passes %d', $name, count($declared), count($params)));
                }
                foreach ($params as $i => $want) {
                    $type = isset($declared[$i]) ? $declared[$i]->getType() : null;
                    if ($type !== null && (string) $type !== $want && !($type instanceof \ReflectionNamedType && $type->getName() === 'mixed')) {
                        return self::fail(sprintf('%s parameter %d is %s, expected %s', $name, $i + 1, (string) $type, $want));
                    }
                }
            }
            if ($return !== null && $rm->hasReturnType() && (string) $rm->getReturnType() !== $return) {
                return self::fail(sprintf('%s returns %s, expected %s', $name, (string) $rm->getReturnType(), $return));
            }
        }

        return ['ok' => true, 'reason' => ''];
    }

    /** @param list<array{0:string, 1:string, 2:list<string>}> $values */
    public static function checkValues(array $values, string $ns = self::NS): array
    {
        foreach ($values as [$class, $method, $keys]) {
            $fqcn = $ns . $class;
            $name = $class . '::' . $method . '()';
            if (!class_exists($fqcn) || !method_exists($fqcn, $method)) {
                return self::fail(sprintf('%s missing', $name));
            }
            try {
                $list = $fqcn::$method();
            } catch (\Throwable $e) {
                return self::fail(sprintf('%s failed: %s', $name, get_class($e)));
            }
            if (!is_array($list)) {
                return self::fail(sprintf('%s does not return a list', $name));
            }
            foreach ($keys as $key) {
                if (!array_key_exists($key, $list)) {
                    return self::fail(sprintf('%s no longer offers "%s"', $name, $key));
                }
            }
        }

        return ['ok' => true, 'reason' => ''];
    }

    /**
     * @param array<string, list<string>>   $columns
     * @param callable(string,string):bool  $fieldExists
     */
    public static function checkColumns(array $columns, callable $fieldExists): array
    {
        foreach ($columns as $table => $cols) {
            foreach ($cols as $col) {
                if (!$fieldExists($table, $col)) {
                    return self::fail(sprintf('column %s.%s missing', $table, $col));
                }
            }
        }

        return ['ok' => true, 'reason' => ''];
    }

    private static function dbFieldExists(string $table, string $column): bool
    {
        global $DB;

        return $DB->tableExists($table) && $DB->fieldExists($table, $column);
    }

    private static function fail(string $why): array
    {
        return ['ok' => false, 'reason' => 'grcmanager contract: ' . $why];
    }
}
