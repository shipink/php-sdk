# Shipink PHP SDK

PHP client for the [Shipink API](https://docs.shipink.io/api): orders, rates, shipments and labels, tracking, warehouses and carriers.

- Signs in for you, keeps the token and renews it before it expires.
- Requests and answers are plain arrays with the API's own field names.
- No dependencies: it uses the curl extension.
- Needs PHP 8.1 or newer.

## Install

```
composer require shipink/shipink-php
```

## Quick start

Build against the **test** environment first ([sign up](https://app.dev.shipink.io/signup)). Real cards do not work there; use the test cards from the docs.

```php
use Shipink\Client;
use Shipink\Util;

$shipink = new Client(getenv('SHIPINK_USERNAME'), getenv('SHIPINK_PASSWORD'), environment: 'test');

// 1. The warehouse you ship from
$warehouse = $shipink->warehouses->list()->items[0];

// 2. The order
$order = $shipink->orders->create([
    'customer' => [
        'name' => 'Ali Yılmaz',
        'phone' => ['main' => '905321234567'],
        'email' => ['main' => 'ali@example.com'],
        'address' => [
            'street' => 'Örnek Sokak No:1',
            'city' => 'Maltepe',
            'state' => 'İstanbul',
            'zip' => '34857',
            'country_code' => 'TR',
        ],
    ],
    'items' => [['name' => 'T-Shirt', 'quantity' => 2, 'price' => 299.90]],
    'currency' => 'TRY',
    'price' => 599.80,
]);

// 3. Prices
$package = ['weight' => 1, 'weight_unit' => 'kg', 'length' => 20, 'width' => 15, 'height' => 10, 'dimension_unit' => 'cm'];
$rates = $shipink->rates->calculate([
    'warehouse_id' => $warehouse['id'],
    'recipient' => [['city' => 'Maltepe', 'state' => 'İstanbul', 'zip' => '34857', 'country_code' => 'TR']],
    'packages' => [$package],
]);
$priced = array_values(array_filter($rates, Util::hasPrice(...)));
if ($priced === []) {
    exit("No carrier has a price for this route\n");
}
usort($priced, static fn (array $a, array $b): int => $a['carrier_service']['price'] <=> $b['carrier_service']['price']);
$rate = $priced[0];

// 4. The shipment and its label
$request = [
    'order_id' => $order['id'],
    'carrier_service_id' => $rate['carrier_service']['id'],
    'carrier_account_id' => $rate['carrier_account_id'],
    'warehouse_id' => $warehouse['id'],
    'packages' => [$package],
];
if (Util::requiresCard($rate)) { // Shipink agreement: paid from your balance / card
    foreach ($shipink->cards->all() as $card) {
        if ($card['default'] ?? false) {
            $request['card_id'] = $card['id'];
        }
    }
}
$shipment = $shipink->shipments->create($request, labelLanguage: 'tr');
echo 'label: ', $shipment['document']['labels'][0]['pdf'] ?? 'not ready', "\n";

// 5. Tracking
$tracking = $shipink->trackings->get($shipment['tracking']['id']);
echo $tracking['status']['code'], "\n"; // pending, in-transit, delivered ...
```

Requests and answers are arrays with the API's own field names (`order_id`, `country_code`), so the [API docs](https://docs.shipink.io/api) apply as written. Dates are ISO 8601 strings.

## Keep the token between requests

A PHP process normally lives for one web request, so without help every request that calls Shipink would sign in again. Give the client a token store and it signs in once:

```php
use Shipink\Token\FileTokenStore;

$shipink = new Client($username, $password, tokenStore: new FileTokenStore('/var/app/storage'));
```

`FileTokenStore` writes a file that only the PHP user can read. Give it a directory of your own that is not served over the web and that other users of the machine cannot write to; a shared one such as `/tmp` is not safe. To keep the token in APCu, Redis or your framework's cache instead, implement `Shipink\Token\TokenStore` (two methods, `load` and `save`).

Within one process, create one `Client` and share it: that reuses the token and the connection.

## What is covered

| Property | Methods |
|---|---|
| `orders` | `list`, `all`, `get`, `create`, `update`, `delete` |
| `shipments` | `list`, `all`, `get`, `create`, `delete` (cancel) |
| `rates` | `calculate` |
| `trackings` | `get` |
| `addresses` | `list`, `all`, `get`, `create`, `update`, `delete` |
| `warehouses` | `list`, `all`, `get`, `create`, `update`, `delete` |
| `carriers`, `carrierServices` | `list` |
| `carrierAccounts`, `cards` | `list`, `all` |

## Lists

`list(page: 1, limit: 10)` returns one `Page` (`->items`, `->total`, `->hasMore()`); `limit` is at most 100. `all()` fetches the pages as you iterate:

```php
foreach ($shipink->orders->all() as $order) {
    // ...
}
```

The address book can be filtered: `$shipink->addresses->list(name: 'Ali', phone: '905321234567')`.

## Errors

Everything the SDK throws is a `Shipink\Exception\ShipinkException`:

| Exception | When |
|---|---|
| `ApiException` | The API answered with an error |
| `AuthException` | Wrong username or password (an `ApiException`) |
| `TimeoutException` | The time limit ran out |
| `ConnectionException` | The API could not be reached, or the connection broke |

```php
use Shipink\ErrorCode;
use Shipink\Exception\ApiException;

try {
    $shipink->shipments->create($request);
} catch (ApiException $e) {
    if ($e->errorCode === ErrorCode::INVALID_INPUT) {
        foreach ($e->details as $detail) {
            echo $detail['field'], ': ', $detail['error'], "\n";
        }
        echo $e->carrierError(), "\n"; // the carrier's own message, when there is one
    } else {
        throw $e;
    }
}
```

Branch on `$e->errorCode` (`ErrorCode`), not on the message: the message is localized. `$e->status` is the HTTP status and `$e->body` the start of the raw answer.

## Creating shipments safely

`shipments->create` waits for the carrier (up to 45 seconds) and is **not idempotent**.

- The SDK repeats it only when the API answers `CARRIER_UNAVAILABLE` or `SHIPMENT_CARRIER_REQUEST_TIMEOUT`. In those cases no shipment was created and any charge was reverted.
- If it ends in a `TimeoutException` or a `ConnectionException`, the shipment **may exist**. Look for your order in `shipments->list()` before you send it again, or you may buy a second label.
- It can outlast PHP's `max_execution_time` (30 seconds by default on web servers). Create shipments from a queue worker or raise the limit.
- Cash on delivery: add `'payment' => ['type' => 'CODCash', 'amount' => 599.80, 'currency' => 'TRY']`. Pass `'payment_type' => ['CODCash']` to `rates->calculate` to list only the services that support it.
- Returns: `'direction' => 'incoming'`.

## Good to know

- Prices exclude VAT. On Shipink agreements `carrier_service.charge` (or `charge_try`) is what is debited from your balance.
- A rate price of `0` means "no price for this route", not free. Check `Util::hasPrice($rate)`.
- `delivery_time` is in hours.
- A label link returns 404 until `Util::isLabelReady($label)`.
- Optional fields may be missing from an answer; read them with `??`.
- Tracking status codes are in `Shipink\TrackingStatus`.

## Options

| Argument | Default | |
|---|---|---|
| `environment` | `'production'` | `'test'` is `https://api.dev.shipink.io` |
| `baseUrl` | – | Overrides `environment` |
| `timeout` | 30 | Seconds, the time limit of one request |
| `shipmentTimeout` | 60 | The same for `shipments->create`; keep it above 45 |
| `maxRetries` | 2 | Reads on network / gateway errors, and anything the API marks retryable. `0` turns it off |
| `tokenStore` | – | Keeps the token between PHP requests |
| `sender` | curl | Your own HTTP client: implement `Shipink\Http\Sender`. For a proxy, `new CurlSender(curlOptions: [CURLOPT_PROXY => '...'])` is enough |

## Development

```
composer install
composer test
composer analyse
```

The client tests run in memory; the curl tests talk to PHP's built-in server on localhost. They make no calls to Shipink.

## License

[MIT](LICENSE)
