<?php
// This file is part of Moodle - https://moodle.org/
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

use tool_dataflows\dataflow;
use tool_dataflows\run;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\task\cleanup_runs::class)]
/**
 * Old runs and log files are cleaned up.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\task\cleanup_runs
 */
final class cleanup_runs_test extends \advanced_testcase {
    /**
     * Set up before each test
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * Creates a dataflow.
     *
     * @return dataflow
     */
    private function create_dataflow(): dataflow {
        $dataflow = new dataflow();
        $dataflow->name = 'cleanup';
        $dataflow->save();
        return $dataflow;
    }

    /**
     * Adds a run to a dataflow, started at the given time.
     *
     * @param dataflow $dataflow
     * @param int $timestarted
     * @return run
     */
    private function add_run(dataflow $dataflow, int $timestarted): run {
        $run = new run();
        $run->dataflowid = $dataflow->id;
        $run->initialise((string) \tool_dataflows\local\execution\engine::STATUS_FINALISED, '');
        $run->timestarted = $timestarted;
        $run->save();
        return $run;
    }

    /**
     * Old runs are deleted, but the latest run of each dataflow is kept.
     */
    public function test_delete_runs_before(): void {
        global $DB;
        $old = time() - 100 * DAYSECS;
        $dataflow = $this->create_dataflow();
        $first = $this->add_run($dataflow, $old);
        $second = $this->add_run($dataflow, $old);
        $recent = $this->add_run($dataflow, time());

        // A dataflow whose only run is old keeps it.
        $quiet = $this->create_dataflow();
        $onlyrun = $this->add_run($quiet, $old);

        $this->assertEquals(2, cleanup_runs::delete_runs_before(time() - 90 * DAYSECS));
        $this->assertFalse($DB->record_exists('tool_dataflows_runs', ['id' => $first->id]));
        $this->assertFalse($DB->record_exists('tool_dataflows_runs', ['id' => $second->id]));
        $this->assertTrue($DB->record_exists('tool_dataflows_runs', ['id' => $recent->id]));
        $this->assertTrue($DB->record_exists('tool_dataflows_runs', ['id' => $onlyrun->id]));

        // Run names carry on from the highest number, so they stay unique.
        $next = $this->add_run($dataflow, time());
        $this->assertEquals(4, $next->name);
    }

    /**
     * Deleting a dataflow deletes its runs, and runs left by deleted dataflows are removed.
     */
    public function test_orphaned_runs(): void {
        global $DB;
        $dataflow = $this->create_dataflow();
        $this->add_run($dataflow, time());
        $dataflow->delete();
        $this->assertEquals(0, $DB->count_records('tool_dataflows_runs'));

        $DB->insert_record('tool_dataflows_runs', ['dataflowid' => 999999, 'name' => '1', 'timestarted' => time()]);
        $this->assertEquals(1, cleanup_runs::delete_orphaned_runs());
        $this->assertEquals(0, $DB->count_records('tool_dataflows_runs'));
    }

    /**
     * Only old log files in the plugin's log locations are deleted.
     */
    public function test_delete_log_files_before(): void {
        global $CFG;
        $base = $CFG->dataroot . '/tool_dataflows';
        $old = time() - 100 * DAYSECS;
        $files = [
            'old' => "$base/20200101_5.log",
            'oldrun' => "$base/5/20200101_120000000_1.log",
            'new' => "$base/7/20991231_120000000_1.log",
            'notlog' => "$base/5/output.csv",
            'otherdir' => "$base/archive/old.log",
        ];
        foreach ($files as $key => $file) {
            check_dir_exists(dirname($file));
            file_put_contents($file, 'x');
            touch($file, $key === 'new' ? time() : $old);
        }
        // An empty per-dataflow folder.
        check_dir_exists("$base/9");

        $this->assertEquals(2, cleanup_runs::delete_log_files_before(time() - 90 * DAYSECS));
        $this->assertFileDoesNotExist($files['old']);
        $this->assertFileDoesNotExist($files['oldrun']);
        $this->assertFileExists($files['new']);
        $this->assertFileExists($files['notlog']);
        $this->assertFileExists($files['otherdir']);
        $this->assertDirectoryDoesNotExist("$base/9");
    }

    /**
     * With retention set to 0, only orphaned runs are removed.
     */
    public function test_execute_without_retention(): void {
        global $DB;
        set_config('run_retention_days', 0, 'tool_dataflows');
        $dataflow = $this->create_dataflow();
        $this->add_run($dataflow, time() - 400 * DAYSECS);
        $this->add_run($dataflow, time() - 400 * DAYSECS);

        ob_start();
        (new cleanup_runs())->execute();
        ob_end_clean();
        $this->assertEquals(2, $DB->count_records('tool_dataflows_runs'));

        set_config('run_retention_days', 90, 'tool_dataflows');
        ob_start();
        (new cleanup_runs())->execute();
        ob_end_clean();
        $this->assertEquals(1, $DB->count_records('tool_dataflows_runs'));
    }
}
