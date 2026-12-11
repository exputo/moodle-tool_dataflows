<?php
// This file is part of Moodle - http://moodle.org/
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

namespace tool_dataflows\local\variables;

/**
 * Read-only view of a variable tree, handed to expressions.
 *
 * Symfony ExpressionLanguage lets an expression call any public method of an
 * object it is given, so expressions get this instead of the tree itself.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class var_reader {
    /** @var var_object_visible the tree to read from */
    private $tree;

    /**
     * Constructor.
     *
     * @param var_object_visible $tree
     */
    public function __construct(var_object_visible $tree) {
        $this->tree = $tree;
    }

    /**
     * Gets a resolved value.
     *
     * @param string $name fully qualified (dot separated) variable name
     * @return mixed
     */
    public function get(string $name) {
        return $this->tree->get($name);
    }
}
