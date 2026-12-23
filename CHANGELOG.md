# Changelog

## 2.0.0 (не опубликована)

- Добавлены `PayCryptoClient::getPaymentOptions()`, модель `PaymentOption` и `PayCryptoApiException` с HTTP-статусом и телом ответа.
- `InvoiceListItem::getId()` возвращает строковый UUID. Примеры перехода описаны в [миграции с 1.1](README.md#миграция-с-11).
- Добавлены `PayCryptoClient::fromEnv()` и опциональная подпись с параметрами запроса через `signatureVersion: 2`. Подпись v1 остаётся режимом по умолчанию.
- `invoiceCreate()` принимает `backUrl` и `cancelUrl`, а `widgetCreate()` принимает `cryptocurrency`, `network` и `metadata`.
- Добавлены контрактные тесты и read-only smoke для каталога.
