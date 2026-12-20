import { __ } from '@wordpress/i18n';
import {
	get,
	type ComponentRow,
	type HostDetail,
	type HostRow,
	type Paged,
	type Series,
	type Stats,
} from '../api/client';
import {
	Badge,
	Loading,
	Section,
	StatTile,
	useAsync,
} from '../components/common';
import { DataTable, type Column } from '../components/DataTable';
import { LineChart } from '../components/LineChart';
import { formatCount, formatMs, formatPct, formatTime } from '../utils/format';
import { href, navigate } from '../utils/route';
import { TYPE_LABELS } from './options';

type ServicesResponse = Paged< HostRow > & { totals: Stats; series: Series };

function statColumns< T extends Stats >(): Column< T >[] {
	return [
		{
			key: 'count',
			label: __( 'Calls', 'latency-pilot' ),
			sort: 'count',
			numeric: true,
			render: ( r ) => formatCount( r.count ),
		},
		{
			key: 'total',
			label: __( 'Total time', 'latency-pilot' ),
			sort: 'total_time',
			numeric: true,
			render: ( r ) => formatMs( r.total_ms ),
		},
		{
			key: 'avg',
			label: __( 'Avg', 'latency-pilot' ),
			sort: 'avg',
			numeric: true,
			render: ( r ) => formatMs( r.avg_ms ),
		},
		{
			key: 'p95',
			label: 'P95',
			numeric: true,
			render: ( r ) => formatMs( r.p95_ms ),
		},
		{
			key: 'max',
			label: __( 'Max', 'latency-pilot' ),
			sort: 'max',
			numeric: true,
			render: ( r ) => formatMs( r.max_ms ),
		},
		{
			key: 'fail',
			label: __( 'Failure rate', 'latency-pilot' ),
			sort: 'error_rate',
			numeric: true,
			render: ( r ) =>
				( r.error_rate ?? 0 ) > 0 ? (
					<Badge tone="critical">
						{ formatPct( r.error_rate, 1 ) }
					</Badge>
				) : (
					formatPct( r.error_rate, 1 )
				),
		},
	];
}

export function ExternalServices( {
	range,
	params,
}: {
	range: string;
	params: Record< string, string >;
} ): JSX.Element {
	if ( params.host ) {
		return <HostView range={ range } host={ params.host } />;
	}
	return <ServiceList range={ range } params={ params } />;
}

function ServiceList( {
	range,
	params,
}: {
	range: string;
	params: Record< string, string >;
} ): JSX.Element {
	const orderby = params.orderby ?? 'total_time';
	const order = ( params.order ?? 'desc' ) as 'asc' | 'desc';
	const page = Number( params.page ?? 1 );
	const state = useAsync< ServicesResponse >(
		() =>
			get( '/http/services', {
				range,
				orderby,
				order,
				page,
				per_page: 25,
			} ),
		[ range, orderby, order, page ]
	);
	const comps = useAsync< Paged< ComponentRow > >(
		() => get( '/http/components', { range, per_page: 25 } ),
		[ range ]
	);

	return (
		<>
			<p className="latency-pilot-muted">
				{ __(
					'Covers calls made through the WordPress HTTP API (wp_remote_*). Direct cURL, Guzzle or SDK clients that bypass it are not captured. Failure = transport error or 5xx; 4xx responses are counted but not as failures.',
					'latency-pilot'
				) }
			</p>
			<Loading state={ state }>
				{ ( d ) => (
					<>
						<div className="latency-pilot-tiles">
							<StatTile
								label={ __(
									'Outbound calls',
									'latency-pilot'
								) }
								value={ formatCount( d.totals.count ) }
							/>
							<StatTile
								label={ __( 'Total time', 'latency-pilot' ) }
								value={ formatMs( d.totals.total_ms ) }
							/>
							<StatTile
								label={ __( 'Median', 'latency-pilot' ) }
								value={ formatMs( d.totals.p50_ms ) }
							/>
							<StatTile
								label="P95"
								value={ formatMs( d.totals.p95_ms ) }
							/>
							<StatTile
								label={ __( 'Failure rate', 'latency-pilot' ) }
								value={ formatPct( d.totals.error_rate ) }
							/>
						</div>
						<Section title={ __( 'Services', 'latency-pilot' ) }>
							<DataTable
								caption={ __(
									'External services',
									'latency-pilot'
								) }
								rows={ d.items }
								rowKey={ ( r ) => r.host }
								orderby={ orderby }
								order={ order }
								onSort={ ( k, o ) =>
									navigate( 'services', {
										orderby: k,
										order: o,
									} )
								}
								page={ page }
								total={ d.total }
								onPage={ ( pg ) =>
									navigate( 'services', {
										...params,
										page: pg,
									} )
								}
								columns={ [
									{
										key: 'host',
										label: __( 'Host', 'latency-pilot' ),
										sort: 'name',
										render: ( r ) => (
											<a
												href={ href( 'services', {
													host: r.host,
												} ) }
											>
												{ r.host }
											</a>
										),
									},
									...statColumns< HostRow >(),
								] }
							/>
						</Section>
					</>
				) }
			</Loading>
			<Section
				title={ __( 'Initiating components', 'latency-pilot' ) }
				description={ __(
					'The first plugin, theme or mu-plugin frame on the call stack when the request was made. "core" means only WordPress core frames were found.',
					'latency-pilot'
				) }
			>
				<Loading state={ comps }>
					{ ( d ) => (
						<DataTable
							caption={ __( 'Components', 'latency-pilot' ) }
							rows={ d.items }
							rowKey={ ( r ) => r.component }
							columns={ [
								{
									key: 'c',
									label: __( 'Component', 'latency-pilot' ),
									render: ( r ) => r.component,
								},
								...statColumns< ComponentRow >(),
							] }
						/>
					) }
				</Loading>
			</Section>
		</>
	);
}

