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

namespace tool_dataflows\local\step;

use Symfony\Component\Yaml\Yaml;
use tool_dataflows\helper;
use tool_dataflows\local\execution\engine;
use tool_dataflows\local\execution\engine_step;
use tool_dataflows\local\service\secret_service;
use tool_dataflows\local\variables\var_root;
use tool_dataflows\local\variables\var_step;
use tool_dataflows\step;

/**
 * Base class for steps
 *
 * @package    tool_dataflows
 * @author     Kevin Pham <kevinpham@catalyst-au.net>
 * @copyright  Catalyst IT, 2022
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base_step {
    /** @var engine_step Engine step made by this class for an execution. */
    protected $enginestep = null;

    /** @var step The step definition use to create the engine step. */
    protected $stepdef = null;

    /** @var string The id/name of the step type.  */
    protected $id = null;

    /** @var string - The component / plugin this step belongs to. */
    protected $component = 'core';

    /* Input and Output flow and connectors, default all things to zero */

    /** @var int[] number of input flows (min, max) */
    protected $inputflows = [0, 0];

    /** @var int[] number of output flows (min, max) */
    protected $outputflows = [0, 0];

    /** @var int[] number of input connectors (min, max) */
    protected $inputconnectors = [0, 0];

    /** @var int[] number of output connectors (min, max) */
    protected $outputconnectors = [0, 0];

    /** @var bool whether or not this step type (potentially) contains a side effect or not */
    protected $hassideeffect = false;

    /**
     * Constructs the step type
     *
     * If used during execution this will link the execution engine which requires a stepdef to be defined.
     *
     * @param step|null $stepdef A stepdef of this type. Pass null if step type is to be used without a context.
     * @param engine|null $engine An engine that executes this step type, null if not in an execution.
     */
    public function __construct(?step $stepdef = null, ?engine $engine = null) {
        $this->stepdef = $stepdef;
        // Sets the engine if it has been provided.
        if (isset($engine)) {
            $this->set_engine($engine, $stepdef);
        }

        // Extract the id and component.
        $class = get_class($this);
        $namespaces = explode("\\", $class);
        $this->id = end($namespaces);
        if (count($namespaces) > 1) {
            $this->component = reset($namespaces);
        }
    }

    /**
     * Links the engine to this step type, which requires a step def to be provided as well.
     *
     * @param   engine $engine
     * @param   step $stepdef
     * @throws  \moodle_exception
     */
    public function set_engine(engine $engine, step $stepdef) {
        if (is_null($stepdef)) {
            throw new \moodle_exception('must_have_a_step_def_defined', '', 'tool_dataflows');
        }
        $this->enginestep = $this->generate_engine_step($engine);
    }

    /**
     * A list of outputs and their descriptions
     *
     * These fields can be used as aliases in the custom output mapping
     *
     * @return  array of outputs
     */
    public function define_outputs(): array {
        return [];
    }

    /**
     * Returns whether or not the step configured, has a side effect
     *
     * A side effect if it modifies some state variable value(s) outside its
     * local environment, which is to say if it has any observable effect other
     * than its primary effect of returning a value to the invoker of the
     * operation
     *
     * @return     bool whether or not this step has a side effect
     * @link https://en.wikipedia.org/wiki/Side_effect_(computer_science)
     */
    public function has_side_effect(): bool {
        return $this->hassideeffect;
    }

    /**
     * Return the definition of the fields available in this form.
     *
     * @return array
     */
    public static function form_define_fields(): array {
        return [];
    }

    /**
     * Get fields containing a 'secret'
     *
     * @return  array keys of fields containing secrets
     */
    public function get_secret_fields(): array {
        $fields = $this->form_define_fields();
        $secrets = [];
        foreach ($fields as $key => $config) {
            // The field must be set up as `secret => true`.
            if (!empty($config['secret'])) {
                $secrets[] = $key;
            }
        }
        return $secrets;
    }

    /**
     * Get the frankenstyle component (plugin) name
     *
     * By default, the component is set to the top level namespace in the class. By convention, this is the
     * component. If there is no namespace, then it will default to 'core'.
     *
     * Override this, or use set_component() if you need to provide a custom component name.
     *
     * @return string
     */
    public function get_component(): string {
        return $this->component;
    }

    /**
     * Set the frankenstyle component (plugin) name
     *
     * @param string $component name
     */
    public function set_component(string $component) {
        $this->component = $component;
    }

    /**
     * Does this type define a flow step?
     *
     * @return bool
     */
    public function is_flow(): bool {
        return false;
    }

    /**
     * Can dataflows with this step be executed in parallel.
     *
     * @return string|true True if concurrency is supported, or a string giving a reason why it doesn't.
     */
    public function is_concurrency_supported() {
        return true;
    }

    /**
     * Get the step type's id
     *
     * This defaults to the base name of the class which is ok in the most
     * cases but if you have a step which can have multiple instances then
     * you should override this to be unique.
     *
     * @return string must be unique within a component
     */
    public function get_id(): string {
        return $this->id;
    }

    /**
     * Get the step reference
     *
     * @return string must be globally unique
     */
    public function get_ref(): string {
        $ref = $this->get_component();
        if (!empty($ref)) {
            $ref .= '_';
        }
        $ref .= $this->get_id();
        return $ref;
    }

    /**
     * Get the short step name
     *
     * @return string
     */
    public function get_name(): string {
        $id = $this->get_id();
        return get_string("step_name_{$id}", $this->get_component());
    }

    /**
     * Returns a description/tutorial about the step type.
     *
     * Most step types have none yet, so a missing description is not an error.
     *
     * @return string the description, or '' if the step type has none
     */
    public function get_description(): string {
        $id = $this->get_id();
        $stringid = "step_type_desc_{$id}";
        if (!get_string_manager()->string_exists($stringid, $this->get_component())) {
            return '';
        }
        return get_string($stringid, $this->get_component());
    }

    /**
     * Returns the [min, max] number of input flows
     *
     * @return     int[] of 2 ints, min and max values for the stream
     */
    public function get_number_of_input_flows() {
        return $this->inputflows;
    }

    /**
     * Returns the [min, max] number of output flows
     *
     * @return     int[] of 2 ints, min and max values for the stream
     */
    public function get_number_of_output_flows() {
        return $this->outputflows;
    }

    /**
     * Returns the [min, max] number of input connectors
     *
     * @return     int[] of 2 ints, min and max values for the stream
     */
    public function get_number_of_input_connectors() {
        return $this->inputconnectors;
    }

    /**
     * Returns the [min, max] number of output connectors
     *
     * @return     int[] of 2 ints, min and max values for the stream
     */
    public function get_number_of_output_connectors() {
        return $this->outputconnectors;
    }

    /**
     * Validate the configuration settings.
     * Defaults to no check.
     *
     * @param object $config
     * @return true|\lang_string[] true if valid, an array of errors otherwise
     */
    public function validate_config($config) {
        return true;
    }

    /**
     * Sets up the form fields and inputs.
     *
     * @param \MoodleQuickForm $mform
     */
    public function form_setup(\MoodleQuickForm &$mform) {
        // Add custom configuration fields under their own header, but only if there are custom fields to add.
        if (!empty(static::form_define_fields())) {
            $mform->addElement('header', 'stepheader', $this->get_name());
            $this->form_add_custom_inputs($mform);
            $this->form_set_input_types($mform);
            $this->form_set_input_rules($mform);
        }

        $mform->addElement('header', 'extraheader', get_string('stepextras', 'tool_dataflows'));
    }

    /**
     * Allows each step type to determine a list of optional/required form
     * inputs for their configuration
     *
     * It's recommended you prefix the additional config related fields to avoid
     * conflicts with any existing fields.
     *
     * @param \MoodleQuickForm $mform
     */
    public function form_add_custom_inputs(\MoodleQuickForm &$mform) {
    }

    /**
     * Allow steps to setup the form depending on current values.
     *
     * This method is called after definition(), data submission and set_data().
     * All form setup that is dependent on form values should go in here.
     *
     * @param \MoodleQuickForm $mform
     * @param \stdClass $data
     */
    public function form_definition_after_data(\MoodleQuickForm &$mform, \stdClass $data) {
    }

    /**
     * Sets the default types for each input field defined
     *
     * This is mostly defined upfront and unlikely to change, and will show the following if not set:
     * "Did you remember to call setType() for __"
     *
     * @param \MoodleQuickForm $mform
     */
    public function form_set_input_types(\MoodleQuickForm &$mform) {
        $fields = static::form_define_fields();
        foreach ($fields as $fieldname => $config) {
            if (isset($config['type'])) {
                $mform->setType("config_$fieldname", $config['type']);
            }
        }
    }

    /**
     * Sets rules for each input field defined if supported
     *
     * @param \MoodleQuickForm $mform
     */
    public function form_set_input_rules(\MoodleQuickForm &$mform) {
        $fields = static::form_define_fields();
        foreach ($fields as $fieldname => $config) {
            // Secret fields are left blank to keep the stored value, so they cannot be required
            // in the form. Steps check them when they run.
            if (!empty($config['required']) && empty($config['secret'])) {
                $mform->addRule("config_$fieldname", get_string('required'), 'required', null, 'client');
            }
        }
    }

    /**
     * Extra validation.
     *
     * @param  stdClass $data Data to validate.
     * @param  array $files Array of files.
     * @param  array $errors Currently reported errors.
     * @return array of additional errors, or overridden errors.
     */
    public function form_extra_validation($data, $files, array &$errors) {
        if (empty(static::form_define_fields())) {
            return [];
        }

        $yaml = Yaml::parse($data->config, Yaml::PARSE_OBJECT_FOR_MAP);
        if (empty($yaml)) {
            $yaml = new \stdClass();
        }
        $validation = $this->validate_config($yaml);
        if ($validation === true) {
            return [];
        }

        return $validation;
    }

    /**
     * Get the default data.
     *
     * @param   \stdClass $data from the persistent form class
     * @return  \stdClass
     */
    public function form_get_default_data(\stdClass $data): \stdClass {
        // Get the fields configuration array.
        $fields = static::form_define_fields();

        $yaml = Yaml::parse($data->config, Yaml::PARSE_OBJECT_FOR_MAP) ?? new \stdClass();
        foreach ($yaml as $key => $value) {
            // Stored secrets are never sent to the browser, only their redacted form when
            // secret_blank_keeps_stored() is false; otherwise a blank field keeps the stored value.
            if (!empty($fields[$key]['secret'])) {
                $data->{"config_$key"} = $this->secret_blank_keeps_stored($key) ? ''
                    : $this->redact_secret($key, (string) (new secret_service())->decrypt_or_null($value));
                continue;
            }
            $data->{"config_$key"} = $value;

            if ($key === 'outputs' || !empty($fields[$key]['yaml'])) {
                // Handling for "outputs", and fields marked as yaml-enabled.
                $data->{"config_$key"} = Yaml::dump(
                    $value,
                    helper::YAML_DUMP_INLINE_LEVEL,
                    helper::YAML_DUMP_INDENT_LEVEL,
                    Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | YAML::DUMP_OBJECT_AS_MAP
                );
            }
        }
        return $data;
    }

    /**
     * Converts the config data if required, such that it is set as expected
     * under a single key 'config'
     *
     * @param      mixed $data
     * @return     mixed $data
     */
    public function form_convert_fields(&$data) {
        // Construct configuration array based on standard format.
        $fields = static::form_define_fields();

        // Add in the outputs field.
        $fields += ['outputs' => ['yaml' => true]];

        $config = [];
        foreach ($fields as $fieldname => $fieldconfig) {
            $datafield = "config_$fieldname";
            if (!property_exists($data, $datafield)) {
                continue;
            }

            $config[$fieldname] = $data->{$datafield};
            // Use '\n' instead of '\r\n' for new lines to allow YAML multi-line literals to work.
            $config[$fieldname] = str_replace("\r\n", "\n", $config[$fieldname]);

            // Handle outputs (convert to a proper data structure).
            if (!empty($fieldconfig['yaml'])) {
                // Attempt to convert the data to the appropriate format. Due to
                // persistent handling, validation happens at a differnt point
                // in time from data conversion and so it is a bit disconnected.
                // We still want the data stored in the expected format though.
                try {
                    $config[$fieldname] = Yaml::parse($config[$fieldname]);
                } catch (\Exception $e) {
                    $config[$fieldname] = $e->getMessage();
                }

                // If the field is not set (null), then remove it since it does
                // not need to be stored.
                if (!isset($config[$fieldname])) {
                    unset($config[$fieldname]);
                }
            }

            unset($data->{$datafield});
        }

        if (!empty($config)) {
            $data->config = Yaml::dump(
                $config,
                helper::YAML_DUMP_INLINE_LEVEL,
                helper::YAML_DUMP_INDENT_LEVEL,
                Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | YAML::DUMP_OBJECT_AS_MAP
            );
        }

        return $data;
    }

    /**
     * Evaluate the expressions in a raw template structure, each leaf once.
     *
     * The structure is taken apart before anything is evaluated, so a value that comes from the
     * data (a record field, say) can only ever be a value: it cannot add keys or entries, and an
     * expression inside it is never evaluated. Leaves see the step's variables (record, vars,
     * steps, ...) and, in the same pass, data: the current record, the older way for these steps to
     * refer to it. A leaf may mix both, e.g. "${{ record.a }} ${{ data.b }}".
     *
     * @param mixed $template raw config values, from the step definition, not the variable tree
     * @param mixed $input the current record, if any
     * @return mixed the same shape, with leaves evaluated
     */
    protected function evaluate_template_leaves($template, $input = null) {
        if (is_array($template) || is_object($template)) {
            $result = is_object($template) ? new \stdClass() : [];
            foreach ($template as $key => $value) {
                $evaluated = $this->evaluate_template_leaves($value, $input);
                if (is_object($result)) {
                    $result->$key = $evaluated;
                } else {
                    $result[$key] = $evaluated;
                }
            }
            return $result;
        }
        if (!is_string($template)) {
            return $template;
        }
        $parser = \tool_dataflows\parser::get_parser();
        if (!$parser->has_expression($template)[0]) {
            return $template;
        }
        return $this->get_variables()->evaluate($template, null, ['data' => $input]);
    }

    /**
     * Step types that only read and write Moodle's own database, and quickly. A dataflow made only
     * of these may run inside the request that fired its trigger event ("Run immediately").
     */
    const IN_REQUEST_STEP_TYPES = [
        trigger_event::class,
        flow_transformer_filter::class,
        flow_transformer_alter::class,
        flow_transformer_regex::class,
        flow_logic_switch::class,
        flow_logic_join::class,
        flow_noop::class,
        connector_noop::class,
        flow_set_variable::class,
        connector_set_variable::class,
        flow_set_multiple_variables::class,
        connector_set_multiple_variables::class,
        flow_update_user::class,
        connector_update_user::class,
        flow_log::class,
        connector_log::class,
        flow_abort::class,
        connector_abort::class,
        connector_find::class,
    ];

    /**
     * Whether this step may run inside the request that fired an event.
     *
     * Only steps that stay inside Moodle's database qualify: no network, files, email or waiting,
     * so the user's request is not held up and a failure cannot reach outside Moodle. A step type
     * from another plugin may return true if the same holds for it.
     *
     * @return bool
     */
    public function can_run_in_request(): bool {
        return in_array(static::class, self::IN_REQUEST_STEP_TYPES, true);
    }

    /**
     * How a secret field appears outside the step: in exports, the variable tree and run state.
     *
     * @param string $field secret field name
     * @param mixed $value its stored value, decrypted
     * @return mixed the value to show instead
     */
    public function redact_secret(string $field, $value) {
        return secret_service::REDACTED_PLACEHOLDER;
    }

    /**
     * Whether the edit form shows a secret field blank, a blank submission keeping the stored value.
     *
     * When false, the form shows the redacted value (see redact_secret()) and the submitted value
     * replaces the stored one, after merge_secret(): a blank submission clears it.
     *
     * @param string $field secret field name
     * @return bool
     */
    public function secret_blank_keeps_stored(string $field): bool {
        return true;
    }

    /**
     * Combine a submitted secret with the stored one, for fields shown in their redacted form.
     *
     * @param string $field secret field name
     * @param string $submitted the submitted value
     * @param callable $stored returns the stored value, decrypted
     * @return string the value to store
     */
    public function merge_secret(string $field, string $submitted, callable $stored): string {
        return $submitted;
    }

    /**
     * Errors for secret fields that have no value.
     *
     * Secrets are not checked when a step is saved: an imported step has none until an admin
     * enters them, and the import must still succeed. A missing secret makes the step invalid
     * to run instead.
     *
     * @param string[] $fields secret field names
     * @return array errors keyed by form field, empty if every secret is set
     */
    protected function missing_secret_errors(array $fields): array {
        $config = $this->stepdef ? $this->stepdef->config : new \stdClass();
        $errors = [];
        foreach ($fields as $field) {
            if (empty($config->$field)) {
                $errors["config_$field"] = get_string('config_field_missing', 'tool_dataflows', $field, true);
            }
        }
        return $errors;
    }

    /**
     * Perform any extra validation that is required only for runs.

     * @return true|array Will return true or an array of errors.
     */
    public function validate_for_run() {
        return true;
    }

    /**
     * Gets the engine step for this type.
     *
     * @return engine_step
     */
    final public function get_engine_step(): ?engine_step {
        return $this->enginestep;
    }

    /**
     * Gets the engine.
     *
     * @return engine_step
     */
    final public function get_engine(): ?engine {
        return isset($this->enginestep) ? $this->enginestep->engine : null;
    }

    /**
     * Generate the engine step for the step type.
     *
     * @param engine $engine
     * @return engine_step
     */
    abstract protected function generate_engine_step(engine $engine): engine_step;

    /**
     * Returns the group (string) this step type is categorised under.
     *
     * @return  string name of the group
     */
    abstract public function get_group(): string;

    /**
     * Returns an array with styles used to draw the dot graph
     *
     * @return  array containing the styles
     * @link    https://graphviz.org/doc/info/attrs.html for a list of available attributes
     */
    public function get_node_styles(): array {
        return self::get_base_node_styles();
    }

    /**
     * Returns an array with styles used to draw the dot graph
     *
     * @return  array containing the base styles
     */
    public static function get_base_node_styles(): array {
        $styles = [
            'color'     => 'none',
            'shape'     => 'record',
            'fillcolor' => '#ced4da',
            'fontsize'  => '10',
            'fontname'  => 'Arial',
            'style'     => 'filled',
            'height'    => 0.5,
        ];
        // The border colour is left unset: step::get_node_styles() makes it red for invalid steps.
        return $styles;
    }

    /**
     * Returns whether or not a field is defined in the form
     *
     * @param      string $fieldname name of the field
     * @return     bool whether or not the provided field is defined
     */
    public function is_field_valid(string $fieldname): bool {
        return isset(static::form_define_fields()[$fieldname]);
    }

    /**
     * Return any miscellaneous, step type specific information that the user would be interested in.
     *
     * @return string
     */
    public function get_details(): string {
        return '';
    }

    /**
     * Gets the root node of the variables tree.
     *
     * @return var_root
     */
    public function get_variables_root(): var_root {
        if (is_null($this->stepdef)) {
            throw new \moodle_exception('variables:no_step_definition', 'tool_dataflows');
        }
        return $this->stepdef->get_variables_root();
    }

    /**
     * Gets the variable node for this step.
     *
     * @return var_step
     */
    public function get_variables(): var_step {
        return $this->get_variables_root()->get_step_variables($this->stepdef->alias);
    }

    /**
     * Hook function that gets called when a step has been saved.
     */
    public function on_save() {
    }

    /**
     * Hook function that gets called when a step is deleted.
     */
    public function on_delete() {
    }

    /**
     * Hook function that gets called when a step has been initialised.
     */
    public function on_initialise() {
    }

    /**
     * Hook function that gets called when a step has been aborted.
     */
    public function on_abort() {
    }

    /**
     * Hook function that gets called when a dataflow has been aborted, at conclusion.
     */
    public function on_dataflow_abort() {
    }

    /**
     * Hook function that gets called when an engine step has been finalised.
     */
    public function on_finalise() {
    }

    /**
     * Returns a list of labels available for a given step
     *
     * By default, this would be the position / order of each connected output
     * (and show as a number). Each case can however based on its own
     * configuration handling, determine the label it chooses to set and display
     * for the output connection. This will only be used and called if there are
     * more than one expected output.
     *
     * @return  array of labels defined for this step type
     */
    public function get_output_labels(): array {
        return [];
    }

    /**
     * Returns the output (connection / link) label
     *
     * @param   int $position of the output connection
     * @return  string $label
     */
    public function get_output_label(int $position): string {
        $labels = $this->get_output_labels();
        $label = $labels[$position] ?? (string) $position;
        return $label;
    }

    /**
     * Returns whether the engine's run is dry
     *
     * Helper method to reduce the complexity when authoring step types.
     *
     * @return  bool mode is in dry run or not
     */
    protected function is_dry_run(): bool {
        return $this->enginestep->engine->isdryrun;
    }

    /**
     * Emits a log message
     *
     * Helper method to reduce the complexity when authoring step types.
     * Default logging level is "INFO".
     *
     * @param string $message
     * @param array $context
     */
    protected function log(string $message, $context = []) {
        $context['step'] = $this->stepdef->name;
        $this->enginestep->log->info($message, $context);
    }

    /**
     * PHP getter.
     *
     * @param  string $parameter
     */
    public function __get($parameter) {
        switch ($parameter) {
            case 'log':
                return $this->enginestep->log;
            default:
                throw new \moodle_exception(
                    'bad_parameter',
                    'tool_dataflows',
                    '',
                    ['parameter' => $parameter, 'classname' => self::class]
                );
        }
    }

    /**
     * Log the current state of 'vars'.
     */
    public function log_vars() {
        $vars = (array) $this->get_variables()->get('vars');
        // Dump the vars if there are values to show - otherwise, it only serves as noise.
        if (!empty($vars)) {
            $this->log->debug("Current vars", $vars);
        }
    }

    /**
     * Does the iterator in this step produce values?
     * If it does, this must be true otherwise not all the iterator values will be executed.
     * Generally, this is only true for reader steps, but exceptions do exist.
     *
     * @return bool
     */
    public function has_producing_iterator(): bool {
        return false;
    }
}
