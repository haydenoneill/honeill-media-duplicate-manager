// Each of the plugin's screens, in each state plugin.json lists for it: it opens, shows no error, passes automated
// accessibility checks, can be used from the keyboard and fits a small screen. The same file in every HONeill plugin:
// what differs is in plugin.json.
const AxeBuilder = require( '@axe-core/playwright' ).default;
const { test, expect, plugin, wp, phpErrorText, signIn } = require( '../support/site' );

// WordPress's own menu and toolbar are outside #wpbody-content; "within" narrows a screen to the plugin's part of it.
const partOf = ( screen ) => screen.within || '#wpbody-content';

/** Opens a screen for checking, with every collapsed section in the plugin's part of it open: what is in there counts too. */
async function open( page, screen ) {
	const response = await page.goto( screen.path );
	await page.waitForLoadState( 'networkidle' );
	await page.locator( partOf( screen ) ).locator( 'details:not([open])' ).evaluateAll( ( sections ) => sections.forEach( ( section ) => ( section.open = true ) ) );
	return response;
}

/** Whether plugin.json records this element as a known exception to a rule: each one names its finding. */
const excepted = ( page, rule, selector ) =>
	page.evaluate(
		( [ exceptions, target ] ) => {
			const element = document.querySelector( target );
			return !! element && exceptions.some( ( exception ) => element.matches( exception.selector ) );
		},
		[ plugin.accessibilityExceptions.filter( ( exception ) => exception.rule === rule ), selector ]
	);

/**
 * Runs in the page. Notes every control in one part of the screen and how it looks at rest, then puts the focus
 * just before the first one. After each press of Tab, step() notes where the focus went and how that control
 * looks now: a visible outline, or a shadow, border or background that changed, counts as showing the focus.
 */
function watchFocus( part ) {
	const root = document.querySelector( part );
	// WordPress puts the focus in some fields itself as a screen opens.
	document.activeElement.blur();
	const look = ( element ) => {
		const style = getComputedStyle( element );
		const outlined = style.outlineStyle !== 'none' && parseFloat( style.outlineWidth ) > 0 && ! /^(transparent|rgba\(.*, 0\))$/.test( style.outlineColor );
		return [ outlined ? 'outline' : '', style.boxShadow, style.borderTopColor, style.borderRightColor, style.borderBottomColor, style.borderLeftColor, style.backgroundColor ].join( ' | ' );
	};
	const controls = [ ...root.querySelectorAll( 'a[href], button, input:not([type="hidden"]), select, textarea, summary, [tabindex]:not([tabindex="-1"])' ) ]
		.filter( ( element ) => ! element.matches( ':disabled' ) && element.checkVisibility( { visibilityProperty: true } ) )
		.map( ( element, index ) => {
			element.setAttribute( 'data-honeill-e2e', index );
			return { element, atRest: look( element ), reached: false, shown: false };
		} );
	const start = document.createElement( 'span' );
	start.tabIndex = 0;
	root.prepend( start );
	start.focus();

	window.honeillE2e = {
		step() {
			const focused = document.activeElement;
			if ( focused === start || ! root.contains( focused ) ) {
				return false;
			}
			const control = controls.find( ( item ) => item.element === focused );
			if ( control ) {
				// Once is enough: a date field keeps the focus while Tab moves through its parts, and the browser
				// draws the ring on its calendar button itself.
				const now = look( focused );
				control.reached = true;
				control.shown = control.shown || now.startsWith( 'outline' ) || now !== control.atRest;
			}
			return true;
		},
		result() {
			// Tab stops once in a group of radio buttons; the arrow keys move within it.
			const inReachedGroup = ( { element } ) => element.type === 'radio' && controls.some( ( other ) => other.reached && other.element.type === 'radio' && other.element.name === element.name && other.element.form === element.form );
			const name = ( { element } ) => `[data-honeill-e2e="${ element.getAttribute( 'data-honeill-e2e' ) }"]`;
			const describe = ( { element } ) => ( element.id ? '#' + element.id : element.tagName.toLowerCase() + ( element.name ? `[name="${ element.name }"]` : '' ) ) + ' "' + ( element.innerText || element.value || '' ).trim().slice( 0, 40 ) + '"';
			return {
				unreached: controls.filter( ( control ) => ! control.reached && ! inReachedGroup( control ) ).map( ( control ) => [ name( control ), describe( control ) ] ),
				unmarked: controls.filter( ( control ) => control.reached && ! control.shown ).map( ( control ) => [ name( control ), describe( control ) ] ),
			};
		},
	};
	return controls.length;
}

