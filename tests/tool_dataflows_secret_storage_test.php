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
use tool_dataflows\local\service\secret_service;
use tool_dataflows\local\step\connector_s3;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/admin/tool/dataflows/db/upgrade.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\service\secret_service::class)]
/**
 * How step secrets are stored, edited and imported.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\step
 * @covers \tool_dataflows\local\service\secret_service
 */
final class tool_dataflows_secret_storage_test extends \advanced_testcase {
    /** A secret that must never appear in the database in plain text. */
    const SECRET = 'OHNOYOUWERENTSUPPOSEDTOSEEME';

    /**
     * Create a dataflow with an S3 step holding the secret.
     *
     * @param string $secret
     * @return step
     */
    private function create_step(string $secret = self::SECRET): step {
        $dataflow = new dataflow();
        $dataflow->name = 'secrets';
        $dataflow->save();

        $step = new step();
        $step->name = 's3';
        $step->type = connector_s3::class;
        $step->config = Yaml::dump([
            'bucket' => 'bucket',
            'region' => 'region',
            'key' => 'KEY',
            'secret' => $secret,
            'source' => 'in.csv',
            'target' => 's3://bucket/out.csv',
        ]);
        $dataflow->add_step($step);
        return $step;
    }

    /**
     * Read a step's stored configuration straight from the database.
     *
     * @param int $id
     * @return \stdClass
     */
    private function stored_config(int $id): \stdClass {
        global $DB;
        return Yaml::parse($DB->get_field('tool_dataflows_steps', 'config', ['id' => $id]), Yaml::PARSE_OBJECT_FOR_MAP);
    }

    /**
     * Secrets are encrypted in the database and decrypted for the step.
     */
    public function test_secret_encrypted_at_rest(): void {
        $this->resetAfterTest();
        $step = $this->create_step();

        $stored = $this->stored_config($step->id);
        $this->assertStringStartsWith(secret_service::ENCRYPTED_PREFIX, $stored->secret);
        $this->assertStringNotContainsString(self::SECRET, json_encode($stored));
        $this->assertSame('KEY', $stored->key);

        $this->assertSame(self::SECRET, (new step($step->id))->config->secret);
    }

    /**
     * A blank or placeholder value keeps the stored secret; a new value replaces it.
     */
    public function test_blank_keeps_secret(): void {
        $this->resetAfterTest();
        $step = $this->create_step();

        foreach (['', secret_service::REDACTED_PLACEHOLDER] as $unchanged) {
            $step = new step($step->id);
            $step->set_config_by_name('secret', $unchanged);
            $step->save();
            $this->assertSame(self::SECRET, (new step($step->id))->config->secret);
        }

        $step = new step($step->id);
        $step->set_config_by_name('secret', 'NEWSECRET');
        $step->save();
        $this->assertSame('NEWSECRET', (new step($step->id))->config->secret);
    }

    /**
     * A new step created from an export does not store the placeholder as its secret.
     */
    public function test_import_placeholder_is_not_a_secret(): void {
        $this->resetAfterTest();
        $step = $this->create_step(secret_service::REDACTED_PLACEHOLDER);
        $this->assertSame('', (new step($step->id))->config->secret);
    }

