<?php

declare(strict_types=1);

namespace KiwiKV\Tests;

final class FakeServer
{
    public readonly string $url;
    private readonly string $dir;
    /** @var resource */
    private $process;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/kiwikv-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->url = "http://$address";
        $log = ['file', "$this->dir/log", 'a'];
        $this->process = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/fake-server.php'], [1 => $log, 2 => $log], $pipes, null, ['FAKE_DIR' => $this->dir] + getenv());
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', (int) parse_url($this->url, PHP_URL_PORT)); ++$i) {
            usleep(20_000);
        }
    }

    /** The answers to give, in order; the last one repeats. @param array{int, array<string, string>, string} ...$answers */
    public function answer(array ...$answers): void
    {
        @unlink("$this->dir/calls");
        file_put_contents("$this->dir/answers", json_encode(array_map(static fn ($a) => [$a[0], (object) $a[1], base64_encode($a[2])], $answers)));
    }

    /** @return list<array{method: string, path: string, headers: array<string, string>, body: string}> */
    public function calls(): array
    {
        $lines = is_file("$this->dir/calls") ? file("$this->dir/calls") : [];

        return array_map(static function (string $line): array {
            $call = json_decode($line, true);
            $call['body'] = base64_decode($call['body']);

            return $call;
        }, $lines);
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        array_map(unlink(...), glob("$this->dir/*"));
        rmdir($this->dir);
    }
}
