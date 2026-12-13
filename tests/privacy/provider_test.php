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

namespace tool_dataflows\privacy;

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use tool_dataflows\dataflow;
use tool_dataflows\local\event_processor;
use tool_dataflows\step;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\privacy\provider::class)]
/**
 * Privacy provider tests.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\privacy\provider
 */
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var \stdClass The author of the dataflow. */
    private $author;

    /** @var \stdClass A user with no dataflow data. */
    private $other;

    /** @var dataflow */
    private $dataflow;

    /** @var step */
    private $step;

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        $this->author = $this->getDataGenerator()->create_user();
        $this->other = $this->getDataGenerator()->create_user();

        $this->setUser($this->author);
        $this->dataflow = new dataflow();
        $this->dataflow->name = 'authored';
        $this->dataflow->save();
        $this->step = new step();
        $this->step->name = 'noop';
        $this->step->type = \tool_dataflows\local\step\connector_noop::class;
        $this->dataflow->add_step($this->step);
        $this->setUser(null);

        $DB->set_field('tool_dataflows', 'userid', $this->author->id, ['id' => $this->dataflow->id]);
        $DB->set_field('tool_dataflows_steps', 'userid', $this->author->id, ['id' => $this->step->id]);
        $DB->insert_record('tool_dataflows_runs', (object) [
            'dataflowid' => $this->dataflow->id, 'userid' => $this->author->id, 'status' => 'finalised',
            'timestarted' => time(), 'name' => '1',
        ]);
    }

    /**
     * Queue an event naming the user.
     *
     * Core does not cast event ids, so they are usually strings in the stored JSON.
     *
     * @param int $userid
     * @param bool $asstring store the id as a string, as core usually does
     * @param string $key userid or relateduserid
     */
    private function queue_event(int $userid, bool $asstring = true, string $key = 'userid'): void {
        $id = $asstring ? (string) $userid : $userid;
        $data = ['eventname' => '\\core\\event\\course_viewed', 'userid' => '0', 'courseid' => '1',
            'relateduserid' => null, 'anonymous' => 0];
        $data[$key] = $id;
        event_processor::add_triggered_event($this->dataflow->id, $this->step->id, json_encode($data));
    }

    public function test_get_metadata(): void {
        $items = provider::get_metadata(new \core_privacy\local\metadata\collection('tool_dataflows'))->get_collection();
        $tables = array_map(fn($item) => $item->get_name(), $items);
        $expected = [
            'tool_dataflows',
            'tool_dataflows_steps',
            'tool_dataflows_runs',
            'tool_dataflows_events',
            'tool_dataflows_versions',
        ];
        foreach ($expected as $table) {
            $this->assertContains($table, $tables);
        }
        $this->assertNotContains('tool_dataflows_logs', $tables);
    }

    public function test_get_contexts_for_userid(): void {
        $this->assertEquals(
            [\context_system::instance()->id],
            provider::get_contexts_for_userid($this->author->id)->get_contextids()
        );
        $this->assertEmpty(provider::get_contexts_for_userid($this->other->id)->get_contextids());

        $this->queue_event($this->other->id);
        $this->assertEquals(
            [\context_system::instance()->id],
            provider::get_contexts_for_userid($this->other->id)->get_contextids()
        );
    }

    public function test_get_users_in_context(): void {
        $userlist = new userlist(\context_system::instance(), 'tool_dataflows');
        provider::get_users_in_context($userlist);
        $this->assertEquals([$this->author->id], array_values($userlist->get_userids()));

        // Users named in queued events are listed too.
        $this->queue_event($this->other->id, true, 'relateduserid');
        $userlist = new userlist(\context_system::instance(), 'tool_dataflows');
        provider::get_users_in_context($userlist);
        $ids = array_values($userlist->get_userids());
        sort($ids);
        $expected = [(int) $this->author->id, (int) $this->other->id];
        sort($expected);
        $this->assertEquals($expected, array_map('intval', $ids));
    }

    public function test_export_user_data(): void {
        $context = \context_system::instance();
        $this->export_context_data_for_user($this->author->id, $context, 'tool_dataflows');
        $writer = writer::with_context($context);
        $this->assertTrue($writer->has_any_data());

        $base = get_string('pluginname', 'tool_dataflows');
        $dataflows = $writer->get_data([$base, get_string('privacy:metadata:dataflows', 'tool_dataflows')]);
        $this->assertSame('authored', $dataflows->dataflows[0]['name']);
        $steps = $writer->get_data([$base, get_string('privacy:metadata:steps', 'tool_dataflows')]);
        $this->assertSame('noop', $steps->steps[0]['name']);
        $this->assertArrayNotHasKey('config', $steps->steps[0]);
        $runs = $writer->get_data([$base, get_string('privacy:metadata:runs', 'tool_dataflows')]);
        $this->assertCount(1, $runs->runs);
    }

    public function test_export_user_data_includes_queued_events(): void {
        $this->queue_event($this->other->id);
        $context = \context_system::instance();
        $this->export_context_data_for_user($this->other->id, $context, 'tool_dataflows');
        $writer = writer::with_context($context);
        $base = get_string('pluginname', 'tool_dataflows');
        $events = $writer->get_data([$base, get_string('privacy:metadata:events', 'tool_dataflows')]);
        $this->assertCount(1, $events->events);
        $this->assertEquals($this->other->id, $events->events[0]['eventdata']->userid);
    }

    public function test_delete_data_for_user_keeps_configuration(): void {
        global $DB;
        $this->queue_event($this->author->id);
        $this->queue_event($this->author->id, false, 'relateduserid');
        $this->queue_event($this->other->id);

        $context = \context_system::instance();
        provider::delete_data_for_user(new approved_contextlist($this->author, 'tool_dataflows', [$context->id]));

        $this->assertTrue($DB->record_exists('tool_dataflows', ['id' => $this->dataflow->id]));
        $this->assertTrue($DB->record_exists('tool_dataflows_steps', ['id' => $this->step->id]));
        foreach (['tool_dataflows', 'tool_dataflows_steps'] as $table) {
            $this->assertFalse($DB->record_exists($table, ['userid' => $this->author->id]));
            $this->assertFalse($DB->record_exists($table, ['usermodified' => $this->author->id]));
        }
        $this->assertFalse($DB->record_exists('tool_dataflows_runs', ['userid' => $this->author->id]));
        $this->assertSame(1, $DB->count_records('tool_dataflows_runs'));
        // Only the author's queued event is removed.
        $this->assertSame(1, $DB->count_records('tool_dataflows_events'));
        $this->assertEmpty(provider::get_contexts_for_userid($this->author->id)->get_contextids());
    }

    public function test_delete_data_for_user_without_data(): void {
        global $DB;
        // Previously failed with a coding_exception from get_in_or_equal() on an empty list.
        $context = \context_system::instance();
        provider::delete_data_for_user(new approved_contextlist($this->other, 'tool_dataflows', [$context->id]));
        $this->assertTrue($DB->record_exists('tool_dataflows', ['userid' => $this->author->id]));
    }

    public function test_delete_data_for_users(): void {
        global $DB;
        $context = \context_system::instance();
        provider::delete_data_for_users(new approved_userlist(
            $context,
            'tool_dataflows',
            [$this->author->id, $this->other->id]
        ));
        $this->assertTrue($DB->record_exists('tool_dataflows', ['id' => $this->dataflow->id]));
        $this->assertFalse($DB->record_exists('tool_dataflows', ['userid' => $this->author->id]));
    }

    public function test_delete_data_for_all_users_in_context(): void {
        global $DB;
        $this->queue_event($this->other->id);
        provider::delete_data_for_all_users_in_context(\context_system::instance());

        $this->assertTrue($DB->record_exists('tool_dataflows', ['id' => $this->dataflow->id]));
        $this->assertTrue($DB->record_exists('tool_dataflows_steps', ['id' => $this->step->id]));
        $this->assertFalse($DB->record_exists_select('tool_dataflows', 'userid > 0 OR usermodified > 0'));
        $this->assertFalse($DB->record_exists_select('tool_dataflows_runs', 'userid > 0'));
        $this->assertSame(0, $DB->count_records('tool_dataflows_events'));
    }
}
