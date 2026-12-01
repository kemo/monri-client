<?php

declare(strict_types=1);

namespace Kemo\Monri\Model;

final class PaymentMethod
{
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly ?string $maskedPan = null,
        public readonly ?string $expirationDate = null,
        public readonly ?string $keepUntil = null,
        public readonly ?string $token = null,
        public readonly ?string $customerUuid = null,
        public readonly bool $expired = false,
        public readonly ?string $createdAt = null,
        public readonly ?string $updatedAt = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @throws \Kemo\Monri\Exception\MonriException when a field is missing or of the wrong type
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: Fields::string($data, 'id', 'payment method'),
            status: Fields::string($data, 'status', 'payment method'),
            maskedPan: Fields::optionalString($data, 'masked_pan'),
            expirationDate: Fields::optionalString($data, 'expiration_date'),
            keepUntil: Fields::optionalString($data, 'keep_until'),
            token: Fields::optionalString($data, 'token'),
            customerUuid: Fields::optionalString($data, 'customer_uuid'),
            expired: !empty($data['expired']),
            createdAt: Fields::optionalString($data, 'created_at'),
            updatedAt: Fields::optionalString($data, 'updated_at'),
        );
    }
}
