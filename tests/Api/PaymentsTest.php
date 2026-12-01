<?php

declare(strict_types=1);

namespace Kemo\Monri\Tests\Api;

use Kemo\Monri\Api\Payments;
use Kemo\Monri\Api\RequestSigner;
use Kemo\Monri\Config;
use Kemo\Monri\Environment;
use Kemo\Monri\Exception\ApiException;
use Kemo\Monri\Exception\MonriException;
use Kemo\Monri\Http\HttpClientInterface;
use Kemo\Monri\Model\Payment;
use Kemo\Monri\Model\PaymentStatus;
use PHPUnit\Framework\TestCase;

final class PaymentsTest extends TestCase
{
    private Config $config;
    private RequestSigner $signer;

    protected function setUp(): void
    {
        $this->config = new Config('key', 'token', Environment::Test);
        $this->signer = new RequestSigner($this->config);
    }

    public function testCreate(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn([
            'status' => 200,
            'body' => json_encode([
                'id' => 'pay_123',
                'client_secret' => 'cs_secret',
                'status' => 'approved',
            ]),
            'headers' => [],
        ]);

        $payments = new Payments($this->config, $httpClient, $this->signer);
        $result = $payments->create([
            'order_number' => 'ORD-001',
            'amount' => 5000,
            'currency' => 'EUR',
            'order_info' => 'GOD Club membership',
        ]);

        $this->assertInstanceOf(Payment::class, $result);
        $this->assertSame('pay_123', $result->id);
        $this->assertSame('cs_secret', $result->clientSecret);
        $this->assertSame('approved', $result->status);
    }

    public function testCreateSendsWp3AuthHeader(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->once())
            ->method('post')
            ->with(
                $this->stringContains('/v2/payment/new'),
                $this->anything(),
                $this->callback(fn ($headers) => str_starts_with($headers['Authorization'] ?? '', 'WP3-v2.1 ')),
            )
            ->willReturn([
                'status' => 200,
                'body' => json_encode(['id' => 'p1', 'client_secret' => 's', 'status' => 'approved']),
                'headers' => [],
            ]);

