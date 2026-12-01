<?php

declare(strict_types=1);

namespace Kemo\Monri\Exception;

final class ApiException extends MonriException
{
    /** @param array<string, list<string>> $responseHeaders */
    public function __construct(
        public readonly int $statusCode,
        public readonly string $responseBody,
        public readonly array $responseHeaders = [],
        string $message = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            $message ?: "Monri API error (HTTP {$statusCode})",
            $statusCode,
            $previous,
        );
    }

    /** @return array<string, mixed> */
    public function decodedBody(): array
    {
        try {
            $decoded = json_decode($this->responseBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        // A body such as "oops" or [1, 2] has no named fields.
        if (!\is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Monri answers 400 "invalid payment session" for a payment session it does not know, or one that expired
     * before it was paid.
     */
    public function isInvalidPaymentSession(): bool
    {
        $message = $this->decodedBody()['message'] ?? null;

        return $this->statusCode === 400
            && \is_string($message)
            && stripos($message, 'invalid payment session') !== false;
    }
}
