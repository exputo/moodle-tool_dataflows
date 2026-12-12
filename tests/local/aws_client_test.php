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

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\aws_client::class)]
/**
 * AWS clients are created without core's deprecated factory and honour the site proxy.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\aws_client
 */
final class aws_client_test extends \advanced_testcase {
    /**
     * A client is created with the proxy middleware and a default connect timeout.
     */
    public function test_create(): void {
        $client = aws_client::create(\Aws\S3\S3Client::class, ['version' => 'latest', 'region' => 'ap-southeast-2']);
        $this->assertInstanceOf(\Aws\S3\S3Client::class, $client);
        $this->assertStringContainsString('proxy_bypass', (string) $client->getHandlerList());
    }

    /**
     * Only AWS client classes can be created.
     */
    public function test_create_rejects_other_classes(): void {
        $this->expectException(\coding_exception::class);
        aws_client::create(\stdClass::class, []);
    }

    /**
     * The proxy string follows the site's proxy settings.
     */
    public function test_get_proxy_string(): void {
        $this->resetAfterTest();
        $this->assertSame('', aws_client::get_proxy_string());

        set_config('proxytype', 'HTTP');
        set_config('proxyhost', 'proxy.example.com');
        set_config('proxyport', '3128');
        $this->assertSame('proxy.example.com:3128', aws_client::get_proxy_string());

        set_config('proxyuser', 'user');
        set_config('proxypassword', 'pass');
        $this->assertSame('user:pass@proxy.example.com:3128', aws_client::get_proxy_string());

        set_config('proxytype', 'SOCKS5');
        $this->assertSame('socks5://user:pass@proxy.example.com:3128', aws_client::get_proxy_string());
    }

    /**
     * A step's access key is used as is; without one the server's credentials need the setting.
     */
    public function test_with_credentials(): void {
        $this->resetAfterTest();
        $opts = ['region' => 'ap-southeast-2'];

        $withkey = aws_client::with_credentials($opts, 'AKIAEXAMPLE', 'secret');
        $this->assertSame(['key' => 'AKIAEXAMPLE', 'secret' => 'secret'], $withkey['credentials']);

        set_config('aws_ambient_credentials', 1, 'tool_dataflows');
        $this->assertSame($opts, aws_client::with_credentials($opts, '', ''));

        set_config('aws_ambient_credentials', 0, 'tool_dataflows');
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('aws_ambient_credentials_disabled', 'tool_dataflows'));
        aws_client::with_credentials($opts, '', '');
    }
}