    /**
     * Steps whose secret is required can be exported and imported; they cannot run until it is entered.
     */
    public function test_export_import_round_trip_with_required_secrets(): void {
        $this->resetAfterTest();
        $dataflow = new dataflow();
        $dataflow->name = 'required secrets';
        $dataflow->save();
        $configs = [
            'sns' => [local\step\connector_sns_notify::class, ['region' => 'r', 'key' => 'KEY',
                'secret' => self::SECRET, 'topic' => 't', 'message' => 'm']],
            'sftp' => [local\step\connector_sftp::class, ['host' => 'h', 'port' => 22, 'username' => 'u',
                'password' => self::SECRET, 'source' => 'in.csv', 'target' => 'sftp://out.csv']],
            'adl' => [local\step\connector_adl::class, ['accountname' => 'acct', 'accesskey' => self::SECRET,
                'source' => 'in.csv', 'target' => 'adl://out.csv']],
        ];
        foreach ($configs as $name => [$type, $config]) {
            $step = new step();
            $step->name = $name;
            $step->type = $type;
            $step->config = Yaml::dump($config);
            $dataflow->add_step($step);
        }

        $export = $dataflow->get_export_data();
        $this->assertStringNotContainsString(self::SECRET, Yaml::dump($export, 10));

        $imported = new dataflow();
        $imported->import($export);
        $steps = (array) $imported->get_steps();
        $this->assertCount(3, $steps);
        foreach ($steps as $step) {
            $field = ['sns' => 'secret', 'sftp' => 'password', 'adl' => 'accesskey'][$step->name];
            $this->assertSame('', $step->config->$field);
            $errors = $step->validate_step();
            $this->assertIsArray($errors, $step->name);
            $this->assertArrayHasKey("config_$field", $errors, $step->name);

            $step->set_config_by_name($field, 'ENTERED');
            $step->save();
            $errors = (new step($step->id))->validate_step();
            $this->assertTrue($errors === true || !array_key_exists("config_$field", $errors), $step->name);
        }
    }

    /**
     * A step whose configuration does not parse does not stop the upgrade's encryption.
     */
    public function test_upgrade_skips_invalid_config(): void {
        global $DB;
        $this->resetAfterTest();
        $step = $this->create_step();
        $DB->set_field('tool_dataflows_steps', 'config', "secret: plain\nkey: [unclosed", ['id' => $step->id]);
        $other = $this->create_step();
        $DB->set_field('tool_dataflows_steps', 'config', Yaml::dump(['key' => 'K', 'secret' => 'plain']), ['id' => $other->id]);

        $this->expectOutputRegex("/step {$step->id} has invalid configuration/");
        xmldb_tool_dataflows_encrypt_step_secrets();

        $this->assertStringStartsWith(secret_service::ENCRYPTED_PREFIX, $this->stored_config($other->id)->secret);
    }

    /**
     * Curl request headers are a secret: encrypted at rest and not in exports.
     */
    public function test_curl_headers_are_secret(): void {
        $this->resetAfterTest();
        $dataflow = new dataflow();
        $dataflow->name = 'curl secrets';
        $dataflow->save();
        $step = new step();
        $step->name = 'curl';
        $step->type = local\step\connector_curl::class;
        $step->config = Yaml::dump(['curl' => 'https://example.com', 'method' => 'get',
            'headers' => 'Authorization: Bearer ' . self::SECRET]);
        $dataflow->add_step($step);

        $this->assertStringStartsWith(secret_service::ENCRYPTED_PREFIX, $this->stored_config($step->id)->headers);
        $this->assertStringNotContainsString(self::SECRET, Yaml::dump($dataflow->get_export_data(), 10));
        $this->assertSame('Authorization: Bearer ' . self::SECRET, (new step($step->id))->config->headers);
    }

    /**
     * Create a dataflow with a curl step holding plain and credential headers.
     *
     * @return step
     */
    private function create_curl_step(): step {
        $dataflow = new dataflow();
        $dataflow->name = 'curl headers';
        $dataflow->save();
        $step = new step();
        $step->name = 'curl';
        $step->type = local\step\connector_curl::class;
        $step->config = Yaml::dump(['curl' => 'https://example.com', 'method' => 'get',
            'headers' => "Content-Type: application/json\nAuthorization: Bearer " . self::SECRET . "\nX-Api: " . self::SECRET]);
        $dataflow->add_step($step);
        return new step($step->id);
    }

