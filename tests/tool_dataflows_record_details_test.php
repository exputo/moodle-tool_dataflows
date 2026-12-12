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
use tool_dataflows\local\step\connector_debugging;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\dataflow::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\variables\var_step::class)]
/**
 * Dataflows and steps record who created them, and step variables carry the step's own details.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\dataflow
 * @covers \tool_dataflows\step
 * @covers \tool_dataflows\local\variables\var_step
 */
final class tool_dataflows_record_details_test extends \advanced_testcase {
    /**
     * Set up before each test
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Creates a dataflow with one debugging step.
     *
     * @param string $description The step description.
     * @return array [dataflow, step]
     */
    private function create_dataflow(string $description): array {
        $dataflow = new dataflow();
        $dataflow->name = 'details';
        $dataflow->save();

        $step = new step();
        $step->name = 'debug';
        $step->type = connector_debugging::class;
        $step->description = $description;
        $step->config = Yaml::dump([]);
        $dataflow->add_step($step);
        return [$dataflow, $step];
    }

    public function test_creator_is_recorded(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        [$dataflow, $step] = $this->create_dataflow('A step');

        $this->assertEquals($user->id, $dataflow->get('userid'));
        $this->assertEquals($user->id, $step->get('userid'));
    }

    public function test_step_variables_use_the_step_description_and_type(): void {
        $this->setAdminUser();
        // The description is text, so an expression in it must stay as written.
        [$dataflow, $step] = $this->create_dataflow('Uses ${{ dataflow.name }} as written');

        $vars = $dataflow->get_variables_root();
        $this->assertSame('Uses ${{ dataflow.name }} as written', $vars->get("steps.{$step->alias}.description"));
        $this->assertSame(connector_debugging::class, $vars->get("steps.{$step->alias}.type"));
    }
}
