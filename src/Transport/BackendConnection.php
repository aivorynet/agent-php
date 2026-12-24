<?php

declare(strict_types=1);

namespace AIVory\Monitor\Transport;

use AIVory\Monitor\Config;
use AIVory\Monitor\Models\ExceptionData;
use AIVory\Monitor\Models\SnapshotData;

/**
 * WebSocket connection to the AIVory backend.
 */
class BackendConnection
{
    private const MAX_QUEUE = 100;
    private const MAX_BACKOFF = 60;
    private const CONNECT_TIMEOUT = 2.0;
    private const EXIT_TIMEOUT = 3.0;

    private Config $config;
    private $socket = null;
    private bool $connected = false;
    private bool $authenticated = false;
    private int $reconnectAttempts = 0;
    private string $agentId = '';
    /** @var array<string, callable> */
    private array $eventHandlers = [];
    /** @var string[] */
    private array $messageQueue = [];
    private bool $stopped = false;
    private float $nextAttemptAt = 0.0;
    private string $readBuffer = '';
    private ?float $exitDeadline = null;

    public function __construct(Config $config)
    {
        $this->config = $config;
        $this->agentId = $this->generateAgentId();
    }

    /**
     * Connects to the backend. A failed attempt does not block: the next one
     * runs when the agent is used again after the backoff time.
     */
    public function connect(): bool
    {
        $this->stopped = false;
        return $this->connected || $this->open(self::CONNECT_TIMEOUT);
    }

    private function open(float $timeout): bool
    {
        $deadline = microtime(true) + $timeout;

        try {
            $urlParts = parse_url($this->config->backendUrl);
            $scheme = $urlParts['scheme'] ?? 'wss';
            $host = $urlParts['host'] ?? 'api.aivory.net';
            $port = $urlParts['port'] ?? ($scheme === 'wss' ? 443 : 80);
            $path = $urlParts['path'] ?? '/ws/agent';

            $context = stream_context_create([
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ]
            ]);

            $address = ($scheme === 'wss' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
            $socket = @stream_socket_client($address, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);

            if ($socket === false) {
                if ($this->config->debug) {
                    echo "[AIVory Monitor] Connection failed: {$errstr} ({$errno})\n";
                }
                $this->scheduleReconnect();
                return false;
            }
            $this->socket = $socket;

            // Perform WebSocket handshake
            $key = base64_encode(random_bytes(16));
            $headers = [
                "GET {$path} HTTP/1.1",
                "Host: {$host}",
                "Upgrade: websocket",
                "Connection: Upgrade",
                "Sec-WebSocket-Key: {$key}",
                "Sec-WebSocket-Version: 13",
                "Authorization: Bearer {$this->config->apiKey}",
            ];

            @fwrite($this->socket, implode("\r\n", $headers) . "\r\n\r\n");

            $response = '';
            while (($headEnd = strpos($response, "\r\n\r\n")) === false) {
                $left = $deadline - microtime(true);
                if ($left <= 0 || feof($this->socket)) {
                    break;
                }
                stream_set_timeout($this->socket, (int) $left, (int) (fmod($left, 1.0) * 1000000));
                $chunk = @fread($this->socket, 1024);
                if ($chunk === false) {
                    break;
                }
                $response .= $chunk;
            }

            if ($headEnd === false || !str_contains(strtok($response, "\r\n") ?: '', '101')) {
                if ($this->config->debug) {
                    echo "[AIVory Monitor] WebSocket handshake failed\n";
                }
                $this->drop();
                return false;
            }

            stream_set_blocking($this->socket, false);
            $this->readBuffer = substr($response, $headEnd + 4);
            $this->connected = true;

            if ($this->config->debug) {
                echo "[AIVory Monitor] WebSocket connected\n";
            }

            $this->authenticate();
            return $this->connected;

        } catch (\Throwable $e) {
            if ($this->config->debug) {
                echo "[AIVory Monitor] Connection error: " . $e->getMessage() . "\n";
            }
            $this->drop();
            return false;
        }
    }

