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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/application_trait.php');

use Symfony\Component\Yaml\Yaml;
use tool_dataflows\local\execution\engine;
use tool_dataflows\local\step\flow_web_service;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\flow_web_service::class)]
/**
 * Unit test for the web service flow step.
 *
 * @package   tool_dataflows
 * @author    Ghaly Marc-Alexandre <marc-alexandreghaly@catalyst-ca.net>
 * @copyright 2022, Catalyst IT
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\step\flow_web_service
 */
final class tool_dataflows_web_service_flow_test extends \advanced_testcase {
    use application_trait;

    /**
     * Set up before each test
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * Tests the execute() function.
     *
     * @runInSeparateProcess
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function test_execute(): void {
        global $DB;
        // These flows call the web service as admin.
        set_config('webservice_allow_admin', 1, 'tool_dataflows');
        $originalusercount = $DB->count_records('user');

        $dataflow = new dataflow();
        $dataflow->name = 'flow-webservice-step';
        $dataflow->enabled = true;
        $dataflow->save();

        $curlstep = new step();
        // Curl step property setup.
        $curlstep->config = Yaml::dump([
            'curl' => $this->get_mock_url('/h5puuid.json'),
            'destination' => 'test.html',
            'headers' => '',
            'timeout' => '0',
            'method' => 'get',
        ]);
        $curlstep->name = 'connector';
        $curlstep->type = 'tool_dataflows\local\step\connector_curl';
        $dataflow->add_step($curlstep);

        // Json read.
        $jsonstep = new step();
        $jsonstep->name = 'reader';
        $jsonstep->type = 'tool_dataflows\local\step\reader_json';
        $jsonstep->config = Yaml::dump([
            'pathtojson' => '${{ steps.connector.config.destination }}',
            'arrayexpression' => '',
            'arraysortexpression' => '',
        ]);
        $jsonstep->depends_on([$curlstep]);
        $dataflow->add_step($jsonstep);

        // Webservice step properties setup.
        $wsflowstep = new step();
        $jsonexample = [
            'users' => [
                0 => [
                    'username' => 'john1234',
                    'firstname' => 'john',
                    'lastname' => 'doe',
                    'createpassword' => true,
                    'email' => 'john@doe.ca',
                    'firstnamephonetic' => '',
                    'lastnamephonetic' => '',
                    'middlename' => '',
                    'alternatename' => '',
                ],
            ],
        ];
        $wsflowstep->config = Yaml::dump([
            'webservice' => 'core_user_create_users',
            'user' => 'admin',
            'parameters' => json_encode($jsonexample),
            'failure' => 'abortflow',
        ]);
        $wsflowstep->name = 'webflow';
        $wsflowstep->type = 'tool_dataflows\local\step\flow_web_service';
        $wsflowstep->depends_on([$jsonstep]);
        $dataflow->add_step($wsflowstep);

        $writer = new step();
        $writer->name = 'writer';
        $writer->type = 'tool_dataflows\local\step\writer_stream';
        $writer->config = Yaml::dump(['format' => 'json', 'streamname' => 'test.txt']);
        $writer->depends_on([$wsflowstep]);
        $dataflow->add_step($writer);
        ob_start();
        $engine = new engine($dataflow, false, false);
        $engine->execute();
        ob_get_clean();

        // Ensure webservice has properly created another user calling the WS.
        $usercount = $DB->count_records('user');
        $this->assertEquals($originalusercount + 1, $usercount);

        $newdataflow = new dataflow();
        $newdataflow->name = 'flow-webservice-step';
        $newdataflow->enabled = true;
        $newdataflow->save();

        $jsonpath = 'jsoninput.json';
        $jsondata = json_encode([
            [
                'username' => 'john1234567',
                'createpassword' => true,
                'firstname' => 'john',
                'lastname' => 'doe',
                'email' => 'john@dodoe.ca',
            ],
            // Record data must stay a value: it cannot add entries to the call or be evaluated.
            [
                'username' => 'mallory1',
                'firstname' => "M\n  - {username: evil1, createpassword: true, firstname: E, lastname: V, email: e@x.io}",
                'lastname' => '${{ 6 * 7 }}',
                'email' => 'mallory@example.com',
            ],
        ]);

        // Json read step new config.
        $jsonstep = new step();
        $jsonstep->name = 'reader';
        $jsonstep->type = 'tool_dataflows\local\step\reader_json';
        $jsonstep->config = Yaml::dump([
            'pathtojson' => $jsonpath,
            'arrayexpression' => '',
            'arraysortexpression' => '',
        ]);
        $newdataflow->add_step($jsonstep);

        // Update wsflow.
        $rawparameters = <<<'EOF'
users:
  - username: ${{record.username}}
    createpassword: true
    firstname: ${{record.firstname}}
    lastname: ${{record.lastname}}
    email: ${{record.email}}
    firstnamephonetic:
    lastnamephonetic:
    middlename:
    alternatename:
EOF;
        $wsflowstep->config = Yaml::dump([
            'webservice' => 'core_user_create_users',
            'user' => 'admin',
            'parameters' => $rawparameters,
            'failure' => 'abortflow',
        ]);
        $wsflowstep->depends_on([$jsonstep]);
        $newdataflow->add_step($wsflowstep);
        $writer->depends_on([$wsflowstep]);
        $newdataflow->add_step($writer);

        // Gets the dataflow from the DB and executes the dataflow.
        $seconddataflow = new dataflow($newdataflow->id);
        ob_start();
        $engine = new engine($seconddataflow, false, false);
        $path = $engine->resolve_path($jsonpath);
        file_put_contents($path, $jsondata);
        $engine->execute();
        ob_get_clean();

        $lastcount = $DB->count_records('user');
        $this->assertEquals($originalusercount + 3, $lastcount);
        $firstname = $DB->get_field('user', 'firstname', ['username' => 'john1234567']);
        $this->assertEquals('john', $firstname);
        $this->assertFalse($DB->record_exists('user', ['username' => 'evil1']));
        $mallory = $DB->get_record('user', ['username' => 'mallory1'], '*', MUST_EXIST);
        $this->assertSame('${{ 6 * 7 }}', $mallory->lastname);
        $this->assertStringContainsString('username: evil1', $mallory->firstname);
    }

    /**
     * Parameter templates with expressions outside quotes parse as they did before 5.0.0.
     *
     * @dataProvider parse_parameters_provider
     * @param string $template
     * @param array $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parse_parameters_provider')]
    public function test_parse_parameters(string $template, array $expected): void {
        $this->assertSame($expected, flow_web_service::parse_parameters($template));
    }

    /**
     * Templates and their parsed structure.
     *
     * @return array
     */
    public static function parse_parameters_provider(): array {
        $users = ['users' => [['id' => '${{ record.id }}', 'name' => 'Ms ${{ record.name }}', 'n' => 3]]];
        return [
            'unquoted JSON' => ['{"users": [{"id": ${{ record.id }}, "name": "Ms ${{ record.name }}", "n": 3}]}', $users],
            'quoted JSON' => ['{"users": [{"id": "${{ record.id }}", "name": "Ms ${{ record.name }}", "n": 3}]}', $users],
            'YAML flow' => ['users: [{ id: ${{ record.id }}, name: Ms ${{ record.name }}, n: 3 }]', $users],
            'YAML block' => ["users:\n  - id: \${{ record.id }}\n    name: Ms \${{ record.name }}\n    n: 3", $users],
            'expression with quotes and braces' => ['{"a": ${{ record["x"] ~ "}" }}}', ['a' => '${{ record["x"] ~ "}" }}']],
            'same expression twice' => ['{"a": ${{ r.a }}, "b": [${{ r.a }}]}', ['a' => '${{ r.a }}', 'b' => ['${{ r.a }}']]],
            'no expressions' => ['{"a": 1}', ['a' => 1]],
        ];
    }

