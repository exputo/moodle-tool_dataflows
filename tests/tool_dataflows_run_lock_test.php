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

namespace tool_dataflows;

use Symfony\Component\Yaml\Yaml;
use tool_dataflows\local\execution\engine;
use tool_dataflows\local\step\connector_debugging;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\execution\engine::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\run::class)]
/**
 * Runs and dataflow locks: a blocked attempt leaves nothing behind, and stale lock metadata is replaced.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\execution\engine
 * @covers \tool_dataflows\run
 */
final class tool_dataflows_run_lock_test extends \advanced_testcase {
    /**
     * Set up before each test
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        // PostgreSQL advisory locks are re-entrant within one connection, so two engines in this
        // process would both get the lock. Record locks refuse a second holder, as another process would.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
    }

    /**
     * Creates an enabled dataflow with one step, which does not allow concurrent runs.
     *
     * @return dataflow
     */
    private function create_dataflow(): dataflow {
        $dataflow = new dataflow();
        $dataflow->name = 'locked';
        $dataflow->enabled = true;
        $dataflow->concurrencyenabled = false;
        $dataflow->save();

        $step = new step();
        $step->name = 'debug';
        $step->type = connector_debugging::class;
        $step->config = Yaml::dump([]);
        $dataflow->add_step($step);
        return $dataflow;
    }

    public function test_blocked_attempt_creates_no_run(): void {
        global $DB;
        $dataflow = $this->create_dataflow();

        ob_start();
        $holder = new engine($dataflow, false, false);
        $holder->initialise();
        try {
            $blocked = new engine($dataflow, false, false);
            $blocked->execute();

            $this->assertNotFalse($blocked->is_blocked());
            $this->assertEquals(1, $DB->count_records('tool_dataflows_runs', ['dataflowid' => $dataflow->id]));
            $this->assertEquals(1, $DB->count_records('tool_dataflows_lock_metadata', ['dataflowid' => $dataflow->id]));
        } finally {
            $holder->abort();
            ob_end_clean();
        }
        $this->assertEquals(0, $DB->count_records('tool_dataflows_lock_metadata', ['dataflowid' => $dataflow->id]));
    }

    public function test_stale_lock_metadata_is_replaced(): void {
        global $DB;
        $dataflow = $this->create_dataflow();
        // Left behind by a process that died while holding the lock.
        $DB->insert_record('tool_dataflows_lock_metadata', ['dataflowid' => $dataflow->id, 'timestamp' => 1, 'processid' => 1]);

        ob_start();
        $engine = new engine($dataflow, false, false);
        $engine->initialise();
        try {
            $this->assertFalse($engine->is_blocked());
            $records = $DB->get_records('tool_dataflows_lock_metadata', ['dataflowid' => $dataflow->id]);
            $this->assertCount(1, $records);
            $this->assertEquals(getmypid(), reset($records)->processid);
        } finally {
            $engine->abort();
            ob_end_clean();
        }
    }

    public function test_blocked_without_metadata_is_still_blocked(): void {
        global $DB;
        $dataflow = $this->create_dataflow();

        ob_start();
        $holder = new engine($dataflow, false, false);
        $holder->initialise();
        try {
            $DB->delete_records('tool_dataflows_lock_metadata', ['dataflowid' => $dataflow->id]);
            $blocked = new engine($dataflow, false, false);
            $blocked->execute();

            $metadata = $blocked->is_blocked();
            $this->assertNotFalse($metadata);
            $this->assertNull($metadata->timestamp);
            $this->assertSame('Lock holder unknown', engine::describe_lock(false));
        } finally {
            $holder->abort();
            ob_end_clean();
        }
    }

    public function test_run_names_follow_the_highest_existing_name(): void {
        global $DB;
        $dataflow = $this->create_dataflow();
        $dataflow->concurrencyenabled = true;
        $dataflow->save();

        ob_start();
        $first = new engine($dataflow, false, false);
        $second = new engine($dataflow, false, false);
        ob_end_clean();

        $names = $DB->get_fieldset_select('tool_dataflows_runs', 'name', 'dataflowid = ?', [$dataflow->id]);
        sort($names);
        $this->assertEquals(['1', '2'], $names);
        unset($first, $second);
    }
}
