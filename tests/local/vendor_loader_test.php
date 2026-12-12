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

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\vendor_loader::class)]
/**
 * The bundled libraries load on demand and never take precedence over core's.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\vendor_loader
 */
final class vendor_loader_test extends \advanced_testcase {
    /**
     * Core's class loader comes before both of the plugin's loaders.
     */
    public function test_loaders_are_appended(): void {
        vendor_loader::register();
        vendor_loader::load();

        $core = $lazy = $composer = null;
        foreach (spl_autoload_functions() as $i => $loader) {
            if (is_array($loader) && is_string($loader[0]) && is_a($loader[0], \core_component::class, true)) {
                $core ??= $i;
            } else if ($loader === [vendor_loader::class, 'autoload']) {
                $lazy = $i;
            } else if (is_array($loader) && $loader[0] instanceof \Composer\Autoload\ClassLoader) {
                $classmap = $loader[0]->getClassMap();
                if (isset($classmap[\Symfony\Component\ExpressionLanguage\ExpressionLanguage::class])) {
                    $composer = $i;
                }
            }
        }
        $this->assertNotNull($core);
        $this->assertNotNull($lazy);
        $this->assertNotNull($composer);
        $this->assertGreaterThan($core, $lazy);
        $this->assertGreaterThan($core, $composer);
    }

    /**
     * Bundled classes resolve, and only the plugin's own copies of libraries core lacks are used.
     */
    public function test_bundled_classes_resolve(): void {
        vendor_loader::register();

        $this->assertTrue(class_exists(\Symfony\Component\ExpressionLanguage\ExpressionLanguage::class));
        $this->assertTrue(class_exists(\phpseclib3\Net\SFTP::class));
        $this->assertTrue(class_exists(\Monolog\Logger::class));
        $this->assertFalse(class_exists(\Symfony\Bridge\Monolog\Logger::class));
        // Removed with monolog-bundle. Core may ship its own copy, but never from this plugin.
        $vardumper = \Symfony\Component\VarDumper\VarDumper::class;
        if (class_exists($vardumper)) {
            $file = (new \ReflectionClass($vardumper))->getFileName();
            $this->assertStringNotContainsString('/admin/tool/dataflows/', $file);
        }
    }
}
