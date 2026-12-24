<?php

namespace AIVory\Monitor\Tests;

use AIVory\Monitor\Config;
use AIVory\Monitor\Transport\BackendConnection;
use AIVory\Monitor\Transport\Scrubber;
use PHPUnit\Framework\TestCase;

class AgentTest extends TestCase
{
    public function testModuleLoads(): void
    {
        $this->assertTrue(true);
    }

    public function testSecretsAreRemovedAndTheInputStays(): void
    {
        $input = [
            'message' => 'postgres://u:hunter2@h password=hunter2',
            'password' => 'hunter2',
            'vars' => ['x' => ['name' => 'api_key', 'type' => 'string', 'value' => 'hunter2']],
        ];

        $output = Scrubber::scrubPayload($input);

        $this->assertStringNotContainsString('hunter2', json_encode($output));
        $this->assertSame('hunter2', $input['password']);
    }

    public function testErrorCapturedDuringOutageArrivesLater(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        $connection = $this->connection($address);
        $connection->sendBreakpointHit('b1', ['note' => 'during-outage']);

        $this->assertFalse($connection->flush(0.2));

        // The agent has no threads, so the backend runs in its own process
        $script = '$s = stream_socket_server($argv[1]); $c = stream_socket_accept($s, 10);'
            . 'while (trim(fgets($c)) !== "") {} fwrite($c, "HTTP/1.1 101 Switching Protocols\r\n\r\n");'
            . '$r = \'{"type":"registered","payload":{}}\'; fwrite($c, chr(0x81) . chr(strlen($r)) . $r);'
            . 'while (!feof($c)) { fread($c, 8192); }';
        $backend = proc_open([PHP_BINARY, '-r', $script, 'tcp://' . $address], [], $pipes);
        usleep(500000);

        $this->assertTrue($connection->flush(5.0));

        $connection->disconnect();
        proc_terminate($backend);
    }

    public function testFlushWithDeadBackendReturnsFalseInTime(): void
    {
        $connection = $this->connection('127.0.0.1:1');
        $connection->sendBreakpointHit('b1', []);
        $start = microtime(true);

        $this->assertFalse($connection->flush(0.5));
        $this->assertLessThan(1.5, microtime(true) - $start);
    }

    private function connection(string $address): BackendConnection
    {
        return new BackendConnection(new Config(apiKey: 'test-key', backendUrl: "ws://{$address}/ws/agent"));
    }
}
