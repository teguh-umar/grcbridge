<?php
// src/Writer.php
//
// The ONLY class that references grcmanager classes. Everything else reads our
// own tables or calls this class.
//
// Writes one bridge value per KRI per day: before recording, deletes today's
// `grcbridge:` rows for this KRI, then calls RiskIndicator::recordValue().
// Updates the mapping row with last_run / last_status / last_value / last_message.
namespace GlpiPlugin\Grcbridge;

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
