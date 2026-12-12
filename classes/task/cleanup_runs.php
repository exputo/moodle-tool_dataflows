<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace tool_dataflows\task;

/**
 * Removes old dataflow runs and log files.
 *
 * Runs keep the state of the flow, which can include the data it processed, and log
 * files can hold the same. Both are kept for the number of days set in the plugin
 * settings. The most recent run of each dataflow is always kept.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_runs extends \core\task\scheduled_task {
    /**
     * Get a descriptive name for this task.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task:cleanupruns', 'tool_dataflows');
    }

    /**
     * Remove runs and log files older than the retention period.
     */
    public function execute() {
        $days = (int) get_config('tool_dataflows', 'run_retention_days');

        $orphans = self::delete_orphaned_runs();
        mtrace("Deleted {$orphans} runs of dataflows that no longer exist.");

        if ($days <= 0) {
            mtrace('Run retention is not set; older runs and log files are kept.');
            return;
        }
        $cutoff = time() - $days * DAYSECS;
        $runs = self::delete_runs_before($cutoff);
        $files = self::delete_log_files_before($cutoff);
        mtrace("Deleted {$runs} runs and {$files} log files older than {$days} days.");
    }

    /**
     * Deletes runs whose dataflow has been deleted.
     *
     * @return int Number of runs deleted
     */
    public static function delete_orphaned_runs(): int {
        global $DB;
        $where = 'NOT EXISTS (SELECT 1 FROM {tool_dataflows} d WHERE d.id = {tool_dataflows_runs}.dataflowid)';
        $count = $DB->count_records_select('tool_dataflows_runs', $where);
        if ($count) {
            $DB->delete_records_select('tool_dataflows_runs', $where);
        }
        return $count;
    }

    /**
     * Deletes runs started before the given time, except the latest run of each dataflow.
     *
     * @param int $cutoff Unix time
     * @return int Number of runs deleted
     */
    public static function delete_runs_before(int $cutoff): int {
        global $DB;
        $where = 'timestarted < :cutoff
                  AND id NOT IN (SELECT latest.id
                                   FROM (SELECT MAX(id) AS id FROM {tool_dataflows_runs} GROUP BY dataflowid) latest)';
        $params = ['cutoff' => $cutoff];
        $count = $DB->count_records_select('tool_dataflows_runs', $where, $params);
        if ($count) {
            $DB->delete_records_select('tool_dataflows_runs', $where, $params);
        }
        return $count;
    }

    /**
     * Deletes dataflow log files last written before the given time.
     *
     * Only the locations the plugin writes logs to are touched: *.log files directly in
     * [dataroot]/tool_dataflows, and in its per-dataflow folders (named by dataflow id).
     * Empty per-dataflow folders are removed.
     *
     * @param int $cutoff Unix time
     * @return int Number of files deleted
     */
    public static function delete_log_files_before(int $cutoff): int {
        global $CFG;
        $base = $CFG->dataroot . DIRECTORY_SEPARATOR . 'tool_dataflows';
        if (!is_dir($base) || is_link($base)) {
            return 0;
        }
        $count = self::delete_logs_in($base, $cutoff);
        foreach (new \DirectoryIterator($base) as $entry) {
            if ($entry->isDot() || $entry->isLink() || !$entry->isDir() || !ctype_digit($entry->getFilename())) {
                continue;
            }
            $dir = $entry->getPathname();
            $count += self::delete_logs_in($dir, $cutoff);
            if (count(scandir($dir)) === 2) {
                rmdir($dir);
            }
        }
        return $count;
    }

    /**
     * Deletes *.log files directly in a folder that were last written before the given time.
     *
     * @param string $dir
     * @param int $cutoff Unix time
     * @return int Number of files deleted
     */
    private static function delete_logs_in(string $dir, int $cutoff): int {
        $count = 0;
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.log') ?: [] as $file) {
            if (!is_link($file) && is_file($file) && filemtime($file) < $cutoff && unlink($file)) {
                $count++;
            }
        }
        return $count;
    }
}