    /**
     * A flow whose JSON parameters put the record's values outside quotes still runs.
     *
     * @runInSeparateProcess
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function test_execute_unquoted_json(): void {
        global $DB;
        set_config('webservice_allow_admin', 1, 'tool_dataflows');

        $dataflow = new dataflow();
        $dataflow->name = 'unquoted';
        $dataflow->enabled = true;
        $dataflow->save();

        $reader = new step();
        $reader->name = 'reader';
        $reader->type = local\step\reader_json::class;
        $reader->config = Yaml::dump(['pathtojson' => 'in.json', 'arrayexpression' => '', 'arraysortexpression' => '']);
        $dataflow->add_step($reader);

        $ws = new step();
        $ws->name = 'ws';
        $ws->type = flow_web_service::class;
        $ws->config = Yaml::dump([
            'webservice' => 'core_user_create_users',
            'user' => 'admin',
            'parameters' => '{"users": [{"username": ${{ record.username }}, "createpassword": true, ' .
                '"firstname": ${{record.firstname}}, "lastname": "Mr ${{ data.lastname }}", "email": ${{ record.email }}, ' .
                '"firstnamephonetic": "", "lastnamephonetic": "", "middlename": "", "alternatename": ""}]}',
            'failure' => 'abortflow',
        ]);
        $ws->depends_on([$reader]);
        $dataflow->add_step($ws);

        $writer = new step();
        $writer->name = 'writer';
        $writer->type = local\step\writer_stream::class;
        $writer->config = Yaml::dump(['format' => 'json', 'streamname' => 'out.json']);
        $writer->depends_on([$ws]);
        $dataflow->add_step($writer);

        ob_start();
        $engine = new engine(new dataflow($dataflow->id), false, false);
        file_put_contents($engine->resolve_path('in.json'), json_encode([
            ['username' => 'unquoted1', 'firstname' => 'Ann', 'lastname' => 'Lee', 'email' => 'ann@example.com'],
        ]));
        $engine->execute();
        ob_get_clean();

        $this->assertEquals(engine::STATUS_FINALISED, $engine->status);
        $user = $DB->get_record('user', ['username' => 'unquoted1'], '*', MUST_EXIST);
        $this->assertSame('Ann', $user->firstname);
        $this->assertSame('Mr Lee', $user->lastname);
    }

    /**
     * Test validate_config().
     *
     * @runInSeparateProcess
     * @throws \coding_exception
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function test_validate_config(): void {
        $user = $this->getDataGenerator()->create_user(['deleted' => 1]);
        $wsuser = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        // Test valid configuration.
        $config = (object) [
            'webservice' => 'core_course_get_courses_by_field',
            'user' => $wsuser->username,
            'failure' => 'abortstep',
        ];
        $flowwebservice = new flow_web_service();
        $this->assertTrue($flowwebservice->validate_config($config));

        // Tests that deleted user cannot use WS.
        $config->user = $user->username;
        $result = $flowwebservice->validate_config($config);
        $this->assertTrue(is_array($result));
        $this->assertArrayHasKey('config_user', $result);
        $config->user = $wsuser->username;

        // Test webservice is always passed.
        $config->webservice = '';
        $result = $flowwebservice->validate_config($config);
        $this->assertTrue(is_array($result));
        $this->assertArrayHasKey('config_webservice', $result);

        // Test user is always passed.
        $config->webservice = 'core_course_get_courses_by_field';
        $config->user = '';
        $result = $flowwebservice->validate_config($config);
        $this->assertTrue(is_array($result));
        $this->assertArrayHasKey('config_user', $result);
    }

    /**
     * Site administrators, guest and suspended accounts cannot be used unless allowed.
     */
    public function test_check_run_as_user(): void {
        $wsuser = $this->getDataGenerator()->create_user();
        $suspended = $this->getDataGenerator()->create_user(['suspended' => 1]);

        $this->assertNull(flow_web_service::check_run_as_user($wsuser->username));
        $this->assertNotNull(flow_web_service::check_run_as_user($suspended->username));
        $this->assertNotNull(flow_web_service::check_run_as_user('guest'));
        $this->assertNotNull(flow_web_service::check_run_as_user('nosuchuser'));

        $this->assertEquals(
            get_string('flow_web_service:admin_not_allowed', 'tool_dataflows', 'admin'),
            (string) flow_web_service::check_run_as_user('admin')
        );
        set_config('webservice_allow_admin', 1, 'tool_dataflows');
        $this->assertNull(flow_web_service::check_run_as_user('admin'));
    }

