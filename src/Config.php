<?php

declare(strict_types=1);

namespace Kemo\Monri;

use Kemo\Monri\Exception\MonriException;

final class Config
{
    /**
     * @throws MonriException when the key or the token is empty: with an empty key, sha512(key + body) is a digest
     *                        that anybody can compute, so a forged callback would pass.
     */
    public function __construct(
        public readonly string $merchantKey,
        public readonly string $authenticityToken,
        public readonly Environment $environment = Environment::Test,
    ) {
        if (trim($merchantKey) === '') {
            throw new MonriException('The Monri merchant key is empty');
        }
        if (trim($authenticityToken) === '') {
            throw new MonriException('The Monri authenticity token is empty');
        }
    }

    public function baseUrl(): string
    {
        return $this->environment->baseUrl();
    }

    public function digest(string $data): string
    {
        return hash('sha512', $this->merchantKey . $data);
    }
}
