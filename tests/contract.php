<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use cryptoscan\command\InvoiceConfirm;
use cryptoscan\command\InvoiceCreate;
use cryptoscan\command\WidgetCreate;
use cryptoscan\exception\InvalidDataException;
use PayCrypto\Client\PayCryptoApiException;
use PayCrypto\Client\PayCryptoClient;
use PayCrypto\Client\PayCryptoClientFactory;

function assertSame(mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected fixture value: ' . var_export($actual, true));
    }
}

$socket = stream_socket_server('tcp://127.0.0.1:0');
if ($socket === false) {
    throw new RuntimeException('Cannot find a port for the mock API');
}
$address = stream_socket_get_name($socket, false);
fclose($socket);

$server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/router.php'], [2 => ['pipe', 'w']], $pipes);
if ($server === false) {
    throw new RuntimeException('Cannot start the mock API');
}

try {
    // The development server emits its startup status before accepting connections.
    stream_set_timeout($pipes[2], 5);
    if (!str_contains((string)fgets($pipes[2]), 'Development Server')) {
        throw new RuntimeException('Mock API did not start');
    }

    $url = static fn (string $scenario): string => "http://{$address}/{$scenario}/api/v1";
    $client = static fn (string $scenario, int $signatureVersion = 1): PayCryptoClient => new PayCryptoClient(
        'example+key',
        'synthetic-secret',
        $url($scenario),
        signatureVersion: $signatureVersion,
    );
    putenv('PAYCRYPTO_BASE_URL=' . $url('success'));
    putenv('PAYCRYPTO_PUBLIC_KEY=example+key');
    putenv('PAYCRYPTO_PRIVATE_KEY=synthetic-secret');

    [$option] = PayCryptoClient::fromEnv()->getPaymentOptions();
    assertSame($option->getCryptocurrency(), 'TEST');
    assertSame($option->getNetwork(), 'TESTNET');
    assertSame($option->getNetworkLabel(), 'Test network');
    assertSame($option->getIconUrl(), 'https://assets.example.test/assets/crypto/TEST.png');
    assertSame($option->getNetworkIconUrl(), '/assets/networks/TESTNET.png');
    assertSame((array)$option->toArray()['future_field'], ['test' => true]);
    assertSame($client('empty')->getPaymentOptions(), []);
    echo "PASS payment options and empty catalog\n";

    foreach ([
        'unauthorized' => [401, 'Fixture error'],
        'rate-limit' => [429, 'Fixture error'],
        'server-error' => [500, 'Fixture error'],
        'invalid-json-server-error' => [502, 'Invalid JSON response'],
        'invalid-json' => [200, 'Invalid JSON response'],
        'empty-object' => [200, 'Invalid payment-options response'],
        'numeric-key-object' => [200, 'Invalid payment-options response'],
        'wrong-field-type' => [200, 'Invalid payment-options response'],
        'missing-field' => [200, 'Invalid payment-options response'],
    ] as $scenario => [$status, $message]) {
        try {
            $client($scenario)->getPaymentOptions();
            throw new RuntimeException("Expected exception for {$scenario}");
        } catch (PayCryptoApiException $error) {
            assertSame($error->getMessage(), $message);
            assertSame($error->getStatusCode(), $status);
            if ($message === 'Fixture error') {
                assertSame($error->getResponseBody()->data->code, $status);
            }
        }
    }
    echo "PASS HTTP errors and malformed responses\n";

    $invoiceId = '123e4567-e89b-12d3-a456-426614174000';
    $signedClient = $client('success', 2);
    $list = $signedClient->invoiceList(['client_reference_id' => 'sample +&*', 'limit' => 20]);
    assertSame($list->getItems()[0]->getId(), $invoiceId);
    assertSame($signedClient->invoiceSearch('sample +&*')->getItems()[0]->getId(), $invoiceId);
    $result = $client('success')->invoiceConfirm(new InvoiceConfirm($invoiceId, 'fixture-transaction'));
    assertSame($result->getId(), $invoiceId);
    assertSame($result->getStatus(), 'paid_manually');
    echo "PASS invoice IDs, confirmation and v2 query signatures\n";

    $create = new InvoiceCreate(10.5, 'order-create');
    $created = $client('success')->invoiceCreate(
        $create,
        backUrl: 'https://merchant.example.test/return',
        cancelUrl: 'https://merchant.example.test/cancel',
    );
    assertSame($created->isSuccess(), true);
    assertSame($created->getId(), $invoiceId);
    $widget = $client('success')->widgetCreate(
        new WidgetCreate(7.5, 'order-widget'),
        cryptocurrency: $option->getCryptocurrency(),
        network: $option->getNetwork(),
        metadata: 'mock widget',
    );
    assertSame($widget->getWidgetUrl(), 'https://merchant.example.test/payment/' . $invoiceId);
    assertSame($client('legacy-create')->invoiceCreate(new InvoiceCreate(10.5, 'order-legacy'))->getId(), $invoiceId);
    try {
        $client('invalid-create')->invoiceCreate(
            $create,
            backUrl: 'https://merchant.example.test/return',
            cancelUrl: 'https://merchant.example.test/cancel',
        );
        throw new RuntimeException('Expected CryptoScan validation exception');
    } catch (InvalidDataException $error) {
        assertSame($error->getResponse()->getStatus(), 400);
    }
    echo "PASS creation payloads, legacy invoiceCreate and validation exception\n";

    assertSame(PayCryptoClientFactory::createFromEnv()->userDetail()->getId(), 'fixture-user');
    $legacy = PayCryptoClientFactory::createFromPrivateKey('example+key', 'synthetic-secret', $url('legacy'));
    assertSame($legacy->userDetail()->getId(), 'fixture-user');
    echo "PASS legacy factory with v1 signature and private-key auth\n";
} finally {
    proc_terminate($server);
    fclose($pipes[2]);
    proc_close($server);
}
