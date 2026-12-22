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

use Symfony\Component\Yaml\Yaml;

defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/../db/upgrade.php');

#[\PHPUnit\Framework\Attributes\CoversFunction('xmldb_tool_dataflows_keep_step_behaviour')]
#[\PHPUnit\Framework\Attributes\CoversFunction('xmldb_tool_dataflows_add_step_depends_id')]
/**
 * Tests for the upgrade helpers added in the 2026 security release.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers ::xmldb_tool_dataflows_keep_step_behaviour
 * @covers ::xmldb_tool_dataflows_add_step_depends_id
 */
final class tool_dataflows_upgrade_helpers_test extends \advanced_testcase {
    /** @var string the dependency table */
    private const TABLE = 'tool_dataflows_step_depends';

    /** @var string the table the dependency helper builds */
    private const TEMPTABLE = 'tool_dataflows_stepdeps_new';

    /** @var int id of the dataflow the step rows belong to */
    private $dataflowid;

    /**
     * Start each test with an empty dataflow and no step limit settings.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->dataflowid = $DB->insert_record('tool_dataflows', [
            'name' => 'Upgrade', 'userid' => 2, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $settings = [
            'aws_ambient_credentials', 'webservice_allow_admin', 'wait_max_seconds', 'run_retention_days',
            'email_max_per_run', 'max_memory_mb',
        ];
        foreach ($settings as $name) {
            unset_config($name, 'tool_dataflows');
        }
    }

    /**
     * Store a step row as an older version would have, without any validation.
     *
     * @param string $type short step type name, or a full class name
     * @param string $config raw YAML
     * @return int step id
     */
    private function add_step_row(string $type, string $config): int {
        global $DB;
        static $n = 0;
        $n++;
        return $DB->insert_record('tool_dataflows_steps', [
            'dataflowid' => $this->dataflowid,
            'alias' => "step$n",
            'name' => "Step $n",
            'type' => strpos($type, '\\') === false ? 'tool_dataflows\\local\\step\\' . $type : $type,
            'config' => $config,
            'timecreated' => time(),
            'userid' => 2,
            'timemodified' => time(),
        ]);
    }

    /**
     * With no affected steps, the new limits keep their defaults.
     */
    public function test_keep_step_behaviour_leaves_defaults(): void {
        $generator = $this->getDataGenerator();
        $user = $generator->create_user();
        $this->add_step_row('connector_s3', Yaml::dump(['key' => 'AKIA', 'secret' => 'x']));
        $this->add_step_row('flow_web_service', Yaml::dump(['user' => $user->username]));
        $this->add_step_row('connector_wait', Yaml::dump(['timesec' => '300']));
        $this->add_step_row('connector_wait', Yaml::dump(['timesec' => '${{ 9999 }}']));
        $this->add_step_row('connector_sns_notify', "key: [unclosed");

        xmldb_tool_dataflows_keep_step_behaviour();

        $this->assertFalse(get_config('tool_dataflows', 'aws_ambient_credentials'));
        $this->assertFalse(get_config('tool_dataflows', 'webservice_allow_admin'));
        $this->assertFalse(get_config('tool_dataflows', 'wait_max_seconds'));
        $this->assertFalse(get_config('tool_dataflows', 'email_max_per_run'));
        $this->assertFalse(get_config('tool_dataflows', 'max_memory_mb'));
        // Upgraded sites keep their run history; only new installs get the 90 day default.
        $this->assertEquals(0, get_config('tool_dataflows', 'run_retention_days'));

        // A retention period the site already has is kept.
        set_config('run_retention_days', 30, 'tool_dataflows');
        xmldb_tool_dataflows_keep_step_behaviour();
        $this->assertEquals(30, get_config('tool_dataflows', 'run_retention_days'));
    }

    /**
     * Steps that rely on the old behaviour turn on the matching setting.
     */
    public function test_keep_step_behaviour_keeps_existing_flows_working(): void {
        // Older exports wrote the type with a leading backslash.
        $this->add_step_row('\\tool_dataflows\\local\\step\\flow_s3', Yaml::dump(['bucket' => 'b', 'key' => '']));
        $this->add_step_row('flow_email', Yaml::dump(['to' => 'a@example.com']));
        $this->add_step_row('reader_json', Yaml::dump(['pathtojson' => 'in.json']));
        $this->add_step_row('flow_update_user', Yaml::dump(['userid' => '1', 'fields' => ['city' => 'x', 'username' => 'x']]));
        $this->add_step_row('flow_web_service', Yaml::dump(['user' => 'admin']));
        $this->add_step_row('connector_wait', Yaml::dump(['timesec' => '900']));
        $this->add_step_row('connector_wait', Yaml::dump(['timesec' => 600]));

        $this->expectOutputRegex("/dataflow 'Upgrade' .* no longer allowed \\(username\\)/");
        xmldb_tool_dataflows_keep_step_behaviour();

        $this->assertEquals(1, get_config('tool_dataflows', 'aws_ambient_credentials'));
        $this->assertEquals(1, get_config('tool_dataflows', 'webservice_allow_admin'));
        $this->assertEquals(900, get_config('tool_dataflows', 'wait_max_seconds'));
        $this->assertEquals(0, get_config('tool_dataflows', 'email_max_per_run'));
        $this->assertEquals(0, get_config('tool_dataflows', 'max_memory_mb'));
    }

