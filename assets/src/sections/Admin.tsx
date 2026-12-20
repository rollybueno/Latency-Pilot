import {
	Button,
	Notice,
	SelectControl,
	TextControl,
	ToggleControl,
	CheckboxControl,
	TextareaControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	boot,
	errorMessage,
	get,
	post,
	type Deployment,
	type Paged,
	type TraceSummary,
} from '../api/client';
import { Badge, Loading, Section, useAsync } from '../components/common';
import { DataTable } from '../components/DataTable';
import { formatBytes, formatTime } from '../utils/format';
import { navigate } from '../utils/route';
import { TYPE_LABELS } from './options';
import { traceColumns } from './Transactions';
import { InsightsSettings } from './Insights';

/* ---------------- Traces ---------------- */

export function Traces( {
	range,
	params,
}: {
	range: string;
	params: Record< string, string >;
} ): JSX.Element {
	const reason = params.reason ?? '';
	const orderby = params.orderby ?? 'started';
	const page = Number( params.page ?? 1 );
	const state = useAsync< Paged< TraceSummary > >(
		() => get( '/traces', { range, reason, orderby, page, per_page: 25 } ),
		[ range, reason, orderby, page ]
	);
	return (
		<>
			<div className="latency-pilot-filters">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Kept because', 'latency-pilot' ) }
					value={ reason as 'error' }
					options={ [
						{
							value: '',
							label: __( 'Any reason', 'latency-pilot' ),
						},
						{
							value: 'error',
							label: __( 'Error', 'latency-pilot' ),
						},
						{ value: 'slow', label: __( 'Slow', 'latency-pilot' ) },
						{
							value: 'sampled',
							label: __( 'Random sample', 'latency-pilot' ),
						},
						{
							value: 'forced',
							label: __( 'Forced via API', 'latency-pilot' ),
						},
					] }
					onChange={ ( v ) =>
						navigate( 'traces', { ...params, reason: v, page: 1 } )
					}
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Order', 'latency-pilot' ) }
					value={ orderby as 'started' }
					options={ [
						{
							value: 'started',
							label: __( 'Most recent', 'latency-pilot' ),
						},
						{
							value: 'duration',
							label: __( 'Slowest', 'latency-pilot' ),
						},
					] }
					onChange={ ( v ) =>
						navigate( 'traces', { ...params, orderby: v, page: 1 } )
					}
				/>
			</div>
			<Section
				title={ __( 'Retained traces', 'latency-pilot' ) }
				description={ __(
					'Detailed traces are kept selectively (slow, failed, or a small random sample). They are not a representative sample; use Overview and Transactions for statistics.',
					'latency-pilot'
				) }
			>
				<Loading state={ state }>
					{ ( d ) => (
						<DataTable
							caption={ __( 'Traces', 'latency-pilot' ) }
							rows={ d.items }
							rowKey={ ( r ) => r.trace_id }
							columns={ [
								...traceColumns(),
								{
									key: 'type',
									label: __( 'Type', 'latency-pilot' ),
									render: ( r ) =>
										TYPE_LABELS[ r.type ] ?? r.type,
								},
							] }
							page={ page }
							total={ d.total }
							onPage={ ( pg ) =>
								navigate( 'traces', { ...params, page: pg } )
							}
						/>
					) }
				</Loading>
			</Section>
		</>
	);
}

/* ---------------- Deployments ---------------- */

/**
 * Version change with an explicit outcome for failed updates.
 */
export function DeploymentVersion( { d }: { d: Deployment } ): JSX.Element {
	const versions = d.version_from
		? `${ d.version_from } → ${ d.version_to || '?' }`
		: d.version_to || '—';
	if ( d.status !== 'failed' ) {
		return <>{ versions }</>;
	}
	return (
		<>
			{ versions }{ ' ' }
			<Badge tone="critical">{ __( 'Failed', 'latency-pilot' ) }</Badge>
			{ d.error && (
				<div className="latency-pilot-muted">
					{ d.error }
					{ d.error_code && (
						<span className="latency-pilot-mono">
							{ ' ' }
							({ d.error_code })
						</span>
					) }
				</div>
			) }
		</>
	);
}

