import { render, screen, fireEvent } from '@testing-library/react';
import { DataTable } from '../../assets/src/components/DataTable';
import { StatTile } from '../../assets/src/components/common';
import {
	delta,
	formatBytes,
	formatDelta,
	formatMs,
	formatPct,
	niceScale,
	selfTime,
} from '../../assets/src/utils/format';
import { href, parseHash } from '../../assets/src/utils/route';

describe( 'format', () => {
	it( 'formats durations', () => {
		expect( formatMs( null ) ).toBe( '—' );
		expect( formatMs( 1.234 ) ).toBe( '1.23 ms' );
		expect( formatMs( 42.04 ) ).toBe( '42.0 ms' );
		expect( formatMs( 420.4 ) ).toBe( '420 ms' );
		expect( formatMs( 2310 ) ).toBe( '2.31 s' );
	} );
	it( 'formats bytes and percentages', () => {
		expect( formatBytes( 512 ) ).toBe( '512 B' );
		expect( formatBytes( 58310984 ) ).toBe( '55.6 MB' );
		expect( formatPct( 0.0066 ) ).toBe( '0.66%' );
	} );
	it( 'computes period deltas without a zero baseline', () => {
		expect( delta( 110, 100 ) ).toBeCloseTo( 0.1 );
		expect( delta( 5, 0 ) ).toBeNull();
		expect( delta( 5, null ) ).toBeNull();
		expect( formatDelta( 0.25 ) ).toBe( '+25%' );
		expect( formatDelta( -0.05 ) ).toBe( '-5.0%' );
	} );
	it( 'builds nice axis ticks covering the max', () => {
		const t = niceScale( 137 );
		expect( t[ 0 ] ).toBe( 0 );
		expect( t[ t.length - 1 ] ).toBeGreaterThanOrEqual( 137 );
		expect( niceScale( 0 ) ).toEqual( [ 0, 1 ] );
	} );
	it( 'computes self time from the union of child intervals', () => {
		const parent = { start_us: 0, duration_us: 100 };
		expect( selfTime( parent, [] ) ).toBe( 100 );
		expect(
			selfTime( parent, [
				{ start_us: 10, duration_us: 30 },
				{ start_us: 20, duration_us: 30 }, // overlaps
				{ start_us: 90, duration_us: 50 }, // clipped to parent
			] )
		).toBe( 50 );
	} );
} );

describe( 'route', () => {
	it( 'round-trips hash routes', () => {
		const h = href( 'transactions', {
			type: 'ajax',
			name: 'POST admin-ajax.php → heartbeat',
			empty: '',
		} );
		const r = parseHash( h );
		expect( r.section ).toBe( 'transactions' );
		expect( r.params ).toEqual( {
			type: 'ajax',
			name: 'POST admin-ajax.php → heartbeat',
		} );
		expect( parseHash( '' ).section ).toBe( 'overview' );
	} );
} );

describe( 'components', () => {
	it( 'DataTable exposes sort state and requests the opposite order', () => {
		const onSort = jest.fn();
		render(
			<DataTable
				caption="Rows"
				rows={ [ { n: 'a', v: 1 } ] }
				rowKey={ ( r ) => r.n }
				orderby="v"
				order="desc"
				onSort={ onSort }
				columns={ [
					{ key: 'n', label: 'Name', render: ( r ) => r.n },
					{
						key: 'v',
						label: 'Value',
						sort: 'v',
						numeric: true,
						render: ( r ) => r.v,
					},
				] }
			/>
		);
		const header = screen.getByRole( 'columnheader', { name: /Value/ } );
		expect( header.getAttribute( 'aria-sort' ) ).toBe( 'descending' );
		fireEvent.click( screen.getByRole( 'button', { name: /Value/ } ) );
		expect( onSort ).toHaveBeenCalledWith( 'v', 'asc' );
	} );

	it( 'DataTable shows an empty state', () => {
		render(
			<DataTable
				caption="Rows"
				rows={ [] }
				rowKey={ () => 'x' }
				columns={ [ { key: 'n', label: 'Name', render: () => '' } ] }
				empty="Nothing yet"
			/>
		);
		expect( screen.getByText( 'Nothing yet' ) ).toBeTruthy();
	} );

	it( 'StatTile labels regressions in text, not color alone', () => {
		render(
			<StatTile
				label="P95"
				value="200 ms"
				current={ 200 }
				previous={ 100 }
			/>
		);
		expect( screen.getByText( /\+100%/ ) ).toBeTruthy();
		expect( screen.getByText( /vs previous period/ ) ).toBeTruthy();
	} );
} );
