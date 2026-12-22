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

namespace tool_dataflows\local;

use tool_dataflows\dataflow;
use tool_dataflows\local\step\connector_curl;
use tool_dataflows\local\step\flow_curl;
use tool_dataflows\local\step\reader_sql;
use tool_dataflows\local\step\trigger_event;
use tool_dataflows\step;

/**
 * Finds the dataflows that 5.0.0 runs differently from earlier releases, and says what to change.
 *
 * Every step is validated as a run would validate it: a path outside the permitted directories,
 * a secret to enter again, a field the update user step refuses, an invalid pattern. Some
 * configurations stay valid but behave differently, and are named too. The list is printed by
 * the upgrade and shown on the status report until each dataflow is fixed.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upgrade_review {
    /**
     * The dataflows to review, and why.
     *
     * @return array[] each with dataflowid, dataflow (name), enabled, step (name or ''), and issue (text)
     */
    public static function find(): array {
        global $DB;
        $items = [];
        foreach ($DB->get_records('tool_dataflows', null, 'id', 'id, name, enabled') as $record) {
            $add = function (string $stepname, string $issue) use (&$items, $record) {
                $items[] = [
                    'dataflowid' => (int) $record->id,
                    'dataflow' => $record->name,
                    'enabled' => (bool) $record->enabled,
                    'step' => $stepname,
                    'issue' => $issue,
                ];
            };
            try {
                $dataflow = new dataflow($record->id);
                $steps = (array) $dataflow->get_steps();
            } catch (\Throwable $e) {
                $add('', $e->getMessage());
                continue;
            }

            $immediate = false;
            foreach ($steps as $step) {
                try {
                    $errors = $step->validate_step();
                } catch (\Throwable $e) {
                    $errors = [$e->getMessage()];
                }
                if ($errors !== true) {
                    foreach (array_unique(array_map('strval', $errors)) as $error) {
                        $add($step->name, $error);
                    }
                }
                foreach (self::behaviour_changes($step) as $issue) {
                    $add($step->name, $issue);
                }
                if ($step->get_steptype() instanceof trigger_event) {
                    $policy = $step->get_redacted_config()->executionpolicy ?? '';
                    $immediate = $immediate || $policy === event_processor::EXECUTE_IMMEDIATELY;
                }
            }
            if ($immediate && !$dataflow->can_run_in_request()) {
                $add('', get_string('upgrade_review:immediate_queued', 'tool_dataflows'));
            }
        }
        return $items;
    }

    /**
     * Configurations that are still valid but do something different from earlier releases.
     *
     * @param step $step
     * @return string[]
     */
    private static function behaviour_changes(step $step): array {
        $steptype = $step->get_steptype();
        $config = $step->get_redacted_config();
        $issues = [];

        // A curl destination starting with / went into the run's own folder; now it is an absolute path.
        if ($steptype instanceof connector_curl || $steptype instanceof flow_curl) {
            $destination = (string) ($config->destination ?? '');
            if (strpos($destination, '/') === 0 && strpos($destination, '${{') === false) {
                $issues[] = get_string('upgrade_review:curl_destination', 'tool_dataflows', $destination);
            }
        }

        // Optional SQL fragments pasted their value into the SQL; it is now bound as a value, so it
        // can no longer be a column name, a list or a LIMIT.
        if ($steptype instanceof reader_sql) {
            foreach (self::sql_fragment_values_used_as_sql((string) ($config->sql ?? '')) as $expression) {
                $issues[] = get_string('upgrade_review:sql_fragment', 'tool_dataflows', $expression);
            }
        }
        return $issues;
    }

    /**
     * Expressions in optional [[ ]] SQL fragments that are not compared with a column.
     *
     * Before 5.0.0 their value was pasted into the SQL. A value compared with a column (= ${{ x }},
     * LIKE '%${{ x }}') is now bound and works as before; anything else (ORDER BY ${{ x }},
     * IN (${{ x }}), LIMIT ${{ x }}) now gets the value as a quoted string.
     *
     * @param string $sql
     * @return string[] the expressions
     */
    public static function sql_fragment_values_used_as_sql(string $sql): array {
        $found = [];
        preg_match_all('/\[\[(.*)\]\]/msU', $sql, $fragments);
        foreach ($fragments[1] as $fragment) {
            preg_match_all('/\${{.*}}/mU', $fragment, $expressions, PREG_OFFSET_CAPTURE);
            foreach ($expressions[0] as [$expression, $offset]) {
                $before = rtrim(substr($fragment, 0, $offset));
                // Inside a quoted string: take the text before the opening quote.
                if (substr_count($before, "'") % 2 === 1) {
                    $before = rtrim(substr($before, 0, strrpos($before, "'")));
                }
                if (!preg_match('/(=|<|>|\bLIKE|\bILIKE|\bAND|\bBETWEEN|\bIS)$/i', $before)) {
                    $found[] = $expression;
                }
            }
        }
        return $found;
    }
}
