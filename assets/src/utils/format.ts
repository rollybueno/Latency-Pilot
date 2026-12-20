/**
 * Formatting helpers. Pure functions (unit tested).
 */

export function formatMs( ms: number | null | undefined ): string {
	if ( ms === null || ms === undefined || Number.isNaN( ms ) ) {
		return '—';
	}
	if ( ms >= 10000 ) {
		return `${ ( ms / 1000 ).toFixed( 1 ) } s`;
	}
	if ( ms >= 1000 ) {
		return `${ ( ms / 1000 ).toFixed( 2 ) } s`;
	}
	if ( ms >= 100 ) {
		return `${ Math.round( ms ) } ms`;
	}
	if ( ms >= 10 ) {
		return `${ ms.toFixed( 1 ) } ms`;
	}
	return `${ ms.toFixed( 2 ) } ms`;
}

export function formatBytes( b: number | null | undefined ): string {
	if ( b === null || b === undefined ) {
		return '—';
	}
	const units = [ 'B', 'KB', 'MB', 'GB' ];
	let v = b;
	let i = 0;
	while ( v >= 1024 && i < units.length - 1 ) {
		v /= 1024;
		i++;
	}
	return `${ v >= 100 || i === 0 ? Math.round( v ) : v.toFixed( 1 ) } ${
		units[ i ]
	}`;
}

export function formatCount( n: number | null | undefined ): string {
	if ( n === null || n === undefined ) {
		return '—';
	}
	if ( n >= 1e6 ) {
		return `${ ( n / 1e6 ).toFixed( 1 ) }M`;
	}
	if ( n >= 1e4 ) {
		return `${ ( n / 1e3 ).toFixed( 1 ) }k`;
	}
	return Number.isInteger( n )
		? n.toLocaleString()
		: n.toLocaleString( undefined, { maximumFractionDigits: 1 } );
}

export function formatPct( r: number | null | undefined, digits = 2 ): string {
	if ( r === null || r === undefined ) {
		return '—';
	}
	return `${ ( r * 100 ).toFixed( digits ) }%`;
}

/**
 * Relative change between periods. Null when no baseline.
 */
export function delta(
	current: number | null | undefined,
	previous: number | null | undefined
): number | null {
	if (
		current === null ||
		current === undefined ||
		previous === null ||
		previous === undefined ||
		previous === 0
	) {
		return null;
	}
	return ( current - previous ) / previous;
}

export function formatDelta( d: number | null ): string {
	if ( d === null ) {
		return '';
	}
	const sign = d > 0 ? '+' : '';
	return `${ sign }${ ( d * 100 ).toFixed( Math.abs( d ) < 0.1 ? 1 : 0 ) }%`;
}

export function formatTime( ms: number, withDate = true ): string {
	const d = new Date( ms );
	return withDate
		? d.toLocaleString( undefined, {
				month: 'short',
				day: 'numeric',
				hour: '2-digit',
				minute: '2-digit',
				second: '2-digit',
		  } )
		: d.toLocaleTimeString( undefined, {
				hour: '2-digit',
				minute: '2-digit',
		  } );
}

export function axisTime( sec: number, rangeSeconds: number ): string {
	const d = new Date( sec * 1000 );
	if ( rangeSeconds > 2 * 86400 ) {
		return d.toLocaleDateString( undefined, {
			month: 'short',
			day: 'numeric',
		} );
	}
	return d.toLocaleTimeString( undefined, {
		hour: '2-digit',
		minute: '2-digit',
	} );
}

/**
 * "Nice" axis maximum and ticks.
 */
export function niceScale( max: number, ticks = 4 ): number[] {
	if ( ! ( max > 0 ) ) {
		return [ 0, 1 ];
	}
	const raw = max / ticks;
	const mag = Math.pow( 10, Math.floor( Math.log10( raw ) ) );
	const norm = raw / mag;
	let step = 10;
	if ( norm <= 1 ) {
		step = 1;
	} else if ( norm <= 2 ) {
		step = 2;
	} else if ( norm <= 2.5 ) {
		step = 2.5;
	} else if ( norm <= 5 ) {
		step = 5;
	}
	step *= mag;
	const out: number[] = [];
	for ( let v = 0; v <= max + step * 0.999; v += step ) {
		out.push( Number( v.toPrecision( 12 ) ) );
	}
	return out;
}

/**
 * Self time of a span: duration minus the union of child intervals.
 */
export function selfTime(
	span: { start_us: number; duration_us: number },
	children: { start_us: number; duration_us: number }[]
): number {
	const start = span.start_us;
	const end = span.start_us + span.duration_us;
	const iv = children
		.map( ( c ) => [
			Math.max( start, c.start_us ),
			Math.min( end, c.start_us + c.duration_us ),
		] )
		.filter( ( [ a, b ] ) => b > a )
		.sort( ( a, b ) => a[ 0 ] - b[ 0 ] );
	let covered = 0;
	let curA = -1;
	let curB = -1;
	for ( const [ a, b ] of iv ) {
		if ( a > curB ) {
			covered += curB - curA;
			curA = a;
			curB = b;
		} else {
			curB = Math.max( curB, b );
		}
	}
	covered += curB - curA;
	return Math.max( 0, span.duration_us - covered );
}
