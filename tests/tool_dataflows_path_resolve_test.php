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

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\helper::class)]
/**
 * Tests for resolving and validating step file paths.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\helper
 */
final class tool_dataflows_path_resolve_test extends \advanced_testcase {
    /** @var string scratch directory for the run */
    private string $scratch;

    /** @var string a directory listed in permitted_dirs */
    private string $permitted;

    /** @var string a directory outside every permitted location */
    private string $outside;

    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();

        $this->scratch = make_request_directory();
        $this->permitted = $CFG->dataroot . '/dataflows';
        $this->outside = make_request_directory();
        @mkdir($this->permitted, $CFG->directorypermissions, true);
        set_config('permitted_dirs', '[dataroot]/dataflows', 'tool_dataflows');
    }

    /**
     * Paths that resolve successfully.
     */
    public function test_allowed_paths(): void {
        global $CFG;
        $this->assertSame($this->scratch . '/a/b.csv', helper::path_resolve_local('a/b.csv', $this->scratch));
        $this->assertSame($this->scratch . '/a/b.csv', helper::path_resolve_local('./a//b.csv', $this->scratch));
        $this->assertSame(
            $CFG->dataroot . '/dataflows/in.csv',
            helper::path_resolve_local('[dataroot]/dataflows/in.csv', $this->scratch)
        );
        $this->assertSame(
            $this->permitted . '/new/dir/out.csv',
            helper::path_resolve_local('file://' . $this->permitted . '/new/dir/out.csv', $this->scratch)
        );
        // Absolute paths into the scratch directory (e.g. temporary files) are allowed.
        $this->assertSame($this->scratch . '/tmp1', helper::path_resolve_local($this->scratch . '/tmp1', $this->scratch));
    }

    /**
     * Paths that must be refused.
     *
     * @dataProvider refused_provider
     * @param string $path path with {outside} and {permitted} placeholders
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused_provider')]
    public function test_refused_paths(string $path): void {
        $path = str_replace(['{outside}', '{permitted}'], [$this->outside, $this->permitted], $path);
        $this->expectException(\moodle_exception::class);
        helper::path_resolve_local($path, $this->scratch);
    }

    /**
     * Data provider for test_refused_paths().
     *
     * @return array
     */
    public static function refused_provider(): array {
        return [
            'relative traversal' => ['../../../../etc/passwd'],
            'nested traversal' => ['a/../../x'],
            'traversal out of permitted dir' => ['[dataroot]/dataflows/../cache/core_component.php'],
            'sibling with permitted prefix' => ['{permitted}-evil/x'],
            'unlisted absolute dir' => ['{outside}/x'],
            'php filter wrapper' => ['php://filter/convert.base64-encode/resource=/etc/hosts'],
            'http wrapper' => ['http://169.254.169.254/latest/meta-data/'],
            'remote scheme' => ['sftp://host/x'],
            'file scheme without absolute path' => ['file://relative/x'],
            'empty' => [''],
            'root only' => ['/'],
        ];
    }

    /**
     * A symbolic link inside a permitted directory cannot point outside it.
     */
    public function test_symlink_escape_refused(): void {
        $link = $this->permitted . '/escape';
        if (!@symlink($this->outside, $link)) {
            $this->markTestSkipped('Cannot create symbolic links here.');
        }
        try {
            $this->expectException(\moodle_exception::class);
            helper::path_resolve_local($link . '/x', $this->scratch);
        } finally {
            unlink($link);
        }
    }

    /**
     * A permitted directory that does not exist yet, under a symbolic link, still permits paths in it.
     */
    public function test_permitted_dir_not_created_under_symlink(): void {
        $link = $this->scratch . '/linked';
        if (!@symlink($this->outside, $link)) {
            $this->markTestSkipped('Cannot create symbolic links here.');
        }
        try {
            set_config('permitted_dirs', $link . '/exports', 'tool_dataflows');
            $resolved = helper::path_resolve_local($link . '/exports/out.csv', make_request_directory());
            $this->assertStringEndsWith('/exports/out.csv', $resolved);
            // A sibling of the permitted directory is still refused.
            $this->expectException(\moodle_exception::class);
            helper::path_resolve_local($link . '/other/out.csv', make_request_directory());
        } finally {
            unlink($link);
        }
    }

    /**
     * A permitted directory of / permits every local path.
     */
    public function test_root_permits_everything(): void {
        set_config('permitted_dirs', '/', 'tool_dataflows');
        $this->assertSame($this->outside . '/x', helper::path_resolve_local($this->outside . '/x', $this->scratch));
    }

    /**
     * On a Windows server, paths with a backslash or a drive letter are refused.
     */
    public function test_windows_paths_refused(): void {
        $normalise = new \ReflectionMethod(helper::class, 'path_normalise_local');
        $normalise->setAccessible(true);

        foreach (['..\\..\\outside.txt', 'sub\\..\\..\\x', 'C:/Windows/x', 'C:x', 'file:///C:/x'] as $path) {
            try {
                $normalise->invoke(null, $path, true);
                $this->fail("'$path' should be refused on Windows");
            } catch (\moodle_exception $e) {
                $this->assertSame('path_invalid', $e->errorcode);
            }
        }
        $this->assertSame('sub/file.txt', $normalise->invoke(null, 'sub/file.txt', true));

        // Elsewhere they are ordinary file names.
        $this->assertSame('a\\b:c', $normalise->invoke(null, 'a\\b:c', false));
    }

    /**
     * Save-time validation defers expressions and remote paths, and refuses the rest.
     */
    public function test_path_validate(): void {
        $this->assertTrue(helper::path_validate('${{ steps.reader.record.path }}'));
        $this->assertTrue(helper::path_validate('sftp://host/file.txt'));
        $this->assertTrue(helper::path_validate('s3://bucket/file.txt'));
        $this->assertTrue(helper::path_validate('relative/file.txt'));
        $this->assertTrue(helper::path_validate('[dataroot]/dataflows/file.txt'));
        $this->assertNotTrue(helper::path_validate('../file.txt'));
        $this->assertNotTrue(helper::path_validate('php://filter/resource=/etc/hosts'));
        $this->assertNotTrue(helper::path_validate($this->outside . '/file.txt'));
    }
}
