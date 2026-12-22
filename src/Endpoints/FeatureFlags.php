<?php

namespace Featurit\Client\Endpoints;

use Featurit\Client\Featurit;
use Featurit\Client\HttpClient\Exceptions\InvalidApiKeyException;
use Featurit\Client\HttpClient\Exceptions\UnknownServerException;
use Featurit\Client\HttpClient\Message\ResponseMediator;
use Featurit\Client\Modules\Segmentation\ConstantCollections\BaseVersions;
use Featurit\Client\Modules\Segmentation\Services\Hydrators\FeatureFlagsHydrator;
use Psr\Http\Message\ResponseInterface;
use Psr\SimpleCache\InvalidArgumentException;

class FeatureFlags
{
    private Featurit $featurit;

    public function __construct(Featurit $featurit)
    {
        $this->featurit = $featurit;
    }

    /**
     * @throws InvalidApiKeyException
     */
    public function all(): array
    {
        $featuritUserContext = $this->featurit->getUserContext();

        $featureFlagArrayResponse = $this->loadDefinitions();
        $featureFlags = (new FeatureFlagsHydrator())->hydrate($featureFlagArrayResponse);

        return $this->featurit->getFeatureSegmentationService()->execute(
            $featureFlags,
            $featuritUserContext
        );
    }

    /**
     * @throws InvalidApiKeyException
     */
    protected function loadDefinitions(): array
    {
        $cacheKey = "feature_flags_{$this->featurit->getApiKey()}";
        $backupCacheKey = "backup_$cacheKey";

        try {
            if ($this->featurit->getCache()->has($cacheKey)) {
                $featureFlagArrayResponse = $this->featurit->getCache()->get($cacheKey);

                return $featureFlagArrayResponse;
            }

            $featureFlagArrayResponse = $this->requestDefinitions();

            $ttlSeconds = $this->featurit->getCacheTtlMinutes() * 60;
            $this->featurit->getCache()->set($cacheKey, $featureFlagArrayResponse, $ttlSeconds);
            $this->featurit->getBackupCache()->set($backupCacheKey, $featureFlagArrayResponse);

            return $featureFlagArrayResponse;

        } catch (\Http\Client\Exception|UnknownServerException $exception) {

            try {
                if (!$this->featurit->getBackupCache()->has($backupCacheKey)) {
                    return [];
                }

                $featureFlagArrayResponse = $this->featurit->getBackupCache()->get($backupCacheKey);
                return $featureFlagArrayResponse;
            } catch (InvalidArgumentException $exception) {

                // This should never happen as we control the cache key name.
                return [];
            }
        } catch (InvalidArgumentException $exception) {

            // This should never happen as we control the cache key name.
            return [];
        }
    }

    /**
     * Asks the API URL (e.g. a relay proxy) for the definitions when there is one. When it fails
     * with a network error, a timeout or a 5xx, asks FeaturIT. Any other answer from the API URL
     * is used as if it came from FeaturIT.
     *
     * @throws InvalidApiKeyException on a 404
     * @throws UnknownServerException on any other answer than 200
     * @throws \Http\Client\Exception when FeaturIT cannot be reached
     */
    private function requestDefinitions(): array
    {
        $apiUrlHttpClient = $this->featurit->getApiUrlHttpClient();

        if (!is_null($apiUrlHttpClient)) {
            try {
                $apiUrlResponse = $apiUrlHttpClient->get("/feature-flags");

                if ($apiUrlResponse->getStatusCode() < 500) {
                    return $this->readDefinitions($apiUrlResponse);
                }
            } catch (\Http\Client\Exception $exception) {
                // The API URL cannot be reached: ask FeaturIT.
            }
        }

        return $this->readDefinitions($this->featurit->getHttpClient()->get("/feature-flags"));
    }

    /**
     * @throws InvalidApiKeyException on a 404
     * @throws UnknownServerException on any other answer than 200
     */
    private function readDefinitions(ResponseInterface $featureFlagsApiResponse): array
    {
        if ($featureFlagsApiResponse->getStatusCode() == 404) {
            throw new InvalidApiKeyException("Invalid API Key");
        } else if ($featureFlagsApiResponse->getStatusCode() != 200) {
            throw new UnknownServerException("Something went wrong");
        }

        return ResponseMediator::getContent($featureFlagsApiResponse);
    }

    /**
     * @throws InvalidApiKeyException
     */
    public function isActive(string $featureFlagName): bool
    {
        $featureFlags = $this->all();

        // If you ask for an non-existing feature flag, it returns false
        if (! array_key_exists($featureFlagName, $featureFlags)) {
            // TODO: Should we send analytics here?
            return false;
        }

        if ($this->featurit->isAnalyticsModuleEnabled()) {
            $this->featurit->getFeatureAnalyticsService()->registerFeatureFlagRequest(
                $featureFlags[$featureFlagName]
            );
        }

        return $featureFlags[$featureFlagName]->isActive();
    }

    /**
     * @throws InvalidApiKeyException
     */
    public function version(string $featureFlagName): string
    {
        $featureFlags = $this->all();

        // If you ask for an non-existing feature flag, it returns 'default'
        if (! array_key_exists($featureFlagName, $featureFlags)) {
            return BaseVersions::DEFAULT;
        }

        return $featureFlags[$featureFlagName]->selectedFeatureFlagVersion()->name();
    }
}