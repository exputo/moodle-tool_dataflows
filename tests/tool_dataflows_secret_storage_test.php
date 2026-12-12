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
}
