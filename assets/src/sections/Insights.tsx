import {
	Button,
	Notice,
	SearchControl,
	SelectControl,
	TextControl,
	ToggleControl,
	CheckboxControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	boot,
	errorMessage,
	get,
	post,
	type ComponentRow,
	type HostRow,
	type Paged,
	type TransactionRow,
} from '../api/client';
import { Badge, Loading, Section, useAsync } from '../components/common';
import { DataTable, type Column } from '../components/DataTable';
import {
	formatBytes,
	formatCount,
	formatMs,
	formatPct,
	formatTime,
} from '../utils/format';
import { href, navigate } from '../utils/route';
import { TYPE_LABELS, TYPE_OPTIONS } from './options';

export interface Finding {
	id: number;
	rule: string;
	rule_label: string;
	category: string;
	severity: Severity;
	severity_level: number;
	confidence: 'high' | 'medium' | 'low';
	status: 'new' | 'active' | 'resolved' | 'dismissed';
	status_by: string;
	title: string;
	what: string;
	subject_type: string;
	subject: string;
	component: string;
	attribution: 'direct' | 'indirect' | 'unknown';
	txn_type: string;
	occurrences: number;
	samples: number;
	estimated: boolean;
	impact_ms: number;
	impact_per_day_ms: number;
	window_hours: number;
	first_seen_ms: number;
	last_seen_ms: number;
	detections: number;
	days_seen: number;
	reopened: number;
	traces: string[];
	metrics?: Record< string, unknown >;
	verified?: string[];
	suspected?: string[];
	recommendations?: string[];
	caveats?: string[];
	requires?: string;
}

type Severity = 'critical' | 'high' | 'medium' | 'low' | 'info';

interface InsightsResponse extends Paged< Finding > {
	enabled: boolean;
	counts: Record< Severity, number >;
	last_run: {
		finished_ms: number;
		status: string;
		duration_ms: number;
		rules: number;
		skipped: number;
		errors: number;
		coverage: { query_details?: boolean };
	};
	next_run: number | null;
}

const SEVERITIES: Severity[] = [ 'critical', 'high', 'medium', 'low', 'info' ];

export const SEVERITY_LABELS: Record< Severity, string > = {
	critical: __( 'Critical', 'latency-pilot' ),
	high: __( 'High', 'latency-pilot' ),
	medium: __( 'Medium', 'latency-pilot' ),
	low: __( 'Low', 'latency-pilot' ),
	info: __( 'Informational', 'latency-pilot' ),
};

const SEVERITY_TONE: Record<
	Severity,
	'critical' | 'warning' | 'info' | 'neutral'
> = {
	critical: 'critical',
	high: 'critical',
	medium: 'warning',
	low: 'info',
	info: 'neutral',
};

const CATEGORY_LABELS: Record< string, string > = {
	external_http: __( 'External HTTP', 'latency-pilot' ),
	database: __( 'Database', 'latency-pilot' ),
	transactions: __( 'Transactions', 'latency-pilot' ),
	components: __( 'Plugins & themes', 'latency-pilot' ),
	scheduled_tasks: __( 'Scheduled tasks', 'latency-pilot' ),
};

const STATUS_LABELS: Record< string, string > = {
	open: __( 'Open (new + active)', 'latency-pilot' ),
	new: __( 'New', 'latency-pilot' ),
	active: __( 'Active', 'latency-pilot' ),
	resolved: __( 'Resolved', 'latency-pilot' ),
	dismissed: __( 'Dismissed', 'latency-pilot' ),
	all: __( 'All', 'latency-pilot' ),
};

const ATTRIBUTION_LABELS: Record< string, string > = {
	direct: __( 'Direct attribution', 'latency-pilot' ),
	indirect: __( 'Indirect involvement', 'latency-pilot' ),
	unknown: __( 'Attribution unknown', 'latency-pilot' ),
};

function SeverityBadge( { severity }: { severity: Severity } ): JSX.Element {
	return (
		<Badge tone={ SEVERITY_TONE[ severity ] }>
			{ SEVERITY_LABELS[ severity ] }
		</Badge>
	);
}

