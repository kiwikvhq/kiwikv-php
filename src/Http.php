<?php

declare(strict_types=1);

namespace KiwiKV;

/**
 * Calls over ext-curl, keeping the connection open between them.
 *
 * @internal
 */
final class Http
{
    private ?\CurlHandle $curl = null;

    public function __construct(private readonly string $baseUrl, private readonly int $timeout)
    {
    }

    /**
     * @param array<string, string> $headers
     * @param string|resource|null  $body
     */
    public function send(string $method, string $path, array $headers, mixed $body = null, ?int $size = null): Response
    {
        $lines = ['Expect:', 'User-Agent: kiwikv-php/' . KiwiKV::VERSION];
        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n\0]/', $name . $value)) {
                throw new \InvalidArgumentException("$name must be on one line");
            }
            $lines[] = "$name: $value";
        }

        $status = 0;
        $got = [];
        $options = [
            CURLOPT_URL => $this->baseUrl . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SUPPRESS_CONNECT_HEADERS => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            // Gives up when nothing moves for this long, however big the value is.
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => $this->timeout,
            CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$status, &$got): int {
                if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
                    [$status, $got] = [(int) $m[1], []];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $got[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ];
        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        if (is_resource($body)) {
            $options += [CURLOPT_UPLOAD => true, CURLOPT_INFILESIZE => $size ?? -1, CURLOPT_READFUNCTION => static fn ($_, $__, int $length): string => (string) fread($body, $length)];
        } elseif ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        $this->curl ??= curl_init();
        curl_reset($this->curl); // keeps the connection
        curl_setopt_array($this->curl, $options + [CURLOPT_HTTPHEADER => $lines]);
        $text = curl_exec($this->curl);
        if ($text === false) {
            throw new NetworkError(curl_error($this->curl), curl_errno($this->curl));
        }

        return new Response($status, $got, (string) $text);
    }
}
