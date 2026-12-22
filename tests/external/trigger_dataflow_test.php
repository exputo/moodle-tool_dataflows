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

namespace tool_dataflows\external;

use core\task\manager;
use tool_dataflows\dataflow;
use tool_dataflows\step;
use tool_dataflows\task\process_dataflow_ad_hoc;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\external\trigger_dataflow::class)]
/**
 * The trigger_dataflow web service.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\external\trigger_dataflow
 */
final class trigger_dataflow_test extends \advanced_testcase {
    /**
     * Create a dataflow with a web service trigger.
     *
     * @param bool $enabled
     * @return dataflow
     */
    private function create_dataflow(bool $enabled = true): dataflow {
        $dataflow = new dataflow();
        $dataflow->name = 'ws';
        $dataflow->enabled = $enabled;
        $dataflow->save();

        $trigger = new step();
        $trigger->name = 'trigger';
        $trigger->type = \tool_dataflows\local\step\trigger_webservice::class;
        $dataflow->add_step($trigger);

        $writer = new step();
        $writer->name = 'noop';
        $writer->type = \tool_dataflows\local\step\connector_noop::class;
        $writer->depends_on([$trigger]);
        $dataflow->add_step($writer);
        return $dataflow;
    }

    /**
     * An admin can queue an enabled dataflow when automatic runs are on.
     */
    public function test_queues_dataflow(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'tool_dataflows');
        $dataflow = $this->create_dataflow();

        $this->assertSame(['id' => (int) $dataflow->id], trigger_dataflow::execute(['id' => $dataflow->id]));
        $this->assertCount(1, manager::get_adhoc_tasks(process_dataflow_ad_hoc::class));
    }

    /**
     * Nothing is queued while automatic runs are disabled in the plugin settings.
     */
    public function test_refuses_when_plugin_disabled(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 0, 'tool_dataflows');
        $dataflow = $this->create_dataflow();

        try {
            trigger_dataflow::execute(['id' => $dataflow->id]);
            $this->fail('Expected an exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('plugin_disabled', $e->errorcode);
        }
        $this->assertEmpty(manager::get_adhoc_tasks(process_dataflow_ad_hoc::class));
    }

    /**
     * A disabled dataflow is not queued.
     */
    public function test_refuses_disabled_dataflow(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'tool_dataflows');
        $dataflow = $this->create_dataflow(false);

        try {
            trigger_dataflow::execute(['id' => $dataflow->id]);
            $this->fail('Expected an exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('running_disabled_dataflow', $e->errorcode);
        }
        $this->assertEmpty(manager::get_adhoc_tasks(process_dataflow_ad_hoc::class));
    }

    /**
     * Users without the capability cannot trigger a dataflow.
     */
    public function test_requires_capability(): void {
        $this->resetAfterTest();
        set_config('enabled', 1, 'tool_dataflows');
        $dataflow = $this->create_dataflow();
        $this->setUser($this->getDataGenerator()->create_user());

        $this->expectException(\required_capability_exception::class);
        trigger_dataflow::execute(['id' => $dataflow->id]);
    }

    /**
     * The upgrade keeps accounts whose tokens could call the service before able to, and no others.
     */
    public function test_upgrade_keeps_token_holders(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/admin/tool/dataflows/db/upgrade.php');
        $this->resetAfterTest();
        set_config('enabled', 1, 'tool_dataflows');
        $dataflow = $this->create_dataflow();
        $service = $DB->get_record('external_services', ['shortname' => 'dataflow_service'], '*', MUST_EXIST);
        $caller = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        \core_external\util::generate_token(EXTERNAL_TOKEN_PERMANENT, $service, $caller->id, \context_system::instance());
        $context = \context_system::instance();
        $this->assertFalse(has_capability('tool/dataflows:triggerdataflow', $context, $caller));

        $this->expectOutputRegex('/Dataflow web service callers/');
        xmldb_tool_dataflows_keep_trigger_service_callers();
        // Safe to repeat.
        xmldb_tool_dataflows_keep_trigger_service_callers();

        $this->assertTrue(has_capability('tool/dataflows:triggerdataflow', $context, $caller));
        $this->assertFalse(has_capability('tool/dataflows:triggerdataflow', $context, $other));
        $this->assertEquals(1, $DB->count_records(
            'external_services_users',
            ['externalserviceid' => $service->id, 'userid' => $caller->id]
        ));
        $this->setUser($caller);
        $this->assertSame(['id' => (int) $dataflow->id], trigger_dataflow::execute(['id' => $dataflow->id]));
    }
}
