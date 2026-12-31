<?php
/**
 * Local WordPress integration check for product proposals from real AI replies:
 * prices, categories and SKUs, from the proposal to the saved draft.
 *
 * No provider is contacted: every outbound request is pre-empted. Every product
 * and category that it creates and every option that it changes is restored in
 * finally.
 */

declare(strict_types=1);

$wp_root = getenv( 'WSAISA_WP_ROOT' ) ?: 'C:\xampp\htdocs\wp';
require $wp_root . '/wp-load.php';

use WSAISA\Api\RestRoutes;
use WSAISA\Connectors\WooCommerceConnector;
use WSAISA\Core\Settings;

$missing   = new stdClass();
$options   = array( Settings::OPTION, Settings::KEY_OPTION, 'wsaisa_monthly_budget', 'wsaisa_usage_totals', 'wsaisa_usage_period', 'wsaisa_usage_log', 'wsaisa_usage_period_contexts', 'wsaisa_usage_daily', 'wsaisa_usage_historical_totals', 'wsaisa_usage_historical_log', 'wsaisa_usage_period_archive', 'wsaisa_logs', 'woocommerce_price_num_decimals', 'woocommerce_currency', 'woocommerce_price_thousand_sep', 'woocommerce_price_decimal_sep' );
$originals = array();
foreach ( $options as $option ) {
	$originals[ $option ] = get_option( $option, $missing );
}
$original_user_id = get_current_user_id();
$products         = array();
$category_id      = 0;
$reply            = array();
$prompt           = '';
$typed            = '';
$checks           = array();

$check = static function ( bool $ok, string $name ) use ( &$checks ): void {
	$checks[] = array(
		'ok'   => $ok,
		'name' => $name,
	);
};