/**
 * Link to the existing view that reports on the finding's subject.
 */
export function subjectLink(
	f: Pick< Finding, 'subject_type' | 'subject' >
): string | null {
	if ( f.subject_type === 'transaction' ) {
		const [ type, ...rest ] = f.subject.split( '|' );
		return href( 'transactions', { type, name: rest.join( '|' ) } );
	}
	if (
		f.subject_type === 'http_endpoint' ||
		f.subject_type === 'http_host'
	) {
		return href( 'services', { host: f.subject.split( '|' )[ 0 ] } );
	}
	return null;
}

/**
 * Format an evidence metric by its key.
 */
export function formatMetric( key: string, value: unknown ): string {
	if ( value === null || value === undefined ) {
		return '—';
	}
	if ( typeof value === 'object' ) {
		if ( Array.isArray( value ) ) {
			return value
				.map( ( v ) =>
					typeof v === 'object' ? JSON.stringify( v ) : String( v )
				)
				.join( ', ' );
		}
		return Object.entries( value as Record< string, unknown > )
			.map( ( [ k, v ] ) => `${ k }: ${ String( v ) }` )
			.join( ', ' );
	}
	if ( typeof value !== 'number' ) {
		return String( value );
	}
	if (
		/(_ms|^ms_per_day)$/.test( key ) ||
		key === 'before' ||
		key === 'after'
	) {
		return formatMs( value );
	}
	if ( /(share|rate|ratio|coverage|change)$/.test( key ) ) {
		return formatPct( value, 1 );
	}
	if ( /(mem|bytes|limit)$/.test( key ) ) {
		return formatBytes( value );
	}
	return formatCount( value );
}

export function Insights( {
	range,
	params,
}: {
	range: string;
	params: Record< string, string >;
} ): JSX.Element {
	if ( params.id ) {
		return <FindingDetail id={ Number( params.id ) } />;
	}
	return <FindingList range={ range } params={ params } />;
}

