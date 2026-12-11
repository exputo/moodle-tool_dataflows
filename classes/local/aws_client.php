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

use Aws\AwsClient;
use Aws\CommandInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Creates AWS SDK clients that honour Moodle's proxy settings.
 *
 * Replaces \core\aws\client_factory, deprecated in Moodle 4.5 (MDL-80962) with no
 * core replacement. Behaves the same: a connect timeout by default, and requests
 * go through the site proxy unless the target host is in the proxy bypass list.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class aws_client {
    /**
     * Create an AWS client.
     *
     * @param string $class Fully qualified client class, e.g. \Aws\S3\S3Client::class
     * @param array $opts Client constructor options
     * @return AwsClient
     */
    public static function create(string $class, array $opts): AwsClient {
        if (!is_subclass_of($class, AwsClient::class)) {
            throw new \coding_exception("Not an AWS client class: {$class}");
        }
        $opts['http'] = ($opts['http'] ?? []) + ['connect_timeout' => HOURSECS];

        $client = new $class($opts);
        $client->getHandlerList()->appendBuild(self::proxy_middleware(), 'proxy_bypass');
        return $client;
    }

    /**
     * Adds a step's access key to client options, or checks that the server's own credentials may be used.
     *
     * With no key, the SDK falls back to the environment, profile or instance role credentials of
     * the server. That is only allowed when an administrator has turned it on in the plugin settings.
     *
     * @param array $opts Client constructor options
     * @param string $key Access key ID, empty to use the server's credentials
     * @param string $secret Secret access key
     * @return array The options, with credentials when a key is given
     */
    public static function with_credentials(array $opts, string $key, string $secret): array {
        if ($key !== '') {
            $opts['credentials'] = ['key' => $key, 'secret' => $secret];
            return $opts;
        }
        if (!self::ambient_credentials_allowed()) {
            throw new \moodle_exception('aws_ambient_credentials_disabled', 'tool_dataflows');
        }
        return $opts;
    }

    /**
     * Whether steps without an access key may use the server's own AWS credentials.
     *
     * @return bool
     */
    public static function ambient_credentials_allowed(): bool {
        return (bool) get_config('tool_dataflows', 'aws_ambient_credentials');
    }

    /**
     * The proxy to use for AWS requests, in the form the SDK expects.
     *
     * @return string Empty when no proxy is configured.
     */
    public static function get_proxy_string(): string {
        global $CFG;
        if (empty($CFG->proxytype) || empty($CFG->proxyhost)) {
            return '';
        }
        $proxy = $CFG->proxyhost;
        if (!empty($CFG->proxyport)) {
            $proxy .= ':' . $CFG->proxyport;
        }
        if (!empty($CFG->proxyuser) && !empty($CFG->proxypassword)) {
            $proxy = $CFG->proxyuser . ':' . $CFG->proxypassword . '@' . $proxy;
        }
        if ($CFG->proxytype === 'SOCKS5') {
            $proxy = 'socks5://' . $proxy;
        }
        return $proxy;
    }

    /**
     * Middleware that adds the proxy to each request whose host is not bypassed.
     *
     * @return callable
     */
    private static function proxy_middleware(): callable {
        return function (callable $handler) {
            return function (CommandInterface $command, ?RequestInterface $request = null) use ($handler) {
                if ($request !== null && !is_proxybypass((string) $request->getUri())) {
                    $proxy = self::get_proxy_string();
                    if ($proxy !== '') {
                        $command['@http']['proxy'] = $proxy;
                    }
                }
                return $handler($command, $request);
            };
        };
    }
}
