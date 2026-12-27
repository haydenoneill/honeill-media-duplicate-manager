// What every spec shares: where the test site is, WP-CLI, signing in, and what counts as an error or a refusal.
// The same file in every Honeill plugin.
const { execFileSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const os = require( 'node:os' );
const path = require( 'node:path' );
const base = require( '@playwright/test' );
const plugin = require( '../plugin.json' );

// The same places and logins as boot.sh.
const root = path.resolve( process.env.WP_E2E_DIR || path.join( process.env.XDG_CACHE_HOME || path.join( os.homedir(), '.cache' ), 'honeill-e2e' ) );
const dir = path.join( root, plugin.slug );
const url = 'http://127.0.0.1:' + ( process.env.WP_PORT || plugin.port );
const users = { administrator: 'admin', editor: 'editor', subscriber: 'subscriber' };

/** Runs WP-CLI on the test site and returns what it printed. */
const wp = ( ...args ) => execFileSync( path.join( dir, 'wp' ), args, { encoding: 'utf8' } ).trim();

/** A file boot.sh keeps beside the site (debug.log, outside-requests.log), or '' before it exists. */
const read = ( name ) => ( fs.existsSync( path.join( dir, name ) ) ? fs.readFileSync( path.join( dir, name ), 'utf8' ) : '' );

/** The lines of WordPress's debug log that report a PHP error or a misused WordPress function. */
const phpErrors = ( log ) => log.split( '\n' ).filter( ( line ) => /PHP (Fatal|Parse|Recoverable|Warning|Notice|Deprecated|Strict)|_doing_it_wrong/.test( line ) );

/** A PHP error printed into a page. */
const phpErrorText = /(Fatal error|Parse error|Warning|Notice|Deprecated): .+ on line \d+|There has been a critical error on this website/;

/**
 * Signs in by sending WordPress's login form without opening it. The form's own script moves the focus a moment
 * after it loads, so text typed into it on a busy machine can land in the wrong field.
 */
async function signIn( page, role ) {
	const response = await page.request.post( '/wp-login.php', { form: { log: users[ role ], pwd: 'password' }, maxRedirects: 0 } );
	base.expect( response.headers().location || '', 'signing in as ' + role ).toContain( '/wp-admin/' );
}

/**
 * How WordPress answered a request that should not be carried out: "refused: …" when it was turned away
 * (an error status, the login page, admin-ajax's 0 or -1, a wp_die() page or a JSON failure), otherwise
 * "let in: …". A handler that checks its input before its caller can look like a refusal: the journeys
 * cover what a valid request does.
 */
async function verdict( response ) {
	const status = response.status();
	const location = response.headers().location || '';
	if ( status >= 300 && status < 400 ) {
		return ( /wp-login\.php/.test( location ) ? 'refused: sent to the login page' : 'let in: redirected to ' + location );
	}
	if ( [ 400, 401, 403 ].includes( status ) ) {
		return 'refused: ' + status;
	}
	const body = ( await response.text() ).trim();
	if ( body === '0' || body === '-1' ) {
		return 'refused: ' + status + ' with ' + body;
	}
	if ( body.includes( 'wp-die-message' ) ) {
		return 'refused: ' + status + ' with a wp_die() page';
	}
	if ( /^\{\s*"success"\s*:\s*false/.test( body ) ) {
		return 'refused: ' + status + ' with a JSON failure';
	}
	return 'let in: ' + status + ' ' + body.slice( 0, 200 );
}

const test = base.test.extend( {
	// Every test: nothing it did may leave a PHP error, warning, notice or deprecation in the debug log.
	cleanDebugLog: [
		async ( {}, use ) => {
			const before = read( 'debug.log' ).length;
			await use();
			base.expect( phpErrors( read( 'debug.log' ).slice( before ) ), 'new lines in ' + path.join( dir, 'debug.log' ) ).toEqual( [] );
		},
		{ auto: true },
	],
} );

module.exports = { test, expect: base.expect, plugin, dir, url, wp, read, phpErrors, phpErrorText, signIn, verdict };
