import { useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import type { SpanData } from '../api/client';
import { formatMs, selfTime } from '../utils/format';

interface Row {
	span: SpanData;
	depth: number;
	self: number;
	childCount: number;
}

/**
 * Chronological span waterfall. Self time (duration not covered by child
 * spans) is shown explicitly as uninstrumented time rather than distributed.
 */
export function Waterfall( { spans }: { spans: SpanData[] } ): JSX.Element {
	const [ selected, setSelected ] = useState< number | null >( null );

	const rows = useMemo( () => {
		const children = new Map< number, SpanData[] >();
		spans.forEach( ( s ) => {
			const list = children.get( s.parent_id ) ?? [];
			list.push( s );
			children.set( s.parent_id, list );
		} );
		const out: Row[] = [];
		const walk = ( parent: number, depth: number ) => {
			( children.get( parent ) ?? [] )
				.sort( ( a, b ) => a.start_us - b.start_us || a.id - b.id )
				.forEach( ( s ) => {
					const kids = children.get( s.id ) ?? [];
					out.push( {
						span: s,
						depth,
						self: selfTime( s, kids ),
						childCount: kids.length,
					} );
					walk( s.id, depth + 1 );
				} );
		};
		walk( 0, 0 );
		return out;
	}, [ spans ] );

	const root = rows[ 0 ]?.span;
	const total = Math.max( 1, root ? root.duration_us : 1 );
	const sel = rows.find( ( r ) => r.span.id === selected );

	return (
		<div className="latency-pilot-waterfall">
			<div className="latency-pilot-waterfall__legend latency-pilot-muted">
				{ __(
					'Bars are positioned on the request timeline. Hatched area = time inside a span not covered by its child spans (uninstrumented / self time). Phase spans measure time between WordPress hooks, not individual functions.',
					'latency-pilot'
				) }
			</div>
			<ol
				className="latency-pilot-waterfall__rows"
				aria-label={ __( 'Spans', 'latency-pilot' ) }
			>
				{ rows.map( ( r ) => {
					const s = r.span;
					const left = ( s.start_us / total ) * 100;
					const w = Math.max( 0.2, ( s.duration_us / total ) * 100 );
					const flags: string[] = [];
					if ( s.meta.auto_closed ) {
						flags.push(
							__( 'closed at shutdown', 'latency-pilot' )
						);
					}
					if ( s.meta.terminated_early ) {
						flags.push(
							__(
								'request exited inside handler',
								'latency-pilot'
							)
						);
					}
					if ( s.meta.short_circuited ) {
						flags.push( __( 'short-circuited', 'latency-pilot' ) );
					}
					if ( s.meta.error_class ) {
						flags.push( String( s.meta.error_class ) );
					}
					return (
						<li key={ s.id }>
							<button
								type="button"
								className={ `latency-pilot-wf-row latency-pilot-wf--${
									s.kind
								}${ selected === s.id ? ' is-selected' : '' }` }
								onClick={ () =>
									setSelected(
										selected === s.id ? null : s.id
									)
								}
								aria-expanded={ selected === s.id }
							>
								<span
									className="latency-pilot-wf-name"
									style={ { paddingLeft: r.depth * 14 } }
									title={ s.name }
								>
									<span className="latency-pilot-wf-kind">
										{ s.kind }
									</span>{ ' ' }
									{ s.name }
								</span>
								<span className="latency-pilot-wf-track">
									<span
										className="latency-pilot-wf-bar"
										style={ {
											left: `${ left }%`,
											width: `${ w }%`,
										} }
									>
										{ r.childCount > 0 && r.self > 0 && (
											<span
												className="latency-pilot-wf-self"
												style={ {
													width: `${
														( r.self /
															Math.max(
																1,
																s.duration_us
															) ) *
														100
													}%`,
												} }
											/>
										) }
									</span>
								</span>
								<span className="latency-pilot-wf-dur">
									{ formatMs( s.duration_us / 1000 ) }
									{ flags.length > 0 && (
										<span className="latency-pilot-wf-flag">
											{ ' ' }
											· { flags.join( ', ' ) }
										</span>
									) }
								</span>
							</button>
						</li>
					);
				} ) }
			</ol>
			{ sel && <SpanDetail row={ sel } /> }
		</div>
	);
}

function SpanDetail( { row }: { row: Row } ): JSX.Element {
	const s = row.span;
	const { stack, callbacks, ...rest } = s.meta as {
		stack?: {
			file: string;
			line: number;
			call: string;
			component: string;
		}[];
		callbacks?: { callback: string; component: string; priority: number }[];
		[ k: string ]: unknown;
	};
	return (
		<div className="latency-pilot-span-detail" aria-live="polite">
			<h3>{ s.name }</h3>
			<dl className="latency-pilot-dl">
				<dt>{ __( 'Kind', 'latency-pilot' ) }</dt>
				<dd>{ s.kind }</dd>
				<dt>{ __( 'Start', 'latency-pilot' ) }</dt>
				<dd>{ formatMs( s.start_us / 1000 ) }</dd>
				<dt>{ __( 'Duration', 'latency-pilot' ) }</dt>
				<dd>{ formatMs( s.duration_us / 1000 ) }</dd>
				{ row.childCount > 0 && (
					<>
						<dt>
							{ __( 'Uninstrumented (self)', 'latency-pilot' ) }
						</dt>
						<dd>{ formatMs( row.self / 1000 ) }</dd>
					</>
				) }
				<dt>{ __( 'Component', 'latency-pilot' ) }</dt>
				<dd>{ s.component || '—' }</dd>
				{ Object.entries( rest ).map( ( [ k, v ] ) => (
					<Fragmentish key={ k } k={ k } v={ v } />
				) ) }
			</dl>
			{ callbacks && callbacks.length > 0 && (
				<>
					<h4>
						{ s.meta.hook_completed
							? __( 'Callbacks (all returned)', 'latency-pilot' )
							: __(
									'Registered callbacks (execution not individually confirmed)',
									'latency-pilot'
							  ) }
					</h4>
					<ul className="latency-pilot-mono">
						{ callbacks.map( ( c, i ) => (
							<li key={ i }>
								{ c.callback }{ ' ' }
								<span className="latency-pilot-muted">
									({ c.component },{ ' ' }
									{ __( 'priority', 'latency-pilot' ) }{ ' ' }
									{ c.priority })
								</span>
							</li>
						) ) }
					</ul>
				</>
			) }
			{ stack && stack.length > 0 && (
				<>
					<h4>
						{ __(
							'Stack trace (arguments never captured)',
							'latency-pilot'
						) }
					</h4>
					<ol className="latency-pilot-stack latency-pilot-mono">
						{ stack.map( ( f, i ) => (
							<li
								key={ i }
								className={
									f.component === 'core'
										? 'is-core'
										: undefined
								}
							>
								<span>{ f.call }</span>{ ' ' }
								<span className="latency-pilot-muted">
									{ f.file }:{ f.line } · { f.component }
								</span>
							</li>
						) ) }
					</ol>
				</>
			) }
		</div>
	);
}

function Fragmentish( { k, v }: { k: string; v: unknown } ): JSX.Element {
	return (
		<>
			<dt>{ k.replace( /_/g, ' ' ) }</dt>
			<dd className="latency-pilot-mono">
				{ typeof v === 'object' ? JSON.stringify( v ) : String( v ) }
			</dd>
		</>
	);
}
