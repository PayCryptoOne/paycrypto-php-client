# PayCrypto PHP Client

Клиент для платежного API PayCrypto. Поддерживает каталог монет и сетей мерчанта, инвойсы, виджет и курсы валют.

- **Packagist:** [paycryptoone/paycrypto-php-client](https://packagist.org/packages/paycryptoone/paycrypto-php-client)
- **GitHub:** [PayCryptoOne/paycrypto-php-client](https://github.com/PayCryptoOne/paycrypto-php-client)

## Установка

```bash
composer require paycryptoone/paycrypto-php-client
```

## Инициализация из переменных окружения

Передайте `PAYCRYPTO_PUBLIC_KEY`, `PAYCRYPTO_PRIVATE_KEY` и при необходимости `PAYCRYPTO_BASE_URL` через окружение процесса PHP.

```php
<?php

use PayCrypto\Client\PayCryptoClient;

$client = PayCryptoClient::fromEnv();
```

## Примеры по эндпоинтам

### Доступные монеты и сети — `GET /api/v1/payment-options`

Метод `getPaymentOptions()` возвращает список объектов `PaymentOption` с парами монеты и сети, доступными для приёма платежей по активным кошелькам мерчанта. Параметры запроса отсутствуют. Если каталог пуст, метод возвращает `[]`.

```php
$options = $client->getPaymentOptions();
foreach ($options as $option) {
    echo $option->getCryptocurrency(), ' ', $option->getNetwork(), ' ', $option->getNetworkLabel(), PHP_EOL;
}
```

Методы `getIconUrl()` и `getNetworkIconUrl()` возвращают адреса иконок из API. В `toArray()` сохраняются дополнительные поля записи. Ошибки API и некорректный формат ответа представлены `PayCryptoApiException` с методами `getStatusCode()` и `getResponseBody()`.

### Создание инвойса — `invoice` (POST)

```php
use cryptoscan\command\InvoiceCreate;

$option = $options[0] ?? throw new RuntimeException('Нет доступных способов оплаты');
$cmd = new InvoiceCreate(10.5, 'order-' . time());
$cmd->setCurrency('USD')
    ->setCryptocurrency($option->getCryptocurrency())
    ->setNetwork($option->getNetwork())
    ->setMetadata('my-order');
$result = $client->invoiceCreate(
    $cmd,
    backUrl: 'https://shop.example.com/order/return',
    cancelUrl: 'https://shop.example.com/order/cancel',
);
$invoiceId = $result->getId();
$wallet = $result->getWallet();
$finalAmount = $result->getFinalAmount();
```

### Виджет инвойса — `invoice/widget` (POST)

```php
use cryptoscan\command\WidgetCreate;

$widget = new WidgetCreate(7.5, 'widget-order-' . time());
$widget->setCurrency('USD')->setLang('ru-RU')->setWidgetDescription('Оплата заказа');
$result = $client->widgetCreate(
    $widget,
    cryptocurrency: $option->getCryptocurrency(),
    network: $option->getNetwork(),
    metadata: 'my-order',
);
$widgetUrl = $result->getWidgetUrl();
$invoiceId = $result->getId();
```

### Получить инвойс по ID — `invoice/:id` (GET)

```php
$detail = $client->invoiceDetail($invoiceId);
$detail->getId();
$detail->getClientReferenceId();
$detail->getStatus();
$detail->getFinalAmount();
```

### Список инвойсов — `invoices` (GET)

```php
$list = $client->invoiceList([
    'status' => 'paid_all',
    'client_reference_id' => 'order',
    'created_at_from' => 1700000000,
    'created_at_to' => 1700003600,
    'sort_by' => 'created_at',
    'sort_order' => 'desc',
    'limit' => 20,
    'offset' => 0,
]);
$items = $list->getItems();
$total = $list->getTotal();
```

### Поиск инвойсов — `invoice?query=` (GET)

```php
$list = $client->invoiceSearch('order-123');
$items = $list->getItems();
```

### Подтверждение оплаты инвойса — `invoice/confirm/:id` (PUT)

```php
use cryptoscan\command\InvoiceConfirm;

$confirm = new InvoiceConfirm($invoiceId, $paidTransactionId);
$result = $client->invoiceConfirm($confirm);
$status = $result->getStatus();
```

### Текущий пользователь — `user` (GET)

```php
$user = $client->userDetail();
$userId = $user->getId();
```

### Список курсов — `currency-rate` (GET)

```php
$rates = $client->currencyRate();
$items = $rates->getItems();
```

### Статус курса по валюте — `currency-rate/:currency/status` (GET)

```php
$status = $client->currencyRateStatus('USD');
$supported = $status->isSupported();
```

## Миграция с 1.1

- `InvoiceListItem::getId()` возвращает строку. API использует UUID для просмотра и подтверждения инвойса. Если сохранился только числовой ID, найдите инвойс по точному `client_reference_id` через `invoiceSearch()` и сохраните UUID из результата. Текущая валидация `GET /invoices` ограничивает фильтр `id` 32 символами. Для точного поиска по UUID используйте `invoiceDetail()`.
- Заголовок `private-key` устарел и может быть отключён на сервере. Используйте `PayCryptoClient::fromEnv()` или передайте `authMode: 'signature'` в конструктор. Подпись v1 остаётся режимом по умолчанию. При `signatureVersion: 2` параметры запроса, включая фильтры и пагинацию, также входят в подпись.
- В ответах автоматически оплаченные инвойсы имеют статус `completed`, включая позднюю оплату. Для выборки всех оплаченных инвойсов, включая ручные подтверждения, используйте фильтр `paid_all`.
- Для ручного подтверждения передавайте идентификатор фактической транзакции. API проверяет платёж и может вернуть 4xx при несовпадении суммы, адреса или статуса. Для `back_url` и `cancel_url` используйте публичные HTTP(S) URL без учётных данных. `GET /invoices` отклоняет неизвестные параметры и допускает `limit` от 1 до 100.
- Для каталога и списка с пагинацией используйте `PayCryptoClient::fromEnv()`. Существующие методы `PayCryptoClientFactory` по-прежнему возвращают `CryptoScanClient` для интеграций, которые используют этот тип напрямую.

```php
$client = PayCryptoClient::fromEnv(signatureVersion: 2);
foreach ($client->invoiceSearch('order-123')->getItems() as $item) {
    if ($item->getClientReferenceId() === 'order-123') {
        $detail = $client->invoiceDetail($item->getId());
        break;
    }
}
```

## Проверки

- `composer test` запускает контрактные тесты на локальном mock API.
- `composer smoke` делает read-only запрос каталога. Укажите адрес mock или staging API с суффиксом `/api/v1` и тестовые ключи через `PAYCRYPTO_BASE_URL`, `PAYCRYPTO_PUBLIC_KEY` и `PAYCRYPTO_PRIVATE_KEY`. Скрипт выводит количество вариантов оплаты.
- `composer e2e` создаёт тестовые инвойсы на указанном стенде. Используйте тестового мерчанта с доступной парой монеты и сети. Контракт ручного подтверждения проверяется на mock API.
