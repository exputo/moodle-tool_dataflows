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

require_once(__DIR__ . '/local/execution/var_object_for_testing.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\variables\var_value::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\variables\var_object_visible::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\variables\var_reader::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\parser::class)]
/**
 * Data handled by a dataflow must never be evaluated as an expression.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\variables\var_value
 * @covers \tool_dataflows\local\variables\var_object_visible
 * @covers \tool_dataflows\local\variables\var_reader
 * @covers \tool_dataflows\parser
 */
final class tool_dataflows_expression_isolation_test extends \advanced_testcase {
    /** An expression an attacker might put in their profile, a CSV cell or a web response. */
    const PAYLOAD = '${{ root.set("config.sql", "UPDATE {user} SET password = \'x\'") }}';

    /**
     * A literal value is returned as-is and does not change other variables.
     */
    public function test_literal_is_not_evaluated(): void {
        $vars = new var_object_for_testing('one');
        $vars->set('config.sql', 'SELECT id FROM {user} WHERE firstname = ${{ record.firstname }}');
        $vars->set_literal('record', (object) ['firstname' => self::PAYLOAD]);

        $this->assertSame(self::PAYLOAD, $vars->get('record.firstname'));
        $this->assertStringContainsString(self::PAYLOAD, $vars->get('config.sql'));
        $this->assertSame(
            'SELECT id FROM {user} WHERE firstname = ${{ record.firstname }}',
            $vars->get_raw('config.sql')
        );
    }

    /**
     * Malformed expressions in data do not abort the flow.
     */
    public function test_literal_with_syntax_error(): void {
        $vars = new var_object_for_testing('one');
        $vars->set_literal('record.name', '${{ ( }}');
        $this->assertSame('${{ ( }}', $vars->get('record.name'));
    }

    /**
     * Updating a literal still refreshes templates that reference it.
     */
    public function test_templates_follow_literal_changes(): void {
        $vars = new var_object_for_testing('one');
        $vars->set('greeting', 'Hello ${{ record.name }}');
        $vars->set_literal('record.name', 'Ann');
        $this->assertSame('Hello Ann', $vars->get('greeting'));
        $vars->set_literal('record.name', 'Bob');
        $this->assertSame('Hello Bob', $vars->get('greeting'));
    }

    /**
     * Expressions can read the tree through get_var() but cannot write to it.
     */
    public function test_root_is_read_only(): void {
        $vars = new var_object_for_testing('one');
        $vars->set('target', 'original');
        $vars->set('source', 'copied');

        $this->assertSame('copied', $vars->evaluate('${{ get_var("source") }}'));

        $vars->evaluate('${{ root.set("target", "changed") }}');
        $this->assertSame('original', $vars->get('target'));
    }

    /**
     * Conditions fail closed.
     */
    public function test_evaluate_condition(): void {
        $vars = new var_object_for_testing('one');
        $vars->set_literal('record', (object) ['count' => 3]);

        $this->assertTrue($vars->evaluate_condition('record.count > 2'));
        $this->assertFalse($vars->evaluate_condition('record.count > 5'));

        $errors = [];
        $onerror = function ($message) use (&$errors) {
            $errors[] = $message;
        };
        $this->assertFalse($vars->evaluate_condition('record.missing.field == 1', $onerror));
        $this->assertFalse($vars->evaluate_condition('record.count >', $onerror));
        $this->assertCount(2, $errors);
    }

    /**
     * The parser's recursive evaluation does not evaluate results again.
     */
    public function test_evaluate_recursive_single_pass(): void {
        $config = (object) ['message' => '${{ data.name }}'];
        $result = parser::get_parser()->evaluate_recursive($config, ['data' => (object) ['name' => '${{ data.secret }}',
            'secret' => 'leaked']]);
        $this->assertSame('${{ data.secret }}', $result->message);
    }
}
