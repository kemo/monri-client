<?php

declare(strict_types=1);

namespace Kemo\Monri\Tests\MockServer;

use Kemo\Monri\Config;
use Kemo\Monri\Environment;
use Kemo\Monri\Exception\ApiException;
use Kemo\Monri\Http\CurlHttpClient;
use Kemo\Monri\MonriClient;
use PHPUnit\Framework\TestCase;

/** With MONRI_MOCK_AUTHENTICITY_TOKEN set, the mock refuses another token with 401, whatever the digest. */
final class AuthenticityTokenTest extends TestCase
{
    use MockServerTrait;

    public static function setUpBeforeClass(): void
    {
        putenv('MONRI_MOCK_AUTHENTICITY_TOKEN=token');
        try {
            static::startServer();
        } finally {
            putenv('MONRI_MOCK_AUTHENTICITY_TOKEN');
        }
    }

    public static function tearDownAfterClass(): void
    {
        static::stopServer();
    }

    public function testOnlyTheTokenOfTheMockPasses(): void
    {
        $this->resetServer();
        $params = ['order_number' => 'ORD-TOK', 'amount' => 100, 'currency' => 'BAM', 'order_info' => 'Token'];
        $this->assertSame('approved', $this->client('token')->payments()->create($params)->status);

        try {
            $this->client('another-token')->payments()->create(['order_number' => 'ORD-TOK-2'] + $params);
            $this->fail('Another token must get 401.');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->statusCode);
        }
    }

    private function client(string $token): MonriClient
    {
        return new MonriClient(
            new Config('key', $token, Environment::Test),
            new MockBaseUrlClient(new CurlHttpClient(), self::serverBaseUrl()),
        );
    }
}
