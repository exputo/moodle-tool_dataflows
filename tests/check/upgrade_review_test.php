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

namespace tool_dataflows\check;

use core\check\result;
use Symfony\Component\Yaml\Yaml;
use tool_dataflows\dataflow;
use tool_dataflows\local\upgrade_review as review;
use tool_dataflows\step;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\check\upgrade_review::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\upgrade_review::class)]
/**
 * Tests for the list of dataflows to review after the upgrade, and its status check.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\check\upgrade_review
 * @covers \tool_dataflows\local\upgrade_review
 */
final class upgrade_review_test extends \advanced_testcase {
    /**
     * Create a dataflow from steps given as [name, type, config, depends on name].
     *
     * @param string $name
     * @param array $steps
     * @param bool $enabled
     * @return dataflow
     */
    private function create(string $name, array $steps, bool $enabled = true): dataflow {
        $dataflow = new dataflow();
        $dataflow->name = $name;
        $dataflow->enabled = $enabled;
        $dataflow->save();
        $created = [];
        foreach ($steps as [$stepname, $type, $config, $dependson]) {
            $step = new step();
            $step->name = $stepname;
            $step->type = 'tool_dataflows\\local\\step\\' . $type;
            $step->config = Yaml::dump($config);
            if ($dependson) {
                $step->depends_on([$created[$dependson]]);
            }
            $dataflow->add_step($step);
            $created[$stepname] = $step;
        }
        return $dataflow;
    }

    /**
     * A disabled dataflow whose update user step sets username, as an earlier release could save it.
     */
    private function create_refused_field(): void {
        global $DB;
        $dataflow = $this->create('refused field', [
            ['update', 'connector_update_user', ['userid' => '5', 'fields' => ['city' => 'x']], ''],
        ], false);
        $DB->set_field(
            'tool_dataflows_steps',
            'config',
            Yaml::dump(['userid' => '5', 'fields' => ['username' => 'x']]),
            ['dataflowid' => $dataflow->id]
        );
    }

    /**
     * Issues found, as "dataflow name: issue" lines.
     *
     * @return string[]
     */
    private function found(): array {
        return array_map(fn($item) => $item['dataflow'] . ': ' . $item['issue'], review::find());
    }

    /**
     * Dataflows that run as before are not listed, and the check passes.
     */
    public function test_nothing_to_review(): void {
        $this->resetAfterTest();
        $this->create('clean', [
            ['trigger', 'trigger_event', ['eventname' => '\core\event\user_created', 'executionpolicy' => 'immediately'], ''],
            ['filter', 'flow_transformer_filter', ['filter' => 'steps.trigger.event.relateduserid > 1'], 'trigger'],
            ['update', 'flow_update_user', ['userid' => '${{ steps.trigger.event.relateduserid }}',
                'fields' => ['profile_field_x' => 'Not Done']], 'filter'],
        ]);
        $this->assertSame([], $this->found());
        $this->assertSame(result::OK, (new upgrade_review())->get_result()->get_status());
    }

    /**
     * Each change that needs an author's attention is named, with the dataflow.
     */
    public function test_names_what_to_change(): void {
        $this->resetAfterTest();
        $this->create('queued immediately', [
            ['trigger', 'trigger_event', ['eventname' => '\core\event\user_created', 'executionpolicy' => 'immediately'], ''],
            ['email', 'flow_email', ['to' => 'a@example.com', 'name' => 'A', 'subject' => 'S',
                'message' => ['text' => 'M', 'format' => '1']], 'trigger'],
        ]);
        $this->create('curl to slash', [
            ['curl', 'connector_curl', ['curl' => 'https://example.com', 'method' => 'get', 'destination' => '/out.json'], ''],
        ]);
        $this->create('sql order by', [
            ['reader', 'reader_sql', ['sql' => "SELECT id FROM {user} [[ WHERE id = '\${{ vars.a }}' ]]"
                . ' [[ ORDER BY ${{ vars.order }} ]]'], ''],
            ['writer', 'writer_stream', ['format' => 'json', 'streamname' => 'php://output'], 'reader'],
        ]);
        $this->create_refused_field();

        $found = implode("\n", $this->found());
        $this->assertStringContainsString('queued immediately: Its trigger is set to run immediately', $found);
        $this->assertStringContainsString('curl to slash: The destination /out.json starts with "/"', $found);
        $this->assertStringContainsString('sql order by: The value of ${{ vars.order }}', $found);
        $this->assertStringNotContainsString('${{ vars.a }}', $found);
        $this->assertStringContainsString('sql order by: ', $found);
        $this->assertMatchesRegularExpression('/sql order by: .*php:\/\/output/', $found);
        $this->assertStringContainsString('refused field: ', $found);
        $this->assertStringContainsString('username', $found);

        $result = (new upgrade_review())->get_result();
        $this->assertSame(result::WARNING, $result->get_status());
        $this->assertStringContainsString('4 dataflow(s)', $result->get_summary());
        $this->assertStringContainsString('(' . get_string('disabled', 'admin') . ')', $result->get_details());
    }

    /**
     * Only disabled dataflows to review: the check informs rather than warns.
     */
    public function test_disabled_only_is_info(): void {
        $this->resetAfterTest();
        $this->create_refused_field();
        $this->assertSame(result::INFO, (new upgrade_review())->get_result()->get_status());
    }

    /**
     * Fragment values compared with a column are bound as before; values used as SQL are named.
     *
     * @dataProvider fragment_provider
     * @param string $sql
     * @param array $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fragment_provider')]
    public function test_sql_fragment_values_used_as_sql(string $sql, array $expected): void {
        $this->assertSame($expected, review::sql_fragment_values_used_as_sql($sql));
    }

    /**
     * SQL and the expressions it uses as SQL.
     *
     * @return array
     */
    public static function fragment_provider(): array {
        return [
            'compared' => ['SELECT 1 [[ WHERE a = ${{ x }} ]] [[ AND b >= ${{ y }} ]]', []],
            'quoted' => ["SELECT 1 [[ WHERE a = '\${{ x }}' ]] [[ AND b LIKE '%\${{ y }}%' ]]", []],
            'between' => ['SELECT 1 [[ WHERE a BETWEEN ${{ x }} AND ${{ y }} ]]', []],
            'outside a fragment' => ['SELECT 1 ORDER BY ${{ x }}', []],
            'order by' => ['SELECT 1 [[ ORDER BY ${{ x }} ]]', ['${{ x }}']],
            'in list' => ['SELECT 1 [[ WHERE a IN (${{ x }}) ]]', ['${{ x }}']],
            'limit' => ['SELECT 1 [[ LIMIT ${{ x }} ]]', ['${{ x }}']],
        ];
    }
}
