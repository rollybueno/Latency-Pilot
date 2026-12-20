<?php
/**
 * All diagnostic rules.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

use LatencyPilot\Insights\Rules\ComponentRules;
use LatencyPilot\Insights\Rules\CronRules;
use LatencyPilot\Insights\Rules\DatabaseRules;
use LatencyPilot\Insights\Rules\HttpRules;
use LatencyPilot\Insights\Rules\TransactionRules;

/**
 * Rule lookup. Third parties can register additional rules through the
 * `latency_pilot_insight_rules` filter (each a LatencyPilot\Insights\Rule).
 */
final class RuleRegistry {

	/**
	 * Rules by id.
	 *
	 * @var array<string, Rule>|null
	 */
	private ?array $rules = null;

	/**
	 * All rules.
	 *
	 * @return array<string, Rule>
	 */
	public function all(): array {
		if ( null === $this->rules ) {
			$list = array_merge(
				TransactionRules::rules(),
				HttpRules::rules(),
				DatabaseRules::rules(),
				ComponentRules::rules(),
				CronRules::rules()
			);
			$list = (array) apply_filters( 'latency_pilot_insight_rules', $list );

			$this->rules = array();
			foreach ( $list as $rule ) {
				if ( $rule instanceof Rule ) {
					$this->rules[ $rule->id ] = $rule;
				}
			}
		}
		return $this->rules;
	}

	/**
	 * One rule.
	 *
	 * @param string $id Rule id.
	 */
	public function get( string $id ): ?Rule {
		return $this->all()[ $id ] ?? null;
	}
}
