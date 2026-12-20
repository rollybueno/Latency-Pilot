import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { axisTime, formatTime, niceScale } from '../utils/format';

export interface ChartSeries< P > {
	key: string;
	label: string;
	/** CSS custom property slot, e.g. "--latency-pilot-series-1". */
	slot: string;
	value: ( p: P ) => number | null;
}

export interface Marker {
	t: number; // seconds
	label: string;
}

interface Props< P extends { t: number } > {
	title: string;
	points: P[];
	series: ChartSeries< P >[];
	format: ( v: number | null ) => string;
	markers?: Marker[];
	height?: number;
	rangeSeconds: number;
	interval: number;
}

const PAD = { top: 12, right: 16, bottom: 28, left: 56 };

/**
 * Single-axis SVG line chart with a snapping crosshair, a tooltip listing
 * every series, deployment markers and a table view.
 */
export function LineChart< P extends { t: number } >( {
	title,
	points,
	series,
	format,
	markers = [],
	height = 200,
	rangeSeconds,
	interval,
}: Props< P > ): JSX.Element {
	const wrap = useRef< HTMLDivElement >( null );
	const [ width, setWidth ] = useState( 600 );
	const [ hover, setHover ] = useState< number | null >( null );
	const [ table, setTable ] = useState( false );

	useEffect( () => {
		if ( ! wrap.current ) {
			return;
		}
		const ro = new ResizeObserver( ( entries ) => {
			setWidth( Math.max( 280, entries[ 0 ].contentRect.width ) );
		} );
		ro.observe( wrap.current );
		return () => ro.disconnect();
	}, [] );

	const n = points.length;
	const innerW = width - PAD.left - PAD.right;
	const innerH = height - PAD.top - PAD.bottom;
	const t0 = n ? points[ 0 ].t : 0;
	const t1 = n ? points[ n - 1 ].t + interval : 1;
	const x = ( t: number ) =>
		PAD.left + ( ( t - t0 ) / Math.max( 1, t1 - t0 ) ) * innerW;

	let max = 0;
	points.forEach( ( p ) =>
		series.forEach( ( s ) => {
			const v = s.value( p );
			if ( v !== null && v > max ) {
				max = v;
			}
		} )
	);
	const ticks = niceScale( max );
	const yMax = ticks[ ticks.length - 1 ] || 1;
	const y = ( v: number ) => PAD.top + innerH - ( v / yMax ) * innerH;
	const mid = ( p: P ) => x( p.t + interval / 2 );

	const paths = series.map( ( s ) => {
		let d = '';
		let pen = false;
		points.forEach( ( p ) => {
			const v = s.value( p );
			if ( v === null ) {
				pen = false;
				return;
			}
			d += `${ pen ? 'L' : 'M' }${ mid( p ).toFixed( 1 ) },${ y(
				v
			).toFixed( 1 ) }`;
			pen = true;
		} );
		return d;
	} );

	const xTicks: number[] = [];
	if ( n > 1 ) {
		const step = Math.max(
			1,
			Math.round( n / Math.max( 2, innerW / 110 ) )
		);
		for ( let i = 0; i < n; i += step ) {
			xTicks.push( points[ i ].t );
		}
	}

	const onMove = ( e: React.PointerEvent< SVGSVGElement > ) => {
		const rect = e.currentTarget.getBoundingClientRect();
		const px = e.clientX - rect.left;
		const idx = Math.round(
			( ( ( px - PAD.left ) / innerW ) * ( t1 - t0 ) ) / interval - 0.5
		);
		setHover( Math.max( 0, Math.min( n - 1, idx ) ) );
	};
	const onKey = ( e: React.KeyboardEvent ) => {
		if ( e.key === 'ArrowRight' || e.key === 'ArrowLeft' ) {
			e.preventDefault();
			setHover( ( h ) => {
				const cur = h ?? ( e.key === 'ArrowRight' ? -1 : n );
				return Math.max(
					0,
					Math.min( n - 1, cur + ( e.key === 'ArrowRight' ? 1 : -1 ) )
				);
			} );
		} else if ( e.key === 'Escape' ) {
			setHover( null );
		}
	};

	const hp = hover !== null ? points[ hover ] : null;
	const tipLeft = hp ? mid( hp ) : 0;

	return (
		<div className="latency-pilot-chart" ref={ wrap }>
			<div className="latency-pilot-chart__head">
				<h3 className="latency-pilot-chart__title">{ title }</h3>
				{ series.length > 1 && (
					<ul className="latency-pilot-legend">
						{ series.map( ( s ) => (
							<li key={ s.key }>
								<span
									className="latency-pilot-legend__swatch"
									style={ { background: `var(${ s.slot })` } }
								/>
								{ s.label }
							</li>
						) ) }
					</ul>
				) }
				<Button
					variant="link"
					className="latency-pilot-chart__toggle"
					onClick={ () => setTable( ! table ) }
					aria-expanded={ table }
				>
					{ table
						? __( 'Show chart', 'latency-pilot' )
						: __( 'Show table', 'latency-pilot' ) }
				</Button>
			</div>
			{ table ? (
				<div className="latency-pilot-table-wrap latency-pilot-chart__table">
					<table className="latency-pilot-table">
						<thead>
							<tr>
								<th scope="col">
									{ __( 'Time', 'latency-pilot' ) }
								</th>
								{ series.map( ( s ) => (
									<th scope="col" key={ s.key }>
										{ s.label }
									</th>
								) ) }
							</tr>
						</thead>
						<tbody>
							{ points.map( ( p ) => (
								<tr key={ p.t }>
									<td>{ formatTime( p.t * 1000 ) }</td>
									{ series.map( ( s ) => (
										<td key={ s.key }>
											{ format( s.value( p ) ) }
										</td>
									) ) }
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) : (
				<div className="latency-pilot-chart__plot">
					<svg
						width={ width }
						height={ height }
						role="img"
						aria-label={ title }
						tabIndex={ 0 }
						onPointerMove={ onMove }
						onPointerLeave={ () => setHover( null ) }
						onKeyDown={ onKey }
						onBlur={ () => setHover( null ) }
					>
						{ ticks.map( ( v ) => (
							<g key={ v }>
								<line
									className="latency-pilot-grid"
									x1={ PAD.left }
									x2={ width - PAD.right }
									y1={ y( v ) }
									y2={ y( v ) }
								/>
								<text
									className="latency-pilot-axis"
									x={ PAD.left - 8 }
									y={ y( v ) }
									textAnchor="end"
									dominantBaseline="middle"
								>
									{ format( v ) }
								</text>
							</g>
						) ) }
						{ xTicks.map( ( t ) => (
							<text
								key={ t }
								className="latency-pilot-axis"
								x={ x( t ) }
								y={ height - 8 }
								textAnchor="middle"
							>
								{ axisTime( t, rangeSeconds ) }
							</text>
						) ) }
						{ markers.map( ( m, i ) =>
							m.t >= t0 && m.t <= t1 ? (
								<g key={ i } className="latency-pilot-marker">
									<line
										x1={ x( m.t ) }
										x2={ x( m.t ) }
										y1={ PAD.top }
										y2={ PAD.top + innerH }
									/>
									<path
										d={ `M${ x( m.t ) - 4 },${
											PAD.top
										}h8l-4,6z` }
									/>
									<title>{ m.label }</title>
								</g>
							) : null
						) }
						{ paths.map( ( d, i ) => (
							<path
								key={ series[ i ].key }
								d={ d }
								className="latency-pilot-line"
								style={ {
									stroke: `var(${ series[ i ].slot })`,
								} }
							/>
						) ) }
						{ series.map( ( s ) =>
							points.map( ( p, i ) => {
								const v = s.value( p );
								const prev =
									i > 0 ? s.value( points[ i - 1 ] ) : null;
								const next =
									i < n - 1
										? s.value( points[ i + 1 ] )
										: null;
								return v !== null &&
									prev === null &&
									next === null ? (
									<circle
										key={ `${ s.key }-${ p.t }` }
										cx={ mid( p ) }
										cy={ y( v ) }
										r={ 3 }
										style={ { fill: `var(${ s.slot })` } }
									/>
								) : null;
							} )
						) }
						{ hp && (
							<g>
								<line
									className="latency-pilot-crosshair"
									x1={ tipLeft }
									x2={ tipLeft }
									y1={ PAD.top }
									y2={ PAD.top + innerH }
								/>
								{ series.map( ( s ) => {
									const v = s.value( hp );
									return v === null ? null : (
										<circle
											key={ s.key }
											cx={ tipLeft }
											cy={ y( v ) }
											r={ 4 }
											className="latency-pilot-dot"
											style={ {
												fill: `var(${ s.slot })`,
											} }
										/>
									);
								} ) }
							</g>
						) }
					</svg>
					{ hp && (
						<div
							className="latency-pilot-tooltip"
							role="status"
							style={ {
								left: Math.min( tipLeft + 12, width - 190 ),
								top: PAD.top,
							} }
						>
							<div className="latency-pilot-tooltip__time">
								{ formatTime( hp.t * 1000 ) }
							</div>
							{ series.map( ( s ) => (
								<div
									key={ s.key }
									className="latency-pilot-tooltip__row"
								>
									<span
										className="latency-pilot-legend__swatch"
										style={ {
											background: `var(${ s.slot })`,
										} }
									/>
									<strong>{ format( s.value( hp ) ) }</strong>{ ' ' }
									<span className="latency-pilot-muted">
										{ s.label }
									</span>
								</div>
							) ) }
						</div>
					) }
				</div>
			) }
		</div>
	);
}
