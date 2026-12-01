# Monri PHP Client

[![CI](https://github.com/kemo/monri-client/actions/workflows/ci.yml/badge.svg)](https://github.com/kemo/monri-client/actions/workflows/ci.yml)

PHP client for the [Monri](https://monri.com) payment gateway. Supports PHP 8.1+.

## Installation

```bash
composer require kemo/monri-client
```

## Configuration

```php
use Kemo\Monri\Config;
use Kemo\Monri\Environment;
use Kemo\Monri\MonriClient;

$client = new MonriClient(new Config(
    merchantKey: 'your-merchant-key',
    authenticityToken: 'your-authenticity-token',
    environment: Environment::Production, // or Environment::Test
));
```

Or from environment variables (`MONRI_MERCHANT_KEY`, `MONRI_AUTHENTICITY_TOKEN`, `MONRI_ENVIRONMENT`):

```php
$client = MonriClient::fromEnv();
```

Both credentials are available in the Monri merchant dashboard.

## Transactions (capture, refund, void)

The XML transaction-management API is available via `transactions()`:

```php
$result = $client->transactions()->refund('order-123', 5000, 'BAM');
$result->isApproved(); // true, otherwise ApiException is thrown
```

## Authentication

The JSON requests (payments, customers) are signed with the documented `WP3-v2.1` digest scheme:

```
Authorization: WP3-v2.1 {authenticity_token} {timestamp} {SHA512(key+timestamp+token+path+body)}
```

The XML transactions (capture, refund, void) carry `SHA1(key + order_number + amount + currency)` in the body instead,
as the XML API of Monri asks. The client does both; there is no token to fetch or cache.

## Payments

### Create a payment

```php
$payment = $client->payments()->create([
    'order_number'     => 'ORD-' . uniqid(),
    'amount'           => 5000,        // minor units (5000 = €50.00)
    'currency'         => 'EUR',
    'order_info'       => 'GOD Club membership',
    'transaction_type' => 'purchase',  // or 'authorize'
]);

echo $payment->id;           // payment ID to pass to the frontend SDK
echo $payment->clientSecret; // client secret for frontend SDK
echo $payment->status;       // 'approved'; a refused request throws ApiException instead
```

Optional params: `scenario`, `customer_uuid`, `supported_payment_methods`, `success_url_override`, `cancel_url_override`, `callback_url_override`.

### Update a payment (change amount before capture)

```php
$payment = $client->payments()->update('pay_123', ['amount' => 3000]);
```

### Check payment status

```php
use Kemo\Monri\Exception\ApiException;

try {
    $status = $client->payments()->status($payment->clientSecret);
} catch (ApiException $e) {
    if ($e->isInvalidPaymentSession()) {
        // 400: Monri does not know the session, or it expired unpaid. Open a new one.
    }
    throw $e;
}

echo $status->status;        // 'approved' means the request is valid, not that the buyer paid
echo $status->paymentStatus; // e.g. 'payment_method_required' while the session waits for the card

if ($status->result?->isApproved()) {
    // Paid: result status 'approved' with response code '0000'.
    echo $status->result->amount;      // int, minor units
    echo $status->result->currency;    // 'BAM'
    echo $status->result->orderNumber;
}
```

The top-level `status` is `approved` for every valid request. Read `result->isApproved()` to know that the buyer paid:
a session that waits for the card has the result status `action-required` and no response code, and a refusal on the
3-D Secure page gives `declined` with `4003` (ipgtest, 2026-12-01). On ipgtest the payment `id` and the
`client_secret` are the same value, and the status endpoint answers for both.

The status endpoint needs no authorization, so a session id is no proof of the order it came with. Before you mark an
order paid, compare `result->orderNumber`, `result->amount` and `result->currency` with the order you stored when you
created the session.

### Verify a webhook callback

Monri signs every server-side callback with `Authorization: WP3-callback {digest}`
where `digest = sha512(merchant_key + raw_body)`. Always verify before trusting
the payload:

```php
$payload = $client->callbacks()->parse(
    $request->getContent(),                     // raw body, exactly as received
    $request->headers->get('Authorization'),    // full header value
);
// throws AuthenticationException on bad signature, MonriException on bad JSON

// isApproved() reads the status of the callback only. Treat the callback as a signal: confirm the payment with
// payments()->status() and result->isApproved(), and match the order, as in "Check payment status".
if ($payload->isApproved()) {
    echo $payload->orderNumber;
    echo $payload->amount;        // int, minor units
    echo $payload->approvalCode;
    echo $payload->maskedPan;
}
```

Use `verify()` instead of `parse()` when you only need a boolean check:

```php
if (!$client->callbacks()->verify($rawBody, $authorizationHeader)) {
    // reject the request with 403
}
```

## Customers

### Create a customer

```php
$customer = $client->customers()->create([
    'merchant_customer_id' => 'user-42', // your internal user ID
    'email'  => 'fan@god.ba',
    'name'   => 'Adnan Fest',
    'phone'  => '+38761000000',
]);

echo $customer->uuid; // Monri's UUID for this customer
```

### Find a customer

```php
// By Monri UUID
$customer = $client->customers()->find('cust-uuid-123');

// By your own customer ID
$customer = $client->customers()->findByMerchantId('user-42');
```

### Update a customer

```php
$customer = $client->customers()->update('cust-uuid-123', [
    'email' => 'new@god.ba',
    'city'  => 'Sarajevo',
]);
```

### List customers

```php
$customers = $client->customers()->list(limit: 50, offset: 0);
```

### Delete a customer

```php
$client->customers()->delete('cust-uuid-123');
```

### Saved payment methods

```php
$methods = $client->customers()->paymentMethods('cust-uuid-123');

foreach ($methods as $method) {
    echo $method->maskedPan;      // '411111******1111'
    echo $method->expirationDate; // '12/27'
    echo $method->token;          // pan_token for card-on-file payments
    echo $method->expired;        // bool
}
```

## Card tokenization (frontend)

Generate a temporary token to pass to the Monri frontend SDK:

```php
$token = $client->tokens()->generate();

// Pass these to your frontend
echo $token->id;
echo $token->timestamp;
echo $token->digest;
```

## Error handling

```php
use Kemo\Monri\Exception\ApiException;
use Kemo\Monri\Exception\MonriException;
use Kemo\Monri\Exception\NetworkException;

try {
    $payment = $client->payments()->create([...]);
} catch (ApiException $e) {
    // HTTP 4xx/5xx from Monri
    echo $e->statusCode;          // e.g. 422
    $data = $e->decodedBody();    // parsed response array
} catch (NetworkException $e) {
    // Connection failure, timeout
} catch (MonriException $e) {
    // Configuration error
}
```

## Custom HTTP client

The default transport uses cURL. To use a PSR-18 client (e.g. Guzzle):

```php
use Kemo\Monri\Http\PsrHttpClient;

// PsrHttpClient sets no timeout: configure one on the PSR-18 client (Guzzle waits forever by default).
// CurlHttpClient uses 10 s to connect and 30 s in all.
$http = new PsrHttpClient($guzzle, $requestFactory, $streamFactory);

$client = new MonriClient($config, $http);
```

You can also implement `HttpClientInterface` directly:

```php
interface HttpClientInterface
{
    public function get(string $url, array $headers = []): array;
    public function post(string $url, string $body, array $headers = []): array;
    public function delete(string $url, array $headers = []): array;
}
```

`$body` arrives already serialized and **must be sent byte-for-byte**. The
Monri request signature in the `Authorization` header is computed over exactly
those bytes, so re-encoding or reformatting the payload produces a signature
the gateway rejects.

## Development

```bash
composer test        # PHPUnit
composer cs-check    # php-cs-fixer (dry-run)
composer cs-fix      # php-cs-fixer (apply)
composer phpcs       # PHP_CodeSniffer
composer phpcbf      # PHP_CodeSniffer (auto-fix)
composer phpstan     # PHPStan (level max)
```

## Environments

| Constant | Base URL |
|---|---|
| `Environment::Test` | `https://ipgtest.monri.com` |
| `Environment::Production` | `https://ipg.monri.com` |

## License

MIT - see [LICENSE](LICENSE).
