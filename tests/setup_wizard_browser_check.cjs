/*
 * Setup wizard: what it says about the key, the check and the model list.
 * Needs a site whose Setup was never finished.
 * The two provider routes are answered here, so nothing is sent or saved.
 *
 * WSAISA_BASE_URL, WSAISA_BROWSER_USER and WSAISA_BROWSER_PASSWORD as in the other checks.
 */
'use strict';
const { chromium } = require( 'playwright' );

const baseUrl = ( process.env.WSAISA_BASE_URL || 'http://127.0.0.1/wp' ).replace( /\/$/, '' );
let failed = 0;
function check( ok, name, detail ) {
	console.log( ( ok ? 'PASS ' : 'FAIL ' ) + name + ( ok || detail === undefined ? '' : ' — ' + JSON.stringify( detail ) ) );
	if ( ! ok ) { failed++; }
}

( async () => {
	const browser = await chromium.launch();
	const page = await browser.newPage();
	page.setDefaultTimeout( 10000 );
	const sent = [];
	let test = { ok: true };
	let models = [];
	const answer = ( route, body, status = 200 ) => route.fulfill( { status, contentType: 'application/json', body: JSON.stringify( body ) } );
	try {
		await page.goto( baseUrl + '/wp-login.php' );
		await page.fill( '#user_login', process.env.WSAISA_BROWSER_USER || '' );
		await page.fill( '#user_pass', process.env.WSAISA_BROWSER_PASSWORD || '' );
		await Promise.all( [ page.waitForURL( /wp-admin/ ), page.click( '#wp-submit' ) ] );
		await page.route( /provider(\/|%2F)test/, ( route ) => { sent.push( route.request().postDataJSON() ); return answer( route, test, test.ok ? 200 : 400 ); } );
		await page.route( /provider(\/|%2F)models/, ( route ) => answer( route, { ok: true, models } ) );

		const open = () => page.goto( baseUrl + '/wp-admin/admin.php?page=wsaisa-setup' );
		const next = () => page.click( '[data-sp-setup-next]' );
		const back = () => page.click( '[data-sp-setup-back]' );
		const service = async ( key ) => {
			const card = page.locator( '[data-sp-provider-card][data-provider="' + key + '"]' );
			if ( ! await card.isVisible() ) { await page.click( '[data-sp-provider-toggle-label]' ); }
			await card.click();
		};
		const text = ( selector ) => page.locator( selector ).innerText();
		const stages = () => page.locator( '[data-sp-setup-checklist]' ).evaluate( ( node ) => Array.from( node.children ).map( ( row ) => row.className ) );

		await open();
		await next();
		const cards = () => page.locator( '[data-sp-provider-card]:visible' ).count();
		const few = await cards();
		await page.click( '[data-sp-provider-toggle-label]' );
		check( few > 0 && few < await cards(), 'the popular services are shown first, and "See all" shows more', few );
		await page.click( '[data-sp-provider-toggle-label]' );
		check( await page.locator( '#sp-provider' ).inputValue() === '' && await page.locator( '[data-sp-provider-card].is-selected' ).count() === 0, 'no service is chosen beforehand' );
		check( await page.locator( '[data-sp-setup-next]' ).getAttribute( 'aria-disabled' ) === 'true', 'Continue waits for a service' );

		// A key typed for one service never reaches another.
		await service( 'aimlapi' );
		await next();
		await page.fill( '#sp-api-key', 'typed-for-aiml' );
		await back();
		await service( 'aimlapi' );
		await next();
		check( await page.locator( '#sp-api-key' ).inputValue() === 'typed-for-aiml', 'choosing the same service again keeps the typed key' );

		// Nothing was picked for a service without a default model.
		models = [ 'a-one', 'b-two', 'c-three' ];
		await page.click( '#sp-refresh-models' );
		await page.waitForFunction( () => /3/.test( document.getElementById( 'sp-models-status' ).textContent ) );
		check( await page.locator( '[data-sp-model-list] [aria-checked="true"]' ).count() === 0 && ! /we picked/.test( await text( '#sp-models-status' ) ), 'without a picked model the text does not claim one', await text( '#sp-models-status' ) );

		await back();
		await service( 'openai' );
		await next();
		check( await page.locator( '#sp-api-key' ).inputValue() === '', 'another service starts with an empty key field' );
		await page.fill( '#sp-api-key', 'typed-for-openai' );
		const preset = await page.locator( '#sp-model' ).inputValue();
		models = [ preset, 'gpt-other' ];
		await page.click( '#sp-refresh-models' );
		await page.waitForFunction( () => /2/.test( document.getElementById( 'sp-models-status' ).textContent ) );
		check( /we picked/.test( await text( '#sp-models-status' ) ) && await page.locator( '[data-sp-model-chosen]' ).isVisible(), 'with the default model in the list it is named as the pick' );

		// A check that never left the site passes no step.
		test = { ok: false, code: 'no_api_key', message: 'No API key is set.', diagnostic: 'no_api_key' };
		await page.click( '[data-sp-setup-test]' );
		await page.waitForFunction( () => ! document.querySelector( '[data-sp-setup-fix]' ).hidden );
		let rows = await stages();
		check( rows.length > 0 && ! rows.some( ( row ) => /done/.test( row ) ), 'no step is ticked when no request was made', rows );
		test = { ok: false, code: 'provider_unauthorized', message: 'x', diagnostic: 'provider_unauthorized' };
		await page.click( '[data-sp-setup-test]' );
		await page.waitForFunction( () => /done/.test( document.querySelector( '[data-sp-setup-checklist]' ).innerHTML ) );
		rows = await stages();
		check( /done/.test( rows[ 0 ] ) && /failed/.test( rows[ 1 ] ), 'a refused key still shows that the provider was reached', rows );
		for ( const code of [ 'provider_payment_required', 'provider_rate_limited' ] ) {
			test = { ok: false, code, diagnostic: code, message: 'No.' };
			const answered = page.waitForResponse( /provider(\/|%2F)test/ );
			await page.click( '[data-sp-setup-test]' );
			await answered;
			await page.waitForFunction( () => /failed/.test( document.querySelector( '[data-sp-setup-checklist]' ).innerHTML ) );
			rows = await stages();
			check( /done/.test( rows[ 1 ] ) && /failed/.test( rows[ 2 ] ), code + ' does not blame the key', rows );
		}
		check( sent.every( ( body ) => body.provider === 'openai' && body.api_key === 'typed-for-openai' ), 'only the key of this service is sent', sent );

		// Semantic search cannot be switched on where it does nothing.
		check( await page.locator( '[data-sp-embeddings]' ).evaluate( ( node ) => ! node.disabled ), 'OpenAI offers semantic search' );
		await back();
		await service( 'deepseek' );
		check( await page.locator( '[data-sp-embeddings]' ).evaluate( ( node ) => node.disabled && ! node.checked ) && await page.locator( '[data-sp-embeddings-warning]' ).evaluate( ( node ) => ! node.hidden && '' !== node.textContent ), 'DeepSeek does not, and the reason is shown' );

		// A key set on the server is announced, with the service that receives it, before the check.
		const lead = async ( cases ) => {
			await page.locator( '[data-sp-setup-wizard]' ).evaluate( ( node, value ) => node.setAttribute( 'data-server-key', value ), cases );
			await page.locator( '#sp-base-url' ).dispatchEvent( 'input' );
			return text( '[data-sp-setup-key-lead]' );
		};
		await next();
		const announced = await lead( 'keyvault:other' );
		check( /WSAISA_API_KEY/.test( announced ) && /DeepSeek/.test( announced ) && /api\.deepseek\.com/.test( announced ), 'step 3 says that the server key will be used and for which service', announced );
		check( ! /WSAISA_API_KEY/.test( await lead( 'keyvault:saved wp_connectors:other' ) ), 'it does not say so for a service that will not get it' );
		await back();

		// The browser writes an international host name in another way than PHP.
		const owned = await page.locator( '[data-sp-setup-wizard]' ).evaluate( ( node ) => {
			const field = document.getElementById( 'sp-base-url' );
			const before = field.value;
			node.setAttribute( 'data-vault-key-service', document.getElementById( 'sp-provider' ).value + '|ki.münchen.example' );
			field.value = 'https://ki.münchen.example/v1';
			field.dispatchEvent( new Event( 'input' ) );
			const shown = document.getElementById( 'sp-api-key' ).placeholder;
			node.setAttribute( 'data-vault-key-service', '' );
			field.value = before;
			field.dispatchEvent( new Event( 'input' ) );
			return [ shown, document.getElementById( 'sp-api-key' ).placeholder ];
		} );
		check( /•/.test( owned[ 0 ] ) && ! /•/.test( owned[ 1 ] ), 'a saved key is announced for its own address only, also with letters like ü in it', owned );

		const connector = page.locator( 'input[name="key_management"][value="wp_connectors"]' );
		if ( await connector.isEnabled() ) {
			// As on a site that saved this service with a key in the vault.
			await page.locator( '[data-sp-setup-wizard]' ).evaluate( ( node ) => {
				node.setAttribute( 'data-has-vault-key', '1' );
				node.setAttribute( 'data-saved-provider', document.getElementById( 'sp-provider' ).value );
				node.setAttribute( 'data-saved-base-url', document.getElementById( 'sp-base-url' ).value );
				node.setAttribute( 'data-vault-key-service', document.getElementById( 'sp-provider' ).value + '|' + new URL( document.getElementById( 'sp-base-url' ).value ).hostname );
			} );
			await back();
			await page.click( '[data-sp-key-mode="wp_connectors"]' );
			check( await page.locator( '#sp-api-key' ).evaluate( ( node ) => node.disabled && '' === node.placeholder && '' === node.value ), 'in Connector mode the key field names no saved vault key' );
			await next();
			const note = ( kind ) => page.locator( '[data-sp-connector-note]' ).evaluate( ( node, value ) => {
				node.setAttribute( 'data-sp-connector-note', value );
				document.getElementById( 'sp-base-url' ).dispatchEvent( new Event( 'input', { bubbles: true } ) );
				return ! node.hidden;
			}, kind );
			check( await note( 'server' ) && await note( '' ), 'step 1 explains where the key of DeepSeek comes from' );
			await service( 'wordpress_ai' );
			check( ! await note( 'server' ) && await note( '' ), 'step 1 does not say that WordPress AI uses the server key' );
			await service( 'deepseek' );
			await next();
			test = { ok: false, diagnostic: 'provider_unauthorized' };
			for ( const [ cases, wanted, name ] of [ [ '', /in Settings → Connectors, then check again/, 'the Connectors key' ], [ 'wp_connectors:saved', /WSAISA_API_KEY/, 'the server key' ] ] ) {
				await lead( cases );
				await page.click( '#sp-test' );
				await page.waitForSelector( '[data-sp-setup-fix]:not([hidden])' );
				const fix = await text( '[data-sp-setup-fix-text]' );
				check( wanted.test( fix ) && ( '' === cases ) === ( await page.locator( '[data-sp-setup-actions] a' ).count() === 1 ), 'a refused key names the place of ' + name, fix );
			}
			await page.locator( '[data-sp-setup-wizard]' ).evaluate( ( node ) => node.setAttribute( 'data-server-key-service', 'openai|api.openai.com' ) );
			const elsewhere = await lead( '' );
			test = { ok: false, code: 'no_api_key', diagnostic: 'no_api_key' };
			await page.click( '#sp-test' );
			await page.waitForFunction( () => /another service/.test( document.querySelector( '[data-sp-setup-fix-text]' ).textContent ) );
			check( /another service/.test( elsewhere ) && await page.locator( '[data-sp-setup-actions] a' ).count() === 0, 'a server key of another service is named as the reason, not Settings → Connectors', elsewhere );
		}
	} catch ( error ) {
		check( false, 'the wizard answers: ' + error.message );
	} finally {
		await browser.close();
	}
	process.exitCode = failed ? 1 : 0;
} )();
