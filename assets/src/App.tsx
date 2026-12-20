import { SelectControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { boot } from './api/client';
import { Overview } from './sections/Overview';
import { Insights } from './sections/Insights';
import { Transactions } from './sections/Transactions';
import { Trace } from './sections/Trace';
import { ExternalServices } from './sections/ExternalServices';
import { Deployments, Diagnostics, Settings, Traces } from './sections/Admin';
import { RANGE_OPTIONS } from './sections/options';
import { href, useRoute } from './utils/route';

const NAV: { id: string; label: string; manage?: boolean }[] = [
	{ id: 'overview', label: __( 'Overview', 'latency-pilot' ) },
	{ id: 'insights', label: __( 'Insights', 'latency-pilot' ) },
	{ id: 'transactions', label: __( 'Transactions', 'latency-pilot' ) },
	{ id: 'traces', label: __( 'Traces', 'latency-pilot' ) },
	{ id: 'services', label: __( 'External Services', 'latency-pilot' ) },
	{ id: 'deployments', label: __( 'Deployments', 'latency-pilot' ) },
	{ id: 'settings', label: __( 'Settings', 'latency-pilot' ), manage: true },
	{
		id: 'diagnostics',
		label: __( 'System Diagnostics', 'latency-pilot' ),
		manage: true,
	},
];

function readRange(): string {
	try {
		return window.localStorage.getItem( 'latency-pilot-range' ) ?? '24h';
	} catch {
		return '24h';
	}
}

export function App(): JSX.Element {
	const route = useRoute();
	const [ range, setRangeState ] = useState( readRange );
	const setRange = ( r: string ) => {
		setRangeState( r );
		try {
			window.localStorage.setItem( 'latency-pilot-range', r );
		} catch {
			// Storage unavailable; the in-memory value still applies.
		}
	};
	const active = route.section === 'trace' ? 'traces' : route.section;
	const usesRange = ! [ 'settings', 'diagnostics', 'trace' ].includes(
		route.section
	);

	let body: JSX.Element;
	switch ( route.section ) {
		case 'insights':
			body = <Insights range={ range } params={ route.params } />;
			break;
		case 'transactions':
			body = <Transactions range={ range } params={ route.params } />;
			break;
		case 'trace':
			body = <Trace id={ route.params.id ?? '' } />;
			break;
		case 'traces':
			body = <Traces range={ range } params={ route.params } />;
			break;
		case 'services':
			body = <ExternalServices range={ range } params={ route.params } />;
			break;
		case 'deployments':
			body = <Deployments range={ range } />;
			break;
		case 'settings':
			body = <Settings />;
			break;
		case 'diagnostics':
			body = <Diagnostics />;
			break;
		default:
			body = <Overview range={ range } params={ route.params } />;
	}

	return (
		<div className="latency-pilot-app">
			<header className="latency-pilot-header">
				<div className="latency-pilot-brand">
					<span
						className="dashicons dashicons-performance"
						aria-hidden="true"
					/>
					<span>{ __( 'Latency Pilot', 'latency-pilot' ) }</span>
					<span className="latency-pilot-muted latency-pilot-version">
						v{ boot.version }
					</span>
				</div>
				<nav
					className="latency-pilot-nav"
					aria-label={ __(
						'Latency Pilot sections',
						'latency-pilot'
					) }
				>
					{ NAV.filter( ( n ) => ! n.manage || boot.canManage ).map(
						( n ) => (
							<a
								key={ n.id }
								href={ href( n.id ) }
								className={
									active === n.id ? 'is-active' : undefined
								}
								aria-current={
									active === n.id ? 'page' : undefined
								}
							>
								{ n.label }
							</a>
						)
					) }
				</nav>
				{ usesRange && (
					<div className="latency-pilot-range">
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Time range', 'latency-pilot' ) }
							hideLabelFromVision
							value={ range }
							options={ RANGE_OPTIONS }
							onChange={ setRange }
						/>
					</div>
				) }
			</header>
			<main className="latency-pilot-main">{ body }</main>
		</div>
	);
}
