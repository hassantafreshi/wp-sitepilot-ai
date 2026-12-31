/*
 * Local browser check of single admin controls, in en_US and fa_IR (left-to-right and right-to-left):
 *   - the publish dialog of Form Studio and the index dialog of Site Knowledge keep the keyboard inside;
 *   - Site Knowledge links to the indexed content and the question console, and an empty search says so;
 *   - Setup in connector mode sends the owner to Connectors, not to the disabled key field;
 *   - the widget preview button sits in the chosen corner; header actions stay readable when focused;
 *   - rows that only inform do not look like switches; numbers and templates read in the right direction;
 *   - removing a saved handoff credential empties its field at once.
 * Every answer of the plugin's REST API that would reach a service is given by page.route.
 * Credentials stay in subprocess memory, never stdout.
 */
'use strict';
const { execFileSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( process.env.WSAISA_PLAYWRIGHT_CORE || 'playwright-core' );

const php = process.env.WSAISA_PHP || 'C:\\xampp\\php\\php.exe';
const baseUrl = ( process.env.WSAISA_BASE_URL || 'http://127.0.0.1/wp' ).replace( /\/$/, '' );
const chromePath = process.env.WSAISA_CHROME || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const screenshotRoot = process.env.WSAISA_SCREENSHOT_DIR || path.resolve( __dirname, '../../../../test-artifacts/admin-controls' );
const fixture = 'local_admin_controls_browser_fixture.php';
const PLAN = {
	title: 'QA form', default_status: 'publish', notification_email: 'q***@example.test',
	fields: [ { type: 'text', label: 'Name', required: true } ], submit_button: 'Send',
};
let failed = 0;
let total = 0;

function helper( name, mode, env = process.env ) {
	return execFileSync( php, [ path.join( __dirname, name ), mode ], { env, encoding: 'utf8', windowsHide: true } ).trim();
}

function check( ok, name, detail ) {
	total++;
	if ( ! ok ) { failed++; }
	console.log( ( ok ? 'PASS ' : 'FAIL ' ) + name + ( ok || undefined === detail ? '' : ' — ' + JSON.stringify( detail ) ) );
}

async function open( page, query ) {
	await page.goto( baseUrl + '/wp-admin/admin.php?page=' + query, { waitUntil: 'load', timeout: 60000 } );
}

function json( route, body, status = 200 ) {
	return route.fulfill( { status, contentType: 'application/json', body: JSON.stringify( body ) } );
}

/** Focus starts inside, both ends wrap, Escape closes and focus goes back to the opener. */
async function dialogKeyboard( page, name, dialogSelector, openerSelector ) {
	const dialog = page.locator( dialogSelector );
	const inside = () => dialog.evaluate( ( node ) => node.contains( document.activeElement ) );
	await page.locator( openerSelector ).focus();
	await page.keyboard.press( 'Enter' );
	await dialog.waitFor( { state: 'visible', timeout: 5000 } );
	await page.waitForTimeout( 50 );
	check( await inside(), name + ': focus moves into the dialog' );
	for ( const key of [ 'Tab', 'Shift+Tab' ] ) {
		let stayed = true;
		for ( let i = 0; i < 12; i++ ) {
			await page.keyboard.press( key );
			stayed = stayed && await inside();
		}
		check( stayed, name + ': ' + key + ' stays in the dialog' );
	}
	await page.keyboard.press( 'Escape' );
	check( await dialog.isHidden(), name + ': Escape closes the dialog' );
	check( await page.locator( openerSelector ).evaluate( ( node ) => node === document.activeElement ), name + ': focus returns to the opener' );
}

async function formStudio( page ) {
	let executed = 0;
	await page.route( /forms\/plan/, ( route ) => json( route, { ok: true, action_id: 'qa', preview: PLAN, expires_at: Math.floor( Date.now() / 1000 ) + 900 } ) );
	await page.route( /forms\/execute/, ( route ) => { executed++; return json( route, { ok: false, message: 'QA' }, 400 ); } );
	await open( page, 'wsaisa-form-studio' );
	const build = async () => {
		await page.fill( '#wsaisa-prompt', 'A form with a name' );
		await page.click( '#wsaisa-generate' );
		await page.locator( '#wsaisa-approve' ).waitFor( { state: 'visible', timeout: 10000 } );
	};
	await build();
	await dialogKeyboard( page, 'Publish dialog', '#sp-confirm', '#wsaisa-approve' );
	check( 0 === executed, 'Publish dialog: closing it creates nothing' );
	await page.click( '#wsaisa-approve' );
	check( await page.locator( '#sp-confirm-go' ).isDisabled(), 'Publish dialog: publishing waits for the acknowledgement' );
	await page.click( '[data-sp-confirm-cancel]' );
	for ( const button of [ '.sp-decide .sp-btn--ghost', '.sp-decide .sp-btn--reject' ] ) {
		await page.click( button );
		check(
			await page.locator( '#wsaisa-prompt' ).isVisible() && 'A form with a name' === await page.locator( '#wsaisa-prompt' ).inputValue() && 0 === executed,
			'Review: ' + button + ' goes back to the request and keeps its text'
		);
		await build();
	}
}

async function siteKnowledge( page ) {
	await open( page, 'wsaisa-kb' );
	const opener = '[data-sp-kb-open-picker] >> nth=0';
	await dialogKeyboard( page, 'Index dialog', '#sp-kb-modal', opener );
	let alerts = 0;
	page.on( 'dialog', ( dialog ) => {
		// Leaving the changed widget form later on asks for confirmation; only an alert is a failure.
		if ( 'alert' === dialog.type() ) { alerts++; }
		dialog.accept().catch( () => {} );
	} );
	await page.click( opener );
	for ( const type of await page.locator( '.sp-kb-type-opt' ).all() ) { await type.uncheck(); }
	await page.click( '#sp-kb-modal-start' );
	const error = page.locator( '#sp-kb-modal [role="alert"]' );
	check( 0 === alerts && 1 === await error.count() && '' !== ( await error.innerText() ).trim(), 'Index dialog: choosing nothing is explained inside the dialog' );
	await page.keyboard.press( 'Escape' );
	await page.click( opener );
	check( 1 === await error.count() && await error.isHidden(), 'Index dialog: the message is gone when it opens again' );
	await page.keyboard.press( 'Escape' );

	const links = page.locator( '[data-sp-kb-links] a' );
	const hrefs = await links.evaluateAll( ( nodes ) => nodes.map( ( node ) => node.getAttribute( 'href' ) ) );
	check( 2 === hrefs.length && hrefs[ 0 ].endsWith( 'page=wsaisa-kb&tab=entries' ) && hrefs[ 1 ].endsWith( 'page=wsaisa-chat' ), 'Overview links to the indexed content and the question console', hrefs );
	if ( 2 === hrefs.length ) {
		await links.nth( 1 ).click();
		await page.waitForLoadState( 'load' );
		check( await page.locator( '#sp-chat-input' ).isEnabled(), 'The question console opens ready to use' );
		await page.click( '.sp-pagebar__action' );
		await page.waitForLoadState( 'load' );
		await links.nth( 0 ).click();
		await page.waitForLoadState( 'load' );
	} else {
		await open( page, 'wsaisa-kb&tab=entries' );
	}
	await page.locator( '.sp-kb-entry' ).first().waitFor( { timeout: 10000 } );
	const back = page.locator( '[data-sp-kb-back]' );
	check( 1 === await back.count() && ( await back.getAttribute( 'href' ) ).endsWith( 'page=wsaisa-kb' ), 'The indexed content links back to Site Knowledge' );
	const T = await page.evaluate( () => JSON.parse( document.getElementById( 'sp-kb-i18n' ).textContent ) );
	await page.fill( '#sp-kb-search', 'zzzqq' );
	await page.locator( '#sp-kb-rows .sp-empty' ).waitFor( { timeout: 10000 } );
	const empty = await page.locator( '#sp-kb-rows .sp-empty' ).innerText();
	check( !! T.noMatch && empty.includes( T.noMatch ) && ! empty.includes( T.empty ), 'A search without a match does not say that nothing is indexed', empty );
	await page.setViewportSize( { width: 1024, height: 900 } );
	await page.fill( '#sp-kb-search', '' );
	const row = page.locator( '.sp-kb-entry' ).first();
	await row.waitFor( { timeout: 10000 } );
	const gap = await row.evaluate( ( node ) => {
		const range = document.createRange();
		range.selectNodeContents( node.children[ 4 ] );
		const text = range.getBoundingClientRect();
		const button = node.children[ 5 ].getBoundingClientRect();
		return 'rtl' === getComputedStyle( node ).direction ? text.left - button.right : button.left - text.right;
	} );
	check( gap >= 0, 'The Last read date ends before the Remove button at 1024 px', gap );
	await page.setViewportSize( { width: 1280, height: 900 } );
}

async function setup( page ) {
	await page.route( /provider\/test/, ( route ) => json( route, { ok: false, code: 'no_api_key', message: 'No API key is set.' }, 400 ) );
	await open( page, 'wsaisa-setup' );
	const marks = await page.locator( '[data-sp-provider-card]' ).evaluateAll( ( cards ) => cards.filter( ( card ) => ! card.querySelector( 'svg.sp-brand' ) ).map( ( card ) => card.dataset.provider ) );
	check( 0 === marks.length, 'Every AI service has a mark', marks );
	const colours = await page.locator( '[data-sp-provider-card].is-selected .sp-wizard-provider__mark' ).evaluate( ( mark ) => [ getComputedStyle( mark ).color, getComputedStyle( mark.querySelector( 'svg' ) ).color ] );
	check( colours[ 0 ] === colours[ 1 ], 'The mark of the selected AI service has the colour of its tile', colours );
	const connector = page.locator( 'input[name="key_management"][value="wp_connectors"]' );
	if ( await connector.isDisabled() ) {
		console.log( 'INFO Connector mode needs WordPress 7.0; skipped' );
		return;
	}
	await page.evaluate( () => {
		document.querySelector( 'input[name="key_management"][value="wp_connectors"]' ).click();
		document.getElementById( 'sp-test' ).click();
	} );
	await page.waitForFunction( () => document.querySelectorAll( '[data-sp-setup-actions] > *' ).length > 0 );
	const first = page.locator( '[data-sp-setup-actions] > *' ).first();
	check( ( await first.getAttribute( 'href' ) || '' ).endsWith( 'options-connectors.php' ), 'Connector mode without a key sends the owner to Connectors', await first.evaluate( ( node ) => node.outerHTML ) );
}

async function widget( page ) {
	await open( page, 'wsaisa-widget' );
	for ( const pos of [ 'bottom-right', 'bottom-left', 'top-right', 'top-left' ] ) {
		await page.evaluate( ( value ) => {
			const input = document.querySelector( '[name="widget[position]"][value="' + value + '"]' );
			input.checked = true;
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}, pos );
		const at = await page.evaluate( () => {
			const stage = document.querySelector( '.sp-wstage' ).getBoundingClientRect();
			const button = document.querySelector( '.sp-wstage .sp-wfloat' ).getBoundingClientRect();
			return ( button.top + button.bottom < stage.top + stage.bottom ? 'top' : 'bottom' ) + '-' + ( button.left + button.right < stage.left + stage.right ? 'left' : 'right' );
		} );
		check( pos === at, 'The preview shows the button at ' + pos, at );
	}
	await open( page, 'wsaisa-conversations&tab=widget' );
	const marks = await page.locator( '.sp-answer-widget-row__mark' ).evaluateAll( ( nodes ) => nodes.map( ( node ) => [ node.offsetWidth, getComputedStyle( node, '::after' ).content ] ) );
	check( 3 === marks.length && marks.every( ( mark ) => mark[ 0 ] < 12 && 'none' === mark[ 1 ] ), 'Rows that only inform show a dot, not a switch', marks );
}

async function headerFocus( page ) {
	for ( const query of [ 'wsaisa-kb', 'wsaisa-conversations', 'wsaisa-conversations&tab=handoff', 'wsaisa-form-builder&mode=content', 'wsaisa-history', 'wsaisa-settings', 'wsaisa-forms', 'wsaisa-chat', 'wsaisa-widget', 'wsaisa-handoffs', 'wsaisa-logs' ] ) {
		await open( page, query );
		const action = page.locator( '.sp-pagebar__action' ).first();
		await action.focus();
		const colour = await action.evaluate( ( node ) => getComputedStyle( node ).color );
		check( 'rgb(255, 255, 255)' === colour, 'The header action of ' + query + ' stays readable when focused', colour );
	}
}

async function direction( page, rtl ) {
	await open( page, 'wsaisa-conversations&tab=handoff' );
	const summary = ( channel ) => page.locator( '[data-sp-handoff-channel="' + channel + '"] [data-sp-handoff-summary]' );
	const isolated = { telegram: '\u2066-100200\u2069', twilio: '\u2066+15553334444\u2069' };
	for ( const channel of [ 'telegram', 'twilio' ] ) {
		check( ( await summary( channel ).textContent() ).includes( isolated[ channel ] ), channel + ': the number is isolated from the sentence' );
	}
	await page.route( /handoff\/admin-settings/, ( route ) => json( route, { ok: true, handoff_available: true, channel: { id: 'twilio', enabled: true, configured: true } } ) );
	await page.locator( '[data-sp-handoff-channel="twilio"] [data-sp-handoff-toggle]' ).click();
	await page.waitForFunction( () => ! document.querySelector( '[data-sp-handoff-channel="twilio"] [data-sp-handoff-toggle]' ).disabled );
	check( ( await summary( 'twilio' ).textContent() ).includes( isolated.twilio ), 'twilio: the number stays isolated after saving' );

	await open( page, 'wsaisa-form-builder&mode=templates' );
	const templates = await page.locator( '.sp-content-template__body' ).evaluateAll( ( nodes ) => nodes.map( ( node ) => getComputedStyle( node ).direction ) );
	check( templates.length > 0 && templates.every( ( value ) => value === ( rtl ? 'rtl' : 'ltr' ) ), 'Template texts follow the page direction', templates );

	const edges = ( selector ) => page.locator( selector ).evaluateAll( ( nodes, right ) => nodes.map( ( node ) => {
		const range = document.createRange();
		range.selectNodeContents( node );
		const text = range.getBoundingClientRect();
		const box = node.getBoundingClientRect();
		return Math.round( right ? box.right - text.right : text.left - box.left );
	} ), rtl );
	const lined = ( starts ) => starts.length > 0 && starts.every( ( value ) => Math.abs( value ) <= 1 );
	for ( const [ query, selector ] of [ [ 'wsaisa-connections', '.sp-health-check__label' ], [ 'wsaisa-logs', '.sp-activity-row__feature' ], [ 'wsaisa-logs', '.sp-activity-row__summary' ], [ 'wsaisa-settings', '.sp-adv-facts dd' ] ] ) {
		await open( page, query );
		const starts = await edges( selector );
		check( lined( starts ), 'Every text of ' + selector + ' starts at the same edge', starts );
	}
}

async function removeSecrets( page ) {
	await page.unroute( /handoff\/admin-settings/ );
	const secrets = [ [ 'telegram', 'telegram_token', '123456789:qa-dummy' ], [ 'twilio', 'twilio_sid', 'AC' + '0'.repeat( 32 ) ], [ 'twilio', 'twilio_token', '0'.repeat( 32 ) ] ];
	for ( const [ channel, field, value ] of secrets ) {
		await open( page, 'wsaisa-conversations&tab=handoff' );
		const card = page.locator( '[data-sp-handoff-channel="' + channel + '"]' );
		const input = card.locator( '[name="' + field + '"]' );
		const clear = card.locator( '[name="clear_' + field + '"]' );
		const state = async () => [ await input.getAttribute( 'placeholder' ), await clear.isVisible(), await card.getAttribute( 'data-sp-handoff-configured' ) ];
		const save = async () => {
			await card.locator( '[data-sp-handoff-save]' ).click();
			await card.locator( '[data-sp-handoff-status][data-state="saved"]' ).waitFor( { timeout: 10000 } );
		};
		await card.locator( '[data-sp-handoff-edit]' ).click();
		const before = await state();
		await clear.check();
		await save();
		const removed = await state();
		check( before[ 1 ] && ! removed[ 1 ] && before[ 0 ] !== removed[ 0 ], field + ': the field is empty again after its saved value is removed', removed );
		await page.reload();
		await card.locator( '[data-sp-handoff-edit]' ).click();
		check( JSON.stringify( removed ) === JSON.stringify( await state() ), field + ': the page shows the same after a reload', await state() );
		await input.fill( 'not a credential' );
		await card.locator( '[data-sp-handoff-save]' ).click();
		await card.locator( '[data-sp-handoff-status][data-state="error"]' ).waitFor( { timeout: 10000 } );
		check( await input.evaluate( ( node ) => node === document.activeElement ), field + ': a value of the wrong form is refused and its field gets the focus' );
		await input.fill( value );
		await save();
		const again = await state();
		check( before[ 0 ] === again[ 0 ] && again[ 1 ] && '' === await input.inputValue(), field + ': a new value can be removed without a reload', again );
	}
}

( async () => {
	let browser;
	try {
		for ( const locale of [ 'en_US', 'fa_IR' ] ) {
			const env = { ...process.env, WSAISA_BROWSER_LOCALE: locale };
			const account = JSON.parse( helper( 'local_browser_user.php', 'create', env ) );
			console.log( 'MATRIX ' + locale + ' ' + helper( fixture, 'prepare', env ) );
			const screenshots = path.join( screenshotRoot, locale );
			fs.mkdirSync( screenshots, { recursive: true } );
			browser = await chromium.launch( { executablePath: chromePath } );
			const page = await browser.newPage( { viewport: { width: 1280, height: 900 } } );
			const errors = [];
			page.on( 'pageerror', ( error ) => errors.push( error.message ) );
			await page.goto( baseUrl + '/wp-login.php' );
			await page.fill( '#user_login', account.username );
			await page.fill( '#user_pass', account.password );
			await Promise.all( [ page.waitForURL( ( url ) => ! url.pathname.endsWith( 'wp-login.php' ) ), page.click( '#wp-submit' ) ] );
			for ( const step of [ formStudio, siteKnowledge, setup, widget, headerFocus, direction, removeSecrets ] ) {
				try {
					await step( page, 'fa_IR' === locale );
				} catch ( error ) {
					check( false, step.name + ' ran to the end', error.message.split( '\n' )[ 0 ] );
				}
				await page.screenshot( { path: path.join( screenshots, step.name + '.png' ) } );
			}
			check( 0 === errors.length, 'No JavaScript error', errors );
			await browser.close();
		}
	} finally {
		if ( browser ) { await browser.close().catch( () => {} ); }
		try { console.log( helper( fixture, 'restore' ) ); }
		finally { console.log( helper( 'local_browser_user.php', 'delete' ) ); }
	}
	console.log( total + ' checks, ' + failed + ' failed' );
	process.exitCode = failed ? 1 : 0;
} )();
