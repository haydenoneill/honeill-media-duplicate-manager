// Browser smoke tests on a real WordPress. The same file in every HONeill plugin: what differs is in plugin.json.
const { defineConfig, devices } = require( '@playwright/test' );
const { url } = require( './support/site' );

module.exports = defineConfig( {
	testDir: './specs',
	// One test at a time, in file order: the tests share one WordPress, and the last file uninstalls the plugin.
	workers: 1,
	fullyParallel: false,
	forbidOnly: !! process.env.CI,
	// Generous on purpose: a shared or busy machine can stall a browser for a minute.
	timeout: 300000,
	expect: { timeout: 60000 },
	reporter: process.env.CI ? [ [ 'github' ], [ 'list' ], [ 'html', { open: 'never' } ] ] : [ [ 'list' ] ],
	use: {
		baseURL: url,
		navigationTimeout: 120000,
		actionTimeout: 60000,
		trace: 'retain-on-failure',
	},
	projects: [ { name: 'chromium', use: { ...devices[ 'Desktop Chrome' ] } } ],
	// boot.sh builds the site afresh for every run and serves it until Playwright stops it. While writing a test, run
	// boot.sh yourself and set WP_E2E_REUSE=1: the tests then use that site, as often as you like.
	webServer: {
		command: 'bash boot.sh',
		url: url + '/wp-login.php',
		reuseExistingServer: !! process.env.WP_E2E_REUSE,
		timeout: 300000,
		stdout: 'pipe',
	},
} );
