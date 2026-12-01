<?php

declare(strict_types=1);

namespace Kemo\Monri\Http;

/**
 * The headers of one request: the defaults of the client, then the caller's, which replace a default of the same
 * name in any case. Transactions send XML and must not also send the JSON defaults.
 *
 * @internal
 */
final class RequestHeaders
{
    /**
     * @param array<string, string> $headers the caller's headers
     * @return array<string, string>
     */
    public static function merge(bool $hasBody, array $headers): array
    {
        $merged = ['accept' => ['Accept', 'application/json'], 'user-agent' => ['User-Agent', 'MonriClient/PHP 1.0']];
        if ($hasBody) {
            $merged['content-type'] = ['Content-Type', 'application/json'];
        }
        foreach ($headers as $name => $value) {
            $merged[strtolower($name)] = [$name, $value];
        }

        return array_column($merged, 1, 0);
    }
}
