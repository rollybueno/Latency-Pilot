import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

export interface Boot {
	namespace: string;
	canManage: boolean;
	version: string;
	multisite: boolean;
	gmtOffset: number;
	timezone: string;
}

declare global {
	interface Window {
		latencyPilotBoot?: Boot;
	}
}

export const boot: Boot = window.latencyPilotBoot ?? {
	namespace: 'latency-pilot/v1',
	canManage: false,
	version: '',
	multisite: false,
	gmtOffset: 0,
	timezone: 'UTC',
};

export interface Stats {
	count: number;
	samples: number;
	rpm: number | null;
	avg_ms: number | null;
	p50_ms: number | null;
	p95_ms: number | null;
	p99_ms: number | null;
	max_ms: number | null;
	error_rate: number | null;
	errors: number;
	slow: number;
	total_ms: number;
	avg_mem: number | null;
	max_mem: number;
	avg_db_queries: number | null;
	avg_db_ms: number | null;
	db_coverage: number | null;
	avg_http_calls: number | null;
	avg_http_ms: number | null;
}

export interface Point {
	t: number;
	count: number;
	rpm: number | null;
	avg_ms: number | null;
	p50_ms: number | null;
	p95_ms: number | null;
	p99_ms: number | null;
	error_rate: number | null;
	errors: number;
	avg_mem: number | null;
	avg_db_queries: number | null;
	avg_http_ms: number | null;
}

export interface Series {
	interval: number;
	bucket_size: number;
	points: Point[];
}

export interface Deployment {
	id: number;
	created_ms: number;
	source: string;
	label: string;
	component: string;
	version_from: string;
	version_to: string;
	commit_hash: string;
	status?: 'success' | 'failed';
	error_code?: string;
	error?: string;
}

export interface Freshness {
	aggregated_through_ms: number;
}

export interface Overview {
	range: { from: number; to: number };
	totals: Stats;
	previous: Stats;
	series: Series;
	http: Stats;
	deployments: Deployment[];
	settings: { sample_rate: number; slow_threshold_ms: number };
	freshness: Freshness;
}

export type TransactionRow = Stats & {
	type: string;
	name: string;
	time_share: number | null;
};

export interface Paged< T > {
	total: number;
	items: T[];
}

export interface TraceSummary {
	trace_id: string;
	started_ms: number;
	type: string;
	name: string;
	method: string;
	status: number;
	duration_ms: number;
	memory_peak: number;
	db_queries: number;
	db_time_ms: number | null;
	http_count: number;
	http_time_ms: number;
	is_error: boolean;
	error_class: string;
	logged_in: boolean;
	component: string;
	in_sample: boolean;
	trace_reason: string;
	has_trace: boolean;
}

export interface HttpCall {
	trace_id: string | null;
	started_ms: number;
	host: string;
	endpoint: string;
	method: string;
	status: number;
	duration_ms: number;
	error_class: string;
	blocking: boolean;
	short_circuited: boolean;
	component: string;
	caller: string;
}

export interface TxnHttp {
	host: string;
	method: string;
	endpoint: string;
	calls: number;
	calls_per_txn: number;
	avg_ms: number | null;
	max_ms: number;
	failures: number;
}

export interface TransactionDetail {
	type: string;
	name: string;
	totals: Stats;
	previous: Stats;
	series: Series;
	traces: Paged< TraceSummary >;
	slowest: Paged< TraceSummary >;
	http: TxnHttp[];
	deployments: Deployment[];
}

export interface SpanData {
	id: number;
	parent_id: number;
	kind: string;
	name: string;
	start_us: number;
	duration_us: number;
	component: string;
	meta: Record< string, unknown >;
}

export interface Trace {
	transaction: TraceSummary & { meta: Record< string, unknown > };
	spans: SpanData[];
	http_calls: HttpCall[];
}

export type HostRow = Stats & { host: string };
export type EndpointRow = Stats & { endpoint: string };
export type ComponentRow = Stats & { component: string };

export interface HostDetail {
	host: string;
	totals: Stats;
	previous: Stats;
	series: Series;
	endpoints: EndpointRow[];
	by_transaction: {
		type: string;
		name: string;
		calls: number;
		total_ms: number;
		failures: number;
	}[];
	repeated: {
		method: string;
		endpoint: string;
		calls: number;
		transactions: number;
		per_transaction: number;
		success_ratio: number;
		avg_ms: number;
	}[];
	statuses: { status: number; error_class: string; calls: number }[];
	callers: {
		component: string;
		caller: string;
		calls: number;
		total_ms: number;
	}[];
	recent_failures: HttpCall[];
}

export type Query = Record< string, string | number | undefined >;

function clean( query: Query ): Record< string, string | number > {
	const out: Record< string, string | number > = {};
	Object.entries( query ).forEach( ( [ k, v ] ) => {
		if ( v !== undefined && v !== '' ) {
			out[ k ] = v;
		}
	} );
	return out;
}

export function get< T >( path: string, query: Query = {} ): Promise< T > {
	return apiFetch< T >( {
		path: addQueryArgs( `/${ boot.namespace }${ path }`, clean( query ) ),
	} );
}

export function post< T >( path: string, data: object ): Promise< T > {
	return apiFetch< T >( {
		path: `/${ boot.namespace }${ path }`,
		method: 'POST',
		data,
	} );
}

export function errorMessage( e: unknown ): string {
	if ( e && typeof e === 'object' && 'message' in e ) {
		return String( ( e as { message: unknown } ).message );
	}
	return String( e );
}
