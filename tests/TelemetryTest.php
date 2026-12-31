<?php

namespace Featurit\Client\Tests;

use Featurit\Client\Featurit;
use Featurit\Client\Modules\Segmentation\DefaultFeaturitUserContext;
use Http\Client\Exception\TransferException;

/**
 * Analytics, track and people: always sent to FeaturIT, never to the API URL.
 */
class TelemetryTest extends ApiTestCase
{
    /**
     * @dataProvider apiUrls
     */
    public function test_analytics_and_tracking_always_go_to_featurit(?string $apiUrl, string $flagsUrl): void
    {
        $this->answer();
        $featurit = $this->featurit($apiUrl);

        $featurit->isActive("Feat");
        $featurit->track("purchase", ["price" => 10]);
        $featurit->trackPerson();
        $featurit->flush();

        $this->assertRequestedUrls([
            $flagsUrl,
            self::FEATURIT_URL . "/analytics",
            self::FEATURIT_URL . "/track",
            self::FEATURIT_URL . "/people",
        ]);
    }

    public static function apiUrls(): array
    {
        return [
            'with relay' => [self::RELAY_URL, self::RELAY_FLAGS_URL],
            'without relay' => [null, self::FEATURIT_FLAGS_URL],
        ];
    }

    public function test_analytics_and_tracking_are_disabled_by_default(): void
    {
        $this->answer();
        $featurit = $this->builder()->setApiUrl(self::RELAY_URL)->build();

        $featurit->isActive("Feat");
        $featurit->register("plan", "pro");
        $featurit->track("purchase", []);
        $featurit->trackPerson();
        $featurit->flush();
        unset($featurit);

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
    }

    public function test_analytics_count_is_active_but_not_version(): void
    {
        $this->answer();
        $featurit = $this->featurit(self::RELAY_URL, 5);

        $featurit->isActive("Feat");
        $featurit->isActive("Feat");
        $featurit->version("Feat");
        $featurit->isActive("Unknown");

        $this->assertRequestedUrls([self::RELAY_FLAGS_URL]);
        $bucket = $this->cache->get("analytics_bucket_" . self::API_KEY);
        $bucket->closeBucket();
        $this->assertSame([["Feat" => ["v1" => ["t" => 2]]]], array_values($bucket->jsonSerialize()["reqs"]));
    }

    /**
     * @dataProvider featuritFailures
     */
    public function test_analytics_that_cannot_be_sent_are_kept_and_sent_with_the_next_call(callable $failure): void
    {
        $analyticsAnswer = $failure;
        $this->answer(function () use (&$analyticsAnswer) {
            return $analyticsAnswer();
        });
        $featurit = $this->featurit(self::RELAY_URL);

        $this->assertTrue($featurit->isActive("Feat"));
        $analyticsAnswer = fn () => self::apiResponse(200);
        $this->assertTrue($featurit->isActive("Feat"));

        $this->assertRequestedUrls([
            self::RELAY_FLAGS_URL,
            self::FEATURIT_URL . "/analytics",
            self::FEATURIT_URL . "/analytics",
        ]);
        $this->assertSame([["Feat" => ["v1" => ["t" => 2]]]], array_values($this->lastBody()["reqs"]));
        $this->assertFalse($this->cache->has("analytics_bucket_" . self::API_KEY));
    }

    public function test_events_and_people_are_sent_with_their_content(): void
    {
        $this->answer();
        $featurit = $this->featurit(self::RELAY_URL);

        $featurit->register("plan", "pro");
        $featurit->register("", "ignored");
        $featurit->track("purchase", ["price" => 10, "time" => 1]);
        $featurit->trackPerson();
        $featurit->flush();

        [$track, $people] = array_map(fn ($request) => json_decode((string) $request->getBody(), true), $this->httpClient->getRequests());
        $this->assertSame([[
            "event" => "purchase",
            "properties" => ["price" => 10, "time" => 1, "token" => self::API_KEY, "plan" => "pro"],
        ]], $track["events"]);
        $this->assertSame("alice", $people["people"]["alice"]["userId"]);
        $this->assertSame("pro", $people["people"]["alice"]["plan"]);
    }

