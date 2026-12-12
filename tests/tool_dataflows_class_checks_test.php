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
use tool_dataflows\local\step\writer_stream;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\writer_stream::class)]
/**
 * Only step and encoder classes can be named as a step type or an encoder, since both are instantiated.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\manager
 * @covers \tool_dataflows\step
 * @covers \tool_dataflows\local\step\writer_stream
 */
final class tool_dataflows_class_checks_test extends \advanced_testcase {
    public function test_is_step_type(): void {
        $this->assertTrue(manager::is_step_type(\tool_dataflows\local\step\connector_debugging::class));
        $this->assertTrue(manager::is_step_type('\\' . \tool_dataflows\local\step\reader_array::class));
        $this->assertFalse(manager::is_step_type(\tool_dataflows\local\step\base_step::class));
        $this->assertFalse(manager::is_step_type(\stdClass::class));
        $this->assertFalse(manager::is_step_type(\core\task\manager::class));
        $this->assertFalse(manager::is_step_type('not\\a\\class'));
        $this->assertFalse(manager::is_step_type(''));
    }

    public function test_step_with_other_class_is_invalid(): void {
        $this->resetAfterTest();
        $dataflow = new dataflow();
        $dataflow->name = 'types';
        $dataflow->save();

        $step = new step();
        $step->name = 'bad';
        $step->dataflowid = $dataflow->id;
        $step->type = \stdClass::class;
        $step->config = Yaml::dump([]);
        $this->assertFalse($step->is_valid());
        $this->assertArrayHasKey('type', $step->get_errors());
    }

    public function test_resolve_encoder(): void {
        $this->assertSame(writer_stream::LOCAL_ENCODER_PATH . '\\json', writer_stream::resolve_encoder('json'));
        $this->assertSame(
            writer_stream::LOCAL_ENCODER_PATH . '\\csv',
            writer_stream::resolve_encoder(writer_stream::LOCAL_ENCODER_PATH . '\\csv')
        );
        $this->assertSame('', writer_stream::resolve_encoder(\stdClass::class));
        $this->assertSame('', writer_stream::resolve_encoder(\core\task\manager::class));
        $this->assertSame('', writer_stream::resolve_encoder('nosuchformat'));
    }
}
