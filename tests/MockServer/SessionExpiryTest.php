<?php

declare(strict_types=1);

namespace Kemo\Monri\Tests\MockServer;

use Kemo\Monri\Config;
use Kemo\Monri\Environment;
use Kemo\Monri\Exception\ApiException;
use Kemo\Monri\Http\CurlHttpClient;
use Kemo\Monri\MonriClient;
use PHPUnit\Framework\TestCase;

/** An unpaid session expires after MONRI_MOCK_SESSION_MINUTES (0 here) with 400 "invalid payment session". */
final class SessionExpiryTest extends TestCase
{
    use MockServerTrait;

    public static function setUpBeforeClass(): void
    {
        putenv('MONRI_MOCK_SESSION_MINUTES=0');
        try {
            static::startServer();
        } finally {
            putenv('MONRI_MOCK_SESSION_MINUTES');
        }
    }

    public static function tearDownAfterClass(): void
    {
        static::stopServer();
    }

    public function testAnUnpaidSessionExpires(): void
    {
        $this->resetServer();
        $client = new MonriClient(
            new Config('key', 'token', Environment::Test),
            new MockBaseUrlClient(new CurlHttpClient(), self::serverBaseUrl()),
        );
        $payment = $client->payments()->create([
            'order_number' => 'ORD-EXP',
            'amount' => 100,
            'currency' => 'BAM',
            'order_info' => 'Expiry',
        ]);
        $this->assertSame('action-required', $client->payments()->status($payment->id)->result?->status);

        sleep(2);
        try {
            $client->payments()->status($payment->id);
            $this->fail('An expired session must fail.');
        } catch (ApiException $e) {
            $this->assertTrue($e->isInvalidPaymentSession());
        }
    }
}