    /**
     * Replace the dependency table with the shape releases before 2026121106 installed.
     *
     * @param array $rows [stepid, dependson, position] rows to put in it
     */
    private function make_old_dependency_table(array $rows): void {
        global $DB;
        $dbman = $DB->get_manager();
        $dbman->drop_table(new \xmldb_table(self::TABLE));
        $table = new \xmldb_table(self::TABLE);
        $table->add_field('stepid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('dependson', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('position', XMLDB_TYPE_INTEGER, '4', null, null, null, null);
        $table->add_key('stepid_dependson', XMLDB_KEY_UNIQUE, ['stepid', 'dependson']);
        $table->add_key('stepid', XMLDB_KEY_FOREIGN, ['stepid'], 'tool_dataflows_steps', ['id']);
        $table->add_key('dependson', XMLDB_KEY_FOREIGN, ['dependson'], 'tool_dataflows_steps', ['id']);
        $dbman->create_table($table);
        $this->insert_dependency_rows(self::TABLE, $rows);
    }

    /**
     * Insert rows without asking for an id, which the old table does not have.
     *
     * @param string $tablename
     * @param array $rows [stepid, dependson, position]
     */
    private function insert_dependency_rows(string $tablename, array $rows): void {
        global $DB;
        foreach ($rows as [$stepid, $dependson, $position]) {
            $DB->execute(
                "INSERT INTO {" . $tablename . "} (stepid, dependson, position) VALUES (?, ?, ?)",
                [$stepid, $dependson, $position]
            );
        }
    }

    /**
     * Some dependency rows: a join with ordered inputs, and a plain link.
     *
     * @return array [stepid, dependson, position]
     */
    private function dependency_rows(): array {
        $a = $this->add_step_row('reader_array', '');
        $b = $this->add_step_row('reader_array', '');
        $c = $this->add_step_row('flow_logic_join', '');
        $d = $this->add_step_row('writer_debugging', '');
        return [[$c, $a, 0], [$c, $b, 1], [$d, $c, null]];
    }

    /**
     * Check the table has the current shape and exactly the given rows.
     *
     * @param array $rows [stepid, dependson, position]
     */
    private function assert_current_table(array $rows): void {
        global $DB;
        $dbman = $DB->get_manager();
        $this->assertFalse($dbman->table_exists(self::TEMPTABLE));
        $this->assertTrue($dbman->field_exists(self::TABLE, 'id'));

        $actual = array_map(
            fn($r) => [(int) $r->stepid, (int) $r->dependson,
            $r->position === null ? null : (int) $r->position],
            array_values($DB->get_records(self::TABLE, null, 'stepid, dependson'))
        );
        usort($rows, fn($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]);
        $this->assertSame($rows, $actual);

        // New rows get an id, and the unique key still holds.
        [$stepid, $dependson] = $rows[0];
        $other = $this->add_step_row('writer_debugging', '');
        $this->assertGreaterThan(0, $DB->insert_record(self::TABLE, ['stepid' => $other, 'dependson' => $stepid]));
        try {
            $DB->insert_record(self::TABLE, ['stepid' => $stepid, 'dependson' => $dependson]);
            $this->fail('Duplicate dependency was accepted');
        } catch (\dml_write_exception $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    /**
     * The table from an older release gets an id, and keeps every row.
     */
    public function test_add_step_depends_id(): void {
        $rows = $this->dependency_rows();
        $this->make_old_dependency_table($rows);

        xmldb_tool_dataflows_add_step_depends_id();

        $this->assert_current_table($rows);
    }

    /**
     * Running it again on the current table changes nothing.
     */
    public function test_add_step_depends_id_is_a_no_op_when_done(): void {
        global $DB;
        $rows = $this->dependency_rows();
        $this->insert_dependency_rows(self::TABLE, $rows);
        $ids = $DB->get_fieldset_select(self::TABLE, 'id', '1 = 1');

        xmldb_tool_dataflows_add_step_depends_id();

        $this->assertEquals($ids, $DB->get_fieldset_select(self::TABLE, 'id', '1 = 1'));
        $this->assert_current_table($rows);
    }

    /**
     * Build the new table the way the helper does, holding the given rows.
     *
     * @param array $rows [stepid, dependson, position]
     */
    private function make_new_dependency_table(array $rows): void {
        global $DB;
        $temp = new \xmldb_table(self::TEMPTABLE);
        $temp->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $temp->add_field('stepid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $temp->add_field('dependson', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $temp->add_field('position', XMLDB_TYPE_INTEGER, '4', null, null, null, null);
        $temp->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $temp->add_key('stepid_dependson', XMLDB_KEY_UNIQUE, ['stepid', 'dependson']);
        // The same keys as the upgrade, so the table renamed into place keeps its indexes.
        $temp->add_key('stepid', XMLDB_KEY_FOREIGN, ['stepid'], 'tool_dataflows_steps', ['id']);
        $temp->add_key('dependson', XMLDB_KEY_FOREIGN, ['dependson'], 'tool_dataflows_steps', ['id']);
        $DB->get_manager()->create_table($temp);
        $this->insert_dependency_rows(self::TEMPTABLE, $rows);
    }

    /**
     * An upgrade that stopped during the copy starts the copy again from the old table.
     */
    public function test_add_step_depends_id_resumes_after_partial_copy(): void {
        $rows = $this->dependency_rows();
        $this->make_old_dependency_table($rows);
        $this->make_new_dependency_table([$rows[0]]);

        xmldb_tool_dataflows_add_step_depends_id();

        $this->assert_current_table($rows);
    }

    /**
     * An upgrade that stopped after dropping the old table renames the new one into place.
     */
    public function test_add_step_depends_id_resumes_after_drop(): void {
        global $DB;
        $rows = $this->dependency_rows();
        $this->make_new_dependency_table($rows);
        $DB->get_manager()->drop_table(new \xmldb_table(self::TABLE));

        xmldb_tool_dataflows_add_step_depends_id();

        $this->assert_current_table($rows);
    }
}