        $payments = new Payments($this->config, $httpClient, $this->signer);
        $payments->create(['order_number' => 'ORD-1', 'amount' => 100, 'currency' => 'EUR', 'order_info' => 'test']);
    }

    public function testCreateThrowsOnApiError(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willThrowException(
            new ApiException(422, '{"status":"invalid-request","message":"order_info required"}'),
        );

        $payments = new Payments($this->config, $httpClient, $this->signer);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        $payments->create(['order_number' => 'ORD-1', 'amount' => 100, 'currency' => 'EUR', 'order_info' => 'test']);
    }

    /**
     * A proxy or WAF can return an HTML error page with a 200, which used to
     * escape as a bare \JsonException - outside the MonriException hierarchy.
     */
    public function testStatusThrowsMonriExceptionOnNonJsonBody(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn([
            'status' => 200,
            'body' => '<html><body>502 Bad Gateway</body></html>',
            'headers' => [],
        ]);

        $payments = new Payments($this->config, $httpClient, $this->signer);

        $this->expectException(MonriException::class);
        $payments->status('pay-123');
    }

    public function testCreateThrowsMonriExceptionOnTruncatedBody(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn([
            'status' => 200,
            'body' => '{"id":"pay-1","status":"appro',
            'headers' => [],
        ]);

        $payments = new Payments($this->config, $httpClient, $this->signer);

        $this->expectException(MonriException::class);
        $payments->create(['order_number' => 'ORD-1', 'amount' => 100, 'currency' => 'EUR', 'order_info' => 'test']);
    }

    public function testCreateRejectsOverlongOrderInfoBeforeNetworkCall(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('post');

        $payments = new Payments($this->config, $httpClient, $this->signer);

        $this->expectException(MonriException::class);
        $this->expectExceptionMessage('order_info must be 3-100 characters');
        $payments->create([
            'order_number' => 'ORD-1',
            'amount' => 100,
            'currency' => 'EUR',
            'order_info' => str_repeat('x', 101),
        ]);
    }

    public function testCreateRejectsTooShortOrderInfo(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('post');

        $payments = new Payments($this->config, $httpClient, $this->signer);

        $this->expectException(MonriException::class);
        $payments->create(['order_number' => 'ORD-1', 'amount' => 100, 'currency' => 'EUR', 'order_info' => 'ab']);
    }

    public function testCreateRejectsOverlongOrderNumber(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('post');

        $payments = new Payments($this->config, $httpClient, $this->signer);

        $this->expectException(MonriException::class);
        $this->expectExceptionMessage('order_number must be 1-40 characters');
        $payments->create([
            'order_number' => str_repeat('x', 41),
            'amount' => 100,
            'currency' => 'EUR',
            'order_info' => 'test',
        ]);
    }

    public function testCreateRejectsNonPositiveAmount(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('post');

        $payments = new Payments($this->config, $httpClient, $this->signer);

        $this->expectException(MonriException::class);
        $this->expectExceptionMessage('amount must be a positive integer');
        $payments->create(['order_number' => 'ORD-1', 'amount' => 0, 'currency' => 'EUR', 'order_info' => 'test']);
    }

    public function testCreateAcceptsUuidOrderNumber(): void
    {
        // Verified against ipgtest.monri.com: hyphenated UUIDs are accepted
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn([
            'status' => 200,
            'body' => json_encode(['id' => 'p1', 'client_secret' => 's', 'status' => 'approved']),
            'headers' => [],
        ]);

        $payments = new Payments($this->config, $httpClient, $this->signer);
        $result = $payments->create([
            'order_number' => '0f8fad5b-d9cb-469f-a165-70867728950e',
            'amount' => 100,
            'currency' => 'EUR',
            'order_info' => 'test',
        ]);

        $this->assertSame('approved', $result->status);
    }

    public function testDefaultTransactionTypeIsPurchase(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->once())
            ->method('post')
            ->with(
                $this->anything(),
                $this->callback(
                    fn (string $body) => (json_decode($body, true)['transaction_type'] ?? '') === 'purchase',
                ),
                $this->anything(),
            )
            ->willReturn([
                'status' => 200,
                'body' => json_encode(['id' => 'p1', 'client_secret' => 's', 'status' => 'approved']),
                'headers' => [],
            ]);

        $payments = new Payments($this->config, $httpClient, $this->signer);
        $payments->create(['order_number' => 'ORD-1', 'amount' => 100, 'currency' => 'EUR', 'order_info' => 'test']);
    }

    public function testUpdate(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn([
            'status' => 200,
            'body' => json_encode([
                'id' => 'pay_123',
                'client_secret' => 'cs_secret',
                'status' => 'approved',
            ]),
            'headers' => [],
        ]);

        $payments = new Payments($this->config, $httpClient, $this->signer);
        $result = $payments->update('pay_123', ['amount' => 2000]);

        $this->assertInstanceOf(Payment::class, $result);
    }

    public function testStatus(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn([
            'status' => 200,
            'body' => json_encode([
                'status' => 'approved',
                'payment_status' => 'completed',
                'client_secret' => 'cs_secret',
                'payment_result' => [
                    'currency' => 'EUR',
                    'amount' => 5000,
                    'order_number' => 'ORD-001',
                    'created_at' => '2026-03-08T12:00:00Z',
                    'status' => 'approved',
                    'transaction_type' => 'purchase',
                ],
            ]),
            'headers' => [],
        ]);

        $payments = new Payments($this->config, $httpClient, $this->signer);
        $result = $payments->status('pay_123');

        $this->assertInstanceOf(PaymentStatus::class, $result);
        $this->assertSame('approved', $result->status);
        $this->assertSame('completed', $result->paymentStatus);
        $this->assertNotNull($result->result);
        $this->assertSame(5000, $result->result->amount);
        $this->assertSame('EUR', $result->result->currency);
    }

    /** The shape ipgtest gave on 2026-12-01 for a session that waits for the card. */
    public function testStatusOfAnUnpaidSessionIsNotApproved(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn([
            'status' => 200,
            'body' => json_encode([
                'status' => 'approved',
                'payment_status' => 'payment_method_required',
                'client_secret' => 'cs_secret',
                'payment_result' => [
                    'currency' => 'BAM',
                    'amount' => 100,
                    'order_number' => 'ORD-001',
                    'created_at' => '2026-12-01T17:31:25+01:00',
                    'status' => 'action-required',
                    'transaction_type' => 'purchase',
                    'payment_method' => null,
                    'response_message' => 'Action required',
                ],
            ]),
            'headers' => [],
        ]);

        $result = (new Payments($this->config, $httpClient, $this->signer))->status('cs_secret')->result;

        $this->assertNotNull($result);
        $this->assertNull($result->responseCode);
        $this->assertFalse($result->isApproved());
    }

    public function testAnAmountAsADigitStringIsRead(): void
    {
        $result = PaymentStatus::fromArray([
            'status' => 'approved',
            'payment_status' => 'executed',
            'client_secret' => 'cs',
            'payment_result' => [
                'currency' => 'BAM',
                'amount' => '1000',
                'order_number' => 'ORD-001',
                'created_at' => '2026-12-01T17:31:25+01:00',
                'status' => 'approved',
                'transaction_type' => 'purchase',
                'response_code' => '0000',
            ],
        ])->result;

        $this->assertSame(1000, $result?->amount);
    }

    public function testInvalidUtf8InTheParametersThrowsMonriException(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('post');

        $this->expectException(MonriException::class);
        $this->expectExceptionMessage('cannot be encoded as JSON');
        (new Payments($this->config, $httpClient, $this->signer))->create(['order_info' => "Pjesma za \xE8ika"]);
    }

    /** An answer of an unexpected shape throws MonriException, which callers catch, never a TypeError. */
    public function testAnAnswerOfAnotherShapeThrowsMonriException(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn([
            'status' => 200,
            'body' => json_encode([
                'status' => 'approved',
                'client_secret' => 'cs',
                'payment_result' => ['amount' => 'ten'],
            ]),
            'headers' => [],
        ]);

        $this->expectException(MonriException::class);
        $this->expectExceptionMessage('payment_status');
        (new Payments($this->config, $httpClient, $this->signer))->status('cs');
    }

    public function testStatusIsApprovedOnlyWithResponseCode0000(): void
    {
        $status = fn (array $extra) => PaymentStatus::fromArray([
            'status' => 'approved',
            'payment_status' => 'executed',
            'client_secret' => 'cs',
            'payment_result' => $extra + [
                'currency' => 'BAM',
                'amount' => 100,
                'order_number' => 'ORD-001',
                'created_at' => '2026-12-01T17:31:25+01:00',
                'status' => 'approved',
                'transaction_type' => 'purchase',
            ],
        ])->result;

        $this->assertTrue($status(['response_code' => '0000'])?->isApproved());
        $this->assertSame('0000', $status(['response_code' => '0000'])?->responseCode);
        $this->assertFalse($status([])?->isApproved());
        $this->assertFalse($status(['response_code' => '0005'])?->isApproved());
        $this->assertFalse($status(['status' => 'declined', 'response_code' => '0000'])?->isApproved());
    }

    public function testInvalidPaymentSession(): void
    {
        $invalid = fn (int $code, string $body) => (new ApiException($code, $body))->isInvalidPaymentSession();

        $this->assertTrue($invalid(400, '{"status":"invalid-request","message":"invalid payment session"}'));
        $this->assertFalse($invalid(400, '{"status":"invalid-request","message":"order_info required"}'));
        $this->assertFalse($invalid(404, '{"message":"invalid payment session"}'));
        $this->assertFalse($invalid(400, 'not json'));
    }

    public function testStatusUsesUrlEncodedId(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->once())
            ->method('get')
            ->with($this->stringContains(rawurlencode('pay/special')))
            ->willReturn([
                'status' => 200,
                'body' => json_encode([
                    'status' => 'approved',
                    'payment_status' => 'completed',
                    'client_secret' => 'cs',
                ]),
                'headers' => [],
            ]);

        $payments = new Payments($this->config, $httpClient, $this->signer);
        $payments->status('pay/special');
    }
}
