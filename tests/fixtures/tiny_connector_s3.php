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

use tool_dataflows\local\step\connector_s3;

/**
 * Child class of connector_s3 with enforced secrets used for testing
 *
 * @package    tool_dataflows
 * @author     Kevin Pham <kevinpham@catalyst-au.net>
 * @copyright  Catalyst IT, 2022
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tiny_connector_s3 extends connector_s3 {
    /**
     * Returns the name of this step.
     *
     * @return string
     */
    public function get_name(): string {
        return 'stepname';
    }

    /**
     * Return the definition of the fields available in this form.
     *
     * @return array
     */
    public static function form_define_fields(): array {
        return [
            'bucket'            => ['type' => PARAM_TEXT],
            'region'            => ['type' => PARAM_TEXT],
            'key'               => ['type' => PARAM_TEXT],
            'secret'            => ['type' => PARAM_TEXT, 'secret' => true],
            'source'            => ['type' => PARAM_TEXT],
            'target'            => ['type' => PARAM_TEXT],
            'sourceremote'      => ['type' => PARAM_BOOL],
        ];
    }

    /**
     * This will not perform s3 operations and will do effectively nothing.
     *
     * @param  mixed|null $input
     * @return mixed
     */
    public function execute($input = null) {
        return true;
    }
}
