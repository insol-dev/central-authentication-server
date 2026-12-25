<?php

namespace CasSystem\LaravelClient\Tests\Support;

/**
 * Runs tls-server.php on a free port of 127.0.0.1: One System with a certificate
 * that anybody could have made.
 */
final class TlsServer
{
    private $process;
    private $dir;
    private $port;

    public function __construct()
    {
        $this->dir = Files::makeTempDir('cas-tls');

        $command = 'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/tls-server.php') . ' ' . escapeshellarg($this->dir);
        $log = ['file', $this->dir . '/server.log', 'a'];
        $this->process = proc_open($command, [['file', '/dev/null', 'r'], $log, $log], $pipes, $this->dir);

        for ($i = 0; ! is_file($this->dir . '/port'); $i++) {
            if ($i === 100) {
                throw new \RuntimeException('The TLS server did not start: ' . file_get_contents($this->dir . '/server.log'));
            }

            usleep(50000);
        }

        $this->port = file_get_contents($this->dir . '/port');
    }

    public function url(): string
    {
        return 'https://127.0.0.1:' . $this->port;
    }

    public function stop()
    {
        proc_terminate($this->process);
        proc_close($this->process);
        Files::remove($this->dir);
    }
}
