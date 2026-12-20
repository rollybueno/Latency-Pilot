import { render, screen } from '@testing-library/react';
import {
	formatMetric,
	subjectLink,
	SEVERITY_LABELS,
} from '../../assets/src/sections/Insights';
import { Badge } from '../../assets/src/components/common';
import { DeploymentVersion } from '../../assets/src/sections/Admin';
import { deploymentMarkers } from '../../assets/src/sections/Overview';

describe( 'insights helpers', () => {
	it( 'formats evidence metrics by key', () => {
		expect( formatMetric( 'p95_ms', 2310 ) ).toBe( '2.31 s' );
		expect( formatMetric( 'share', 0.42 ) ).toBe( '42.0%' );
		expect( formatMetric( 'max_mem', 58310984 ) ).toBe( '55.6 MB' );
		expect( formatMetric( 'calls', 1234 ) ).toBe( '1,234' );
		expect( formatMetric( 'by_class', { timeout: 3, connect: 1 } ) ).toBe(
			'timeout: 3, connect: 1'
		);
		expect( formatMetric( 'x', null ) ).toBe( '—' );
	} );

	it( 'links findings to the existing transaction and service views', () => {
		expect(
			subjectLink( {
				subject_type: 'transaction',
				subject: 'ajax|POST admin-ajax.php → a|b',
			} )
		).toBe(
			'#/transactions?type=ajax&name=POST+admin-ajax.php+%E2%86%92+a%7Cb'
		);
		expect(
			subjectLink( {
				subject_type: 'http_endpoint',
				subject: 'api.x.test|GET /v1',
			} )
		).toBe( '#/services?host=api.x.test' );
		expect(
			subjectLink( { subject_type: 'query', subject: 'abc' } )
		).toBeNull();
	} );

	it( 'labels severities in text, not colour alone', () => {
		render( <Badge tone="critical">{ SEVERITY_LABELS.critical }</Badge> );
		expect( screen.getByText( /Critical/ ) ).toBeTruthy();
	} );
} );

describe( 'deployment status', () => {
	it( 'labels failed updates explicitly next to the version', () => {
		const failed = {
			id: 1,
			created_ms: 0,
			source: 'plugin_update',
			label: 'Estatik',
			component: 'plugin:estatik',
			version_from: '4.3.4',
			version_to: '4.4.0',
			commit_hash: '',
			status: 'failed' as const,
			error_code: 'fs_temp_backup_move',
			error: 'Could not move the old version to the upgrade-temp-backup directory.',
		};
		render( <DeploymentVersion d={ failed } /> );
		expect( screen.getByText( /4\.3\.4 → 4\.4\.0/ ) ).toBeTruthy();
		expect( screen.getByText( 'Failed' ) ).toBeTruthy();
		expect( screen.getByText( /upgrade-temp-backup/ ) ).toBeTruthy();
		expect( deploymentMarkers( [ failed ] )[ 0 ].label ).toContain(
			'failed'
		);
		expect(
			deploymentMarkers( [ { ...failed, status: 'success' } ] )[ 0 ].label
		).not.toContain( 'failed' );
	} );
} );
