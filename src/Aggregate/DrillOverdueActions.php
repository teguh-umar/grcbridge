<?php
// src/Aggregate/DrillOverdueActions.php
//
// drill_overdue_actions = number of DR-drill improvement actions that are overdue.
// "Overdue" is drillreport's own rule (its ActionFollowup cron): date_due set and before today,
// status open or in_progress, and the drill not soft-deleted. All entities. Higher is worse.
//
// Pure core: calculate() takes the already-read rows. read() only SELECTs drillreport's tables
// (no public aggregate API exists there); nothing is written.
namespace GlpiPlugin\Grcbridge\Aggregate;

final class DrillOverdueActions
{
    /**
     * PURE.
     *
     * @param array<int,array<string,mixed>> $rows overdue action rows: id, plugin_drillreport_drills_id, date_due
     * @return array{value: float, actions: int, drills: int, oldest: string, message: string}
     */
    public static function calculate(array $rows): array
    {
        $drills = [];
        $oldest = '';
        foreach ($rows as $row) {
            $drills[(int) ($row['plugin_drillreport_drills_id'] ?? 0)] = true;
            $due = (string) ($row['date_due'] ?? '');
            if ($due !== '' && ($oldest === '' || $due < $oldest)) {
                $oldest = $due;
            }
        }
        $actions = count($rows);

        return [
            'value'   => (float) $actions,
            'actions' => $actions,
            'drills'  => count($drills),
            'oldest'  => $oldest,
            'message' => $actions === 0
                ? 'no overdue drill actions'
                : sprintf('%d overdue drill actions in %d drills, oldest due %s', $actions, count($drills), $oldest),
        ];
    }

    /**
     * Reader (staging-tested): the same WHERE as drillreport's ActionFollowup cron.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function read(string $today): array
    {
        global $DB;

        $rows = [];
        foreach ($DB->request([
            'SELECT'     => ['a.id', 'a.plugin_drillreport_drills_id', 'a.date_due'],
            'FROM'       => 'glpi_plugin_drillreport_actions AS a',
            'INNER JOIN' => [
                'glpi_plugin_drillreport_drills AS d' => ['ON' => ['a' => 'plugin_drillreport_drills_id', 'd' => 'id']],
            ],
            'WHERE'      => [
                'a.date_due'   => ['<', $today],
                'a.status'     => ['open', 'in_progress'],
                ['NOT' => ['a.date_due' => null]],
                'd.is_deleted' => 0,
            ],
        ]) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }
}