export function Deployments( { range }: { range: string } ): JSX.Element {
	const state = useAsync< { items: Deployment[] } >(
		() => get( '/deployments', { range } ),
		[ range ]
	);
	const [ label, setLabel ] = useState( '' );
	const [ version, setVersion ] = useState( '' );
	const [ commit, setCommit ] = useState( '' );
	const [ msg, setMsg ] = useState< {
		status: 'success' | 'error';
		text: string;
	} | null >( null );

	const submit = async ( e: React.FormEvent ) => {
		e.preventDefault();
		try {
			await post( '/deployments', {
				label,
				version,
				commit_hash: commit,
			} );
			setMsg( {
				status: 'success',
				text: __( 'Deployment recorded.', 'latency-pilot' ),
			} );
			setLabel( '' );
			setVersion( '' );
			setCommit( '' );
			state.reload();
		} catch ( err ) {
			setMsg( { status: 'error', text: errorMessage( err ) } );
		}
	};

	return (
		<>
			<Section
				title={ __( 'Deployment markers', 'latency-pilot' ) }
				description={ __(
					'Recorded automatically for plugin, theme and core installs/updates; add others manually, with `wp latency-pilot deploy`, or from a pipeline via the REST API. Markers appear on charts. Before/after comparisons show correlation only.',
					'latency-pilot'
				) }
			>
				<Loading state={ state }>
					{ ( d ) => (
						<DataTable
							caption={ __( 'Deployments', 'latency-pilot' ) }
							rows={ d.items }
							rowKey={ ( r ) => String( r.id ) }
							empty={ __(
								'No deployments in this range.',
								'latency-pilot'
							) }
							columns={ [
								{
									key: 't',
									label: __( 'When', 'latency-pilot' ),
									render: ( r ) => formatTime( r.created_ms ),
								},
								{
									key: 'l',
									label: __( 'What', 'latency-pilot' ),
									render: ( r ) => r.label,
								},
								{
									key: 's',
									label: __( 'Source', 'latency-pilot' ),
									render: ( r ) => (
										<Badge>
											{ r.source.replace( '_', ' ' ) }
										</Badge>
									),
								},
								{
									key: 'v',
									label: __( 'Version', 'latency-pilot' ),
									render: ( r ) => (
										<DeploymentVersion d={ r } />
									),
								},
								{
									key: 'c',
									label: __( 'Commit', 'latency-pilot' ),
									render: ( r ) => (
										<span className="latency-pilot-mono">
											{ r.commit_hash
												? r.commit_hash.slice( 0, 10 )
												: '—' }
										</span>
									),
								},
							] }
						/>
					) }
				</Loading>
			</Section>
			{ boot.canManage && (
				<Section title={ __( 'Record a deployment', 'latency-pilot' ) }>
					{ msg && (
						<Notice
							status={ msg.status }
							onRemove={ () => setMsg( null ) }
						>
							{ msg.text }
						</Notice>
					) }
					<form
						className="latency-pilot-form-row"
						onSubmit={ submit }
					>
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Label', 'latency-pilot' ) }
							value={ label }
							onChange={ setLabel }
							required
						/>
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Version', 'latency-pilot' ) }
							value={ version }
							onChange={ setVersion }
						/>
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Commit hash', 'latency-pilot' ) }
							value={ commit }
							onChange={ setCommit }
							pattern="[0-9a-fA-F]{0,64}"
						/>
						<Button
							variant="primary"
							type="submit"
							disabled={ ! label.trim() }
						>
							{ __( 'Record', 'latency-pilot' ) }
						</Button>
					</form>
				</Section>
			) }
		</>
	);
}

/* ---------------- Settings ---------------- */

type SettingsMap = Record< string, unknown >;

