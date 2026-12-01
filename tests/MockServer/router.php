<?php

/**
 * Mock Monri API server for integration testing.
 *
 * Usage: php -S 127.0.0.1:PORT tests/MockServer/router.php
 *
 * Simulates all Monri API v2 endpoints with in-memory state.
 * Checks the WP3-v2.1 and WP3-v2 signatures with MONRI_MOCK_MERCHANT_KEY (default "key"), as ipgtest does (401).
 * A payment session behaves as on ipgtest (2026-12-01): see "GET /v2/payment/{id}/status".
 */

declare(strict_types=1);

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$query = [];
parse_str(parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY) ?? '', $query);
$method = $_SERVER['REQUEST_METHOD'];
$body = file_get_contents('php://input');

// Shared state file for persistence across requests within the same test server
$stateFile = sys_get_temp_dir() . '/monri_mock_' . $_SERVER['SERVER_PORT'] . '.json';

/**
 * @return array{payments: array<string, mixed>, customers: array<string, mixed>, payment_methods: array<string, mixed>}
 */
function loadState(string $file): array
{
    if (file_exists($file)) {
        $data = json_decode(file_get_contents($file), true);
        if (is_array($data)) {
            return $data;
        }
    }
    return ['payments' => [], 'customers' => [], 'payment_methods' => []];
}

/**
 * @param array<string, mixed> $state
 */
function saveState(string $file, array $state): void
{
    file_put_contents($file, json_encode($state));
}

function jsonResponse(int $status, mixed $data): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
}

/**
 * WP3-v2.1: sha512(key + timestamp + token + request-target + body). WP3-v2 (Monri Components docs): the same
 * without the request-target. ipgtest accepts both and answers 401 for a wrong digest; it does not check the age of
 * the timestamp.
 */
function validateAuth(string $body = ''): bool
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!str_starts_with($auth, 'WP3-v2.1 ') && !str_starts_with($auth, 'WP3-v2 ')) {
        jsonResponse(401, ['error' => 'Missing or invalid Authorization header']);
        return false;
    }
    $parts = explode(' ', $auth);
    if (count($parts) !== 4) {
        jsonResponse(401, ['error' => 'Malformed WP3 Authorization header']);
        return false;
    }
    [$scheme, $token, $timestamp, $digest] = $parts;
    $expectedToken = getenv('MONRI_MOCK_AUTHENTICITY_TOKEN');
    if ($expectedToken !== false && $expectedToken !== '' && !hash_equals($expectedToken, $token)) {
        jsonResponse(401, ['error' => 'Unknown authenticity token']);
        return false;
    }
    $target = $scheme === 'WP3-v2.1' ? $_SERVER['REQUEST_URI'] : '';
    if (!hash_equals(hash('sha512', mockMerchantKey() . $timestamp . $token . $target . $body), $digest)) {
        jsonResponse(401, ['error' => 'Invalid Authorization digest']);
        return false;
    }
    return true;
}

function invalidPaymentSession(): void
{
    jsonResponse(400, ['status' => 'invalid-request', 'message' => 'invalid payment session']);
}

/** Minutes an unpaid session lives (MONRI_MOCK_SESSION_MINUTES, default 15, as Doma saw on Monri). */
function sessionMinutes(): int
{
    $minutes = getenv('MONRI_MOCK_SESSION_MINUTES');
    return $minutes !== false && ctype_digit($minutes) ? (int) $minutes : 15;
}

/**
 * Posts a WP3-callback signed with the mock merchant key, as Monri does after a payment.
 *
 * @param array<string, mixed> $payload
 * @return array<string, mixed>
 */
function sendCallback(string $url, array $payload): array
{
    $body = json_encode($payload);
    $digest = hash('sha512', mockMerchantKey() . $body);
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\nAuthorization: WP3-callback {$digest}\r\n",
        'content' => $body,
        'timeout' => 5,
        'ignore_errors' => true,
    ]]);
    $responseBody = @file_get_contents($url, false, $context);
    $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null);

    return [
        'url' => $url,
        'request_body' => $body,
        'response_status' => $headers[0] ?? 'no response',
        'response_body' => $responseBody === false ? null : $responseBody,
    ];
}

function uuid(): string
{
    return sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000,
        mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
    );
}

function now(): string
{
    return date('c');
}

// ─── Routing ─────────────────────────────────────────────────────────────

