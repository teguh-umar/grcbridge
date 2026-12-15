<?php
// src/Aggregate/BackupCoveragePush.php
//
// Pure builder for the backup_coverage_push mapping: turns backupinfo data into
// rows for grcmanager's Backup coverage import, and serialises them as CSV.
//   rowsFromApi()  rows of Api::backupObjects() (backupinfo 0.6.0, REVISION 1);
//   rows()         DbObjectStore::matched() objects (backupinfo 0.5.x).
//
// No DB, no session: the runner (Cron) limits the data to the active entity
// before calling either. v1 pushes the active entity only; the message says so.
namespace GlpiPlugin\Grcbridge\Aggregate;

final class BackupCoveragePush
{
    public const COLUMNS = ['host', 'ip', 'job', 'last_success', 'last_attempt', 'result'];

    /** Source label understood by grcmanager (there is no Vinchin/Veritas label). */
    public const SOURCE = 'other';

    /**
     * Build one row per backupinfo object that is not source_deleted.
     *
     * @param list<array{
     *   name:string, ip:string, job_name:string,
     *   last_backup:string|null, abnormal_chain:string|null, source_deleted:int,
     *   itemtype:string|null, items_id:int|null, match_state:string|null
     * }> $objects
     * @return list<array{
     *   host:string, ip:string, job:string,
     *   last_success:string, last_attempt:string, result:string
     * }>
     */
    public static function rows(array $objects): array
    {
        $out = [];
        foreach ($objects as $obj) {
            if ((int) ($obj['source_deleted'] ?? 0) === 1) {
                continue;
            }
            $last = (string) ($obj['last_backup'] ?? '');
            $out[] = [
                'host'         => (string) ($obj['name'] ?? ''),
                'ip'           => (string) ($obj['ip'] ?? ''),
                'job'          => (string) ($obj['job_name'] ?? ''),
                'last_success' => $last,
                'last_attempt' => $last,
                'result'       => self::normalizeResult($obj),
            ];
        }

        return $out;
    }

    /**
     * One row per Api row (a backup object and job). last_result is already
     * success | warning | failed | unknown, which grcmanager reads as it is.
     *
     * @param list<array<string,mixed>> $apiRows rows of Api::backupObjects()
     * @return list<array{
     *   host:string, ip:string, job:string,
     *   last_success:string, last_attempt:string, result:string
     * }>
     */
    public static function rowsFromApi(array $apiRows): array
    {
        $out = [];
        foreach ($apiRows as $row) {
            $out[] = [
                'host'         => (string) ($row['name'] ?? ''),
                'ip'           => (string) ($row['ip'] ?? ''),
                'job'          => (string) ($row['job_name'] ?? ''),
                'last_success' => (string) ($row['last_success'] ?? ''),
                'last_attempt' => (string) ($row['last_attempt'] ?? ''),
                'result'       => (string) ($row['last_result'] ?? ''),
            ];
        }

        return $out;
    }

    private static function normalizeResult(array $obj): string
    {
        // backupinfo stores abnormal_chain as a tinyint 0/1: "0" is not a failure.
        if ((int) ($obj['abnormal_chain'] ?? 0) !== 0) {
            return 'failed';
        }
        if ((string) ($obj['last_backup'] ?? '') !== '') {
            return 'ok';
        }

        return '';
    }

    /**
     * CSV formula neutralisation (OWASP): a text cell that starts with = + - @ TAB or CR gets a leading
     * apostrophe, so a spreadsheet never reads it as a formula. Only the three text cells that come from
     * the backup tool (host, ip, job) go through it; dates and the result are written by this class.
     * grcmanager's reader keeps the apostrophe as part of the text (it does not strip it).
     */
    public static function neutralise(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
    }

    /**
     * Serialise rows as CSV with header line. UTF-8, LF, proper quoting via fputcsv.
     *
     * @param list<array{
     *   host:string, ip:string, job:string,
     *   last_success:string, last_attempt:string, result:string
     * }> $rows
     * @return string
     */
    public static function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }
        // $escape = '' is the PHP 9 default and what grcmanager's reader (fgetcsv, escape '') expects.
        fputcsv($handle, self::COLUMNS, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, [
                self::neutralise($row['host']),
                self::neutralise($row['ip']),
                self::neutralise($row['job']),
                $row['last_success'],
                $row['last_attempt'],
                $row['result'],
            ], ',', '"', '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return str_replace("\r\n", "\n", $csv);
    }
}
