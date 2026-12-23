<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use cryptoscan\command\InvoiceCreate;
use cryptoscan\command\WidgetCreate;
use cryptoscan\contract\FailureInterface;
use cryptoscan\exception\AuthFailureException;
use cryptoscan\exception\ClientFailureException;
use cryptoscan\exception\InvalidDataException;
use PayCrypto\Client\Env;
use PayCrypto\Client\PayCryptoClient;

final class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;

    public function run(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo "PASS {$name}\n";
        } catch (Throwable $e) {
            $this->failed++;
            echo "FAIL {$name}: {$e->getMessage()}\n";
        }
    }

    public function finish(): void
    {
        echo json_encode([
            'passed' => $this->passed,
            'failed' => $this->failed,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        if ($this->failed > 0) {
            exit(1);
        }
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertFailureStatus(ClientFailureException $e, int $expectedStatus): void
{
    $response = $e->getResponse();
    if (!$response instanceof FailureInterface) {
        throw new RuntimeException('Failure response is not available');
    }
    assertTrue($response->getStatus() === $expectedStatus, "Expected status {$expectedStatus}, got {$response->getStatus()}");
}

function run(): void
{
    $runner = new TestRunner();
    $baseUrl = Env::get('PAYCRYPTO_BASE_URL');
    $publicKey = Env::get('PAYCRYPTO_PUBLIC_KEY');
    $client = new PayCryptoClient($publicKey, Env::get('PAYCRYPTO_PRIVATE_KEY'), $baseUrl);
    $option = $client->getPaymentOptions()[0] ?? null;
    if ($option === null) {
        throw new RuntimeException('E2E requires a merchant with an available payment option');
    }
    $invoiceId = '';
    $orderId = 'paycrypto-e2e-' . time();
    $widgetOrderId = 'paycrypto-widget-' . time();

    $runner->run('invoiceCreate signature', function () use ($client, $option, $orderId, &$invoiceId): void {
        $command = new InvoiceCreate(15.75, $orderId);
        $command->setCurrency('USD')
            ->setCryptocurrency($option->getCryptocurrency())
            ->setNetwork($option->getNetwork())
            ->setMetadata('paycrypto-php-e2e');
        $result = $client->invoiceCreate($command);
        assertTrue($result->isSuccess() === true, 'invoiceCreate isSuccess=false');
        $invoiceId = $result->getId();
        assertTrue(is_string($invoiceId) && $invoiceId !== '', 'invoice UUID is empty');
        assertTrue($result->getFinalAmount() !== '', 'final amount is empty');
        assertTrue($result->getWallet() !== '', 'wallet is empty');
    });

    $runner->run('invoiceDetail', function () use ($client, $orderId, &$invoiceId): void {
        $detail = $client->invoiceDetail($invoiceId);
        assertTrue($detail->isSuccess() === true, 'invoiceDetail isSuccess=false');
        assertTrue($detail->getId() === $invoiceId, 'invoiceDetail id mismatch');
        assertTrue($detail->getClientReferenceId() === $orderId, 'client_reference_id mismatch');
    });

    $runner->run('invoiceList', function () use ($client, $orderId): void {
        $list = $client->invoiceList([
            'client_reference_id' => $orderId,
            'limit' => 20,
            'offset' => 0,
            'sort_by' => 'created_at',
            'sort_order' => 'desc',
        ]);
        assertTrue($list->isSuccess() === true, 'invoiceList isSuccess=false');
        assertTrue($list->getTotal() >= 1, 'invoiceList total must be >= 1');
        assertTrue(count($list->getItems()) > 0, 'invoiceList returned empty list');
        $matched = false;
        foreach ($list->getItems() as $item) {
            if ($item->getClientReferenceId() === $orderId) {
                $matched = true;
                break;
            }
        }
        assertTrue($matched, 'invoiceList missing created invoice');
    });

    $runner->run('invoiceSearch', function () use ($client, $orderId): void {
        $list = $client->invoiceSearch($orderId);
        assertTrue($list->isSuccess() === true, 'invoiceSearch isSuccess=false');
        assertTrue(count($list->getItems()) > 0, 'invoiceSearch returned empty list');
    });

    $runner->run('widgetCreate', function () use ($client, $option, $widgetOrderId): void {
        $widget = new WidgetCreate(7.3, $widgetOrderId);
        $widget->setCurrency('USD')->setLang('ru-RU')->setWidgetDescription('paycrypto php client e2e');
        $result = $client->widgetCreate(
            $widget,
            cryptocurrency: $option->getCryptocurrency(),
            network: $option->getNetwork(),
        );
        assertTrue($result->isSuccess() === true, 'widgetCreate isSuccess=false');
        assertTrue(is_string($result->getId()) && $result->getId() !== '', 'widget invoice UUID is empty');
        assertTrue($result->getWidgetUrl() !== '', 'widget url is empty');
    });

    $runner->run('userDetail', function () use ($client): void {
        $user = $client->userDetail();
        assertTrue($user->isSuccess() === true, 'userDetail isSuccess=false');
        assertTrue($user->getId() !== '', 'user id is empty');
    });

    $runner->run('currencyRate', function () use ($client): void {
        $rates = $client->currencyRate();
        assertTrue($rates->isSuccess() === true, 'currencyRate isSuccess=false');
        assertTrue(count($rates->getItems()) > 0, 'currencyRate list is empty');
    });

    $runner->run('currencyRateStatus', function () use ($client): void {
        $status = $client->currencyRateStatus('USD');
        assertTrue($status->isSuccess() === true, 'currencyRateStatus isSuccess=false');
        assertTrue($status->isSupported() === true, 'USD must be supported');
    });

    $runner->run('negative 400 duplicate client_reference_id', function () use ($client, $orderId): void {
        $command = new InvoiceCreate(1.1, $orderId);
        try {
            $client->invoiceCreate($command);
            throw new RuntimeException('Expected InvalidDataException');
        } catch (InvalidDataException $e) {
            assertFailureStatus($e, 400);
        }
    });

    $runner->run('negative 404 invoiceDetail not found', function () use ($client): void {
        try {
            $client->invoiceDetail('00000000-0000-0000-0000-000000000000');
            throw new RuntimeException('Expected ClientFailureException');
        } catch (ClientFailureException $e) {
            assertFailureStatus($e, 404);
        }
    });

    $runner->run('negative 401 invalid signature', function () use ($publicKey, $baseUrl): void {
        $badClient = new PayCryptoClient($publicKey, 'bad_private_key', $baseUrl);
        try {
            $badClient->userDetail();
            throw new RuntimeException('Expected AuthFailureException');
        } catch (AuthFailureException $e) {
            assertFailureStatus($e, 401);
        }
    });

    $runner->finish();
}

run();
