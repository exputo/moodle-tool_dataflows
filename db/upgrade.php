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

/**
 * Plugin upgrade code
 *
 * @package    tool_dataflows
 * @author     Kevin Pham <kevinpham@catalyst-au.net>
 * @copyright  Catalyst IT, 2022
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use Symfony\Component\Yaml\Yaml;

/**
 * Function to upgrade tool_dataflows.
 *
 * @param int $oldversion the version we are upgrading from
 * @return bool result
 */
function xmldb_tool_dataflows_upgrade($oldversion) {
    global $DB;

    // Hooks may not have run during an upgrade, so make sure the bundled libraries can load.
    \tool_dataflows\local\vendor_loader::register();
    $dbman = $DB->get_manager();

    if ($oldversion < 2022070501) {
        // Changing type of field timestarted, timepaused, timefinished on table
        // tool_dataflows_runs to number and precision to (14, 4).
        $table = new xmldb_table('tool_dataflows_runs');

        foreach (['timestarted', 'timepaused', 'timefinished'] as $fieldname) {
            $field = new xmldb_field($fieldname, XMLDB_TYPE_NUMBER, '14, 4', null, null, null, null, null);
            $dbman->change_field_type($table, $field);
            $dbman->change_field_precision($table, $field);
        }

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2022070501, 'tool', 'dataflows');
    }

    if ($oldversion < 2022071900) {
        // Define table tool_dataflows_versions to be created.
        $table = new xmldb_table('tool_dataflows_versions');

        // Adding fields to table tool_dataflows_versions.
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('dataflowid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('confighash', XMLDB_TYPE_CHAR, '40', null, null, null, null);
        $table->add_field('configyaml', XMLDB_TYPE_TEXT, null, null, null, null, null);

        // Adding keys to table tool_dataflows_versions.
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('dataflowid', XMLDB_KEY_FOREIGN, ['dataflowid'], 'tool_dataflows', ['id']);

        // Conditionally launch create table for tool_dataflows_versions.
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Define field confighash to be added to tool_dataflows.
        $table = new xmldb_table('tool_dataflows');
        $field = new xmldb_field('confighash', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'usermodified');

        // Conditionally launch add field confighash.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2022071900, 'tool', 'dataflows');
    }

    if ($oldversion < 2022072502) {
        // Define field position to be added to tool_dataflows_step_depends.
        $table = new xmldb_table('tool_dataflows_step_depends');
        $field = new xmldb_field('position', XMLDB_TYPE_INTEGER, '4', null, null, null, null, 'dependson');

        // Conditionally launch add field position.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2022072502, 'tool', 'dataflows');
    }

    if ($oldversion < 2022080101) {
        $table = new xmldb_table('tool_dataflows');

        $field = new xmldb_field('concurrencyenabled', XMLDB_TYPE_INTEGER, '1', null, null, null, null, 'enabled');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Define table tool_dataflows_versions to be created.
        $table = new xmldb_table('tool_dataflows_lock_metadata');

        // Conditionally launch create table for tool_dataflows_lock_metadata.
        if (!$dbman->table_exists($table)) {
            // Adding fields to table tool_dataflows_lock_metadata.
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('dataflowid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('timestamp', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('processid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);

            // Adding keys to table tool_dataflows_lock_metadata.
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('dataflowid', XMLDB_KEY_FOREIGN, ['dataflowid'], 'tool_dataflows', ['id']);

            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2022080101, 'tool', 'dataflows');
    }

    if ($oldversion < 2022080801) {
        // Changing type of field config on table tool_dataflows_steps to text.
        $table = new xmldb_table('tool_dataflows_steps');
        $field = new xmldb_field('config', XMLDB_TYPE_TEXT, null, null, null, null, null, 'name');

        // Launch change of type for field config.
        $dbman->change_field_type($table, $field);

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2022080801, 'tool', 'dataflows');
    }

    if ($oldversion < 2022090600) {
        // Update flows to change instances of case step to switch.
        $records = $DB->get_records(
            'tool_dataflows_steps',
            ['type' => 'tool_dataflows\local\step\flow_logic_case'],
            '',
            'id, type'
        );
        foreach ($records as $record) {
            $record->type = 'tool_dataflows\local\step\flow_logic_switch';
            $DB->update_record('tool_dataflows_steps', $record);
        }
        upgrade_plugin_savepoint(true, 2022090600, 'tool', 'dataflows');
    }

    if ($oldversion < 2022090700) {
        // Rename field group on table tool_dataflows_logs to loggroup.
        $table = new xmldb_table('tool_dataflows_logs');
        $field = new xmldb_field('group', XMLDB_TYPE_CHAR, '50', null, null, null, null, 'level');

        // Launch rename field loggroup.
        $dbman->rename_field($table, $field, 'loggroup');

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2022090700, 'tool', 'dataflows');
    }

    if ($oldversion < 2022091200) {
        // Changing type of field config on table tool_dataflows_steps to text.
        $table = new xmldb_table('tool_dataflows');

        $field = new xmldb_field('config', XMLDB_TYPE_TEXT, null, null, null, null, null, 'concurrencyenabled');
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'vars');
        }

        $table = new xmldb_table('tool_dataflows_steps');

        // Vars is a standard field defined in all steps.
        $field = new xmldb_field('vars', XMLDB_TYPE_TEXT, null, null, null, null, null, 'config');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Transfer vars from config field to vars field.
        $records = $DB->get_records('tool_dataflows_steps', null, '', 'id, config');
        foreach ($records as $record) {
            $config = \Symfony\Component\Yaml\Yaml::parse((string) $record->config) ?: [];
            if (isset($config['outputs'])) {
                $vars = $config['outputs'];
                unset($config['outputs']);
                $record->config = \Symfony\Component\Yaml\Yaml::dump($config);
                $record->vars = \Symfony\Component\Yaml\Yaml::dump($vars);
            } else {
                $record->vars = ''; // Vars field cannot be null.
            }
            $DB->update_record('tool_dataflows_steps', $record);
        }

        // Erase confighash to force it to be recalculated.
        $records = $DB->get_records('tool_dataflows', null, '', 'id');
        foreach ($records as $record) {
            $record->confighash = '';
            $DB->update_record('tool_dataflows', $record);
        }

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2022091200, 'tool', 'dataflows');
    }

    if ($oldversion < 2022091600) {
        // Convert all existing curl connector steps to use new headers format.
        $records = $DB->get_records(
            'tool_dataflows_steps',
            ['type' => 'tool_dataflows\local\step\connector_curl'],
            '',
            'id, config'
        );
        foreach ($records as $record) {
            $config = \Symfony\Component\Yaml\Yaml::parse((string) $record->config) ?: [];
            if (!empty($config['headers'])) {
                $headers = json_decode($config['headers'], true);
                if (is_null($headers)) {
                    $headers = \Symfony\Component\Yaml\Yaml::parse($config['headers']);
                }
                $newheaders = [];
                foreach ($headers as $key => $value) {
                    $newheaders[] = "$key: $value";
                }
                $config['headers'] = implode(PHP_EOL, $newheaders);
                $record->config = \Symfony\Component\Yaml\Yaml::dump($config);
                $DB->update_record('tool_dataflows_steps', $record);
            }
        }

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2022091600, 'tool', 'dataflows');
    }

    if ($oldversion < 2022111800) {
        // Define table tool_dataflows_events to be created.
        $table = new xmldb_table('tool_dataflows_events');

        // Adding fields to table tool_dataflows_events.
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('dataflowid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('stepid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('eventdata', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);

        // Adding keys to table tool_dataflows_events.
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);

        // Conditionally launch create table for tool_dataflows_events.
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2022111800, 'tool', 'dataflows');
    }

    if ($oldversion < 2023050100) {
        // Define table tool_dataflows_events to be created.
        $table = new xmldb_table('tool_dataflows');

        // Add description field to dataflow table.
        $field = new xmldb_field('description', XMLDB_TYPE_TEXT, null, null, null, null, null, 'name');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2023050100, 'tool', 'dataflows');
    }

    if ($oldversion < 2023072100) {
        // Define field loghandlers to be added to tool_dataflows.
        $table = new xmldb_table('tool_dataflows');
        $field = new xmldb_field('loghandlers', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'vars');

        // Conditionally launch add field loghandlers.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2023072100, 'tool', 'dataflows');
    }

    // Move log files that exist across to new format. Breaking change if any
    // dataflows implement logic based on these files based on filename format.
    if ($oldversion < 2023122201) {
        $path = '*.log';
        $pattern = '/(\d+)-(\d{4})-(\d{2})-(\d{2})/m';
        $replace = '$2$3$4_$1';
        xmldb_tool_dataflows_logfile_rename_helper($path, $pattern, $replace);

        $path = '*/*.log';
        $pattern = '/(\d+)\/(\d+)(_)*.*\.log/m';
        $replace = '$1/{modifiedtime}_$2.log';
        xmldb_tool_dataflows_logfile_rename_helper($path, $pattern, $replace, true);

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2023122201, 'tool', 'dataflows');
    }

    if ($oldversion < 2024030200) {
        // Define field notifyonabort to be added to tool_dataflows.
        $table = new xmldb_table('tool_dataflows');
        $field = new xmldb_field('notifyonabort', XMLDB_TYPE_CHAR, '255', null, null, null, '', 'confighash');

        // Conditionally launch add field notifyonabort.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2024030200, 'tool', 'dataflows');
    }

    if ($oldversion < 2024030201) {
        // Define field retrycount to be added to tool_dataflows_schedule.
        $table = new xmldb_table('tool_dataflows_schedule');
        $field = new xmldb_field('retrycount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0, 'nextruntime');

        // Conditionally launch add field retrycount.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Also upgrade any cron_trigger step.
        $type = \tool_dataflows\local\step\trigger_cron::class;
        $newfields = [
            'retryinterval' => 0,
            'retrycount' => 0,
        ];
        xmldb_tool_dataflows_step_config_helper($type, $newfields);

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2024030201, 'tool', 'dataflows');
    }

    if ($oldversion < 2024101000) {
        // Define field minloglevel to be added to tool_dataflows.
        $table = new xmldb_table('tool_dataflows');
        // Length 4: Oracle stores length 2 as NUMBER(2), which cannot hold the default of 100.
        $field = new xmldb_field('minloglevel', XMLDB_TYPE_INTEGER, '4', null, null, null, '100', 'notifyonabort');

        // Conditionally launch add field minloglevel.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Dataflows savepoint reached.
        upgrade_plugin_savepoint(true, 2024101000, 'tool', 'dataflows');
    }

    if ($oldversion < 2026121101) {
        // Encrypt step secrets that were stored in plain text.
        xmldb_tool_dataflows_encrypt_step_secrets();
        upgrade_plugin_savepoint(true, 2026121101, 'tool', 'dataflows');
    }

    if ($oldversion < 2026121102) {
        // The "enabled" setting was never checked before, so flows ran even with it off. Keep
        // sites that have enabled flows running; others stay off until an admin turns it on.
        if ($DB->record_exists('tool_dataflows', ['enabled' => 1])) {
            set_config('enabled', 1, 'tool_dataflows');
        }
        upgrade_plugin_savepoint(true, 2026121102, 'tool', 'dataflows');
    }

    if ($oldversion < 2026121104) {
        // New limits on S3/SNS, web service and wait steps. Keep existing flows working.
        xmldb_tool_dataflows_keep_step_behaviour();
        upgrade_plugin_savepoint(true, 2026121104, 'tool', 'dataflows');
    }

    if ($oldversion < 2026121105) {
        // Log at INFO by default. DEBUG was the default, so flows still on it have mostly never
        // chosen it, and it logs the data the flow processes.
        // Length 2 is a TINYINT on MySQL and MariaDB, which cannot hold INFO (200) or any level
        // above it; widen the column first.
        $table = new xmldb_table('tool_dataflows');
        $field = new xmldb_field('minloglevel', XMLDB_TYPE_INTEGER, '4', null, null, null, '200', 'notifyonabort');
        $dbman->change_field_precision($table, $field);
        $dbman->change_field_default($table, $field);
        $names = $DB->get_fieldset_select('tool_dataflows', 'name', 'minloglevel = 100');
        if ($names) {
            mtrace('tool_dataflows: these dataflows now log at INFO instead of DEBUG; set DEBUG again on any that need it: '
                . implode(', ', $names));
        }
        $DB->set_field('tool_dataflows', 'minloglevel', 200, ['minloglevel' => 100]);
        upgrade_plugin_savepoint(true, 2026121105, 'tool', 'dataflows');
    }

    if ($oldversion < 2026121106) {
        // Sites upgraded from before 2022080101 got a nullable concurrencyenabled; install.xml has NOT NULL DEFAULT 0.
        $table = new xmldb_table('tool_dataflows');
        $field = new xmldb_field('concurrencyenabled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'enabled');
        $DB->set_field_select('tool_dataflows', 'concurrencyenabled', 0, 'concurrencyenabled IS NULL');
        $dbman->change_field_default($table, $field);
        $dbman->change_field_notnull($table, $field);

        // Give step dependencies a primary key (required by MySQL with sql_require_primary_key).
        xmldb_tool_dataflows_add_step_depends_id();

        // Steps are looked up by type when events fire.
        $table = new xmldb_table('tool_dataflows_steps');
        $index = new xmldb_index('type', XMLDB_INDEX_NOTUNIQUE, ['type']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Captured events are read per dataflow.
        $table = new xmldb_table('tool_dataflows_events');
        $index = new xmldb_index('dataflowid', XMLDB_INDEX_NOTUNIQUE, ['dataflowid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // The scheduler selects the dataflows that are due.
        $table = new xmldb_table('tool_dataflows_schedule');
        $index = new xmldb_index('nextruntime', XMLDB_INDEX_NOTUNIQUE, ['nextruntime']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Nothing has written to the logs table; run logs go to files.
        $table = new xmldb_table('tool_dataflows_logs');
        if ($dbman->table_exists($table)) {
            $dbman->drop_table($table);
        }

        upgrade_plugin_savepoint(true, 2026121106, 'tool', 'dataflows');
    }

    if ($oldversion < 2026121300) {
        // Curl request headers are now a secret field. Encrypting is safe to repeat.
        xmldb_tool_dataflows_encrypt_step_secrets();
        upgrade_plugin_savepoint(true, 2026121300, 'tool', 'dataflows');
    }

    if ($oldversion < 2026122200) {
        // Earlier releases kept curl headers and request bodies in plain text in saved versions
        // and run state. Redact them there as exports now do. Safe to repeat.
        xmldb_tool_dataflows_redact_old_curl_secrets();
        upgrade_plugin_savepoint(true, 2026122200, 'tool', 'dataflows');
    }

    if ($oldversion < 2026122201) {
        // The trigger web service now needs a capability and an authorised user. Keep the accounts
        // whose tokens could call it before working.
        xmldb_tool_dataflows_keep_trigger_service_callers();
        upgrade_plugin_savepoint(true, 2026122201, 'tool', 'dataflows');
    }

    if ($oldversion < 2026122202) {
        // Name the dataflows that this release runs differently, and say what to change. The same
        // list is on the status report (Dataflows to review after the upgrade to 5.0.0).
        try {
            foreach (\tool_dataflows\local\upgrade_review::find() as $item) {
                mtrace("tool_dataflows: review dataflow '{$item['dataflow']}' (id {$item['dataflowid']})"
                    . ($item['step'] !== '' ? ", step '{$item['step']}'" : '') . ': ' . $item['issue']);
            }
        } catch (\Throwable $e) {
            // Only a report: it must not stop the upgrade. The status report shows the same list.
            mtrace('tool_dataflows: could not list the dataflows to review: ' . $e->getMessage());
        }
        upgrade_plugin_savepoint(true, 2026122202, 'tool', 'dataflows');
    }

    return true;
}

/**
 * Upgrade step helper. Sets the new limit settings so existing sites and flows keep working.
 *
 * - Run history: keep it all (new installs keep 90 days), so the cleanup task does not delete
 *   years of runs the night after the upgrade.
 * - S3 and SNS steps without an access key: allow the server's own AWS credentials.
 * - Web service steps that run as a site administrator: allow that.
 * - Wait steps longer than the default maximum: raise the maximum to the longest wait.
 * - Email steps: no per-run email limit. JSON reader and curl steps: no memory limit.
 * - Update user steps that set a field no longer allowed: say so, as those flows will not run.
 *
 * Step types are matched with or without a leading backslash, as older exports wrote either.
 */
function xmldb_tool_dataflows_keep_step_behaviour() {
    global $CFG, $DB;

    if (get_config('tool_dataflows', 'run_retention_days') === false) {
        set_config('run_retention_days', 0, 'tool_dataflows');
    }

    $prefix = 'tool_dataflows\\local\\step\\';
    $awstypes = ['connector_s3', 'flow_s3', 'connector_sns_notify'];
    $emailtypes = ['connector_email', 'flow_email'];
    $memorytypes = ['reader_json', 'connector_curl', 'flow_curl'];
    $usertypes = ['connector_update_user', 'flow_update_user'];
    $othertypes = ['flow_web_service', 'connector_wait'];
    $types = array_merge($awstypes, $emailtypes, $memorytypes, $usertypes, $othertypes);
    $names = [];
    foreach ($types as $type) {
        $names[] = $prefix . $type;
        $names[] = '\\' . $prefix . $type;
    }

    [$insql, $params] = $DB->get_in_or_equal($names);
    $steps = $DB->get_recordset_select('tool_dataflows_steps', "type $insql", $params, '', 'id, dataflowid, type, config');
    $longestwait = 0;
    $refusedfields = [];
    foreach ($steps as $step) {
        $type = substr(ltrim($step->type, '\\'), strlen($prefix));
        if (in_array($type, $emailtypes, true)) {
            set_config('email_max_per_run', 0, 'tool_dataflows');
        }
        if (in_array($type, $memorytypes, true)) {
            set_config('max_memory_mb', 0, 'tool_dataflows');
        }
        try {
            $config = Yaml::parse((string) $step->config);
        } catch (\Throwable $e) {
            continue;
        }
        if (!is_array($config)) {
            continue;
        }
        if (in_array($type, $awstypes, true) && (string) ($config['key'] ?? '') === '') {
            set_config('aws_ambient_credentials', 1, 'tool_dataflows');
        }
        if ($type === 'flow_web_service' && !empty($config['user'])) {
            $userid = $DB->get_field('user', 'id', ['username' => (string) $config['user'], 'deleted' => 0,
                'mnethostid' => $CFG->mnet_localhost_id]);
            if ($userid && is_siteadmin($userid)) {
                set_config('webservice_allow_admin', 1, 'tool_dataflows');
            }
        }
        if ($type === 'connector_wait' && isset($config['timesec']) && ctype_digit((string) $config['timesec'])) {
            $longestwait = max($longestwait, (int) $config['timesec']);
        }
        if (in_array($type, $usertypes, true) && is_array($config['fields'] ?? null)) {
            $refused = \tool_dataflows\local\step\connector_update_user::get_disallowed_fields(array_keys($config['fields']));
            if ($refused) {
                $refusedfields[$step->dataflowid] = array_merge($refusedfields[$step->dataflowid] ?? [], $refused);
            }
        }
    }
    $steps->close();

    if ($longestwait > 300) {
        set_config('wait_max_seconds', $longestwait, 'tool_dataflows');
    }
    foreach ($refusedfields as $dataflowid => $fields) {
        $name = $DB->get_field('tool_dataflows', 'name', ['id' => $dataflowid]);
        mtrace("tool_dataflows: dataflow '$name' (id $dataflowid) updates user fields that are no longer allowed (" .
            implode(', ', array_unique($fields)) . '). It will not run until those fields are removed.');
    }
}

/**
 * Upgrade step helper. Keeps the accounts that could call the trigger web service able to.
 *
 * Earlier releases let any token for a service with tool_dataflows_trigger_dataflow call it. It
 * now needs tool/dataflows:triggerdataflow, and the built-in Dataflow service only takes its
 * authorised users. Each account with a token for such a service is given a role holding the
 * capability, at system level, and is made an authorised user of the built-in service when its
 * token is for that one. The role, "Dataflow web service callers", can be reviewed afterwards.
 */
function xmldb_tool_dataflows_keep_trigger_service_callers() {
    global $DB;

    $sql = "SELECT DISTINCT t.userid, t.externalserviceid
              FROM {external_tokens} t
              JOIN {external_services_functions} f ON f.externalserviceid = t.externalserviceid
              JOIN {user} u ON u.id = t.userid AND u.deleted = 0
             WHERE f.functionname = :functionname";
    $callers = $DB->get_recordset_sql($sql, ['functionname' => 'tool_dataflows_trigger_dataflow']);
    if (!$callers->valid()) {
        $callers->close();
        return;
    }

    // The capability is new in this release, and capabilities are only installed after the upgrade steps.
    update_capabilities('tool_dataflows');
    $context = \context_system::instance();
    $shortname = 'tool_dataflows_trigger';
    $roleid = $DB->get_field('role', 'id', ['shortname' => $shortname]);
    if (!$roleid) {
        $roleid = create_role(
            'Dataflow web service callers',
            $shortname,
            'Given by the upgrade to tool_dataflows 5.0.0 to the accounts whose web service tokens could start ' .
                'dataflows before, so they still can. Remove it from accounts that should not.',
            ''
        );
        set_role_contextlevels($roleid, [CONTEXT_SYSTEM]);
    }
    assign_capability('tool/dataflows:triggerdataflow', CAP_ALLOW, $roleid, $context->id);

    $builtin = $DB->get_field('external_services', 'id', ['shortname' => 'dataflow_service']);
    $names = [];
    foreach ($callers as $caller) {
        role_assign($roleid, $caller->userid, $context->id);
        $authorised = ['externalserviceid' => $caller->externalserviceid, 'userid' => $caller->userid];
        if ($caller->externalserviceid == $builtin && !$DB->record_exists('external_services_users', $authorised)) {
            $DB->insert_record('external_services_users', (object) ($authorised + ['timecreated' => time()]));
        }
        $names[$caller->userid] = $caller->userid;
    }
    $callers->close();
    mtrace('tool_dataflows: the trigger web service now needs the capability tool/dataflows:triggerdataflow. ' .
        'The role "Dataflow web service callers" with it was given to the accounts with tokens for it (user ids ' .
        implode(', ', $names) . ').');
}

/**
 * Upgrade step helper. Redacts curl credentials that earlier releases stored in plain text.
 *
 * Saved versions of a dataflow hold its export, and run state holds the variables, including each
 * curl step's headers and the curl command it logged (headers and request body). Only dataflows
 * with a curl step are read. Headers are redacted as exports now redact them; the logged command
 * keeps plain headers and the size of the body.
 */
function xmldb_tool_dataflows_redact_old_curl_secrets() {
    global $DB;

    $curltypes = [\tool_dataflows\local\step\connector_curl::class, \tool_dataflows\local\step\flow_curl::class];
    $types = array_merge($curltypes, array_map(fn($t) => '\\' . $t, $curltypes));
    [$insql, $params] = $DB->get_in_or_equal($types);
    $dataflowids = $DB->get_fieldset_sql("SELECT DISTINCT dataflowid FROM {tool_dataflows_steps} WHERE type $insql", $params);
    if (!$dataflowids) {
        return;
    }
    $dump = function ($data) {
        return Yaml::dump(
            $data,
            \tool_dataflows\helper::YAML_DUMP_INLINE_LEVEL,
            \tool_dataflows\helper::YAML_DUMP_INDENT_LEVEL,
            Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_OBJECT_AS_MAP
        );
    };
    foreach ($dataflowids as $dataflowid) {
        $versions = $DB->get_recordset('tool_dataflows_versions', ['dataflowid' => $dataflowid], '', 'id, configyaml');
        foreach ($versions as $version) {
            $data = xmldb_tool_dataflows_parse_quietly($version->configyaml);
            if (!is_array($data) || empty($data['steps']) || !is_array($data['steps'])) {
                continue;
            }
            $changed = false;
            foreach ($data['steps'] as &$step) {
                $type = ltrim((string) ($step['type'] ?? ''), '\\');
                $headers = $step['config']['headers'] ?? null;
                if (in_array($type, $curltypes, true) && is_string($headers)) {
                    $redacted = \tool_dataflows\local\step\connector_curl::redact_header_text($step['config']['headers']);
                    $changed = $changed || $redacted !== $step['config']['headers'];
                    $step['config']['headers'] = $redacted;
                }
            }
            unset($step);
            if ($changed) {
                $DB->set_field('tool_dataflows_versions', 'configyaml', $dump($data), ['id' => $version->id]);
            }
        }
        $versions->close();

        $fields = 'id, startstate, currentstate, endstate';
        $runs = $DB->get_recordset('tool_dataflows_runs', ['dataflowid' => $dataflowid], '', $fields);
        foreach ($runs as $run) {
            $update = [];
            foreach (['startstate', 'currentstate', 'endstate'] as $field) {
                $state = xmldb_tool_dataflows_parse_quietly($run->$field);
                if (!is_array($state) || empty($state['steps']) || !is_array($state['steps'])) {
                    continue;
                }
                $changed = false;
                foreach ($state['steps'] as &$step) {
                    if (!is_array($step)) {
                        continue;
                    }
                    if (isset($step['config']['headers']) && is_string($step['config']['headers'])) {
                        $redacted = \tool_dataflows\local\step\connector_curl::redact_header_text($step['config']['headers']);
                        $changed = $changed || $redacted !== $step['config']['headers'];
                        $step['config']['headers'] = $redacted;
                    }
                    // The logged command is a step variable; older states had it on the step itself.
                    if (isset($step['dbgcommand']) && is_string($step['dbgcommand'])) {
                        $redacted = xmldb_tool_dataflows_redact_curl_command($step['dbgcommand']);
                        $changed = $changed || $redacted !== $step['dbgcommand'];
                        $step['dbgcommand'] = $redacted;
                    }
                    if (isset($step['vars']['dbgcommand']) && is_string($step['vars']['dbgcommand'])) {
                        $redacted = xmldb_tool_dataflows_redact_curl_command($step['vars']['dbgcommand']);
                        $changed = $changed || $redacted !== $step['vars']['dbgcommand'];
                        $step['vars']['dbgcommand'] = $redacted;
                    }
                }
                unset($step);
                if ($changed) {
                    $update[$field] = $dump($state);
                }
            }
            if ($update) {
                $DB->update_record('tool_dataflows_runs', (object) (['id' => $run->id] + $update));
            }
        }
        $runs->close();
    }
}

/**
 * Parse stored YAML, or null if it does not parse.
 *
 * @param string|null $yaml
 * @return mixed
 */
function xmldb_tool_dataflows_parse_quietly($yaml) {
    if (!is_string($yaml) || $yaml === '') {
        return null;
    }
    try {
        return Yaml::parse($yaml);
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * A logged curl command with credential header values and the request body taken out.
 *
 * @param string $command as earlier releases logged it: arguments in single quotes, ' escaped as '\''
 * @return string
 */
function xmldb_tool_dataflows_redact_curl_command(string $command): string {
    $quoted = "'((?:[^']|'\\\\'')*)'";
    $command = preg_replace_callback("/ -H $quoted/", function ($m) {
        $header = str_replace("'\\''", "'", $m[1]);
        $pair = explode(':', $header, 2);
        if (isset($pair[1]) && trim($pair[1]) !== '' && !\tool_dataflows\local\step\connector_curl::is_plain_header($pair[0])) {
            $header = $pair[0] . ':' . \tool_dataflows\local\service\secret_service::REDACTED_PLACEHOLDER;
        }
        return ' -H ' . \tool_dataflows\helper::bash_escape($header);
    }, $command);
    return preg_replace_callback("/ --data-raw $quoted/", function ($m) {
        $body = str_replace("'\\''", "'", $m[1]);
        if (preg_match('/^<\d+ bytes>$/', $body)) {
            return $m[0];
        }
        return ' --data-raw ' . \tool_dataflows\helper::bash_escape('<' . strlen($body) . ' bytes>');
    }, $command);
}

/**
 * Upgrade step helper. Encrypts plain-text secret values in every step's configuration.
 */
function xmldb_tool_dataflows_encrypt_step_secrets() {
    global $DB;

    $secretservice = new \tool_dataflows\local\service\secret_service();
    $steps = $DB->get_recordset('tool_dataflows_steps', null, '', 'id, type, config');
    foreach ($steps as $step) {
        $valid = !empty($step->config) && class_exists($step->type)
            && is_subclass_of($step->type, \tool_dataflows\local\step\base_step::class);
        if (!$valid) {
            continue;
        }
        try {
            $config = Yaml::parse($step->config, Yaml::PARSE_OBJECT_FOR_MAP);
        } catch (\Throwable $e) {
            // One broken step must not stop the upgrade. It cannot be used until its config is fixed,
            // and its secrets are encrypted when it is next saved.
            mtrace("tool_dataflows: step {$step->id} has invalid configuration, so its secrets were not encrypted.");
            continue;
        }
        if (!is_object($config)) {
            continue;
        }
        $changed = false;
        foreach ((new $step->type())->get_secret_fields() as $field) {
            $value = $config->$field ?? null;
            if (is_string($value) && $value !== '' && !$secretservice->is_encrypted($value)) {
                $config->$field = $secretservice->encrypt($config->$field);
                $changed = true;
            }
        }
        if ($changed) {
            $DB->set_field('tool_dataflows_steps', 'config', Yaml::dump(
                (array) $config,
                \tool_dataflows\helper::YAML_DUMP_INLINE_LEVEL,
                \tool_dataflows\helper::YAML_DUMP_INDENT_LEVEL,
                Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_OBJECT_AS_MAP
            ), ['id' => $step->id]);
        }
    }
    $steps->close();
}

/**
 * Log file helper function
 *
 * @param string $path
 * @param string $pattern
 * @param string $replace
 * @param bool $modifiedtimeprefix whether or not to add a datetime prefix to the new log file
 * @return bool result
 */
function xmldb_tool_dataflows_logfile_rename_helper(string $path, string $pattern, string $replace, $modifiedtimeprefix = false) {
    global $CFG;

    $plugindatadir = $CFG->dataroot . DIRECTORY_SEPARATOR . 'tool_dataflows';
    $files = glob($plugindatadir . DIRECTORY_SEPARATOR . $path);
    foreach ($files as $file) {
        $strreplace = $replace;
        if ($modifiedtimeprefix) {
            $newprefix = date('Ymd_His000', filemtime($file));
            $strreplace = str_replace('{modifiedtime}', $newprefix, $replace);
        }
        $newlocation = preg_replace($pattern, $strreplace, $file);
        if ($newlocation) {
            rename($file, $newlocation);
        }
    }
}

/**
 * Upgrade step helper function. Appends fields into existing configuration.
 *
 * @param string $type the classname of the step to upgrade.
 * @param array $newfields new fields to append into the configuration array. String => primitive scalar.
 */
function xmldb_tool_dataflows_step_config_helper(string $type, array $newfields) {
    global $DB;

    $steps = $DB->get_records('tool_dataflows_steps', ['type' => $type]);
    $transaction = $DB->start_delegated_transaction();
    foreach ($steps as $step) {
        $config = Yaml::parse((string) $step->config);
        $updatedconf = array_merge(is_array($config) ? $config : [], $newfields);
        $step->config = Yaml::dump($updatedconf);
        $DB->update_record('tool_dataflows_steps', $step);
    }
    $transaction->allow_commit();
}

/**
 * Upgrade step helper. Rebuilds tool_dataflows_step_depends with an id primary key.
 *
 * A sequence field cannot be added to an existing table, and on PostgreSQL a table without an id
 * cannot be renamed (the rename also renames the id sequence). So the new table is built under a
 * temporary name, the rows are copied across in one statement, the old table is dropped, and the
 * new one is renamed into place. A run that stopped part way is picked up where it stopped.
 */
function xmldb_tool_dataflows_add_step_depends_id(): void {
    global $DB;
    $dbman = $DB->get_manager();

    $name = 'tool_dataflows_step_depends';
    $tempname = 'tool_dataflows_stepdeps_new';
    $table = new xmldb_table($name);
    $temptable = new xmldb_table($tempname);

    if (!$dbman->table_exists($table) && $dbman->table_exists($temptable)) {
        // Stopped after the old table was dropped: the new one holds every row.
        $dbman->rename_table($temptable, $name);
        return;
    }
    if ($dbman->field_exists($table, 'id')) {
        return;
    }
    if ($dbman->table_exists($temptable)) {
        // Stopped during the copy: the old table is intact, so build the new one again.
        $dbman->drop_table($temptable);
    }

    $temptable->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $temptable->add_field('stepid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $temptable->add_field('dependson', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $temptable->add_field('position', XMLDB_TYPE_INTEGER, '4', null, null, null, null);
    $temptable->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $temptable->add_key('stepid_dependson', XMLDB_KEY_UNIQUE, ['stepid', 'dependson']);
    $temptable->add_key('stepid', XMLDB_KEY_FOREIGN, ['stepid'], 'tool_dataflows_steps', ['id']);
    $temptable->add_key('dependson', XMLDB_KEY_FOREIGN, ['dependson'], 'tool_dataflows_steps', ['id']);
    $dbman->create_table($temptable);

    $DB->execute("INSERT INTO {" . $tempname . "} (stepid, dependson, position)
                  SELECT stepid, dependson, position
                    FROM {" . $name . "}
                ORDER BY stepid, dependson");

    $dbman->drop_table($table);
    $dbman->rename_table($temptable, $name);
}
