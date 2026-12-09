import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Browser, Page } from '@playwright/test';

/*
 * The fixture plugin (tests/e2e/fixtures/sekisho-e2e-fixture) loads a script, a font and a frame
 * from the other host name of the same server (localhost <-> 127.0.0.1) and calls eval().
 * Flow: observe as administrator → reports arrive → allow the script, fix the font, ignore the frame → reports from visitors on → enforce
 * → the script loads, eval and the frame are blocked and shown as blocked → roll back.
 */

const SEKISHO = '/wp-admin/tools.php?page=sekisho';

async function visitAsVisitor( browser: Browser, baseURL: string ) {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	const page = await context.newPage();
	const response = await page.goto( `${ baseURL }/` );
	await page.waitForLoadState( 'networkidle' );
	const headers = response?.headers() ?? {};
	const state = await page.evaluate( () => ( {
		script: ( window as any ).sekishoFixtureScript === true,
		evalRan: ( window as any ).sekishoFixtureEval === true,
		evalBlocked: ( window as any ).sekishoFixtureEvalBlocked === true,
	} ) );
	await context.close();
	return {
		...state,
		reportOnly: headers[ 'content-security-policy-report-only' ] ?? '',
	};
}

async function clickAndReload( page: Page, locator: ReturnType< Page[ 'locator' ] > ) {
	await Promise.all( [ page.waitForEvent( 'load' ), locator.click() ] );
}

function row( page: Page, directive: string, source: RegExp | string, older = false ) {
	const exact = typeof source === 'string' ? new RegExp( `^${ source }$` ) : source;
	// Reports against earlier revisions are in a separate table under "Older policies".
	const table = `.sekisho-sources[data-list="${ older ? 'older' : 'current' }"]`;
	return page
		.locator( `${ table } tbody tr` )
		.filter( { has: page.locator( 'td:nth-child(2) code', { hasText: directive } ) } )
		.filter( { has: page.locator( 'code.sekisho-source', { hasText: exact } ) } );
}

test.describe.configure( { mode: 'serial' } );

