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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../lib/behat/behat_base.php');

use Behat\Mink\Exception\ExpectationException;

/**
 * Behat steps for tool_dataflows.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_tool_dataflows extends behat_base {
    /**
     * Every page of the plugin, for one dataflow, with the parameters it needs.
     *
     * @param string $dataflowname
     * @return moodle_url[] keyed by a label for failure messages
     */
    protected function get_dataflow_pages(string $dataflowname): array {
        global $DB;
        $dataflowid = $DB->get_field('tool_dataflows', 'id', ['name' => $dataflowname], MUST_EXIST);
        $stepid = $DB->get_field('tool_dataflows_steps', 'MIN(id)', ['dataflowid' => $dataflowid], MUST_EXIST);
        $runid = $DB->get_field('tool_dataflows_runs', 'MIN(id)', ['dataflowid' => $dataflowid], MUST_EXIST);
        $base = '/admin/tool/dataflows/';
        $sesskey = $this->get_page_sesskey();
        return [
            'index' => new moodle_url($base . 'index.php'),
            'import' => new moodle_url($base . 'import.php'),
            'view' => new moodle_url($base . 'view.php', ['id' => $dataflowid]),
            'edit' => new moodle_url($base . 'edit.php', ['id' => $dataflowid]),
            'new dataflow' => new moodle_url($base . 'edit.php'),
            'runs' => new moodle_url($base . 'runs.php', ['id' => $dataflowid]),
            'view run' => new moodle_url($base . 'view-run.php', ['id' => $runid]),
            'export' => new moodle_url($base . 'export.php', ['dataflowid' => $dataflowid]),
            'visual' => new moodle_url($base . 'visual.php', ['id' => $dataflowid]),
            'run' => new moodle_url($base . 'run.php', ['dataflowid' => $dataflowid]),
            'run confirmed' => new moodle_url(
                $base . 'run.php',
                ['dataflowid' => $dataflowid, 'confirm' => 1, 'sesskey' => $sesskey]
            ),
            'step chooser' => new moodle_url($base . 'step-chooser.php', ['id' => $dataflowid]),
            'step' => new moodle_url($base . 'step.php', ['id' => $stepid]),
            'new step' => new moodle_url(
                $base . 'step.php',
                ['dataflowid' => $dataflowid, 'type' => 'tool_dataflows\\local\\step\\reader_array']
            ),
            'remove step' => new moodle_url($base . 'remove-step.php', ['stepid' => $stepid, 'sesskey' => $sesskey]),
            'disable' => new moodle_url(
                $base . 'dataflow-action.php',
                ['id' => $dataflowid, 'action' => 'disable', 'sesskey' => $sesskey]
            ),
            'remove' => new moodle_url(
                $base . 'dataflow-action.php',
                ['id' => $dataflowid, 'action' => 'remove', 'sesskey' => $sesskey]
            ),
        ];
    }

    /**
     * Read the browser session's sesskey from the log out link, so requests reach the capability checks.
     *
     * @return string
     */
    protected function get_page_sesskey(): string {
        $this->getSession()->visit($this->locate_path('/my/'));
        $link = $this->getSession()->getPage()->find('xpath', "//a[contains(@href, 'logout.php?sesskey=')]");
        if (!$link || !preg_match('/sesskey=([a-zA-Z0-9]+)/', $link->getAttribute('href'), $matches)) {
            throw new ExpectationException('Could not find the session key on the page', $this->getSession());
        }
        return $matches[1];
    }

    /**
     * Check that every page of the plugin refuses the current user.
     *
     * The step returns to the dashboard afterwards, so the error page left behind does not fail the step.
     *
     * @Then /^every dataflows page for "(?P<dataflow_string>(?:[^"]|\\")*)" should refuse access$/
     * @param string $dataflowname
     */
    public function every_dataflows_page_should_refuse_access(string $dataflowname): void {
        global $DB;
        $denied = [
            get_string('accessdenied', 'admin'),
            preg_replace('/ \(.*\)\.$/', '', get_string('nopermissions', 'error', '')),
        ];
        $failures = [];
        foreach ($this->get_dataflow_pages($dataflowname) as $label => $url) {
            $this->getSession()->visit($url->out(false));
            $error = $this->getSession()->getPage()->find('xpath', "//div[@data-rel='fatalerror']");
            $text = $error ? $error->getText() : '';
            $refused = false;
            foreach ($denied as $message) {
                $refused = $refused || str_contains($text, $message);
            }
            if (!$refused) {
                $failures[] = "$label (" . $url->out_as_local_url(false) . '): ' .
                    ($text ?: 'no error shown');
            }
        }
        $this->getSession()->visit($this->locate_path('/my/'));

        $dataflow = $DB->get_record('tool_dataflows', ['name' => $dataflowname]);
        if (!$dataflow) {
            $failures[] = 'the dataflow was removed';
        } else if (!$DB->record_exists('tool_dataflows_steps', ['dataflowid' => $dataflow->id])) {
            $failures[] = 'the step was removed';
        }
        if ($failures) {
            throw new ExpectationException(
                "Pages that did not refuse access:\n" . implode("\n", $failures),
                $this->getSession()
            );
        }
    }

    /**
     * Visit a page of the plugin with the current session key, as the plugin's own links do.
     *
     * @When /^I open the "(?P<page_string>(?:[^"]|\\")*)" dataflows page for "(?P<dataflow_string>(?:[^"]|\\")*)"$/
     * @param string $page a key of get_dataflow_pages()
     * @param string $dataflowname
     */
    public function i_open_the_dataflows_page_for(string $page, string $dataflowname): void {
        $pages = $this->get_dataflow_pages($dataflowname);
        if (!isset($pages[$page])) {
            throw new ExpectationException("Unknown dataflows page '$page'", $this->getSession());
        }
        $this->getSession()->visit($pages[$page]->out(false));
    }

    /**
     * Check a dataflow's stored state, so a page that changed it cannot pass by showing the right message.
     *
     * @Then /^the dataflow "(?P<name_string>(?:[^"]|\\")*)" should be (?P<state_string>\w+) with (?P<n_number>\d+) steps?$/
     * @param string $dataflowname
     * @param string $state
     * @param int $count
     */
    public function the_dataflow_should_be_with_steps(string $dataflowname, string $state, int $count): void {
        global $DB;
        $dataflow = $DB->get_record('tool_dataflows', ['name' => $dataflowname]);
        if (!$dataflow) {
            throw new ExpectationException("The dataflow '$dataflowname' does not exist", $this->getSession());
        }
        if (!in_array($state, ['enabled', 'disabled'])) {
            throw new ExpectationException("Unknown dataflow state '$state'", $this->getSession());
        }
        if ((bool) $dataflow->enabled !== ($state === 'enabled')) {
            throw new ExpectationException("The dataflow '$dataflowname' is not $state", $this->getSession());
        }
        $actual = $DB->count_records('tool_dataflows_steps', ['dataflowid' => $dataflow->id]);
        if ($actual !== $count) {
            throw new ExpectationException("The dataflow '$dataflowname' has $actual steps, not $count", $this->getSession());
        }
    }
}
