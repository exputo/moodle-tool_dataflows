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

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\flow_transformer_regex::class)]
/**
 * Unit test for append file step.
 *
 * @package   tool_dataflows
 * @author    Andrew Madden <andrewmadden@catalyst-au.net>
 * @copyright 2023, Catalyst IT
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\step\flow_transformer_regex
 */
final class tool_dataflows_flow_transformer_regex_test extends \advanced_testcase {
    /** Test data. */
    const TEST_DATA = [
        ['test' => 'hello world'],
        ['test' => 'hello earth'],
        ['test' => ''],
    ];

    /** Expression config */
    const CONFIG = [
        'field' => '${{steps.reader.record.test}}',
        'pattern' => '/world/',
    ];

    /** To be expected. */
    const EXPECTED = [
        ['test' => 'hello world', 'regex' => 'world'],
        ['test' => 'hello earth', 'regex' => null],
        ['test' => '', 'regex' => null],
    ];

    /** Input file name. */
    const INPUT_FILE_NAME = 'input.json';

    /** Output file name. */
    const OUTPUT_FILE_NAME = 'output.json';

    /** @var string Base directory. */
    private $basedir;

    /**
     * Set up before each test
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        // Set up the file to be pumped through the flow loop.
        $basedir = sys_get_temp_dir() . DIRECTORY_SEPARATOR;
        if (file_exists($basedir . self::OUTPUT_FILE_NAME)) {
            unlink($basedir . self::OUTPUT_FILE_NAME);
        }

        $this->basedir = $basedir;
    }

    /**
     * Cleanup after each test.
     */
    protected function tearDown(): void {
        $this->basedir = null;
        parent::tearDown();
    }

    /**
     * Tests the regex step.
     *
     * @dataProvider regex_provider
     * @param array $data
     * @param array $config
     * @param array $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('regex_provider')]
    public function test_regex(array $data, array $config, array $expected): void {

        // Perform the test.
        set_config('permitted_dirs', $this->basedir, 'tool_dataflows');
        $dataflow = $this->make_dataflow($data, $config);

        ob_start();
        $engine = new engine($dataflow);
        $engine->execute();
        ob_get_clean();

        $result = json_decode(file_get_contents($this->basedir . self::OUTPUT_FILE_NAME), true);
        $this->assertEquals($expected, $result);
    }

    /**
     * Provider for test_regex()
     *
     * @return array[]
     */
    public static function regex_provider(): array {
        return [
            [self::TEST_DATA, self::CONFIG, self::EXPECTED],
            [
                [['test' => '1,2,3,4,5,6,7,8,9']],
                [
                    'field' => '${{steps.reader.record.test}}',
                    'pattern' => '/4\,5\,6/',
                ],
                [['test' => '1,2,3,4,5,6,7,8,9', 'regex' => '4,5,6']],
            ],
        ];
    }

    /**
     * The pattern must be a valid regular expression, and both fields are required.
     */
    public function test_validate_config(): void {
        $step = new \tool_dataflows\local\step\flow_transformer_regex();
        $this->assertTrue($step->validate_config((object) self::CONFIG));

        $errors = $step->validate_config((object) ['field' => 'x', 'pattern' => 'world']);
        $this->assertEquals(
            get_string('flow_transformer_regex:pattern_invalid', 'tool_dataflows'),
            (string) $errors['config_pattern']
        );
        $this->assertArrayNotHasKey('config_field', $errors);

        $errors = $step->validate_config((object) ['field' => '', 'pattern' => '']);
        $this->assertArrayHasKey('config_field', $errors);
        $this->assertArrayHasKey('config_pattern', $errors);
    }

    /**
     * A pattern that fails to run aborts the flow instead of being treated as no match.
     */
    public function test_failed_match_aborts(): void {
        set_config('permitted_dirs', $this->basedir, 'tool_dataflows');
        // The limit only applies without the JIT. Set it before the pattern is first compiled, when the
        // config is validated, as compiled patterns are cached.
        $backtracklimit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', '1000');
        ini_set('pcre.jit', '0');

        // Catastrophic backtracking: preg_match() returns false once the backtrack limit is hit.
        $dataflow = $this->make_dataflow(
            [['test' => 'foobar foobar foobar']],
            ['field' => '${{steps.reader.record.test}}', 'pattern' => '/(?:\\D+|<\\d+>)*[!?]/']
        );

        ob_start();
        try {
            $engine = new engine($dataflow);
            $engine->execute();
            $this->fail('The run should have failed');
        } catch (\moodle_exception $e) {
            $this->assertSame('flow_transformer_regex:match_failed', $e->errorcode);
        } finally {
            ob_get_clean();
            ini_set('pcre.backtrack_limit', $backtracklimit);
            ini_set('pcre.jit', $jit);
        }
        $this->assertEquals(engine::STATUS_ABORTED, $engine->status);
    }

    /**
     * Creates a dataflow to test.
     *
     * @param array $data
     * @param array $config
     * @return dataflow
     */
    private function make_dataflow(array $data, array $config): dataflow {
        $namespace = '\\tool_dataflows\\local\\step\\';

        $dataflow = new dataflow();
        $dataflow->enabled = true;
        $dataflow->name = 'dataflow';
        $dataflow->save();

        $setup = new step();
        $setup->name = 'setup';
        $setup->type = $namespace . 'connector_file_put_content';
        $setup->config = Yaml::dump([
            'path' => $this->basedir . self::INPUT_FILE_NAME,
            'content' => json_encode($data),
        ]);
        $dataflow->add_step($setup);

        $reader = new step();
        $reader->name = 'reader';
        $reader->type = $namespace . 'reader_json';
        $reader->depends_on([$setup]);
        $reader->config = Yaml::dump([
            'pathtojson' => $this->basedir . self::INPUT_FILE_NAME,
            'arrayexpression' => '',
            'arraysortexpression' => '',
            'sortorder' => '',
        ]);
        $dataflow->add_step($reader);

        $regex = new step();
        $regex->name = 'regex';
        $regex->type = $namespace . 'flow_transformer_regex';
        $regex->depends_on([$reader]);
        $regex->config = Yaml::dump($config);
        $dataflow->add_step($regex);

        $writer = new step();
        $writer->name = 'writer';
        $writer->type = $namespace . 'writer_stream';
        $writer->depends_on([$regex]);
        $writer->config = Yaml::dump([
            'streamname' => $this->basedir . self::OUTPUT_FILE_NAME,
            'format' => 'json',
        ]);
        $dataflow->add_step($writer);

        return $dataflow;
    }
}
