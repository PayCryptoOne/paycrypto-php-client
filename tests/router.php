<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
[$scenario, $route] = explode('/api/v1/', ltrim($path, '/'), 2);
$scenario = rtrim($scenario, '/');
$method = $_SERVER['REQUEST_METHOD'];
$invoiceId = '123e4567-e89b-12d3-a456-426614174000';
$option = [
    'cryptocurrency' => 'TEST',
    'network' => 'TESTNET',
    'network_label' => 'Test network',
    'icon_url' => 'https://assets.example.test/assets/crypto/TEST.png',
    'network_icon_url' => '/assets/networks/TESTNET.png',
    'future_field' => ['test' => true],
];

$expectedCreation = match (true) {
    $method === 'POST' && $route === 'invoice' && $scenario === 'legacy-create' => [
        'amount' => 10.5,
        'client_reference_id' => 'order-legacy',
    ],
    $method === 'POST' && $route === 'invoice' => [
        'amount' => 10.5,
        'client_reference_id' => 'order-create',
        'back_url' => 'https://merchant.example.test/return',
        'cancel_url' => 'https://merchant.example.test/cancel',
    ],
    $method === 'POST' && $route === 'invoice/widget' => [
        'amount' => 7.5,
        'client_reference_id' => 'order-widget',
        'cryptocurrency' => 'TEST',
        'network' => 'TESTNET',
        'metadata' => 'mock widget',
    ],
    default => null,
};
if ($expectedCreation !== null) {
    $signedFields = $expectedCreation + ['api_key' => 'example+key'];
    ksort($signedFields);
    $signedPayload = http_build_query($signedFields);
} else {
    $signedPayload = match ($route) {
        'invoices' => 'api_key=example%2Bkey&client_reference_id=sample+%2B%26*&limit=20',
        'invoice' => 'api_key=example%2Bkey&query=sample+%2B%26*',
        'invoice/confirm/' . $invoiceId => 'api_key=example%2Bkey&transactionId=fixture-transaction',
        default => 'api_key=example%2Bkey',
    };
}
$expectsV2 = $method === 'GET' && in_array($route, ['invoices', 'invoice'], true);
$signature = hash_hmac('sha256', $signedPayload, 'synthetic-secret');
$hasValidAuth = ($_SERVER['HTTP_PUBLIC_KEY'] ?? '') === 'example+key'
    && ($scenario === 'legacy'
        ? ($_SERVER['HTTP_PRIVATE_KEY'] ?? '') === 'synthetic-secret' && !isset($_SERVER['HTTP_SIGNATURE'])
        : ($_SERVER['HTTP_SIGNATURE'] ?? '') === $signature
            && ($_SERVER['HTTP_X_SIGNATURE_VERSION'] ?? '') === ($expectsV2 ? '2' : ''));
$body = file_get_contents('php://input');

header('Content-Type: application/json');
if (!$hasValidAuth) {
    $status = 401;
    $data = ['message' => 'Fixture signature mismatch'];
} elseif ($route === 'payment-options' && $method === 'GET' && $body === '' && $_GET === []) {
    $status = match ($scenario) {
        'unauthorized' => 401,
        'rate-limit' => 429,
        'server-error' => 500,
        'invalid-json-server-error' => 502,
        default => 200,
    };
    if (str_starts_with($scenario, 'invalid-json')) {
        http_response_code($status);
        echo '<html>';
        return;
    }
    $data = match ($scenario) {
        'unauthorized', 'rate-limit', 'server-error' => ['message' => 'Fixture error', 'code' => $status, 'status' => $status],
        'empty' => [],
        'empty-object' => (object)[],
        'numeric-key-object' => (object)['0' => $option],
        'wrong-field-type' => [array_replace($option, ['network' => 1])],
        'missing-field' => [['cryptocurrency' => 'TEST']],
        default => [$option],
    };
} elseif ($route === 'invoices' && $method === 'GET'
    && $_GET === ['client_reference_id' => 'sample +&*', 'limit' => '20']
) {
    $status = 200;
    $data = ['items' => [['id' => $invoiceId]], 'total' => 1, 'limit' => 20, 'offset' => 0];
} elseif ($route === 'invoice' && $method === 'GET' && $_GET === ['query' => 'sample +&*']) {
    $status = 200;
    $data = [['id' => $invoiceId]];
} elseif ($route === 'invoice/confirm/' . $invoiceId && $method === 'PUT'
    && json_decode($body, true) === ['transactionId' => 'fixture-transaction']
) {
    $status = 200;
    $data = ['id' => $invoiceId, 'status' => 'paid_manually'];
} elseif ($expectedCreation !== null) {
    $sent = array_filter((array)json_decode($body, true), static fn (mixed $value): bool => $value !== null);
    ksort($sent);
    ksort($expectedCreation);
    if ($sent !== $expectedCreation || $scenario === 'invalid-create') {
        $status = 400;
        $data = ['message' => 'Fixture validation error', 'code' => 400, 'status' => 400];
    } else {
        $status = 201;
        $data = [
            'id' => $invoiceId,
            'final_amount' => '7.5',
            'cryptocurrency' => 'TEST',
            'network' => 'TESTNET',
            'wallet' => 'fixture-wallet',
            'expire_at' => 1_700_000_000,
        ];
        if ($route === 'invoice/widget') {
            $data['widget_url'] = 'https://merchant.example.test/payment/' . $invoiceId;
        }
    }
} elseif ($route === 'user' && $method === 'GET') {
    $status = 200;
    $data = ['id' => 'fixture-user', 'status' => 'active', 'balance' => 0, 'currency' => 'USD'];
} else {
    $status = 404;
    $data = ['message' => 'Fixture route mismatch'];
}

http_response_code($status);
echo json_encode(['success' => $status >= 200 && $status < 300, 'data' => $data], JSON_THROW_ON_ERROR);
