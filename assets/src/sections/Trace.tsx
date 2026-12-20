import { __ } from '@wordpress/i18n';
import { get, type Trace as TraceData } from '../api/client';
import { Badge, Loading, Section, useAsync } from '../components/common';
import { DataTable } from '../components/DataTable';
import { Waterfall } from '../components/Waterfall';
import { formatBytes, formatMs, formatTime } from '../utils/format';
import { href } from '../utils/route';
import { TYPE_LABELS } from './options';

export function Trace( { id }: { id: string } ): JSX.Element {
	const state = useAsync< TraceData >(
		() => get( `/traces/${ id }` ),
		[ id ]
	);
	return (
		<Loading state={ state }>
			{ ( d ) => {
				const t = d.transaction;
				const meta = t.meta as Record< string, unknown >;
				const fatal = meta.fatal as
					| {
							message: string;
							file: string;
							line: number;
							component: string;
					  }
					| undefined;
				return (
					<>
						<p>
							<a
								href={ href( 'transactions', {
									type: t.type,
									name: t.name,
								} ) }
							>
								← { t.name }
							</a>
						</p>
						<h2 className="latency-pilot-title">
							{ __( 'Trace', 'latency-pilot' ) }{ ' ' }
							<span className="latency-pilot-mono latency-pilot-muted">
								{ t.trace_id }
							</span>
						</h2>
						<dl className="latency-pilot-facts">
							<div>
								<dt>{ __( 'Started', 'latency-pilot' ) }</dt>
								<dd>{ formatTime( t.started_ms ) }</dd>
							</div>
							<div>
								<dt>{ __( 'Type', 'latency-pilot' ) }</dt>
								<dd>{ TYPE_LABELS[ t.type ] ?? t.type }</dd>
							</div>
							<div>
								<dt>{ __( 'Duration', 'latency-pilot' ) }</dt>
								<dd>{ formatMs( t.duration_ms ) }</dd>
							</div>
							<div>
								<dt>{ __( 'Status', 'latency-pilot' ) }</dt>
								<dd>
									{ t.is_error ? (
										<Badge tone="critical">{ `${ t.status } ${ t.error_class }` }</Badge>
									) : (
										t.status || '—'
									) }
								</dd>
							</div>
							<div>
								<dt>
									{ __( 'Peak memory', 'latency-pilot' ) }
								</dt>
								<dd>{ formatBytes( t.memory_peak ) }</dd>
							</div>
							<div>
								<dt>{ __( 'DB queries', 'latency-pilot' ) }</dt>
								<dd>
									{ t.db_queries }
									{ t.db_time_ms !== null &&
										` (${ formatMs( t.db_time_ms ) })` }
								</dd>
							</div>
							<div>
								<dt>
									{ __( 'External HTTP', 'latency-pilot' ) }
								</dt>
								<dd>
									{ t.http_count } /{ ' ' }
									{ formatMs( t.http_time_ms ) }
								</dd>
							</div>
							<div>
								<dt>
									{ __(
										'Handler component',
										'latency-pilot'
									) }
								</dt>
								<dd>{ t.component || '—' }</dd>
							</div>
							<div>
								<dt>{ __( 'Logged in', 'latency-pilot' ) }</dt>
								<dd>
									{ t.logged_in
										? __( 'Yes', 'latency-pilot' )
										: __( 'No', 'latency-pilot' ) }
								</dd>
							</div>
							<div>
								<dt>
									{ __( 'Kept because', 'latency-pilot' ) }
								</dt>
								<dd>
									{ t.trace_reason }
									{ ! t.in_sample &&
										` (${ __(
											'outside sample',
											'latency-pilot'
										) })` }
								</dd>
							</div>
						</dl>
						{ fatal && (
							<div
								className="latency-pilot-callout latency-pilot-callout--critical"
								role="alert"
							>
								<strong>
									{ __( 'Fatal error', 'latency-pilot' ) }:
								</strong>{ ' ' }
								{ fatal.message }{ ' ' }
								<span className="latency-pilot-mono">
									{ fatal.file }:{ fatal.line }
								</span>{ ' ' }
								({ fatal.component })
							</div>
						) }
						{ !! meta.dropped_spans && (
							<p className="latency-pilot-muted">
								{ __(
									'Spans dropped by the per-request limit:',
									'latency-pilot'
								) }{ ' ' }
								{ String( meta.dropped_spans ) }
							</p>
						) }
						<Section title={ __( 'Waterfall', 'latency-pilot' ) }>
							{ d.spans.length ? (
								<Waterfall spans={ d.spans } />
							) : (
								<p>
									{ __(
										'Spans for this trace have expired.',
										'latency-pilot'
									) }
								</p>
							) }
						</Section>
						<Section
							title={ __(
								'External HTTP calls',
								'latency-pilot'
							) }
						>
							<DataTable
								caption={ __(
									'External HTTP calls',
									'latency-pilot'
								) }
								rows={ d.http_calls }
								rowKey={ ( r ) =>
									`${ r.started_ms }${ r.endpoint }${ r.duration_ms }`
								}
								empty={ __( 'None.', 'latency-pilot' ) }
								columns={ [
									{
										key: 'ep',
										label: __( 'Request', 'latency-pilot' ),
										render: ( r ) => (
											<span className="latency-pilot-mono">
												{ r.method } { r.host }
												{ r.endpoint }
											</span>
										),
									},
									{
										key: 'st',
										label: __( 'Result', 'latency-pilot' ),
										render: ( r ) =>
											r.error_class &&
											r.error_class !== 'http_4xx' ? (
												<Badge tone="critical">
													{ r.status ||
														r.error_class }
												</Badge>
											) : (
												r.status ||
												( r.blocking
													? '—'
													: __(
															'non-blocking',
															'latency-pilot'
													  ) )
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
									{
										key: 'f',
										label: __( 'Flags', 'latency-pilot' ),
										render: ( r ) =>
											[
												r.short_circuited &&
													__(
														'short-circuited',
														'latency-pilot'
													),
												! r.blocking &&
													__(
														'non-blocking',
														'latency-pilot'
													),
											]
												.filter( Boolean )
												.join( ', ' ),
									},
									{
										key: 'c',
										label: __(
											'Initiated by',
											'latency-pilot'
										),
										render: ( r ) => (
											<>
												{ r.component }
												<div className="latency-pilot-muted latency-pilot-mono">
													{ r.caller }
												</div>
											</>
										),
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
