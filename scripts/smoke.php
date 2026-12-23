<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PayCrypto\Client\Env;
use PayCrypto\Client\PayCryptoApiException;
use PayCrypto\Client\PayCryptoClient;

try {
    $baseUrl = Env::get('PAYCRYPTO_BASE_URL');
    $client = new PayCryptoClient(
        Env::get('PAYCRYPTO_PUBLIC_KEY'),
        Env::get('PAYCRYPTO_PRIVATE_KEY'),
        $baseUrl,
    );
    echo json_encode(['ok' => true, 'payment_options' => count($client->getPaymentOptions())]) . PHP_EOL;
} catch (Throwable $error) {
    $status = $error instanceof PayCryptoApiException ? " (HTTP {$error->getStatusCode()})" : '';
    fwrite(STDERR, "Payment options smoke failed{$status}" . PHP_EOL);
    exit(1);
}
