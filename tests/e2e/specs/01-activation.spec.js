// The plugin is active as it ships, and WordPress has nothing to complain about.
// The same file in every HONeill plugin: what differs is in plugin.json.
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { test, expect, plugin, dir, wp, read, phpErrors, signIn } = require( '../support/site' );

const folder = path.join( dir, 'site/wp-content/plugins', plugin.slug );

test( 'what is installed is the package, and plugin.json agrees with its header', async () => {
	expect( fs.existsSync( path.join( folder, 'tests' ) ), 'tests/ must not ship' ).toBe( false );
	expect( fs.lstatSync( folder ).isSymbolicLink(), 'a copy, never a link to the repository' ).toBe( false );
	const header = fs.readFileSync( path.join( folder, plugin.slug + '.php' ), 'utf8' );
	expect( ( header.match( /^[ \t*]*Requires PHP:\s*(\S+)/m ) || [] )[ 1 ] ).toBe( plugin.requiresPhp );
} );

test( 'the plugin is active, and the dashboard, the Plugins screen and its own screens log no PHP error', async ( { page } ) => {
	expect( wp( 'plugin', 'list', '--status=active', '--field=name' ).split( '\n' ) ).toContain( plugin.slug );

	await signIn( page, 'administrator' );
	for ( const address of [ '/wp-admin/', '/wp-admin/plugins.php', ...plugin.screens.map( ( screen ) => screen.path ) ] ) {
		const response = await page.goto( address );
		expect( response.status(), address ).toBe( 200 );
		if ( address === '/wp-admin/plugins.php' ) {
			await expect( page.locator( `tr[data-plugin="${ plugin.slug }/${ plugin.slug }.php"]` ) ).toHaveClass( /(^| )active( |$)/ );
		}
	}

	// The whole log so far, which takes in the activation itself.
	expect( phpErrors( read( 'debug.log' ) ), 'lines in ' + path.join( dir, 'debug.log' ) ).toEqual( [] );
} );