    /**
     * Exports keep header names and plain header values; an import must have the others entered again.
     */
    public function test_curl_headers_export_import(): void {
        $this->resetAfterTest();
        $step = $this->create_curl_step();
        $export = (new dataflow($step->dataflowid))->get_export_data();
        $yaml = Yaml::dump($export, 10);
        $this->assertStringNotContainsString(self::SECRET, $yaml);
        $exported = $export['steps']['curl']['config']['headers'];
        $this->assertSame("Content-Type: application/json\nAuthorization: *****\nX-Api: *****", $exported);

        $imported = new dataflow();
        $imported->import(Yaml::parse($yaml));
        $copy = array_values((array) $imported->get_steps())[0];
        $errors = $copy->validate_step();
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('config_headers', $errors);
        $this->assertStringContainsString('Authorization, X-Api', (string) $errors['config_headers']);

        // Entering one value leaves the step invalid until the other is entered too.
        $copy->set_config_by_name('headers', "Content-Type: application/json\nAuthorization: Bearer A\nX-Api: *****");
        $copy->save();
        $this->assertArrayHasKey('config_headers', (new step($copy->id))->validate_step());
        $copy = new step($copy->id);
        $copy->set_config_by_name('headers', "Content-Type: application/json\nAuthorization: Bearer A\nX-Api: B");
        $copy->save();
        $errors = (new step($copy->id))->validate_step();
        $this->assertTrue($errors === true || !array_key_exists('config_headers', $errors));
    }

    /**
     * The form shows headers redacted; values left as the placeholder are kept, a blank field clears them.
     */
    public function test_curl_headers_form_edit(): void {
        $this->resetAfterTest();
        $step = $this->create_curl_step();

        $data = (new local\step\connector_curl())->form_get_default_data((object) ['config' => Yaml::dump((array) $step->config)]);
        $this->assertSame("Content-Type: application/json\nAuthorization: *****\nX-Api: *****", $data->config_headers);

        $step->set_config_by_name('headers', "Content-Type: text/csv\nAuthorization: *****\nX-Api: NEW");
        $step->save();
        $this->assertSame(
            "Content-Type: text/csv\nAuthorization: Bearer " . self::SECRET . "\nX-Api: NEW",
            (new step($step->id))->config->headers
        );
        $this->assertStringStartsWith(secret_service::ENCRYPTED_PREFIX, $this->stored_config($step->id)->headers);

        $step = new step($step->id);
        $step->set_config_by_name('headers', '');
        $step->save();
        $this->assertSame('', (new step($step->id))->config->headers);
    }

    /**
     * The edit form is never given the stored secret.
     */
    public function test_form_does_not_receive_secret(): void {
        $this->resetAfterTest();
        $step = $this->create_step();

        $data = (new connector_s3())->form_get_default_data((object) ['config' => Yaml::dump((array) $step->config)]);
        $this->assertSame('', $data->config_secret);
        $this->assertSame('KEY', $data->config_key);
        $this->assertTrue((new step($step->id))->has_stored_secret('secret'));
    }

    /**
     * The upgrade step encrypts secrets stored by earlier releases.
     */
    public function test_upgrade_encrypts_plain_secrets(): void {
        global $DB;
        $this->resetAfterTest();
        $step = $this->create_step();

        $config = $this->stored_config($step->id);
        $config->secret = self::SECRET;
        $DB->set_field('tool_dataflows_steps', 'config', Yaml::dump((array) $config), ['id' => $step->id]);

        xmldb_tool_dataflows_encrypt_step_secrets();

        $stored = $this->stored_config($step->id);
        $this->assertStringStartsWith(secret_service::ENCRYPTED_PREFIX, $stored->secret);
        $this->assertSame(self::SECRET, (new step($step->id))->config->secret);
    }