    /**
     * Disconnects from the backend. No reconnect follows.
     */
    public function disconnect(): void
    {
        $this->stopped = true;
        $this->close();

        if ($this->config->debug) {
            echo "[AIVory Monitor] Disconnected\n";
        }
    }

    /**
     * Waits until all queued messages are sent, at most $timeout seconds.
     *
     * @return bool False if messages are still queued.
     */
    public function flush(float $timeout = 3.0): bool
    {
        $deadline = microtime(true) + $timeout;
        // Try at once, do not wait for the backoff
        $this->nextAttemptAt = 0.0;

        while ($this->messageQueue !== []) {
            $left = $deadline - microtime(true);
            if ($this->stopped || $left <= 0) {
                return false;
            }
            if (!$this->connected && microtime(true) < $this->nextAttemptAt) {
                usleep((int) (min(0.05, $left) * 1000000));
                continue;
            }
            $this->poll(min(0.05, $left), min(self::CONNECT_TIMEOUT, $left));
        }

        return true;
    }

    /**
     * Starts the end of the process: from now on sends only queue, and
     * flushAtExit() has one time budget for all its calls.
     */
    public function beginExit(): void
    {
        $this->exitDeadline ??= microtime(true) + self::EXIT_TIMEOUT;
    }

    public function flushAtExit(): bool
    {
        $this->beginExit();
        return $this->flush(max(0.0, $this->exitDeadline - microtime(true)));
    }

    /**
     * Sends an exception to the backend.
     */
    public function sendException(ExceptionData $data): void
    {
        $payload = $data->jsonSerialize();
        $payload['agent_id'] = $this->agentId;
        $payload['environment'] = $this->config->environment;
        $payload['hostname'] = gethostname();

        $this->send('exception', $payload);
    }

    /**
     * Sends a snapshot to the backend.
     */
    public function sendSnapshot(SnapshotData $data): void
    {
        $payload = $data->jsonSerialize();
        $payload['agent_id'] = $this->agentId;

        $this->send('snapshot', $payload);
    }

    /**
     * Sends a breakpoint hit to the backend.
     *
     * @param array<string, mixed> $payload
     */
    public function sendBreakpointHit(string $breakpointId, array $payload): void
    {
        $payload['breakpoint_id'] = $breakpointId;
        $payload['agent_id'] = $this->agentId;

        $this->send('breakpoint_hit', $payload);
    }

    /**
     * Sends a heartbeat to keep the connection alive.
     */
    public function sendHeartbeat(): void
    {
        // A heartbeat must not take the place of an error in the queue
        $this->poll();
        if (!$this->authenticated) {
            return;
        }

        $this->send('heartbeat', [
            'timestamp' => time() * 1000,
            'agent_id' => $this->agentId,
            'metrics' => [
                'memory_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
            ]
        ]);
    }

    /**
     * Processes incoming messages (call periodically).
     */
    public function processMessages(): void
    {
        $this->poll();
    }

    /**
     * Reconnects if due, reads what is there and sends the queue.
     */
    private function poll(float $wait = 0.0, float $connectTimeout = self::CONNECT_TIMEOUT): void
    {
        if ($this->stopped) {
            return;
        }
        if (!$this->connected) {
            if (microtime(true) < $this->nextAttemptAt || !$this->open($connectTimeout)) {
                return;
            }
        }

        try {
            $read = [$this->socket];
            $write = $except = null;
            @stream_select($read, $write, $except, (int) $wait, (int) (fmod($wait, 1.0) * 1000000));
            // Always read: TLS can hold data that stream_select() does not see
            while (($chunk = @fread($this->socket, 65535)) !== false && $chunk !== '') {
                $this->readBuffer .= $chunk;
            }

            while ($this->connected && ($frame = $this->nextFrame()) !== null) {
                $this->handleMessage($frame);
            }

            if ($this->connected && feof($this->socket)) {
                $this->drop();
                return;
            }

            $this->sendQueued();
        } catch (\Throwable $e) {
            if ($this->config->debug) {
                echo "[AIVory Monitor] Connection error: " . $e->getMessage() . "\n";
            }
            $this->drop();
        }
    }

