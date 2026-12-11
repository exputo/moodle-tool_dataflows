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

namespace tool_dataflows\local;

/**
 * Loads the plugin's bundled libraries only when one of their classes is first needed.
 *
 * The bundled Composer autoloader is appended, never prepended, so any library that
 * Moodle core (or another loader) already provides is used in preference to the
 * plugin's copy. Requests that never touch a dataflow class load nothing at all.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class vendor_loader {
    /** Namespaces provided by the bundled libraries. */
    const PREFIXES = ['Monolog\\', 'ParagonIE\\', 'phpseclib3\\', 'Psr\\', 'Symfony\\'];

    /** @var bool Whether the lazy loader has been registered. */
    private static $registered = false;

    /** @var \Composer\Autoload\ClassLoader|null The bundled Composer autoloader, once loaded. */
    private static $loader = null;

    /**
     * Register the lazy loader. Safe to call more than once.
     */
    public static function register(): void {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        spl_autoload_register([self::class, 'autoload'], true, false);
    }

    /**
     * Load the bundled Composer autoloader now.
     */
    public static function load(): void {
        if (self::$loader === null) {
            self::$loader = require(__DIR__ . '/../../vendor/autoload.php');
        }
    }

    /**
     * Autoload callback: loads the bundled libraries on the first request for one of their classes.
     *
     * @param string $class
     */
    public static function autoload(string $class): void {
        if (self::$loader !== null) {
            // Composer's own loader is registered by now and handles the rest.
            return;
        }
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($class, $prefix)) {
                self::load();
                self::$loader->loadClass($class);
                return;
            }
        }
    }
}
