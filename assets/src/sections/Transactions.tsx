import { SelectControl, SearchControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	get,
	type Paged,
	type TraceSummary,
	type TransactionDetail,
	type TransactionRow,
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
import {
	formatBytes,
	formatCount,
	formatMs,
	formatPct,
	formatTime,
} from '../utils/format';
import { href, navigate } from '../utils/route';
import { deploymentMarkers } from './Overview';
import { METHOD_OPTIONS, TYPE_LABELS, TYPE_OPTIONS } from './options';

export function Transactions( {
	range,
	params,
}: {
	range: string;
	params: Record< string, string >;
} ): JSX.Element {
	if ( params.name && params.type ) {
		return (
			<TransactionDetailView
				range={ range }
				type={ params.type }
				name={ params.name }
			/>
		);
	}
	return <TransactionList range={ range } params={ params } />;
}

function TransactionList( {
	range,
	params,
}: {
	range: string;
	params: Record< string, string >;
} ): JSX.Element {
	const type = params.type ?? '';
	const method = params.method ?? '';
	const orderby = params.orderby ?? 'total_time';
	const order = ( params.order ?? 'desc' ) as 'asc' | 'desc';
	const page = Number( params.page ?? 1 );
	const [ search, setSearch ] = useState( params.search ?? '' );
	const set = ( p: Record< string, string | number > ) =>
		navigate( 'transactions', { ...params, page: 1, ...p } );

	useEffect( () => {
		const id = window.setTimeout( () => {
			if ( ( params.search ?? '' ) !== search ) {
				set( { search } );
			}
		}, 350 );
		return () => window.clearTimeout( id );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ search ] );

	const state = useAsync< Paged< TransactionRow > >(
		() =>
			get( '/transactions', {
				range,
				type,
				method,
				orderby,
				order,
				page,
				per_page: 25,
				search: params.search,
			} ),
		[ range, type, method, orderby, order, page, params.search ]
	);

	const columns: Column< TransactionRow >[] = [
		{
			key: 'name',
			label: __( 'Transaction', 'latency-pilot' ),
			sort: 'name',
			render: ( r ) => (
				<>
					<a
						href={ href( 'transactions', {
							type: r.type,
							name: r.name,
						} ) }
					>
						{ r.name }
					</a>
					<div className="latency-pilot-muted">
						{ TYPE_LABELS[ r.type ] ?? r.type }
					</div>
				</>
			),
		},
		{
			key: 'share',
			label: __( 'Time share', 'latency-pilot' ),
			sort: 'total_time',
			numeric: true,
			render: ( r ) => (
				<span className="latency-pilot-share">
					<span
						className="latency-pilot-share__bar"
						style={ {
							width: `${ Math.min(
								100,
								( r.time_share ?? 0 ) * 100
							) }%`,
						} }
					/>
					{ formatPct( r.time_share, 1 ) }
				</span>
			),
		},
		{
			key: 'count',
			label: __( 'Requests', 'latency-pilot' ),
			sort: 'count',
			numeric: true,
			render: ( r ) => formatCount( r.count ),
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
			key: 'err',
			label: __( 'Error rate', 'latency-pilot' ),
			sort: 'error_rate',
			numeric: true,
			render: ( r ) => formatPct( r.error_rate, 1 ),
		},
		{
			key: 'db',
			label: __( 'Queries', 'latency-pilot' ),
			numeric: true,
			render: ( r ) => formatCount( r.avg_db_queries ),
		},
		{
			key: 'http',
			label: __( 'HTTP time', 'latency-pilot' ),
			numeric: true,
			render: ( r ) => formatMs( r.avg_http_ms ),
		},
	];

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
					onChange={ ( v ) => set( { type: v } ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'HTTP method', 'latency-pilot' ) }
					value={ method }
					options={ METHOD_OPTIONS }
					onChange={ ( v ) => set( { method: v } ) }
				/>
				<SearchControl
					__nextHasNoMarginBottom
					label={ __( 'Search transactions', 'latency-pilot' ) }
					value={ search }
					onChange={ setSearch }
				/>
			</div>
			<Section
				title={ __( 'Transactions', 'latency-pilot' ) }
				description={ __(
					'Grouped by normalized operation. Default order: share of total server time, the usual best place to start.',
					'latency-pilot'
				) }
			>
				<Loading state={ state }>
					{ ( d ) => (
						<DataTable
							caption={ __( 'Transactions', 'latency-pilot' ) }
							columns={ columns }
							rows={ d.items }
							rowKey={ ( r ) => `${ r.type }|${ r.name }` }
							orderby={ orderby }
							order={ order }
							onSort={ ( k, o ) =>
								set( { orderby: k, order: o } )
							}
							page={ page }
							total={ d.total }
							onPage={ ( pg ) =>
								navigate( 'transactions', {
									...params,
									page: pg,
								} )
							}
						/>
					) }
				</Loading>
			</Section>
		</>
	);
}

