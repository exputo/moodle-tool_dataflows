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

namespace tool_dataflows;

use Symfony\Component\Yaml\Yaml;
use tool_dataflows\local\event_processor;
use tool_dataflows\local\execution\engine;
use tool_dataflows\local\upgrade_review;
use tool_dataflows\task\process_dataflows;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\dataflow::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\upgrade_review::class)]
/**
 * Dataflows as the last Catalyst IT release (2025021100) exported them keep working.
 *
 * Each file in tests/fixtures/baseline_exports is a flow in that release's export format, using a
 * feature that 5.0.0 changed. Every one must import, validate, and need no review after the
 * upgrade; the tests below also run them and check they do what they did. When a flow from an
 * earlier release is found to break, add it here.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\dataflow
 * @covers \tool_dataflows\local\upgrade_review
 */
final class tool_dataflows_baseline_exports_test extends \advanced_testcase {
    /**
     * Set up before each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // Event observers are non-internal, so they only see events once their transaction commits.
        $this->preventResetByRollback();
        set_config('enabled', 1, 'tool_dataflows');
        $this->getDataGenerator()->create_user(['username' => 'wsuser']);
    }

    /**
     * Import one of the fixtures.
     *
     * @param string $file file name in tests/fixtures/baseline_exports
     * @return dataflow
     */
    private function import(string $file): dataflow {
        $dataflow = new dataflow();
        $dataflow->import(Yaml::parse(file_get_contents(__DIR__ . '/fixtures/baseline_exports/' . $file)));
        event_processor::invalidate_trigger_map();
        return new dataflow($dataflow->id);
    }

    /**
     * The fixtures.
     *
     * @return array
     */
    public static function fixture_provider(): array {
        $files = glob(__DIR__ . '/fixtures/baseline_exports/*.yml');
        return array_combine(array_map('basename', $files), array_map(fn($f) => [basename($f)], $files));
    }

    /**
     * Every fixture imports, validates, and needs no review.
     *
     * @dataProvider fixture_provider
     * @param string $file
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fixture_provider')]
    public function test_imports_and_validates(string $file): void {
        $dataflow = $this->import($file);
        $this->assertNotEmpty((array) $dataflow->get_steps());
        $this->assertTrue($dataflow->validate_steps(), $file . ': ' . json_encode($dataflow->validate_steps()));
        $this->assertSame([], upgrade_review::find(), $file);
    }

    /**
     * A flow on account creation, set to run immediately, has run when the account exists.
     */
    public function test_user_created_immediately(): void {
        $this->import('event_user_created_immediately.yml');
        $user = $this->getDataGenerator()->create_user();
        $this->assertSame('Not Done', \core_user::get_user($user->id)->institution);
    }

    /**
     * A queued flow filters on the event, and runs after the account-creation flow, whatever the order.
     */
    public function test_badge_awarded_queued(): void {
        global $CFG;
        require_once($CFG->libdir . '/badgeslib.php');
        $this->import('event_user_created_immediately.yml');
        $badgeflow = $this->import('event_badge_awarded_queued.yml');
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();

        foreach ([$user->id => 4, $other->id => 3] as $userid => $badgeid) {
            \core\event\badge_awarded::create([
                'objectid' => $badgeid,
                'relateduserid' => $userid,
                'context' => \context_system::instance(),
                'other' => ['dateexpire' => null, 'badgeissuedid' => $badgeid],
            ])->trigger();
        }
        $this->assertSame('Not Done', \core_user::get_user($user->id)->institution);

        ob_start();
        process_dataflows::execute_dataflow($badgeflow->id);
        ob_end_clean();
        $this->assertSame('Done', \core_user::get_user($user->id)->institution);
        $this->assertSame('Not Done', \core_user::get_user($other->id)->institution);
    }

    /**
     * An email template mixing record and data references fills in both.
     */
    public function test_json_email_mixed_template(): void {
        $dataflow = $this->import('json_email_mixed_template.yml');
        $sink = $this->redirectEmails();
        ob_start();
        $engine = new engine($dataflow, false, false);
        file_put_contents($engine->resolve_path('in.json'), json_encode([
            ['to' => 'a@example.com', 'name' => 'Ann', 'code' => 'X1'],
        ]));
        $engine->execute();
        ob_end_clean();
        $this->assertEquals(engine::STATUS_FINALISED, $engine->status);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame('Hello Ann, your code is X1', $messages[0]->subject);
    }

    /**
     * Headers from an earlier export are kept, and a new export keeps the plain ones.
     */
    public function test_curl_plain_headers(): void {
        $dataflow = $this->import('curl_plain_headers.yml');
        $step = array_values((array) $dataflow->get_steps())[0];
        $this->assertSame("Content-Type: application/json\nAuthorization: Bearer plain-token", $step->config->headers);
        $export = Yaml::dump($dataflow->get_export_data(), 10);
        $this->assertStringContainsString('Content-Type: application/json', $export);
        $this->assertStringNotContainsString('plain-token', $export);
    }

    /**
     * Web service parameters written as JSON with unquoted expressions parse into their structure.
     */
    public function test_web_service_unquoted_json(): void {
        $dataflow = $this->import('web_service_unquoted_json.yml');
        $ws = $dataflow->get_steps()->ws;
        $params = local\step\flow_web_service::parse_parameters($ws->config->parameters);
        $this->assertSame('${{ record.username }}', $params['users'][0]['username']);
        $this->assertSame('Mr ${{ data.last }}', $params['users'][0]['lastname']);
        $this->assertTrue($params['users'][0]['createpassword']);
    }

    /**
     * Quoted values in optional SQL fragments are bound and match as before.
     */
    public function test_sql_quoted_fragment(): void {
        $dataflow = $this->import('sql_quoted_fragment.yml');
        $user = $this->getDataGenerator()->create_user(['username' => 'fragmentuser', 'email' => 'f@example.org']);
        $dataflow->set_dataflow_vars(['name' => 'fragmentuser', 'domain' => '@example.org']);
        $dataflow->save();

        ob_start();
        $engine = new engine(new dataflow($dataflow->id), false, false);
        $engine->execute();
        ob_end_clean();
        $this->assertEquals(engine::STATUS_FINALISED, $engine->status);
        $rows = json_decode(file_get_contents($engine->resolve_path('out.json')));
        $this->assertCount(1, $rows);
        $this->assertEquals($user->id, $rows[0]->id);
    }
}
