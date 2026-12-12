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

use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\Yaml\Yaml;
use tool_dataflows\local\step\connector_curl;
use tool_dataflows\local\execution\engine;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/application_trait.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\connector_curl::class)]
/**
 * Unit test for the curl connector step.
 *
 * @package   tool_dataflows
 * @author    Ghaly Marc-Alexandre <marc-alexandreghaly@catalyst-ca.net>
 * @copyright 2022, Catalyst IT
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\step\connector_curl
 */
final class tool_dataflows_connector_curl_test extends \advanced_testcase {
    use application_trait;

    /**
     * Set up before each test
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Tests the execute() function.
     */
    public function test_execute(): void {
        $testgeturl = $this->get_mock_url('/h5puuid.json');

        $stepdef = new step();
        $dataflow = new dataflow();
        $dataflow->name = 'connector-step';
        $dataflow->enabled = true;
        $dataflow->save();
        // Tests get method.
        $stepdef->config = Yaml::dump([
            'curl' => $testgeturl,
            'destination' => '',
            'headers' => '',
            'timeout' => '0',
            'method' => 'get',
        ]);
        $stepdef->vars = Yaml::dump([
            'result' => '${{ fromJSON(response.result) }}',
            'httpcode' => '${{ response.info.http_code }}',
            'connecttime' => '${{ response.info.connect_time }}',
            'totaltime' => '${{ response.info.total_time }}',
            'sizeupload' => '${{ response.info.size_upload }}',
        ]);
        $stepdef->name = 'connector';
        $stepdef->type = 'tool_dataflows\local\step\connector_curl';
        $dataflow->add_step($stepdef);
        ob_start();
        $engine = new engine($dataflow, false, false);
        $engine->execute();
        ob_get_clean();
        $vars = $engine->get_variables_root()->get('steps.connector.vars');
        // Result can be anything but for readability decoded to see vars.
        $result = $vars->result;
        $this->assertEquals('3d188fbf-d0b7-4d4e-ae4d-4b5548df824e', $result->uuid);

        $this->assertEquals(200, $vars->httpcode);
        $this->assertObjectHasProperty('connecttime', $vars);
        $this->assertObjectHasProperty('totaltime', $vars);
        $this->assertObjectHasProperty('sizeupload', $vars);

        $testurl = $this->get_mock_url('/test_post.php');

        // Tests post method.
        $stepdef->config = Yaml::dump([
            'curl' => $testurl,
            'destination' => '',
            'headers' => '',
            'method' => 'post',
            'timeout' => '0',
            'rawpostdata' => 'data=moodletest',
        ]);
        $stepdef->vars = Yaml::dump([
            'result' => '${{ response.result }}',
            'httpcode' => '${{ response.info.http_code }}',
            'connecttime' => '${{ response.info.connect_time }}',
            'totaltime' => '${{ response.info.total_time }}',
            'sizeupload' => '${{ response.info.size_upload }}',
        ]);
        $dataflow->add_step($stepdef);
        ob_start();
        $engine = new engine($dataflow, false, false);
        $engine->execute();
        ob_get_clean();
        $vars = $engine->get_variables_root()->get('steps.connector.vars');

        $this->assertEquals(200, $vars->httpcode);
        $this->assertObjectHasProperty('connecttime', $vars);
        $this->assertObjectHasProperty('totaltime', $vars);
        $this->assertObjectHasProperty('sizeupload', $vars);

        // Tests put method.
        $stepdef->config = Yaml::dump([
            'curl' => $testurl,
            'destination' => '',
            'headers' => '',
            'timeout' => '30',
            'method' => 'put',
            'rawpostdata' => 'data=moodletest',
        ]);
        $stepdef->vars = Yaml::dump([
            'result' => '${{ response.result }}',
            'httpcode' => '${{ response.info.http_code }}',
            'connecttime' => '${{ response.info.connect_time }}',
            'totaltime' => '${{ response.info.total_time }}',
            'sizeupload' => '${{ response.info.size_upload }}',
        ]);
        $dataflow->add_step($stepdef);
        ob_start();
        $engine = new engine($dataflow, false, false);
        $engine->execute();
        ob_get_clean();
        $variables = $engine->get_variables_root()->get('steps.connector');
        $vars = $variables->vars;

        // PUT has no response body so it shouldn't be checked.
        $this->assertEquals(200, $vars->httpcode);
        $this->assertObjectHasProperty('connecttime', $vars);
        $this->assertObjectHasProperty('totaltime', $vars);
        $this->assertObjectHasProperty('sizeupload', $vars);

        $expectedbash = "curl -s -X PUT {$testurl} --max-time 30 --data-raw '<15 bytes>'";
        $this->assertEquals($expectedbash, $variables->dbgcommand);

        // Tests debug command when dry run.
        $stepdef->config = Yaml::dump([
            'curl' => $testurl,
            'destination' => '',
            'headers' => "X-One:one\nX-Two: \nX-Three:th'ree\nAuthorization: Bearer s3cr3t",
            'method' => 'post',
            'timeout' => '0',
            'rawpostdata' => '{
                "name": "morpheus",
                "job": "leader"
            }',
        ]);
        $stepdef->vars = Yaml::dump(['curlcmd' => '${{ dbgcommand }}']);
        $dataflow->add_step($stepdef);
        ob_start();
        $engine = new engine($dataflow, true, false);
        $engine->execute();
        ob_get_clean();

