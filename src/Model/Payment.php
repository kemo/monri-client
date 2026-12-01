<?php

declare(strict_types=1);

namespace Kemo\Monri\Model;

final class Payment
{
    public function __construct(
        public readonly string $id,
        public readonly string $clientSecret,
        public readonly string $status,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @throws \Kemo\Monri\Exception\MonriException when a field is missing or of the wrong type
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: Fields::string($data, 'id', 'payment'),
            clientSecret: Fields::string($data, 'client_secret', 'payment'),
            status: Fields::string($data, 'status', 'payment'),
        );
    }
}
