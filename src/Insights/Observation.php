<?php
/**
 * One rule detection for one subject in one analysis run.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

/**
 * Produced by rules, consolidated into findings by FindingStore.
 */
final class Observation {

	public const ATTR_DIRECT   = 'direct';
	public const ATTR_INDIRECT = 'indirect';
	public const ATTR_UNKNOWN  = 'unknown';

	/**
	 * Constructor.
	 *
	 * @param string               $rule         Rule id.
	 * @param string               $subject_type transaction|http_host|http_endpoint|component|cron_hook|query|option|site.
	 * @param string               $subject      Subject key.
	 * @param int                  $severity     Scoring::* level.
	 * @param string               $confidence   high|medium|low.
	 * @param array<string, mixed> $metrics      Supporting measurements (numbers or short strings).
	 * @param float                $occurrences  Estimated occurrences in the window.
	 * @param int                  $samples      Raw samples analysed.
	 * @param float                $impact_ms    Estimated cumulative time in the window.
	 * @param string               $component    Component, if attributed.
	 * @param string               $attribution  direct|indirect|unknown.
	 * @param string               $txn_type     Transaction type, if any.
	 * @param string[]             $traces       Retained trace ids that illustrate it.
	 * @param bool                 $estimated    Values are extrapolated from a sample.
	 */
	public function __construct(
		public readonly string $rule,
		public readonly string $subject_type,
		public readonly string $subject,
		public readonly int $severity,
		public readonly string $confidence,
		public readonly array $metrics,
		public readonly float $occurrences,
		public readonly int $samples,
		public readonly float $impact_ms,
		public readonly string $component = '',
		public readonly string $attribution = self::ATTR_UNKNOWN,
		public readonly string $txn_type = '',
		public readonly array $traces = array(),
		public readonly bool $estimated = false
	) {
	}

	/**
	 * Stable fingerprint: one finding per rule and subject.
	 */
	public function fingerprint(): string {
		return md5( $this->rule . '|' . $this->subject_type . '|' . $this->subject );
	}

	/**
	 * Copy with example traces attached.
	 *
	 * @param string[] $traces Trace ids.
	 */
	public function with_traces( array $traces ): self {
		return new self( $this->rule, $this->subject_type, $this->subject, $this->severity, $this->confidence, $this->metrics, $this->occurrences, $this->samples, $this->impact_ms, $this->component, $this->attribution, $this->txn_type, $traces, $this->estimated );
	}

	/**
	 * Group key: findings about the same subject are shown together.
	 */
	public function group_key(): string {
		return substr( $this->subject_type . ':' . $this->subject, 0, 191 );
	}
}
