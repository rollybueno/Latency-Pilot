<?php
/**
 * Renders stored findings for the API.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Insights;

/**
 * Text is produced at read time from stored evidence, in the viewer's
 * locale. Every finding answers: what, where, how often, impact, evidence,
 * next steps.
 */
final class Presenter {

	/**
	 * Constructor.
	 *
	 * @param RuleRegistry $rules Rules.
	 */
	public function __construct( private RuleRegistry $rules ) {
	}

	/**
	 * Present a stored row.
	 *
	 * @param array<string, mixed> $row  Row.
	 * @param bool                 $full Include evidence details.
	 * @return array<string, mixed>
	 */
	public function present( array $row, bool $full = false ): array {
		$evidence = json_decode( (string) $row['evidence'], true );
		$evidence = is_array( $evidence ) ? $evidence : array();
		$rule     = $this->rules->get( (string) $row['rule'] );
		$text     = array(
			'title'     => (string) $row['rule'] . ': ' . (string) $row['subject'],
			'what'      => '',
			'verified'  => array(),
			'suspected' => array(),
			'next'      => array(),
		);
		if ( $rule && $evidence ) {
			try {
				$text = $rule->present( array_merge( $evidence, array( 'subject' => (string) $row['subject'] ) ) );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		$window = (array) ( $evidence['window'] ?? array( 0, 0 ) );
		$hours  = max( 1, ( (int) ( $window[1] ?? 0 ) - (int) ( $window[0] ?? 0 ) ) / 3600 );
		$out    = array(
			'id'                => (int) $row['id'],
			'rule'              => (string) $row['rule'],
			'rule_label'        => $rule ? $rule->label : (string) $row['rule'],
			'category'          => (string) $row['category'],
			'severity'          => Scoring::LABELS[ (int) $row['severity'] ] ?? 'info',
			'severity_level'    => (int) $row['severity'],
			'confidence'        => (string) $row['confidence'],
			'priority'          => (float) $row['priority'],
			'status'            => (string) $row['status'],
			'status_by'         => (string) $row['status_by'],
			'title'             => $text['title'],
			'what'              => $text['what'],
			'subject_type'      => (string) $row['subject_type'],
			'subject'           => (string) $row['subject'],
			'group'             => (string) $row['group_key'],
			'component'         => (string) $row['component'],
			'attribution'       => (string) ( $evidence['attribution'] ?? 'unknown' ),
			'txn_type'          => (string) $row['txn_type'],
			'occurrences'       => (float) $row['occurrences'],
			'samples'           => (int) $row['samples'],
			'estimated'         => (bool) ( $evidence['estimated'] ?? false ),
			'impact_ms'         => (float) $row['impact_ms'],
			'impact_per_day_ms' => round( (float) $row['impact_ms'] * 24 / $hours, 1 ),
			'window_hours'      => round( $hours, 1 ),
			'first_seen_ms'     => (int) $row['first_seen_ms'],
			'last_seen_ms'      => (int) $row['last_seen_ms'],
			'detections'        => (int) $row['detections'],
			'days_seen'         => (int) $row['days_seen'],
			'reopened'          => (int) $row['reopened'],
			'traces'            => array_values( (array) ( $evidence['traces'] ?? array() ) ),
		);
		if ( $full ) {
			$out['metrics']         = (array) ( $evidence['metrics'] ?? array() );
			$out['verified']        = $text['verified'];
			$out['suspected']       = $text['suspected'];
			$out['recommendations'] = $text['next'];
			$out['caveats']         = RuleKit::caveats( $evidence );
			$out['requires']        = $rule ? $rule->requires : '';
		}
		return $out;
	}
}
