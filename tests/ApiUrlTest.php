<?php

namespace Featurit\Client\Tests;

use Featurit\Client\Featurit;
use Featurit\Client\FeaturitBuilder;
use Featurit\Client\HttpClient\ClientBuilder;
use Featurit\Client\HttpClient\Exceptions\InvalidApiKeyException;
use Featurit\Client\Modules\Segmentation\DefaultFeaturitUserContext;
use Http\Client\Common\HttpMethodsClientInterface;
use Http\Client\Common\Plugin\HeaderSetPlugin;
use Http\Client\Exception\NetworkException;
use Http\Client\Exception\TransferException;
use Laminas\Diactoros\Request;
use Psr\SimpleCache\CacheInterface;

/**
 * Flags with a relay proxy (the API URL) and FeaturIT as the fallback.
 */
class ApiUrlTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->httpClient->setDefaultResponse(self::definitionsResponse());
    }

    public function test_without_api_url_flags_come_from_featurit(): void
    {
        $this->assertTrue($this->featurit(null)->isActive("Feat"));

        $this->assertRequestedUrls([self::FEATURIT_FLAGS_URL]);
    }

    /**
     * @dataProvider emptyApiUrls
     */
    public function test_empty_api_url_is_ignored(?string $apiUrl): void
    {
        $this->featurit($apiUrl)->isActive("Feat");

        $this->assertRequestedUrls([self::FEATURIT_FLAGS_URL]);
    }

    public static function emptyApiUrls(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'only spaces' => ['   '],
            'only slash' => ['/'],
        ];
    }

    public function test_flags_come_from_the_relay(): void
    {
        $this->assertTrue($this->featurit(self::RELAY_URL)->isActive("Feat"));

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
        $this->assertStoredDefinitions(self::DEFINITIONS, self::DEFINITIONS);
    }

    public function test_relay_flags_are_cached_until_they_expire(): void
    {
        $this->on(self::RELAY_HOST, fn () => self::definitionsResponse());
        $featurit = $this->featurit(self::RELAY_URL);

        $featurit->isActive("Feat");
        $featurit->isActive("Feat");
        $featurit->version("Feat");
        $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);

        $this->cache->delete(self::CACHE_KEY);
        $featurit->isActive("Feat");
        $this->assertRequestedUrls([self::RELAY_FLAGS_URL, self::RELAY_FLAGS_URL]);
    }

    public function test_relay_flags_expire_after_the_sdk_ttl_and_the_backup_does_not_expire(): void
    {
        $stored = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method("set")->willReturnCallback(function (string $key, $value, $ttl = null) use (&$stored) {
            $stored[$key] = $ttl;
            return true;
        });

        $this->builder()->setCache($cache)->setCacheTtlMinutes(7)->setApiUrl(self::RELAY_URL)->build()->isActive("Feat");

        $this->assertSame([self::CACHE_KEY => 7 * 60, self::BACKUP_CACHE_KEY => null], $stored);
    }

    public function test_relay_flags_are_evaluated_locally_for_the_user(): void
    {
        $definitions = self::DEFINITIONS;
        $definitions["Feat"]["segments"] = [[
            "rollout_attribute" => "userId",
            "rollout_percentage" => 100,
            "string_rules" => [["attribute" => "userId", "operator" => "EQUALS", "value" => "alice"]],
            "number_rules" => [],
        ]];
        $this->on(self::RELAY_HOST, self::definitionsResponse($definitions));
        $featurit = $this->featurit(self::RELAY_URL);

        $featurit->setUserContext(new DefaultFeaturitUserContext("alice", null, null));
        $this->assertTrue($featurit->isActive("Feat"));
        $this->assertSame("v1", $featurit->version("Feat"));

        $featurit->setUserContext(new DefaultFeaturitUserContext("bob", null, null));
        $this->assertFalse($featurit->isActive("Feat"));

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
    }

    public function test_the_relay_receives_the_same_request_as_featurit(): void
    {
        $this->on(self::RELAY_HOST, self::apiResponse(503));

        $this->featurit(self::RELAY_URL)->isActive("Feat");

        [$toRelay, $toFeaturit] = $this->httpClient->getRequests();
        $this->assertSame("GET", $toRelay->getMethod());
        $this->assertSame("FeaturIT", $toRelay->getHeaderLine("User-Agent"));
        $this->assertSame(
            ["Host" => [self::RELAY_HOST]] + $toFeaturit->getHeaders(),
            ["Host" => [self::RELAY_HOST]] + $toRelay->getHeaders()
        );
    }

    public function test_an_empty_list_from_the_relay_is_a_valid_answer(): void
    {
        $this->cache->set(self::BACKUP_CACHE_KEY, self::DEFINITIONS);
        $this->on(self::RELAY_HOST, self::definitionsResponse([]));

        $this->assertFalse($this->featurit(self::RELAY_URL)->isActive("Feat"));

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
        $this->assertStoredDefinitions([], []);
    }

    public function test_an_invalid_body_from_the_relay_does_not_ask_featurit_nor_touch_the_stored_flags(): void
    {
        $this->cache->set(self::BACKUP_CACHE_KEY, self::DEFINITIONS);
        $this->on(self::RELAY_HOST, self::apiResponse(200, ["unexpected" => true]));

        try {
            @$this->featurit(self::RELAY_URL)->isActive("Feat");
            $this->fail("TypeError was not thrown");
        } catch (\TypeError $error) {
            $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
            $this->assertStoredDefinitions(null, self::DEFINITIONS);
        }
    }

    /**
     * @dataProvider validApiUrls
     */
    public function test_flags_url_is_built_from_the_api_url(string $apiUrl, string $expectedBaseUrl): void
    {
        $this->featurit($apiUrl)->isActive("Feat");

        $this->assertRequestedUrls([$expectedBaseUrl . "/" . self::API_KEY . "/feature-flags"]);
    }

    public static function validApiUrls(): array
    {
        return [
            'http and port' => ['http://localhost:8000/api/v1', 'http://localhost:8000/api/v1'],
            'path prefix' => ['https://gateway.example.com/relay/api/v1', 'https://gateway.example.com/relay/api/v1'],
            'trailing slash and spaces' => ['  http://localhost:8000/api/v1/  ', 'http://localhost:8000/api/v1'],
            'several trailing slashes' => ['https://relay.example.com/api/v1///', 'https://relay.example.com/api/v1'],
            'uppercase scheme' => ['HTTPS://relay.example.com/api/v1', 'https://relay.example.com/api/v1'],
        ];
    }

    /**
     * @dataProvider relayFailures
     */
    public function test_when_the_relay_fails_flags_come_from_featurit($failure): void
    {
        $this->on(self::RELAY_HOST, $failure);

        $this->assertTrue($this->featurit(self::RELAY_URL)->isActive("Feat"));

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL, self::FEATURIT_FLAGS_URL]);
        $this->assertStoredDefinitions(self::DEFINITIONS, self::DEFINITIONS);
    }

    public static function relayFailures(): array
    {
        return [
            'network error' => [new TransferException("Connection refused")],
            'timeout' => [new NetworkException("Operation timed out", new Request())],
            '500' => [self::apiResponse(500)],
            '502' => [self::apiResponse(502)],
            '503' => [self::apiResponse(503)],
            '504' => [self::apiResponse(504)],
        ];
    }

    public function test_each_refresh_starts_with_the_relay(): void
    {
        $relayAnswer = self::apiResponse(503);
        $this->on(self::RELAY_HOST, function () use (&$relayAnswer) {
            return $relayAnswer;
        });
        $featurit = $this->featurit(self::RELAY_URL);

        $featurit->isActive("Feat");
        $this->cache->delete(self::CACHE_KEY);
        $relayAnswer = self::definitionsResponse();
        $featurit->isActive("Feat");

        $this->assertRequestedUrls([
            self::RELAY_FLAGS_URL,
            self::FEATURIT_FLAGS_URL,
            self::RELAY_FLAGS_URL,
        ]);
    }

    public function test_relay_404_throws_without_asking_featurit(): void
    {
        $this->cache->set(self::BACKUP_CACHE_KEY, self::DEFINITIONS);
        $this->on(self::RELAY_HOST, self::apiResponse(404));

        try {
            $this->featurit(self::RELAY_URL)->isActive("Feat");
            $this->fail("InvalidApiKeyException was not thrown");
        } catch (InvalidApiKeyException $exception) {
            $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
        }
    }

    /**
     * @dataProvider other4xx
     */
    public function test_other_relay_4xx_uses_the_backup_without_asking_featurit(int $status): void
    {
        $this->cache->set(self::BACKUP_CACHE_KEY, self::DEFINITIONS);
        $this->on(self::RELAY_HOST, self::apiResponse($status));

        $this->assertTrue($this->featurit(self::RELAY_URL)->isActive("Feat"));

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
        $this->assertStoredDefinitions(null, self::DEFINITIONS);
    }

    public function test_a_redirect_from_the_relay_does_not_ask_featurit(): void
    {
        $this->on(self::RELAY_HOST, self::apiResponse(301));

        $this->assertFalse($this->featurit(self::RELAY_URL)->isActive("Feat"));

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
    }

    /**
     * @dataProvider other4xx
     */
    public function test_other_relay_4xx_without_backup_turns_the_flags_off(int $status): void
    {
        $this->on(self::RELAY_HOST, self::apiResponse($status));

        $this->assertFalse($this->featurit(self::RELAY_URL)->isActive("Feat"));

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
    }

    public static function other4xx(): array
    {
        return [
            '400' => [400],
            '401' => [401],
            '403' => [403],
            '429' => [429],
        ];
    }

    /**
     * @dataProvider featuritFailures
     */
    public function test_when_relay_and_featurit_fail_the_backup_is_used($failure): void
    {
        $this->cache->set(self::BACKUP_CACHE_KEY, self::DEFINITIONS);
        $this->on(self::RELAY_HOST, self::apiResponse(503));
        $this->on(self::FEATURIT_HOST, $failure);

        $this->assertTrue($this->featurit(self::RELAY_URL)->isActive("Feat"));

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL, self::FEATURIT_FLAGS_URL]);
        $this->assertStoredDefinitions(null, self::DEFINITIONS);
    }

    /**
     * @dataProvider featuritFailures
     */
    public function test_when_relay_and_featurit_fail_without_backup_the_flags_are_off($failure): void
    {
        $this->on(self::RELAY_HOST, new TransferException("Connection refused"));
        $this->on(self::FEATURIT_HOST, $failure);

        $this->assertFalse($this->featurit(self::RELAY_URL)->isActive("Feat"));

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL, self::FEATURIT_FLAGS_URL]);
        $this->assertStoredDefinitions(null, null);
    }

    /**
     * @dataProvider featuritFailures
     */
    public function test_without_api_url_and_without_backup_featurit_failures_turn_the_flags_off($failure): void
    {
        $this->on(self::FEATURIT_HOST, $failure);

        $this->assertFalse($this->featurit(null)->isActive("Feat"));

        $this->assertRequestedUrls([self::FEATURIT_FLAGS_URL]);
        $this->assertStoredDefinitions(null, null);
    }

    /**
     * @dataProvider featuritFailures
     */
    public function test_without_api_url_featurit_failures_use_the_backup($failure): void
    {
        $this->cache->set(self::BACKUP_CACHE_KEY, self::DEFINITIONS);
        $this->on(self::FEATURIT_HOST, $failure);

        $this->assertTrue($this->featurit(null)->isActive("Feat"));

        $this->assertRequestedUrls([self::FEATURIT_FLAGS_URL]);
        $this->assertStoredDefinitions(null, self::DEFINITIONS);
    }

    public static function featuritFailures(): array
    {
        return [
            'network error' => [new TransferException("Connection refused")],
            '401' => [self::apiResponse(401)],
            '403' => [self::apiResponse(403)],
            '429' => [self::apiResponse(429)],
            '500' => [self::apiResponse(500)],
        ];
    }

    public function test_when_the_relay_fails_and_featurit_answers_404_the_key_is_invalid(): void
    {
        $this->cache->set(self::BACKUP_CACHE_KEY, self::DEFINITIONS);
        $this->on(self::RELAY_HOST, new TransferException("Connection refused"));
        $this->on(self::FEATURIT_HOST, self::apiResponse(404));

        $this->expectException(InvalidApiKeyException::class);

        $this->featurit(self::RELAY_URL)->isActive("Feat");
    }

    public function test_flags_of_two_api_keys_do_not_mix_in_the_same_cache(): void
    {
        $this->on(self::RELAY_HOST, self::definitionsResponse(), "/shop-key/");
        $this->on(self::RELAY_HOST, self::definitionsResponse([]), "/blog-key/");

        $shop = $this->builder()->setApiKey("shop-key")->setApiUrl(self::RELAY_URL)->build();
        $blog = $this->builder()->setApiKey("blog-key")->setApiUrl(self::RELAY_URL)->build();

        $this->assertTrue($shop->isActive("Feat"));
        $this->assertFalse($blog->isActive("Feat"));
        $this->assertTrue($shop->isActive("Feat"));
        $this->assertCount(2, $this->httpClient->getRequests());
    }

    public function test_several_sdks_can_share_the_same_client_builder(): void
    {
        $clientBuilder = new ClientBuilder($this->httpClient);
        $this->on(self::RELAY_HOST, fn () => self::apiResponse(503));
        $this->on(self::FEATURIT_HOST, fn () => self::definitionsResponse());

        foreach (["shop-key", "blog-key"] as $apiKey) {
            $this->builder()->setApiKey($apiKey)->setApiUrl(self::RELAY_URL)->setHttpClientBuilder($clientBuilder)->build()->isActive("Feat");
        }

        $this->assertRequestedUrls([
            "https://relay.example.com/api/v1/shop-key/feature-flags",
            "https://tenant-name.featurit.com/api/v1/shop-key/feature-flags",
            "https://relay.example.com/api/v1/blog-key/feature-flags",
            "https://tenant-name.featurit.com/api/v1/blog-key/feature-flags",
        ]);
    }

    public function test_plugins_of_the_application_apply_to_the_relay_and_to_featurit(): void
    {
        $clientBuilder = new ClientBuilder($this->httpClient);
        $clientBuilder->addPlugin(new HeaderSetPlugin(["X-App" => "shop"]));
        $this->on(self::RELAY_HOST, self::apiResponse(503));

        $this->builder()->setHttpClientBuilder($clientBuilder)->setApiUrl(self::RELAY_URL)->build()->isActive("Feat");

        $headers = array_map(fn ($request) => $request->getHeaderLine("X-App"), $this->httpClient->getRequests());
        $this->assertSame(["shop", "shop"], $headers);
    }

    /**
     * @dataProvider flagsUrls
     */
    public function test_a_client_builder_extended_by_the_application_still_works(?string $apiUrl, string $flagsUrl): void
    {
        $clientBuilder = new class($this->httpClient) extends ClientBuilder {
            public function getHttpClient(): HttpMethodsClientInterface
            {
                return parent::getHttpClient();
            }
        };

        $this->assertTrue($this->builder()->setHttpClientBuilder($clientBuilder)->setApiUrl($apiUrl)->build()->isActive("Feat"));

        $this->assertRequestedUrls([$flagsUrl]);
    }

    public function test_relay_flags_use_the_default_local_cache_and_backup(): void
    {
        $apiKey = uniqid("relay-local-cache-");
        $this->on(self::RELAY_HOST, self::definitionsResponse(), "/first/");
        $this->on(self::RELAY_HOST, self::apiResponse(503), "/second/");
        $this->on(self::FEATURIT_HOST, self::apiResponse(503));
        $featurit = fn (string $path) => (new FeaturitBuilder())
            ->setTenantIdentifier(self::TENANT_IDENTIFIER)
            ->setApiKey($apiKey)
            ->setHttpClientBuilder(new ClientBuilder($this->httpClient))
            ->setApiUrl("https://relay.example.com/$path/api/v1")
            ->build();

        try {
            $this->assertTrue($featurit("first")->isActive("Feat"));
            $this->assertTrue($featurit("second")->isActive("Feat"));
            $this->assertCount(1, $this->httpClient->getRequests(), "The second SDK reads the local cache");

            $featurit("second")->getCache()->delete("feature_flags_$apiKey");
            $this->assertTrue($featurit("second")->isActive("Feat"));
            $this->assertCount(3, $this->httpClient->getRequests(), "Relay and FeaturIT fail: local backup");
        } finally {
            $featurit("second")->getCache()->delete("feature_flags_$apiKey");
            $featurit("second")->getBackupCache()->delete("backup_feature_flags_$apiKey");
        }
    }

    public function test_api_url_can_be_passed_to_the_constructor(): void
    {
        $featurit = new Featurit(
            self::TENANT_IDENTIFIER,
            self::API_KEY,
            cache: $this->cache,
            clientBuilder: new ClientBuilder($this->httpClient),
            apiUrl: self::RELAY_URL,
        );

        $featurit->isActive("Feat");

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
    }

    /**
     * @dataProvider invalidApiUrls
     */
    public function test_invalid_api_url_is_rejected_by_the_builder(string $apiUrl): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new FeaturitBuilder())->setApiUrl($apiUrl);
    }

    /**
     * @dataProvider invalidApiUrls
     */
    public function test_invalid_api_url_is_rejected_by_the_constructor(string $apiUrl): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Featurit(self::TENANT_IDENTIFIER, self::API_KEY, apiUrl: $apiUrl);
    }

    public static function invalidApiUrls(): array
    {
        return [
            'no scheme' => ['relay.example.com/api/v1'],
            'missing host' => ['https:///api/v1'],
            'missing slashes' => ['https:relay.example.com/api/v1'],
            'not http' => ['ftp://relay.example.com/api/v1'],
            'query' => ['https://relay.example.com/api/v1?x=1'],
            'fragment' => ['https://relay.example.com/api/v1#x'],
        ];
    }

    public static function flagsUrls(): array
    {
        return [
            'with relay' => [self::RELAY_URL, self::RELAY_FLAGS_URL],
            'without relay' => [null, self::FEATURIT_FLAGS_URL],
        ];
    }

    private function featurit(?string $apiUrl): Featurit
    {
        return $this->builder()->setApiUrl($apiUrl)->build();
    }
}
