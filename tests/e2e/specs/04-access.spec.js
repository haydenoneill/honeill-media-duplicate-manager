// Who may do what. Every screen, admin-post and AJAX action and REST route in plugin.json is tried by everyone
// who is not on its "allow" list (visitor, subscriber, editor, administrator) and has to turn them away, even
// when they send a nonce that is valid for them; and an administrator has to be turned away without one.
// The same file in every HONeill plugin: what differs is in plugin.json.
const path = require( 'node:path' );
const { test, expect, plugin, wp, signIn, verdict } = require( '../support/site' );

const everyone = [ 'visitor', 'subscriber', 'editor', 'administrator' ];
const turnedAway = ( entry ) => everyone.filter( ( who ) => ! entry.allow.includes( who ) );
// Refused, and with a status that says so: a 200 looks like success to whatever sent the request, a 500 like a fault in the site.
const refusal = /^refused: (?!200|500)/;

/** Something to send requests with: nobody's cookies for a visitor, otherwise that user's after signing in. */
async function as( who, { page, request } ) {
	if ( who === 'visitor' ) {
		return request;
	}
	await signIn( page, who );
	return page.request;
}

/** The names a nonce travels under: check_admin_referer() reads _wpnonce, check_ajax_referer() also _ajax_nonce or a name of the plugin's own. */
const nonceFields = ( nonce ) => ( { _wpnonce: nonce, _ajax_nonce: nonce, nonce, security: nonce } );

/**
 * A nonce that is valid for whoever is signed in, for this entry's action (test-site.php hands them out).
 * An action's nonce has the action's own name unless plugin.json gives another as "nonce".
 */
async function validNonce( client, entry ) {
	return ( await ( await client.get( '/wp-admin/admin-ajax.php', { params: { action: 'honeill_e2e_nonce', for: entry.nonce || entry.action } } ) ).text() ).trim();
}

/** A fresh REST nonce for whoever is signed in; a visitor has none. */
async function restNonce( who, client ) {
	return who === 'visitor' ? {} : { 'X-WP-Nonce': await ( await client.get( '/wp-admin/admin-ajax.php', { params: { action: 'rest-nonce' } } ) ).text() };
}

test( 'plugin.json lists exactly the entry points the code registers', async () => {
	// An action open to visitors is registered twice by WordPress's rules: once for them, once for everyone signed in.
	const actions = ( entries ) => entries.flatMap( ( entry ) => [ entry.action, ...( entry.allow.includes( 'visitor' ) ? [ 'visitor ' + entry.action ] : [] ) ] ).sort();
	const listed = {
		adminPost: actions( plugin.adminPost ),
		ajax: actions( plugin.ajax ),
		rest: plugin.rest.flatMap( ( entry ) => entry.methods.map( ( method ) => method + ' ' + entry.route ) ).sort(),
	};
	const registered = JSON.parse( wp( 'eval-file', path.join( __dirname, '../entry-points.php' ), plugin.slug, '--context=admin' ) );
	expect( registered, 'registered by the code (received) against listed in plugin.json (expected)' ).toEqual( listed );
} );

for ( const screen of plugin.screens ) {
	for ( const who of turnedAway( screen ) ) {
		test( `${ screen.name }: ${ who === 'visitor' ? 'a visitor' : 'a signed-in ' + who } is turned away`, async ( { page } ) => {
			if ( who === 'visitor' ) {
				await page.goto( screen.path );
				await expect( page ).toHaveURL( /\/wp-login\.php/ );
				return;
			}
			await signIn( page, who );
			const response = await page.goto( screen.path );
			if ( screen.within ) {
				// A screen others may open, one of WordPress's own for instance: it must not hold this part.
				expect( [ 200, 403 ] ).toContain( response.status() );
				await expect( page.locator( screen.within ) ).toHaveCount( 0 );
			} else {
				expect( response.status() ).toBe( 403 );
			}
		} );
	}
}