        $variables = $engine->get_variables_root()->get('steps.connector');
        // Credentials in headers and the request body are kept out of the debug command.
        $expected = "~^curl -s -X POST " . preg_quote($testurl, '~')
            . " --max-time 60 -H 'X-One:one' -H 'X-Two;' -H 'X-Three:th'\\\\''ree' "
            . "-H 'Authorization:\\*\\*\\*\\*\\*' --data-raw '<\\d+ bytes>'$~";
        $this->assertMatchesRegularExpression($expected, trim($variables->vars->curlcmd));
        $this->assertMatchesRegularExpression($expected, trim($variables->dbgcommand)); // Should also exist.
        $this->assertStringNotContainsString('s3cr3t', $variables->dbgcommand);

        // Test file writting.
        $tofile = 'test.html';
        $stepdef->config = Yaml::dump([
            'curl' => $testgeturl,
            'destination' => $tofile,
            'headers' => '',
            'timeout' => '0',
            'method' => 'get',
        ]);
        $stepdef->vars = Yaml::dump([
            'httpcode' => '${{ response.httpcode }}',
            'destination' => '${{ response.destination }}',
        ]);
        $dataflow->add_step($stepdef);
        ob_start();
        $engine = new engine($dataflow, false, false);
        $engine->execute();
        ob_get_clean();
        $vars = $engine->get_variables_root()->get('steps.connector.vars');
        $destination = $vars->destination;
        $httpcode = $vars->httpcode;
        $this->assertFileExists($destination);
        unlink($destination);

        $variables = (array) $engine->get_variables_root()->get();
        $expressionlanguage = new ExpressionLanguage();
        // Checks that it can properly be referenced for future steps.
        $expressedvalue = $expressionlanguage->evaluate('steps.connector.config.curl', $variables);
        $this->assertEquals($testgeturl, $expressedvalue);
        $expressedvalue = $expressionlanguage->evaluate('steps.connector.vars.destination', $variables);
        $this->assertEquals($destination, $expressedvalue);
        $expressedvalue = $expressionlanguage->evaluate('steps.connector.vars.httpcode', $variables);
        $this->assertEquals($httpcode, $expressedvalue);

