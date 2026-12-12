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
use tool_dataflows\local\step\connector_email;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\execution\engine::class)]
/**
 * A run cannot send more emails than the plugin settings allow.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\execution\engine
 */
final class tool_dataflows_email_limit_test extends \advanced_testcase {
    /**
     * Creates a dataflow with the given number of chained email steps.
     *
     * @param int $count
     * @return dataflow
     */
    private function create_dataflow(int $count): dataflow {
        $dataflow = new dataflow();
        $dataflow->name = 'email';
        $dataflow->enabled = true;
        $dataflow->save();

        $previous = null;
        for ($i = 1; $i <= $count; $i++) {
            $step = new step();
            $step->name = 'email' . $i;
            $step->type = connector_email::class;
            $step->config = Yaml::dump([
                'to' => "person{$i}@example.com",
                'name' => 'Person',
                'subject' => 'Subject',
                'message' => 'Message',
            ]);
            if ($previous) {
                $step->depends_on([$previous]);
            }
            $dataflow->add_step($step);
            $previous = $step;
        }
        return $dataflow;
    }

    /**
     * Runs a dataflow, returning the exception that stopped it, if any.
     *
     * @param dataflow $dataflow
     * @return \moodle_exception|null
     */
    private function run_dataflow(dataflow $dataflow): ?\moodle_exception {
        ob_start();
        try {
            $engine = new engine(new dataflow($dataflow->id), false, false);
            $engine->execute();
            return null;
        } catch (\moodle_exception $e) {
            return $e;
        } finally {
            ob_end_clean();
        }
    }

    /**
     * The run stops when it reaches the limit, and 0 means no limit.
     */
    public function test_limit(): void {
        $this->resetAfterTest();
        $dataflow = $this->create_dataflow(3);

        set_config('email_max_per_run', 2, 'tool_dataflows');
        $sink = $this->redirectEmails();
        $exception = $this->run_dataflow($dataflow);
        $this->assertNotNull($exception);
        $this->assertEquals('email_limit_reached', $exception->errorcode);
        $this->assertCount(2, $sink->get_messages());
        $sink->clear();

        set_config('email_max_per_run', 0, 'tool_dataflows');
        $this->assertNull($this->run_dataflow($dataflow));
        $this->assertCount(3, $sink->get_messages());
    }
}
