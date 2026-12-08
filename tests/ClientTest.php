<?php

declare(strict_types=1);

namespace Shipink\Tests;

use PHPUnit\Framework\TestCase;
use Shipink\Client;
use Shipink\ErrorCode;
use Shipink\Exception\ApiException;
use Shipink\Exception\AuthException;
use Shipink\Exception\ConnectionException;
use Shipink\Exception\ShipinkException;
use Shipink\Exception\TimeoutException;
use Shipink\Token\FileTokenStore;
use Shipink\TrackingStatus;
use Shipink\Util;

final class ClientTest extends TestCase
{
    private const ONE_ORDER = '{"success":true,"meta":{"status":200},"data":{"id":"fF3jGNEosBXM","status":"created"}}';
    private const ONE_SHIPMENT = '{"success":true,"data":{"id":"17ebb574","tracking":{"id":"SP123"}}}';
    private const NEW_SHIPMENT = [
        'order_id' => 'Nc220IyHvpV_',
        'carrier_service_id' => 'aras_standart',
        'carrier_account_id' => 'efd4158f',
        'warehouse_id' => 'b4213a03',
        'packages' => [['weight' => 1.0, 'weight_unit' => 'kg']],
    ];

    // ─── Signing in ─────────────────────────────────────────────────────────

    public function testSignsInOnTheFirstCallAndReusesTheToken(): void
    {
        $api = FakeApi::always(200, self::ONE_ORDER);
        $shipink = $api->client();
        self::assertSame([], $api->calls);

        self::assertSame('fF3jGNEosBXM', $shipink->orders->get('a')['id']);
        $shipink->orders->get('b');

        self::assertCount(1, $api->tokenCalls());
        self::assertSame('{"username":"user@example.com","password":"secret"}', $api->tokenCalls()[0]['body']);
        self::assertNull($api->tokenCalls()[0]['token']);
        self::assertSame(['access-1', 'access-1'], array_column($api->apiCalls(), 'token'));
    }

    public function testRenewsWithTheRefreshTokenShortlyBeforeExpiry(): void
    {
        $api = FakeApi::always(200, self::ONE_ORDER);
        $shipink = $api->client();

        $shipink->orders->get('a');
        $api->now += 3600 - 61;
        $shipink->orders->get('b');
        self::assertCount(1, $api->tokenCalls());

        $api->now += 2;
        $shipink->orders->get('c');
        self::assertCount(2, $api->tokenCalls());
        self::assertSame('{"refresh_token":"refresh-1"}', $api->tokenCalls()[1]['body']);
        self::assertSame('access-2', $api->apiCalls()[2]['token']);
    }

    public function testFallsBackToLoginWhenTheRefreshTokenIsRejected(): void
    {
        $api = FakeApi::always(200, self::ONE_ORDER);
        $shipink = $api->client();
        $shipink->orders->get('a');

        $api->token = static fn (array $call): ?array => str_contains($call['body'], 'refresh_token')
            ? [401, '{"error":"invalid_grant"}']
            : null;
        $api->now += 2 * 3600;
        $shipink->orders->get('b');

        self::assertCount(3, $api->tokenCalls());
        self::assertStringContainsString('password', $api->tokenCalls()[2]['body']);
        self::assertSame('access-2', $api->apiCalls()[1]['token']);
    }

    public function testARejectedTokenIsRenewedAndTheRequestSentOnceMore(): void
    {
        $api = new FakeApi(static fn (array $call): array => $call['token'] === 'access-1' ? [401, ''] : [200, self::ONE_ORDER]);

        self::assertSame('fF3jGNEosBXM', $api->client()->orders->get('a')['id']);
        self::assertSame(['access-1', 'access-2'], array_column($api->apiCalls(), 'token'));
        self::assertSame([], $api->delays);
    }

    public function testASecond401IsAnError(): void
    {
        $api = FakeApi::always(401, '');

        try {
            $api->client()->orders->get('a');
            self::fail('expected an ApiException');
        } catch (ApiException $e) {
            self::assertSame(401, $e->status);
            self::assertNull($e->errorCode);
            self::assertCount(2, $api->apiCalls());
        }
    }

