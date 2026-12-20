import { useEffect, useState, useCallback } from '@wordpress/element';
import { Notice, Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { errorMessage } from '../api/client';
import { delta, formatDelta } from '../utils/format';

export interface Async< T > {
	data: T | null;
	error: string | null;
	loading: boolean;
	reload: () => void;
}

/**
 * Fetch on dependency change; ignores stale responses.
 */
export function useAsync< T >(
	fn: () => Promise< T >,
	deps: unknown[]
): Async< T > {
	const [ state, setState ] = useState< {
		data: T | null;
		error: string | null;
		loading: boolean;
	} >( { data: null, error: null, loading: true } );
	const [ tick, setTick ] = useState( 0 );
	useEffect( () => {
		let alive = true;
		setState( ( s ) => ( { ...s, loading: true, error: null } ) );
		fn().then(
			( data ) =>
				alive && setState( { data, error: null, loading: false } ),
			( e ) =>
				alive &&
				setState( {
					data: null,
					error: errorMessage( e ),
					loading: false,
				} )
		);
		return () => {
			alive = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ ...deps, tick ] );
	const reload = useCallback( () => setTick( ( t ) => t + 1 ), [] );
	return { ...state, reload };
}

export function Loading< T >( {
	state,
	children,
}: {
	state: Async< T >;
	children: ( data: T ) => JSX.Element;
} ): JSX.Element {
	if ( state.error ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ state.error }
			</Notice>
		);
	}
	if ( ! state.data ) {
		return (
			<div className="latency-pilot-loading">
				<Spinner /> { __( 'Loading…', 'latency-pilot' ) }
			</div>
		);
	}
	return (
		<div className={ state.loading ? 'latency-pilot-stale' : undefined }>
			{ children( state.data ) }
		</div>
	);
}

function arrow( d: number ): string {
	if ( d > 0 ) {
		return '▲';
	}
	return d < 0 ? '▼' : '•';
}

/**
 * Headline number with comparison to the previous period.
 * "higherIsWorse" sets which direction is labelled as a regression.
 */
export function StatTile( {
	label,
	value,
	current,
	previous,
	higherIsWorse = true,
	hint,
}: {
	label: string;
	value: string;
	current?: number | null;
	previous?: number | null;
	higherIsWorse?: boolean;
	hint?: string;
} ): JSX.Element {
	const d = delta( current, previous );
	let tone = 'neutral';
	if ( d !== null && Math.abs( d ) >= 0.05 ) {
		tone = d > 0 === higherIsWorse ? 'worse' : 'better';
	}
	return (
		<div className="latency-pilot-tile">
			<div className="latency-pilot-tile__label">{ label }</div>
			<div className="latency-pilot-tile__value">{ value }</div>
			<div className="latency-pilot-tile__delta">
				{ d !== null ? (
					<span
						className={ `latency-pilot-delta latency-pilot-delta--${ tone }` }
					>
						<span aria-hidden="true">{ arrow( d ) }</span>{ ' ' }
						{ formatDelta( d ) }{ ' ' }
						<span className="latency-pilot-muted">
							{ __( 'vs previous period', 'latency-pilot' ) }
						</span>
					</span>
				) : (
					<span className="latency-pilot-muted">
						{ hint ?? __( 'No previous data', 'latency-pilot' ) }
					</span>
				) }
			</div>
		</div>
	);
}

export function Section( {
	title,
	actions,
	children,
	description,
}: {
	title: string;
	actions?: JSX.Element;
	children: React.ReactNode;
	description?: string;
} ): JSX.Element {
	return (
		<section className="latency-pilot-card">
			<header className="latency-pilot-card__head">
				<h2>{ title }</h2>
				{ actions }
			</header>
			{ description && (
				<p className="latency-pilot-muted latency-pilot-card__desc">
					{ description }
				</p>
			) }
			{ children }
		</section>
	);
}

export function Badge( {
	tone = 'neutral',
	children,
}: {
	tone?: 'neutral' | 'critical' | 'warning' | 'good' | 'info';
	children: React.ReactNode;
} ): JSX.Element {
	const icon = {
		critical: '✕',
		warning: '!',
		good: '✓',
		info: 'i',
		neutral: '',
	}[ tone ];
	return (
		<span
			className={ `latency-pilot-badge latency-pilot-badge--${ tone }` }
		>
			{ icon && <span aria-hidden="true">{ icon } </span> }
			{ children }
		</span>
	);
}