// POST /v2/payment/new
if ($method === 'POST' && $uri === '/v2/payment/new') {
    if (!validateAuth($body)) {
        return;
    }

    $params = json_decode($body, true);
    $missing = !is_array($params) || empty($params['order_number'])
        || empty($params['amount']) || empty($params['currency']);
    if ($missing) {
        jsonResponse(422, ['error' => 'Missing required fields: order_number, amount, currency']);
        return;
    }

    $state = loadState($stateFile);
    // On ipgtest the id and the client secret are one 40-character value.
    $id = bin2hex(random_bytes(20));
    $clientSecret = $id;

    $payment = [
        'id' => $id,
        'client_secret' => $clientSecret,
        'status' => 'approved',
        'order_number' => $params['order_number'],
        'amount' => (int) $params['amount'],
        'currency' => $params['currency'],
        'order_info' => $params['order_info'] ?? '',
        'transaction_type' => $params['transaction_type'] ?? 'purchase',
        'created_at' => now(),
        'created_ts' => time(),
        'payment_status' => 'payment_method_required',
        'result_status' => 'action-required',
        'response_code' => null,
        'success_url' => $params['success_url_override'] ?? '',
        'cancel_url' => $params['cancel_url_override'] ?? '',
        'callback_url' => $params['callback_url_override'] ?? '',
    ];

    $state['payments'][$id] = $payment;
    saveState($stateFile, $state);

    jsonResponse(200, [
        'id' => $id,
        'client_secret' => $clientSecret,
        'status' => 'approved',
    ]);
    return;
}

// POST /v2/payment/{id}/update
if ($method === 'POST' && preg_match('#^/v2/payment/([^/]+)/update$#', $uri, $m)) {
    if (!validateAuth($body)) {
        return;
    }

    $paymentId = rawurldecode($m[1]);
    $state = loadState($stateFile);

    if (!isset($state['payments'][$paymentId])) {
        jsonResponse(404, ['error' => 'Payment not found']);
        return;
    }

    $params = json_decode($body, true);
    if (!is_array($params)) {
        jsonResponse(422, ['error' => 'Invalid request body']);
        return;
    }

    $payment = $state['payments'][$paymentId];
    if (isset($params['amount'])) {
        $payment['amount'] = (int) $params['amount'];
    }
    $state['payments'][$paymentId] = $payment;
    saveState($stateFile, $state);

    jsonResponse(200, [
        'id' => $payment['id'],
        'client_secret' => $payment['client_secret'],
        'status' => $payment['status'],
    ]);
    return;
}

// GET /v2/payment/{id}/status
// As ipgtest: no Authorization needed (the client secret is the key), the top-level status is "approved" for any
// known session, and only a paid session has a result status "approved" with response_code "0000". An unknown
// session, or an unpaid one older than sessionMinutes(), gets 400 "invalid payment session".
if ($method === 'GET' && preg_match('#^/v2/payment/([^/]+)/status$#', $uri, $m)) {
    $paymentId = rawurldecode($m[1]);
    $state = loadState($stateFile);
    $payment = $state['payments'][$paymentId] ?? null;
    $unpaid = $payment !== null && ($payment['result_status'] ?? 'action-required') === 'action-required';
    if ($payment === null || ($unpaid && time() - ($payment['created_ts'] ?? time()) > sessionMinutes() * 60)) {
        invalidPaymentSession();
        return;
    }

    $result = [
        'currency' => $payment['currency'],
        'amount' => $payment['amount'],
        'order_number' => $payment['order_number'],
        'created_at' => $payment['created_at'],
        'status' => $payment['result_status'] ?? 'action-required',
        'transaction_type' => $payment['transaction_type'],
        'payment_method' => null,
        'response_message' => $unpaid ? 'Action required' : $payment['response_message'],
    ];
    if (!$unpaid) {
        $result['response_code'] = $payment['response_code'];
    }
    jsonResponse(200, [
        'status' => $payment['status'],
        'payment_status' => $payment['payment_status'] ?? 'payment_method_required',
        'client_secret' => $payment['client_secret'],
        'payment_result' => $result,
    ]);
    return;
}

