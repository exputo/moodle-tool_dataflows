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

namespace tool_dataflows\local\step;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/user/profile/lib.php');

/**
 * Update user using core api
 *
 * @package   tool_dataflows
 * @author    Kevin Pham <kevinpham@catalyst-au.net>
 * @copyright Catalyst IT, 2023
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait update_user_trait {
    /**
     * Returns whether or not the step configured, has a side effect.
     *
     * @return     bool whether or not this step has a side effect
     * @link https://en.wikipedia.org/wiki/Side_effect_(computer_science)
     */
    public function has_side_effect(): bool {
        return true;
    }

    /**
     * Return the definition of the fields available in this form.
     *
     * @return array
     */
    public static function form_define_fields(): array {
        return [
            'userid' => ['type' => PARAM_TEXT, 'required' => true],
            'fields' => ['type' => PARAM_TEXT, 'required' => true, 'yaml' => true],
        ];
    }

    /**
     * Custom elements for editing the connector.
     *
     * @param \MoodleQuickForm $mform
     */
    public function form_add_custom_inputs(\MoodleQuickForm &$mform) {
        $mform->addElement('text', 'config_userid', get_string('update_user:userid', 'tool_dataflows'));
        $mform->addElement('static', 'config_userid_help', '', get_string('update_user:userid_help', 'tool_dataflows'));

        $mform->addElement(
            'textarea',
            'config_fields',
            get_string('update_user:fields', 'tool_dataflows'),
            ['cols' => 60, 'rows' => 5]
        );
        $mform->addElement('static', 'config_fields_help', '', get_string('update_user:fields_help', 'tool_dataflows'));
    }

    /** @var string[] User table fields this step may change, besides custom profile fields (profile_field_<shortname>). */
    private static $updatablefields = [
        'address', 'alternatename', 'autosubscribe', 'calendartype', 'city', 'country', 'department',
        'description', 'descriptionformat', 'email', 'emailstop', 'firstname', 'firstnamephonetic',
        'idnumber', 'imagealt', 'institution', 'lang', 'lastname', 'lastnamephonetic', 'maildigest',
        'maildisplay', 'mailformat', 'middlename', 'phone1', 'phone2', 'suspended', 'theme', 'timezone',
        'trackforums', 'url',
    ];

    /** @var string[] Fields earlier releases silently left out of the update. They still are, with a warning. */
    private static $ignoredfields = ['auth', 'password'];

    /**
     * Returns the field names in the given list that this step may not change.
     *
     * @param array $fieldnames
     * @return string[]
     */
    public static function get_disallowed_fields(array $fieldnames): array {
        $disallowed = [];
        foreach ($fieldnames as $name) {
            $name = (string) $name;
            $isprofilefield = preg_match('/^profile_field_[a-zA-Z0-9_]+$/', $name);
            $allowed = in_array($name, self::$updatablefields, true) || in_array($name, self::$ignoredfields, true);
            if (!$isprofilefield && !$allowed) {
                $disallowed[] = $name;
            }
        }
        return $disallowed;
    }

    /**
     * Validate the configuration settings.
     *
     * @param object $config
     * @return true|\lang_string[] true if valid, an array of errors otherwise
     */
    public function validate_config($config) {
        $errors = [];
        if (!isset($config->userid) || $config->userid === '') {
            $errors['config_userid'] = get_string('config_field_missing', 'tool_dataflows', 'userid', true);
        }
        if (empty($config->fields)) {
            $errors['config_fields'] = get_string('config_field_missing', 'tool_dataflows', 'fields', true);
        } else if (is_array($config->fields) || is_object($config->fields)) {
            $disallowed = self::get_disallowed_fields(array_keys((array) $config->fields));
            if ($disallowed) {
                $errors['config_fields'] = get_string(
                    'update_user:field_not_allowed',
                    'tool_dataflows',
                    implode(', ', $disallowed),
                    true
                );
            }
        }
        return empty($errors) ? true : $errors;
    }

    /**
     * Main execution method which updates the user's details.
     *
     * @param  mixed|null $input
     * @return mixed
     */
    public function execute($input = null) {
        global $DB;

        $variables = $this->get_variables();
        $config = $variables->get('config');

        $fields = (array) $config->fields;
        $disallowed = self::get_disallowed_fields(array_keys($fields));
        if ($disallowed) {
            throw new \moodle_exception('update_user:field_not_allowed', 'tool_dataflows', '', implode(', ', $disallowed));
        }

        $ignored = array_intersect(array_keys($fields), self::$ignoredfields);
        if ($ignored) {
            $this->log->warning(get_string('update_user:fields_ignored', 'tool_dataflows', implode(', ', $ignored)));
            $fields = array_diff_key($fields, array_flip($ignored));
        }

        // Only ordinary, existing accounts may be changed. Admins and guest are refused so a flow can
        // never be used to take over the site, and deleted accounts must stay deleted. Such a record
        // is skipped with a warning, and the run goes on with the next one.
        $userid = $config->userid;
        if (!is_int($userid) && !(is_string($userid) && ctype_digit($userid))) {
            throw new \moodle_exception('update_user:invalid_user', 'tool_dataflows', '', s((string) $userid));
        }
        $user = $DB->get_record('user', ['id' => (int) $userid, 'deleted' => 0]);
        if (!$user || isguestuser($user) || is_siteadmin($user)) {
            $this->log->warning(get_string('update_user:skipped_user', 'tool_dataflows', (int) $userid));
            return $input;
        }

        $userobject = (object) $fields;
        $userobject->id = $user->id;
        $suspending = !empty($fields['suspended']) && empty($user->suspended);

        // Update user fields using core api. \core\user::update_user() replaces user_update_user() from Moodle 5.3.
        // As core's profile edit pages do, user_updated is fired only after custom profile fields are saved, so
        // observers (cohort rules, profile field autofill) see the new values. The event is marked as a dataflow's
        // own, so it queues no dataflow (event_processor::process_event()): two flows that update users when a
        // user is updated would otherwise start each other on every run, for ever.
        if (method_exists(\core\user::class, 'update_user')) {
            \core\user::update_user($userobject, false, false);
        } else {
            \user_update_user($userobject, false, false);
        }
        \profile_save_data($userobject);
        if ($suspending) {
            // As core's user edit page does: a suspended user is logged out everywhere.
            \core\session\manager::destroy_user_sessions($user->id);
        }
        \core\event\user_updated::create([
            'objectid' => $user->id,
            'relateduserid' => $user->id,
            'context' => \context_user::instance($user->id),
            'other' => [\tool_dataflows\local\event_processor::OWN_EVENT => (int) $this->stepdef->get('dataflowid')],
        ])->trigger();

        return $input;
    }
}
