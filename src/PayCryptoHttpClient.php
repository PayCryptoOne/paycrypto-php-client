<?php

declare(strict_types=1);

namespace PayCrypto\Client;

use cryptoscan\provider\HttpClientInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use Psr\Http\Message\ResponseInterface;

final class PayCryptoHttpClient extends Client implements HttpClientInterface
{
    public function __construct(
        string $baseUrl = 'https://api.paycrypto.one/api/v1/',
        private ?string $signingKey = null,
        private int $signatureVersion = 1,
    ) {
        parent::__construct(['base_uri' => rtrim($baseUrl, '/') . '/']);
    }

    public function sendRequest($method, $uri, array $headers = [], array $data = []): ResponseInterface
    {
        if ($this->signingKey !== null && isset($headers['public-key'])) {
            $params = $data;
            if ($this->signatureVersion === 2) {
                parse_str(explode('?', (string)$uri, 2)[1] ?? '', $query);
                $params = array_replace($query, $params);
                $headers['X-Signature-Version'] = '2';
            }
            $params['api_key'] = $headers['public-key'];
            ksort($params, SORT_STRING);
            // Match URLSearchParams form encoding used by API v1.
            $payload = str_replace('%2A', '*', http_build_query($params, '', '&', PHP_QUERY_RFC1738));
            $headers['signature'] = hash_hmac('sha256', $payload, $this->signingKey);
        }
        $options = ['headers' => $headers];
        if ($method !== 'GET' || $data !== []) {
            $options['json'] = $data;
        }
        try {
            return $this->request($method, $uri, $options);
        } catch (ClientException $exception) {
            return $exception->getResponse();
        }
    }
}
