<?php

declare(strict_types=1);

namespace Kemo\Monri\Tests;

use Kemo\Monri\Config;
use Kemo\Monri\Environment;
use Kemo\Monri\Exception\MonriException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testBaseUrlTest(): void
    {
        $config = new Config('key', 'token', Environment::Test);
        $this->assertSame('https://ipgtest.monri.com', $config->baseUrl());
    }

    public function testBaseUrlProduction(): void
    {
        $config = new Config('key', 'token', Environment::Production);
        $this->assertSame('https://ipg.monri.com', $config->baseUrl());
    }

    /** An empty key makes sha512(key + body) a digest that anybody can compute: a forged callback would pass. */
    #[DataProvider('emptyCredentials')]
    public function testEmptyCredentialsAreRefused(string $key, string $token, string $message): void
    {
        $this->expectException(MonriException::class);
        $this->expectExceptionMessage($message);
        new Config($key, $token);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function emptyCredentials(): iterable
    {
        yield 'empty key' => ['', 'token', 'merchant key is empty'];
        yield 'blank key' => [' ', 'token', 'merchant key is empty'];
        yield 'empty token' => ['key', '', 'authenticity token is empty'];
    }

    public function testDigest(): void
    {
        $config = new Config('merchant_key', 'token');
        $expected = hash('sha512', 'merchant_key' . 'some_data');
        $this->assertSame($expected, $config->digest('some_data'));
    }
}
