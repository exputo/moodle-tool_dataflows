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

use tool_dataflows\local\step\connector_directory_file_list;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\connector_directory_file_list::class)]
#[\PHPUnit\Framework\Attributes\CoversTrait(\tool_dataflows\local\step\directory_file_list_trait::class)]
/**
 * Tests for the directory file list constraints.
 *
 * @package    tool_dataflows
 * @copyright  2026 Exputo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\step\connector_directory_file_list
 * @covers \tool_dataflows\local\step\directory_file_list_trait
 */
final class tool_dataflows_directory_file_list_test extends \advanced_testcase {
    /**
     * Sort types and the expected order.
     *
     * @return array
     */
    public static function sort_provider(): array {
        return [
            'alpha' => ['alpha', ['/d/a10', '/d/a2', '/d/b']],
            'alpha reverse' => ['alpha_reverse', ['/d/b', '/d/a2', '/d/a10']],
            'natural' => ['natural', ['/d/a2', '/d/a10', '/d/b']],
            'unset keeps the listed order' => ['', ['/d/b', '/d/a2', '/d/a10']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sort_provider')]
    /**
     * Files are sorted as configured, and an unset sort keeps the listed order.
     *
     * @dataProvider sort_provider
     * @param string $sort
     * @param array $expected
     */
    public function test_sort(string $sort, array $expected): void {
        $step = new connector_directory_file_list();
        $list = $step->apply_list_constraints(['/d/b', '/d/a2', '/d/a10'], 'absolutepath', $sort, 0, null, true, '/d');
        $this->assertSame($expected, $list);
    }
}