    /**
     * A run as an account that is no longer allowed fails, and the user running the flow is unchanged.
     */
    public function test_execute_refuses_admin(): void {
        global $USER;

        // Allowed while the flow is saved; run_engine() sets it for each run.
        set_config('webservice_allow_admin', 1, 'tool_dataflows');
        $dataflow = new dataflow();
        $dataflow->name = 'flow-webservice-admin';
        $dataflow->enabled = true;
        $dataflow->save();

        $reader = new step();
        $reader->name = 'reader';
        $reader->type = 'tool_dataflows\local\step\reader_json';
        $reader->config = Yaml::dump([
            'pathtojson' => 'input.json',
            'arrayexpression' => '',
            'arraysortexpression' => '',
        ]);
        $dataflow->add_step($reader);

        $wsflowstep = new step();
        $wsflowstep->name = 'webflow';
        $wsflowstep->type = 'tool_dataflows\local\step\flow_web_service';
        $wsflowstep->config = Yaml::dump([
            'webservice' => 'core_course_get_courses_by_field',
            'user' => 'admin',
            'parameters' => '{}',
            'failure' => 'abortflow',
        ]);
        $wsflowstep->depends_on([$reader]);
        $dataflow->add_step($wsflowstep);

        $runner = $this->getDataGenerator()->create_user();
        $this->setUser($runner);

        // With the setting on, the flow runs.
        $engine = $this->run_engine($dataflow, true);
        $this->assertEquals(engine::STATUS_FINALISED, $engine->status);
        $this->assertEquals($runner->id, $USER->id);

        // The account is checked again at run time, in case the setting changed after the flow was saved.
        // The refusal comes from a flow step; the engine must record it and pass it on.
        $engine = $this->run_engine($dataflow, false, $thrown);
        $this->assertEquals(engine::STATUS_ABORTED, $engine->status);
        $this->assertInstanceOf(\moodle_exception::class, $thrown);
        $this->assertEquals('flow_web_service:cannot_run_as', $thrown->errorcode);
        $this->assertSame($thrown, $engine->exception);
        $this->assertEquals($runner->id, $USER->id);

        // The run record is closed off, not left running.
        global $DB;
        $runs = $DB->get_records('tool_dataflows_runs', ['dataflowid' => $dataflow->id], 'id DESC', '*', 0, 1);
        $run = reset($runs);
        $this->assertEquals(engine::STATUS_ABORTED, $run->status);
        $this->assertGreaterThan(0, (float) $run->timefinished);
        $this->assertNotEmpty($run->endstate);
    }

