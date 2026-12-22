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
use tool_dataflows\local\step\connector_update_user;

#[\PHPUnit\Framework\Attributes\CoversTrait(\tool_dataflows\local\step\update_user_trait::class)]
/**
 * The update user step only changes allowed fields of ordinary accounts.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\step\update_user_trait
 */
final class tool_dataflows_update_user_test extends \advanced_testcase {
    /**
     * Set up before each test
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Runs a dataflow with a single update user step.
     *
     * @param mixed $userid
     * @param array $fields
     * @return \moodle_exception|null The exception that aborted the run, if any.
     */
    private function run_update($userid, array $fields): ?\moodle_exception {
        $dataflow = new dataflow();
        $dataflow->name = 'update-user';
        $dataflow->enabled = true;
        $dataflow->save();

        $step = new step();
        $step->name = 'update';
        $step->type = connector_update_user::class;
        $step->config = Yaml::dump(['userid' => $userid, 'fields' => $fields]);
        $dataflow->add_step($step);

        ob_start();
        try {
            $engine = new engine(new dataflow($dataflow->id), false, false);
            $engine->execute();
            return null;
        } catch (\moodle_exception $e) {
            return $e;
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Allowed fields are updated and an event is fired.
     */
    public function test_updates_allowed_fields(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $sink = $this->redirectEvents();

        $this->assertNull($this->run_update($user->id, ['firstname' => 'Ada', 'city' => 'London']));

        $record = $DB->get_record('user', ['id' => $user->id]);
        $this->assertEquals('Ada', $record->firstname);
        $this->assertEquals('London', $record->city);
        $events = array_filter($sink->get_events(), fn($event) => $event instanceof \core\event\user_updated);
        $this->assertCount(1, $events);
    }

    /** @var array custom profile field value each user_updated observer call saw */
    public static $seen = [];

    /**
     * Test observer: records the colour profile field as stored when user_updated fires.
     *
     * @param \core\event\user_updated $event
     */
    public static function record_colour(\core\event\user_updated $event): void {
        global $DB;
        $fieldid = $DB->get_field('user_info_field', 'id', ['shortname' => 'colour']);
        self::$seen[] = $DB->get_field('user_info_data', 'data', ['userid' => $event->relateduserid, 'fieldid' => $fieldid]);
    }

    /**
     * The user_updated event is fired once, after custom profile fields are saved, so observers see the new values.
     */
    public function test_event_follows_profile_fields(): void {
        $this->getDataGenerator()->create_custom_profile_field(['shortname' => 'colour', 'name' => 'Colour', 'datatype' => 'text']);
        $user = $this->getDataGenerator()->create_user();
        self::$seen = [];
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => '\\core\\event\\user_updated',
            'callback' => [self::class, 'record_colour'],
            'internal' => true,
        ]]);

        $this->assertNull($this->run_update($user->id, ['city' => 'Paris', 'profile_field_colour' => 'blue']));

