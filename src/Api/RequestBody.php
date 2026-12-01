<?php

declare(strict_types=1);

namespace Kemo\Monri\Api;

use Kemo\Monri\Exception\MonriException;

/**
 * Encodes request parameters as JSON. Invalid UTF-8 (a Latin-2 name from an old database, for example) raises a
 * MonriException, inside this library's exception hierarchy, instead of a bare \JsonException.
 *
 * @internal
 */
final class RequestBody
{
    /**
     * @param array<mixed> $params
     * @throws MonriException
     */
    public static function json(array $params): string
    {
        try {
            return json_encode($params, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new MonriException('The request parameters cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
    }
}
