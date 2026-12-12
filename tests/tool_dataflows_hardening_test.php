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
use tool_dataflows\local\step\connector_noop;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\visualiser::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\base_step::class)]
/**
 * Regression tests for input handling at the plugin's trust boundaries.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\visualiser
 * @covers \tool_dataflows\local\step\base_step
 */
final class tool_dataflows_hardening_test extends \advanced_testcase {
    /**
     * Image types outside the allowlist never reach the dot command line.
     */
    public function test_visualiser_rejects_unknown_type(): void {
        $this->expectException(\moodle_exception::class);
        visualiser::generate('digraph {}', 'svg;id>/tmp/pwned');
    }

    /**
     * YAML step fields do not deserialise PHP objects.
     */
    public function test_step_yaml_fields_do_not_build_objects(): void {
        $data = (object) ['config_outputs' => "x: !php/object 'O:8:\"stdClass\":0:{}'"];
        (new connector_noop())->form_convert_fields($data);

        $config = Yaml::parse($data->config);
        $this->assertArrayHasKey('outputs', $config);
        $this->assertNull($config['outputs']['x']);
    }
}