// GET /v2/payment/{id}/mock-pay: the card step of Monri Components (components.js + confirmPayment) as a page with
// Pay and Decline. Mock only: a test sends the browser here instead of mounting components.js.
if ($method === 'GET' && preg_match('#^/v2/payment/([^/]+)/mock-pay$#', $uri, $m)) {
    $paymentId = rawurldecode($m[1]);
    $payment = loadState($stateFile)['payments'][$paymentId] ?? null;
    if ($payment === null) {
        htmlResponse(404, '<h1>Unknown payment session</h1>');
        return;
    }
    $action = htmlspecialchars('/v2/payment/' . rawurlencode($paymentId) . '/mock-pay', ENT_QUOTES);
    $order = htmlspecialchars((string) $payment['order_number'], ENT_QUOTES);
    $amount = number_format(((int) $payment['amount']) / 100, 2);
    $currency = htmlspecialchars((string) $payment['currency'], ENT_QUOTES);
    htmlResponse(200, <<<HTML
        <!doctype html>
        <html><head><meta charset="utf-8"><title>Mock Monri Components</title></head>
        <body>
        <h1>Mock Monri Components</h1>
        <p>Order <strong>{$order}</strong>: {$amount} {$currency}</p>
        <form method="post" action="{$action}">
            <button type="submit" name="outcome" value="approved">Pay</button>
            <button type="submit" name="outcome" value="declined">Decline</button>
        </form>
        </body></html>
        HTML);
    return;
}

// POST /v2/payment/{id}/mock-pay: approves (0000) or declines (4003, as a 3-D Secure Cancel on ipgtest) the session,
// sends the signed callback to callback_url_override, and sends the browser to success_url_override or
// cancel_url_override. ipgtest (2026-12-01) reports payment_status executed for both.
if ($method === 'POST' && preg_match('#^/v2/payment/([^/]+)/mock-pay$#', $uri, $m)) {
    $paymentId = rawurldecode($m[1]);
    $state = loadState($stateFile);
    $payment = $state['payments'][$paymentId] ?? null;
    if ($payment === null) {
        htmlResponse(404, '<h1>Unknown payment session</h1>');
        return;
    }
    if (($payment['result_status'] ?? 'action-required') !== 'action-required') {
        htmlResponse(409, '<h1>The payment session is already ' . htmlspecialchars($payment['result_status']) . '</h1>');
        return;
    }

    $approved = ($_POST['outcome'] ?? 'approved') === 'approved';
    $payment['result_status'] = $approved ? 'approved' : 'declined';
    $payment['response_code'] = $approved ? '0000' : '4003';
    $payment['response_message'] = $approved ? 'transaction approved' : 'authentication failed';
    $payment['payment_status'] = 'executed';
    $payment['callback_delivery'] = ($payment['callback_url'] ?? '') === '' ? null : sendCallback($payment['callback_url'], [
        'id' => random_int(1000, 99999),
        'acquirer' => 'mock bank',
        'order_number' => $payment['order_number'],
        'amount' => $payment['amount'],
        'currency' => $payment['currency'],
        'approval_code' => $approved ? (string) random_int(10000, 99999) : '',
        'response_code' => $payment['response_code'],
        'response_message' => $payment['response_message'],
        'cc_type' => 'visa',
        'status' => $payment['result_status'],
        'transaction_type' => $payment['transaction_type'],
        'created_at' => now(),
    ]);
    $state = loadState($stateFile); // the callback may have written to the state
    $state['payments'][$paymentId] = $payment;
    saveState($stateFile, $state);

    $target = $approved ? ($payment['success_url'] ?? '') : ($payment['cancel_url'] ?? '');
    if ($target === '') {
        htmlResponse(200, '<h1>' . ($approved ? 'Approved' : 'Declined') . '</h1>');
        return;
    }
    http_response_code(303);
    header('Location: ' . $target);
    return;
}

// POST /v2/customers (create)
if ($method === 'POST' && $uri === '/v2/customers') {
    if (!validateAuth($body)) {
        return;
    }

    $params = json_decode($body, true);
    if (!is_array($params) || empty($params['merchant_customer_id'])) {
        jsonResponse(422, ['error' => 'Missing required field: merchant_customer_id']);
        return;
    }

    $state = loadState($stateFile);
    $customerUuid = uuid();

    $customer = [
        'uuid' => $customerUuid,
        'merchant_customer_id' => $params['merchant_customer_id'],
        'email' => $params['email'] ?? null,
        'name' => $params['name'] ?? null,
        'phone' => $params['phone'] ?? null,
        'status' => 'approved',
        'description' => $params['description'] ?? null,
        'city' => $params['city'] ?? null,
        'country' => $params['country'] ?? null,
        'zip_code' => $params['zip_code'] ?? null,
        'address' => $params['address'] ?? null,
        'metadata' => $params['metadata'] ?? null,
        'created_at' => now(),
        'updated_at' => now(),
        'deleted_at' => null,
        'deleted' => false,
    ];

    $state['customers'][$customerUuid] = $customer;
    saveState($stateFile, $state);

    jsonResponse(200, $customer);
    return;
}

