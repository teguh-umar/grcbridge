<?php

declare(strict_types=1);

namespace GlpiPlugin\Grcbridge\Aggregate;

/**
 * backup_report_file (0.1.0-rc28, "option A"): the daily backup report as a file in a sub-folder of
 * grcmanager's evidence folder (grcmanager 2.109.0+, issue #1449), so a dated evidence of an
 * ISO 27001 control (A.8.13) can follow it ("Renewal from a watched source").
 *
 * Pure file part: the caller gives the real path of the sub-folder. The file is written under a
 * hidden temporary name and renamed when complete (grcmanager ignores hidden files), one file per
 * day, never deleted by this plugin. The content is the same CSV as the backup push (host, ip, job,
 * last_success, last_attempt, result), already formula-safe.
 */
final class BackupReportFile
{
    /** Sub-folder of the evidence folder an administrator picks as the evidence source. */
    public const SUBFOLDER = 'backup-report';

    public static function fileName(int $now): string
    {
        return 'backupinfo-' . date('Ymd', $now) . '.csv';
    }

    /**
     * Writes (or replaces, same day) the day's file in $dir. $dir must be an existing real directory.
     *
     * @return array{ok: bool, file: string, error: string}
     */
    public static function write(string $dir, string $csv, int $now): array
    {
        $name = self::fileName($now);
        if (!is_dir($dir) || is_link($dir)) {
            return ['ok' => false, 'file' => $name, 'error' => 'evidence sub-folder is not a directory'];
        }
        $final = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
        if (is_link($final)) {
            return ['ok' => false, 'file' => $name, 'error' => 'target is a link'];
        }
        $tmp = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . '.' . $name . '.tmp';
        if (@file_put_contents($tmp, $csv, LOCK_EX) === false) {
            @unlink($tmp);
            return ['ok' => false, 'file' => $name, 'error' => 'cannot write in the evidence sub-folder'];
        }
        // rename() replaces an existing file on POSIX; on Windows it fails when the target exists.
        if (is_file($final)) {
            @unlink($final);
        }
        if (!@rename($tmp, $final)) {
            @unlink($tmp);
            return ['ok' => false, 'file' => $name, 'error' => 'cannot move the finished file into place'];
        }

        return ['ok' => true, 'file' => $name, 'error' => ''];
    }
}