    /**
     * The upgrade redacts curl credentials that earlier releases left in saved versions and run state.
     */
    public function test_upgrade_redacts_old_curl_secrets(): void {
        global $DB;
        $this->resetAfterTest();
        $step = $this->create_curl_step();
        $plain = "Content-Type: application/json\nAuthorization: Bearer " . self::SECRET;
        $versionid = $DB->insert_record('tool_dataflows_versions', (object) ['dataflowid' => $step->dataflowid,
            'confighash' => sha1('old'), 'configyaml' => Yaml::dump(['name' => 'old', 'steps' => ['curl' => [
                'type' => '\\' . local\step\connector_curl::class,
                'config' => ['curl' => 'https://example.com', 'headers' => $plain],
            ]]], 10)]);
        $command = "curl -s -X POST https://example.com --max-time 60 -H 'Content-Type:application/json'"
            . " -H 'Authorization:Bearer " . self::SECRET . "'"
            . " --data-raw '{\"pw\": \"" . self::SECRET . "\", \"q\": \"it'\\''s\"}'";
        $state = Yaml::dump(['steps' => ['curl' => ['config' => ['headers' => $plain], 'vars' => ['dbgcommand' => $command]],
            'other' => ['config' => ['x' => 1]]]], 10);
        $runid = $DB->insert_record('tool_dataflows_runs', (object) ['dataflowid' => $step->dataflowid, 'name' => '1',
            'status' => 'finalised', 'startstate' => $state, 'endstate' => $state]);

        xmldb_tool_dataflows_redact_old_curl_secrets();

        $version = $DB->get_field('tool_dataflows_versions', 'configyaml', ['id' => $versionid]);
        $run = $DB->get_record('tool_dataflows_runs', ['id' => $runid]);
        foreach ([$version, $run->startstate, $run->endstate] as $stored) {
            $this->assertStringNotContainsString(self::SECRET, $stored);
            $this->assertStringContainsString('application/json', $stored);
        }
        $end = Yaml::parse($run->endstate);
        $this->assertSame("Content-Type: application/json\nAuthorization: *****", $end['steps']['curl']['config']['headers']);
        $this->assertStringContainsString("-H 'Authorization:*****'", $end['steps']['curl']['vars']['dbgcommand']);
        $this->assertStringContainsString("--data-raw '<51 bytes>'", $end['steps']['curl']['vars']['dbgcommand']);
        $this->assertNull($run->currentstate);
        $this->assertSame(['x' => 1], $end['steps']['other']['config']);

        // Repeating it changes nothing.
        xmldb_tool_dataflows_redact_old_curl_secrets();
        $this->assertSame($run->endstate, $DB->get_field('tool_dataflows_runs', 'endstate', ['id' => $runid]));
    }

    /**
     * A secret the site's key cannot decrypt makes the step unable to run, not its pages fail.
     */
    public function test_undecryptable_secret(): void {
        global $DB;
        $this->resetAfterTest();
        $step = $this->create_step();
        $curl = $this->create_curl_step();
        foreach ([$step->id => 'secret', $curl->id => 'headers'] as $id => $field) {
            $config = $this->stored_config($id);
            $config->$field = secret_service::ENCRYPTED_PREFIX . base64_encode(random_bytes(48));
            $DB->set_field('tool_dataflows_steps', 'config', Yaml::dump((array) $config), ['id' => $id]);
        }

        $restored = new step($step->id);
        $this->assertSame('', $restored->config->secret);
        $this->assertSame('KEY', $restored->config->key);
        $errors = $restored->validate_step();
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('config_secret', $errors);
        $this->assertStringContainsString('cannot be decrypted', (string) $errors['config_secret']);
        $this->assertArrayHasKey('config_headers', (new step($curl->id))->validate_step());

        // Pages that read the config still work: the export, and the edit form.
        $yaml = Yaml::dump((new dataflow($step->dataflowid))->get_export_data(), 10);
        $this->assertStringContainsString('KEY', $yaml);
        $data = (new local\step\connector_curl())->form_get_default_data(
            (object) ['config' => $DB->get_field('tool_dataflows_steps', 'config', ['id' => $curl->id])]
        );
        $this->assertSame('', $data->config_headers);

        // Entering the secret again makes the step valid.
        $restored->set_config_by_name('secret', 'ENTERED');
        $restored->save();
        $errors = (new step($step->id))->validate_step();
        $this->assertTrue($errors === true || !array_key_exists('config_secret', $errors));
    }
}
