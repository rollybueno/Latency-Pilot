<?php
/**
 * Diagnostic rule definition.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

/**
 * A rule is data plus two pure functions: evaluate() turns telemetry into
 * observations; present() turns stored evidence into translated text at read
 * time (so findings render in the viewer's locale).
 */
final class Rule {

	/**
	 * Evaluator.
	 *
	 * @var callable(Dataset, Thresholds): list<Observation>
	 */
	private $evaluator;

	/**
	 * Presenter.
	 *
	 * @var callable(array<string, mixed>): array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	private $presenter;

	/**
	 * Constructor.
	 *
	 * @param string                                       $id         Stable id, e.g. "http.slow_dependency".
	 * @param string                                       $category   external_http|database|transactions|components|scheduled_tasks.
	 * @param string                                       $label      Short translated label.
	 * @param array<string, array{0: float, 1: float, 2: float, 3: string}> $params Threshold name => [default, min, max, label].
	 * @param callable                                     $evaluator  Evaluator.
	 * @param callable                                     $presenter  Presenter.
	 * @param string                                       $requires   Telemetry requirement note ('' = always available).
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $category,
		public readonly string $label,
		public readonly array $params,
		callable $evaluator,
		callable $presenter,
		public readonly string $requires = ''
	) {
		$this->evaluator = $evaluator;
		$this->presenter = $presenter;
	}

	/**
	 * Evaluate.
	 *
	 * @param Dataset    $data       Telemetry.
	 * @param Thresholds $thresholds Thresholds.
	 * @return list<Observation>
	 */
	public function evaluate( Dataset $data, Thresholds $thresholds ): array {
		return ( $this->evaluator )( $data, $thresholds->for_rule( $this ) );
	}

	/**
	 * Present stored evidence.
	 *
	 * @param array<string, mixed> $evidence Evidence.
	 * @return array{title: string, what: string, verified: list<string>, suspected: list<string>, next: list<string>}
	 */
	public function present( array $evidence ): array {
		return ( $this->presenter )( $evidence );
	}
}