// GET /v2/customers (list)
if ($method === 'GET' && $uri === '/v2/customers') {
    if (!validateAuth($body)) {
        return;
    }

    $state = loadState($stateFile);
    $limit = (int) ($query['limit'] ?? 50);
    $offset = (int) ($query['offset'] ?? 0);

    $all = array_values(array_filter(
        $state['customers'],
        static fn (array $c): bool => !$c['deleted'],
    ));

    $slice = array_slice($all, $offset, $limit);

    jsonResponse(200, ['data' => $slice]);
    return;
}

// GET/POST/DELETE /v2/customers/{uuid}
if (preg_match('#^/v2/customers/([^/]+)$#', $uri, $m)) {
    if (!validateAuth($body)) {
        return;
    }

    $customerUuid = rawurldecode($m[1]);
    $state = loadState($stateFile);

    // POST = update
    if ($method === 'POST') {
        if (!isset($state['customers'][$customerUuid])) {
            jsonResponse(404, ['error' => 'Customer not found']);
            return;
        }

        $params = json_decode($body, true);
        if (!is_array($params)) {
            jsonResponse(422, ['error' => 'Invalid request body']);
            return;
        }

        $customer = $state['customers'][$customerUuid];
        $updatable = ['email', 'name', 'phone', 'description', 'city', 'country', 'zip_code', 'address', 'metadata'];
        foreach ($updatable as $field) {
            if (array_key_exists($field, $params)) {
                $customer[$field] = $params[$field];
            }
        }
        $customer['updated_at'] = now();
        $state['customers'][$customerUuid] = $customer;
        saveState($stateFile, $state);

        jsonResponse(200, $customer);
        return;
    }

    // DELETE
    if ($method === 'DELETE') {
        if (!isset($state['customers'][$customerUuid])) {
            jsonResponse(404, ['error' => 'Customer not found']);
            return;
        }

        $state['customers'][$customerUuid]['deleted'] = true;
        $state['customers'][$customerUuid]['deleted_at'] = now();
        saveState($stateFile, $state);

        jsonResponse(200, ['status' => 'deleted']);
        return;
    }

    // GET = find
    if ($method === 'GET') {
        if (!isset($state['customers'][$customerUuid])) {
            jsonResponse(404, ['error' => 'Customer not found']);
            return;
        }

        jsonResponse(200, $state['customers'][$customerUuid]);
        return;
    }
}

// GET /v2/merchants/customers/{merchantCustomerId}
if ($method === 'GET' && preg_match('#^/v2/merchants/customers/([^/]+)$#', $uri, $m)) {
    if (!validateAuth($body)) {
        return;
    }

    $merchantId = rawurldecode($m[1]);
    $state = loadState($stateFile);

    foreach ($state['customers'] as $customer) {
        if (($customer['merchant_customer_id'] ?? '') === $merchantId && !$customer['deleted']) {
            jsonResponse(200, $customer);
            return;
        }
    }

    jsonResponse(404, ['error' => 'Customer not found']);
    return;
}

// GET /v2/customers/{uuid}/payment-methods
if ($method === 'GET' && preg_match('#^/v2/customers/([^/]+)/payment-methods$#', $uri, $m)) {
    if (!validateAuth($body)) {
        return;
    }

    $customerUuid = rawurldecode($m[1]);
    $state = loadState($stateFile);

    if (!isset($state['customers'][$customerUuid])) {
        jsonResponse(404, ['error' => 'Customer not found']);
        return;
    }

    $limit = (int) ($query['limit'] ?? 50);
    $offset = (int) ($query['offset'] ?? 0);

    $methods = array_values(array_filter(
        $state['payment_methods'] ?? [],
        static fn (array $pm): bool => ($pm['customer_uuid'] ?? '') === $customerUuid,
    ));

    $slice = array_slice($methods, $offset, $limit);

    jsonResponse(200, ['data' => $slice]);
    return;
}

