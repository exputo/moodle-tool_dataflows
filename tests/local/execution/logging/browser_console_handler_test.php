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

namespace tool_dataflows\local\execution\logging;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\execution\logging\browser_console_handler::class)]
/**
 * Log messages cannot end the console script early.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\execution\logging\browser_console_handler
 */
final class browser_console_handler_test extends \advanced_testcase {
    /**
     * A closing script tag or comment opener in a message is escaped.
     */
    public function test_escape_script(): void {
        $script = '<script>console.log("a</script><img src=x onerror=alert(1)><!--b");</script>';
        $escaped = browser_console_handler::escape_script($script);
        $this->assertSame('<script>console.log("a<\/script><img src=x onerror=alert(1)><\!--b");</script>', $escaped);
        $this->assertSame(1, substr_count(strtolower($escaped), '</script'));

        // Bare JavaScript output is escaped the same way.
        $this->assertSame('console.log("<\/script>");', browser_console_handler::escape_script('console.log("</script>");'));
    }
}
