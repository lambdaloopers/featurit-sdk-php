<?php

namespace Featurit\Client\Tests;

use Featurit\Client\Modules\Segmentation\DefaultFeaturitUserContext;

/**
 * The SDK evaluates the flags itself, with the definitions of FeaturIT or of a relay.
 */
class LocalEvaluationTest extends ApiTestCase
{
    /**
     * @dataProvider users
     */
    public function test_flag_with_a_text_rule_and_a_number_rule(bool $expected, ?string $userId, array $attributes): void
    {
        $this->on(self::RELAY_HOST, self::definitionsResponse(["Feat" => [
            "active" => true,
            "distribution_attribute" => "userId",
            "segments" => [[
                "rollout_attribute" => "userId",
                "rollout_percentage" => 100,
                "string_rules" => [["attribute" => "userId", "operator" => "EQUALS", "value" => "alice"]],
                "number_rules" => [["attribute" => "age", "operator" => "GREATER_EQUAL_THAN", "value" => 18]],
            ]],
            "versions" => [["name" => "v1", "distribution_percentage" => 100]],
        ]]));

        $featurit = $this->builder()
            ->setApiUrl(self::RELAY_URL)
            ->setUserContext(new DefaultFeaturitUserContext($userId, null, null, $attributes))
            ->build();

        $this->assertSame($expected, $featurit->isActive("Feat"));
        $this->assertSame("v1", $featurit->version("Feat"));
    }

    public static function users(): array
    {
        return [
            'both rules match' => [true, "alice", ["age" => "18"]],
            'the number does not match' => [false, "alice", ["age" => "17"]],
            'the text does not match' => [false, "bob", ["age" => "18"]],
            'uppercase and lowercase are different' => [false, "Alice", ["age" => "18"]],
            'spaces are not removed' => [false, " alice", ["age" => "18"]],
            'attribute not given' => [false, "alice", []],
            'no user' => [false, null, []],
        ];
    }

    /**
     * @dataProvider operators
     */
    public function test_every_operator(string $rules, string $operator, $value, string $matching, string $notMatching): void
    {
        $segment = ["rollout_attribute" => "userId", "rollout_percentage" => 100, "string_rules" => [], "number_rules" => []];
        $segment[$rules] = [["attribute" => "attr", "operator" => $operator, "value" => $value]];
        $this->on(self::RELAY_HOST, self::definitionsResponse(["Feat" => ["segments" => [$segment]] + self::DEFINITIONS["Feat"]]));
        $featurit = $this->builder()->setApiUrl(self::RELAY_URL)->build();

        $featurit->setUserContext(new DefaultFeaturitUserContext("alice", null, null, ["attr" => $matching]));
        $this->assertTrue($featurit->isActive("Feat"));

        $featurit->setUserContext(new DefaultFeaturitUserContext("alice", null, null, ["attr" => $notMatching]));
        $this->assertFalse($featurit->isActive("Feat"));
    }

    public static function operators(): array
    {
        return [
            'EQUALS' => ["string_rules", "EQUALS", "madrid", "madrid", "Madrid"],
            'NOT_EQUALS' => ["string_rules", "NOT_EQUALS", "madrid", "paris", "madrid"],
            'CONTAINS' => ["string_rules", "CONTAINS", "dri", "madrid", "paris"],
            'IS_CONTAINED_IN' => ["string_rules", "IS_CONTAINED_IN", "madrid,paris", "paris", "rome"],
            'STARTS_WITH' => ["string_rules", "STARTS_WITH", "mad", "madrid", "nomad"],
            'ENDS_WITH' => ["string_rules", "ENDS_WITH", "@example.com", "a@example.com", "a@example.org"],
            'LESS_THAN' => ["number_rules", "LESS_THAN", 10, "9", "10"],
            'LESS_EQUAL_THAN' => ["number_rules", "LESS_EQUAL_THAN", 10, "10", "11"],
            'EQUAL' => ["number_rules", "EQUAL", 10, "10", "11"],
            'NOT_EQUAL' => ["number_rules", "NOT_EQUAL", 10, "11", "10"],
            'GREATER_EQUAL_THAN' => ["number_rules", "GREATER_EQUAL_THAN", 10, "10", "9"],
            'GREATER_THAN' => ["number_rules", "GREATER_THAN", 10, "11", "10"],
        ];
    }

    public function test_unknown_flag_is_off_and_has_the_default_version(): void
    {
        $this->on(self::RELAY_HOST, self::definitionsResponse());
        $featurit = $this->builder()->setApiUrl(self::RELAY_URL)->build();

        $this->assertFalse($featurit->isActive("Unknown"));
        $this->assertSame("default", $featurit->version("Unknown"));
    }
}
