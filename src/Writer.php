<?php
// src/Writer.php
//
// The ONLY class that references grcmanager classes (KRIs and Risks). Everything else reads our
// own tables or calls this class.
//
// Writes one bridge value per KRI per day: before recording, deletes today's
// `grcbridge:` rows for this KRI, then calls RiskIndicator::recordValue().
// Updates the mapping row with last_run / last_status / last_value / last_message.
namespace GlpiPlugin\Grcbridge;

use GlpiPlugin\Grcmanager\Risk;
use GlpiPlugin\Grcmanager\RiskIndicator;
use GlpiPlugin\Grcmanager\RiskIndicatorValue;
use Toolbox;

final class Writer
{
    /** Every comment the bridge writes starts with this prefix. */
    private const COMMENT_PREFIX = 'grcbridge:';

    /**
     * Write one aggregate value for one mapping.
     *
     * @param array{id:int, source:string, kri_id:int, is_active:int} $mapping
     * @param float                                                   $value
     * @param string                                                  $date  'Y-m-d'
     * @param string                                                  $comment
     * @return array{ok: bool, status: string, message: string}
     */
    public static function write(array $mapping, float $value, string $date, string $comment): array
    {
        $kriId = (int) $mapping['kri_id'];

        // GR-4 double-check: the KRI must exist and be manual + active.
        $kri = new RiskIndicator();
        if (!$kri->getFromDB($kriId)) {
            return ['ok' => false, 'status' => 'skipped',
                'message' => sprintf('KRI #%d missing', $kriId)];
        }
        if ((string) ($kri->fields['source'] ?? '') !== 'manual') {
            return ['ok' => false, 'status' => 'skipped',
                'message' => sprintf('KRI #%d not manual', $kriId)];
        }
        if ((int) ($kri->fields['is_active'] ?? 0) !== 1) {
            return ['ok' => false, 'status' => 'skipped',
                'message' => sprintf('KRI #%d inactive', $kriId)];
        }

        // One bridge value per KRI per day: delete today's automatic grcbridge: rows,
        // then record. Never touch rows without the grcbridge: prefix (e.g. a manual
        // value typed by an admin in the KRI UI).
        (new RiskIndicatorValue())->deleteByCriteria([
            'plugin_grcmanager_riskindicators_id' => $kriId,
            'value_date'                         => $date,
            'is_automatic'                       => 1,
            'comment'                            => ['LIKE', self::COMMENT_PREFIX . '%'],
        ]);

        $ok = $kri->recordValue($value, $date, self::COMMENT_PREFIX . $comment, true);

        if (!$ok) {
            Toolbox::logInFile('grcbridge', sprintf(
                "write mapping id=%d source=%s kri_id=%d: recordValue() returned false\n",
                (int) $mapping['id'], (string) $mapping['source'], $kriId
            ));
            return ['ok' => false, 'status' => 'error',
                'message' => sprintf('recordValue() failed for KRI #%d', $kriId)];
        }

        return ['ok' => true, 'status' => 'ok',
            'message' => sprintf('wrote %.2f to KRI #%d', $value, $kriId)];
    }

    /* ------------------------------------------------------------------ */
    /* Risks (risk_sync). Public API only: Risk::add() / update().        */
    /* ------------------------------------------------------------------ */

    /** @return int|false new grcmanager risk id */
    public static function createRisk(array $fields)
    {
        $risk = new Risk();
        $id   = $risk->add($fields + ['status' => 'identified', 'treatment' => '']);
        if (!$id) {
            Toolbox::logInFile('grcbridge', sprintf("createRisk(%s): add() returned false
", (string) ($fields['title'] ?? '')));
            return false;
        }

        return (int) $id;
    }

    /**
     * The grcmanager risks as they are now, keyed by id (SELECT only).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function riskRows(): array
    {
        global $DB;

        $rows = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'title', 'treatment', 'status', 'users_id', 'date_mod'],
            'FROM'   => Risk::getTable(),
        ]) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        return $rows;
    }

    /** @return string 'ok' | 'gone' (deleted in grcmanager) | 'failed' */
    public static function updateRisk(int $id, array $fields, bool $reopen = false): string
    {
        $risk = new Risk();
        if (!$risk->getFromDB($id)) {
            return 'gone';
        }
        if ($reopen) {
            $fields['status'] = 'identified';
        }
        if (!$risk->update(['id' => $id] + $fields)) {
            Toolbox::logInFile('grcbridge', sprintf("updateRisk(#%d): update() returned false
", $id));
            return 'failed';
        }

        return 'ok';
    }

    /**
     * Close a risk whose source is closed or deleted. Never deletes. grcmanager may refuse (a
     * mitigated or transferred risk needs a treatment action to close): then 'refused', retried
     * on the next run.
     *
     * @return string 'closed' | 'gone' | 'refused'
     */
    public static function closeRisk(int $id): string
    {
        $risk = new Risk();
        if (!$risk->getFromDB($id)) {
            return 'gone';
        }
        if ((string) ($risk->fields['status'] ?? '') === 'closed') {
            return 'closed';
        }

        return $risk->update(['id' => $id, 'status' => 'closed']) ? 'closed' : 'refused';
    }

    /**
     * Update the mapping row after a run.
     *
     * @param int    $mappingId
     * @param string $status   'ok' | 'skipped' | 'error'
     * @param float|null $value
     * @param string $message
     */
    public static function updateMapping(int $mappingId, string $status, ?float $value, string $message): void
    {
        global $DB;

        $DB->update('glpi_plugin_grcbridge_mappings', [
            'last_run'     => date('Y-m-d H:i:s'),
            'last_status'  => $status,
            'last_value'   => $value,
            'last_message' => $message,
            'date_mod'     => date('Y-m-d H:i:s'),
        ], ['id' => $mappingId]);
    }
}