try {
	wp_set_current_user( 1 );
	if ( ! WooCommerceConnector::is_active() ) {
		$check( true, 'Product proposals are not available while WooCommerce is inactive' );
	} else {
		Settings::update(
			array(
				'provider'       => 'deepseek',
				'base_url'       => 'https://product-plan-test.invalid/v1',
				'model'          => 'product-plan-test',
				'key_management' => 'keyvault',
				'woocommerce'    => array( 'enabled' => true ),
			)
		);
		// Placeholder, not a credential: the host is reserved and transport is pre-empted.
		Settings::set_api_key( 'product-plan-placeholder' );
		update_option( 'wsaisa_monthly_budget', 0 );
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'woocommerce_price_num_decimals', 2 );
		update_option( 'woocommerce_price_thousand_sep', ',' );
		update_option( 'woocommerce_price_decimal_sep', '.' );
		add_filter(
			'pre_http_request',
			static function ( $preempt, array $args ) use ( &$reply, &$prompt, &$typed ) {
				unset( $preempt );
				$body   = json_decode( (string) ( $args['body'] ?? '' ), true );
				$prompt = (string) ( $body['messages'][0]['content'] ?? '' );
				$typed  = (string) ( $body['messages'][1]['content'] ?? '' );
				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => (string) wp_json_encode( array( 'choices' => array( array( 'message' => array( 'content' => wp_json_encode( $reply ) ) ) ) ) ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			2
		);

		$post    = static function ( string $route, array $params ): array {
			$request = new WP_REST_Request( 'POST', '/' . RestRoutes::NAMESPACE . '/woocommerce/' . $route );
			$request->set_body_params( $params );
			return (array) rest_do_request( $request )->get_data();
		};
		$propose = static function ( array $fields ) use ( &$reply, $post ): array {
			$reply = array_merge( array( 'name' => 'Proposal fixture', 'status' => 'draft', 'type' => 'simple' ), $fields );
			return $post( 'plan', array( 'prompt' => 'A product.' ) );
		};
		$approve = static function ( array $proposal ) use ( $post, &$products ): ?WC_Product {
			$result = $post( 'execute', array( 'action_id' => (string) ( $proposal['action_id'] ?? '' ) ) );
			if ( empty( $result['product_id'] ) ) {
				return null;
			}
			$products[] = (int) $result['product_id'];
			return wc_get_product( (int) $result['product_id'] );
		};

		$prices = array(
			'a float'               => array( 29.99, '29.99' ),
			'an integer'            => array( 30, '30' ),
			'a dollar sign'         => array( '$29.99', '29.99' ),
			'a decimal comma'       => array( '29,99', '29.99' ),
			'a thousands separator' => array( '1,299.00', '1299.00' ),
		);
		foreach ( $prices as $name => [ $raw, $expected ] ) {
			$saved = $approve( $propose( array( 'price' => $raw, 'regular_price' => $raw, 'sale_price' => 0 ) ) );
			$check( $saved && $expected === $saved->get_regular_price() && '' === $saved->get_sale_price() && $expected === $saved->get_price(), 'A price with ' . $name . ' is saved as ' . $expected . ' and a sale price of 0 is no sale' );
		}
		$check( str_contains( $prompt, 'USD' ), 'The request names the currency of the store' );

		$refused = $propose( array( 'regular_price' => '1.250' ) );
		$check( empty( $refused['ok'] ) && 'validation_failed' === $refused['code'] && str_contains( implode( ' ', $refused['errors'] ), '1.250' ), 'An ambiguous price is refused and quoted' );
		update_option( 'woocommerce_currency', 'KWD' );
		update_option( 'woocommerce_price_num_decimals', 3 );
		$dinar = $approve( $propose( array( 'regular_price' => '1.250' ) ) );
		$check( $dinar && 1.25 === (float) $dinar->get_regular_price(), 'The same text is a price of 1.250 in a store with three decimals' );
		// WooCommerce's own separators for the Kuwaiti dinar: the text "12.500" can mean 12500 there.
		update_option( 'woocommerce_price_thousand_sep', '.' );
		update_option( 'woocommerce_price_decimal_sep', ',' );
		$dinar = $approve( $propose( array( 'regular_price' => 12.5, 'sale_price' => 9.125 ) ) );
		$check(
			$dinar && 12.5 === (float) $dinar->get_regular_price() && 9.125 === (float) $dinar->get_sale_price()
			&& str_contains( $prompt, 'JSON number without quotes' ) && str_contains( $prompt, '"regular_price":29.125' ) && ! str_contains( $prompt, '"29.99"' ),
			'A store with three decimals asks for prices as JSON numbers, which have one meaning'
		);
		$unclear = $propose( array( 'regular_price' => '12.500' ) );
		$check( empty( $unclear['ok'] ) && str_contains( implode( ' ', $unclear['errors'] ), '12.500' ), 'A price text that can mean 12.5 or 12500 is still refused, never guessed' );
		update_option( 'woocommerce_price_thousand_sep', ',' );
		update_option( 'woocommerce_price_decimal_sep', '.' );
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'woocommerce_price_num_decimals', 2 );

		$request = "Mug, height <10 cm, price >5 dollars, blue\nunder <5kg, size <M>";
		$post( 'plan', array( 'prompt' => "  {$request} " ) );
		$check( $request === $typed, 'The AI gets the request as it was typed, also behind a "<"' );
		$check( 'empty' === ( $post( 'plan', array( 'prompt' => ' ' ) )['code'] ?? '' ) && 'prompt_too_long' === ( $post( 'plan', array( 'prompt' => str_repeat( 'ب', 2001 ) ) )['code'] ?? '' ), 'An empty and an overlong request are still refused' );

		update_option( 'woocommerce_weight_unit', 'kg' );
		$heavy = $propose( array( 'regular_price' => 5, 'weight' => '500 g' ) );
		$check( array() === $heavy['warnings'] && '0.5' === $approve( $heavy )->get_weight(), 'A weight in grams is saved in the unit of the store' );
		$odd = $propose( array( 'regular_price' => 5, 'weight' => 'half a stone' ) );
		$check( '' === $odd['plan']['weight'] && str_contains( implode( ' ', $odd['warnings'] ), 'half a stone' ), 'A weight that cannot be read is reported in the proposal' );

		$zero = $propose( array( 'regular_price' => 0, 'price' => 29.99 ) );
		$check( '29.99' === $zero['plan']['regular_price'] && '29.99' === $approve( $zero )->get_regular_price(), 'The review and the draft have the same regular price when the AI writes 0 beside a price' );
		foreach ( array( false, null, 'none', 'N/A', '-' ) as $no_sale ) {
			$saved = $approve( $propose( array( 'regular_price' => '29.99', 'sale_price' => $no_sale ) ) );
			$check( $saved && '29.99' === $saved->get_price() && '' === $saved->get_sale_price(), 'A sale price of ' . wp_json_encode( $no_sale ) . ' means no sale' );
		}

		$currencies = array(
			'USD' => array( array( '$89', 'US$89', '89 USD', '$89 USD' ), array( '89 EUR', '€89', '£89', 'CA$89', 'A$89', '89 CAD', '89 تومان', '89 ریال', '89 kr', '89 CFP', 'Rs. 89' ) ),
			'CAD' => array( array( '$89', 'CA$89', 'C$89', '89 CAD' ), array( 'US$89', 'A$89', '89 USD' ) ),
			'IRR' => array( array( '۸۹ ریال', '89 ﷼', '89 IRR' ), array( '۸۹ تومان', '89 IRT', '$89' ) ),
			'IRT' => array( array( '۸۹ تومان', '89 IRT' ), array( '۸۹ ریال', '89 IRR' ) ),
			'DKK' => array( array( '89 kr.', '89 kr', 'kr. 89' ), array( '89 SEK' ) ),
			'SEK' => array( array( '89 kr', '89 kr.' ), array( '89 DKK' ) ),
			'JPY' => array( array( '¥89', '￥89' ), array( '€89' ) ),
			'JMD' => array( array( 'J$89', 'JM$89', '$89', '89 JMD' ), array( 'US$89', 'EC$89' ) ),
			'XCD' => array( array( 'EC$89', '$89' ), array( 'J$89', 'US$89' ) ),
			'GYD' => array( array( 'G$89', 'GY$89' ), array( 'US$89' ) ),
			'BSD' => array( array( 'B$89' ), array( 'Bds$89' ) ),
			'BBD' => array( array( 'Bds$89', 'BBD 89' ), array( 'B$89' ) ),
			'TWD' => array( array( '$89', 'NT$89' ), array( 'US$89', 'HK$89' ) ),
			'NAD' => array( array( '$89', 'N$89' ), array( 'US$89', 'R89 ZAR' ) ),
			'EGP' => array( array( 'E£89', 'EG£89', 'LE 89', '£89', '89 EGP', '٨٩ جنيه' ), array( '$89', '€89' ) ),
			'BDT' => array( array( '৳89', '৳ 89', '89 ৳' ), array( '₹89' ) ),
			'CHF' => array( array( 'Fr. 89', '89 Fr.', 'SFr. 89', 'CHF 89' ), array( '89 €' ) ),
			'CNY' => array( array( '¥89', 'RMB 89', '89 RMB' ), array( 'HK$89' ) ),
			'SAR' => array( array( '89 ر.س', '89 ﷼', '89 ريال' ), array( '89 د.إ' ) ),
			'XPF' => array( array( '89 CFP', '89 F CFP', '89 FCFP', '89 CFPF', '89 XPF' ), array( '89 FCFA', '€89' ) ),
			'XOF' => array( array( '89 FCFA', '89 F CFA', '89 CFA' ), array( '89 CFP' ) ),
			'INR' => array( array( 'Rs. 89', 'Rs 89', '₹89' ), array( 'R89 ZAR', '89 PKR' ) ),
			'ILS' => array( array( '89 NIS', '₪89' ), array( '$89' ) ),
			'TRY' => array( array( '89 TL', '₺89' ), array( '€89' ) ),
			'VND' => array( array( '89đ', '89 VNĐ', '89 ₫' ), array( '$89' ) ),
			// Added by a plugin, with the two filters WooCommerce documents for it.
			'ABC' => array( array( '89 ABC', '₳89', 'ABC 89' ), array( '$89', '89 EUR' ) ),
			'IRHT' => array( array( '۸۹ هزار تومان', '89 IRHT' ), array( '۸۹ تومان', '89 IRT' ) ),
			'NOS' => array( array( '89 NOS' ), array( '$89' ) ),
		);
		add_filter( 'woocommerce_currencies', static fn( array $names ): array => $names + array( 'ABC' => 'My coin', 'IRHT' => 'Hezar Toman', 'NOS' => 'No symbol' ) );
		add_filter( 'woocommerce_currency_symbol', static fn( string $symbol, string $code ): string => array( 'ABC' => '₳', 'IRHT' => 'هزار&nbsp;تومان' )[ $code ] ?? $symbol, 10, 2 );
		foreach ( $currencies as $currency => [ $own, $foreign ] ) {
			update_option( 'woocommerce_currency', $currency );
			$wrong = array();
			foreach ( $own as $text ) {
				$plan = $propose( array( 'regular_price' => $text ) );
				if ( '89' !== ( $plan['plan']['regular_price'] ?? '' ) || array() !== $plan['warnings'] ) {
					$wrong[] = $text;
				}
			}
			$check( array() === $wrong, "A store in {$currency} reads its own currency: " . implode( ', ', $wrong ) );
			foreach ( $foreign as $text ) {
				$plan = $propose( array( 'regular_price' => $text, 'price' => 89 ) );
				if ( array( '', '' ) !== array( $plan['plan']['regular_price'] ?? null, $plan['plan']['price'] ?? null ) || ! str_contains( $plan['warnings'][0] ?? '', $text ) || ! str_contains( $plan['warnings'][0], $currency ) ) {
					$wrong[] = $text;
				}
			}
			$check( array() === $wrong, "A store in {$currency} warns about another currency and saves no price: " . implode( ', ', $wrong ) );
		}
		$foreign = $approve( $plan );
		$check( $foreign && '' === $foreign->get_regular_price() && '' === $foreign->get_price(), 'The draft without a readable price has none' );
		update_option( 'woocommerce_currency', 'USD' );

		$cable = $propose( array( 'name' => 'Cable <2m <i>black</i>', 'regular_price' => 5, 'description' => '<p>Width <5 cm and height >3 cm</p>', 'categories' => array( 'Cables <2m' ) ) );
		$check( 'Cable <2m black' === $cable['plan']['name'] && str_contains( implode( ' ', $cable['warnings'] ), 'Cables <2m' ), 'A lone "<" does not cut the product name' );
		$saved = $approve( $cable );
		$check( $saved && 'Cable <2m black' === $saved->get_name() && str_contains( $saved->get_description(), 'Width &lt;5 cm and height' ), 'The name and the description are saved whole' );

		$stocked = $approve( $propose( array( 'regular_price' => 5, 'manage_stock' => true, 'stock_quantity' => '10' ) ) );
		$check( $stocked && 10 === $stocked->get_stock_quantity(), 'A stock quantity written as text is saved' );
		$free = $propose( array( 'regular_price' => 10, 'sale_price' => 12 ) );
		$check( ! empty( $free['ok'] ) && '' === $free['plan']['sale_price'] && 1 === count( $free['warnings'] ), 'A sale price above the regular price is left out and reported' );

		$term        = wp_insert_term( 'Fixture Tea & Coffee ' . wp_generate_password( 6, false, false ), 'product_cat' );
		$category_id = is_wp_error( $term ) ? 0 : (int) $term['term_id'];
		$label       = html_entity_decode( (string) get_term( $category_id )->name, ENT_QUOTES, 'UTF-8' );
		$grouped     = $propose( array( 'regular_price' => 5, 'categories' => array( strtoupper( $label ), 99999999, 'No such <b>shelf</b>' ) ) );
		$check( array( $category_id ) === $grouped['plan']['categories'] && array( $label ) === $grouped['categories'], 'A category is found by name and shown by name' );
		$check( 1 === count( $grouped['warnings'] ) && str_contains( $grouped['warnings'][0], '99999999, No such shelf' ), 'Categories that do not exist are reported in the proposal' );
		$saved = $approve( $grouped );
		$check( $saved && array( $category_id ) === $saved->get_category_ids(), 'The draft gets the category from the proposal' );

		$sku    = 'WSAISA-' . strtoupper( wp_generate_password( 8, false, false ) );
		$first  = $propose( array( 'regular_price' => 5, 'sku' => $sku ) );
		$second = $propose( array( 'regular_price' => 5, 'sku' => $sku ) );
		$check( $sku === $first['plan']['sku'] && $approve( $first )->get_sku() === $sku, 'A free SKU is saved' );
		$late = $post( 'execute', array( 'action_id' => $second['action_id'] ) );
		$check( empty( $late['ok'] ) && 'duplicate_sku' === $late['code'], 'A SKU that was taken after the proposal is refused' );
		$third = $propose( array( 'regular_price' => 5, 'sku' => $sku ) );
		$saved = $approve( $third );
		$check( '' === $third['plan']['sku'] && str_contains( implode( ' ', $third['warnings'] ), $sku ) && $saved && '' === $saved->get_sku(), 'A SKU in use is reported in the proposal, which can still be approved' );
	}
} finally {
	foreach ( $products as $product_id ) {
		wp_delete_post( $product_id, true );
	}
	if ( $category_id > 0 ) {
		wp_delete_term( $category_id, 'product_cat' );
	}
	foreach ( $originals as $option => $value ) {
		if ( $value === $missing ) {
			delete_option( $option );
		} else {
			update_option( $option, $value );
		}
	}
	wp_set_current_user( $original_user_id );
}

$failed = array_filter( $checks, static fn( array $check ): bool => ! $check['ok'] );
foreach ( $checks as $check ) {
	echo ( $check['ok'] ? 'PASS ' : 'FAIL ' ) . $check['name'] . PHP_EOL;
}
echo count( $checks ) . ' checks, ' . count( $failed ) . ' failed' . PHP_EOL;
exit( array() === $failed ? 0 : 1 );