    public function test_a_person_without_user_id_is_sent_with_the_session_id(): void
    {
        $this->answer();
        $featurit = $this->featurit(self::RELAY_URL);
        $featurit->setUserContext(new DefaultFeaturitUserContext(null, "session-1", null));

        $featurit->trackPerson();
        $featurit->flush();

        $this->assertRequestedUrls([self::FEATURIT_URL . "/people"]);
        $this->assertSame("session-1", $this->lastBody()["people"]["session-1"]["sessionId"]);
    }

    public function test_events_are_sent_once_and_automatically_at_the_end(): void
    {
        $this->answer();
        $featurit = $this->featurit(self::RELAY_URL);

        $featurit->track("purchase", []);
        $featurit->flush();
        $featurit->flush();
        $this->assertRequestedUrls([self::FEATURIT_URL . "/track"]);

        $featurit->track("logout", []);
        unset($featurit);
        $this->assertRequestedUrls([self::FEATURIT_URL . "/track", self::FEATURIT_URL . "/track"]);
        $this->assertSame("logout", $this->lastBody()["events"][0]["event"]);
    }

    /**
     * @dataProvider featuritFailures
     */
    public function test_failed_tracking_is_tried_10_times_and_10_more_at_the_end_but_never_with_the_relay(callable $failure): void
    {
        $this->on(self::FEATURIT_HOST, $failure);

        $featurit = $this->featurit(self::RELAY_URL);
        $featurit->track("purchase", []);
        $featurit->flush();
        $this->assertSame(array_fill(0, 10, self::FEATURIT_URL . "/track"), $this->requestedUrls());

        unset($featurit);
        $this->assertSame(array_fill(0, 20, self::FEATURIT_URL . "/track"), $this->requestedUrls());
    }

    /**
     * @dataProvider featuritFailures
     */
    public function test_failed_people_are_tried_10_times_but_never_with_the_relay(callable $failure): void
    {
        $this->on(self::FEATURIT_HOST, $failure);

        $featurit = $this->featurit(self::RELAY_URL);
        $featurit->trackPerson();
        $featurit->flush();

        $this->assertSame(array_fill(0, 10, self::FEATURIT_URL . "/people"), $this->requestedUrls());
    }

    public static function featuritFailures(): array
    {
        return [
            'network error' => [fn () => throw new TransferException("Connection refused")],
            '503' => [fn () => self::apiResponse(503)],
        ];
    }

    private function featurit(?string $apiUrl, int $sendAnalyticsIntervalMinutes = 0): Featurit
    {
        return $this->builder()
            ->setApiUrl($apiUrl)
            ->setUserContext(new DefaultFeaturitUserContext("alice", null, null))
            ->setIsAnalyticsModuleEnabled(true)
            ->setSendAnalyticsIntervalMinutes($sendAnalyticsIntervalMinutes)
            ->setIsTrackingModuleEnabled(true)
            ->build();
    }

    /**
     * The relay and FeaturIT give the flags, and FeaturIT accepts the telemetry unless told otherwise.
     */
    private function answer(?callable $analytics = null): void
    {
        $this->on(self::FEATURIT_HOST, $analytics ?? fn () => self::apiResponse(200), "/analytics");
        $this->on(self::FEATURIT_HOST, fn () => self::apiResponse(200), "/(track|people)");
        $this->on(self::FEATURIT_HOST, fn () => self::definitionsResponse(), "/feature-flags");
        $this->on(self::RELAY_HOST, fn () => self::definitionsResponse(), "/feature-flags");
    }

    private function lastBody(): array
    {
        return json_decode((string) $this->httpClient->getLastRequest()->getBody(), true);
    }
}
