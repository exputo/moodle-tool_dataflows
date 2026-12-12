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

use Monolog\Handler\BrowserConsoleHandler;

/**
 * Writes log records to the browser's developer console.
 *
 * Monolog's handler puts log messages in an inline script but only escapes quotes,
 * backslashes and newlines, so a "</script>" in a message (for example from the data
 * a flow processed) would end the script and be parsed as HTML. This makes sure the
 * script cannot be closed early.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class browser_console_handler extends BrowserConsoleHandler {
    // The two methods below override Monolog's, so they keep its names.
    // phpcs:disable moodle.NamingConventions.ValidFunctionName.LowercaseMethod

    /**
     * Register this class's send(), so the escaping below is used.
     */
    protected function registerShutdownFunction(): void {
        if (PHP_SAPI !== 'cli') {
            register_shutdown_function([static::class, 'send']);
        }
    }

    /**
     * Writes the script, escaping anything that could end it early.
     *
     * @param string $str
     */
    protected static function writeOutput(string $str): void {
        echo self::escape_script($str);
    }
    // phpcs:enable moodle.NamingConventions.ValidFunctionName.LowercaseMethod

    /**
     * Escapes "</" and "<!--" inside the generated script.
     *
     * In the JavaScript string literals Monolog generates, "<\/" and "<\!--" mean the same
     * as the original text, but the HTML parser no longer sees a closing tag or comment.
     *
     * @param string $str The output, either "<script>...</script>" or bare JavaScript.
     * @return string
     */
    public static function escape_script(string $str): string {
        $open = '<script>';
        $close = '</script>';
        $wrapped = str_starts_with($str, $open) && str_ends_with($str, $close);
        $body = $wrapped ? substr($str, strlen($open), -strlen($close)) : $str;
        $body = str_replace(['</', '<!--'], ['<\/', '<\!--'], $body);
        return $wrapped ? $open . $body . $close : $body;
    }
}
