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
 * Status check: dataflows that 5.0.0 runs differently, until they are changed.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upgrade_review extends check {
    /**
     * Get the short check name
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('check:upgrade_review', 'tool_dataflows');
    }

    /**
     * Getter for a link to page with more information.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        $url = new \moodle_url('/admin/tool/dataflows/index.php');
        return new \action_link($url, get_string('pluginname', 'tool_dataflows'));
    }

    /**
     * Getter for the status of the check.
     *
     * @return result
     */
    public function get_result(): result {
        $items = \tool_dataflows\local\upgrade_review::find();
        if (!$items) {
            return new result(result::OK, get_string('check:upgrade_review_ok', 'tool_dataflows'));
        }
        $enabled = array_filter($items, fn($item) => $item['enabled']);
        $rows = '';
        foreach ($items as $item) {
            $link = \html_writer::link(
                new \moodle_url('/admin/tool/dataflows/view.php', ['id' => $item['dataflowid']]),
                format_string($item['dataflow'])
            );
            $where = $item['step'] === '' ? $link : $link . ' / ' . s($item['step']);
            if (!$item['enabled']) {
                $where .= ' (' . get_string('disabled', 'admin') . ')';
            }
            $rows .= \html_writer::tag('li', $where . ': ' . s($item['issue']));
        }
        $count = count(array_unique(array_column($items, 'dataflowid')));
        return new result(
            $enabled ? result::WARNING : result::INFO,
            get_string('check:upgrade_review_found', 'tool_dataflows', $count),
            \html_writer::tag('ul', $rows)
        );
    }
}