        // An absolute destination in a permitted directory is used as given.
        $dir = make_unique_writable_directory(make_temp_directory('tool_dataflows'));
        set_config('permitted_dirs', $dir, 'tool_dataflows');
        $absolute = $dir . '/absolute.html';
        $stepdef->config = Yaml::dump([
            'curl' => $testgeturl,
            'destination' => $absolute,
            'headers' => '',
            'timeout' => '0',
            'method' => 'get',
        ]);
        $dataflow->add_step($stepdef);
        ob_start();
        $absoluteengine = new engine($dataflow, false, false);
        $absoluteengine->execute();
        ob_get_clean();
        $this->assertEquals($absolute, $absoluteengine->get_variables_root()->get('steps.connector.vars.destination'));
        $this->assertFileExists($absolute);
        unlink($absolute);
    }

    /**
     * A response body kept in memory is limited; one saved to a file is not.
     */
    public function test_response_size_limit(): void {
        $dataflow = new dataflow();
        $dataflow->name = 'connector-step';
        $dataflow->enabled = true;
        $dataflow->save();
        $stepdef = new step();
        $stepdef->name = 'connector';
        $stepdef->type = 'tool_dataflows\local\step\connector_curl';
        $stepdef->config = Yaml::dump([
            'curl' => $this->get_mock_url('/h5puuid.json'),
            'destination' => '',
            'headers' => '',
            'timeout' => '0',
            'method' => 'get',
        ]);
        $dataflow->add_step($stepdef);

        // About 10 bytes.
        set_config('max_memory_mb', '0.00001', 'tool_dataflows');
        ob_start();
        try {
            $engine = new engine($dataflow, false, false);
            $engine->execute();
            $this->fail('The run should have failed');
        } catch (\moodle_exception $e) {
            $this->assertSame('connector_curl:response_too_large', $e->errorcode);
        } finally {
            ob_get_clean();
        }

        // Saved to a file, the body is not held in memory.
        $stepdef->config = Yaml::dump([
            'curl' => $this->get_mock_url('/h5puuid.json'),
            'destination' => 'out.json',
            'headers' => '',
            'timeout' => '0',
            'method' => 'get',
        ]);
        $dataflow->add_step($stepdef);
        ob_start();
        $engine = new engine($dataflow, false, false);
        $engine->execute();
        ob_get_clean();
        $this->assertEquals(engine::STATUS_FINALISED, $engine->status);
    }

    /**
     * Test validate_config().
     *
     * @throws \coding_exception
     */
    public function test_validate_config(): void {
        // Test valid configuration.
        $config = (object) [
            'curl' => $this->get_mock_url('/h5puuid.json'),
            'method' => 'get',
            'headers' => "X-One:one\nX-Two:\nX-Three:three",
        ];
        $connectorcurl = new connector_curl();
        $this->assertTrue($connectorcurl->validate_config($config));

        // Test that whenever post/put is selected postdata exists.
        $config->method = 'post';
        $config->rawpostdata = '';
        $result = $connectorcurl->validate_config($config);
        $this->assertTrue(is_array($result));
        $this->assertArrayHasKey('config_rawpostdata', $result);

        // Test cURL always exists.
        unset($config->curl);
        $result = $connectorcurl->validate_config($config);
        $this->assertTrue(is_array($result));
        $this->assertArrayHasKey('config_curl', $result);
    }

    /**
     * Tests run validation.
     */
    public function test_validate_for_run(): void {
        $absolutepath = '/var/tmp.json';
        $errormsg = get_string('path_invalid', 'tool_dataflows', $absolutepath, true);
        $config = [
            'curl' => 'https://some.place',
            'destination' => 'tmp.json',
            'headers' => '',
            'method' => 'get',
        ];

        $dataflow = new dataflow();
        $dataflow->enabled = true;
        $dataflow->name = 'dataflow';
        $dataflow->save();
        $step = new step();
        $step->name = 'name';
        $step->type = 'tool_dataflows\local\step\connector_curl';
        $step->config = Yaml::dump($config);
        $dataflow->add_step($step);
        $steptype = $step->steptype;

        set_config('permitted_dirs', '', 'tool_dataflows');
        $this->assertTrue($steptype->validate_for_run());

        $dataflow->clear_variables();
        $config['destination'] = $absolutepath;
        $step->config = Yaml::dump($config);
        $this->assertEquals(['config_destination' => $errormsg], $steptype->validate_for_run());

        set_config('permitted_dirs', '/var', 'tool_dataflows');
        $this->assertTrue($steptype->validate_for_run());
    }

    /**
     * Tests the curl connector reports side effects correctly.
     *
     * @dataProvider has_side_effect_provider
     * @param string $destination
     * @param string $method
     * @param bool $hassideeffects
     * @param bool $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('has_side_effect_provider')]
    public function test_has_side_effect(string $destination, string $method, bool $hassideeffects, bool $expected): void {
        $config = [
            'curl' => 'https://some.dest',
            'destination' => $destination,
            'headers' => '',
            'method' => $method,
            'sideeffects' => $hassideeffects,
            'rawpostdata' => 'raw data',
        ];

        $dataflow = new dataflow();
        $dataflow->name = 'dataflow';
        $dataflow->enabled = true;
        $dataflow->save();

        $step = new step();
        $step->name = 'somename';
        $step->type = 'tool_dataflows\local\step\connector_curl';
        $step->config = Yaml::dump($config);
        $dataflow->add_step($step);
        $steptype = $step->steptype;
        $this->assertEquals($expected, $steptype->has_side_effect());
    }

    /**
     * Provider function for test_has_side_effect().
     *
     * @return array[]
     */
    public static function has_side_effect_provider(): array {
        return [
            ['my/in.txt', 'get', false, false],
            ['my/in.txt', 'head', false, false],
            ['file:///my/in.txt', 'get', false, true],
            ['my/in.txt', 'put', false, true],
            ['my/in.txt', 'patch', false, true],
            ['my/in.txt', 'post', false, true],
            ['my/in.txt', 'get', true, true],
            ['file:///my/in.txt', 'post', true, true],
        ];
    }

    /**
     * Extra tests for side effects.
     */
    public function test_has_side_effect_extra(): void {
        $config = [
            'curl' => 'https://some.dest',
            'destination' => 'my.in.txt',
            'headers' => '',
            'method' => 'get',
        ];

        // Test for no configuration.
        $steptype = new connector_curl();
        $this->assertTrue($steptype->has_side_effect());

        $dataflow = new dataflow();
        $dataflow->name = 'dataflow';
        $dataflow->enabled = true;
        $dataflow->save();

        // Test for configuration with sideeffects unset.
        $step = new step();
        $step->name = 'somename';
        $step->type = 'tool_dataflows\local\step\connector_curl';
        $step->config = Yaml::dump($config);
        $dataflow->add_step($step);
        $steptype = $step->steptype;
        $this->assertFalse($steptype->has_side_effect());
    }
}
