import { SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { get, type Overview as OverviewData } from '../api/client';
import { Loading, Section, StatTile, useAsync } from '../components/common';
import { LineChart, type Marker } from '../components/LineChart';
import { formatBytes, formatCount, formatMs, formatPct } from '../utils/format';
import { navigate } from '../utils/route';
import { TYPE_OPTIONS, METHOD_OPTIONS } from './options';

export function Overview( {
	range,
	params,
}: {
	range: string;
	params: Record< string, string >;
} ): JSX.Element {
	const type = params.type ?? '';
	const method = params.method ?? '';
	const state = useAsync< OverviewData >(
		() => get( '/overview', { range, type, method } ),
		[ range, type, method ]
	);
	const set = ( k: string, v: string ) =>
		navigate( 'overview', { ...params, [ k ]: v } );

	return (
		<>
			<div
				className="latency-pilot-filters"
				role="group"
				aria-label={ __( 'Filters', 'latency-pilot' ) }
			>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Request type', 'latency-pilot' ) }
					value={ type }
					options={ TYPE_OPTIONS }
					onChange={ ( v ) => set( 'type', v ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'HTTP method', 'latency-pilot' ) }
					value={ method }
					options={ METHOD_OPTIONS }
					onChange={ ( v ) => set( 'method', v ) }
				/>
			</div>
			<Loading state={ state }>
				{ ( d ) => <OverviewBody d={ d } /> }
			</Loading>
		</>
	);
}

export function deploymentMarkers(
	d: {
		created_ms: number;
		label: string;
		version_to: string;
		source: string;
		status?: string;
	}[]
): Marker[] {
	return d.map( ( x ) => ( {
		t: x.created_ms / 1000,
		label: `${ x.label } ${ x.version_to } (${ x.source.replace(
			'_',
			' '
		) }${
			x.status === 'failed'
				? `, ${ __( 'failed', 'latency-pilot' ) }`
				: ''
		})`,
	} ) );
}

function OverviewBody( { d }: { d: OverviewData } ): JSX.Element {
	const t = d.totals;
	const p = d.previous;
	const rangeSeconds = d.range.to - d.range.from;
	const markers = deploymentMarkers( d.deployments );
	const sampled = d.settings.sample_rate < 1;

	return (
		<>
			{ t.samples === 0 && (
				<p className="latency-pilot-callout">
					{ __(
						'No monitored requests in this range yet. Data appears after the next aggregation run (every minute via WP-Cron or `wp latency-pilot aggregate`).',
						'latency-pilot'
					) }
				</p>
			) }
			<div className="latency-pilot-tiles">
				<StatTile
					label={
						sampled
							? __( 'Requests (estimated)', 'latency-pilot' )
							: __( 'Requests', 'latency-pilot' )
					}
					value={ formatCount( t.count ) }
					current={ t.count }
					previous={ p.count }
					higherIsWorse={ false }
				/>
				<StatTile
					label={ __( 'Requests / min', 'latency-pilot' ) }
					value={ formatCount( t.rpm ) }
					current={ t.rpm }
					previous={ p.rpm }
					higherIsWorse={ false }
				/>
				<StatTile
					label={ __( 'Average', 'latency-pilot' ) }
					value={ formatMs( t.avg_ms ) }
					current={ t.avg_ms }
					previous={ p.avg_ms }
				/>
				<StatTile
					label={ __( 'Median', 'latency-pilot' ) }
					value={ formatMs( t.p50_ms ) }
					current={ t.p50_ms }
					previous={ p.p50_ms }
				/>
				<StatTile
					label={ __( 'P95', 'latency-pilot' ) }
					value={ formatMs( t.p95_ms ) }
					current={ t.p95_ms }
					previous={ p.p95_ms }
				/>
				<StatTile
					label={ __( 'P99', 'latency-pilot' ) }
					value={ formatMs( t.p99_ms ) }
					current={ t.p99_ms }
					previous={ p.p99_ms }
				/>
				<StatTile
					label={ __( 'Error rate', 'latency-pilot' ) }
					value={ formatPct( t.error_rate ) }
					current={ t.error_rate }
					previous={ p.error_rate }
				/>
				<StatTile
					label={ __( 'Slow requests', 'latency-pilot' ) }
					value={ formatCount( t.slow ) }
					current={ t.slow }
					previous={ p.slow }
					hint={ `≥ ${ formatMs( d.settings.slow_threshold_ms ) }` }
				/>
				<StatTile
					label={ __( 'Peak memory (max)', 'latency-pilot' ) }
					value={ formatBytes( t.max_mem ) }
					current={ t.avg_mem }
					previous={ p.avg_mem }
					hint={ `${ __( 'avg', 'latency-pilot' ) } ${ formatBytes(
						t.avg_mem
					) }` }
				/>
				<StatTile
					label={ __( 'DB queries / request', 'latency-pilot' ) }
					value={ formatCount( t.avg_db_queries ) }
					current={ t.avg_db_queries }
					previous={ p.avg_db_queries }
				/>
				<StatTile
					label={ __( 'DB time / request', 'latency-pilot' ) }
					value={ formatMs( t.avg_db_ms ) }
					hint={
						t.avg_db_ms === null
							? __(
									'Not measured (SAVEQUERIES off)',
									'latency-pilot'
							  )
							: `${ formatPct( t.db_coverage, 0 ) } ${ __(
									'of requests measured',
									'latency-pilot'
							  ) }`
					}
				/>
				<StatTile
					label={ __( 'External HTTP / request', 'latency-pilot' ) }
					value={ formatMs( t.avg_http_ms ) }
					current={ t.avg_http_ms }
					previous={ p.avg_http_ms }
					hint={ `${ formatCount( t.avg_http_calls ) } ${ __(
						'calls avg',
						'latency-pilot'
					) }` }
				/>
			</div>
			{ sampled && (
				<p className="latency-pilot-muted">
					{ __(
						'Counts are estimates from a representative sample',
						'latency-pilot'
					) }{ ' ' }
					({ formatPct( d.settings.sample_rate, 1 ) }).{ ' ' }
					{ __(
						'Retained slow/failed traces outside the sample are excluded from these statistics.',
						'latency-pilot'
					) }
				</p>
			) }
			<div className="latency-pilot-grid-2">
				<Section title={ __( 'Response time', 'latency-pilot' ) }>
					<LineChart
						title={ __(
							'Response time: median and P95',
							'latency-pilot'
						) }
						points={ d.series.points }
						interval={ d.series.interval }
						rangeSeconds={ rangeSeconds }
						markers={ markers }
						format={ formatMs }
						series={ [
							{
								key: 'p50',
								label: __( 'Median', 'latency-pilot' ),
								slot: '--latency-pilot-series-1',
								value: ( x ) => x.p50_ms,
							},
							{
								key: 'p95',
								label: 'P95',
								slot: '--latency-pilot-series-2',
								value: ( x ) => x.p95_ms,
							},
						] }
					/>
				</Section>
				<Section title={ __( 'Throughput', 'latency-pilot' ) }>
					<LineChart
						title={ __( 'Requests per minute', 'latency-pilot' ) }
						points={ d.series.points }
						interval={ d.series.interval }
						rangeSeconds={ rangeSeconds }
						markers={ markers }
						format={ ( v ) =>
							formatCount(
								v === null ? null : Math.round( v * 100 ) / 100
							)
						}
						series={ [
							{
								key: 'rpm',
								label: __( 'Requests / min', 'latency-pilot' ),
								slot: '--latency-pilot-series-1',
								value: ( x ) => x.rpm,
							},
						] }
					/>
				</Section>
				<Section title={ __( 'Errors', 'latency-pilot' ) }>
					<LineChart
						title={ __( 'Error rate', 'latency-pilot' ) }
						points={ d.series.points }
						interval={ d.series.interval }
						rangeSeconds={ rangeSeconds }
						markers={ markers }
						format={ ( v ) => formatPct( v, 1 ) }
						series={ [
							{
								key: 'err',
								label: __( 'Error rate', 'latency-pilot' ),
								slot: '--latency-pilot-series-1',
								value: ( x ) =>
									x.count > 0 ? x.error_rate : null,
							},
						] }
					/>
				</Section>
				<Section title={ __( 'External HTTP', 'latency-pilot' ) }>
					<LineChart
						title={ __(
							'External HTTP time per request',
							'latency-pilot'
						) }
						points={ d.series.points }
						interval={ d.series.interval }
						rangeSeconds={ rangeSeconds }
						markers={ markers }
						format={ formatMs }
						series={ [
							{
								key: 'http',
								label: __(
									'HTTP time / request',
									'latency-pilot'
								),
								slot: '--latency-pilot-series-1',
								value: ( x ) =>
									x.count > 0 ? x.avg_http_ms : null,
							},
						] }
					/>
				</Section>
			</div>
			{ markers.length > 0 && (
				<p className="latency-pilot-muted">
					{ __(
						'Triangles on charts mark deployments. A change near a marker is a correlation to investigate, not proof of cause.',
						'latency-pilot'
					) }
				</p>
			) }
		</>
	);
}