const NUMBER_FIELDS: {
	key: string;
	label: string;
	help: string;
	step?: number;
}[] = [
	{
		key: 'sample_rate',
		label: __( 'Representative sample rate (0.001–1)', 'latency-pilot' ),
		help: __(
			'Fraction of requests summarized for statistics. Lower on high-traffic sites.',
			'latency-pilot'
		),
		step: 0.001,
	},
	{
		key: 'trace_sample_rate',
		label: __( 'Random trace rate (0–1)', 'latency-pilot' ),
		help: __(
			'Fraction of sampled requests that keep a full trace even when fast and successful.',
			'latency-pilot'
		),
		step: 0.001,
	},
	{
		key: 'slow_threshold_ms',
		label: __( 'Slow request threshold (ms)', 'latency-pilot' ),
		help: __(
			'Slower requests always keep a trace (subject to the rate limit).',
			'latency-pilot'
		),
	},
	{
		key: 'slow_http_ms',
		label: __( 'Slow external call threshold (ms)', 'latency-pilot' ),
		help: '',
	},
	{
		key: 'max_traces_per_minute',
		label: __( 'Max traces per minute', 'latency-pilot' ),
		help: __( 'Site-wide rate limit for stored traces.', 'latency-pilot' ),
	},
	{
		key: 'max_spans',
		label: __( 'Max spans per request', 'latency-pilot' ),
		help: '',
	},
	{
		key: 'max_http_calls',
		label: __( 'Max HTTP calls recorded per request', 'latency-pilot' ),
		help: '',
	},
	{
		key: 'max_stack_depth',
		label: __( 'Max stack trace depth', 'latency-pilot' ),
		help: '',
	},
	{
		key: 'max_payload_bytes',
		label: __( 'Max trace payload (bytes)', 'latency-pilot' ),
		help: '',
	},
	{
		key: 'raw_retention_days',
		label: __( 'Raw data retention (days)', 'latency-pilot' ),
		help: '',
	},
	{
		key: 'trace_retention_days',
		label: __( 'Trace retention (days)', 'latency-pilot' ),
		help: '',
	},
	{
		key: 'minute_retention_days',
		label: __( 'Minute rollup retention (days)', 'latency-pilot' ),
		help: '',
	},
	{
		key: 'hour_retention_days',
		label: __( 'Hour rollup retention (days)', 'latency-pilot' ),
		help: '',
	},
	{
		key: 'storage_quota_mb',
		label: __( 'Storage quota (MB)', 'latency-pilot' ),
		help: __(
			'Traces pause at 90%, collection pauses at 100% and resumes below 80%.',
			'latency-pilot'
		),
	},
	{
		key: 'max_names_per_type',
		label: __( 'Max transaction names per type', 'latency-pilot' ),
		help: __( 'Extra names are grouped as (other).', 'latency-pilot' ),
	},
	{
		key: 'breaker_threshold',
		label: __(
			'Circuit breaker: failures before pausing',
			'latency-pilot'
		),
		help: '',
	},
	{
		key: 'breaker_cooldown',
		label: __( 'Circuit breaker: pause (seconds)', 'latency-pilot' ),
		help: '',
	},
];

export function Settings(): JSX.Element {
	return (
		<>
			<CoreSettings />
			{ boot.canManage && <InsightsSettings /> }
		</>
	);
}