// POST /v2/customers/{uuid}/payment-methods (test helper — seed payment methods)
if ($method === 'POST' && preg_match('#^/v2/customers/([^/]+)/payment-methods$#', $uri, $m)) {
    $customerUuid = rawurldecode($m[1]);
    $state = loadState($stateFile);
    $params = json_decode($body, true);

    if (!is_array($params)) {
        jsonResponse(422, ['error' => 'Invalid request body']);
        return;
    }

    $pm = [
        'id' => 'pm_' . uuid(),
        'status' => $params['status'] ?? 'active',
        'masked_pan' => $params['masked_pan'] ?? '411111******1111',
        'expiration_date' => $params['expiration_date'] ?? '12/29',
        'keep_until' => $params['keep_until'] ?? null,
        'token' => $params['token'] ?? ('tok_' . bin2hex(random_bytes(8))),
        'customer_uuid' => $customerUuid,
        'expired' => $params['expired'] ?? false,
        'created_at' => now(),
        'updated_at' => now(),
    ];

    $state['payment_methods'][] = $pm;
    saveState($stateFile, $state);

    jsonResponse(200, $pm);
    return;
}


// ─── WebPay form flow (hosted payment page) ──────────────────────────────
//
// Simulates the redirect integration: the shop POSTs the signed form to
// /v2/form, the "customer" sees a hosted page with Pay / Cancel buttons,
// completing fires the signed WP3-callback at callback_url_override and
// redirects the browser to the success/cancel URL.
//
// The merchant key used for digest checks and callback signing comes from
// MONRI_MOCK_MERCHANT_KEY (default "key", matching the test Config).

function mockMerchantKey(): string
{
    $key = getenv('MONRI_MOCK_MERCHANT_KEY');
    return $key !== false && $key !== '' ? $key : 'key';
}

function htmlResponse(int $status, string $html): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
}

function xmlResponse(int $status, string $xml): void
{
    http_response_code($status);
    header('Content-Type: application/xml');
    echo $xml;
}

// POST /v2/form (WebPay redirect entry)
if ($method === 'POST' && $uri === '/v2/form') {
    $f = $_POST;
    $required = ['authenticity_token', 'digest', 'order_number', 'amount', 'currency', 'transaction_type'];
    foreach ($required as $field) {
        if (empty($f[$field])) {
            htmlResponse(422, '<h1>Missing field: ' . htmlspecialchars($field) . '</h1>');
            return;
        }
    }

    $expected = hash('sha512', mockMerchantKey() . $f['order_number'] . $f['amount'] . $f['currency']);
    if (!hash_equals($expected, (string) $f['digest'])) {
        htmlResponse(403, '<h1>Invalid digest</h1>');
        return;
    }

    $state = loadState($stateFile);
    $state['form_transactions'][$f['order_number']] = [
        'order_number' => $f['order_number'],
        'amount' => (int) $f['amount'],
        'currency' => $f['currency'],
        'transaction_type' => $f['transaction_type'],
        'language' => $f['language'] ?? 'en',
        'ch_email' => $f['ch_email'] ?? '',
        'success_url' => $f['success_url_override'] ?? '',
        'cancel_url' => $f['cancel_url_override'] ?? '',
        'callback_url' => $f['callback_url_override'] ?? '',
        'status' => 'pending',
        'created_at' => now(),
    ];
    saveState($stateFile, $state);

    $order = htmlspecialchars($f['order_number']);
    $amount = number_format(((int) $f['amount']) / 100, 2);
    $currency = htmlspecialchars($f['currency']);
    $action = '/v2/form/' . rawurlencode($f['order_number']) . '/complete';
    htmlResponse(200, <<<HTML
        <!doctype html>
        <html lang="en">
        <head><meta charset="utf-8"><title>Mock Monri WebPay</title></head>
        <body>
        <h1>Mock Monri hosted payment page</h1>
        <p>Order <strong>{$order}</strong>: {$amount} {$currency}</p>
        <form method="post" action="{$action}">
            <button type="submit" name="outcome" value="approved" data-mock-pay>Pay</button>
            <button type="submit" name="outcome" value="declined" data-mock-decline>Decline</button>
        </form>
        </body>
        </html>
        HTML);
    return;
}

