import { useEffect, useState } from '@wordpress/element';

export interface Route {
	section: string;
	params: Record< string, string >;
}

export function parseHash( hash: string ): Route {
	const clean = hash.replace( /^#\/?/, '' );
	const [ path, query = '' ] = clean.split( '?' );
	const params: Record< string, string > = {};
	new URLSearchParams( query ).forEach( ( v, k ) => {
		params[ k ] = v;
	} );
	return { section: path || 'overview', params };
}

export function href(
	section: string,
	params: Record< string, string | number | undefined > = {}
): string {
	const q = new URLSearchParams();
	Object.entries( params ).forEach( ( [ k, v ] ) => {
		if ( v !== undefined && v !== '' ) {
			q.set( k, String( v ) );
		}
	} );
	const qs = q.toString();
	return `#/${ section }${ qs ? `?${ qs }` : '' }`;
}

export function navigate(
	section: string,
	params: Record< string, string | number | undefined > = {}
): void {
	window.location.hash = href( section, params );
}

export function useRoute(): Route {
	const [ route, setRoute ] = useState( () =>
		parseHash( window.location.hash )
	);
	useEffect( () => {
		const on = () => {
			setRoute( parseHash( window.location.hash ) );
			window.scrollTo( { top: 0 } );
		};
		window.addEventListener( 'hashchange', on );
		return () => window.removeEventListener( 'hashchange', on );
	}, [] );
	return route;
}
