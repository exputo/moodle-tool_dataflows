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

/**
 * Behat data generator for tool_dataflows.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_tool_dataflows_generator extends behat_generator_base {
    /**
     * Get the entities that Behat can create with "the following "tool_dataflows > ..." exist".
     *
     * @return array
     */
    protected function get_creatable_entities(): array {
        return [
            'dataflows' => [
                'singular' => 'dataflow',
                'datagenerator' => 'dataflow',
                'required' => ['name'],
            ],
            'steps' => [
                'singular' => 'step',
                'datagenerator' => 'step',
                'required' => ['dataflow', 'name'],
                'switchids' => ['dataflow' => 'dataflowid'],
            ],
            'runs' => [
                'singular' => 'run',
                'datagenerator' => 'run',
                'required' => ['dataflow'],
                'switchids' => ['dataflow' => 'dataflowid'],
            ],
        ];
    }

    /**
     * Get a dataflow id from its name.
     *
     * @param string $name
     * @return int
     */
    protected function get_dataflow_id(string $name): int {
        global $DB;
        return (int) $DB->get_field('tool_dataflows', 'id', ['name' => $name], MUST_EXIST);
    }
}