// POST /v2/form/{order_number}/complete (customer pressed Pay or Decline)
if ($method === 'POST' && preg_match('#^/v2/form/([^/]+)/complete$#', $uri, $m)) {
    $orderNumber = rawurldecode($m[1]);
    $state = loadState($stateFile);
    $txn = $state['form_transactions'][$orderNumber] ?? null;
    if ($txn === null) {
        htmlResponse(404, '<h1>Unknown transaction</h1>');
        return;
    }

    $approved = ($_POST['outcome'] ?? 'approved') === 'approved';
    $txn['status'] = $approved ? 'approved' : 'declined';
    $txn['completed_at'] = now();

    $callbackDelivery = $txn['callback_url'] === '' ? null : sendCallback($txn['callback_url'], [
        'id' => random_int(1000, 99999),
        'acquirer' => 'mock bank',
        'order_number' => $orderNumber,
        'amount' => $txn['amount'],
        'currency' => $txn['currency'],
        'approval_code' => $approved ? (string) random_int(10000, 99999) : '',
        'response_code' => $approved ? '0000' : '0005',
        'cc_type' => 'visa',
        'status' => $approved ? 'approved' : 'declined',
        'transaction_type' => $txn['transaction_type'],
        'created_at' => now(),
    ]);

    $txn['callback_delivery'] = $callbackDelivery;
    $state = loadState($stateFile); // the callback may have written to the state
    $state['form_transactions'][$orderNumber] = $txn;
    saveState($stateFile, $state);

    $target = $approved ? $txn['success_url'] : $txn['cancel_url'];
    if ($target === '') {
        htmlResponse(200, '<h1>' . ($approved ? 'Approved' : 'Declined') . '</h1>');
        return;
    }
    http_response_code(303);
    header('Location: ' . $target);
    return;
}

// POST /transactions/{order_number}/{capture|refund|void}.xml
if ($method === 'POST' && preg_match('#^/transactions/([^/]+)/(capture|refund|void)\.xml$#', $uri, $m)) {
    $orderNumber = rawurldecode($m[1]);
    $action = $m[2];

    $previous = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($body);
    libxml_use_internal_errors($previous);
    if ($doc === false) {
        xmlResponse(422, '<?xml version="1.0"?><transaction><status>invalid</status></transaction>');
        return;
    }

    $amount = (int) $doc->amount;
    $currency = (string) $doc->currency;
    $digest = (string) $doc->digest;
    $expected = sha1(mockMerchantKey() . $orderNumber . $amount . $currency);
    if (!hash_equals($expected, $digest)) {
        xmlResponse(403, '<?xml version="1.0"?><transaction><status>invalid</status>'
            . '<response-message>invalid digest</response-message></transaction>');
        return;
    }

    $state = loadState($stateFile);
    $state['transactions'][] = [
        'order_number' => $orderNumber,
        'action' => $action,
        'amount' => $amount,
        'currency' => $currency,
        'created_at' => now(),
    ];
    saveState($stateFile, $state);

    $id = random_int(100, 9999);
    $approval = random_int(10000, 99999);
    $createdAt = now();
    xmlResponse(201, <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <transaction>
            <id type="integer">{$id}</id>
            <acquirer>mock bank</acquirer>
            <order-number>{$orderNumber}</order-number>
            <amount type="integer">{$amount}</amount>
            <currency>{$currency}</currency>
            <response-code>000</response-code>
            <approval-code>{$approval}</approval-code>
            <response-message>{$action} OK</response-message>
            <status>approved</status>
            <transaction-type>{$action}</transaction-type>
            <created-at type="datetime">{$createdAt}</created-at>
        </transaction>
        XML);
    return;
}

// POST /__callback-sink (test helper — records signed callbacks it receives)
if ($method === 'POST' && $uri === '/__callback-sink') {
    $state = loadState($stateFile);
    $state['callbacks_received'][] = [
        'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
        'body' => $body,
        'received_at' => now(),
    ];
    saveState($stateFile, $state);
    jsonResponse(200, ['status' => 'ok']);
    return;
}

// POST /__reset (test helper — clear all state)
if ($method === 'POST' && $uri === '/__reset') {
    if (file_exists($stateFile)) {
        unlink($stateFile);
    }
    jsonResponse(200, ['status' => 'reset']);
    return;
}

// GET /__state (test helper — dump full state)
if ($method === 'GET' && $uri === '/__state') {
    jsonResponse(200, loadState($stateFile));
    return;
}

// Default: 404
jsonResponse(404, ['error' => 'Not found', 'uri' => $uri, 'method' => $method]);