function FindingList( {
	range,
	params,
}: {
	range: string;
	params: Record< string, string >;
} ): JSX.Element {
	const status = params.status ?? 'open';
	const page = Number( params.page ?? 1 );
	const [ search, setSearch ] = useState( params.search ?? '' );
	const [ component, setComponent ] = useState( params.component ?? '' );
	const [ running, setRunning ] = useState( false );
	const [ notice, setNotice ] = useState< string | null >( null );
	const set = ( p: Record< string, string | number > ) =>
		navigate( 'insights', { ...params, page: 1, ...p } );

	useEffect( () => {
		const id = window.setTimeout( () => {
			if (
				( params.search ?? '' ) !== search ||
				( params.component ?? '' ) !== component
			) {
				set( { search, component } );
			}
		}, 350 );
		return () => window.clearTimeout( id );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ search, component ] );

	const query = {
		range,
		status,
		severity: params.severity,
		category: params.category,
		txn_type: params.txn_type,
		component: params.component,
		search: params.search,
		page,
		per_page: 25,
	};
	const state = useAsync< InsightsResponse >(
		() => get( '/insights', query ),
		[ JSON.stringify( query ) ]
	);

	const runNow = async () => {
		setRunning( true );
		try {
			const r = await post< { status: string; observed?: number } >(
				'/insights/run',
				{}
			);
			setNotice(
				sprintf(
					/* translators: 1: run status, 2: observations */
					__( 'Analysis %1$s: %2$d observations.', 'latency-pilot' ),
					r.status,
					r.observed ?? 0
				)
			);
			state.reload();
		} catch ( e ) {
			setNotice( errorMessage( e ) );
		}
		setRunning( false );
	};

	const columns: Column< Finding >[] = [
		{
			key: 'sev',
			label: __( 'Severity', 'latency-pilot' ),
			render: ( f ) => <SeverityBadge severity={ f.severity } />,
		},
		{
			key: 'title',
			label: __( 'Finding', 'latency-pilot' ),
			render: ( f ) => (
				<>
					<a href={ href( 'insights', { id: f.id } ) }>{ f.title }</a>
					<div className="latency-pilot-muted">
						{ CATEGORY_LABELS[ f.category ] ?? f.category }
						{ f.component && ` · ${ f.component }` }
						{ f.txn_type &&
							` · ${ TYPE_LABELS[ f.txn_type ] ?? f.txn_type }` }
					</div>
				</>
			),
		},
		{
			key: 'impact',
			label: __( 'Impact / day', 'latency-pilot' ),
			numeric: true,
			render: ( f ) =>
				f.impact_per_day_ms > 0
					? `${ f.estimated ? '≈ ' : '' }${ formatMs(
							f.impact_per_day_ms
					  ) }`
					: '—',
		},
		{
			key: 'occ',
			label: __( 'Occurrences', 'latency-pilot' ),
			numeric: true,
			render: ( f ) =>
				`${ f.estimated ? '≈ ' : '' }${ formatCount( f.occurrences ) }`,
		},
		{
			key: 'conf',
			label: __( 'Confidence', 'latency-pilot' ),
			render: ( f ) => f.confidence,
		},
		{
			key: 'seen',
			label: __( 'Last detected', 'latency-pilot' ),
			render: ( f ) => (
				<>
					{ formatTime( f.last_seen_ms ) }
					{ f.days_seen > 1 && (
						<div className="latency-pilot-muted">
							{ sprintf(
								/* translators: %d: days */
								__( 'seen on %d days', 'latency-pilot' ),
								f.days_seen
							) }
						</div>
					) }
				</>
			),
		},
		{
			key: 'status',
			label: __( 'Status', 'latency-pilot' ),
			render: ( f ) => STATUS_LABELS[ f.status ] ?? f.status,
		},
	];

	return (
		<>
			<Loading state={ state }>
				{ ( d ) => (
					<>
						{ ! d.enabled && (
							<Notice status="warning" isDismissible={ false }>
								{ __(
									'Performance Insights is disabled in Settings. Existing findings are shown but not updated.',
									'latency-pilot'
								) }
							</Notice>
						) }
						<div className="latency-pilot-insights-head">
							<p className="latency-pilot-muted">
								{ d.last_run.finished_ms
									? sprintf(
											/* translators: 1: time, 2: rules, 3: duration */
											__(
												'Last analysis %1$s: %2$d rules in %3$s.',
												'latency-pilot'
											),
											formatTime(
												d.last_run.finished_ms
											),
											d.last_run.rules,
											formatMs( d.last_run.duration_ms )
									  )
									: __(
											'No analysis has run yet. It runs every 15 minutes in the background.',
											'latency-pilot'
									  ) }{ ' ' }
								{ d.last_run.coverage.query_details === false &&
									__(
										'Per-query database insights need SAVEQUERIES data, which this site does not record; query counts are still analysed.',
										'latency-pilot'
									) }
							</p>
							{ boot.canManage && (
								<Button
									variant="secondary"
									isBusy={ running }
									disabled={ running }
									onClick={ runNow }
								>
									{ __(
										'Run analysis now',
										'latency-pilot'
									) }
								</Button>
							) }
						</div>
						{ notice && (
							<Notice
								status="info"
								onRemove={ () => setNotice( null ) }
							>
								{ notice }
							</Notice>
						) }
						<div
							className="latency-pilot-tiles"
							role="group"
							aria-label={ __(
								'Open findings by severity',
								'latency-pilot'
							) }
						>
							{ SEVERITIES.map( ( s ) => (
								<button
									type="button"
									key={ s }
									className={ `latency-pilot-tile latency-pilot-tile--button${
										params.severity === s
											? ' is-active'
											: ''
									}` }
									aria-pressed={ params.severity === s }
									onClick={ () =>
										set( {
											severity:
												params.severity === s ? '' : s,
										} )
									}
								>
									<span className="latency-pilot-tile__label">
										<SeverityBadge severity={ s } />
									</span>
									<span className="latency-pilot-tile__value">
										{ d.counts[ s ] ?? 0 }
									</span>
									<span className="latency-pilot-tile__delta latency-pilot-muted">
										{ __( 'open', 'latency-pilot' ) }
									</span>
								</button>
							) ) }
						</div>
					</>
				) }
			</Loading>

			<div
				className="latency-pilot-filters"
				role="group"
				aria-label={ __( 'Filters', 'latency-pilot' ) }
			>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Status', 'latency-pilot' ) }
					value={ status }
					options={ Object.entries( STATUS_LABELS ).map(
						( [ value, label ] ) => ( { value, label } )
					) }
					onChange={ ( v ) => set( { status: v } ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Severity', 'latency-pilot' ) }
					value={ ( params.severity ?? '' ) as Severity }
					options={ [
						{
							value: '',
							label: __( 'Any severity', 'latency-pilot' ),
						},
						...SEVERITIES.map( ( s ) => ( {
							value: s,
							label: SEVERITY_LABELS[ s ],
						} ) ),
					] }
					onChange={ ( v ) => set( { severity: v } ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Category', 'latency-pilot' ) }
					value={ params.category ?? '' }
					options={ [
						{
							value: '',
							label: __( 'All categories', 'latency-pilot' ),
						},
						...Object.entries( CATEGORY_LABELS ).map(
							( [ value, label ] ) => ( { value, label } )
						),
					] }
					onChange={ ( v ) => set( { category: v } ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Transaction type', 'latency-pilot' ) }
					value={ params.txn_type ?? '' }
					options={ TYPE_OPTIONS }
					onChange={ ( v ) => set( { txn_type: v } ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Component', 'latency-pilot' ) }
					value={ component }
					onChange={ setComponent }
				/>
				<SearchControl
					__nextHasNoMarginBottom
					label={ __( 'Search findings', 'latency-pilot' ) }
					value={ search }
					onChange={ setSearch }
				/>
			</div>

			<Section
				title={ __( 'Prioritized findings', 'latency-pilot' ) }
				description={ __(
					'Ordered by severity, then by cumulative impact and confidence. Values marked ≈ are estimated from the representative sample. Time range filters on when a finding was last detected.',
					'latency-pilot'
				) }
			>
				<Loading state={ state }>
					{ ( d ) => (
						<DataTable
							caption={ __( 'Findings', 'latency-pilot' ) }
							columns={ columns }
							rows={ d.items }
							rowKey={ ( f ) => String( f.id ) }
							page={ page }
							total={ d.total }
							onPage={ ( pg ) =>
								navigate( 'insights', { ...params, page: pg } )
							}
							empty={ __(
								'No findings match these filters.',
								'latency-pilot'
							) }
						/>
					) }
				</Loading>
			</Section>

			<Highlights range={ range } />
		</>
	);
}

function FindingMiniList( {
	title,
	focus,
	range,
}: {
	title: string;
	focus: string;
	range: string;
} ): JSX.Element {
	const state = useAsync< InsightsResponse >(
		() => get( '/insights', { range, focus, status: 'open', per_page: 5 } ),
		[ range, focus ]
	);
	return (
		<Section title={ title }>
			<Loading state={ state }>
				{ ( d ) =>
					d.items.length ? (
						<ul className="latency-pilot-mini">
							{ d.items.map( ( f ) => (
								<li key={ f.id }>
									<SeverityBadge severity={ f.severity } />{ ' ' }
									<a
										href={ href( 'insights', {
											id: f.id,
										} ) }
									>
										{ f.title }
									</a>
								</li>
							) ) }
						</ul>
					) : (
						<p className="latency-pilot-muted">
							{ __( 'None detected.', 'latency-pilot' ) }
						</p>
					)
				}
			</Loading>
		</Section>
	);
}

/**
 * Highlights reuse the existing ranked endpoints and link to their views.
 */
function Highlights( { range }: { range: string } ): JSX.Element {
	const txns = useAsync< Paged< TransactionRow > >(
		() =>
			get( '/transactions', {
				range,
				orderby: 'total_time',
				per_page: 5,
			} ),
		[ range ]
	);
	const hosts = useAsync< Paged< HostRow > >(
		() => get( '/http/services', { range, orderby: 'avg', per_page: 5 } ),
		[ range ]
	);
	const comps = useAsync< Paged< ComponentRow > >(
		() =>
			get( '/http/components', {
				range,
				orderby: 'total_time',
				per_page: 5,
			} ),
		[ range ]
	);
	return (
		<>
			<div className="latency-pilot-grid-2">
				<FindingMiniList
					title={ __(
						'Recent performance regressions',
						'latency-pilot'
					) }
					focus="regressions"
					range={ range }
				/>
				<FindingMiniList
					title={ __(
						'Recurring errors and timeouts',
						'latency-pilot'
					) }
					focus="failures"
					range={ range }
				/>
			</div>
			<div className="latency-pilot-grid-3">
				<Section
					title={ __(
						'Most expensive transactions',
						'latency-pilot'
					) }
				>
					<Loading state={ txns }>
						{ ( d ) => (
							<ul className="latency-pilot-mini">
								{ d.items.map( ( t ) => (
									<li key={ t.type + t.name }>
										<a
											href={ href( 'transactions', {
												type: t.type,
												name: t.name,
											} ) }
										>
											{ t.name }
										</a>{ ' ' }
										<span className="latency-pilot-muted">
											{ formatPct( t.time_share, 1 ) } ·
											P95 { formatMs( t.p95_ms ) }
										</span>
									</li>
								) ) }
							</ul>
						) }
					</Loading>
				</Section>
				<Section
					title={ __(
						'Slowest external dependencies',
						'latency-pilot'
					) }
				>
					<Loading state={ hosts }>
						{ ( d ) => (
							<ul className="latency-pilot-mini">
								{ d.items.map( ( h ) => (
									<li key={ h.host }>
										<a
											href={ href( 'services', {
												host: h.host,
											} ) }
										>
											{ h.host }
										</a>{ ' ' }
										<span className="latency-pilot-muted">
											{ __( 'avg', 'latency-pilot' ) }{ ' ' }
											{ formatMs( h.avg_ms ) } · P95{ ' ' }
											{ formatMs( h.p95_ms ) }
										</span>
									</li>
								) ) }
							</ul>
						) }
					</Loading>
				</Section>
				<Section
					title={ __(
						'Components by outbound waiting time',
						'latency-pilot'
					) }
				>
					<Loading state={ comps }>
						{ ( d ) => (
							<ul className="latency-pilot-mini">
								{ d.items.map( ( c ) => (
									<li key={ c.component }>
										{ c.component }{ ' ' }
										<span className="latency-pilot-muted">
											{ formatMs( c.total_ms ) }
										</span>
									</li>
								) ) }
							</ul>
						) }
					</Loading>
				</Section>
			</div>
		</>
	);
}

function FindingDetail( { id }: { id: number } ): JSX.Element {
	const state = useAsync< Finding >(
		() => get( `/insights/${ id }` ),
		[ id ]
	);
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const setStatus = async ( status: string ) => {
		setBusy( true );
		setError( null );
		try {
			await post( `/insights/${ id }`, { status } );
			state.reload();
		} catch ( e ) {
			setError( errorMessage( e ) );
		}
		setBusy( false );
	};

	return (
		<>
			<p>
				<a href={ href( 'insights' ) }>
					← { __( 'All findings', 'latency-pilot' ) }
				</a>
			</p>
			<Loading state={ state }>
				{ ( f ) => {
					const link = subjectLink( f );
					return (
						<>
							<h2 className="latency-pilot-title">{ f.title }</h2>
							<p className="latency-pilot-badges">
								<SeverityBadge severity={ f.severity } />{ ' ' }
								<Badge>
									{ sprintf(
										/* translators: %s: confidence */
										__( 'Confidence: %s', 'latency-pilot' ),
										f.confidence
									) }
								</Badge>{ ' ' }
								<Badge
									tone={
										f.status === 'resolved'
											? 'good'
											: 'neutral'
									}
								>
									{ STATUS_LABELS[ f.status ] }
									{ f.status_by === 'auto' &&
										f.status === 'resolved' &&
										` (${ __(
											'automatic',
											'latency-pilot'
										) })` }
								</Badge>{ ' ' }
								<span className="latency-pilot-muted">
									{ f.rule_label }
								</span>
							</p>
							{ error && (
								<Notice
									status="error"
									onRemove={ () => setError( null ) }
								>
									{ error }
								</Notice>
							) }
							{ boot.canManage && (
								<div className="latency-pilot-actions">
									{ f.status !== 'resolved' && (
										<Button
											variant="secondary"
											disabled={ busy }
											onClick={ () =>
												setStatus( 'resolved' )
											}
										>
											{ __(
												'Mark resolved',
												'latency-pilot'
											) }
										</Button>
									) }
									{ f.status !== 'dismissed' && (
										<Button
											variant="tertiary"
											disabled={ busy }
											onClick={ () =>
												setStatus( 'dismissed' )
											}
										>
											{ __( 'Dismiss', 'latency-pilot' ) }
										</Button>
									) }
									{ ( f.status === 'resolved' ||
										f.status === 'dismissed' ) && (
										<Button
											variant="tertiary"
											disabled={ busy }
											onClick={ () =>
												setStatus( 'active' )
											}
										>
											{ __( 'Reopen', 'latency-pilot' ) }
										</Button>
									) }
								</div>
							) }

							<div className="latency-pilot-grid-2">
								<Section
									title={ __(
										'What was detected',
										'latency-pilot'
									) }
								>
									<p>{ f.what }</p>
								</Section>
								<Section
									title={ __(
										'Where it occurs',
										'latency-pilot'
									) }
								>
									<dl className="latency-pilot-dl">
										<dt>
											{ __( 'Subject', 'latency-pilot' ) }
										</dt>
										<dd className="latency-pilot-mono">
											{ link ? (
												<a href={ link }>
													{ f.subject }
												</a>
											) : (
												f.subject
											) }
										</dd>
										<dt>
											{ __(
												'Component',
												'latency-pilot'
											) }
										</dt>
										<dd>{ f.component || '—' }</dd>
										<dt>
											{ __(
												'Attribution',
												'latency-pilot'
											) }
										</dt>
										<dd>
											{
												ATTRIBUTION_LABELS[
													f.attribution
												]
											}
										</dd>
										{ f.txn_type && (
											<>
												<dt>
													{ __(
														'Transaction type',
														'latency-pilot'
													) }
												</dt>
												<dd>
													{ TYPE_LABELS[
														f.txn_type
													] ?? f.txn_type }
												</dd>
											</>
										) }
									</dl>
								</Section>
								<Section
									title={ __( 'How often', 'latency-pilot' ) }
								>
									<dl className="latency-pilot-dl">
										<dt>
											{ __(
												'Occurrences in window',
												'latency-pilot'
											) }
										</dt>
										<dd>
											{ f.estimated && '≈ ' }
											{ formatCount(
												f.occurrences
											) }{ ' ' }
											<span className="latency-pilot-muted">
												{ sprintf(
													/* translators: 1: samples, 2: hours */
													__(
														'(%1$d samples analysed, %2$s h window)',
														'latency-pilot'
													),
													f.samples,
													String( f.window_hours )
												) }
											</span>
										</dd>
										<dt>
											{ __(
												'First / last detected',
												'latency-pilot'
											) }
										</dt>
										<dd>
											{ formatTime( f.first_seen_ms ) } –{ ' ' }
											{ formatTime( f.last_seen_ms ) }
										</dd>
										<dt>
											{ __(
												'Recurrence',
												'latency-pilot'
											) }
										</dt>
										<dd>
											{ sprintf(
												/* translators: 1: analysis runs, 2: days, 3: reopened */
												_n(
													'Detected in %1$d analysis runs on %2$d day; reopened %3$d times',
													'Detected in %1$d analysis runs on %2$d days; reopened %3$d times',
													f.days_seen,
													'latency-pilot'
												),
												f.detections,
												f.days_seen,
												f.reopened
											) }
										</dd>
									</dl>
								</Section>
								<Section
									title={ __(
										'Measured impact',
										'latency-pilot'
									) }
								>
									<dl className="latency-pilot-dl">
										<dt>
											{ __(
												'Cumulative time in window',
												'latency-pilot'
											) }
										</dt>
										<dd>
											{ f.impact_ms > 0
												? `${
														f.estimated ? '≈ ' : ''
												  }${ formatMs( f.impact_ms ) }`
												: __(
														'Not a time-based finding',
														'latency-pilot'
												  ) }
										</dd>
										<dt>
											{ __( 'Per day', 'latency-pilot' ) }
										</dt>
										<dd>
											{ f.impact_per_day_ms > 0
												? formatMs(
														f.impact_per_day_ms
												  )
												: '—' }
										</dd>
									</dl>
									{ ( f.caveats ?? [] ).map( ( c ) => (
										<p
											key={ c }
											className="latency-pilot-muted"
										>
											{ c }
										</p>
									) ) }
								</Section>
							</div>

							<Section
								title={ __(
									'Supporting evidence',
									'latency-pilot'
								) }
							>
								{ ( f.verified ?? [] ).length > 0 && (
									<>
										<h3>
											{ __(
												'Verified observations',
												'latency-pilot'
											) }
										</h3>
										<ul className="latency-pilot-list">
											{ ( f.verified ?? [] ).map(
												( v ) => (
													<li key={ v }>{ v }</li>
												)
											) }
										</ul>
									</>
								) }
								{ ( f.suspected ?? [] ).length > 0 && (
									<>
										<h3>
											{ __(
												'Suspected causes (not verified)',
												'latency-pilot'
											) }
										</h3>
										<ul className="latency-pilot-list">
											{ ( f.suspected ?? [] ).map(
												( v ) => (
													<li key={ v }>{ v }</li>
												)
											) }
										</ul>
									</>
								) }
								<h3>{ __( 'Metrics', 'latency-pilot' ) }</h3>
								<dl className="latency-pilot-dl">
									{ Object.entries( f.metrics ?? {} ).map(
										( [ k, v ] ) => (
											<div
												key={ k }
												className="latency-pilot-dl__row"
											>
												<dt>
													{ k.replace( /_/g, ' ' ) }
												</dt>
												<dd className="latency-pilot-mono">
													{ formatMetric( k, v ) }
												</dd>
											</div>
										)
									) }
								</dl>
								<h3>
									{ __( 'Example traces', 'latency-pilot' ) }
								</h3>
								{ f.traces.length ? (
									<ul className="latency-pilot-mini">
										{ f.traces.map( ( t ) => (
											<li key={ t }>
												<a
													className="latency-pilot-mono"
													href={ href( 'trace', {
														id: t,
													} ) }
												>
													{ t }
												</a>
											</li>
										) ) }
									</ul>
								) : (
									<p className="latency-pilot-muted">
										{ __(
											'No retained trace illustrates this finding (traces are kept selectively and expire sooner than findings).',
											'latency-pilot'
										) }
									</p>
								) }
							</Section>

							<Section
								title={ __(
									'What to investigate next',
									'latency-pilot'
								) }
								description={ __(
									'Recommendations are informational and generated from deterministic rules; review them before changing anything. Latency Pilot never changes your site.',
									'latency-pilot'
								) }
							>
								<ol className="latency-pilot-list">
									{ ( f.recommendations ?? [] ).map(
										( r ) => (
											<li key={ r }>{ r }</li>
										)
									) }
								</ol>
							</Section>
						</>
					);
				} }
			</Loading>
		</>
	);
}

interface RuleSetting {
	id: string;
	category: string;
	label: string;
	enabled: boolean;
	requires: string;
	params: {
		key: string;
		label: string;
		default: number;
		min: number;
		max: number;
		value: number;
	}[];
}

/**
 * Insights settings (rendered on the Settings screen).
 */
export function InsightsSettings(): JSX.Element {
	const state = useAsync< {
		settings: Record< string, unknown >;
		rules: RuleSetting[];
	} >( () => get( '/insights/settings' ), [] );
	const [ draft, setDraft ] = useState< Record< string, unknown > | null >(
		null
	);
	const [ msg, setMsg ] = useState< { ok: boolean; text: string } | null >(
		null
	);
	useEffect( () => {
		if ( state.data ) {
			setDraft( state.data.settings );
		}
	}, [ state.data ] );

	const disabled = ( draft?.disabled_rules as string[] ) ?? [];
	const thresholds = ( draft?.thresholds as Record< string, number > ) ?? {};
	const update = ( k: string, v: unknown ) =>
		setDraft( ( d ) => ( { ...( d ?? {} ), [ k ]: v } ) );

	const save = async () => {
		try {
			const r = await post< { settings: Record< string, unknown > } >(
				'/insights/settings',
				{ settings: draft }
			);
			setDraft( r.settings );
			setMsg( {
				ok: true,
				text: __( 'Insights settings saved.', 'latency-pilot' ),
			} );
		} catch ( e ) {
			setMsg( { ok: false, text: errorMessage( e ) } );
		}
	};

	return (
		<Section
			title={ __( 'Performance Insights', 'latency-pilot' ) }
			description={ __(
				'The analysis runs in the background every 15 minutes over the selected window. Thresholds are clamped to each rule’s allowed range.',
				'latency-pilot'
			) }
		>
			<Loading state={ state }>
				{ ( d ) =>
					draft ? (
						<>
							{ msg && (
								<Notice
									status={ msg.ok ? 'success' : 'error' }
									onRemove={ () => setMsg( null ) }
								>
									{ msg.text }
								</Notice>
							) }
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Enable Performance Insights',
									'latency-pilot'
								) }
								checked={ !! draft.enabled }
								onChange={ ( v ) => update( 'enabled', v ) }
							/>
							<div className="latency-pilot-form-grid">
								{ (
									[
										[
											'window_hours',
											__(
												'Analysis window (hours)',
												'latency-pilot'
											),
										],
										[
											'resolve_after_hours',
											__(
												'Auto-resolve after not detected for (hours)',
												'latency-pilot'
											),
										],
										[
											'min_samples',
											__(
												'Minimum samples per finding',
												'latency-pilot'
											),
										],
									] as [ string, string ][]
								 ).map( ( [ k, label ] ) => (
									<TextControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										key={ k }
										type="number"
										label={ label }
										value={ String( draft[ k ] ?? '' ) }
										onChange={ ( v ) =>
											update( k, Number( v ) )
										}
									/>
								) ) }
							</div>
							<details className="latency-pilot-rules">
								<summary>
									{ __(
										'Rules and thresholds',
										'latency-pilot'
									) }
								</summary>
								{ d.rules.map( ( r ) => (
									<fieldset
										key={ r.id }
										className="latency-pilot-fieldset"
									>
										<legend>
											<CheckboxControl
												__nextHasNoMarginBottom
												label={ `${ r.label } (${ r.id })` }
												checked={
													! disabled.includes( r.id )
												}
												onChange={ ( on ) =>
													update(
														'disabled_rules',
														on
															? disabled.filter(
																	( x ) =>
																		x !==
																		r.id
															  )
															: [
																	...disabled,
																	r.id,
															  ]
													)
												}
											/>
										</legend>
										{ r.requires === 'savequeries' && (
											<p className="latency-pilot-muted">
												{ __(
													'Needs SAVEQUERIES data.',
													'latency-pilot'
												) }
											</p>
										) }
										<div className="latency-pilot-form-grid">
											{ r.params.map( ( p ) => (
												<TextControl
													__nextHasNoMarginBottom
													__next40pxDefaultSize
													key={ p.key }
													type="number"
													label={ p.label }
													help={ sprintf(
														/* translators: 1: default, 2: min, 3: max */
														__(
															'Default %1$s (allowed %2$s–%3$s)',
															'latency-pilot'
														),
														String( p.default ),
														String( p.min ),
														String( p.max )
													) }
													value={ String(
														thresholds[ p.key ] ??
															p.value
													) }
													onChange={ ( v ) =>
														update( 'thresholds', {
															...thresholds,
															[ p.key ]:
																Number( v ),
														} )
													}
												/>
											) ) }
										</div>
									</fieldset>
								) ) }
							</details>
							<Button variant="primary" onClick={ save }>
								{ __(
									'Save insights settings',
									'latency-pilot'
								) }
							</Button>
						</>
					) : (
						<span />
					)
				}
			</Loading>
		</Section>
	);
}
