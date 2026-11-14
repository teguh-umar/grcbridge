<?php
// src/RegisterWriter.php
//
// The ONLY class that writes to riskregister (the two-way half of risk_sync). It goes through the
// plugin's own Risk::update(), never raw SQL, so riskregister recomputes its score, level and
// review date itself (hub §0 rule 5: no raw writes to another plugin's tables).
namespace GlpiPlugin\Grcbridge;

use GlpiPlugin\Riskregister\Risk;
use Toolbox;

final class RegisterWriter
{
    /**
     * @param array<string,mixed> $fields native riskregister columns (name, treatment_option, status, users_id_manager)
     */
    public static function updateRisk(int $id, array $fields): bool
    {
        $risk = new Risk();
        if (!$risk->getFromDB($id)) {
            return false;
        }
        if (!$risk->update(['id' => $id] + $fields)) {
            Toolbox::logInFile('grcbridge', sprintf("RegisterWriter::updateRisk(#%d): update() returned false\n", $id));

            return false;
        }

        return true;
    }
}
