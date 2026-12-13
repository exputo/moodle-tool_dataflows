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
 * Data generator for tool_dataflows.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tool_dataflows_generator extends component_generator_base {
    /**
     * Create a dataflow.
     *
     * @param array $record name, enabled
     * @return \tool_dataflows\dataflow
     */
    public function create_dataflow(array $record = []): \tool_dataflows\dataflow {
        $dataflow = new \tool_dataflows\dataflow();
        $dataflow->set('name', $record['name'] ?? 'Dataflow');
        $dataflow->set('enabled', (int) ($record['enabled'] ?? 0));
        $dataflow->create();
        return $dataflow;
    }

    /**
     * Add a step to a dataflow.
     *
     * @param array $record dataflowid, name, type (a class name, or a short name in local\step)
     * @return \tool_dataflows\step
     */
    public function create_step(array $record): \tool_dataflows\step {
        $dataflow = new \tool_dataflows\dataflow($record['dataflowid']);
        $type = $record['type'] ?? 'connector_debugging';
        if (strpos($type, '\\') === false) {
            $type = 'tool_dataflows\\local\\step\\' . $type;
        }
        $step = new \tool_dataflows\step();
        $step->name = $record['name'] ?? 'Step';
        $step->type = $type;
        if (!empty($record['config'])) {
            $step->config = $record['config'];
        }
        $dataflow->add_step($step);
        return $step;
    }

    /**
     * Record a finished run of a dataflow.
     *
     * @param array $record dataflowid
     * @return \tool_dataflows\run
     */
    public function create_run(array $record): \tool_dataflows\run {
        $run = new \tool_dataflows\run();
        $run->dataflowid = $record['dataflowid'];
        $run->initialise((string) \tool_dataflows\local\execution\engine::STATUS_FINALISED, '');
        $run->timefinished = microtime(true);
        $run->save();
        return $run;
    }
}
