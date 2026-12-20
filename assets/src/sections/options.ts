import { __ } from '@wordpress/i18n';

export const TYPE_LABELS: Record< string, string > = {
	frontend: __( 'Frontend', 'latency-pilot' ),
	admin: __( 'Admin', 'latency-pilot' ),
	ajax: __( 'AJAX', 'latency-pilot' ),
	rest: __( 'REST API', 'latency-pilot' ),
	cron: __( 'WP-Cron', 'latency-pilot' ),
	admin_post: __( 'Admin-post', 'latency-pilot' ),
	cli: __( 'WP-CLI', 'latency-pilot' ),
	login: __( 'Login', 'latency-pilot' ),
	xmlrpc: __( 'XML-RPC', 'latency-pilot' ),
};

export const TYPE_OPTIONS = [
	{ value: '', label: __( 'All types', 'latency-pilot' ) },
	...Object.entries( TYPE_LABELS ).map( ( [ value, label ] ) => ( {
		value,
		label,
	} ) ),
];

export const METHOD_OPTIONS = [
	{ value: '', label: __( 'All methods', 'latency-pilot' ) },
	...[
		'GET',
		'POST',
		'PUT',
		'PATCH',
		'DELETE',
		'HEAD',
		'OPTIONS',
		'CLI',
	].map( ( m ) => ( {
		value: m,
		label: m,
	} ) ),
];

export const RANGE_OPTIONS = [
	{ value: '1h', label: __( 'Last hour', 'latency-pilot' ) },
	{ value: '6h', label: __( 'Last 6 hours', 'latency-pilot' ) },
	{ value: '24h', label: __( 'Last 24 hours', 'latency-pilot' ) },
	{ value: '7d', label: __( 'Last 7 days', 'latency-pilot' ) },
	{ value: '30d', label: __( 'Last 30 days', 'latency-pilot' ) },
	{ value: '90d', label: __( 'Last 90 days', 'latency-pilot' ) },
];
