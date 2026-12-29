// What a site owner does with HONeill Media Duplicate Manager, from its readme, with images really uploaded: finds
// copies, merges them in Safe mode and to quarantine, removes what nothing uses, and undoes it. The plugin takes files
// away, so each journey compares everything the site stores, and every file, with what was there before. This file is
// this plugin's own; the other specs are shared. It runs before them, so the screens they check have something on them.
const crypto = require( 'node:crypto' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { test, expect, plugin, dir, url, wp, signIn } = require( '../support/site' );

const uploads = path.join( dir, 'site/wp-content/uploads' );
const tab = ( name ) => `/wp-admin/upload.php?page=${ plugin.slug }&tab=${ name }`;

/** A JPEG of coloured squares, another picture for every seed. */
const photo = async ( page, seed, width, height ) => Buffer.from(
	await page.evaluate( ( [ number, w, h ] ) => {
		const canvas = Object.assign( document.createElement( 'canvas' ), { width: w, height: h } );
		const paint = canvas.getContext( '2d' );
		for ( let i = 0; i < 72; i++ ) {
			number = number * 16807 % 2147483647;
			paint.fillStyle = '#' + ( number % 0xffffff ).toString( 16 ).padStart( 6, '0' );
			paint.fillRect( i % 9 * w / 9, Math.floor( i / 9 ) * h / 8, w / 9, h / 8 );
		}
		return canvas.toDataURL( 'image/jpeg' ).split( ',' )[ 1 ];
	}, [ crypto.createHash( 'sha256' ).update( seed ).digest().readUInt32BE() % 2147483646 + 1, width, height ] ),
	'base64'
);

/** Uploads one picture under each of these names, the way the media library does, and returns the attachments. */
async function upload( page, names, { seed = names[ 0 ], width = 1200, height = 800 } = {} ) {
	const nonce = ( await ( await page.request.get( '/wp-admin/admin-ajax.php?action=honeill_e2e_nonce&for=media-form' ) ).text() ).trim();
	const buffer = await photo( page, seed, width, height );
	const images = [];
	for ( const name of names ) {
		const file = { name: name + '.jpg', mimeType: 'image/jpeg', buffer };
		const response = await page.request.post( '/wp-admin/async-upload.php', { multipart: { action: 'upload-attachment', _wpnonce: nonce, 'async-upload': file } } );
		const { success, data } = await response.json();
		expect( success, name + ' was uploaded' ).toBe( true );
		images.push( { name, id: data.id, url: data.url, original: data.originalImageURL || data.url, medium: data.sizes.medium.url, thumbnail: data.sizes.thumbnail.url } );
	}
	return images;
}

/** What an editor makes of an image: an image block that links to the whole file, a gallery, and a number that only looks like its ID. */
const content = ( image, number ) => `<!-- wp:image {"id":${ image.id },"sizeSlug":"medium","linkDestination":"custom"} -->
<figure class="wp-block-image size-medium"><a href="${ image.original }"><img src="${ image.medium }" alt="" class="wp-image-${ image.id }"/></a></figure>
<!-- /wp:image -->

<!-- wp:shortcode -->
[gallery ids="${ image.id }" link="none"]
<!-- /wp:shortcode -->

<!-- wp:paragraph -->
<p>Order ${ number }, £${ number }</p>
<!-- /wp:paragraph -->`;

/** Publishes a page and returns its ID. */
const addPage = ( title, text ) => wp( 'post', 'create', '--post_type=page', '--post_status=publish', '--post_title=' + title, '--post_content=' + text, '--porcelain', '--user=admin' );

/** The images a visitor sees on a page. Each has to load. */
async function seen( browser, id ) {
	const visitor = await ( await browser.newContext() ).newPage();
	await visitor.goto( '/?page_id=' + id );
	return visitor.locator( 'main img' ).evaluateAll( ( images ) => Promise.all( images.map( async ( image ) => {
		image.loading = 'eager';
		await image.decode();
		return image.getAttribute( 'src' );
	} ) ) );
}

/**
 * Everything a clean-up could change, as it is stored: each post, field and setting, and each file in uploads by its
 * hash ("held": in the plugin's quarantine). Not what the plugin keeps for itself, or what WordPress changes by itself.
 */
function site() {
	const rows = JSON.parse( wp( 'eval', `
		global $wpdb;
		$rows = $wpdb->get_results( "
			SELECT CONCAT( 'post ', ID, ' content' ), post_content FROM $wpdb->posts WHERE post_type IN ('post', 'page', 'attachment')
			UNION ALL SELECT CONCAT( 'post ', ID, ' record' ), CONCAT_WS( ' | ', post_status, post_name, post_title, post_excerpt ) FROM $wpdb->posts WHERE post_type IN ('post', 'page', 'attachment')
			UNION ALL SELECT CONCAT( 'post ', post_id, ' ', meta_key ), meta_value FROM $wpdb->postmeta WHERE meta_key NOT REGEXP 'honeill|^_wp_old_slug$'
			UNION ALL SELECT CONCAT( 'term ', term_id, ' ', meta_key ), meta_value FROM $wpdb->termmeta
			UNION ALL SELECT CONCAT( 'user ', user_id, ' ', meta_key ), meta_value FROM $wpdb->usermeta WHERE meta_key NOT LIKE '%honeill%' AND meta_key <> 'session_tokens'
			UNION ALL SELECT CONCAT( 'option ', option_name ), option_value FROM $wpdb->options WHERE option_name NOT REGEXP '^_|honeill|^cron$|^finished_|^recovery_'
		", ARRAY_N );
		echo wp_json_encode( array_column( $rows, 1, 0 ) );
	` ) );
	for ( const entry of fs.readdirSync( uploads, { recursive: true, withFileTypes: true } ) ) {
		const held = path.relative( uploads, entry.parentPath ).startsWith( 'honeill-mdm-quarantine-' );
		if ( entry.isFile() && ! ( held && [ '.htaccess', 'index.html' ].includes( entry.name ) ) ) {
			rows[ ( held ? 'held ' : 'file ' ) + entry.name ] = crypto.createHash( 'sha256' ).update( fs.readFileSync( path.join( entry.parentPath, entry.name ) ) ).digest( 'hex' );
		}
	}
	return rows;
}

/** What differs between two looks at the site: { what: [ before, after ] }. */
function changes( before, after ) {
	const changed = Object.keys( { ...before, ...after } ).filter( ( what ) => before[ what ] !== after[ what ] );
	return Object.fromEntries( changed.map( ( what ) => [ what, [ before[ what ], after[ what ] ] ] ) );
}

/**
 * What else changed while these images were taken out of the library. For each of them: its record has to be in the
 * bin with no file on it, and every file it had has to be out of the folder and held in quarantine, byte for byte.
 */
function changesBesides( gone, before, after ) {
	const changed = changes( before, after );
	for ( const { name, id } of gone ) {
		const files = Object.keys( before ).filter( ( file ) => new RegExp( `^file ${ name }(-\\d+x\\d+|-scaled)?\\.jpg$` ).test( file ) );
		expect( files.length, 'files of ' + name ).toBeGreaterThan( 4 );
		for ( const file of files ) {
			const held = file.replace( 'file', 'held' );
			expect( [ after[ file ], after[ held ] ], file + ' in uploads, and in quarantine' ).toEqual( [ undefined, before[ file ] ] );
			delete changed[ file ];
			delete changed[ held ];
		}
		expect( after[ `post ${ id } record` ], name ).toMatch( /^trash / );
		expect( after[ `post ${ id } _wp_attached_file` ], name ).toBeUndefined();
		Object.keys( changed ).filter( ( what ) => what.startsWith( `post ${ id } ` ) ).forEach( ( what ) => delete changed[ what ] );
	}
	return changed;
}

/** What each place that shows an image holds, when this is the image: one in every table a merge has to search. */
const places = ( id, image, number ) => ( {
	[ `post ${ id } content` ]: content( image, number ),
	[ `post ${ id } _thumbnail_id` ]: String( image.id ),
	'term 1 thumbnail_id': String( image.id ),
	'user 1 banner': `a:1:{s:3:"url";s:${ image.url.length }:"${ image.url }";}`,
	'option site_icon': String( image.id ),
} );

/** Shows an image in all of those places, and returns the page's ID. */
function useEverywhere( image ) {
	const id = addPage( image.name, content( image, image.id ) );
	wp( 'eval', `
		set_post_thumbnail( ${ id }, ${ image.id } );
		update_term_meta( 1, 'thumbnail_id', ${ image.id } );
		update_user_meta( 1, 'banner', array( 'url' => '${ image.url }' ) );
		update_option( 'site_icon', ${ image.id } );
	` );
	return id;
}

/** Waits until the plugin says this. */
const says = ( page, words ) => expect( page.locator( '.honeill-mdm-wrap .notice' ).filter( { hasText: words } ) ).toBeInViewport();
/** The first row of a table that says this. */
const row = ( page, words ) => page.getByRole( 'row' ).filter( { hasText: words } ).first();

/** Presses a button and says yes to the question it asks. */
async function agree( page, button, question ) {
	// The page's script asks the question: on a slow machine the button is there before it is.
	await expect( button ).toBeVisible();
	await page.waitForLoadState();
	await button.click();
	const dialog = page.getByRole( 'dialog', { name: 'Please confirm' } );
	await expect( dialog ).toContainText( question );
	await dialog.getByRole( 'button', { name: 'Yes, go ahead' } ).click();
}

/** A new site is in Safe mode; most of these journeys are for one that has chosen quarantine. */
const chooseQuarantine = () => wp( 'option', 'update', 'honeill_mdm_delete_mode', 'delete' );

test.beforeAll( async ( { request } ) => {
	await request.get( '/' ); // WordPress stores a few things of its own on the first visit
	// WordPress has settings that hold a number under a name like an image's (thumbnail_size_w: 150), and the plugin takes
	// that for a use of the image with that ID. No image here gets one of those by chance.
	wp( 'eval', 'global $wpdb; $wpdb->query( "ALTER TABLE $wpdb->posts AUTO_INCREMENT = 5000" );' );
} );

test.beforeEach( async ( { page } ) => {
	// Each journey has the site to itself.
	wp( 'eval', `
		foreach ( get_posts( array( 'post_type' => array( 'attachment', 'page' ), 'post_status' => array( 'inherit', 'publish', 'trash' ), 'numberposts' => -1 ) ) as $post ) {
			wp_delete_post( $post->ID, true );
		}
	` );
	await signIn( page, 'administrator' );
} );

test( 'a new install finds the copies in a library it has never seen, and Safe mode moves the pages without taking a file', async ( { page, browser } ) => {
	wp( 'plugin', 'uninstall', plugin.slug, '--deactivate', '--skip-delete' );
	const [ kept, copy ] = await upload( page, [ 'harbour', 'harbour-copy' ] );
	await upload( page, [ 'lighthouse' ] );
	const id = addPage( 'Harbour', content( copy, copy.id ) );
	wp( 'plugin', 'activate', plugin.slug );

	await page.goto( tab( 'exact' ) );
	await expect( page.locator( '.honeill-mdm-scan-count' ) ).toHaveText( 'Indexed 0 of 3 images' );
	await page.getByRole( 'button', { name: 'Scan all remaining' } ).click();
	await says( page, 'Finished. Everything has been checked.' );
	await expect( page.locator( '.honeill-mdm-group' ) ).toHaveCount( 1 );

	// The copy is the one in use, so it is suggested. The owner would rather keep the first.
	const before = site();
	const group = page.getByRole( 'region', { name: 'Exact copies of harbour-copy.jpg' } );
	await group.getByLabel( 'Set as master: harbour.jpg' ).check();
	await group.getByLabel( 'Merge this copy (its file stays): harbour-copy.jpg' ).check();
	await agree( page, group.getByRole( 'button', { name: 'Merge ticked copies' } ), 'Safe mode is on: references are repointed and no file is removed.' );
	await says( page, 'References for 1 file were repointed to the master. Files were kept. 1 reference was updated.' );

	expect( changes( before, site() ) ).toEqual( { [ `post ${ id } content` ]: [ content( copy, copy.id ), content( kept, copy.id ) ] } );
	expect( await seen( browser, id ) ).toEqual( [ kept.medium, kept.thumbnail ] );
} );

test( 'a merge to quarantine moves every kind of reference and takes the copy away, and Undo puts back every byte', async ( { page, browser } ) => {
	await page.goto( tab( 'settings' ) );
	await page.getByLabel( 'Repoint references, then move the duplicates to quarantine.' ).check();
	await page.getByRole( 'button', { name: 'Save Settings' } ).click();
	await says( page, 'Settings saved.' );

	// Photographs big enough for WordPress to keep the original beside a scaled-down copy, and one with a name like theirs.
	const [ kept, copy ] = await upload( page, [ 'market', 'market-copy' ], { width: 3000, height: 2000 } );
	const [ other ] = await upload( page, [ 'market-copy-old' ] );
	addPage( 'Market', content( kept, copy.id ) );
	addPage( 'Old market', content( other, copy.id ) );
	const id = useEverywhere( copy );
	const before = site();
	const looks = await seen( browser, id );

	await page.goto( tab( 'exact' ) );
	const group = page.getByRole( 'region', { name: 'Exact copies of market-scaled.jpg' } );
	await group.getByRole( 'button', { name: 'Tick all other copies' } ).click();
	await group.getByRole( 'button', { name: 'Preview' } ).click();
	await expect( group.locator( '.honeill-mdm-preview' ) ).toContainText( 'market-copy-300x200.jpg' );
	await group.getByRole( 'button', { name: 'Merge ticked copies' } ).click();
	await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Cancel' } ).click();
	expect( site(), 'a preview, or a question answered with Cancel, changes nothing' ).toEqual( before );
	await agree( page, group.getByRole( 'button', { name: 'Merge ticked copies' } ), 'then the copies go to quarantine.' );
	await says( page, '1 duplicate was merged and moved to quarantine. 5 references were updated.' );

	expect( changesBesides( [ copy ], before, site() ) ).toEqual( changes( places( id, copy, copy.id ), places( id, kept, copy.id ) ) );
	expect( await seen( browser, id ) ).toEqual( looks.map( ( address ) => address.replace( 'market-copy', 'market' ) ) );

	await page.goto( tab( 'log' ) );
	const entry = row( page, '1 copy merged into market-scaled.jpg' );
	await expect( entry ).toContainText( 'In quarantine until' );
	await agree( page, entry.getByRole( 'button', { name: 'Undo' } ), 'Undo this clean-up?' );
	await says( page, 'Undone. 1 attachment is back in the media library with its files. 5 places were put back as they were.' );
	await expect( entry ).toContainText( 'Undone' );
	expect( site() ).toEqual( before );
	expect( await seen( browser, id ) ).toEqual( looks );
} );

test( 'Undo puts back a page and a field that a merge by an earlier version left empty', async ( { page } ) => {
	chooseQuarantine();
	const [ kept, copy ] = await upload( page, [ 'bell', 'bell-copy' ] );
	addPage( 'Bell', content( kept, copy.id ) );
	const id = useEverywhere( copy );
	const before = site();
	expect( wp( 'honeill-mdm', 'merge', '--exact', '--yes' ) ).toContain( '1 groups dealt with: 1 copies merged, 5 references repointed' );
	expect( changesBesides( [ copy ], before, site() ) ).toEqual( changes( places( id, copy, copy.id ), places( id, kept, copy.id ) ) );

	// Before 1.3.4 a merge could save an empty value over one it couldn't read to the end. What was there is only in the
	// log, beside the hash of what was saved instead. This turns two of the changes made above into two of those.
	wp( 'eval', `
		global $wpdb;
		$parts = $wpdb->prefix . 'honeill_mdm_cleanup_parts';
		foreach ( $wpdb->get_results( "SELECT id, place, data FROM $parts WHERE cleanup_id = ( SELECT MAX( cleanup_id ) FROM $parts ) AND place IN ('posts', 'usermeta:banner')" ) as $change ) {
			$data = unserialize( gzinflate( base64_decode( substr( $change->data, 1 ) ) ) );
			$data['hash'] = md5( '' );
			$wpdb->update( $parts, array( 'data' => 'z' . base64_encode( gzdeflate( serialize( $data ) ) ) ), array( 'id' => $change->id ) );
			if ( $change->place === 'posts' ) {
				$wpdb->update( $wpdb->posts, array( 'post_content' => '' ), array( 'ID' => $data['row'] ) );
			} else {
				$wpdb->update( $wpdb->usermeta, array( 'meta_value' => '' ), array( 'umeta_id' => $data['row'] ) );
			}
		}
	` );
	const emptied = site();
	expect( [ emptied[ `post ${ id } content` ], emptied[ 'user 1 banner' ] ] ).toEqual( [ '', '' ] );

	await page.goto( tab( 'log' ) );
	await page.getByRole( 'link', { name: '1 copy merged into bell.jpg' } ).first().click();
	await agree( page, page.getByRole( 'button', { name: 'Undo' } ), 'Undo this clean-up?' );
	await says( page, 'Undone. 1 attachment is back in the media library with its files. 5 places were put back as they were.' );
	expect( site() ).toEqual( before );
} );

test( 'Unused Media lists only what nothing uses, keeps what a page starts to show meanwhile, and a removal can be undone', async ( { page, browser } ) => {
	chooseQuarantine();
	const [ poster ] = await upload( page, [ 'poster' ] );
	const [ leftover ] = await upload( page, [ 'leftover' ] );
	const [ spare ] = await upload( page, [ 'spare' ] );
	addPage( 'Poster', content( poster, leftover.id ) );

	await page.goto( tab( 'unused' ) );
	await page.getByRole( 'button', { name: 'Check all remaining' } ).click();
	await says( page, 'Finished. Everything has been checked.' );
	// Nobody has pressed "Measure all" on the Overview tab yet: what is listed here is measured all the same.
	await expect( page.getByRole( 'heading', { name: /^2 unused attachments, using [1-9]/ } ) ).toBeVisible();
	await expect( row( page, 'poster.jpg' ) ).toHaveCount( 0 );
	await page.getByLabel( 'Select leftover.jpg' ).check();
	await page.getByLabel( 'Select spare.jpg' ).check();

	const id = addPage( 'Spare', content( spare, leftover.id ) );
	const before = site();
	await agree( page, page.getByRole( 'button', { name: 'Delete selected' } ), 'Delete 2 selected attachment(s)?' );
	await says( page, /1 unused attachment was moved to quarantine .+ 1 was kept because a reference to it was found\./ );
	await expect( page.getByText( 'No unused attachments found.' ) ).toBeVisible();
	expect( changesBesides( [ leftover ], before, site() ) ).toEqual( {} );
	expect( await seen( browser, id ) ).toEqual( [ spare.medium, spare.thumbnail ] );

	const last = page.locator( '.honeill-mdm-undo' );
	await expect( last ).toContainText( 'Last clean-up: leftover.jpg removed as unused' );
	await agree( page, last.getByRole( 'button', { name: 'Undo' } ), 'Undo this clean-up?' );
	await says( page, 'Undone. 1 attachment is back in the media library with its files.' );
	expect( site() ).toEqual( before );
} );

test( 'the space of unused media says when it is only a part of it', async ( { page } ) => {
	await upload( page, [ 'raft' ] );
	wp( 'eval', `for ( $i = 0; $i < 60; $i++ ) { wp_insert_attachment( array( 'post_title' => 'Tide table', 'post_mime_type' => 'application/pdf' ), "2020/01/tide-$i.pdf" ); }` );
	const note = page.getByRole( 'row', { name: /^Unused media / } ).getByText( 'Not everything has been measured yet' );
	wp( 'honeill-mdm', 'scan', '--usage' );
	await page.goto( tab( 'overview' ) );
	await expect( note ).toBeVisible();
	await page.goto( tab( 'unused' ) ); // the first 50 of them
	await expect( page.getByRole( 'heading', { name: /^61 unused attachments, using at least [1-9]/ } ) ).toBeVisible();
	wp( 'honeill-mdm', 'scan', '--disk' );
	await page.reload();
	await expect( page.getByRole( 'heading', { name: /^61 unused attachments, using [1-9]/ } ) ).toBeVisible();
	await page.goto( tab( 'overview' ) );
	await expect( page.getByRole( 'heading', { name: 'What could be freed' } ) ).toBeVisible();
	await expect( note ).toHaveCount( 0 );
} );

/** Whether the page's own request to the server is for this AJAX action. */
const asksFor = ( action ) => ( request ) => ( request.postData() || '' ).includes( action );

/** Presses "Merge all" on the Exact Duplicates tab, and returns the run's panel. */
async function mergeAll( page, groups ) {
	wp( 'eval', "delete_option( 'honeill_mdm_job' );" ); // a run that a failed test left unfinished would be in the way
	await page.goto( tab( 'exact' ) );
	await agree( page, page.getByRole( 'button', { name: `Merge all ${ groups } ${ groups === 1 ? 'group' : 'groups' } using suggested masters` } ), 'Merge every exact duplicate group, on every page?' );
	return page.locator( '.honeill-mdm-job' );
}

test( '"Merge all" goes through every group but an ignored one while its page is open, and the whole run can be undone', async ( { page, browser } ) => {
	chooseQuarantine();
	const [ kept, copy ] = await upload( page, [ 'mill', 'mill-copy' ], { width: 3000, height: 2000 } );
	const quays = await upload( page, [ 'quay', 'quay-used', 'quay-late' ] );
	await upload( page, [ 'twin', 'other-twin' ] );
	addPage( 'Mill', content( kept, copy.id ) );
	addPage( 'Quay', content( quays[ 1 ], copy.id ) );
	const id = useEverywhere( copy );
	const before = site();

	// Two images that are the same on purpose.
	await page.goto( tab( 'exact' ) );
	const twins = page.getByRole( 'region', { name: 'Exact copies of twin.jpg' } );
	await agree( page, twins.getByRole( 'button', { name: 'Ignore: these are not duplicates' } ), 'Ignore this group?' );
	await says( page, 'Group ignored' );

	const run = await mergeAll( page, 2 );
	await expect( run ).toContainText( 'Finished.' );
	await expect( run ).toContainText( /Groups merged: 2\. Copies moved to quarantine: 3 \(.+\)\. References repointed: 5\./ );
	expect( changesBesides( [ copy, quays[ 0 ], quays[ 2 ] ], before, site() ) ).toEqual( changes( places( id, copy, copy.id ), places( id, kept, copy.id ) ) );
	expect( await seen( browser, id ) ).toContain( kept.medium );

	await page.goto( tab( 'log' ) );
	await page.getByRole( 'link', { name: 'Part of a bulk action: show its run' } ).first().click();
	await agree( page, page.getByRole( 'button', { name: 'Undo all 2 clean-ups in this run that can still be undone' } ), 'Undo every clean-up in this run' );
	await expect( page.locator( '.honeill-mdm-log tbody tr' ).filter( { hasText: 'Undone' } ) ).toHaveCount( 2 );
	expect( site() ).toEqual( before );
} );

// A server so slow that taking one copy out uses up all the time a step has, on a site that nobody else visits: the way to
// have a run part-way through without thousands of images.
const slowServer = path.join( dir, 'site/wp-content/mu-plugins/slow-server.php' );
test.afterEach( () => fs.rmSync( slowServer, { force: true } ) );

test( 'a run paused part-way takes nothing until it is carried on, and then keeps a copy that a page has started to show', async ( { page, browser } ) => {
	chooseQuarantine();
	const [ fort, ...forts ] = await upload( page, [ 'fort', 'fort-2', 'fort-3', 'fort-4' ] );
	const [ gate, ...gates ] = await upload( page, [ 'gate', 'gate-2' ] );
	const copies = [ ...forts, ...gates ];
	addPage( 'Fort', content( fort, copies[ 0 ].id ) );
	addPage( 'Gate', content( gate, copies[ 0 ].id ) );
	const before = site();

	fs.writeFileSync( slowServer, `<?php
		define( 'DISABLE_WP_CRON', true );
		add_action( 'trashed_post', static function () {
			sleep( ( new ReflectionClassConstant( 'Honeill_MDM', 'MERGE_TIME_BUDGET' ) )->getValue() );
		} );
	` );
	const run = await mergeAll( page, 2 );
	// Pressed while the first step sleeps: sooner, and it could pause the run before anything has gone.
	await expect.poll( () => wp( 'eval', "echo wp_count_attachments()->trash ?? 0;" ), 'a copy has gone' ).not.toBe( '0' );
	await run.getByRole( 'button', { name: 'Pause' } ).click();
	await expect( run ).toContainText( 'Paused.' );
	const paused = site();
	const gone = copies.filter( ( { id } ) => paused[ `post ${ id } record` ].startsWith( 'trash' ) );
	const [ shown, ...rest ] = copies.filter( ( copy ) => ! gone.includes( copy ) );
	expect( [ gone.length > 0, rest.length > 0 ], 'some copies have gone and some have not' ).toEqual( [ true, true ] );
	expect( changesBesides( gone, before, paused ) ).toEqual( {} );

	// A visit from WP-Cron that was already on its way does nothing, nor does opening the page again.
	expect( wp( 'eval', "echo (int) wp_next_scheduled( 'honeill_mdm_job_step' ); do_action( 'honeill_mdm_job_step' );" ) ).toBe( '0' );
	await page.reload();
	await expect( run ).toContainText( 'Paused.' );
	expect( site() ).toEqual( paused );

	// What it has done can't be undone before it has finished, and the log says so.
	await page.goto( tab( 'log' ) );
	await page.getByRole( 'checkbox', { name: /^Tick: / } ).first().check();
	await agree( page, page.getByRole( 'button', { name: 'Apply', exact: true } ), 'Do this to every ticked clean-up?' );
	await says( page, '1 couldn\'t be undone: A "Merge all" run hasn\'t finished.' );
	expect( site() ).toEqual( paused );
	await page.goto( tab( 'exact' ) );

	const id = addPage( 'Shown again', content( shown, copies[ 0 ].id ) );
	const resumed = site();
	fs.rmSync( slowServer );
	await run.getByRole( 'button', { name: 'Carry on' } ).click();
	await expect( run ).toContainText( 'Finished.' );
	await expect( run ).toContainText( /Groups merged: 2\. Copies moved to quarantine: 3 .+ 1 copy was kept because something may still show it/ );
	expect( changesBesides( rest, resumed, site() ) ).toEqual( {} );
	expect( await seen( browser, id ) ).toEqual( [ shown.medium, shown.thumbnail ] );
} );

test( 'a page saved while a run is at work keeps the picture it has just started to show', async ( { page, browser } ) => {
	chooseQuarantine();
	const [ fort, ...copies ] = await upload( page, [ 'fort', 'fort-2', 'fort-3', 'fort-4' ] );
	addPage( 'Fort', content( fort, copies[ 0 ].id ) );
	// The run has checked all three when the first of them goes. It then waits for as long as this file is there, and
	// somebody saves a page.
	fs.writeFileSync( slowServer, `<?php
		define( 'DISABLE_WP_CRON', true );
		add_action( 'trashed_post', static function () {
			for ( $i = 0; $i < 600 && file_exists( __FILE__ ); $i++ ) {
				usleep( 100000 );
				clearstatcache();
			}
		} );
	` );
	const run = await mergeAll( page, 1 );
	const gone = () => JSON.parse( wp( 'eval', `echo wp_json_encode( array_values( array_filter( array( ${ copies.map( ( { id } ) => id ) } ), static function ( $id ) { return get_post_status( $id ) === 'trash'; } ) ) );` ) );
	await expect.poll( async () => gone().length, 'a copy has gone' ).toBe( 1 );
	const shown = copies.find( ( { id } ) => ! gone().includes( id ) );
	const id = addPage( 'Just saved', content( shown, copies[ 0 ].id ) );
	fs.rmSync( slowServer );
	await expect( run ).toContainText( 'Finished.' );
	await expect( run ).toContainText( /Copies moved to quarantine: 2 .+ 1 copy was kept because something may still show it/ );
	expect( gone() ).not.toContain( shown.id );
	expect( await seen( browser, id ) ).toEqual( [ shown.medium, shown.thumbnail ] );
} );

test( 'a copy that a clean-up left half-way when its request died is back in the library later, and the clean-up can be undone', async ( { page, browser } ) => {
	chooseQuarantine();
	const [ kept, copy ] = await upload( page, [ 'wreck', 'wreck-copy' ] );
	addPage( 'Wreck', content( kept, copy.id ) );
	const id = useEverywhere( copy );
	const before = site();
	fs.writeFileSync( slowServer, "<?php add_action( 'wp_trash_post', static function () { exit; } );" );
	wp( 'honeill-mdm', 'merge', '--exact', '--yes' );
	fs.rmSync( slowServer );
	const half = site();
	expect( [ half[ 'file wreck-copy.jpg' ], half[ `post ${ copy.id } record` ] ], 'its files have gone, its record has not' ).toEqual( [ undefined, before[ `post ${ copy.id } record` ] ] );

	await page.goto( tab( 'overview' ) );
	expect( site(), 'the request could still be at work' ).toEqual( half );
	wp( 'eval', 'global $wpdb; $wpdb->query( "UPDATE {$wpdb->prefix}honeill_mdm_cleanups SET created = created - INTERVAL 20 MINUTE" );' );
	await page.goto( tab( 'overview' ) );
	expect( changes( before, site() ) ).toEqual( changes( places( id, copy, copy.id ), places( id, kept, copy.id ) ) );

	await page.goto( tab( 'log' ) );
	await agree( page, row( page, 'wreck.jpg' ).getByRole( 'button', { name: 'Undo' } ), 'Undo this clean-up?' );
	await says( page, 'Undone.' );
	expect( site() ).toEqual( before );
	expect( await seen( browser, id ) ).toContain( copy.medium );
} );

test( 'without the page\'s script, "Delete for good now" asks on a page of its own', async ( { page, browser } ) => {
	chooseQuarantine();
	await upload( page, [ 'lock', 'lock-copy' ] );
	wp( 'honeill-mdm', 'merge', '--exact', '--yes' );
	// One made in the last minute is left alone.
	wp( 'eval', 'global $wpdb; $wpdb->query( "UPDATE {$wpdb->prefix}honeill_mdm_cleanups SET created = created - INTERVAL 2 MINUTE" );' );
	const before = site();
	const plain = await browser.newPage( { baseURL: url, javaScriptEnabled: false } );
	await signIn( plain, 'administrator' );
	const entry = row( plain, '1 copy merged into lock.jpg' );
	for ( const answer of [ 'Cancel', 'Yes, go ahead' ] ) {
		await plain.goto( tab( 'log' ) );
		await entry.getByRole( 'button', { name: 'Delete for good now' } ).click();
		await expect( plain.locator( 'body' ) ).toContainText( 'Delete what this clean-up put in quarantine for good, now? This cannot be undone.' );
		expect( site(), 'nothing goes while it asks' ).toEqual( before );
		await plain.getByText( answer, { exact: true } ).click();
	}
	await expect( entry ).toContainText( 'Deleted for good' );
	await plain.close();
} );

test( 'in a low window what a merge did is in view, and nothing on the page is behind the times', async ( { page } ) => {
	chooseQuarantine();
	for ( const name of [ 'ferry', 'crane', 'winch' ] ) {
		await upload( page, [ name, name + '-copy' ] );
	}
	wp( 'honeill-mdm', 'scan', '--exact' );
	await page.setViewportSize( { width: 1280, height: 420 } );
	const summary = page.locator( '.honeill-mdm-summary' );
	const all = page.getByRole( 'button', { name: /^Merge all / } );
	const last = page.locator( '.honeill-mdm-undo' );
	const mergeOne = async () => {
		const group = page.getByRole( 'region', { name: /^Exact copies of / } ).last();
		await group.getByRole( 'button', { name: 'Tick all other copies' } ).click();
		await agree( page, group.getByRole( 'button', { name: 'Merge ticked copies' } ), 'then the copies go to quarantine.' );
		await says( page, '1 duplicate was merged and moved to quarantine.' );
	};

	await page.goto( tab( 'exact' ) );
	await expect( summary ).toHaveText( 'Groups found: 3. Showing 1–3.' );
	await mergeOne();
	await expect( summary ).toHaveText( 'Groups found: 2.' );
	await expect( all ).toHaveText( 'Merge all 2 groups using suggested masters' );

	await page.reload();
	await expect( last ).toContainText( 'Last clean-up: 1 copy merged into ' );
	await mergeOne();
	await expect( last, 'its button would undo the clean-up before this one' ).toHaveCount( 0 );
	await expect( summary ).toHaveText( 'Groups found: 1.' );
	await expect( all, 'one group has a button of its own' ).toHaveCount( 0 );
} );

test( 'an image that only WordPress\'s old Links screen shows is neither merged away nor called unused', async ( { page } ) => {
	chooseQuarantine();
	const [ kept, copy ] = await upload( page, [ 'badge', 'badge-copy' ] );
	const [ button ] = await upload( page, [ 'button' ] );
	addPage( 'Badge', content( kept, copy.id ) );
	const link = wp( 'eval', `
		update_option( 'link_manager_enabled', 1 );
		require_once ABSPATH . 'wp-admin/includes/bookmark.php';
		echo wp_insert_link( array( 'link_name' => 'Partner', 'link_url' => '${ copy.original }', 'link_image' => '${ button.medium }' ) );
	` );
	const before = site();
	wp( 'honeill-mdm', 'merge', '--exact', '--yes' );
	expect( changes( before, site() ) ).toEqual( {} );
	await page.goto( tab( 'unused' ) );
	await page.getByRole( 'button', { name: 'Check all remaining' } ).click();
	await says( page, 'Finished. Everything has been checked.' );
	await expect( page.getByRole( 'heading', { name: 'unused attachment' } ) ).toHaveCount( 0 );
	wp( 'eval', `wp_delete_link( ${ link } ); update_option( 'link_manager_enabled', 0 );` );
} );

test( 'what has had its time in quarantine is deleted for good, and nothing else with it', async ( { page } ) => {
	chooseQuarantine();
	const [ , old ] = await upload( page, [ 'pier', 'pier-copy' ] );
	await upload( page, [ 'dock', 'dock-copy' ] );
	wp( 'honeill-mdm', 'merge', '--exact', '--yes' );
	// Another picture takes the name that came free.
	const [ newcomer ] = await upload( page, [ 'pier-copy' ] );
	expect( newcomer.url ).toBe( old.url );
	const before = site();

	wp( 'eval', `
		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->prefix}honeill_mdm_cleanups SET created = created - INTERVAL 31 DAY, expires = expires - INTERVAL 31 DAY WHERE label = 'pier.jpg'" );
	` );
	wp( 'cron', 'event', 'run', 'honeill_mdm_prune' );
	const its = Object.keys( before ).filter( ( what ) => what.startsWith( `post ${ old.id } ` ) || what.startsWith( 'held pier-copy' ) );
	expect( its.length, 'its record and five files' ).toBeGreaterThan( 5 );
	expect( changes( before, site() ) ).toEqual( Object.fromEntries( its.map( ( what ) => [ what, [ before[ what ], undefined ] ] ) ) );

	await page.goto( tab( 'log' ) );
	await expect( row( page, '1 copy merged into pier.jpg' ) ).toContainText( 'Deleted for good' );
	await expect( row( page, '1 copy merged into pier.jpg' ).getByRole( 'button', { name: 'Undo' } ) ).toHaveCount( 0 );
	await expect( row( page, '1 copy merged into dock.jpg' ) ).toContainText( 'In quarantine until' );
} );

test( 'settings are kept', async ( { page } ) => {
	const fields = {
		'Visual match strictness': '9',
		'Scan batch size': '40',
		'Folders to leave out': '2019/03\nwoocommerce_uploads',
		'File types to leave out': 'bmp, svg',
		'Attachments to leave out': '999998, 999999',
		'Point out videos larger than': '80',
		'Keep removed files in quarantine for': '45',
		'Other addresses this site has had': 'staging.example.com',
	};
	const deep = page.getByLabel( 'Also scan term meta, user meta and comments when counting usage' );
	const quarantine = page.getByLabel( 'Repoint references, then move the duplicates to quarantine.' );

	await page.goto( tab( 'settings' ) );
	for ( const [ label, value ] of Object.entries( fields ) ) {
		await page.getByLabel( label ).fill( value );
	}
	await deep.check();
	await quarantine.check();
	// Saved, and saved again as they are.
	for ( let i = 0; i < 2; i++ ) {
		await page.getByRole( 'button', { name: 'Save Settings' } ).click();
		await says( page, 'Settings saved.' );
		await page.goto( tab( 'settings' ) );
		for ( const [ label, value ] of Object.entries( fields ) ) {
			await expect( page.getByLabel( label ) ).toHaveValue( value );
		}
		await expect( deep ).toBeChecked();
		await expect( quarantine ).toBeChecked();
	}
} );

test( 'imported thumbnails and stray files go, but not what an image or a page still needs, and come back', async ( { page } ) => {
	chooseQuarantine();
	await upload( page, [ 'oar', 'oar-copy' ] );
	wp( 'honeill-mdm', 'merge', '--exact', '--yes' );
	const [ boat ] = await upload( page, [ 'boat', 'boat-copy' ] );
	await upload( page, [ 'boat-small' ], { seed: 'boat', width: 600, height: 400 } );
	// What an import leaves behind: a size of an image with a record of its own, and files that have none.
	const folder = path.join( dir, 'site', path.dirname( new URL( boat.url ).pathname ) );
	const imported = wp( 'eval', `echo wp_insert_attachment( array( 'post_title' => 'boat-300x200', 'post_mime_type' => 'image/jpeg' ), '${ folder }/boat-300x200.jpg' );` );
	fs.copyFileSync( path.join( folder, 'boat.jpg' ), path.join( folder, 'stray.jpg' ) );
	fs.copyFileSync( path.join( folder, 'boat.jpg' ), path.join( folder, 'linked.jpg' ) );
	addPage( 'Linked', `<a href="${ boat.url.replace( 'boat', 'linked' ) }">The whole picture</a>` );
	const scan = () => wp( 'honeill-mdm', 'scan', '--exact', '--similar', '--thumbnails', '--disk', '--usage', '--folders', '--restart' );
	scan();
	const before = site();

	await page.goto( tab( 'similar' ) );
	await expect( page.getByRole( 'region', { name: 'Images similar to boat.jpg' } ) ).toContainText( 'Same image, different size' );

	await page.goto( tab( 'thumbnails' ) );
	const last = page.locator( '.honeill-mdm-undo' );
	await expect( last ).toContainText( 'Last clean-up: 1 copy merged into oar' );
	const family = page.getByRole( 'region', { name: 'Original: boat.jpg' } );
	await agree( page, family.getByRole( 'button', { name: 'Delete these records and the files nothing needs' } ), 'Files that the original still uses as its own resized copies are kept.' );
	await says( page, '1 thumbnail record was deleted. 0 files were moved to quarantine' );
	await expect( last ).toHaveCount( 0 );
	await expect( page.locator( '.honeill-mdm-bulk__intro' ) ).toHaveText( 'Regenerate missing image details first, then delete the thumbnail records.' );

	await page.goto( tab( 'disk' ) );
	const answer = page.waitForResponse( ( response ) => asksFor( 'honeill_mdm_disk_clean' )( response.request() ) );
	const reloaded = page.waitForEvent( 'load' );
	await agree( page, page.locator( '.honeill-mdm-step-form:has( [value="orphan"] )' ).getByRole( 'button', { name: 'Delete: 2 files' } ), 'Move these to quarantine: Media files nothing has on record' );
	expect( ( await ( await answer ).json() ).data.message ).toMatch( /^1 file moved to quarantine .+ 1 was left where it is because something on the site still links to it\./ );
	await reloaded;

	const after = site();
	expect( Object.keys( changes( before, after ) ).filter( ( what ) => ! what.startsWith( `post ${ imported } ` ) ).sort() ).toEqual( [ 'file stray.jpg', 'held stray.jpg' ] );
	expect( after[ `post ${ imported } record` ] ).toMatch( /^trash / );

	await page.goto( tab( 'log' ) );
	await row( page, 'stray.jpg removed (a file with no attachment)' ).getByLabel( 'Tick: ' ).check();
	await row( page, '1 imported thumbnail record of boat.jpg removed' ).getByLabel( 'Tick: ' ).check();
	await agree( page, page.getByRole( 'button', { name: 'Apply' } ), 'Do this to every ticked clean-up?' );
	await says( page, '2 clean-ups were undone.' );
	expect( site() ).toEqual( before );

	// The lists are full again for the specs that look at each screen.
	scan();
} );