test.describe( 'Sekisho workflow', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		// The integration suite reinstalls the test site's database (theme "default", plugins off),
		// so set up the theme and both plugins here. The reinstall also ends every session, and
		// requestUtils keeps its own saved login (artifacts/storage-states): log in again first,
		// or the admin pages it reads answer with the login screen.
		await requestUtils.login();
		await requestUtils.setupRest();
		await requestUtils.activateTheme( 'twentytwentyfive' );
		await requestUtils.activatePlugin( 'sekisho-csp-monitor-and-manager' );
		await requestUtils.activatePlugin( 'sekisho-e2e-fixture' );
		// Decisions and reports of an earlier run would put sources in other lists.
		await requestUtils.rest( { path: '/sekisho-e2e/v1/reset', method: 'POST' } );
	} );

	test( 'observe, review, enforce, roll back', async ( { page, browser, baseURL } ) => {
		page.on( 'dialog', ( dialog ) => dialog.accept() );

		// Start from Off.
		await page.goto( `${ SEKISHO }` );
		const stop = page.getByRole( 'button', { name: 'Stop sending' } );
		if ( await stop.isVisible() ) {
			await clickAndReload( page, stop );
		}
		await page.getByRole( 'button', { name: 'Start observing with the starter policy' } ).click();
		await expect( page.locator( '.sekisho-stage' ) ).toHaveText( 'Observe' );

		// By default only logged-in administrators receive the Report-Only policy and report.
		const closed = await visitAsVisitor( browser, baseURL! );
		expect( closed.reportOnly ).toBe( '' );

		// The administrator's own page views report (with the key in the report address).
		const own = await page.goto( '/' );
		expect( own?.headers()[ 'content-security-policy-report-only' ] ).toContain( '&key=' );
		await page.waitForLoadState( 'networkidle' );

		// Reports arrive.
		await expect( async () => {
			// noise=1 also lists ignored sources, so a rerun on the same database still finds the frame.
			await page.goto( `${ SEKISHO }&tab=reports&noise=1` );
			await expect( row( page, 'script-src', /127\.0\.0\.1|localhost/ ) ).toHaveCount( 1 );
			await expect( row( page, 'font-src', /127\.0\.0\.1|localhost/ ) ).toHaveCount( 1 );
			await expect( row( page, 'frame-src', /127\.0\.0\.1|localhost/ ) ).toHaveCount( 1 );
			await expect( row( page, 'script-src', 'eval' ) ).toHaveCount( 1 );
		} ).toPass( { timeout: 30_000 } );

		// eval is attributed to the fixture plugin.
		await expect( row( page, 'script-src', 'eval' ) ).toContainText( 'Sekisho e2e fixture' );

		// Allow the script.
		const scriptRow = row( page, 'script-src', /127\.0\.0\.1|localhost/ );
		await scriptRow.locator( '.sekisho-note' ).fill( 'Fixture script' );
		await clickAndReload( page, scriptRow.getByRole( 'button', { name: /^Allow http/ } ) );

		// Fix the font, ignore the frame. The allow made a new revision, so their reports are now
		// under "Older policies"; decisions are per directive and source and can be made there.
		await page.goto( `${ SEKISHO }&tab=reports` );
		await page.locator( '.sekisho-older summary' ).click();
		await clickAndReload( page, row( page, 'font-src', /127\.0\.0\.1|localhost/, true ).getByRole( 'button', { name: 'Fix', exact: true } ) );
		await page.locator( '.sekisho-older summary' ).click();
		await clickAndReload( page, row( page, 'frame-src', /127\.0\.0\.1|localhost/, true ).getByRole( 'button', { name: 'Ignore', exact: true } ) );
		await expect( page.locator( '.sekisho-decision-fix' ).first() ).toBeVisible();

		// Reports from visitors too: in Report-Only mode nothing is blocked for them.
		await page.goto( SEKISHO );
		await page.locator( '#sekisho-visitor-hours' ).selectOption( '72' );
		await clickAndReload( page, page.getByRole( 'button', { name: 'Also collect reports from visitors' } ) );
		await expect( page.locator( '#wpbody-content' ) ).toContainText( /On until .+ \(3 days left\)/ );
		const observed = await visitAsVisitor( browser, baseURL! );
		expect( observed.reportOnly ).toContain( 'ctx=u' );
		expect( observed.reportOnly ).not.toContain( 'key=' );
		expect( observed.script ).toBe( true );
		expect( observed.evalRan ).toBe( true );

		// Enforce.
		await page.getByRole( 'button', { name: 'Enforce the candidate' } ).click();
		await expect( page.locator( '.sekisho-stage' ) ).toHaveText( 'Enforce' );

		// The allowed script loads; eval is blocked.
		const enforced = await visitAsVisitor( browser, baseURL! );
		expect( enforced.script ).toBe( true );
		expect( enforced.evalRan ).toBe( false );
		expect( enforced.evalBlocked ).toBe( true );

		// Blocked sources are shown as blocked for visitors.
		await expect( async () => {
			await page.goto( `${ SEKISHO }&tab=reports&status=blocked` );
			await expect( row( page, 'script-src', 'eval' ) ).toContainText( 'Blocked for visitors' );
		} ).toPass( { timeout: 30_000 } );
		await page.goto( `${ SEKISHO }&tab=reports&status=blocked&noise=1` );
		await expect( row( page, 'frame-src', /127\.0\.0\.1|localhost/ ) ).toContainText( 'Blocked for visitors' );

		// Roll back to the starter revision in the enforced slot: the script is blocked again.
		await page.goto( `${ SEKISHO }&tab=policy` );
		const first = page.locator( '.sekisho-revisions tbody tr' ).last();
		await clickAndReload( page, first.getByRole( 'button', { name: 'Enforce', exact: true } ) );
		const rolledBack = await visitAsVisitor( browser, baseURL! );
		expect( rolledBack.script ).toBe( false );

		// Off again.
		await page.goto( SEKISHO );
		await page.getByRole( 'button', { name: 'Stop sending' } ).click();
		await expect( page.locator( '.sekisho-stage' ) ).toHaveText( 'Off' );
	} );

	test( 'what administrators\' reports cannot show: page scan, key, Customizer', async ( { page, requestUtils } ) => {
		page.on( 'dialog', ( dialog ) => dialog.accept() );
		// The first test collected reports from visitors too; start again with administrators only.
		await requestUtils.rest( { path: '/sekisho-e2e/v1/reset', method: 'POST' } );
		await requestUtils.rest( { path: '/sekisho/v1/slots', method: 'POST', data: { action: 'observe' } } );

		// The administrator's page reports; the fixture's tracker is left out for administrators.
		const own = await page.goto( '/' );
		const firstKey = /[?&]key=([A-Za-z0-9]+)/.exec( own?.headers()[ 'content-security-policy-report-only' ] ?? '' )?.[ 1 ];
		expect( firstKey ).toBeTruthy();
		await page.waitForLoadState( 'networkidle' );
		expect( await page.content() ).not.toContain( 'tracker.invalid' );
		await expect( async () => {
			await page.goto( `${ SEKISHO }&tab=reports` );
			await expect( row( page, 'script-src', 'eval' ) ).toHaveCount( 1 );
		} ).toPass( { timeout: 30_000 } );
		await expect( page.locator( '#wpbody-content' ) ).not.toContainText( 'tracker.invalid' );
		// Every report comes from a logged-in user now, so that hint would say nothing.
		await expect( page.locator( '#wpbody-content' ) ).not.toContainText( 'Appears only for logged-in users' );
		await expect( page.locator( '#wpbody-content' ) ).toContainText( 'a comment or a post by someone else' );
		await expect( row( page, 'img-src', /gravatar\.com/ ) ).toContainText( 'The admin bar loads your avatar' );

		// The self-check reads the page as a visitor and finds the tracker and the frame.
		await page.goto( SEKISHO );
		await clickAndReload( page, page.getByRole( 'button', { name: 'Run the self-check' } ) );
		const check = page.locator( '.sekisho-check' );
		await expect( check ).toContainText( 'The page loads what the policy does not allow' );
		await expect( check ).toContainText( 'img-src https://tracker.invalid' );
		await expect( check ).toContainText( /frame-src http:\/\/(127\.0\.0\.1|localhost):\d+/ );
		await expect( check ).not.toContainText( 'could not be fetched' );
		await expect( check ).not.toContainText( 'header is missing' );

		// A new key replaces the old one.
		await clickAndReload( page, page.getByRole( 'button', { name: 'Make a new key' } ) );
		const again = await page.goto( '/' );
		const secondKey = /[?&]key=([A-Za-z0-9]+)/.exec( again?.headers()[ 'content-security-policy-report-only' ] ?? '' )?.[ 1 ];
		expect( secondKey ).toBeTruthy();
		expect( secondKey ).not.toBe( firstKey );

		// The Customizer preview gets no policy, and the Customizer itself loads its preview.
		const preview = await page.goto( '/?customize_changeset_uuid=6f1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d' );
		expect( preview?.headers()[ 'content-security-policy-report-only' ] ?? '' ).toBe( '' );
		expect( preview?.headers()[ 'content-security-policy' ] ?? '' ).not.toContain( 'sekisho-report' );

		await requestUtils.rest( { path: '/sekisho/v1/slots', method: 'POST', data: { action: 'off' } } );
	} );

	test( 'the policy is not sent on admin screens', async ( { page, requestUtils } ) => {
		await requestUtils.rest( { path: '/sekisho/v1/slots', method: 'POST', data: { action: 'observe' } } );
		const front = await page.goto( '/' );
		expect( front?.headers()[ 'content-security-policy-report-only' ] ).toContain( 'sekisho-report=1' );

		// WordPress itself may send its own frame-ancestors policy on admin screens; Sekisho's
		// policies are recognised by their report URL.
		const admin = await page.goto( '/wp-admin/' );
		expect( admin?.headers()[ 'content-security-policy' ] ?? '' ).not.toContain( 'sekisho-report' );
		expect( admin?.headers()[ 'content-security-policy-report-only' ] ?? '' ).not.toContain( 'sekisho-report' );

		await requestUtils.rest( { path: '/sekisho/v1/slots', method: 'POST', data: { action: 'off' } } );
	} );
} );