    public function testWrongCredentialsAreAnAuthError(): void
    {
        $api = FakeApi::always(200, self::ONE_ORDER);
        $api->token = static fn (): array => [401, '{"error":"invalid_grant","error_description":"Invalid user credentials"}'];

        try {
            $api->client()->orders->get('a');
            self::fail('expected an AuthException');
        } catch (AuthException $e) {
            self::assertSame('invalid_grant', $e->errorCode);
            self::assertSame('Invalid user credentials', $e->getMessage());
            self::assertSame(401, $e->status);
            self::assertSame([], $api->apiCalls());
        }
    }

    public function testATokenWithoutALifetimeIsStillRenewed(): void
    {
        $api = FakeApi::always(200, self::ONE_ORDER);
        $api->token = static fn (): array => [200, '{"data":{"access_token":"wrapped"}}'];
        $shipink = $api->client();

        $shipink->orders->get('a');
        self::assertSame('wrapped', $api->apiCalls()[0]['token']);
        $api->now += 241; // 300 s default, renewed 60 s early
        $shipink->orders->get('b');
        self::assertCount(2, $api->tokenCalls());
    }

    public function testATokenStoreCarriesTheTokenToTheNextPhpRequest(): void
    {
        $directory = sys_get_temp_dir() . '/shipink-test-' . bin2hex(random_bytes(6));
        mkdir($directory);
        try {
            $api = FakeApi::always(200, self::ONE_ORDER);
            $api->client(new FileTokenStore($directory))->orders->get('a');

            // A new client, as in the next PHP request: no login.
            $second = $api->client(new FileTokenStore($directory));
            $second->orders->get('b');
            self::assertCount(1, $api->tokenCalls());
            self::assertSame('access-1', $api->apiCalls()[1]['token']);

            // Once it expired, the kept refresh token is used.
            $api->now += 3600;
            $api->client(new FileTokenStore($directory))->orders->get('c');
            self::assertSame('{"refresh_token":"refresh-1"}', $api->tokenCalls()[1]['body']);

            $files = glob($directory . '/shipink-token-*.json') ?: [];
            self::assertCount(1, $files);
            self::assertStringContainsString('access-2', (string) file_get_contents($files[0]));
        } finally {
            array_map('unlink', glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }

    public function testALoginServiceThatIsDownIsNotAnAuthError(): void
    {
        $api = FakeApi::always(200, self::ONE_ORDER);
        $api->token = static fn (): array => [503, '<html>Service Unavailable</html>'];

        try {
            $api->client()->orders->get('a');
            self::fail('expected an ApiException');
        } catch (ApiException $e) {
            self::assertNotInstanceOf(AuthException::class, $e);
            self::assertSame(503, $e->status);
        }
    }

    public function testAFailingRefreshIsNotMistakenForAnExpiredOne(): void
    {
        $api = FakeApi::always(200, self::ONE_ORDER);
        $shipink = $api->client();
        $shipink->orders->get('a');

        $api->token = static fn (): array => [502, ''];
        $api->now += 2 * 3600;
        try {
            $shipink->orders->get('b');
            self::fail('expected an ApiException');
        } catch (ApiException $e) {
            self::assertSame(502, $e->status);
            self::assertCount(2, $api->tokenCalls()); // login, failed refresh; no second login
        }

        // The refresh token is still good once the service is back.
        $api->token = null;
        $shipink->orders->get('c');
        self::assertSame('{"refresh_token":"refresh-1"}', $api->tokenCalls()[2]['body']);
    }

    public function testARejectedRefreshTokenIsNotOfferedAgain(): void
    {
        $api = FakeApi::always(200, self::ONE_ORDER);
        $shipink = $api->client();
        $shipink->orders->get('a');

        $api->token = static fn (): array => [401, '{"error":"invalid_grant"}'];
        $api->now += 2 * 3600;
        foreach (['b', 'c'] as $id) {
            try {
                $shipink->orders->get($id);
                self::fail('expected an AuthException');
            } catch (AuthException) {
            }
        }

        // login; refresh + login; login only
        self::assertCount(4, $api->tokenCalls());
        self::assertStringContainsString('password', $api->tokenCalls()[3]['body']);
    }

    public function testTheFileTokenStoreReadsOnlyItsOwnFiles(): void
    {
        $directory = sys_get_temp_dir() . '/shipink-test-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $token = ['access' => 'a', 'refresh' => 'r', 'expires_at' => 5000.0];
        try {
            $store = new FileTokenStore($directory);
            $store->save('k', $token);
            self::assertSame($token, $store->load('k'));

            // A link to a token file somewhere else is not followed.
            $elsewhere = $directory . '/elsewhere.json';
            rename($directory . '/shipink-token-k.json', $elsewhere);
            if (@symlink($elsewhere, $directory . '/shipink-token-k.json')) {
                self::assertNull($store->load('k'));
            }

            // A directory that is not there keeps nothing, and leaves nothing in the system's own.
            $before = glob(sys_get_temp_dir() . '/shipink*') ?: [];
            $missing = new FileTokenStore($directory . '/missing');
            $missing->save('k', $token);
            self::assertNull($missing->load('k'));
            self::assertSame($before, glob(sys_get_temp_dir() . '/shipink*') ?: []);

            $this->expectException(\InvalidArgumentException::class);
            new FileTokenStore('');
        } finally {
            array_map('unlink', glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }

    // ─── Reading answers ────────────────────────────────────────────────────

    public function testA2xxAnswerThatIsNotJsonIsAnError(): void
    {
        $api = FakeApi::always(200, '<html>Welcome to the proxy</html>');

        try {
            $api->client()->carriers->list();
            self::fail('expected an ApiException');
        } catch (ApiException $e) {
            self::assertSame(200, $e->status);
            self::assertStringContainsString('not JSON', $e->getMessage());
        }
    }

    public function testAnEmptyBodyIsSentAsAnObject(): void
    {
        $api = FakeApi::always(200, self::ONE_ORDER);

        $api->client()->orders->update('a', []);

        self::assertSame('{}', $api->apiCalls()[0]['body']);
    }

    public function testReadsWrappedAndBareAnswers(): void
    {
        $api = new FakeApi(static fn (array $call): array => str_starts_with($call['path'], '/orders')
            ? [200, '{"id":"bare","price":12.5}']
            : [200, self::ONE_SHIPMENT]);
        $shipink = $api->client();

        self::assertSame(['id' => 'bare', 'price' => 12.5], $shipink->orders->get('a'));
        self::assertSame('SP123', $shipink->shipments->get('b')['tracking']['id']);
    }

    public function testReadsATrackingAndEncodesTheId(): void
    {
        $api = FakeApi::always(200, '{"success":true,"data":{"id":"SP123","status":{"code":"in-transit"},"history":[{"code":"pending"}]}}');

        $tracking = $api->client()->trackings->get('SP 1/2');

        self::assertSame('/trackings/SP%201%2F2', $api->apiCalls()[0]['path']);
        self::assertSame(TrackingStatus::IN_TRANSIT, $tracking['status']['code']);
    }

    public function testAnAnswerWithoutDataIsAnErrorOnlyWhereAnObjectIsExpected(): void
    {
        $api = FakeApi::always(200, '{"success":true,"meta":{"message":"ok"}}');
        $shipink = $api->client();

        self::assertSame([], $shipink->carriers->list());
        $shipink->orders->delete('a');
        self::assertSame('DELETE', $api->apiCalls()[1]['method']);

        $this->expectException(ApiException::class);
        $shipink->orders->get('a');
    }

    public function testDeleteAcceptsAnEmptyAnswer(): void
    {
        $api = FakeApi::always(204, '');

        $api->client()->shipments->delete('s1');

        self::assertSame('/shipments/s1', $api->apiCalls()[0]['path']);
        self::assertNull($api->apiCalls()[0]['body']);
    }

    // ─── Lists ──────────────────────────────────────────────────────────────

    public function testListsOnePage(): void
    {
        $api = FakeApi::always(200, '{"success":true,"meta":{"total":21},"data":[{"id":"c1","default":true},{"id":"c2"}]}');
        $shipink = $api->client();

        $page = $shipink->cards->list(page: 2, limit: 2);

        self::assertSame('/cards?page=2&limit=2', $api->apiCalls()[0]['path']);
        self::assertSame(['c1', 'c2'], array_column($page->items, 'id'));
        self::assertSame(21, $page->total);
        self::assertTrue($page->hasMore());

        $shipink->cards->list();
        self::assertSame('/cards?page=1&limit=10', $api->apiCalls()[1]['path']);
    }

    public function testHasMoreWithoutATotalDependsOnAFullPage(): void
    {
        $shipink = FakeApi::always(200, '[{"id":"a"},{"id":"b"}]')->client();

        self::assertTrue($shipink->orders->list(1, 2)->hasMore());
        self::assertFalse($shipink->orders->list(1, 3)->hasMore());
        self::assertNull($shipink->orders->list(1, 3)->total);
    }

    public function testAllWalksEveryPageLazily(): void
    {
        $api = new FakeApi(static function (array $call): array {
            $count = str_contains($call['path'], 'page=1&') ? 100 : 50;
            return [200, '{"success":true,"meta":{"total":150},"data":[' . implode(',', array_fill(0, $count, '{"id":"x"}')) . ']}'];
        });

        $orders = $api->client()->orders->all();
        self::assertSame([], $api->calls);

        $seen = 0;
        foreach ($orders as $order) {
            $seen++;
            if ($seen === 1) {
                self::assertCount(1, $api->apiCalls());
            }
        }
        self::assertSame(150, $seen);
        self::assertCount(2, $api->apiCalls());
        self::assertSame('/orders?page=2&limit=100', $api->apiCalls()[1]['path']);
    }

    public function testRejectsPagesOutOfRangeWithoutCalling(): void
    {
        $api = FakeApi::always(200, '[]');
        $shipink = $api->client();

        foreach ([
            static fn () => $shipink->orders->list(0, 10),
            static fn () => $shipink->orders->list(1, 101),
            static fn () => $shipink->orders->get(''),
        ] as $call) {
            try {
                $call();
                self::fail('expected an InvalidArgumentException');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame([], $api->calls);
    }

    public function testFiltersAddressesAndCarrierServices(): void
    {
        $api = FakeApi::always(200, '{"success":true,"data":[]}');
        $shipink = $api->client();

        $page = $shipink->addresses->list(limit: 20, name: 'Ali Yılmaz', email: 'a+b@example.com');
        $shipink->carrierServices->list('sendeo');
        $shipink->carrierServices->list();

        self::assertFalse($page->hasMore());
        self::assertSame('/addresses?page=1&limit=20&name=Ali%20Y%C4%B1lmaz&email=a%2Bb%40example.com', $api->apiCalls()[0]['path']);
        self::assertSame('/carrier-services?carrier_id=sendeo', $api->apiCalls()[1]['path']);
        self::assertSame('/carrier-services', $api->apiCalls()[2]['path']);
    }

    // ─── Writing ────────────────────────────────────────────────────────────

    public function testSendsTheBodyAsGiven(): void
    {
        $api = FakeApi::always(200, self::ONE_ORDER);

        $api->client()->orders->create([
            'customer' => ['name' => 'Ali Yılmaz', 'address' => ['street' => 'Örnek Sokak No:1/2']],
            'items' => [['name' => 'T-Shirt', 'quantity' => 2, 'price' => 299.9]],
            'currency' => 'TRY',
            'price' => 600.0,
        ]);

        self::assertSame('POST', $api->apiCalls()[0]['method']);
        self::assertSame(
            '{"customer":{"name":"Ali Yılmaz","address":{"street":"Örnek Sokak No:1/2"}},'
            . '"items":[{"name":"T-Shirt","quantity":2,"price":299.9}],"currency":"TRY","price":600.0}',
            $api->apiCalls()[0]['body'],
        );
    }

    public function testCreatesAShipmentWithItsOwnTimeLimitAndTheLabelLanguageAsAHeader(): void
    {
        $api = FakeApi::always(200, self::ONE_SHIPMENT);
        $shipink = $api->client();

        $shipment = $shipink->shipments->create(self::NEW_SHIPMENT, labelLanguage: 'en');
        $shipink->shipments->get('17ebb574');

        self::assertSame('SP123', $shipment['tracking']['id']);
        self::assertSame('en', $api->apiCalls()[0]['language']);
        self::assertSame(self::NEW_SHIPMENT, json_decode($api->apiCalls()[0]['body'], true));
        self::assertSame(60.0, $api->apiCalls()[0]['timeout']);
        self::assertSame(30.0, $api->apiCalls()[1]['timeout']);
        self::assertNull($api->apiCalls()[1]['language']);
    }

    public function testHelpers(): void
    {
        $api = FakeApi::always(200, '{"success":true,"data":[{"id":"r1","carrier_service":{"price":0,"provider":"user"}},'
            . '{"id":"r2","carrier_service":{"price":84.5,"provider":"shipink"}}]}');

        $rates = $api->client()->rates->calculate(['warehouse_id' => 'w']);

        self::assertFalse(Util::hasPrice($rates[0]));
        self::assertFalse(Util::requiresCard($rates[0]));
        self::assertTrue(Util::hasPrice($rates[1]));
        self::assertTrue(Util::requiresCard($rates[1]));
        self::assertTrue(Util::isLabelReady(['process' => 'ready']));
        self::assertFalse(Util::isLabelReady(['process' => 'pending']));
        self::assertFalse(Util::hasPrice([]));
    }

    // ─── Errors and retries ─────────────────────────────────────────────────

    public function testAnApiErrorCarriesCodeDetailsAndTheCarrierMessage(): void
    {
        $api = FakeApi::always(400, '{"success":false,"meta":{"status":400,"code":"INVALID_INPUT","message":"Geçersiz istek",'
            . '"details":[{"field":"packages[0].weight","error":"required"},{"field":"carrier_error","error":"Alıcı adresi bulunamadı"}]}}');

        try {
            $api->client()->shipments->create(self::NEW_SHIPMENT);
            self::fail('expected an ApiException');
        } catch (ApiException $e) {
            self::assertInstanceOf(ShipinkException::class, $e);
            self::assertSame(400, $e->status);
            self::assertSame(ErrorCode::INVALID_INPUT, $e->errorCode);
            self::assertSame('Geçersiz istek', $e->getMessage());
            self::assertCount(2, $e->details);
            self::assertSame('packages[0].weight', $e->details[0]['field']);
            self::assertSame('Alıcı adresi bulunamadı', $e->carrierError());
            self::assertStringContainsString('INVALID_INPUT', (string) $e->body);
            self::assertFalse($e->isRetryable());
            self::assertCount(1, $api->apiCalls());
        }
    }

    public function testSuccessFalseIsAnErrorEvenWithHttp200(): void
    {
        $api = FakeApi::always(200, '{"success":false,"meta":{"code":"NOT_FOUND","message":"yok"}}');

        try {
            $api->client()->orders->get('a');
            self::fail('expected an ApiException');
        } catch (ApiException $e) {
            self::assertSame(ErrorCode::NOT_FOUND, $e->errorCode);
            self::assertNull($e->carrierError());
        }
    }

    public function testShipmentCreationIsRepeatedOnlyWhenTheApiSaysNothingHappened(): void
    {
        $answers = [
            [503, '{"success":false,"meta":{"code":"CARRIER_UNAVAILABLE","message":"down"}}'],
            [504, '{"success":false,"meta":{"code":"SHIPMENT_CARRIER_REQUEST_TIMEOUT"}}'],
            [200, self::ONE_SHIPMENT],
        ];
        $api = new FakeApi(static function () use (&$answers): array {
            return array_shift($answers);
        });

        self::assertSame('17ebb574', $api->client()->shipments->create(self::NEW_SHIPMENT)['id']);
        self::assertCount(3, $api->apiCalls());
        self::assertSame([1.0, 2.0], $api->delays);
    }

    public function testWritesAreNotRepeatedOnGatewayErrors(): void
    {
        $api = FakeApi::always(502, '<html>Bad Gateway</html>');

        try {
            $api->client()->shipments->create(self::NEW_SHIPMENT);
            self::fail('expected an ApiException');
        } catch (ApiException $e) {
            self::assertSame(502, $e->status);
            self::assertSame('Shipink request failed with HTTP 502.', $e->getMessage());
            self::assertCount(1, $api->apiCalls());
        }
    }

    public function testReadsAreRepeatedOnGatewayErrorsUpToTheLimit(): void
    {
        $n = 0;
        $api = new FakeApi(static function () use (&$n): array {
            return ++$n < 3 ? [503, ''] : [200, self::ONE_ORDER];
        });
        $shipink = $api->client();
        self::assertSame('fF3jGNEosBXM', $shipink->orders->get('a')['id']);
        self::assertSame([1.0, 2.0], $api->delays);

        $api->handler = static fn (): array => [504, ''];
        try {
            $shipink->orders->get('a');
            self::fail('expected an ApiException');
        } catch (ApiException $e) {
            self::assertSame(504, $e->status);
            self::assertCount(6, $api->apiCalls());
        }
    }

    public function testMaxRetriesZeroTurnsRepeatingOff(): void
    {
        $api = FakeApi::always(503, '');

        try {
            $api->client(maxRetries: 0)->orders->get('a');
            self::fail('expected an ApiException');
        } catch (ApiException) {
            self::assertCount(1, $api->apiCalls());
        }
    }

    public function testReadsAreRepeatedOnNetworkErrorsAndWritesAreNot(): void
    {
        $n = 0;
        $api = new FakeApi(static function () use (&$n): array {
            if (++$n === 1) {
                throw new ConnectionException('connection reset');
            }
            return [200, self::ONE_ORDER];
        });
        $shipink = $api->client();
        self::assertSame('fF3jGNEosBXM', $shipink->orders->get('a')['id']);
        self::assertCount(2, $api->apiCalls());

        $api->handler = static fn () => throw new ConnectionException('connection reset');
        try {
            $shipink->shipments->create(self::NEW_SHIPMENT);
            self::fail('expected a ConnectionException');
        } catch (ConnectionException) {
            self::assertCount(3, $api->apiCalls());
        }
    }

    public function testATimeoutIsNotRepeated(): void
    {
        $api = new FakeApi(static fn () => throw new TimeoutException('timed out'));

        try {
            $api->client(timeout: 2.5)->orders->get('a');
            self::fail('expected a TimeoutException');
        } catch (TimeoutException $e) {
            self::assertSame(
                'No answer to GET /orders/a within 2.5 s; the request may still have been processed, check before sending it again.',
                $e->getMessage(),
            );
            self::assertCount(1, $api->apiCalls());
            self::assertSame([], $api->delays);
        }
    }

    // ─── Options ────────────────────────────────────────────────────────────

    public function testValidatesItsOptions(): void
    {
        foreach ([
            static fn () => new Client('', 'x'),
            static fn () => new Client('u', ''),
            static fn () => new Client('u', 'p', environment: 'staging'),
            static fn () => new Client('u', 'p', timeout: 0),
            static fn () => new Client('u', 'p', maxRetries: -1),
        ] as $build) {
            try {
                $build();
                self::fail('expected an InvalidArgumentException');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame('https://api.shipink.io', Client::ENVIRONMENTS['production']);
        self::assertInstanceOf(Client::class, new Client('u', 'p')); // builds without calling anything
    }
}
