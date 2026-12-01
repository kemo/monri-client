<?php

declare(strict_types=1);

namespace Kemo\Monri\Model;

final class PaymentResult
{
    public function __construct(
        public readonly string $currency,
        public readonly int $amount,
        public readonly string $orderNumber,
        public readonly string $createdAt,
        public readonly string $status,
        public readonly string $transactionType,
        public readonly ?string $paymentMethod = null,
        public readonly ?string $responseMessage = null,
        public readonly ?string $responseCode = null,
    ) {
    }

    /**
     * True only for a paid transaction: status "approved" with response code "0000". A session that waits for the
     * card answers "action-required" and has no response code.
     */
    public function isApproved(): bool
    {
        return $this->status === 'approved' && $this->responseCode === '0000';
    }

    /**
     * @param array<string, mixed> $data
     * @throws \Kemo\Monri\Exception\MonriException when a field is missing or of the wrong type
     */
    public static function fromArray(array $data): self
    {
        return new self(
            currency: Fields::string($data, 'currency', 'payment result'),
            amount: Fields::int($data, 'amount', 'payment result'),
            orderNumber: Fields::string($data, 'order_number', 'payment result'),
            createdAt: Fields::string($data, 'created_at', 'payment result'),
            status: Fields::string($data, 'status', 'payment result'),
            transactionType: Fields::string($data, 'transaction_type', 'payment result'),
            paymentMethod: Fields::optionalString($data, 'payment_method'),
            responseMessage: Fields::optionalString($data, 'response_message'),
            responseCode: Fields::optionalString($data, 'response_code'),
        );
    }
}
