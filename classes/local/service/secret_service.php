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

namespace tool_dataflows\local\service;

/**
 * Secret Service
 *
 * A service which should handle and manage secrets, redaction, and more.
 *
 * @package    tool_dataflows
 * @author     Kevin Pham <kevinpham@catalyst-au.net>
 * @copyright  Catalyst IT, 2022
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class secret_service {
    /** @var string a placeholder value for redacted secrets */
    const REDACTED_PLACEHOLDER = '*****';

    /** @var string marks a stored secret as encrypted with \\core\\encryption */
    const ENCRYPTED_PREFIX = 'tool_dataflows_encrypted:';

    /**
     * Whether a submitted secret means "keep the stored value".
     *
     * The edit form never shows stored secrets and exports replace them with
     * the placeholder, so a blank or placeholder value is not a new secret.
     *
     * @param mixed $value
     * @return bool
     */
    public function is_unchanged($value): bool {
        return is_null($value) || $value === '' || $value === self::REDACTED_PLACEHOLDER;
    }

    /**
     * Encrypt a secret for storage. Values that are already encrypted are returned unchanged.
     *
     * @param string $value
     * @return string
     */
    public function encrypt(string $value): string {
        if ($value === '' || $this->is_encrypted($value)) {
            return $value;
        }
        return self::ENCRYPTED_PREFIX . \core\encryption::encrypt($value);
    }

    /**
     * Decrypt a stored secret. Values that are not encrypted are returned unchanged.
     *
     * @param mixed $value
     * @return mixed
     */
    public function decrypt($value) {
        if (!$this->is_encrypted($value)) {
            return $value;
        }
        return \core\encryption::decrypt(substr($value, strlen(self::ENCRYPTED_PREFIX)));
    }

    /**
     * Decrypt a stored secret, or null if it cannot be decrypted.
     *
     * That happens when the site's encryption key is not the one the secret was stored with:
     * a copy of the database restored onto another server, say.
     *
     * @param mixed $value
     * @return mixed
     */
    public function decrypt_or_null($value) {
        try {
            return $this->decrypt($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Whether a stored value is encrypted.
     *
     * @param mixed $value
     * @return bool
     */
    public function is_encrypted($value): bool {
        return is_string($value) && strpos($value, self::ENCRYPTED_PREFIX) === 0;
    }

    /**
     * Returns the data provided with some fields redacted.
     *
     * By default, it will use the REDACTED_PLACEHOLDER regardless if the value
     * had been set or not, purely because it's configured as a secret holdilng
     * value.
     *
     * @param   \stdClass $fields
     * @param   array $keystoredact
     * @return  \stdClass $redactedfields
     */
    public function redact_fields(\stdClass $fields, array $keystoredact): \stdClass {
        $fieldswithredaction = array_fill_keys($keystoredact, self::REDACTED_PLACEHOLDER);
        $redactedfields = (object) array_merge((array) $fields, $fieldswithredaction);
        return $redactedfields;
    }
}