export function traceColumns(): Column< TraceSummary >[] {
	return [
		{
			key: 'time',
			label: __( 'Started', 'latency-pilot' ),
			render: ( r ) => (
				<a href={ href( 'trace', { id: r.trace_id } ) }>
					{ formatTime( r.started_ms ) }
				</a>
			),
		},
		{
			key: 'name',
			label: __( 'Transaction', 'latency-pilot' ),
			render: ( r ) => r.name,
		},
		{
			key: 'dur',
			label: __( 'Duration', 'latency-pilot' ),
			numeric: true,
			render: ( r ) => formatMs( r.duration_ms ),
		},
		{
			key: 'status',
			label: __( 'Status', 'latency-pilot' ),
			numeric: true,
			render: ( r ) =>
				r.is_error ? (
					<Badge tone="critical">{ r.status || r.error_class }</Badge>
				) : (
					r.status || '—'
				),
		},
		{
			key: 'reason',
			label: __( 'Kept because', 'latency-pilot' ),
			render: ( r ) => r.trace_reason,
		},
		{
			key: 'q',
			label: __( 'Queries', 'latency-pilot' ),
			numeric: true,
			render: ( r ) => r.db_queries,
		},
		{
			key: 'http',
			label: __( 'HTTP', 'latency-pilot' ),
			numeric: true,
			render: ( r ) =>
				`${ r.http_count } / ${ formatMs( r.http_time_ms ) }`,
		},
	];
}