function CoreSettings(): JSX.Element {
	const state = useAsync< {
		settings: SettingsMap;
		kill_switch: boolean;
		kill_switch_const: string;
	} >( () => get( '/settings' ), [] );
	const [ draft, setDraft ] = useState< SettingsMap | null >( null );
	const [ msg, setMsg ] = useState< {
		status: 'success' | 'error';
		text: string;
	} | null >( null );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		if ( state.data ) {
			setDraft( state.data.settings );
		}
	}, [ state.data ] );

	if ( ! boot.canManage ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ __(
					'You do not have permission to manage settings.',
					'latency-pilot'
				) }
			</Notice>
		);
	}

	const set = ( k: string, v: unknown ) =>
		setDraft( ( d ) => ( { ...( d ?? {} ), [ k ]: v } ) );
	const save = async ( e: React.FormEvent ) => {
		e.preventDefault();
		setSaving( true );
		try {
			const res = await post< { settings: SettingsMap } >( '/settings', {
				settings: draft,
			} );
			setDraft( res.settings );
			setMsg( {
				status: 'success',
				text: __(
					'Settings saved. Values outside allowed ranges were clamped.',
					'latency-pilot'
				),
			} );
		} catch ( err ) {
			setMsg( { status: 'error', text: errorMessage( err ) } );
		}
		setSaving( false );
	};

	return (
		<Loading state={ state }>
			{ ( d ) =>
				draft ? (
					<form onSubmit={ save }>
						{ d.kill_switch && (
							<Notice status="warning" isDismissible={ false }>
								{ __(
									'The kill switch constant is set in wp-config.php; Latency Pilot is fully disabled regardless of these settings.',
									'latency-pilot'
								) }
							</Notice>
						) }
						{ msg && (
							<Notice
								status={ msg.status }
								onRemove={ () => setMsg( null ) }
							>
								{ msg.text }
							</Notice>
						) }
						<Section title={ __( 'Collection', 'latency-pilot' ) }>
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Monitoring enabled',
									'latency-pilot'
								) }
								checked={ !! draft.enabled }
								onChange={ ( v ) => set( 'enabled', v ) }
							/>
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Capture sanitized stack traces for external calls',
									'latency-pilot'
								) }
								checked={ !! draft.capture_stack_traces }
								onChange={ ( v ) =>
									set( 'capture_stack_traces', v )
								}
							/>
							<fieldset className="latency-pilot-fieldset">
								<legend>
									{ __(
										'Monitored request types',
										'latency-pilot'
									) }
								</legend>
								<div className="latency-pilot-checks">
									{ Object.entries( TYPE_LABELS ).map(
										( [ k, l ] ) => {
											const types =
												( draft.monitored_types as string[] ) ??
												[];
											return (
												<CheckboxControl
													__nextHasNoMarginBottom
													key={ k }
													label={ l }
													checked={ types.includes(
														k
													) }
													onChange={ ( on ) =>
														set(
															'monitored_types',
															on
																? [
																		...types,
																		k,
																  ]
																: types.filter(
																		( x ) =>
																			x !==
																			k
																  )
														)
													}
												/>
											);
										}
									) }
								</div>
							</fieldset>
							<TextareaControl
								__nextHasNoMarginBottom
								label={ __(
									'Excluded URL path prefixes (one per line)',
									'latency-pilot'
								) }
								help={ __(
									'e.g. /healthz — must start with /.',
									'latency-pilot'
								) }
								value={ (
									( draft.excluded_paths as string[] ) ?? []
								).join( '\n' ) }
								onChange={ ( v ) =>
									set(
										'excluded_paths',
										v
											.split( '\n' )
											.map( ( s ) => s.trim() )
											.filter( Boolean )
									)
								}
							/>
						</Section>
						<Section
							title={ __(
								'Sampling, limits and retention',
								'latency-pilot'
							) }
						>
							<div className="latency-pilot-form-grid">
								{ NUMBER_FIELDS.map( ( f ) => (
									<TextControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										key={ f.key }
										type="number"
										step={ f.step ?? 1 }
										label={ f.label }
										help={ f.help }
										value={ String( draft[ f.key ] ?? '' ) }
										onChange={ ( v ) =>
											set(
												f.key,
												v === '' ? '' : Number( v )
											)
										}
									/>
								) ) }
							</div>
						</Section>
						<Section title={ __( 'Data', 'latency-pilot' ) }>
							{ boot.multisite && (
								<ToggleControl
									__nextHasNoMarginBottom
									label={ __(
										'Allow site administrators to view their own site’s data',
										'latency-pilot'
									) }
									checked={ !! draft.allow_site_dashboards }
									onChange={ ( v ) =>
										set( 'allow_site_dashboards', v )
									}
								/>
							) }
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'Delete all Latency Pilot data when the plugin is uninstalled',
									'latency-pilot'
								) }
								checked={ !! draft.delete_data_on_uninstall }
								onChange={ ( v ) =>
									set( 'delete_data_on_uninstall', v )
								}
							/>
							<p className="latency-pilot-muted">
								{ __(
									'Emergency kill switch: add',
									'latency-pilot'
								) }{ ' ' }
								<code>{ `define( '${ d.kill_switch_const }', true );` }</code>{ ' ' }
								{ __( 'to wp-config.php.', 'latency-pilot' ) }
							</p>
						</Section>
						<Button
							variant="primary"
							type="submit"
							isBusy={ saving }
							disabled={ saving }
						>
							{ __( 'Save settings', 'latency-pilot' ) }
						</Button>
					</form>
				) : (
					<span />
				)
			}
		</Loading>
	);
}

/* ---------------- Diagnostics ---------------- */

