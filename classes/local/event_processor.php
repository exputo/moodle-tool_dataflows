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

use tool_dataflows\dataflow;
use tool_dataflows\local\execution\engine;
use tool_dataflows\local\step\trigger_event;
use tool_dataflows\step;
use tool_dataflows\task\process_dataflow_ad_hoc;

/**
 * Event processor
 *
 * @package   tool_dataflows
 * @author    Matthew Hilton <matthewhilton@catalyst-au.net>
 * @copyright 2022, Catalyst IT
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class event_processor {
    /**
     * Executes the event's linked dataflow immediately within the same thread.
     *
     * @var string
     */
    public const EXECUTE_IMMEDIATELY = 'immediately';

    /**
     * Executes the event's linked dataflow via an adhoc task.
     *
     * @var string
     */
    public const EXECUTE_ADHOC = 'adhoc';

    /**
     * Queues the event to be processed in the next cron call.
     *
     * @var string
     */
    public const EXECUTE_ADHOCQUEUED = 'adhocqueued';

    /**
     * Key in an event's "other" data that marks an event fired by a dataflow step, with the dataflow's id.
     * Such events queue no dataflow.
     *
     * @var string
     */
    public const OWN_EVENT = 'tool_dataflows_dataflowid';

    /**
     * Table for storing captured events.
     *
     * @var string
     */
    public const TABLE = 'tool_dataflows_events';

    /**
     * Records a triggered event.
     *
     * @param int $dataflowid
     * @param int $stepid
     * @param string $eventdata JSON encoded string of data from the event captured.
     */
    public static function add_triggered_event(int $dataflowid, int $stepid, string $eventdata): void {
        global $DB;

        $data = (object) [
            'dataflowid' => $dataflowid,
            'stepid' => $stepid,
            'eventdata' => $eventdata,
        ];

        // Only insert new events.
        $DB->insert_record(self::TABLE, $data);
    }

    /**
     * Consumes the event (deletes it).
     *
     * @param int $id ID of row in event queue table.
     * @return bool true if delete successful
     */
    public static function consume_event(int $id): bool {
        global $DB;
        return $DB->delete_records(self::TABLE, ['id' => $id]);
    }

    /**
     * Gets enabled dataflows that have events queued for running.
     *
     * Events queued for a disabled dataflow stay queued until it is enabled again.
     *
     * @return array of dataflow records, each containing the id of the dataflow.
     */
    public static function get_flows_awaiting_run(): array {
        global $DB;
        $sql = "SELECT DISTINCT e.dataflowid
                  FROM {" . self::TABLE . "} e
                  JOIN {tool_dataflows} d ON d.id = e.dataflowid
                 WHERE d.enabled = 1";
        return $DB->get_records_sql($sql);
    }

    /**
     * Gets the events queued for a specific dataflow, oldest first.
     *
     * @param int $dataflowid
     * @param int $limit at most this many, 0 for all
     * @return array of events for the given dataflow
     */
    public static function get_events_for_dataflow(int $dataflowid, int $limit = 0): array {
        global $DB;
        return $DB->get_records(self::TABLE, ['dataflowid' => $dataflowid], 'id ASC', '*', 0, $limit);
    }

    /**
     * Listens to Moodle events and queues the dataflows whose event triggers match.
     *
     * Called for every event on the site, after its transaction commits, so it does
     * nothing more than a cached lookup unless a trigger matches. A dataflow set to "Run
     * immediately" runs here, in the request that fired the event, when all its steps stay
     * inside Moodle's database; it is then done before the request ends, as before 5.0.0.
     * Every other dataflow is queued.
     *
     * @param \core\event\base $event
     */
    public static function process_event(\core\event\base $event) {
        if (!\tool_dataflows\helper::is_plugin_enabled()) {
            return;
        }
        $triggers = self::get_trigger_map()[$event->eventname] ?? [];
        if (!$triggers) {
            return;
        }
        // A dataflow's own changes do not start dataflows, as before 5.0.0, when the update user step fired no event.
        if (is_array($event->other) && isset($event->other[self::OWN_EVENT])) {
            return;
        }

        $eventdata = json_encode($event->get_data());
        foreach ($triggers as $trigger) {
            // A flow that fires its own trigger event while running would queue itself forever.
            if (engine::is_executing($trigger['dataflowid'])) {
                continue;
            }

            self::add_triggered_event($trigger['dataflowid'], $trigger['stepid'], $eventdata);

            if ($trigger['policy'] === self::EXECUTE_IMMEDIATELY && !empty($trigger['inrequest'])) {
                self::run_in_request($trigger['dataflowid']);
                continue;
            }

            // Queued events are picked up by the next scheduled run. "Run in parallel" also
            // starts an ad hoc task now, when the dataflow allows concurrent runs, and so does
            // "Run immediately" for a dataflow with a step that cannot run in the request.
            $parallel = in_array($trigger['policy'], [self::EXECUTE_ADHOC, self::EXECUTE_IMMEDIATELY], true);
            if ($parallel) {
                $dataflow = new dataflow($trigger['dataflowid']);
                if ($dataflow->is_concurrency_enabled()) {
                    // One waiting task is enough: a run reads every queued event (up to
                    // trigger_event::$eventsperrun), so a burst of events must not queue a task each.
                    process_dataflow_ad_hoc::queue_adhoctask($dataflow, true);
                }
            }
        }
    }

    /**
     * Run a dataflow now, in this request, for the event just queued for it.
     *
     * The observer only sees events once their transaction has committed, so a failing run
     * cannot undo what the user did. Failures are logged and never reach the user's page.
     * If the dataflow is already running and does not allow concurrent runs, the event stays
     * queued for the next scheduled run.
     *
     * @param int $dataflowid
     */
    private static function run_in_request(int $dataflowid): void {
        ob_start();
        try {
            \tool_dataflows\task\process_dataflows::execute_dataflow($dataflowid);
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Event name => the event trigger steps of enabled dataflows, cached.
     *
     * @return array[] Each trigger has dataflowid, stepid, policy, and inrequest: whether the
     *     dataflow may run in the request (see dataflow::can_run_in_request()).
     */
    public static function get_trigger_map(): array {
        $cache = \cache::make('tool_dataflows', 'eventtriggers');
        $map = $cache->get('map');
        if ($map === false) {
            $map = self::build_trigger_map();
            $cache->set('map', $map);
        }
        return $map;
    }

    /**
     * Forget the cached triggers, after a dataflow or its steps change.
     */
    public static function invalidate_trigger_map(): void {
        \cache::make('tool_dataflows', 'eventtriggers')->delete('map');
    }

    /**
     * Build the event trigger map from the database.
     *
     * @return array[]
     */
    private static function build_trigger_map(): array {
        global $DB;
        $sql = "SELECT s.*
                  FROM {tool_dataflows_steps} s
                  JOIN {tool_dataflows} d ON d.id = s.dataflowid
                 WHERE s.type = :type AND d.enabled = 1
              ORDER BY s.id";
        $map = [];
        foreach ($DB->get_records_sql($sql, ['type' => trigger_event::class]) as $record) {
            $config = (new step(0, $record))->get_redacted_config();
            if (empty($config->eventname)) {
                continue;
            }
            $policy = $config->executionpolicy ?? self::EXECUTE_ADHOCQUEUED;
            $map[$config->eventname][] = [
                'dataflowid' => (int) $record->dataflowid,
                'stepid' => (int) $record->id,
                'policy' => $policy,
                'inrequest' => $policy === self::EXECUTE_IMMEDIATELY
                    && (new dataflow((int) $record->dataflowid))->can_run_in_request(),
            ];
        }
        return $map;
    }

    /**
     * Gets a lock for the event queue.
     * This is used to ensure parallel running tasks don't access the queue at the same time.
     *
     * @param int $dataflowid
     * @return \core\lock\lock
     */
    public static function get_queue_lock(int $dataflowid) {
        $timeout = 30;
        $locktype = 'tool_dataflows_event_queue';
        $resource = 'dataflow' . $dataflowid;
        $lockfactory = \core\lock\lock_config::get_lock_factory($locktype);
        if (!$lock = $lockfactory->get_lock($resource, $timeout)) {
            // We did not get access to the resource in time, give up.
            throw new \moodle_exception('locktimeout');
        }

        return $lock;
    }
}
