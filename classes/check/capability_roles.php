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

namespace tool_dataflows\check;

use core\check\check;
use core\check\result;

/**
 * Flags roles that hold the dataflows authoring capability without site administration.
 *
 * Every dataflows page also requires moodle/site:config, so such a grant has no
 * effect. It is usually left over from releases that gave the capability to the
 * manager archetype by default.
 *
 * @package     tool_dataflows
 * @copyright   2026 Exputo
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class capability_roles extends check {
    /**
     * Get the short check name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('check:capability_roles', 'tool_dataflows');
    }

    /**
     * Link to the role definitions.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        $url = new \moodle_url('/admin/roles/manage.php');
        return new \action_link($url, get_string('defineroles', 'core_role'));
    }

    /**
     * Find roles that hold the capability but not moodle/site:config.
     *
     * @return \stdClass[] role records keyed by id
     */
    public static function get_inert_roles(): array {
        $context = \context_system::instance();
        $authoring = get_roles_with_capability('tool/dataflows:managedataflows', CAP_ALLOW, $context);
        $siteconfig = get_roles_with_capability('moodle/site:config', CAP_ALLOW, $context);
        return array_diff_key($authoring, $siteconfig);
    }

    /**
     * Getter for the status of the check.
     *
     * @return result
     */
    public function get_result(): result {
        $roles = self::get_inert_roles();
        if (empty($roles)) {
            return new result(result::OK, get_string('check:capability_roles_ok', 'tool_dataflows'));
        }

        $items = [];
        foreach (role_fix_names($roles, \context_system::instance(), ROLENAME_ORIGINAL) as $role) {
            $url = new \moodle_url('/admin/roles/define.php', ['action' => 'view', 'roleid' => $role->id]);
            $items[] = \html_writer::link($url, s($role->localname));
        }
        $details = get_string('check:capability_roles_details', 'tool_dataflows', \html_writer::alist($items));
        return new result(
            result::WARNING,
            get_string('check:capability_roles_inert', 'tool_dataflows', count($roles)),
            $details
        );
    }
}
