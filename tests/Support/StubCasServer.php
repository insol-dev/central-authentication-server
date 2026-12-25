<?php

namespace CasSystem\LaravelClient\Tests\Support;

/**
 * Runs stub-cas-server.php on a free port of 127.0.0.1.
 */
final class StubCasServer
{
    const CLIENT_ID = 'test-client';
    const CLIENT_SECRET = 'test-client-secret-xyzzy';

    private $process;
    private $port;
    private $dir;

    public static function start(): self
    {
        $server = new self();
        register_shutdown_function([$server, 'stop']);

        return $server;
    }

    private function __construct()
    {
        $this->dir = Files::makeTempDir('cas-stub');
        mkdir($this->dir . '/tokens');

        $this->port = self::freePort();

        $command = 'exec ' . escapeshellarg(PHP_BINARY)
            . ' -S 127.0.0.1:' . $this->port
            . ' ' . escapeshellarg(__DIR__ . '/stub-cas-server.php');

        $this->process = proc_open($command, [
            ['file', '/dev/null', 'r'],
            ['file', $this->dir . '/server.log', 'a'],
            ['file', $this->dir . '/server.log', 'a'],
        ], $pipes, $this->dir, [
            'CAS_STUB_DIR' => $this->dir,
            'CAS_STUB_CLIENT_ID' => self::CLIENT_ID,
            'CAS_STUB_CLIENT_SECRET' => self::CLIENT_SECRET,
            'PATH' => getenv('PATH'),
        ]);

        for ($i = 0; @file_get_contents($this->url() . '/ready') === false; $i++) {
            if ($i === 100) {
                throw new \RuntimeException('The stub server did not start: ' . file_get_contents($this->dir . '/server.log'));
            }

            usleep(50000);
        }
    }

    public function stop()
    {
        if ($this->process) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
            Files::remove($this->dir);
        }
    }

    public function url(): string
    {
        return 'http://127.0.0.1:' . $this->port;
    }

    /** An address nobody listens on. */
    public static function unreachableUrl(): string
    {
        return 'http://127.0.0.1:' . self::freePort();
    }

    public function reset()
    {
        array_map('unlink', glob($this->dir . '/tokens/*'));
        file_put_contents($this->dir . '/requests.log', '');
    }

    /**
     * A fresh token that stands for this user.
     */
    public function issueToken(array $user = []): string
    {
        return $this->issueTokenWithReply(200, json_encode([
            'valid' => true,
            'user' => $user + ['id' => 7, 'username' => 'jane', 'email' => 'jane@example.com'],
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 28800),
        ]));
    }

    /**
     * A fresh token that gets exactly this answer, for replies that One System
     * should never send.
     */
    public function issueTokenWithReply(int $status, string $body, array $headers = []): string
    {
        // Shaped like a JWT.
        $token = 'eyJhbGciOiJIUzI1NiJ9.' . bin2hex(random_bytes(24)) . '.' . bin2hex(random_bytes(16));

        file_put_contents(
            $this->dir . '/tokens/' . hash('sha256', $token),
            json_encode(['status' => $status, 'body' => $body, 'headers' => $headers])
        );

        return $token;
    }

    /**
     * The requests received since the last reset.
     */
    public function requests(string $path): array
    {
        $lines = file($this->dir . '/requests.log', FILE_IGNORE_NEW_LINES);

        return array_values(array_filter(array_map(function ($line) {
            return json_decode($line, true);
        }, $lines), function ($request) use ($path) {
            return $request['path'] === $path;
        }));
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