    // A message leaves the queue only after it was written.
    private function sendQueued(): void
    {
        while ($this->authenticated && $this->messageQueue !== []) {
            if (!$this->write($this->messageQueue[0])) {
                $this->drop();
                return;
            }
            array_shift($this->messageQueue);
        }
    }

    private function write(string $json): bool
    {
        if ($this->socket === null) {
            return false;
        }

        $frame = $this->encodeWebSocketFrame($json);
        $deadline = microtime(true) + 1.0;

        while ($frame !== '') {
            $written = @fwrite($this->socket, $frame);
            if ($written === false || microtime(true) >= $deadline) {
                return false;
            }
            $frame = (string) substr($frame, $written);
            if ($written === 0) {
                $read = $except = null;
                $write = [$this->socket];
                @stream_select($read, $write, $except, 0, 50000);
            }
        }

        return true;
    }

    private function close(): void
    {
        if ($this->socket !== null) {
            @fclose($this->socket);
            $this->socket = null;
        }

        $this->connected = false;
        $this->authenticated = false;
        $this->readBuffer = '';
    }

    private function drop(): void
    {
        $this->close();
        $this->scheduleReconnect();
    }

    /**
     * Registers an event handler.
     */
    public function on(string $event, callable $handler): void
    {
        $this->eventHandlers[$event] = $handler;
    }

    /**
     * Checks if connected and authenticated.
     */
    public function isConnected(): bool
    {
        return $this->connected && $this->authenticated;
    }

    private function send(string $type, array $payload): void
    {
        $json = $this->encode([
            'type' => $type,
            'payload' => Scrubber::scrubPayload($payload),
            'timestamp' => time() * 1000,
        ]);
        if ($json === null) {
            return;
        }

        $this->messageQueue[] = $json;
        if (count($this->messageQueue) > self::MAX_QUEUE) {
            array_shift($this->messageQueue);
        }

        if ($this->exitDeadline === null) {
            $this->poll();
        }
    }

