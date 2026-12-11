<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;
use RuntimeException;

/** Sends bounded Public API requests to the configured TLY Pay HTTPS Origin. */
final class CurlTransport
{
    private const MAX_RESPONSE_BYTES = 65536;

    public function __construct(private string $origin, private int $timeoutSecs = 20)
    {
        if (ReleaseConfig::origin($origin) === null || $timeoutSecs < 1) {
            throw new InvalidArgumentException('Invalid Public API Origin');
        }
    }

    /** Whether a request may leave: GET or POST to a lowercase `/v1/` path without dot segments or query. */
    public static function validRequest(string $method, string $path): bool
    {
        return in_array($method, ['GET', 'POST'], true)
            && preg_match('~\A/v1/[a-z0-9_-]+(?:/[a-z0-9_-]+)*\z~D', $path) === 1;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, retry_after_secs: ?int}
     */
    public function __invoke(string $method, string $path, array $headers, ?string $body): array
    {
        if (!self::validRequest($method, $path)) {
            throw new InvalidArgumentException('Invalid Public API request path');
        }
        $httpHeaders = [];
        foreach ($headers as $name => $value) {
            if (preg_match('/\A[A-Za-z0-9-]+\z/D', $name) !== 1
                || preg_match('/\A[\x20-\x7e]*\z/D', $value) !== 1) {
                throw new InvalidArgumentException('Invalid Public API request header');
            }
            $httpHeaders[] = $name . ': ' . $value;
        }
        $curl = curl_init($this->origin . $path);
        if ($curl === false) {
            throw new RuntimeException('Unable to initialize Public API request');
        }
        $responseBody = '';
        $retryAfter = null;
        try {
            $options = [
                CURLOPT_HTTPHEADER => $httpHeaders,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => min(5, $this->timeoutSecs),
                CURLOPT_TIMEOUT => $this->timeoutSecs,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
                    if (preg_match('/\Aretry-after:\s*(.{1,100}?)\s*\z/i', $line, $parts) === 1) {
                        $value = trim($parts[1]);
                        $date = strtotime($value);
                        $retryAfter = ctype_digit($value) ? min(86400, (int) $value)
                            : ($date === false ? null : max(0, $date - time()));
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody): int {
                    if (strlen($responseBody) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        return 0;
                    }
                    $responseBody .= $chunk;
                    return strlen($chunk);
                },
            ];
            if ($method === 'POST') {
                $options[CURLOPT_POST] = true;
                if ($body !== null) {
                    $options[CURLOPT_POSTFIELDS] = $body;
                }
            } else {
                $options[CURLOPT_HTTPGET] = true;
            }
            if (!curl_setopt_array($curl, $options)) {
                throw new RuntimeException('Unable to configure Public API request');
            }
            if (!curl_exec($curl)) {
                throw new RuntimeException('Public API transport failed');
            }
            return [
                'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
                'body' => $responseBody,
                'retry_after_secs' => $retryAfter,
            ];
        } finally {
            curl_close($curl);
        }
    }
}
