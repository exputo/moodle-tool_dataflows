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

use Monolog\Level;
use Monolog\LogRecord;
use tool_dataflows\local\execution\logging\mtrace_handler;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\execution\logging\mtrace_handler::class)]
/**
 * Tests for the mtrace log handler.
 *
 * @package    tool_dataflows
 * @copyright  2026 Exputo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\execution\logging\mtrace_handler
 */
final class tool_dataflows_mtrace_handler_test extends \advanced_testcase {
    /**
     * A record below the handler's level is not handled (it used to recurse forever).
     */
    public function test_handle_below_level(): void {
        $handler = new mtrace_handler(Level::Error);

        ob_start();
        $handled = $handler->handle(new LogRecord(new \DateTimeImmutable(), 'test', Level::Debug, 'quiet'));
        $this->assertFalse($handled);
        $this->assertSame('', ob_get_clean());

        ob_start();
        $this->assertTrue($handler->handle(new LogRecord(new \DateTimeImmutable(), 'test', Level::Error, 'loud')));
        $this->assertStringContainsString('loud', ob_get_clean());
    }
}