function HostView( {
	range,
	host,
}: {
	range: string;
	host: string;
} ): JSX.Element {
	const state = useAsync< HostDetail >(
		() => get( '/http/services/detail', { range, host } ),
		[ range, host ]
	);
	return (
		<>
			<p>
				<a href={ href( 'services' ) }>
					← { __( 'All services', 'latency-pilot' ) }
				</a>
			</p>
			<h2 className="latency-pilot-title">{ host }</h2>
			<Loading state={ state }>
				{ ( d ) => {
					const rs = d.series.points.length * d.series.interval;
					return (
						<>
							<div className="latency-pilot-tiles">
								<StatTile
									label={ __( 'Calls', 'latency-pilot' ) }
									value={ formatCount( d.totals.count ) }
									current={ d.totals.count }
									previous={ d.previous.count }
									higherIsWorse={ false }
								/>
								<StatTile
									label={ __( 'Median', 'latency-pilot' ) }
									value={ formatMs( d.totals.p50_ms ) }
									current={ d.totals.p50_ms }
									previous={ d.previous.p50_ms }
								/>
								<StatTile
									label="P95"
									value={ formatMs( d.totals.p95_ms ) }
									current={ d.totals.p95_ms }
									previous={ d.previous.p95_ms }
								/>
								<StatTile
									label={ __(
										'Failure rate',
										'latency-pilot'
									) }
									value={ formatPct( d.totals.error_rate ) }
									current={ d.totals.error_rate }
									previous={ d.previous.error_rate }
								/>
								<StatTile
									label={ __(
										'Total time',
										'latency-pilot'
									) }
									value={ formatMs( d.totals.total_ms ) }
									current={ d.totals.total_ms }
									previous={ d.previous.total_ms }
								/>
							</div>
							<Section title={ __( 'Latency', 'latency-pilot' ) }>
								<LineChart
									title={ __(
										'Median and P95 latency',
										'latency-pilot'
									) }
									points={ d.series.points }
									interval={ d.series.interval }
									rangeSeconds={ rs }
									format={ formatMs }
									series={ [
										{
											key: 'p50',
											label: __(
												'Median',
												'latency-pilot'
											),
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
							<Section
								title={ __( 'Endpoints', 'latency-pilot' ) }
							>
								<DataTable
									caption={ __(
										'Endpoints',
										'latency-pilot'
									) }
									rows={ d.endpoints }
									rowKey={ ( r ) => r.endpoint }
									columns={ [
										{
											key: 'e',
											label: __(
												'Endpoint',
												'latency-pilot'
											),
											render: ( r ) => (
												<span className="latency-pilot-mono">
													{ r.endpoint }
												</span>
											),
										},
										...statColumns(),
									] }
								/>
							</Section>
							{ d.repeated.length > 0 && (
								<Section
									title={ __(
										'Repeated within a single request',
										'latency-pilot'
									) }
									description={ __(
										'The same endpoint was called more than once in one transaction. GET calls with stable successful responses may be candidates for caching; verify the response is not user-specific or time-sensitive before caching it.',
										'latency-pilot'
									) }
								>
									<DataTable
										caption={ __(
											'Repeated calls',
											'latency-pilot'
										) }
										rows={ d.repeated }
										rowKey={ ( r ) =>
											r.method + r.endpoint
										}
										columns={ [
											{
												key: 'e',
												label: __(
													'Endpoint',
													'latency-pilot'
												),
												render: ( r ) => (
													<span className="latency-pilot-mono">
														{ r.method }{ ' ' }
														{ r.endpoint }
													</span>
												),
											},
											{
												key: 'p',
												label: __(
													'Calls per request',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) =>
													r.per_transaction,
											},
											{
												key: 'c',
												label: __(
													'Calls',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) => r.calls,
											},
											{
												key: 's',
												label: __(
													'2xx ratio',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) =>
													formatPct(
														r.success_ratio,
														0
													),
											},
											{
												key: 'a',
												label: __(
													'Avg',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) =>
													formatMs( r.avg_ms ),
											},
										] }
									/>
								</Section>
							) }
							<div className="latency-pilot-grid-2">
								<Section
									title={ __(
										'Called by transactions',
										'latency-pilot'
									) }
								>
									<DataTable
										caption={ __(
											'Transactions',
											'latency-pilot'
										) }
										rows={ d.by_transaction }
										rowKey={ ( r ) => r.type + r.name }
										columns={ [
											{
												key: 'n',
												label: __(
													'Transaction',
													'latency-pilot'
												),
												render: ( r ) => (
													<a
														href={ href(
															'transactions',
															{
																type: r.type,
																name: r.name,
															}
														) }
													>
														{ r.name }
													</a>
												),
											},
											{
												key: 't',
												label: __(
													'Type',
													'latency-pilot'
												),
												render: ( r ) =>
													TYPE_LABELS[ r.type ] ??
													r.type,
											},
											{
												key: 'c',
												label: __(
													'Calls',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) =>
													formatCount( r.calls ),
											},
											{
												key: 'tt',
												label: __(
													'Total time',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) =>
													formatMs( r.total_ms ),
											},
											{
												key: 'f',
												label: __(
													'Failures',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) =>
													formatCount( r.failures ),
											},
										] }
									/>
								</Section>
								<Section
									title={ __(
										'Initiated by',
										'latency-pilot'
									) }
								>
									<DataTable
										caption={ __(
											'Callers',
											'latency-pilot'
										) }
										rows={ d.callers }
										rowKey={ ( r ) =>
											r.component + r.caller
										}
										columns={ [
											{
												key: 'c',
												label: __(
													'Component',
													'latency-pilot'
												),
												render: ( r ) => (
													<>
														{ r.component }
														<div className="latency-pilot-muted latency-pilot-mono">
															{ r.caller || '—' }
														</div>
													</>
												),
											},
											{
												key: 'n',
												label: __(
													'Calls',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) =>
													formatCount( r.calls ),
											},
											{
												key: 't',
												label: __(
													'Total time',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) =>
													formatMs( r.total_ms ),
											},
										] }
									/>
								</Section>
							</div>
							<div className="latency-pilot-grid-2">
								<Section
									title={ __( 'Responses', 'latency-pilot' ) }
								>
									<DataTable
										caption={ __(
											'Status distribution',
											'latency-pilot'
										) }
										rows={ d.statuses }
										rowKey={ ( r ) =>
											`${ r.status }${ r.error_class }`
										}
										columns={ [
											{
												key: 's',
												label: __(
													'Status',
													'latency-pilot'
												),
												render: ( r ) =>
													r.status || '—',
											},
											{
												key: 'e',
												label: __(
													'Error class',
													'latency-pilot'
												),
												render: ( r ) =>
													r.error_class || '—',
											},
											{
												key: 'c',
												label: __(
													'Calls',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) =>
													formatCount( r.calls ),
											},
										] }
									/>
								</Section>
								<Section
									title={ __(
										'Recent failures',
										'latency-pilot'
									) }
								>
									<DataTable
										caption={ __(
											'Recent failures',
											'latency-pilot'
										) }
										rows={ d.recent_failures }
										rowKey={ ( r ) =>
											`${ r.trace_id }${ r.started_ms }${ r.endpoint }`
										}
										empty={ __(
											'No failures in this range.',
											'latency-pilot'
										) }
										columns={ [
											{
												key: 't',
												label: __(
													'Time',
													'latency-pilot'
												),
												render: ( r ) =>
													r.trace_id ? (
														<a
															href={ href(
																'trace',
																{
																	id: r.trace_id,
																}
															) }
														>
															{ formatTime(
																r.started_ms
															) }
														</a>
													) : (
														formatTime(
															r.started_ms
														)
													),
											},
											{
												key: 'e',
												label: __(
													'Request',
													'latency-pilot'
												),
												render: ( r ) => (
													<span className="latency-pilot-mono">
														{ r.method }{ ' ' }
														{ r.endpoint }
													</span>
												),
											},
											{
												key: 'c',
												label: __(
													'Error',
													'latency-pilot'
												),
												render: ( r ) => (
													<Badge tone="critical">
														{ r.status ||
															r.error_class }
													</Badge>
												),
											},
											{
												key: 'd',
												label: __(
													'Duration',
													'latency-pilot'
												),
												numeric: true,
												render: ( r ) =>
													formatMs( r.duration_ms ),
											},
										] }
									/>
								</Section>
							</div>
						</>
					);
				} }
			</Loading>
		</>
	);
}