function TransactionDetailView( {
	range,
	type,
	name,
}: {
	range: string;
	type: string;
	name: string;
} ): JSX.Element {
	const state = useAsync< TransactionDetail >(
		() => get( '/transactions/detail', { range, type, name } ),
		[ range, type, name ]
	);
	return (
		<>
			<p>
				<a href={ href( 'transactions' ) }>
					← { __( 'All transactions', 'latency-pilot' ) }
				</a>
			</p>
			<h2 className="latency-pilot-title">
				{ name } <Badge>{ TYPE_LABELS[ type ] ?? type }</Badge>
			</h2>
			<Loading state={ state }>
				{ ( d ) => {
					const t = d.totals;
					const p = d.previous;
					const rs = d.series.points.length * d.series.interval;
					const markers = deploymentMarkers( d.deployments );
					return (
						<>
							<div className="latency-pilot-tiles">
								<StatTile
									label={ __( 'Requests', 'latency-pilot' ) }
									value={ formatCount( t.count ) }
									current={ t.count }
									previous={ p.count }
									higherIsWorse={ false }
								/>
								<StatTile
									label={ __( 'Median', 'latency-pilot' ) }
									value={ formatMs( t.p50_ms ) }
									current={ t.p50_ms }
									previous={ p.p50_ms }
								/>
								<StatTile
									label="P95"
									value={ formatMs( t.p95_ms ) }
									current={ t.p95_ms }
									previous={ p.p95_ms }
								/>
								<StatTile
									label="P99"
									value={ formatMs( t.p99_ms ) }
									current={ t.p99_ms }
									previous={ p.p99_ms }
								/>
								<StatTile
									label={ __(
										'Error rate',
										'latency-pilot'
									) }
									value={ formatPct( t.error_rate ) }
									current={ t.error_rate }
									previous={ p.error_rate }
								/>
								<StatTile
									label={ __(
										'Queries / request',
										'latency-pilot'
									) }
									value={ formatCount( t.avg_db_queries ) }
									current={ t.avg_db_queries }
									previous={ p.avg_db_queries }
								/>
								<StatTile
									label={ __(
										'HTTP time / request',
										'latency-pilot'
									) }
									value={ formatMs( t.avg_http_ms ) }
									current={ t.avg_http_ms }
									previous={ p.avg_http_ms }
								/>
								<StatTile
									label={ __(
										'Avg peak memory',
										'latency-pilot'
									) }
									value={ formatBytes( t.avg_mem ) }
									current={ t.avg_mem }
									previous={ p.avg_mem }
								/>
							</div>
							<div className="latency-pilot-grid-2">
								<Section
									title={ __(
										'Response time',
										'latency-pilot'
									) }
								>
									<LineChart
										title={ __(
											'Median and P95',
											'latency-pilot'
										) }
										points={ d.series.points }
										interval={ d.series.interval }
										rangeSeconds={ rs }
										markers={ markers }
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
									title={ __(
										'Throughput',
										'latency-pilot'
									) }
								>
									<LineChart
										title={ __(
											'Requests per minute',
											'latency-pilot'
										) }
										points={ d.series.points }
										interval={ d.series.interval }
										rangeSeconds={ rs }
										markers={ markers }
										format={ ( v ) =>
											formatCount(
												v === null
													? null
													: Math.round( v * 100 ) /
															100
											)
										}
										series={ [
											{
												key: 'rpm',
												label: __(
													'Requests / min',
													'latency-pilot'
												),
												slot: '--latency-pilot-series-1',
												value: ( x ) => x.rpm,
											},
										] }
									/>
								</Section>
							</div>
							<Section
								title={ __(
									'External calls made by this transaction',
									'latency-pilot'
								) }
								description={ __(
									'From raw data within the retention window. Calls per transaction above 1 indicate repeated calls in a single request.',
									'latency-pilot'
								) }
							>
								<DataTable
									caption={ __(
										'External calls',
										'latency-pilot'
									) }
									rows={ d.http }
									rowKey={ ( r ) =>
										`${ r.host }${ r.method }${ r.endpoint }`
									}
									empty={ __(
										'No outbound HTTP calls recorded.',
										'latency-pilot'
									) }
									columns={ [
										{
											key: 'ep',
											label: __(
												'Endpoint',
												'latency-pilot'
											),
											render: ( r ) => (
												<>
													<a
														href={ href(
															'services',
															{ host: r.host }
														) }
													>
														{ r.host }
													</a>
													<span className="latency-pilot-mono">
														{ ' ' }
														{ r.method }{ ' ' }
														{ r.endpoint }
													</span>
												</>
											),
										},
										{
											key: 'calls',
											label: __(
												'Calls',
												'latency-pilot'
											),
											numeric: true,
											render: ( r ) =>
												formatCount( r.calls ),
										},
										{
											key: 'per',
											label: __(
												'Per request',
												'latency-pilot'
											),
											numeric: true,
											render: ( r ) => r.calls_per_txn,
										},
										{
											key: 'avg',
											label: __( 'Avg', 'latency-pilot' ),
											numeric: true,
											render: ( r ) =>
												formatMs( r.avg_ms ),
										},
										{
											key: 'max',
											label: __( 'Max', 'latency-pilot' ),
											numeric: true,
											render: ( r ) =>
												formatMs( r.max_ms ),
										},
										{
											key: 'fail',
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
							<div className="latency-pilot-grid-2">
								<Section
									title={ __(
										'Slowest retained traces',
										'latency-pilot'
									) }
								>
									<DataTable
										caption={ __(
											'Slowest traces',
											'latency-pilot'
										) }
										rows={ d.slowest.items }
										rowKey={ ( r ) => r.trace_id }
										columns={ traceColumns() }
										empty={ __(
											'No traces retained in this range.',
											'latency-pilot'
										) }
									/>
								</Section>
								<Section
									title={ __(
										'Recent retained traces',
										'latency-pilot'
									) }
								>
									<DataTable
										caption={ __(
											'Recent traces',
											'latency-pilot'
										) }
										rows={ d.traces.items }
										rowKey={ ( r ) => r.trace_id }
										columns={ traceColumns() }
										empty={ __(
											'No traces retained in this range.',
											'latency-pilot'
										) }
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
