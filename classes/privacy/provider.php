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

namespace tool_dataflows\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider for tool_dataflows.
 *
 * Dataflows are site configuration, so a user's request never deletes them: the user is
 * removed from the records instead. Queued events that name the user are deleted.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** Tables with userid/usermodified columns that identify the author or the user who triggered a run. */
    private const USER_FIELDS = [
        'tool_dataflows' => ['userid', 'usermodified'],
        'tool_dataflows_steps' => ['userid', 'usermodified'],
        'tool_dataflows_runs' => ['userid'],
    ];

    /**
     * Returns metadata about the data this plugin stores.
     *
     * @param collection $collection The initialised collection to add items to.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('tool_dataflows', [
            'userid' => 'privacy:metadata:dataflows:userid',
            'timecreated' => 'privacy:metadata:dataflows:timecreated',
            'usermodified' => 'privacy:metadata:dataflows:usermodified',
            'timemodified' => 'privacy:metadata:dataflows:timemodified',
            'notifyonabort' => 'privacy:metadata:dataflows:notifyonabort',
        ], 'privacy:metadata:dataflows');
        $collection->add_database_table('tool_dataflows_steps', [
            'userid' => 'privacy:metadata:steps:userid',
            'timecreated' => 'privacy:metadata:steps:timecreated',
            'usermodified' => 'privacy:metadata:steps:usermodified',
            'timemodified' => 'privacy:metadata:steps:timemodified',
        ], 'privacy:metadata:steps');
        $collection->add_database_table('tool_dataflows_runs', [
            'userid' => 'privacy:metadata:runs:userid',
            'timestarted' => 'privacy:metadata:runs:timestarted',
            'timefinished' => 'privacy:metadata:runs:timefinished',
            'startstate' => 'privacy:metadata:runs:state',
            'currentstate' => 'privacy:metadata:runs:state',
            'endstate' => 'privacy:metadata:runs:state',
        ], 'privacy:metadata:runs');
        $collection->add_database_table('tool_dataflows_events', [
            'eventdata' => 'privacy:metadata:events:eventdata',
        ], 'privacy:metadata:events');
        $collection->add_database_table('tool_dataflows_versions', [
            'configyaml' => 'privacy:metadata:versions:configyaml',
        ], 'privacy:metadata:versions');
        return $collection;
    }

    /**
     * Get the contexts that contain data for the user: the system context, if they appear at all.
     *
     * @param int $userid The user to search.
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        if (self::user_has_data($userid)) {
            $contextlist->add_system_context();
        }
        return $contextlist;
    }

    /**
     * Get the users who have data in the context.
     *
     * Includes users named in queued event data, as the actor or the related user.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        global $DB;
        if ($userlist->get_context()->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        foreach (self::USER_FIELDS as $table => $fields) {
            foreach ($fields as $field) {
                $userlist->add_from_sql($field, "SELECT {$field} FROM {{$table}} WHERE {$field} > 0", []);
            }
        }
        $userids = [];
        $events = $DB->get_recordset('tool_dataflows_events', null, '', 'id, eventdata');
        foreach ($events as $event) {
            $data = json_decode((string) $event->eventdata, true);
            foreach (['userid', 'relateduserid'] as $key) {
                if (!empty($data[$key]) && (int) $data[$key] > 0) {
                    $userids[(int) $data[$key]] = true;
                }
            }
        }
        $events->close();
        if ($userids) {
            $userlist->add_users(array_keys($userids));
        }
    }

    /**
     * Export the user's data: what they created or modified, and the runs they triggered.
     *
     * @param approved_contextlist $contextlist The approved contexts to export information for.
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist as $context) {
            if ($context->contextlevel != CONTEXT_SYSTEM) {
                continue;
            }
            $writer = writer::with_context($context);
            $base = get_string('pluginname', 'tool_dataflows');

            $dataflows = [];
            $fields = 'id, name, userid, usermodified, timecreated, timemodified';
            foreach (self::get_user_records('tool_dataflows', $userid, $fields) as $row) {
                $dataflows[] = self::authored_record($row, $userid, ['name' => $row->name]);
            }
            self::export_list($writer, $base, 'dataflows', $dataflows);

            $steps = [];
            $fields = 'id, dataflowid, name, type, userid, usermodified, timecreated, timemodified';
            foreach (self::get_user_records('tool_dataflows_steps', $userid, $fields) as $row) {
                $steps[] = self::authored_record($row, $userid, [
                    'dataflowid' => $row->dataflowid,
                    'name' => $row->name,
                    'type' => $row->type,
                ]);
            }
            self::export_list($writer, $base, 'steps', $steps);

            $runs = [];
            $fields = 'id, dataflowid, name, status, timestarted, timefinished';
            foreach ($DB->get_records('tool_dataflows_runs', ['userid' => $userid], 'id', $fields) as $row) {
                $runs[] = [
                    'dataflowid' => $row->dataflowid,
                    'name' => $row->name,
                    'status' => $row->status,
                    'timestarted' => transform::datetime((int) $row->timestarted),
                    'timefinished' => $row->timefinished ? transform::datetime((int) $row->timefinished) : null,
                ];
            }
            self::export_list($writer, $base, 'runs', $runs);

            $events = [];
            [$sql, $params] = self::events_naming_user($userid);
            foreach ($DB->get_records_select('tool_dataflows_events', $sql, $params, 'id', 'id, dataflowid, eventdata') as $row) {
                $events[] = [
                    'dataflowid' => $row->dataflowid,
                    'eventdata' => json_decode((string) $row->eventdata),
                ];
            }
            self::export_list($writer, $base, 'events', $events);
        }
    }

    /**
     * Export a list of records under its own heading, if there are any.
     *
     * @param \core_privacy\local\request\content_writer $writer
     * @param string $base The plugin's heading
     * @param string $name dataflows, steps, runs or events
     * @param array $records
     */
    private static function export_list(
        \core_privacy\local\request\content_writer $writer,
        string $base,
        string $name,
        array $records
    ): void {
        if ($records) {
            $heading = get_string('privacy:metadata:' . $name, 'tool_dataflows');
            $writer->export_data([$base, $heading], (object) [$name => $records]);
        }
    }

    /**
     * Remove every user from the plugin's data in the context. Configuration is kept.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        foreach (self::USER_FIELDS as $table => $fields) {
            foreach ($fields as $field) {
                $DB->set_field_select($table, $field, 0, "{$field} > 0");
            }
        }
        $DB->delete_records('tool_dataflows_events');
    }

    /**
     * Remove the user from the plugin's data in the approved contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        foreach ($contextlist as $context) {
            if ($context->contextlevel == CONTEXT_SYSTEM) {
                self::delete_data_by_userid((int) $contextlist->get_user()->id);
            }
        }
    }

    /**
     * Remove several users from the plugin's data in the context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        if ($userlist->get_context()->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        foreach ($userlist->get_userids() as $userid) {
            self::delete_data_by_userid((int) $userid);
        }
    }

    /**
     * Remove a user from the plugin's data: their id is cleared from dataflows, steps and runs,
     * and queued events that name them are deleted. Dataflows and steps are never deleted.
     *
     * @param int $userid
     */
    public static function delete_data_by_userid(int $userid) {
        global $DB;
        if ($userid <= 0) {
            return;
        }
        foreach (self::USER_FIELDS as $table => $fields) {
            foreach ($fields as $field) {
                $DB->set_field($table, $field, 0, [$field => $userid]);
            }
        }
        [$sql, $params] = self::events_naming_user($userid);
        $DB->delete_records_select('tool_dataflows_events', $sql, $params);
    }

    /**
     * Whether the user appears anywhere in the plugin's data.
     *
     * @param int $userid
     * @return bool
     */
    private static function user_has_data(int $userid): bool {
        global $DB;
        if ($userid <= 0) {
            return false;
        }
        foreach (self::USER_FIELDS as $table => $fields) {
            foreach ($fields as $field) {
                if ($DB->record_exists($table, [$field => $userid])) {
                    return true;
                }
            }
        }
        [$sql, $params] = self::events_naming_user($userid);
        return $DB->record_exists_select('tool_dataflows_events', $sql, $params);
    }

    /**
     * Records in the table that the user created or last modified.
     *
     * @param string $table
     * @param int $userid
     * @param string $fields
     * @return array
     */
    private static function get_user_records(string $table, int $userid, string $fields): array {
        global $DB;
        $params = ['userid' => $userid, 'usermodified' => $userid];
        return $DB->get_records_select($table, 'userid = :userid OR usermodified = :usermodified', $params, 'id', $fields);
    }

    /**
     * Describe the user's part in a record they created or modified.
     *
     * @param \stdClass $row
     * @param int $userid
     * @param array $data Identifying details of the record
     * @return array
     */
    private static function authored_record(\stdClass $row, int $userid, array $data): array {
        if ((int) $row->userid === $userid) {
            $data['timecreated'] = transform::datetime((int) $row->timecreated);
        }
        if ((int) $row->usermodified === $userid) {
            $data['timemodified'] = transform::datetime((int) $row->timemodified);
        }
        return $data;
    }

    /**
     * SQL matching queued events whose data names the user as actor or related user.
     *
     * Event data is stored as JSON from \core\event\base::get_data(), where both ids are
     * followed by further fields. Core does not cast the ids, so they are usually strings
     * ("userid":"5") and sometimes numbers ("userid":5); both are matched.
     *
     * @param int $userid
     * @return array [$sql, $params]
     */
    private static function events_naming_user(int $userid): array {
        global $DB;
        $conditions = [];
        $params = [];
        foreach (['userid', 'relateduserid'] as $key) {
            foreach (['', '"'] as $n => $quote) {
                $name = "{$key}{$n}";
                $conditions[] = $DB->sql_like('eventdata', ':' . $name);
                $params[$name] = '%"' . $key . '":' . $quote . $userid . $quote . ',%';
            }
        }
        return ['(' . implode(' OR ', $conditions) . ')', $params];
    }
}