    /**
     * Runs a dataflow, turning the admin setting off after the engine has validated the flow.
     *
     * @param dataflow $dataflow
     * @param bool $allowadmin Value of webservice_allow_admin while the steps run
     * @param \moodle_exception|null $thrown Set to the exception execute() threw, if any
     * @return engine
     */
    private function run_engine(dataflow $dataflow, bool $allowadmin, ?\moodle_exception &$thrown = null): engine {
        $thrown = null;
        set_config('webservice_allow_admin', 1, 'tool_dataflows');
        ob_start();
        try {
            $engine = new engine(new dataflow($dataflow->id), false, false);
            file_put_contents($engine->resolve_path('input.json'), json_encode([['id' => 1]]));
            set_config('webservice_allow_admin', (int) $allowadmin, 'tool_dataflows');
            $engine->execute();
        } catch (\moodle_exception $e) {
            $thrown = $e;
        } finally {
            ob_end_clean();
        }
        return $engine;
    }

    /**
     * The step form lists the site's web service functions.
     *
     * @runInSeparateProcess
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function test_form_lists_functions(): void {
        global $CFG;
        require_once($CFG->libdir . '/formslib.php');
        $this->resetAfterTest();
        $this->setAdminUser();

        $mform = new \MoodleQuickForm('test', 'post', '');
        (new flow_web_service())->form_add_custom_inputs($mform);

        $options = [];
        foreach ($mform->getElement('config_webservice')->_options as $option) {
            $options[] = $option['attr']['value'];
        }
        $this->assertContains('core_webservice_get_site_info', $options);
        $this->assertContains('core_user_create_users', $options);
    }
}