interface Diag {
	plugin: Record< string, unknown >;
	runtime: Record< string, unknown >;
	dropins: Record< string, string >;
	extensions: { id: string; label: string; loaded: boolean; note: string }[];
	coverage: { signal: string; status: string; note: string }[];
	health: {
		breaker_open: boolean;
		breaker_last_error: string;
		storage_status: string;
		storage_bytes: number;
		storage_quota: number;
		last_aggregate_ms: number;
		last_retention_ms: number;
		next_cron: number | null;
		watermarks: { txn: number; http: number };
	};
	tables: Record< string, { rows: number; bytes: number } >;
}

const COVERAGE_TONE: Record<
	string,
	[ 'good' | 'warning' | 'neutral' | 'info', string ]
> = {
	native: [ 'good', __( 'Covered', 'latency-pilot' ) ],
	conditional_on: [ 'info', __( 'Covered (conditional)', 'latency-pilot' ) ],
	conditional_off: [ 'warning', __( 'Not measured', 'latency-pilot' ) ],
	not_covered: [ 'neutral', __( 'Not covered', 'latency-pilot' ) ],
};

function yesNo( v: boolean ): string {
	return v ? __( 'yes', 'latency-pilot' ) : __( 'no', 'latency-pilot' );
}

export function Diagnostics(): JSX.Element {
	const state = useAsync< Diag >( () => get( '/diagnostics' ), [] );
	const [ running, setRunning ] = useState( false );
	const [ result, setResult ] = useState< string | null >( null );
	if ( ! boot.canManage ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ __(
					'You do not have permission to view diagnostics.',
					'latency-pilot'
				) }
			</Notice>
		);
	}
	const aggregate = async () => {
		setRunning( true );
		try {
			const r = await post< {
				transactions: number;
				http_calls: number;
				skipped: boolean;
			} >( '/maintenance/aggregate', {} );
			setResult(
				r.skipped
					? __( 'Another run is in progress.', 'latency-pilot' )
					: `${ r.transactions } transactions, ${ r.http_calls } HTTP calls aggregated.`
			);
			state.reload();
		} catch ( e ) {
			setResult( errorMessage( e ) );
		}
		setRunning( false );
	};
	const kv = ( obj: Record< string, unknown > ) => (
		<dl className="latency-pilot-dl">
			{ Object.entries( obj ).map( ( [ k, v ] ) => (
				<div key={ k } className="latency-pilot-dl__row">
					<dt>{ k.replace( /_/g, ' ' ) }</dt>
					<dd>
						{ typeof v === 'boolean' ? yesNo( v ) : String( v ) }
					</dd>
				</div>
			) ) }
		</dl>
	);
	return (
		<Loading state={ state }>
			{ ( d ) => {
				const h = d.health;
				return (
					<>
						<Section
							title={ __( 'Health', 'latency-pilot' ) }
							actions={
								<Button
									variant="secondary"
									isBusy={ running }
									onClick={ aggregate }
								>
									{ __( 'Aggregate now', 'latency-pilot' ) }
								</Button>
							}
						>
							{ result && (
								<Notice
									status="info"
									onRemove={ () => setResult( null ) }
								>
									{ result }
								</Notice>
							) }
							<ul className="latency-pilot-health">
								<li>
									{ h.breaker_open ? (
										<Badge tone="critical">
											{ __(
												'Circuit breaker open',
												'latency-pilot'
											) }
										</Badge>
									) : (
										<Badge tone="good">
											{ __(
												'Writes healthy',
												'latency-pilot'
											) }
										</Badge>
									) }{ ' ' }
									{ h.breaker_last_error && (
										<span className="latency-pilot-muted">
											{ h.breaker_last_error }
										</span>
									) }
								</li>
								<li>
									<Badge
										tone={
											h.storage_status === 'ok'
												? 'good'
												: 'warning'
										}
									>
										{ __( 'Storage', 'latency-pilot' ) }:{ ' ' }
										{ h.storage_status }
									</Badge>{ ' ' }
									{ formatBytes( h.storage_bytes ) } /{ ' ' }
									{ formatBytes( h.storage_quota ) }
								</li>
								<li>
									{ __(
										'Last aggregation',
										'latency-pilot'
									) }
									:{ ' ' }
									{ h.last_aggregate_ms
										? formatTime( h.last_aggregate_ms )
										: __( 'never', 'latency-pilot' ) }
								</li>
								<li>
									{ __(
										'Last retention run',
										'latency-pilot'
									) }
									:{ ' ' }
									{ h.last_retention_ms
										? formatTime( h.last_retention_ms )
										: __( 'never', 'latency-pilot' ) }
								</li>
								<li>
									{ __(
										'Next scheduled aggregation',
										'latency-pilot'
									) }
									:{ ' ' }
									{ h.next_cron
										? formatTime( h.next_cron * 1000 )
										: __(
												'not scheduled',
												'latency-pilot'
										  ) }
								</li>
							</ul>
							{ !! d.runtime.disable_wp_cron && (
								<Notice status="info" isDismissible={ false }>
									{ __(
										'DISABLE_WP_CRON is set. Schedule `wp latency-pilot aggregate` and `wp latency-pilot prune` (or wp-cron.php) from system cron.',
										'latency-pilot'
									) }
								</Notice>
							) }
						</Section>
						<Section
							title={ __(
								'Monitoring coverage',
								'latency-pilot'
							) }
						>
							<DataTable
								caption={ __( 'Coverage', 'latency-pilot' ) }
								rows={ d.coverage }
								rowKey={ ( r ) => r.signal }
								columns={ [
									{
										key: 's',
										label: __( 'Signal', 'latency-pilot' ),
										render: ( r ) => r.signal,
									},
									{
										key: 'st',
										label: __( 'Status', 'latency-pilot' ),
										render: ( r ) => {
											const [ tone, label ] =
												COVERAGE_TONE[ r.status ] ?? [
													'neutral',
													r.status,
												];
											return (
												<Badge tone={ tone }>
													{ label }
												</Badge>
											);
										},
									},
									{
										key: 'n',
										label: __( 'Notes', 'latency-pilot' ),
										render: ( r ) => r.note,
									},
								] }
							/>
						</Section>
						<div className="latency-pilot-grid-2">
							<Section title={ __( 'Plugin', 'latency-pilot' ) }>
								{ kv( d.plugin ) }
							</Section>
							<Section title={ __( 'Runtime', 'latency-pilot' ) }>
								{ kv( d.runtime ) }
							</Section>
							<Section
								title={ __( 'Drop-ins', 'latency-pilot' ) }
								description={ __(
									'Detected only. Latency Pilot never installs or overwrites drop-ins automatically.',
									'latency-pilot'
								) }
							>
								{ Object.keys( d.dropins ).length ? (
									kv( d.dropins )
								) : (
									<p>{ __( 'None.', 'latency-pilot' ) }</p>
								) }
							</Section>
							<Section
								title={ __(
									'PHP extensions',
									'latency-pilot'
								) }
								description={ __(
									'Detected for future optional profiling providers. None is required.',
									'latency-pilot'
								) }
							>
								<ul>
									{ d.extensions.map( ( e ) => (
										<li key={ e.id }>
											{ e.loaded ? (
												<Badge tone="info">
													{ __(
														'loaded',
														'latency-pilot'
													) }
												</Badge>
											) : (
												<Badge>
													{ __(
														'not loaded',
														'latency-pilot'
													) }
												</Badge>
											) }{ ' ' }
											{ e.label }{ ' ' }
											{ e.note && (
												<span className="latency-pilot-muted">
													— { e.note }
												</span>
											) }
										</li>
									) ) }
								</ul>
							</Section>
						</div>
						<Section
							title={ __( 'Tables', 'latency-pilot' ) }
							description={ __(
								'Row counts are InnoDB estimates.',
								'latency-pilot'
							) }
						>
							<DataTable
								caption={ __( 'Tables', 'latency-pilot' ) }
								rows={ Object.entries( d.tables ) }
								rowKey={ ( r ) => r[ 0 ] }
								columns={ [
									{
										key: 'n',
										label: __( 'Table', 'latency-pilot' ),
										render: ( r ) => (
											<span className="latency-pilot-mono">
												{ r[ 0 ] }
											</span>
										),
									},
									{
										key: 'r',
										label: __(
											'Rows (est.)',
											'latency-pilot'
										),
										numeric: true,
										render: ( r ) =>
											r[ 1 ].rows.toLocaleString(),
									},
									{
										key: 'b',
										label: __( 'Size', 'latency-pilot' ),
										numeric: true,
										render: ( r ) =>
											formatBytes( r[ 1 ].bytes ),
									},
								] }
							/>
						</Section>
					</>
				);
			} }
		</Loading>
	);
}
