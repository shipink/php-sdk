<?php

// The README quick start as a runnable script. Needs a test account:
//
//     SHIPINK_USERNAME=... SHIPINK_PASSWORD=... php examples/quickstart.php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Shipink\Client;
use Shipink\Util;

$shipink = new Client((string) getenv('SHIPINK_USERNAME'), (string) getenv('SHIPINK_PASSWORD'), environment: 'test');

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
