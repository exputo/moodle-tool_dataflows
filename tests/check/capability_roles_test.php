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

namespace tool_dataflows\check;

use core\check\result;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\check\capability_roles::class)]
/**
 * Tests for the capability_roles security check.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\check\capability_roles
 */
final class capability_roles_test extends \advanced_testcase {
    /**
     * New installs give the capability to no role, so the check passes.
     */
    public function test_ok_by_default(): void {
        $this->resetAfterTest();
        $this->assertSame(result::OK, (new capability_roles())->get_result()->get_status());
    }

    /**
     * A role with the capability but without site:config is reported.
     */
    public function test_warns_on_inert_grant(): void {
        $this->resetAfterTest();
        $context = \context_system::instance();
        $managerid = $this->getDataGenerator()->create_role(['archetype' => 'manager']);
        assign_capability('tool/dataflows:managedataflows', CAP_ALLOW, $managerid, $context->id, true);

        $check = new capability_roles();
        $this->assertArrayHasKey($managerid, capability_roles::get_inert_roles());
        $this->assertSame(result::WARNING, $check->get_result()->get_status());

        // Once the role also has site:config the grant is meaningful, not inert.
        assign_capability('moodle/site:config', CAP_ALLOW, $managerid, $context->id, true);
        $this->assertArrayNotHasKey($managerid, capability_roles::get_inert_roles());
    }
}
