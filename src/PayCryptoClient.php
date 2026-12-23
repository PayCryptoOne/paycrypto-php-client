<?php

declare(strict_types=1);

namespace PayCrypto\Client;

use cryptoscan\CryptoScanClient;
use cryptoscan\command\InvoiceCreate;
use cryptoscan\command\WidgetCreate;
use cryptoscan\contract\InvoiceCreatedInterface;
use cryptoscan\contract\InvoiceListInterface;
use cryptoscan\contract\WidgetCreatedInterface;
use cryptoscan\factory\HttpMessageFactory;
use cryptoscan\factory\ResponseExceptionFactory;
use cryptoscan\request\HttpRequestInterface;
use cryptoscan\response\FailureResponse;
use GuzzleHttp\Exception\ServerException;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use stdClass;

final class PayCryptoClient
{
    private CryptoScanClient $client;
    private string $publicKey;
    private ?string $privateKeyHeader;
    private PayCryptoHttpClient $httpClient;

    public function __construct(
        string $publicKey,
        string $privateKey,
        string $baseUrl = 'https://api.paycrypto.one/api/v1/',
        string $authMode = 'signature',
        int $signatureVersion = 1
    ) {
        $this->publicKey = trim($publicKey);
        $privateKey = trim($privateKey);
        $this->privateKeyHeader = $authMode === 'private-key' ? $privateKey : null;
        $this->httpClient = new PayCryptoHttpClient(
            $baseUrl,
            $this->privateKeyHeader === null ? $privateKey : null,
            $signatureVersion,
        );
        $this->client = $authMode === 'private-key'
            ? PayCryptoClientFactory::createFromPrivateKey($this->publicKey, $privateKey, $baseUrl)
            : PayCryptoClientFactory::createFromSignature($this->publicKey, $privateKey, $baseUrl, $signatureVersion);
    }

    public static function fromEnv(string $authMode = 'signature', int $signatureVersion = 1): self
    {
        return new self(
            Env::get('PAYCRYPTO_PUBLIC_KEY'),
            Env::get('PAYCRYPTO_PRIVATE_KEY'),
            Env::get('PAYCRYPTO_BASE_URL', 'https://api.paycrypto.one/api/v1/'),
            $authMode,
            $signatureVersion,
        );
    }

    /** @return list<PaymentOption> */
    public function getPaymentOptions(): array
    {
        [$payload, $statusCode] = $this->getJson('payment-options');
        if (!is_array($payload->data ?? null)) {
            throw new PayCryptoApiException('Invalid payment-options response', $statusCode, $payload);
        }

        $options = [];
        foreach ($payload->data as $option) {
            if (!$option instanceof stdClass
                || !is_string($option->cryptocurrency ?? null)
                || !is_string($option->network ?? null)
                || !is_string($option->network_label ?? null)
                || !is_string($option->icon_url ?? null)
                || !is_string($option->network_icon_url ?? null)
            ) {
                throw new PayCryptoApiException('Invalid payment-options response', $statusCode, $payload);
            }
            $options[] = new PaymentOption((array)$option);
        }
        return $options;
    }

    public function invoiceList(array $query = []): InvoiceListResponse
    {
        [$payload] = $this->getJson($this->buildInvoiceListUri($query), associative: true);
        return InvoiceListResponse::fromArray($payload);
    }

    public function invoiceSearch(string|int $query): InvoiceListInterface
    {
        return $this->client->invoiceSearch(rawurlencode((string)$query));
    }

    public function invoiceCreate(
        InvoiceCreate $command,
        ?string $backUrl = null,
        ?string $cancelUrl = null,
    ): InvoiceCreatedInterface {
        $response = $this->sendCreationRequest(HttpMessageFactory::invoiceCreate($command), [
            'back_url' => $backUrl,
            'cancel_url' => $cancelUrl,
        ]);
        return HttpMessageFactory::invoiceCreated($response);
    }

    public function widgetCreate(
        WidgetCreate $command,
        ?string $cryptocurrency = null,
        ?string $network = null,
        ?string $metadata = null,
    ): WidgetCreatedInterface {
        $response = $this->sendCreationRequest(HttpMessageFactory::widgetCreate($command), [
            'cryptocurrency' => $cryptocurrency,
            'network' => $network,
            'metadata' => $metadata,
        ]);
        return HttpMessageFactory::widgetCreated($response);
    }

    public function __call(string $name, array $arguments)
    {
        return $this->client->$name(...$arguments);
    }

    private function sendCreationRequest(HttpRequestInterface $request, array $additionalFields): ResponseInterface
    {
        $response = $this->httpClient->sendRequest(
            $request->getMethod(),
            $request->getUri(),
            $this->buildAuthHeaders(),
            array_replace(
                $request->getBody(),
                array_filter($additionalFields, static fn (?string $value): bool => $value !== null),
            ),
        );
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 400) {
            throw ResponseExceptionFactory::createByResponse($response, FailureResponse::instanceByResponse($response));
        }
        return $response;
    }

    private function getJson(string $uri, bool $associative = false): array
    {
        try {
            $response = $this->httpClient->sendRequest('GET', $uri, $this->buildAuthHeaders());
        } catch (ServerException $exception) {
            $response = $exception->getResponse();
        }
        $statusCode = $response->getStatusCode();
        $body = (string)$response->getBody();
        try {
            $payload = json_decode($body, $associative, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PayCryptoApiException('Invalid JSON response', $statusCode, $body);
        }
        $envelope = (array)$payload;
        if ($statusCode < 200 || $statusCode >= 300 || ($envelope['success'] ?? false) !== true) {
            $data = (array)($envelope['data'] ?? null);
            $message = $data['message'] ?? null;
            throw new PayCryptoApiException(
                is_string($message) && $message !== '' ? $message : 'HTTP ' . $statusCode,
                $statusCode,
                $payload,
            );
        }
        return [$payload, $statusCode];
    }

    private function buildInvoiceListUri(array $query): string
    {
        $normalized = [];
        foreach ($query as $key => $value) {
            if ($value === null) {
                continue;
            }
            $normalized[(string)$key] = (string)$value;
        }
        $queryString = http_build_query($normalized);
        return $queryString === '' ? 'invoices' : 'invoices?' . $queryString;
    }

    private function buildAuthHeaders(): array
    {
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'public-key' => $this->publicKey,
        ];
        if ($this->privateKeyHeader !== null) {
            $headers['private-key'] = $this->privateKeyHeader;
        }
        return $headers;
    }
}
