<?php

namespace Tests;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

/** The service as its own process, started the way the image starts it. For what one PHP process cannot show. */
final class Server
{
    public readonly string $url;

    private readonly Process $process;

    /** @param  array<string, string>  $env */
    public function __construct(array $env = [])
    {
        $port = random_int(20_000, 30_000);
        $this->url = "http://127.0.0.1:{$port}";
        $this->process = self::process($env + ['PORT' => (string) $port]);
        $this->process->start();

        for ($i = 0; $i < 100 && $this->get('/healthz')['status'] !== 200; $i++) {
            Assert::assertTrue($this->process->isRunning(), $this->output());
            usleep(50_000);
        }
    }

    /**
     * Starts the service with settings it must refuse.
     *
     * @param  array<string, string|false>  $env  false removes a variable
     * @return array{int, string} exit code and output
     */
    public static function refuse(array $env): array
    {
        $process = self::process($env);
        $process->setTimeout(10)->run();

        return [(int) $process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
    }

    public function stop(): int
    {
        $this->process->signal(SIGTERM);

        return $this->wait();
    }

    public function terminate(): void
    {
        $this->process->signal(SIGTERM);
    }

    public function wait(): int
    {
        return $this->process->wait();
    }

    public function output(): string
    {
        return $this->process->getOutput().$this->process->getErrorOutput();
    }

    /** @return array{status: int, type: string, body: string, seconds: float} */
    public function get(string $path): array
    {
        return $this->send([[$path, null]])[0];
    }

    /**
     * @param  string|array<string, mixed>  $body
     * @return array{status: int, type: string, body: string, seconds: float}
     */
    public function post(string $path, string|array $body): array
    {
        return $this->send([[$path, $body]])[0];
    }

    /**
     * Sends all requests at the same moment.
     *
     * @param  non-empty-list<array{string, string|array<string, mixed>|null}>  $requests  path and body
     * @param  ?callable(): void  $meanwhile  runs once, 0.3 seconds after the start
     * @return non-empty-list<array{status: int, type: string, body: string, seconds: float}>
     */
    public function send(array $requests, ?callable $meanwhile = null): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($requests as [$path, $body]) {
            $handles[] = $handle = curl_init($this->url.$path);
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
            if ($body !== null) {
                curl_setopt($handle, CURLOPT_POSTFIELDS, is_array($body) ? (string) json_encode($body) : $body);
                curl_setopt($handle, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            }
            curl_multi_add_handle($multi, $handle);
        }

        $start = microtime(true);
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
            if ($meanwhile && microtime(true) - $start > 0.3) {
                $meanwhile();
                $meanwhile = null;
            }
        } while ($running);

        return array_map(fn ($handle) => [
            'status' => curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'type' => (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE),
            'body' => (string) curl_multi_getcontent($handle),
            'seconds' => curl_getinfo($handle, CURLINFO_TOTAL_TIME),
        ], $handles);
    }

    /** @param  array<string, string|false>  $env */
    private static function process(array $env): Process
    {
        return new Process(
            ['php', 'artisan', 'app:start', '--', '/usr/local/bin/frankenphp', 'run', '--config', 'Caddyfile'],
            dirname(__DIR__),
            $env + ['APP_ENV' => 'dev', 'DATABASE_URL_FILE' => TestDatabase::shared()->urlFile('app')],
            timeout: null,
        );
    }
}