// Without an entry in the log, the Diagnostics tab has no table, no text for support and no buttons to check.
test.beforeAll( () => {
	wp( 'eval', `${ plugin.prefix }_Logger::error( 'e2e', 'An example of a problem.', array( 'tries' => 2 ) );` );
} );

/**
 * Every screen as it opens, then once in each of its "states": a screen that looks different when there is
 * something to show, a job running, an error or an empty list is checked that way too. A state's "setup" is PHP that
 * WP-CLI runs before each test, and its "undo" PHP that puts the site back after it: the page itself can move a state
 * on (a job finishing while it is open), so each test starts from the state afresh.
 */
const views = plugin.screens.flatMap( ( screen ) => [ screen, ...( screen.states || [] ).map( ( state ) => ( { ...screen, ...state, name: `${ screen.name }: ${ state.name }` } ) ) ] );

for ( const screen of views ) {
	test.describe( screen.name, () => {
		if ( screen.setup ) {
			test.beforeEach( () => wp( 'eval', screen.setup ) );
		}
		if ( screen.undo ) {
			test.afterEach( () => wp( 'eval', screen.undo ) );
		}
		test.beforeEach( async ( { page } ) => {
			await signIn( page, 'administrator' );
		} );

		test( 'opens with one h1, no error on the page or in the console, and no accessibility violation', async ( { page } ) => {
			const problems = [];
			page.on( 'console', ( message ) => message.type() === 'error' && problems.push( 'console: ' + message.text() ) );
			page.on( 'pageerror', ( error ) => problems.push( 'script: ' + error.message ) );

			const response = await open( page, screen );
			expect( response.status() ).toBe( 200 );
			await expect( page.locator( partOf( screen ) ) ).toHaveCount( 1 );
			if ( ! screen.within ) {
				// The plugin's own screen. One of WordPress's screens has whatever headings WordPress gives it.
				await expect( page.locator( 'h1' ) ).toHaveCount( 1 );
			}
			expect( await page.locator( 'body' ).innerText() ).not.toMatch( phpErrorText );

			// WCAG 2.0, 2.1 and 2.2, levels A and AA, as far as axe can judge them.
			const { violations } = await new AxeBuilder( { page } ).include( partOf( screen ) ).withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ] ).analyze();
			for ( const violation of violations ) {
				const criteria = violation.tags.filter( ( tag ) => /^wcag\d{3,}$/.test( tag ) ).map( ( tag ) => tag.slice( 4 ).split( '' ).join( '.' ) ).join( ', ' );
				for ( const node of violation.nodes ) {
					if ( ! ( await excepted( page, violation.id, node.target.join( ' ' ) ) ) ) {
						problems.push( `accessibility: ${ violation.id } (WCAG ${ criteria }) at ${ node.target.join( ' ' ) }: ${ violation.help }. ${ node.failureSummary.replace( /\s+/g, ' ' ) }` );
					}
				}
			}

			expect( problems ).toEqual( [] );
		} );

		test( 'every control can be reached with Tab and shows where the focus is', async ( { page } ) => {
			await open( page, screen );
			// A control is judged once it has settled, not part-way through a transition.
			await page.addStyleTag( { content: '*, *::before, *::after { transition: none !important; animation: none !important; }' } );

			const controls = await page.evaluate( watchFocus, partOf( screen ) );
			// A date field takes a press of Tab for each of its parts, so allow several presses a control.
			for ( let presses = 0; presses < controls * 5 + 20; presses++ ) {
				await page.keyboard.press( 'Tab' );
				if ( ! ( await page.evaluate( () => window.honeillE2e.step() ) ) ) {
					break;
				}
			}
			const result = await page.evaluate( () => window.honeillE2e.result() );

			const problems = [];
			for ( const [ kind, rule ] of [ [ 'unreached', 'keyboard' ], [ 'unmarked', 'focus-visible' ] ] ) {
				for ( const [ selector, description ] of result[ kind ] ) {
					if ( ! ( await excepted( page, rule, selector ) ) ) {
						problems.push( `${ rule }: ${ description }` );
					}
				}
			}
			expect( problems, 'keyboard: Tab never reached it. focus-visible: nothing about it changed when it had the focus.' ).toEqual( [] );
		} );

		test( 'fits a small phone, or a window zoomed in to 400 per cent, without scrolling sideways', async ( { page } ) => {
			await page.setViewportSize( { width: 320, height: 640 } );
			await open( page, screen );
			expect( await page.evaluate( () => document.documentElement.scrollWidth ) ).toBeLessThanOrEqual( 320 );
		} );
	} );
}
