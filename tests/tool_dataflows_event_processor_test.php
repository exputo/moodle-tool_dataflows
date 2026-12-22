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

use tool_dataflows\local\event_processor;
use Symfony\Component\Yaml\Yaml;
use tool_dataflows\local\execution\engine;
use tool_dataflows\task\process_dataflow_ad_hoc;
use tool_dataflows\task\process_dataflows;
use tool_dataflows\local\execution\flow_callback_step;
use tool_dataflows\local\execution\test_step;

defined('MOODLE_INTERNAL') || die();

// Include lib.php functions that aren't included automatically for Moodle 37- and below.
require_once(dirname(__FILE__) . '/../lib.php');
require_once(__DIR__ . '/local/execution/test_step.php');
require_once(__DIR__ . '/local/execution/flow_callback_step.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\event_processor::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\execution\engine::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\trigger_event::class)]
/**
 * Unit tests for event processor class.
 *
 * @package   tool_dataflows
 * @author    Matthew Hilton <matthewhilton@catalyst-au.net>
 * @copyright 2022, Catalyst IT
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\event_processor
 * @covers \tool_dataflows\local\execution\engine
 * @covers \tool_dataflows\local\step\trigger_event
 */
final class tool_dataflows_event_processor_test extends \advanced_testcase {
    /**
     * Test workflow.
     * @var \tool_dataflows\dataflow
     */
    protected $dataflow;

    /**
     * Test writer.
     * @var \tool_dataflows\step
     */
    protected $writer;

    /**
     * Test reader.
     * @var \tool_dataflows\step
     */
    protected $reader;

    /**
     * Test course.
     *
     * @var \stdClass
     */
    protected $course;

    /**
     * Test output path.
     * @var string|false
     */
    protected $outputpath;

    /**
     * Set up before each test
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // The observer is non-internal, so it only sees events once their transaction commits.
        $this->preventResetByRollback();
        set_config('enabled', 1, 'tool_dataflows');

        $this->course = $this->getDataGenerator()->create_course();
    }

    /**
     * Tests adding and consuming an event.
     */
    public function test_add_and_consume_event(): void {
        global $DB;
        event_processor::add_triggered_event(1, 1, 'data');
        $events = $DB->get_records(event_processor::TABLE);
        $this->assertcount(1, $events);

        event_processor::consume_event(current($events)->id);
        $events = $DB->get_records(event_processor::TABLE);
        $this->assertcount(0, $events);
    }

    /**
     * Tests event getter functions
     */
    public function test_getting_events(): void {
        $first = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);
        $second = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);
        $disabled = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);
        $disabled->set('enabled', false);
        $disabled->save();

        event_processor::add_triggered_event($first->id, 1, 'data');
        event_processor::add_triggered_event($first->id, 1, 'data');
        event_processor::add_triggered_event($second->id, 1, 'data');
        event_processor::add_triggered_event($disabled->id, 1, 'data');

        // Only 2 enabled dataflows are queued: events for a disabled one wait until it is enabled.
        $uniquedataflows = event_processor::get_flows_awaiting_run();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($uniquedataflows, 'dataflowid'));

        // But getting the events for each specifically should return all the events.
        $firstdataflowevents = event_processor::get_events_for_dataflow($first->id);
        $this->assertCount(2, $firstdataflowevents);

        $seconddataflowevents = event_processor::get_events_for_dataflow($second->id);
        $this->assertCount(1, $seconddataflowevents);
        $this->assertCount(1, event_processor::get_events_for_dataflow($disabled->id));

        $disabled->set('enabled', true);
        $disabled->save();
        $this->assertCount(3, event_processor::get_flows_awaiting_run());

        $nodataflowevents = event_processor::get_events_for_dataflow(99);
        $this->assertCount(0, $nodataflowevents);
    }

    /**
     * Events are ignored while automatic runs are disabled in the plugin settings.
     */
    public function test_process_event_when_plugin_disabled(): void {
        set_config('enabled', 0, 'tool_dataflows');
        $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);

        $this->trigger_event();

        $this->assertEmpty(event_processor::get_flows_awaiting_run());
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(\tool_dataflows\task\process_dataflow_ad_hoc::class));
    }

    /**
     * Tests event observer function
     * with the adhoc queued execution policy
     */
    public function test_process_event_adhocqueued(): void {
        set_config('permitted_dirs', '/tmp', 'tool_dataflows');

        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);

        // Trigger two events.
        $event1 = $this->trigger_event();
        $event2 = $this->trigger_event();

        // The dataflow should have recorded the events for this dataflow and marked it waiting to run.
        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(1, $awaitingrun);
        $this->assertContains((string) $dataflow->id, array_column($awaitingrun, 'dataflowid'));

        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(2, $eventsrecorded);

        ob_start();
        $engine = new engine($dataflow);
        $engine->execute();
        ob_get_clean();

        $stepoutput = json_decode(file_get_contents($this->outputpath));
        $this->assertCount(2, $stepoutput);
        $this->assertEquals((object) $event1->get_data(), $stepoutput[0]->eventdata);
        $this->assertEquals((object) $event2->get_data(), $stepoutput[1]->eventdata);

        // Ensure the events were consumed and the dataflow is no longer waiting to be run.
        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(0, $awaitingrun);
        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(0, $eventsrecorded);
    }

    /**
     * Tests event observer function
     * with the adhoc execution policy.
     */
    public function test_process_event_adhoc(): void {
        set_config('permitted_dirs', '/tmp', 'tool_dataflows');

        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOC);

        // Trigger an event.
        $event = $this->trigger_event();

        // The dataflow should have recorded an event for this dataflow and marked it waiting to run.
        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(1, $awaitingrun);
        $this->assertContains((string) $dataflow->id, array_column($awaitingrun, 'dataflowid'));

        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(1, $eventsrecorded);

        // This should have made an adhoc task to execute this dataflow.
        $tasks = \core\task\manager::get_adhoc_tasks('\tool_dataflows\task\process_dataflow_ad_hoc');
        $this->assertCount(1, $tasks);

        // Executing the task should run the dataflow and consume the event.
        $task = array_pop($tasks);
        ob_start();
        $task->execute();
        ob_get_clean();

        // Check that it executed correctly.
        $stepoutput = json_decode(file_get_contents($this->outputpath));
        $this->assertCount(1, $stepoutput);
        $this->assertEquals((object) $event->get_data(), $stepoutput[0]->eventdata);

        // Dataflow should no longer be waiting to be run and event should have been consumed.
        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(0, $awaitingrun);
        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(0, $eventsrecorded);
    }

    /**
     * A burst of events queues one ad hoc task, and a run reads a bounded batch, oldest first.
     */
    public function test_event_burst_is_bounded(): void {
        set_config('permitted_dirs', '/tmp', 'tool_dataflows');
        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOC, true);
        $events = [];
        for ($i = 0; $i < 3; $i++) {
            $events[] = $this->trigger_event();
        }
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(process_dataflow_ad_hoc::class));
        $this->assertCount(3, event_processor::get_events_for_dataflow($dataflow->id));

        \tool_dataflows\local\step\trigger_event::$eventsperrun = 2;
        try {
            ob_start();
            $engine = new engine($dataflow);
            $engine->execute();
            ob_get_clean();
        } finally {
            \tool_dataflows\local\step\trigger_event::$eventsperrun = 1000;
        }
        $this->assertEquals(engine::STATUS_FINALISED, $engine->status);
        $stepoutput = json_decode(file_get_contents($this->outputpath));
        $this->assertCount(2, $stepoutput);
        $this->assertEquals((object) $events[0]->get_data(), $stepoutput[0]->eventdata);
        $left = array_values(event_processor::get_events_for_dataflow($dataflow->id));
        $this->assertCount(1, $left);
        $this->assertEquals((object) $events[2]->get_data(), json_decode($left[0]->eventdata));
    }

    /**
     * "Run immediately" does not run a dataflow with a step outside the database (here a file
     * writer) inside the request; the event is queued and an ad hoc task runs it.
     */
    public function test_process_event_immediate_is_queued(): void {
        set_config('permitted_dirs', '/tmp', 'tool_dataflows');
        $dataflow = $this->create_dataflow(event_processor::EXECUTE_IMMEDIATELY);

        $this->trigger_event();

        // Nothing ran in this request.
        $this->assertSame('', file_get_contents($this->outputpath));
        $expectedtasks = $dataflow->is_concurrency_enabled() ? 1 : 0;
        $this->assertCount($expectedtasks, \core\task\manager::get_adhoc_tasks(process_dataflow_ad_hoc::class));
        $this->assertCount(1, event_processor::get_events_for_dataflow($dataflow->id));
    }

    /**
     * Triggers are cached, and the cache follows changes to the dataflow.
     */
    public function test_trigger_map_follows_dataflow_changes(): void {
        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);
        $map = event_processor::get_trigger_map();
        $this->assertCount(1, $map['\core\event\course_viewed']);
        $this->assertSame((int) $dataflow->id, $map['\core\event\course_viewed'][0]['dataflowid']);

        $dataflow->set('enabled', false);
        $dataflow->save();
        $this->assertArrayNotHasKey('\core\event\course_viewed', event_processor::get_trigger_map());

        $this->trigger_event();
        $this->assertEmpty(event_processor::get_flows_awaiting_run());
    }

    /**
     * A dataflow does not queue itself from events fired while it is running.
     */
    public function test_process_event_ignores_running_dataflow(): void {
        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);

        $executing = new \ReflectionProperty(\tool_dataflows\local\execution\engine::class, 'executing');
        $executing->setAccessible(true);
        $executing->setValue(null, [$dataflow->id => 1]);
        try {
            $this->trigger_event();
        } finally {
            $executing->setValue(null, []);
        }
        $this->assertEmpty(event_processor::get_flows_awaiting_run());

        $this->trigger_event();
        $this->assertCount(1, event_processor::get_flows_awaiting_run());
    }

    /**
     * Tests running the event when it is a dry run.
     * In a dry run, events are not consumed.
     */
    public function test_process_event_immediate_dryrun(): void {
        set_config('permitted_dirs', '/tmp', 'tool_dataflows');

        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);
        $this->trigger_event();

        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(1, $awaitingrun);
        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(1, $eventsrecorded);

        // Trigger the dataflow as a dry run.
        ob_start();
        $engine = new engine($dataflow, true);
        $engine->execute();
        ob_get_clean();

        // Events should not have been consumed, since it was a dry run.
        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(1, $awaitingrun);
        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(1, $eventsrecorded);
    }

    /**
     * When a run fails part way, the events it never started go back on the queue.
     * The event being processed when it failed does not, so it cannot fail forever.
     */
    public function test_failed_run_requeues_unstarted_events(): void {
        set_config('permitted_dirs', '/tmp', 'tool_dataflows');

        $seen = 0;
        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED, true, function () use (&$seen) {
            $seen++;
            if ($seen === 2) {
                throw new \moodle_exception('invalidparameter', 'debug');
            }
        });

        $events = [];
        for ($i = 0; $i < 4; $i++) {
            $events[] = $this->trigger_event();
        }
        $queued = array_values(event_processor::get_events_for_dataflow($dataflow->id));
        $this->assertCount(4, $queued);

        ob_start();
        $engine = new engine($dataflow);
        try {
            $engine->execute();
            $this->fail('The run should have failed');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidparameter', $e->errorcode);
        } finally {
            ob_get_clean();
        }
        $this->assertEquals(engine::STATUS_ABORTED, $engine->status);
        $this->assertSame(2, $seen);

        // Events 3 and 4 were never started, so they are queued again, unchanged and in order.
        $requeued = array_values(event_processor::get_events_for_dataflow($dataflow->id));
        $this->assertCount(2, $requeued);
        foreach ([2, 3] as $n => $index) {
            $this->assertSame($queued[$index]->eventdata, $requeued[$n]->eventdata);
            $this->assertEquals($queued[$index]->stepid, $requeued[$n]->stepid);
            $this->assertEquals((object) $events[$index]->get_data(), json_decode($requeued[$n]->eventdata));
        }

        // The next run picks them up.
        ob_start();
        $engine = new engine($dataflow);
        $engine->execute();
        ob_get_clean();
        $this->assertEquals(engine::STATUS_FINALISED, $engine->status);
        $this->assertSame(4, $seen);
        $this->assertCount(0, event_processor::get_events_for_dataflow($dataflow->id));
    }

    /**
     * Tests event observer function where the event reader is disabled.
     * When it is disabled, it should NOT capture events.
     */
    public function test_process_event_disabled(): void {
        set_config('permitted_dirs', '/tmp', 'tool_dataflows');

        // Create a dataflow and disable it.
        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);
        $dataflow->enabled = false;
        $dataflow->save();

        // Trigger an event - this should do nothing.
        $this->trigger_event();

        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(0, $awaitingrun);
        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(0, $eventsrecorded);
    }

    /**
     * Tests that events are removed when a reader step that captured them is deleted.
     */
    public function test_event_reader_deleted(): void {
        set_config('permitted_dirs', '/tmp', 'tool_dataflows');

        // Create a dataflow and record an event for it.
        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);
        $this->trigger_event();

        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(1, $awaitingrun);
        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(1, $eventsrecorded);

        // Delete the reader step.
        $readerstep = $dataflow->get_steps()->reader;
        $dataflow->remove_step($readerstep);

        // Event should be deleted and so the dataflow will no longer be awaiting run.
        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(0, $awaitingrun);
        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(0, $eventsrecorded);
    }

    /**
     * Tests that events are removed when a reader step that has captured them
     * has had its configuration changed and the trigger event changed.
     */
    public function test_event_trigger_event_changed(): void {
        set_config('permitted_dirs', '/tmp', 'tool_dataflows');

        // Create a dataflow and record an event for it.
        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOCQUEUED);
        $this->trigger_event();

        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(1, $awaitingrun);
        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(1, $eventsrecorded);

        // If the event name is not changed the events are not deleted.
        $readerstep = $dataflow->get_steps()->reader;
        $readerstep->config = Yaml::dump([
            'eventname' => '\core\event\course_viewed',
            'executionpolicy' => event_processor::EXECUTE_ADHOCQUEUED,
        ]);
        $readerstep->upsert();

        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(1, $awaitingrun);
        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(1, $eventsrecorded);

        // Change the event in the reader step, this should clear the events queued.
        $readerstep = $dataflow->get_steps()->reader;
        $readerstep->config = Yaml::dump([
            'eventname' => '\core\event\profile_viewed',
            'executionpolicy' => event_processor::EXECUTE_ADHOCQUEUED,
        ]);
        $readerstep->upsert();

        // Event should be deleted and so the dataflow will no longer be awaiting run.
        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(0, $awaitingrun);
        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(0, $eventsrecorded);
    }

    /**
     * Tests a dataflow with processing set to 'adhoc' but concurrency is disabled.
     * This should switch the processing to 'adhocqueued' since 'adhoc' is inherently parallel.
     */
    public function test_non_concurrent_adhoc_dataflow(): void {
        set_config('permitted_dirs', '/tmp', 'tool_dataflows');

        // Create a dataflow with adhoc processing, but concurrency disabled.
        $dataflow = $this->create_dataflow(event_processor::EXECUTE_ADHOC, false);
        $this->trigger_event();

        // The flow should NOT have created an adhoc task, since concurrency is disabled.
        $tasks = \core\task\manager::get_adhoc_tasks('\tool_dataflows\task\process_dataflow_ad_hoc');
        $this->assertCount(0, $tasks);

        // It should still have been queued, so the flow should still be awaiting run.
        $awaitingrun = event_processor::get_flows_awaiting_run();
        $this->assertCount(1, $awaitingrun);
        $this->assertContains((string) $dataflow->id, array_column($awaitingrun, 'dataflowid'));

        $eventsrecorded = event_processor::get_events_for_dataflow($dataflow->id);
        $this->assertCount(1, $eventsrecorded);
    }

    /**
     * Triggers a course viewed event for testing the trigger.
     *
     * @return \core\event\course_viewed
     */
    private function trigger_event(): \core\event\course_viewed {
        $event = \core\event\course_viewed::create([
            'context' => \context_course::instance($this->course->id),
        ]);
        $event->trigger();
        return $event;
    }

    /**
     * Dataflow creation helper function.
     * Creates a dataflow with an event reader and stream writer.
     *
     * @param string $policy the reader event's execution policy.
     * @param bool $concurrent if the dataflow should have concurrency enabled.
     * @param callable|null $callback if given, a step calling it for each event runs between the reader and writer.
     * @return dataflow dataflow
     */
    private function create_dataflow(string $policy, bool $concurrent = true, ?callable $callback = null) {
        // Create the dataflow.
        $dataflow = new dataflow();
        $dataflow->name = 'testflow';
        $dataflow->enabled = true;
        $dataflow->concurrencyenabled = $concurrent;
        $dataflow->save();

        $steps = [];

        $reader = new step();
        $reader->name = 'reader';
        $reader->type = 'tool_dataflows\local\step\trigger_event';
        $reader->config = Yaml::dump([
            'eventname' => '\core\event\course_viewed',
            'executionpolicy' => $policy,
        ]);

        $dataflow->add_step($reader);
        $steps[$reader->id] = $reader;

        $previous = $reader;
        if ($callback) {
            $callbackstep = new test_step();
            $callbackstep->name = 'callback';
            $callbackstep->type = flow_callback_step::class;
            $callbackstep->dodgyvars['callback'] = $callback;
            $callbackstep->depends_on([$reader]);
            $dataflow->add_step($callbackstep);
            $previous = $callbackstep;
        }

        $this->outputpath = tempnam('', 'tool_dataflows');
        $writer = new step();
        $writer->name = 'stream-writer';
        $writer->type = 'tool_dataflows\local\step\writer_stream';
        $writer->config = Yaml::dump([
            'format' => 'json',
            'streamname' => $this->outputpath,
        ]);
        $writer->depends_on([$previous]);
        $dataflow->add_step($writer);

        $this->reader = $reader;
        $this->writer = $writer;

        return $dataflow;
    }

    /**
     * Import a dataflow: event trigger, filter, update user, as exports from earlier releases have it.
     *
     * @param string $eventname
     * @param string $policy
     * @param string $filter
     * @param array $fields fields the update user step sets
     * @param array $extra one more step after the update, or []
     * @return dataflow
     */
    private function import_user_flow(
        string $eventname,
        string $policy,
        string $filter,
        array $fields,
        array $extra = []
    ): dataflow {
        $yaml = [
            'name' => 'user flow',
            'config' => ['enabled' => '1', 'concurrencyenabled' => '1'],
            'steps' => [
                'moodle_event' => [
                    'name' => 'Moodle event',
                    'type' => 'tool_dataflows\local\step\trigger_event',
                    'config' => ['eventname' => $eventname, 'executionpolicy' => $policy],
                    'vars' => ['userid' => '${{event.relateduserid}}', 'objectid' => '${{event.objectid}}'],
                ],
                'filter' => [
                    'name' => 'Filter',
                    'depends_on' => 'moodle_event',
                    'type' => 'tool_dataflows\local\step\flow_transformer_filter',
                    'config' => ['filter' => $filter],
                ],
                'update_user' => [
                    'name' => 'Update user',
                    'depends_on' => 'filter',
                    'type' => 'tool_dataflows\local\step\flow_update_user',
                    'config' => ['userid' => '${{steps.moodle_event.vars.userid}}', 'fields' => $fields],
                ],
            ],
        ];
        if ($extra) {
            $yaml['steps']['extra'] = $extra + ['depends_on' => 'update_user'];
        }
        $dataflow = new dataflow();
        $dataflow->import($yaml);
        return new dataflow($dataflow->id);
    }

    /**
     * "Run immediately" runs a database-only dataflow in the request, so it is done when the
     * request that fired the event goes on, as before 5.0.0.
     */
    public function test_immediate_runs_in_request(): void {
        $dataflow = $this->import_user_flow(
            '\core\event\user_created',
            event_processor::EXECUTE_IMMEDIATELY,
            'steps.moodle_event.vars.userid > 1',
            ['institution' => 'Not Done']
        );
        $this->assertTrue($dataflow->can_run_in_request());

        $user = $this->getDataGenerator()->create_user();

        $this->assertSame('Not Done', \core_user::get_user($user->id)->institution);
        $this->assertEmpty(event_processor::get_events_for_dataflow($dataflow->id));
        $this->assertEmpty(\core\task\manager::get_adhoc_tasks(process_dataflow_ad_hoc::class));
    }

    /**
     * A dataflow that runs immediately is done before a later event's queued dataflow runs, whatever
     * order the queued runs are processed in. When both were queued, they could run either way.
     */
    public function test_immediate_runs_before_later_events(): void {
        $created = $this->import_user_flow(
            '\core\event\user_created',
            event_processor::EXECUTE_IMMEDIATELY,
            'steps.moodle_event.vars.userid > 1',
            ['institution' => 'Not Done']
        );
        $later = $this->import_user_flow(
            '\core\event\user_password_updated',
            event_processor::EXECUTE_ADHOCQUEUED,
            'steps.moodle_event.vars.userid > 1',
            ['institution' => 'Done']
        );

        $user = $this->getDataGenerator()->create_user();
        \core\event\user_password_updated::create_from_user($user)->trigger();

        // Process every queued dataflow, the later event's first.
        ob_start();
        process_dataflows::execute_dataflow($later->id);
        process_dataflows::execute_dataflow($created->id);
        ob_end_clean();

        $this->assertSame('Done', \core_user::get_user($user->id)->institution);
    }

    /**
     * A dataflow with any step outside the database is queued even when set to run immediately.
     */
    public function test_immediate_with_email_step_is_queued(): void {
        $dataflow = $this->import_user_flow(
            '\core\event\user_created',
            event_processor::EXECUTE_IMMEDIATELY,
            'steps.moodle_event.vars.userid > 1',
            ['institution' => 'Not Done'],
            [
                'name' => 'Email',
                'type' => 'tool_dataflows\local\step\flow_email',
                'config' => ['to' => 'a@example.com', 'name' => 'A', 'subject' => 'S',
                    'message' => ['text' => 'M', 'format' => '1']],
            ]
        );
        $this->assertFalse($dataflow->can_run_in_request());

        $user = $this->getDataGenerator()->create_user();

        $this->assertSame('', \core_user::get_user($user->id)->institution);
        $this->assertCount(1, event_processor::get_events_for_dataflow($dataflow->id));
    }

    /**
     * The run waits for the event's transaction to commit, and does not happen if it rolls back.
     */
    public function test_immediate_waits_for_commit(): void {
        global $DB;
        $dataflow = $this->import_user_flow(
            '\core\event\user_created',
            event_processor::EXECUTE_IMMEDIATELY,
            'steps.moodle_event.vars.userid > 1',
            ['institution' => 'Not Done']
        );

        $transaction = $DB->start_delegated_transaction();
        $user = $this->getDataGenerator()->create_user();
        $this->assertSame('', \core_user::get_user($user->id)->institution);
        $transaction->allow_commit();
        $this->assertSame('Not Done', \core_user::get_user($user->id)->institution);

        try {
            $transaction = $DB->start_delegated_transaction();
            $this->getDataGenerator()->create_user(['username' => 'rolledback']);
            $transaction->rollback(new \moodle_exception('rollback'));
        } catch (\moodle_exception $e) {
            $this->assertSame('rollback', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('user', ['username' => 'rolledback']));
        $this->assertEmpty(event_processor::get_events_for_dataflow($dataflow->id));
        $this->assertEquals(1, $DB->count_records('tool_dataflows_runs', ['dataflowid' => $dataflow->id]));
    }

    /**
     * A run that fails in the request does not reach the user's page.
     */
    public function test_immediate_failure_stays_in_the_run(): void {
        global $DB;
        // A user id that is not a number makes the update user step abort the run.
        $dataflow = $this->import_user_flow(
            '\core\event\user_password_updated',
            event_processor::EXECUTE_IMMEDIATELY,
            'steps.moodle_event.vars.userid > 0',
            ['institution' => 'X']
        );
        foreach ((array) $dataflow->get_steps() as $step) {
            if ($step->alias === 'update_user') {
                $step->set_config_by_name('userid', 'not-a-number');
                $step->save();
            }
        }
        event_processor::invalidate_trigger_map();
        $user = $this->getDataGenerator()->create_user();

        \core\event\user_password_updated::create_from_user($user)->trigger();

        $runs = $DB->get_records('tool_dataflows_runs', ['dataflowid' => $dataflow->id]);
        $this->assertCount(1, $runs);
        $this->assertEquals(engine::STATUS_ABORTED, reset($runs)->status);
        $this->assertSame('', \core_user::get_user($user->id)->institution);
    }
}
