/*
 * What the Designs screen does for a person who does not see it change: when another screen opens in it (the list, a design,
 * another design) the focus goes to its title, and the browser's title names where they are. A tab of the same design is the
 * same screen: the focus stays on the tab that was pressed, which says it is the current one (aria-current).
 *
 * Plain functions, no WordPress: bin/verify-admin-a11y.mjs runs them as they are.
 */

/** Which screen a route is, apart from its tab: the list, or one design. */
export function screenOf( route ) {
	return route && route.name === 'design' ? 'design:' + route.id : 'list';
}

/**
 * Follows the routes the page goes to, and says once, when asked, that another screen opened since it was last asked.
 *
 * @param {Object} first The route the page opened on: no focus is moved for it.
 */
export function screenWatch( first ) {
	let last = screenOf( first );
	let pending = false;
	return {
		seen( route ) {
			const key = screenOf( route );
			if ( key !== last ) {
				last = key;
				pending = true;
			}
		},
		take() {
			const was = pending;
			pending = false;
			return was;
		},
	};
}

/** The browser's title: the parts, most particular first, then the title WordPress gave the screen. */
export function pageTitle( parts, base ) {
	return parts
		.concat( [ base ] )
		.map( ( p ) => String( p || '' ).trim() )
		.filter( Boolean )
		.join( ' ‹ ' );
}
