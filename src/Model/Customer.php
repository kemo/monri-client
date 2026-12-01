<?php

declare(strict_types=1);

namespace Kemo\Monri\Model;

final class Customer
{
    /** @param array<string, mixed>|null $metadata */
    public function __construct(
        public readonly string $uuid,
        public readonly ?string $merchantCustomerId,
        public readonly ?string $email,
        public readonly ?string $name,
        public readonly ?string $phone,
        public readonly string $status,
        public readonly ?string $description = null,
        public readonly ?string $city = null,
        public readonly ?string $country = null,
        public readonly ?string $zipCode = null,
        public readonly ?string $address = null,
        public readonly ?array $metadata = null,
        public readonly ?string $createdAt = null,
        public readonly ?string $updatedAt = null,
        public readonly ?string $deletedAt = null,
        public readonly bool $deleted = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @throws \Kemo\Monri\Exception\MonriException when a field is missing or of the wrong type
     */
    public static function fromArray(array $data): self
    {
        return new self(
            uuid: Fields::string($data, 'uuid', 'customer'),
            merchantCustomerId: Fields::optionalString($data, 'merchant_customer_id'),
            email: Fields::optionalString($data, 'email'),
            name: Fields::optionalString($data, 'name'),
            phone: Fields::optionalString($data, 'phone'),
            status: Fields::string($data, 'status', 'customer'),
            description: Fields::optionalString($data, 'description'),
            city: Fields::optionalString($data, 'city'),
            country: Fields::optionalString($data, 'country'),
            zipCode: Fields::optionalString($data, 'zip_code'),
            address: Fields::optionalString($data, 'address'),
            metadata: Fields::optionalObject($data, 'metadata'),
            createdAt: Fields::optionalString($data, 'created_at'),
            updatedAt: Fields::optionalString($data, 'updated_at'),
            deletedAt: Fields::optionalString($data, 'deleted_at'),
            deleted: !empty($data['deleted']),
        );
    }
}
