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

    /**
     * Fields outside the allowlist are refused when saved and when run.
     */
    public function test_refuses_other_fields(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();

        $steptype = new connector_update_user();
        $result = $steptype->validate_config((object) ['userid' => $user->id, 'fields' => ['suspended' => 1]]);
        $this->assertArrayHasKey('config_fields', $result);
        $this->assertTrue($steptype->validate_config(
            (object) ['userid' => $user->id, 'fields' => ['email' => 'a@example.com', 'profile_field_colour' => 'blue']]
        ));

        // Such a step cannot be saved, so it can never run.
        foreach (['deleted', 'suspended', 'id', 'username', 'password', 'auth', 'mnethostid'] as $field) {
            try {
                $this->run_update($user->id, [$field => 1]);
                $this->fail("Field {$field} should be refused.");
            } catch (\core\invalid_persistent_exception $e) {
                $this->assertStringContainsString($field, $e->getMessage());
            }
        }
        $record = $DB->get_record('user', ['id' => $user->id]);
        $this->assertEquals(0, $record->deleted);
        $this->assertEquals(0, $record->suspended);
    }

    /**
     * Admins, guest, deleted and missing users cannot be updated.
     */
    public function test_refuses_protected_users(): void {
        global $DB, $CFG;
        $deleted = $this->getDataGenerator()->create_user(['deleted' => 1]);
        $targets = [get_admin()->id, $CFG->siteguest, $deleted->id, 999999, 'abc'];
        foreach ($targets as $userid) {
            $exception = $this->run_update($userid, ['firstname' => 'Changed']);
            $this->assertNotNull($exception, (string) $userid);
            $this->assertEquals('update_user:invalid_user', $exception->errorcode);
        }
        $this->assertNotEquals('Changed', $DB->get_field('user', 'firstname', ['id' => get_admin()->id]));
    }
}
