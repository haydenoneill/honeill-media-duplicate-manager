// The parts of the screens every plugin has. includes/logger.php: what to record, the entries, the text to send for
// support, and clearing it all. includes/telemetry.php: what the page says after an answer about usage statistics.
// The same file in every HONeill plugin: what differs is in plugin.json.
const { test, expect, plugin, url, wp, signIn } = require( '../support/site' );

const tab = plugin.screens.find( ( screen ) => screen.name === 'Diagnostics' ).path;
const id = '#' + plugin.prefix.replace( /_/g, '-' );
const at = ( part ) => `${ id }-log-${ part }`;
// PHP reads a class name in any letter case.
const record = ( call ) => wp( 'eval', `${ plugin.prefix }_Logger::${ call };` );

/** Presses "Clear diagnostics" and answers its question: the browser's pop-up, or the plugin's own dialog if it has one. */
async function clear( page, yes ) {
	page.once( 'dialog', ( popup ) => ( yes ? popup.accept() : popup.dismiss() ) );
	await page.waitForLoadState(); // the page's script asks, and the button can be there before it
	await page.click( at( 'clear' ) );
	const dialog = page.locator( 'dialog[open]' );
	if ( await dialog.count() ) {
		await dialog.getByRole( 'button', { name: yes ? 'Yes, go ahead' : 'Cancel' } ).click();
	}
	if ( yes && plugin.companions.length ) {
		// On an add-on's tab its parent's script asks. An older one doesn't tell the server so, which then asks as well.
		const again = page.getByRole( 'button', { name: 'Yes, go ahead' } );
		await expect( page.locator( '.notice-success' ).or( again ) ).toBeVisible();
		if ( await again.count() ) {
			await again.click();
		}
	}
}

test( 'Diagnostics: the level is saved, entries can be filtered and copied without their secrets, and clearing asks first', async ( { page, context } ) => {
	await signIn( page, 'administrator' );
	await page.goto( tab );
	await page.selectOption( at( 'level' ), { label: 'Everything (debug, switches off after 24 hours)' } );
	await page.click( at( 'save' ) );
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Logging level saved.' );
	await expect( page.locator( at( 'level' ) ) ).toHaveValue( '4' );

	record( "error( 'e2e_failed', 'An example of a problem.', array( 'licence_key' => 'e2e-secret' ) )" );
	record( "debug( 'e2e_step', 'An example of a step.' )" );
	await page.goto( tab );
	const text = page.locator( at( 'export' ) );
	await expect( text ).toHaveValue( /^HONeill .+ \d+\.\d+\.\d+, WordPress .+, PHP .+\n.+ DEBUG {2}e2e_step {2}An example of a step\.\n.+ ERROR {2}e2e_failed {2}An example of a problem\. {2}\{"licence_key":"\[redacted\]"\}/ );
	expect( await page.content() ).not.toContain( 'e2e-secret' );
	await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
	await page.click( at( 'copy' ) );
	await expect( page.locator( at( 'copy' ) + ' + [role="status"]' ) ).toHaveText( 'Copied.' );
	expect( await page.evaluate( () => navigator.clipboard.readText() ) ).toBe( await text.inputValue() );

	const entries = page.locator( `div:has(> ${ at( 'copy' ) })` ).locator( 'xpath=preceding::table[contains(@class, "widefat")][1]' );
	await expect( entries ).toContainText( 'An example of a step.' );
	await page.selectOption( at( 'show' ), { label: 'Errors' } );
	await page.locator( `form:has(${ at( 'show' ) })` ).getByRole( 'button', { name: 'Filter' } ).click();
	await expect( page.locator( at( 'show' ) ) ).toHaveValue( '1' );
	await expect( entries ).toContainText( 'An example of a problem.' );
	await expect( entries ).not.toContainText( 'An example of a step.' );

	await clear( page, false );
	await expect( text ).toHaveValue( /e2e_failed/ );
	await clear( page, true );
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Diagnostics cleared.' );
	await expect( text ).toHaveValue( /^HONeill .+, PHP .+\nNothing recorded\.$/ );
	await expect( page.locator( at( 'clear' ) ) ).toHaveCount( 0 );
} );

test( 'Diagnostics: without the page\'s script the question is asked on a page of its own', async ( { browser } ) => {
	const page = await browser.newPage( { baseURL: url, javaScriptEnabled: false } );
	await signIn( page, 'administrator' );
	record( "error( 'e2e_kept', 'An entry to keep until the answer.' )" );
	for ( const answer of [ 'Cancel', 'Yes, go ahead' ] ) {
		await page.goto( tab );
		await expect( page.locator( at( 'export' ) ) ).toHaveValue( /e2e_kept/ );
		await page.click( at( 'clear' ) );
		await expect( page.getByRole( 'heading', { name: 'Are you sure?' } ) ).toBeVisible();
		await expect( page.locator( 'body' ) ).toContainText( 'Delete every diagnostic entry?' );
		await page.getByText( answer, { exact: true } ).click();
	}
	await expect( page.locator( '.notice-success' ) ).toContainText( 'Diagnostics cleared.' );
	await expect( page.locator( at( 'export' ) ) ).not.toHaveValue( /e2e_kept/ );
	await page.close();
} );

test( 'Usage statistics: after an answer the page says what holds now, with the focus on it, and only once', async ( { page } ) => {
	await signIn( page, 'administrator' );
	await page.goto( tab );
	// One question shows at a time, and a plugin that lends this one its screen asks first.
	const question = page.locator( '[data-honeill-telemetry]' );
	const asking = await question.getAttribute( 'data-action' );
	if ( asking !== plugin.prefix + '_telemetry' ) {
		wp( 'option', 'update', asking, 'no' );
		await page.goto( tab );
	}
	await expect( question ).toHaveAttribute( 'data-action', plugin.prefix + '_telemetry' );
	await question.getByRole( 'button', { name: 'No thanks' } ).click();

	const said = page.locator( id + '-telemetry-said' );
	await expect( said ).toHaveText( /^Usage statistics: off\. Nothing is sent\./ );
	await expect( said ).toBeFocused();
	await expect( question ).toHaveCount( 0 );
	await page.reload();
	await expect( page.locator( at( 'level' ) ) ).toBeVisible();
	await expect( said ).toHaveCount( 0 );
} );
