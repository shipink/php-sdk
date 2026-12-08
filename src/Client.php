<?php

declare(strict_types=1);

namespace Shipink;

use Shipink\Http\CurlSender;
use Shipink\Http\Sender;
use Shipink\Internal\Transport;
use Shipink\Resource\Addresses;
use Shipink\Resource\CarrierAccounts;
use Shipink\Resource\Carriers;
use Shipink\Resource\CarrierServices;
use Shipink\Resource\Cards;
use Shipink\Resource\Orders;
use Shipink\Resource\Rates;
use Shipink\Resource\Shipments;
use Shipink\Resource\Trackings;
use Shipink\Resource\Warehouses;
use Shipink\Token\TokenStore;

/**
 * The Shipink API client.
 *
 *     $shipink = new Shipink\Client($username, $password, environment: 'test');
 *     $order = $shipink->orders->get('fF3jGNEosBXM');
 *
 * It signs in on the first call, keeps the token and renews it before it expires. Requests and answers
 * are arrays with the API's own field names.
 */
final class Client
{
    public const ENVIRONMENTS = [
        'production' => 'https://api.shipink.io',
        'test' => 'https://api.dev.shipink.io',
    ];

    /** Orders. An order must exist before a shipment can be created for it. */
    public readonly Orders $orders;

    /** Shipments and their labels. */
    public readonly Shipments $shipments;

    /** Shipping prices. */
    public readonly Rates $rates;

    /** Delivery status. */
    public readonly Trackings $trackings;

    /** The address book: saved customer and recipient addresses. */
    public readonly Addresses $addresses;

    /** Warehouses: the addresses you ship from. */
    public readonly Warehouses $warehouses;

    /** The carriers available in Shipink. */
    public readonly Carriers $carriers;

    /** The services the carriers offer. */
    public readonly CarrierServices $carrierServices;

    /** The carrier accounts linked to your Shipink account. */
    public readonly CarrierAccounts $carrierAccounts;

    /** Payment cards. A card id is needed to create shipments on Shipink agreements. */
    public readonly Cards $cards;

    /**
     * @param string $username the e-mail address you sign in to Shipink with
     * @param string $environment 'production' or 'test'
     * @param string|null $baseUrl overrides the environment
     * @param float $timeout seconds, the time limit of one request
     * @param float $shipmentTimeout the same for creating a shipment, which waits for the carrier; keep it above 45
     * @param int $maxRetries reads on network and gateway errors, and anything the API marks retryable; 0 turns it off
     * @param Sender|null $sender your own HTTP client; curl when null
     * @param TokenStore|null $tokenStore keeps the token between PHP requests; without one every PHP request signs in again
     * @param callable|null $clock for tests
     * @param callable|null $sleep for tests
     */
    public function __construct(
        string $username,
        #[\SensitiveParameter] string $password,
        string $environment = 'production',
        ?string $baseUrl = null,
        float $timeout = 30.0,
        float $shipmentTimeout = 60.0,
        int $maxRetries = 2,
        ?Sender $sender = null,
        ?TokenStore $tokenStore = null,
        ?callable $clock = null,
        ?callable $sleep = null,
    ) {
        if ($username === '' || $password === '') {
            throw new \InvalidArgumentException('Shipink: username and password are required.');
        }
        if (!isset(self::ENVIRONMENTS[$environment])) {
            throw new \InvalidArgumentException("Shipink: environment must be 'production' or 'test'.");
        }
        if ($timeout <= 0 || $shipmentTimeout <= 0) {
            throw new \InvalidArgumentException('Shipink: timeouts must be positive.');
        }
        if ($maxRetries < 0) {
            throw new \InvalidArgumentException('Shipink: maxRetries cannot be negative.');
        }

        $transport = new Transport(
            rtrim($baseUrl ?? self::ENVIRONMENTS[$environment], '/'),
            $username,
            $password,
            $timeout,
            $shipmentTimeout,
            $maxRetries,
            $sender ?? new CurlSender(),
            $tokenStore,
            $clock,
            $sleep,
        );

        $this->orders = new Orders($transport);
        $this->shipments = new Shipments($transport);
        $this->rates = new Rates($transport);
        $this->trackings = new Trackings($transport);
        $this->addresses = new Addresses($transport);
        $this->warehouses = new Warehouses($transport);
        $this->carriers = new Carriers($transport);
        $this->carrierServices = new CarrierServices($transport);
        $this->carrierAccounts = new CarrierAccounts($transport);
        $this->cards = new Cards($transport);
    }
}