        \core\event\manager::phpunit_reset();
        $this->assertEquals(['blue'], self::$seen);
    }

    /**
     * A user update made by a dataflow queues no dataflow, so two flows that update users on user_updated do not loop.
     */
    public function test_own_update_queues_no_dataflow(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/lib.php');
        // The observer is non-internal, so it only sees events once their transaction commits.
        $this->preventResetByRollback();
        set_config('enabled', 1, 'tool_dataflows');
        $user = $this->getDataGenerator()->create_user();

        $listener = new dataflow();
        $listener->name = 'listener';
        $listener->enabled = true;
        $listener->save();
        $trigger = new step();
        $trigger->name = 'trigger';
        $trigger->type = \tool_dataflows\local\step\trigger_event::class;
        $trigger->config = Yaml::dump(['eventname' => '\\core\\event\\user_updated', 'executionpolicy' => 'adhocqueued']);
        $listener->add_step($trigger);
        $update = new step();
        $update->name = 'update';
        $update->type = \tool_dataflows\local\step\flow_update_user::class;
        $update->config = Yaml::dump(['userid' => '${{ steps.trigger.event.relateduserid }}', 'fields' => ['city' => 'Rome']]);
        $update->depends_on([$trigger]);
        $listener->add_step($update);
        \tool_dataflows\local\event_processor::invalidate_trigger_map();

        // An ordinary update is queued for the listening flow.
        user_update_user((object) ['id' => $user->id, 'city' => 'Oslo'], false);
        $this->assertEquals(1, $DB->count_records('tool_dataflows_events', ['dataflowid' => $listener->id]));
        $DB->delete_records('tool_dataflows_events');

        // A dataflow's update is not, though the event is still fired for other observers.
        $sink = $this->redirectEvents();
        $this->assertNull($this->run_update($user->id, ['city' => 'Paris']));
        $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof \core\event\user_updated));
        $sink->close();
        $this->assertCount(1, $events);
        \tool_dataflows\local\event_processor::process_event($events[0]);
        $this->assertEquals(0, $DB->count_records('tool_dataflows_events', ['dataflowid' => $listener->id]));
    }

    /**
     * Fields outside the allowlist are refused when saved and when run.
     */
    public function test_refuses_other_fields(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();

        $steptype = new connector_update_user();
        $result = $steptype->validate_config((object) ['userid' => $user->id, 'fields' => ['username' => 'x']]);
        $this->assertArrayHasKey('config_fields', $result);
        $this->assertTrue($steptype->validate_config((object) ['userid' => $user->id, 'fields' => [
            'email' => 'a@example.com', 'profile_field_colour' => 'blue', 'suspended' => 1, 'auth' => 'manual',
        ]]));

        // Such a step cannot be saved, so it can never run.
        foreach (['deleted', 'id', 'username', 'mnethostid', 'confirmed', 'policyagreed'] as $field) {
            try {
                $this->run_update($user->id, [$field => 1]);
                $this->fail("Field {$field} should be refused.");
            } catch (\core\invalid_persistent_exception $e) {
                $this->assertStringContainsString($field, $e->getMessage());
            }
        }
        $record = $DB->get_record('user', ['id' => $user->id]);
        $this->assertEquals(0, $record->deleted);
        $this->assertEquals($user->username, $record->username);
    }

    /**
     * auth and password are left out with a warning, as earlier releases left them out, and the rest is set.
     */
    public function test_ignores_auth_and_password(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user(['auth' => 'manual']);
        $before = $DB->get_record('user', ['id' => $user->id]);

        $this->assertNull($this->run_update($user->id, ['auth' => 'nologin', 'password' => 'Secret-123', 'city' => 'Lima']));

        $record = $DB->get_record('user', ['id' => $user->id]);
        $this->assertEquals('manual', $record->auth);
        $this->assertEquals($before->password, $record->password);
        $this->assertEquals('Lima', $record->city);
    }

    /**
     * A flow may suspend a user again, as before 5.0.0; the user's sessions end.
     */
    public function test_suspends_user(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $DB->insert_record('sessions', (object) ['state' => 0, 'sid' => 'df' . random_string(20), 'sessdata' => null,
            'userid' => $user->id, 'timecreated' => time(), 'timemodified' => time(), 'firstip' => '10.0.0.1',
            'lastip' => '10.0.0.1']);

        $this->assertNull($this->run_update($user->id, ['suspended' => 1]));

        $this->assertEquals(1, $DB->get_field('user', 'suspended', ['id' => $user->id]));
        $this->assertFalse($DB->record_exists('sessions', ['userid' => $user->id]));
    }

    /**
     * Admins, guest, deleted and missing users are skipped with a warning; the other records are updated.
     */
    public function test_skips_protected_users(): void {
        global $DB, $CFG;
        $deleted = $this->getDataGenerator()->create_user(['deleted' => 1]);
        $first = $this->getDataGenerator()->create_user();
        $last = $this->getDataGenerator()->create_user();
        $records = [];
        foreach ([$first->id, get_admin()->id, $CFG->siteguest, $deleted->id, 999999, $last->id] as $id) {
            $records[] = ['id' => $id, 'city' => 'Changed'];
        }

        $dataflow = new dataflow();
        $dataflow->name = 'update-users';
        $dataflow->enabled = true;
        $dataflow->save();
        $reader = new step();
        $reader->name = 'reader';
        $reader->type = \tool_dataflows\local\step\reader_json::class;
        $reader->config = Yaml::dump(['pathtojson' => 'in.json', 'arrayexpression' => '', 'arraysortexpression' => '']);
        $dataflow->add_step($reader);
        $update = new step();
        $update->name = 'update';
        $update->type = \tool_dataflows\local\step\flow_update_user::class;
        $update->config = Yaml::dump(['userid' => '${{ record.id }}', 'fields' => ['city' => '${{ record.city }}']]);
        $update->depends_on([$reader]);
        $dataflow->add_step($update);
        $writer = new step();
        $writer->name = 'writer';
        $writer->type = \tool_dataflows\local\step\writer_stream::class;
        $writer->config = Yaml::dump(['format' => 'json', 'streamname' => 'out.json']);
        $writer->depends_on([$update]);
        $dataflow->add_step($writer);

        ob_start();
        $engine = new engine(new dataflow($dataflow->id), false, false);
        file_put_contents($engine->resolve_path('in.json'), json_encode($records));
        $engine->execute();
        $output = ob_get_clean();

        $this->assertEquals(engine::STATUS_FINALISED, $engine->status);
        $this->assertStringContainsString('User ' . get_admin()->id . ' was not updated', $output);
        $this->assertEquals('Changed', $DB->get_field('user', 'city', ['id' => $first->id]));
        $this->assertEquals('Changed', $DB->get_field('user', 'city', ['id' => $last->id]));
        $this->assertNotEquals('Changed', $DB->get_field('user', 'city', ['id' => get_admin()->id]));
        $this->assertNotEquals('Changed', $DB->get_field('user', 'city', ['id' => $CFG->siteguest]));
        $this->assertNotEquals('Changed', $DB->get_field('user', 'city', ['id' => $deleted->id]));

        // A user id that is not a number at all still stops the run: the flow is wrong, not the record.
        $exception = $this->run_update('abc', ['firstname' => 'Changed']);
        $this->assertNotNull($exception);
        $this->assertEquals('update_user:invalid_user', $exception->errorcode);
    }
}
