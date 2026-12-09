import { test as setup, expect } from '@wordpress/e2e-test-utils-playwright';

const authFile = 'tests/e2e/.auth/user.json';

setup( 'authenticate', async ( { page, baseURL } ) => {
	await page.goto( `${ baseURL }/wp-login.php` );
	// The login screen moves the focus by script shortly after it loads; wait for that, or
	// what is typed can land in the wrong field.
	await page.waitForLoadState( 'networkidle' );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'password' );
	await expect( page.locator( '#user_login' ) ).toHaveValue( 'admin' );
	await page.click( '#wp-submit' );
	await expect( page.locator( 'body.wp-admin' ) ).toBeVisible();
	await page.context().storageState( { path: authFile } );
} );
