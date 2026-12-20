<?php
/**
 * Resolved threshold values for one rule.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

/**
 * Rule defaults overridden by administrator settings, clamped to each
 * parameter's allowed range. Also carries the global minimum sample size.
 */
final class Thresholds {

	/**
	 * Constructor.
	 *
	 * @param array<string, float> $overrides   "rule.param" => value.
	 * @param int                  $min_samples Global minimum samples.
	 * @param array<string, float> $values      Values for a bound rule.
	 */
	public function __construct( private array $overrides = array(), public readonly int $min_samples = 20, private array $values = array() ) {
	}

	/**
	 * Bind to a rule.
	 *
	 * @param Rule $rule Rule.
	 */
	public function for_rule( Rule $rule ): self {
		$values = array();
		foreach ( $rule->params as $name => [ $default, $min, $max ] ) {
			$key             = $rule->id . '.' . $name;
			$value           = isset( $this->overrides[ $key ] ) ? (float) $this->overrides[ $key ] : (float) $default;
			$values[ $name ] = max( (float) $min, min( (float) $max, $value ) );
		}
		return new self( $this->overrides, $this->min_samples, $values );
	}

	/**
	 * Parameter value.
	 *
	 * @param string $name Parameter.
	 */
	public function get( string $name ): float {
		return $this->values[ $name ] ?? 0.0;
	}
}
