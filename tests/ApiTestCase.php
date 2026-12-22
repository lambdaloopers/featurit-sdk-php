<?php

namespace Featurit\Client\Tests;

use Featurit\Client\FeaturitBuilder;
use Featurit\Client\HttpClient\ClientBuilder;
use Http\Message\RequestMatcher\RequestMatcher;
use Http\Mock\Client;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 * SDK with a fake FeaturIT and a fake relay: no request leaves the tests.
 */
abstract class ApiTestCase extends TestCase
{
    const TENANT_IDENTIFIER = "tenant-name";
    const API_KEY = "e39e2919-13ca-4a14-1739-ecdf32d51dba";

    const FEATURIT_HOST = "tenant-name.featurit.com";
    const FEATURIT_URL = "https://" . self::FEATURIT_HOST . "/api/v1/" . self::API_KEY;
    const FEATURIT_FLAGS_URL = self::FEATURIT_URL . "/feature-flags";

    const RELAY_HOST = "relay.example.com";
    const RELAY_URL = "https://" . self::RELAY_HOST . "/api/v1";
    const RELAY_FLAGS_URL = self::RELAY_URL . "/" . self::API_KEY . "/feature-flags";

    const CACHE_KEY = "feature_flags_" . self::API_KEY;
    const BACKUP_CACHE_KEY = "backup_feature_flags_" . self::API_KEY;

    const DEFINITIONS = [
        "Feat" => [
            "name" => "Feat",
            "active" => true,
            "distribution_attribute" => "userId",
            "segments" => [],
            "versions" => [
                ["name" => "v1", "distribution_percentage" => 100],
            ],
        ],
    ];

    protected Client $httpClient;
    protected CacheInterface $cache;

    protected function setUp(): void
    {
        $this->httpClient = new Client();
        $this->cache = new Psr16Cache(new ArrayAdapter());
    }

    protected function builder(): FeaturitBuilder
    {
        return (new FeaturitBuilder())
            ->setTenantIdentifier(self::TENANT_IDENTIFIER)
            ->setApiKey(self::API_KEY)
            ->setCache($this->cache)
            ->setHttpClientBuilder(new ClientBuilder($this->httpClient));
    }

    /**
     * @param mixed $answer a response, an exception, or a callable that returns a response or throws.
     */
    protected function on(string $host, $answer, ?string $path = null): void
    {
        $this->httpClient->on(new RequestMatcher($path, $host), $answer);
    }

    protected function requestedUrls(): array
    {
        return array_map(fn ($request) => (string) $request->getUri(), $this->httpClient->getRequests());
    }

    protected function assertRequestedUrls(array $expectedUrls): void
    {
        $this->assertSame($expectedUrls, $this->requestedUrls());
    }

    protected function assertStoredDefinitions(?array $fresh, ?array $backup): void
    {
        $this->assertSame($fresh, $this->cache->get(self::CACHE_KEY));
        $this->assertSame($backup, $this->cache->get(self::BACKUP_CACHE_KEY));
    }

    protected static function apiResponse(int $status, array $body = []): Response
    {
        return new Response((new StreamFactory())->createStream(json_encode($body)), $status);
    }

    protected static function definitionsResponse(array $definitions = self::DEFINITIONS): Response
    {
        return self::apiResponse(200, ["data" => $definitions]);
    }
}
