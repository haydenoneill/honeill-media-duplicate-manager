// Runs last: uninstalling leaves nothing behind, and the whole run left no PHP error and reached no other site.
// The same file in every HONeill plugin: what differs is in plugin.json.
const path = require( 'node:path' );
const { test, expect, plugin, dir, wp, read, phpErrors } = require( '../support/site' );

// Names the plugin stores things under: its prefix, the slug it used as a prefix at first, any others plugin.json gives
// ("alsoStores"), and (when no other HONeill plugin is installed beside it) what all HONeill plugins share.
const names = [ plugin.prefix + '_', plugin.slug.replace( /-/g, '_' ), ...( plugin.alsoStores || [] ), ...( plugin.companions.length ? [] : [ 'honeill_plugins_' ] ) ];
const stored = () => JSON.parse( wp( 'eval-file', path.join( __dirname, '../leftovers.php' ), ...names ) );

test( 'uninstalling removes everything the plugin stored', async () => {
	expect( stored().length, 'the plugin stored something, so there is something to remove' ).toBeGreaterThan( 0 );

	// Switched off, uninstalled and deleted in one request, so the plugin's own code is still there while it goes.
	wp( 'plugin', 'uninstall', plugin.slug, '--deactivate' );

	expect( stored() ).toEqual( [] );
} );

test( 'the whole run left no PHP error in the debug log', async () => {
	expect( phpErrors( read( 'debug.log' ) ), 'lines in ' + path.join( dir, 'debug.log' ) ).toEqual( [] );
} );

test( 'the whole run sent nothing to another site', async () => {
	// test-site.php notes every host the site tried to reach. WordPress checks WordPress.org for updates and news;
	// anything else has to be a host plugin.json expects ("outsideHosts"), reached only after someone agreed to it.
	const expected = plugin.outsideHosts || [];
	const hosts = [ ...new Set( read( 'outside-requests.log' ).split( '\n' ).filter( Boolean ) ) ];
	expect( hosts.filter( ( host ) => ! /(^|\.)wordpress\.org$/.test( host ) && ! expected.includes( host ) ) ).toEqual( [] );
} );