    private function encode(array $message): ?string
    {
        $json = json_encode($message, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $json === false ? null : $json;
    }

    private function authenticate(): void
    {
        $payload = [
            'api_key' => $this->config->apiKey,
            'agent_id' => $this->agentId,
            'hostname' => gethostname(),
            'environment' => $this->config->environment,
            'runtime' => 'php',
            'runtime_version' => PHP_VERSION,
            'agent_version' => '0.2.0',
        ];

        if ($this->config->applicationName !== null) {
            $payload['application_name'] = $this->config->applicationName;
        }

        $message = [
            'type' => 'register',
            'payload' => $payload,
            'timestamp' => time() * 1000,
        ];

        $json = $this->encode($message);
        if ($json !== null && !$this->write($json)) {
            $this->drop();
        }
    }

    private function handleMessage(string $data): void
    {
        try {
            $message = json_decode($data, true);
            if (!is_array($message) || !isset($message['type'])) {
                return;
            }

            $type = $message['type'];
            $payload = $message['payload'] ?? [];

            if ($this->config->debug) {
                echo "[AIVory Monitor] Received: {$type}\n";
            }

            switch ($type) {
                case 'heartbeat_ack':
                    break;
                case 'registered':
                    $this->handleRegistered($payload);
                    break;
                case 'error':
                    $this->handleError($payload);
                    break;
                case 'set_breakpoint':
                    $this->emit('set_breakpoint', $payload);
                    break;
                case 'remove_breakpoint':
                    $this->emit('remove_breakpoint', $payload);
                    break;
            }
        } catch (\Throwable $e) {
            if ($this->config->debug) {
                echo "[AIVory Monitor] Error parsing message: " . $e->getMessage() . "\n";
            }
        }
    }

    private function handleRegistered(array $payload): void
    {
        $this->authenticated = true;
        $this->reconnectAttempts = 0;

        if (isset($payload['agent_id'])) {
            $this->agentId = $payload['agent_id'];
        }

        if ($this->config->debug) {
            echo "[AIVory Monitor] Agent registered\n";
        }
    }

    private function handleError(array $payload): void
    {
        $code = $payload['code'] ?? 'unknown';
        $message = $payload['message'] ?? 'Unknown error';

        echo "[AIVory Monitor] Backend error: {$code} - {$message}\n";

        if ($code === 'auth_error' || $code === 'invalid_api_key') {
            echo "[AIVory Monitor] Authentication failed, disabling reconnect\n";
            $this->disconnect();
        }
    }

    private function emit(string $event, mixed $data): void
    {
        if (isset($this->eventHandlers[$event])) {
            call_user_func($this->eventHandlers[$event], $data);
        }
    }

    private function scheduleReconnect(): void
    {
        $delay = min(2 ** min($this->reconnectAttempts, 6), self::MAX_BACKOFF);
        $this->reconnectAttempts++;
        $this->nextAttemptAt = microtime(true) + $delay;

        if ($this->config->debug) {
            echo "[AIVory Monitor] Reconnecting in {$delay}s (attempt {$this->reconnectAttempts})\n";
        }
    }

    private function generateAgentId(): string
    {
        return sprintf(
            '%s-%s-%d',
            gethostname(),
            bin2hex(random_bytes(4)),
            getmypid()
        );
    }

    private function encodeWebSocketFrame(string $payload): string
    {
        $length = strlen($payload);
        $frame = chr(0x81); // Text frame, FIN bit set

        if ($length <= 125) {
            $frame .= chr($length | 0x80); // Mask bit set
        } elseif ($length <= 65535) {
            $frame .= chr(126 | 0x80);
            $frame .= pack('n', $length);
        } else {
            $frame .= chr(127 | 0x80);
            $frame .= pack('J', $length);
        }

        // Generate masking key
        $mask = random_bytes(4);
        $frame .= $mask;

        // Apply mask to payload
        for ($i = 0; $i < $length; $i++) {
            $frame .= $payload[$i] ^ $mask[$i % 4];
        }

        return $frame;
    }

    /**
     * Takes the next text message from the read buffer.
     */
    private function nextFrame(): ?string
    {
        while (strlen($this->readBuffer) >= 2) {
            $byte2 = ord($this->readBuffer[1]);
            $opcode = ord($this->readBuffer[0]) & 0x0f;
            $masked = ($byte2 & 0x80) !== 0;
            $length = $byte2 & 0x7f;
            $offset = 2;

            if ($length === 126) {
                if (strlen($this->readBuffer) < 4) {
                    return null;
                }
                $length = unpack('n', substr($this->readBuffer, 2, 2))[1];
                $offset = 4;
            } elseif ($length === 127) {
                if (strlen($this->readBuffer) < 10) {
                    return null;
                }
                $length = unpack('J', substr($this->readBuffer, 2, 8))[1];
                $offset = 10;
            }

            $mask = '';
            if ($masked) {
                $mask = substr($this->readBuffer, $offset, 4);
                $offset += 4;
            }
            if (strlen($this->readBuffer) < $offset + $length) {
                return null;
            }

            $payload = (string) substr($this->readBuffer, $offset, $length);
            $this->readBuffer = (string) substr($this->readBuffer, $offset + $length);

            if ($masked) {
                for ($i = 0; $i < $length; $i++) {
                    $payload[$i] = $payload[$i] ^ $mask[$i % 4];
                }
            }

            if ($opcode === 0x8) {
                $this->drop();
                return null;
            }
            if ($opcode === 0x1) {
                return $payload;
            }
        }

        return null;
    }
}
