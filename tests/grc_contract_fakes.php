<?php
// tests/grc_contract_fakes.php — two fake grcmanager surfaces for grc_contract_test.php (offline).
// FakeGrc\Good has the shape grcmanager 2.117.3 / 2.118.0 has; FakeGrc\Bad changes one thing per class.

namespace FakeGrc\Good {
    class Dbtm
    {
        public array $fields = [];
        public static function getTable(): string { return 'x'; }
        public function getFromDB($id) { return false; }
        public function add(array $input) { return false; }
        public function update(array $input) { return false; }
        public function deleteByCriteria($crit) { return false; }
    }
    class RiskIndicator extends Dbtm
    {
        public function recordValue(float $value, string $date, string $comment = '', bool $automatic = false): bool { return true; }
    }
    class RiskIndicatorValue extends Dbtm {}
    class Risk extends Dbtm
    {
        public static function getStatuses(): array { return ['identified' => 1, 'in_treatment' => 1, 'accepted' => 1, 'closed' => 1]; }
        public static function getTreatments(): array { return ['' => 1, 'accept' => 1, 'mitigate' => 1, 'transfer' => 1, 'avoid' => 1]; }
        public static function getDefaultProbabilityLabels(): array { return ['very_rare' => 1, 'rare' => 1, 'possible' => 1, 'probable' => 1, 'certain' => 1]; }
        public static function getDefaultImpactLabels(): array { return ['negligible' => 1, 'low' => 1, 'medium' => 1, 'high' => 1, 'critical' => 1]; }
        public static function getCategories(): array { return ['technical' => 1, 'legal' => 1]; }
    }
    class BackupCoverage
    {
        public static function canManage(): bool { return true; }
        public static function import(string $source, string $raw): array { return []; }
    }
    class ApplicationSecurity extends Dbtm
    {
        public static function getForAppliance(int $appliancesId): ?array { return null; }
        public static function saveFor(int $appliancesId, array $input): ?string { return null; }
    }
    class ProductSbom
    {
        public static function importSbom(int $appliancesId, string $version, string $content, string $fileName): array { return []; }
        public static function applianceOfSbom(int $sbomsId): int { return 0; }
        public static function deleteSbom(int $sbomsId): void {}
        public static function statements(int $appliancesId, string $owner = 'appliances_id'): array { return []; }
    }
}

namespace FakeGrc\Good\Config {
    class EvidenceSourceSettings
    {
        public static function directory(): ?string { return null; }
        public static function relativeDir(): string { return ''; }
        public static function base(): string { return ''; }
    }
}

namespace FakeGrc\Good\Services\Evidence {
    class EvidenceSourceFolder
    {
        public static function ensure(string $base, string $relative): ?string { return null; }
    }
}

namespace FakeGrc\Bad {
    class Dbtm extends \FakeGrc\Good\Dbtm {}
    class RiskIndicator extends Dbtm
    {
        // The date became an int: the contract must refuse it.
        public function recordValue(float $value, int $date, string $comment = '', bool $automatic = false): bool { return true; }
    }
    class RiskIndicatorValue extends Dbtm {}
    class Risk extends Dbtm
    {
        // 'in_treatment' renamed: risk_sync would write a value grcmanager no longer knows.
        public static function getStatuses(): array { return ['identified' => 1, 'ongoing' => 1, 'closed' => 1]; }
        public static function getTreatments(): array { return ['' => 1, 'accept' => 1, 'mitigate' => 1, 'transfer' => 1, 'avoid' => 1]; }
        public static function getDefaultProbabilityLabels(): array { return ['rare' => 1, 'possible' => 1, 'probable' => 1, 'certain' => 1]; }
        public static function getDefaultImpactLabels(): array { return ['low' => 1, 'medium' => 1, 'high' => 1, 'critical' => 1]; }
        public static function getCategories(): array { return ['technical' => 1]; }
    }
    class BackupCoverage
    {
        // import() needs a third parameter now.
        public static function canManage(): bool { return true; }
        public static function import(string $source, string $raw, int $entity): array { return []; }
    }
    class ApplicationSecurity extends Dbtm
    {
        // saveFor() is no longer static.
        public static function getForAppliance(int $appliancesId): ?array { return null; }
        public function saveFor(int $appliancesId, array $input): ?string { return null; }
    }
    class ProductSbom
    {
        // deleteSbom() is gone; statements() takes a string.
        public static function importSbom(int $appliancesId, string $version, string $content, string $fileName): array { return []; }
        public static function applianceOfSbom(int $sbomsId): int { return 0; }
        public static function statements(string $owner): array { return []; }
    }
}

namespace FakeGrc\Bad\Config {
    class EvidenceSourceSettings
    {
        // directory() returns a string now (no null for "not set").
        public static function directory(): string { return ''; }
        public static function relativeDir(): string { return ''; }
        public static function base(): string { return ''; }
    }
}

namespace FakeGrc\Bad\Services\Evidence {
    class EvidenceSourceFolder
    {
        public static function ensure(string $base, string $relative): ?string { return null; }
    }
}
