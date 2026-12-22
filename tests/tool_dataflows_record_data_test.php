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
use tool_dataflows\local\execution\engine;

#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\flow_log::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_dataflows\local\step\flow_email::class)]
/**
 * Text from the data a flow reads is used as a value, never evaluated as an expression.
 *
 * @package   tool_dataflows
 * @copyright 2026 Exputo
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_dataflows\local\step\flow_log
 * @covers \tool_dataflows\local\step\flow_email
 */
final class tool_dataflows_record_data_test extends \advanced_testcase {
    /** @var string a record value that would give 42 if it were evaluated */
    const PAYLOAD = '${{ 6 * 7 }}';

    /**
     * Run reader → flow step → writer over one record whose field v holds the payload.
     *
     * @param string $type flow step class
     * @param array $config flow step config
     * @return string the run's output
     */
    private function run_flow(string $type, array $config): string {
        $dataflow = new dataflow();
        $dataflow->name = 'record data';
        $dataflow->enabled = true;
        $dataflow->save();

        $reader = new step();
        $reader->name = 'reader';
        $reader->type = local\step\reader_json::class;
        $reader->config = Yaml::dump(['pathtojson' => 'in.json', 'arrayexpression' => '', 'arraysortexpression' => '']);
        $dataflow->add_step($reader);

        $flow = new step();
        $flow->name = 'flow';
        $flow->type = $type;
        $flow->config = Yaml::dump($config);
        $flow->depends_on([$reader]);
        $dataflow->add_step($flow);

        $writer = new step();
        $writer->name = 'writer';
        $writer->type = local\step\writer_stream::class;
        $writer->config = Yaml::dump(['format' => 'json', 'streamname' => 'out.json']);
        $writer->depends_on([$flow]);
        $dataflow->add_step($writer);

        ob_start();
        $engine = new engine(new dataflow($dataflow->id), false, false);
        file_put_contents($engine->resolve_path('in.json'), json_encode([['v' => self::PAYLOAD, 'to' => 'a@example.com']]));
        $engine->execute();
        $output = ob_get_clean();
        $this->assertEquals(engine::STATUS_FINALISED, $engine->status);
        return $output;
    }

    /**
     * The log step logs the value as it is.
     */
    public function test_log_message(): void {
        $this->resetAfterTest();
        $output = $this->run_flow(local\step\flow_log::class, ['level' => 'info', 'message' => 'Value: ${{ record.v }}']);
        $this->assertStringContainsString('Value: ' . self::PAYLOAD, $output);
        $this->assertStringNotContainsString('Value: 42', $output);
    }

    /**
     * The email step sends the value as it is, through both ways of referring to the record.
     */
    public function test_email_message(): void {
        $this->resetAfterTest();
        $sink = $this->redirectEmails();
        $this->run_flow(local\step\flow_email::class, [
            'to' => '${{ record.to }}',
            'name' => 'Someone',
            'subject' => 'S ${{ data.v }}',
            'message' => ['text' => 'M ${{ record.v }}', 'format' => FORMAT_PLAIN],
        ]);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame('a@example.com', $messages[0]->to);
        $this->assertSame('S ' . self::PAYLOAD, $messages[0]->subject);
        $this->assertStringContainsString('M ' . self::PAYLOAD, quoted_printable_decode($messages[0]->body));
        $this->assertStringNotContainsString('42', $messages[0]->subject);
    }

    /**
     * One template may refer to the record both ways, as before 5.0.0.
     */
    public function test_email_mixes_record_and_data(): void {
        $this->resetAfterTest();
        $sink = $this->redirectEmails();
        $this->run_flow(local\step\flow_email::class, [
            'to' => '${{ record.to }}',
            'name' => 'Someone',
            'subject' => 'To ${{ record.to }}, value ${{ data.v }}',
            'message' => ['text' => 'M ${{ data.to }} ${{ record.v }}', 'format' => FORMAT_PLAIN],
        ]);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame('To a@example.com, value ' . self::PAYLOAD, $messages[0]->subject);
        $this->assertStringContainsString('M a@example.com ' . self::PAYLOAD, quoted_printable_decode($messages[0]->body));
    }
}
