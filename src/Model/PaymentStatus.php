<?php

declare(strict_types=1);

namespace Kemo\Monri\Model;

final class PaymentStatus
{
    public function __construct(
        public readonly string $status,
        public readonly string $paymentStatus,
        public readonly string $clientSecret,
        public readonly ?PaymentResult $result = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @throws \Kemo\Monri\Exception\MonriException when a field is missing or of the wrong type
     */
    public static function fromArray(array $data): self
    {
        $result = Fields::optionalObject($data, 'payment_result');

        return new self(
            status: Fields::string($data, 'status', 'payment status'),
            paymentStatus: Fields::string($data, 'payment_status', 'payment status'),
            clientSecret: Fields::string($data, 'client_secret', 'payment status'),
            result: $result === null ? null : PaymentResult::fromArray($result),
        );
    }
}
