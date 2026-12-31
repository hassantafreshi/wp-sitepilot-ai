/*
 * Offline regression for the admin knowledge-base console renderer (T20).
 *
 * chat.js turns an AI answer into HTML with escHtml() + inlineMd(). The answer
 * is grounded on site content that lower-privileged authors can write, so a
 * prompt-injected answer must never break out of the link's href attribute.
 * The two functions are taken verbatim from assets/admin/chat.js and run with a
 * document stub that serialises text nodes the way browsers do (&, <, > only).
 * No WordPress, browser or network is needed.
 *
 * The visitor chat (assets/frontend/widget.js) has a renderer of its own with the same rules, so the
 * same answers run through both and have to give the same result.
 */
'use strict';
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const assert = require( 'node:assert/strict' );

const source = fs.readFileSync( path.join( __dirname, '..', 'assets', 'admin', 'chat.js' ), 'utf8' );
function extract( name ) {
	return find( source, name );
}
function find( code, name ) {
	const match = code.match( new RegExp( '\\tfunction ' + name + '\\((?:.*}\\r?\\n|[\\s\\S]*?\\r?\\n\\t}\\r?\\n)' ) );
	assert( match, name + '() was not found' );
	return match[ 0 ];
}

const document = {
	createElement() {
		let text = '';
		return {
			set textContent( value ) { text = String( value ); },
			get innerHTML() { return text.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' ); },
		};
	},
};
// eslint-disable-next-line no-new-func
const inlineMd = new Function( 'document', extract( 'escHtml' ) + extract( 'insideWord' ) + extract( 'inlineMd' ) + 'return inlineMd;' )( document );

let passed = 0;
function check( label, fn ) {
	fn();
	passed++;
	console.log( 'PASS ' + label );
}

check( 'a quote in a link URL cannot add an attribute', () => {
	const out = inlineMd( '[click](https://example.com/"onmouseover="alert(1))' );
	assert( ! /<a\b/.test( out ), 'no link is built from a URL that contains a quote: ' + out );
	assert( ! out.includes( '"onmouseover' ), 'the raw quote is escaped: ' + out );
} );

check( 'a single quote in a link URL is escaped and not linked', () => {
	const out = inlineMd( "[x](https://example.com/'onfocus='alert(1))" );
	assert( ! /<a\b/.test( out ) );
	assert( ! out.includes( "'" ) );
} );

check( 'markup in answer text stays text', () => {
	assert.equal( inlineMd( '<img src=x onerror=alert(1)>' ), '&lt;img src=x onerror=alert(1)&gt;' );
} );

check( 'a quote in plain text is escaped', () => {
	assert.equal( inlineMd( 'He said "hi"' ), 'He said &quot;hi&quot;' );
} );

check( 'an ordinary link, including a query string, still renders', () => {
	assert.equal(
		inlineMd( 'See [Docs](https://example.com/a?b=1&c=2) now' ),
		'See <a href="https://example.com/a?b=1&amp;c=2" target="_blank" rel="noopener noreferrer">Docs</a> now'
	);
} );

check( 'non-http link schemes are never linked', () => {
	assert( ! /<a\b/.test( inlineMd( '[x](javascript:alert(1))' ) ) );
} );

check( 'emphasis and code still render', () => {
	assert.equal( inlineMd( '**bold** *it* `code`' ), '<strong>bold</strong> <em>it</em> <code>code</code>' );
} );

// ── both consoles ──

const widget = fs.readFileSync( path.join( __dirname, '..', 'assets', 'frontend', 'widget.js' ), 'utf8' );
const escape = ( text ) => text.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' ).replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
const el = ( tag, attrs = {} ) => ( { tag, attrs, kids: [], appendChild( kid ) { this.kids.push( kid ); } } );
const html = ( node ) => {
	const inner = node.attrs.text === undefined ? node.kids.map( html ).join( '' ) : escape( node.attrs.text );
	return 'span' === node.tag ? inner : '<' + node.tag + '>' + inner + '</' + node.tag + '>';
};
const safeLink = ( url ) => ( /^https?:/.test( url ) ? el( 'a' ) : null );
// eslint-disable-next-line no-new-func
const [ renderAnswer, cutText ] = new Function( 'el', 'safeLink', 'var wordSpans = [];' + widget.match( /\tvar INLINE_MD = .*\n/ )[ 0 ] + find( widget, 'insideWord' ) + find( widget, 'renderAnswer' ) + find( widget, 'cutText' ) + 'return [ renderAnswer, cutText ];' )( el, safeLink );
const visitor = ( text ) => {
	const bubble = el( 'div' );
	const plain = renderAnswer( bubble, text );
	return { html: bubble.kids.map( html ).join( '' ).replace( /^<p>|<\/p>$/g, '' ), plain };
};

const samples = {
	'退货期为**30天**，需要发票。': '退货期为<strong>30天</strong>，需要发票。',
	'営業時間は**午前9時**から**午後5時**です。': '営業時間は<strong>午前9時</strong>から<strong>午後5時</strong>です。',
	'我们*免费送货*到加拿大。': '我们<em>免费送货</em>到加拿大。',
	'共**30**天': '共<strong>30</strong>天',
	'او گفت «**پس‌گرفتن کالا**» ممکن است.': 'او گفت «<strong>پس‌گرفتن کالا</strong>» ممکن است.',
	'متن _مهم_، پایان': 'متن <em>مهم</em>، پایان',
	'«*مهم*»؛ «_مهم_»؟': '«<em>مهم</em>»؛ «<em>مهم</em>»؟',
	'“**Returns policy**”': '“<strong>Returns policy</strong>”',
	'The plan—**Pro**—costs 5.': 'The plan—<strong>Pro</strong>—costs 5.',
	'‘_so_’ and __bold__.': '‘<em>so</em>’ and <strong>bold</strong>.',
	'***both***, **a *b* c**': '<strong><em>both</em></strong>, <strong>a <em>b</em> c</strong>',
	'*a **b** c*': '<em>a <strong>b</strong> c</em>',
	'**See [Docs](https://a.co/x_y_z)**': '<strong>See <a>Docs</a></strong>',
	'See [**Shop**](https://a.co/x_y_z?b=1), [*it*](https://a.co), [__Re_turns__](https://a.co)': 'See <a><strong>Shop</strong></a>, <a><em>it</em></a>, <a>__Re_turns__</a>',
	'[`a_b **c**`](https://a.co) and **[*Order #12*](https://a.co)**': '<a><code>a_b **c**</code></a> and <strong><a><em>Order #12</em></a></strong>',
	'[order_id_7 <b>](https://a.co) *x*': '<a>order_id_7 &lt;b&gt;</a> <em>x</em>',
	'order_id_7 and my_var_name': 'order_id_7 and my_var_name',
	'کد محصول_ویژه_۷ و سفارش_۱۲_الف': 'کد محصول_ویژه_۷ و سفارش_۱۲_الف',
	'文件_说明_最终版': '文件_说明_最终版',
	'first_last_name@example.com': 'first_last_name@example.com',
	'https://a.co/x_y_z?q=_a_&b=*c*': 'https://a.co/x_y_z?q=_a_&amp;b=*c*',
	'https://a.co/سبد_خرید_من': 'https://a.co/سبد_خرید_من',
	'见https://a.co/x_y_z，**重点**': '见https://a.co/x_y_z，<strong>重点</strong>',
	'**https://a.co/x_y_z**': '<strong>https://a.co/x_y_z</strong>',
	'2*3*4 cm, ۲*۳*۴ and 2**3**4': '2*3*4 cm, ۲*۳*۴ and 2**3**4',
	'x*y and a*b': 'x*y and a*b',
	'5 * 3 * 2 and 2 ** 3': '5 * 3 * 2 and 2 ** 3',
	'2**10 is not 5* here, *yes*': '2**10 is not 5* here, <em>yes</em>',
	'`a_b_c **x**`': '<code>a_b_c **x**</code>',
	'[order_id](javascript:x)': '[order_id](javascript:x)',
};
Object.keys( samples ).forEach( ( text ) => check( 'both consoles render ' + text, () => {
	assert.equal( inlineMd( text ).replace( / (?:href|target|rel)="[^"]*"/g, '' ), samples[ text ], 'Ask console' );
	assert.equal( visitor( text ).html, samples[ text ], 'visitor chat' );
	assert.equal( escape( visitor( text ).plain ), samples[ text ].replace( /<[^>]*>/g, '' ), 'the text that is read aloud' );
} ) );

check( 'a cut never leaves half an emoji', () => {
	assert.equal( cutText( 'a'.repeat( 1199 ) + '😀 end', 1200 ), 'a'.repeat( 1199 ) + '😀' );
	assert.equal( cutText( '😀😀😀', 2 ), '😀😀' );
	assert.equal( cutText( 'سلام', 10 ), 'سلام' );
	assert( ! /\.slice\(\s*0,\s*(?:\d{2,}|[A-Z_]*CHARS)/.test( widget ), 'a text in widget.js is still cut with slice()' );
} );

console.log( 'admin chat markdown: ' + passed + ' PASS / 0 FAIL' );