for ( const [ list, file ] of [ [ 'adminPost', 'admin-post.php' ], [ 'ajax', 'admin-ajax.php' ] ] ) {
	// "fields" in plugin.json holds what a handler reads before it checks who is asking: without it, an answer about
	// the missing field would pass for a refusal.
	const send = ( client, method, entry, nonce ) => {
		const fields = { action: entry.action, ...entry.fields, ...nonce };
		return client.fetch( '/wp-admin/' + file, { method, maxRedirects: 0, ...( method === 'GET' ? { params: fields } : { form: fields } ) } );
	};

	for ( const entry of plugin[ list ] ) {
		for ( const who of turnedAway( entry ) ) {
			test( `${ file } ${ entry.action }: ${ who === 'visitor' ? 'a visitor' : 'a signed-in ' + who } is turned away`, async ( { page, request } ) => {
				const client = await as( who, { page, request } );
				// Someone signed in also tries with a nonce of their own, which leaves the capability check to refuse them.
				const attempts = [ [ 'no nonce', {} ] ];
				if ( who !== 'visitor' && entry.nonce !== false ) {
					const nonce = await validNonce( client, entry );
					expect( nonce, 'a nonce from test-site.php' ).toMatch( /^[0-9a-f]{10}$/ );
					attempts.push( [ 'a nonce valid for them', nonceFields( nonce ) ] );
				}
				for ( const method of [ 'POST', 'GET' ] ) {
					for ( const [ nonce, fields ] of attempts ) {
						expect( await verdict( await send( client, method, entry, fields ) ), `${ method } with ${ nonce }` ).toMatch( refusal );
					}
				}
			} );
		}

		if ( entry.nonce !== false && entry.allow.includes( 'administrator' ) ) {
			test( `${ file } ${ entry.action }: an administrator without a valid nonce is turned away`, async ( { page, request } ) => {
				const client = await as( 'administrator', { page, request } );
				for ( const method of [ 'POST', 'GET' ] ) {
					for ( const [ nonce, fields ] of [ [ 'no nonce', {} ], [ 'a wrong nonce', nonceFields( 'not-a-nonce' ) ] ] ) {
						expect( await verdict( await send( client, method, entry, fields ) ), `${ method } with ${ nonce }` ).toMatch( refusal );
					}
				}
			} );
		}
	}
}

if ( plugin.rest.length ) {
	test( 'REST: a signed-in user with a nonce is recognised, so the refusals below mean something', async ( { page, request } ) => {
		const client = await as( 'subscriber', { page, request } );
		const response = await client.get( '/index.php', { params: { rest_route: '/wp/v2/users/me' }, headers: await restNonce( 'subscriber', client ) } );
		expect( response.status() ).toBe( 200 );
	} );
}

for ( const entry of plugin.rest ) {
	// "path" is the route with any pattern filled in; "query" and "body" hold whatever the route requires, since
	// WordPress checks a request's parameters before it checks who is asking.
	const call = ( client, method, headers ) =>
		client.fetch( '/index.php', { method, maxRedirects: 0, headers, params: { rest_route: entry.path || entry.route, ...( entry.query || {} ) }, ...( method === 'GET' || ! entry.body ? {} : { data: entry.body } ) } );

	for ( const method of entry.methods ) {
		for ( const who of turnedAway( entry ) ) {
			test( `REST ${ method } ${ entry.route }: ${ who === 'visitor' ? 'a visitor' : 'a signed-in ' + who } is turned away`, async ( { page, request } ) => {
				const client = await as( who, { page, request } );
				expect( [ 401, 403 ] ).toContain( ( await call( client, method, await restNonce( who, client ) ) ).status() );
			} );
		}

		if ( ! entry.allow.includes( 'visitor' ) && entry.allow.includes( 'administrator' ) ) {
			test( `REST ${ method } ${ entry.route }: an administrator without a valid nonce is turned away`, async ( { page, request } ) => {
				const client = await as( 'administrator', { page, request } );
				expect( [ 401, 403 ], 'no nonce' ).toContain( ( await call( client, method, {} ) ).status() );
				expect( [ 401, 403 ], 'a wrong nonce' ).toContain( ( await call( client, method, { 'X-WP-Nonce': 'not-a-nonce' } ) ).status() );
			} );
		}
	}
}
