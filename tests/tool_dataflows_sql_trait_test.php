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
use tool_dataflows\local\step\connector_sql;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\connector_sql::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\reader_sql::class)]
#[\PHPUnit\Framework\Attributes\CoversTrait(\tool_dataflows\local\step\sql_trait::class)]
/**
 * Tests for how the SQL steps route queries, bind values and count rows.
 *
 * @package    tool_dataflows
 * @copyright  2026 Exputo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\step\connector_sql
 * @covers \tool_dataflows\local\step\reader_sql
 * @covers \tool_dataflows\local\step\sql_trait
 */
final class tool_dataflows_sql_trait_test extends \advanced_testcase {
    /** @var string plugin name of the test rows */
    private const PLUGIN = '--phantom_plugin--';

    /**
     * Set up before each test.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        foreach (range(1, 3) as $value) {
            $DB->insert_record('config_plugins', (object) [
                'plugin' => self::PLUGIN,
                'name' => 'test_' . $value,
                'value' => $value,
            ]);
        }
    }

    /**
     * Queries and whether they are routed as reads.
     *
     * @return array
     */
    public static function query_provider(): array {
        return [
            'select' => ['SELECT 1', true],
            'lower case, indented' => ["\n   select 1", true],
            'cte' => ['WITH a AS (SELECT 1) SELECT * FROM a', true],
            'update' => ['UPDATE {config} SET value = 1', false],
            'update mentioning select' => ['UPDATE {config} SET value = (SELECT 1)', false],
            'delete after a line comment saying select' => ["-- select the rows\nDELETE FROM {config}", false],
            'insert after a block comment saying select' => ["/* select */ INSERT INTO {config} (name) VALUES ('a')", false],
            'select after comments' => ["-- update\n/* delete\n */\nSELECT 1", true],
            'bracketed union' => ['(SELECT 1) UNION (SELECT 2)', true],
            'mysql hash comment' => ["# list them\nSELECT 1", true],
            'comment only' => ['-- SELECT 1', false],
            'empty' => ['', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('query_provider')]
    /**
     * Only queries whose first keyword is SELECT or WITH are routed as reads.
     *
     * @dataProvider query_provider
     * @param string $sql
     * @param bool $expected
     */
    public function test_is_select_query(string $sql, bool $expected): void {
        $this->assertSame($expected, connector_sql::is_select_query($sql));
    }

    /**
     * A data-changing query starting with a comment that mentions SELECT is executed, not read.
     */
    public function test_commented_dml_is_executed(): void {
        global $DB;
        $variables = $this->run_connector(
            "-- Select the first row and mark it.\n" .
            "UPDATE {config_plugins} SET value = '99' WHERE plugin = '" . self::PLUGIN . "' AND name = 'test_1'"
        );
        $this->assertEquals(1, $variables->count);
        $this->assertEquals('99', $DB->get_field('config_plugins', 'value', ['plugin' => self::PLUGIN, 'name' => 'test_1']));
    }

    /**
     * Every row is counted, even when rows share the value of the first column.
     */
    public function test_count_with_duplicate_first_column(): void {
        $variables = $this->run_connector("SELECT plugin, name FROM {config_plugins} WHERE plugin = '" . self::PLUGIN . "'");
        $this->assertEquals(3, $variables->count);
        $this->assertEquals([], (array) $variables->data);

        $variables = $this->run_connector(
            "SELECT plugin, name FROM {config_plugins} WHERE plugin = '" . self::PLUGIN . "' AND name = 'test_2'"
        );
        $this->assertEquals(1, $variables->count);
        $this->assertEquals('test_2', $variables->data->name);
    }

    /**
     * Numbers and booleans are bound as parameters.
     */
    public function test_scalar_params(): void {
        global $DB;
        $sql = "SELECT name FROM {config_plugins}
                 WHERE plugin = \${{ dataflow.vars.plugin }}
                   AND " . $DB->sql_cast_char2real('value') . " > \${{ dataflow.vars.float }}
                   AND 1 = \${{ dataflow.vars.yes }}
                   AND 0 = \${{ dataflow.vars.no }}";
        $variables = $this->run_connector($sql, [
            'plugin' => self::PLUGIN,
            'float' => 2.5,
            'yes' => true,
            'no' => false,
        ]);
        $this->assertEquals(1, $variables->count);
        $this->assertEquals('test_3', $variables->data->name);
    }

    /**
     * The value of an expression in an optional fragment is bound, never added to the SQL.
     */
    public function test_reader_fragment_value_is_bound(): void {
        $sql = "SELECT name FROM {config_plugins}
                 WHERE plugin = '" . self::PLUGIN . "'
                [[ AND name = \${{ dataflow.vars.name }} ]]";

        $this->assertSame([], $this->run_reader($sql, ['name' => "'test_1' OR 1 = 1"]));
        $this->assertSame(['test_2'], $this->run_reader($sql, ['name' => 'test_2']));
        // An empty value still drops the fragment.
        $this->assertSame(['test_1', 'test_2', 'test_3'], $this->run_reader($sql, ['name' => '']));
    }

    /**
     * Quotes written around fragment values for earlier releases, which pasted them into the SQL, still work.
     */
    public function test_reader_quoted_fragment_values(): void {
        $sql = "SELECT name FROM {config_plugins}
                 WHERE plugin = '" . self::PLUGIN . "'
                [[ AND name = '\${{ dataflow.vars.name }}' ]]
                [[ AND name LIKE 'test%\${{ dataflow.vars.suffix }}' ]]";

        $this->assertSame(['test_2'], $this->run_reader($sql, ['name' => 'test_2', 'suffix' => '']));
        $this->assertSame(['test_3'], $this->run_reader($sql, ['name' => '', 'suffix' => '3']));
        $this->assertSame([], $this->run_reader($sql, ['name' => "x' OR '1' = '1", 'suffix' => '']));
        $this->assertSame([], $this->run_reader($sql, ['name' => '', 'suffix' => "' OR '1' = '1"]));
    }

    /**
     * Quoted strings holding expressions become bound parameters; other strings are left alone.
     */
    public function test_unquote_expressions(): void {
        global $DB;
        $this->assertSame('SELECT 1', connector_sql::unquote_expressions('SELECT 1'));
        $this->assertSame(
            "a = \${{ x }} AND b = 'it''s'",
            connector_sql::unquote_expressions("a = '\${{ x }}' AND b = 'it''s'")
        );
        $this->assertSame('a = ${{ x["k"] ~ \'\' }}', connector_sql::unquote_expressions('a = \'${{ x["k"] ~ \'\' }}\''));
        $this->assertSame(
            'a LIKE ' . $DB->sql_concat("'%'", '${{ x }}', "'-'", '${{ y }}'),
            connector_sql::unquote_expressions("a LIKE '%\${{ x }}-\${{ y }}'")
        );
        $this->assertSame('a = ${{ x }}', connector_sql::unquote_expressions('a = ${{ x }}'));
    }

    /**
     * Runs a dataflow with one SQL connector step.
     *
     * @param string $sql
     * @param array $vars dataflow vars
     * @return \stdClass the step's variables after the run
     */
    private function run_connector(string $sql, array $vars = []): \stdClass {
        $dataflow = $this->create_dataflow($vars);
        $step = new step();
        $step->name = 'sql';
        $step->type = connector_sql::class;
        $step->config = Yaml::dump(['sql' => $sql]);
        $dataflow->add_step($step);

        $engine = $this->run_engine($dataflow);
        return $engine->get_variables_root()->get()->steps->sql;
    }

    /**
     * Runs a dataflow reading with an SQL reader, and returns the names read.
     *
     * @param string $sql
     * @param array $vars dataflow vars
     * @return string[]
     */
    private function run_reader(string $sql, array $vars = []): array {
        $dataflow = $this->create_dataflow($vars);
        $reader = new step();
        $reader->name = 'reader';
        $reader->type = 'tool_dataflows\local\step\reader_sql';
        $reader->config = Yaml::dump(['sql' => $sql . ' ORDER BY name']);
        $dataflow->add_step($reader);

        $writer = new step();
        $writer->name = 'writer';
        $writer->type = 'tool_dataflows\local\step\writer_debugging';
        $writer->depends_on([$reader]);
        $dataflow->add_step($writer);

        $this->run_engine($dataflow);
        $names = array_map(fn($debug) => json_decode($debug->message)->name, $this->getDebuggingMessages());
        $this->resetDebugging();
        return $names;
    }

    /**
     * Creates an enabled dataflow.
     *
     * @param array $vars dataflow vars
     * @return dataflow
     */
    private function create_dataflow(array $vars): dataflow {
        $dataflow = new dataflow();
        $dataflow->name = 'sql';
        $dataflow->enabled = true;
        $dataflow->set_dataflow_vars($vars);
        $dataflow->save();
        return $dataflow;
    }

    /**
     * Runs a dataflow and checks it finished.
     *
     * @param dataflow $dataflow
     * @return engine
     */
    private function run_engine(dataflow $dataflow): engine {
        ob_start();
        try {
            $engine = new engine($dataflow);
            $engine->execute();
        } finally {
            ob_get_clean();
        }
        $this->assertEquals(engine::STATUS_FINALISED, $engine->status);
        return $engine;
    }
}
