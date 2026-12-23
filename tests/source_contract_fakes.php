<?php
// tests/source_contract_fakes.php — fake riskregister and sac classes for source_contract_test.php (0.1.3).
// Good = the shape grcbridge expects. Every other namespace changes exactly one thing.

namespace FakeSrc\RrGood {
    class Risk
    {
        public const TREATMENT_OPTIONS = ['Mitigate', 'Transfer', 'Avoid', 'Accept'];
        public const STATUSES = ['Open', 'In Treatment', 'Treated', 'Closed'];
        public function getFromDB($id) { return true; }
        public function update(array $input, $history = 1, $options = []) { return true; }
    }
    class Finding
    {
        public const STATUSES = ['Open', 'In Treatment', 'Treated', 'Closed'];
        public static function getTable($classname = null) { return 'glpi_plugin_riskregister_findings'; }
    }
    class Finding_Item
    {
        public static function getTable($classname = null) { return 'glpi_plugin_riskregister_findings_items'; }
    }
}

namespace FakeSrc\RrNoFinding {
    class Risk extends \FakeSrc\RrGood\Risk {}
    class Finding_Item extends \FakeSrc\RrGood\Finding_Item {}
}

namespace FakeSrc\RrStatusGone {
    class Risk extends \FakeSrc\RrGood\Risk
    {
        public const STATUSES = ['Open', 'Treated', 'Closed'];
    }
    class Finding extends \FakeSrc\RrGood\Finding {}
    class Finding_Item extends \FakeSrc\RrGood\Finding_Item {}
}

namespace FakeSrc\RrTreatmentRenamed {
    class Risk extends \FakeSrc\RrGood\Risk
    {
        public const TREATMENT_OPTIONS = ['Reduce', 'Transfer', 'Avoid', 'Accept'];
    }
    class Finding extends \FakeSrc\RrGood\Finding {}
    class Finding_Item extends \FakeSrc\RrGood\Finding_Item {}
}

namespace FakeSrc\RrFindingStatusNotList {
    class Risk extends \FakeSrc\RrGood\Risk {}
    class Finding extends \FakeSrc\RrGood\Finding
    {
        public const STATUSES = 'Open,Closed';
    }
    class Finding_Item extends \FakeSrc\RrGood\Finding_Item {}
}

namespace FakeSrc\RrUpdateStatic {
    class Risk
    {
        public const TREATMENT_OPTIONS = ['Mitigate', 'Transfer', 'Avoid', 'Accept'];
        public const STATUSES = ['Open', 'In Treatment', 'Treated', 'Closed'];
        public function getFromDB($id) { return true; }
        public static function update(array $input) { return true; }
    }
    class Finding extends \FakeSrc\RrGood\Finding {}
    class Finding_Item extends \FakeSrc\RrGood\Finding_Item {}
}

namespace FakeSrc\RrGetFromDbPrivate {
    class Risk
    {
        public const TREATMENT_OPTIONS = ['Mitigate', 'Transfer', 'Avoid', 'Accept'];
        public const STATUSES = ['Open', 'In Treatment', 'Treated', 'Closed'];
        private function getFromDB($id) { return true; }
        public function update(array $input) { return true; }
    }
    class Finding extends \FakeSrc\RrGood\Finding {}
    class Finding_Item extends \FakeSrc\RrGood\Finding_Item {}
}

namespace FakeSrc\SacGood {
    final class Summary
    {
        private const CLEARED_MARKER = 'Signal cleared on ';
    }
    final class FindingWriter {}
}
namespace FakeSrc\SacGood\Eol {
    final class EolScan {}
}

namespace FakeSrc\SacMarkerChanged {
    final class Summary
    {
        private const CLEARED_MARKER = 'Cleared on ';
    }
    final class FindingWriter {}
}
namespace FakeSrc\SacMarkerChanged\Eol {
    final class EolScan {}
}

namespace FakeSrc\SacNoMarker {
    final class Summary {}
    final class FindingWriter {}
}
namespace FakeSrc\SacNoMarker\Eol {
    final class EolScan {}
}

namespace FakeSrc\SacNoEolScan {
    final class Summary
    {
        private const CLEARED_MARKER = 'Signal cleared on ';
    }
    final class FindingWriter {}
}
