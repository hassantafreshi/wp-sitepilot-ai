<?php
declare(strict_types=1);

namespace WSAISA\Connectors;

defined( 'ABSPATH' ) || exit;

use WSAISA\Execution\ActionStore;
use WSAISA\Logging\Logger;
use WSAISA\Providers\ProviderException;
use WSAISA\Providers\ProviderManager;
use WSAISA\Skills\AiValue;
use WSAISA\Skills\ProductPlanValidator;
use WSAISA\Support\Text;

/**
 * Store Assistant product workflow.
 *
 * Proposes one simple product and, after an explicit approval, saves it as a
 * draft for the store manager to review and publish in WooCommerce. The
 * approval is user-scoped, expires after 15 minutes as a replay guard and is
 * claimed atomically.
 */
final class WooCommerceProductSkill {

	private Logger $logger;
	private ActionStore $store;

	public function __construct( ?ActionStore $store = null, ?Logger $logger = null ) {
		$this->logger = $logger ?? new Logger();
		$this->store  = $store ?? new ActionStore();
	}

	/** @return array<string,mixed> */
	public function plan( string $prompt ): array {
		if ( ! $this->ready() ) {
			return $this->failure( 'connector_not_available', __( 'Turn on Store Assistant in Integrations and make sure WooCommerce is active and your account can manage products.', 'whitestudio-ai-site-assistant' ) );
		}

		$manager = new ProviderManager();
		if ( ! $manager->is_configured() ) {
			return $this->failure( 'provider_not_configured', __( 'AI provider not configured.', 'whitestudio-ai-site-assistant' ) );
		}

		// WordPress stores "Tea & Coffee" as "Tea &amp; Coffee"; the AI and the review get the name itself.
		$categories       = array_map( static fn( $name ): string => html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ), WooCommerceConnector::get_categories() );
		$category_context = array();
		foreach ( $categories as $id => $name ) {
			$category_context[] = sprintf( '%d: %s', (int) $id, $name );
		}

		$system_prompt = "You are WhiteStudio AI Site Assistant. Create a proposal for exactly one WooCommerce simple product.\n"
			. "Respond only with a JSON object matching this schema:\n"
			. '{"name":"string","description":"string","short_description":"string","price":"29.99","regular_price":"29.99","sale_price":"","categories":[1],"sku":"string","weight":"","stock_status":"instock|outofstock|onbackorder","stock_quantity":0,"manage_stock":false,"status":"draft","type":"simple"}' . "\n"
			. "Rules: status must be draft, type must be simple, omit fields you cannot infer, never propose an edit or a publish action.\n"
			. sprintf( "Prices are in %s. %s Leave sale_price empty without a sale.\n", get_woocommerce_currency(), $this->price_rule() )
			. sprintf( "weight is a plain number in %s.\n", (string) get_option( 'woocommerce_weight_unit', 'kg' ) )
			. ( $category_context ? "Available categories (use IDs only when relevant):\n" . implode( "\n", $category_context ) : '' );

		if ( wc_get_price_decimals() >= 3 ) {
			$system_prompt = str_replace( '"29.99"', '29.125', $system_prompt );
		}

		try {
			$plan = $manager->make()->generate_structured_output( $system_prompt, $prompt );

			[ $ids, $unknown ]  = $this->match_categories( $plan['categories'] ?? array(), $categories );
			$plan['categories'] = $ids;
			$normalized         = ( new ProductPlanValidator() )->normalize( $plan );
			if ( array() !== $normalized['errors'] ) {
				return array(
					'ok'     => false,
					'code'   => 'validation_failed',
					'errors' => $normalized['errors'],
				);
			}

			$clean_plan = $normalized['plan'];
			$warnings   = $normalized['warnings'];
			if ( array() !== $unknown ) {
				$warnings[] = sprintf(
					/* translators: %s: comma-separated category names or IDs. */
					__( 'Your store does not have these categories, so they were left out: %s', 'whitestudio-ai-site-assistant' ),
					implode( ', ', $unknown )
				);
			}
			if ( $this->sku_is_taken( $clean_plan['sku'] ) ) {
				$warnings[] = sprintf(
					/* translators: %s: product SKU. */
					__( 'Another product already has the SKU “%s”, so the draft gets no SKU. Add one in WooCommerce.', 'whitestudio-ai-site-assistant' ),
					$clean_plan['sku']
				);
				$clean_plan['sku'] = '';
			}
			$action_id  = $this->store->create( $clean_plan, 'woocommerce_product_draft' );
			$this->logger->info( 'woo.draft.plan_created', 'WooCommerce product draft plan generated.', array( 'category_count' => count( $clean_plan['categories'] ) ) );

			return array(
				'ok'         => true,
				'code'       => 'ok',
				'plan'       => $clean_plan,
				// For the review only: what the plan holds as IDs and plain numbers, and what was left out.
				'categories' => array_values( array_intersect_key( $categories, array_flip( $clean_plan['categories'] ) ) ),
				'currency'   => get_woocommerce_currency(),
				'warnings'   => $warnings,
				'action_id'  => $action_id,
				'expires_at' => time() + ActionStore::ttl(),
			);
		} catch ( ProviderException $e ) {
			$this->logger->error( 'woo.draft.plan_failed', $e->getMessage() );
			return $this->failure( $e->error_code(), $e->user_message() );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'woo.draft.plan_failed', $e->getMessage() );
			return $this->failure( 'provider_error', __( 'The product proposal could not be created. Please try again.', 'whitestudio-ai-site-assistant' ) );
		}
	}

	/** @return array<string,mixed> */
	public function execute( string $action_id ): array {
		if ( ! $this->ready() ) {
			return $this->failure( 'connector_not_available', __( 'Turn on Store Assistant in Integrations and make sure WooCommerce is active and your account can manage products.', 'whitestudio-ai-site-assistant' ) );
		}

		$claim = $this->store->claim( $action_id, get_current_user_id(), 'woocommerce_product_draft' );
		if ( 'missing' === $claim['status'] ) {
			return $this->failure( 'action_expired', __( 'This product proposal has expired. Please create a new proposal.', 'whitestudio-ai-site-assistant' ) );
		}
		if ( 'forbidden' === $claim['status'] ) {
			return $this->failure( 'permission_denied', __( 'You are not allowed to approve this product proposal.', 'whitestudio-ai-site-assistant' ) );
		}
		if ( 'already_claimed' === $claim['status'] ) {
			return $this->failure( 'action_already_processed', __( 'This product proposal is already being processed or has already been used.', 'whitestudio-ai-site-assistant' ) );
		}
		if ( 'wrong_connector' === $claim['status'] ) {
			return $this->failure( 'invalid_action', __( 'This approval is not a WooCommerce product draft.', 'whitestudio-ai-site-assistant' ) );
		}

		$record = (array) ( $claim['record'] ?? array() );
		if ( 'woocommerce_product_draft' !== (string) ( $record['connector_id'] ?? '' ) ) {
			return $this->failure( 'invalid_action', __( 'This approval is not a WooCommerce product draft.', 'whitestudio-ai-site-assistant' ) );
		}
		$plan       = (array) ( $record['plan'] ?? array() );
		$validation = ( new ProductPlanValidator() )->validate( $plan );
		if ( ! $validation['ok'] ) {
			return array(
				'ok'     => false,
				'code'   => 'invalid_payload',
				'errors' => $validation['errors'],
			);
		}

		try {
			return $this->create_draft( $plan );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'woo.draft.create_failed', $e->getMessage() );
			return $this->failure( 'execution_failed', __( 'The product draft could not be created. Please try again.', 'whitestudio-ai-site-assistant' ) );
		}
	}

	/** @param array<string,mixed> $plan @return array<string,mixed> */
	private function create_draft( array $plan ): array {
		$sku = (string) ( $plan['sku'] ?? '' );
		if ( $this->sku_is_taken( $sku ) ) {
			return $this->failure( 'duplicate_sku', __( 'A product with this SKU was added in the meantime. Nothing was created. Propose the product again.', 'whitestudio-ai-site-assistant' ) );
		}

		$product = new \WC_Product_Simple();
		$product->set_name( (string) $plan['name'] );
		$product->set_status( 'draft' );
		$product->set_description( (string) ( $plan['description'] ?? '' ) );
		$product->set_short_description( (string) ( $plan['short_description'] ?? '' ) );
		$product->set_regular_price( (string) ( $plan['regular_price'] ?? '' ) );
		if ( '' !== (string) ( $plan['sale_price'] ?? '' ) ) {
			$product->set_sale_price( (string) $plan['sale_price'] );
		}
		$product->set_stock_status( (string) ( $plan['stock_status'] ?? 'instock' ) );
		$product->set_manage_stock( ! empty( $plan['manage_stock'] ) );
		if ( ! empty( $plan['manage_stock'] ) ) {
			$product->set_stock_quantity( (int) ( $plan['stock_quantity'] ?? 0 ) );
		}
		$product->set_sku( $sku );
		$product->set_weight( (string) ( $plan['weight'] ?? '' ) );
		$product->set_category_ids( array_values( array_intersect( (array) $plan['categories'], array_keys( WooCommerceConnector::get_categories() ) ) ) );
		$product->update_meta_data( '_wsaisa_generated', '1' );
		$product_id = $product->save();

		if ( $product_id <= 0 ) {
			throw new \RuntimeException( 'WooCommerce did not return a product ID.' );
		}
		$this->logger->info( 'woo.draft.created', 'WooCommerce product draft created.', array( 'product_id' => $product_id ) );
		return array(
			'ok'          => true,
			'code'        => 'ok',
			'product_id'  => $product_id,
			'edit_url'    => admin_url( 'post.php?post=' . $product_id . '&action=edit' ),
			'product_url' => get_permalink( $product_id ),
			'message'     => __( 'Product draft created. Review it in WooCommerce before publishing.', 'whitestudio-ai-site-assistant' ),
		);
	}

	/**
	 * How the AI has to write a price, in a form ProductPrice reads without doubt. With three
	 * decimals the text "12.500" can also mean 12500; a JSON number cannot.
	 */
	private function price_rule(): string {
		return wc_get_price_decimals() >= 3
			? 'Write every price as a JSON number without quotes, with a dot before the decimals: no currency symbol and no thousands separator. Twelve and a half is 12.5, twelve thousand five hundred is 12500.'
			: 'Write every price as a plain number with a dot before the decimals: no currency symbol and no thousands separator (1299.00).';
	}

	private function sku_is_taken( string $sku ): bool {
		return '' !== $sku && function_exists( 'wc_get_product_id_by_sku' ) && wc_get_product_id_by_sku( $sku ) > 0;
	}

	/**
	 * Match the AI's categories, by ID or by name, with the ones of the store.
	 *
	 * @param mixed             $raw
	 * @param array<int,string> $categories
	 * @return array{0:array<int,int>,1:array<int,string>} IDs that exist, and the text of the others.
	 */
	private function match_categories( $raw, array $categories ): array {
		$ids     = array();
		$unknown = array();
		// WordPress has no replacement for mb_strtolower() when the mbstring extension is missing.
		$fold = static fn( string $text ): string => function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
		foreach ( (array) $raw as $category ) {
			if ( is_array( $category ) ) {
				$category = $category['id'] ?? ( $category['name'] ?? '' );
			}
			$text = trim( Text::without_tags( AiValue::text( $category ) ) );
			if ( '' === $text ) {
				continue;
			}
			$id = ctype_digit( $text ) && isset( $categories[ (int) $text ] ) ? (int) $text : 0;
			foreach ( $categories as $known_id => $name ) {
				if ( 0 === $id && $fold( $name ) === $fold( $text ) ) {
					$id = (int) $known_id;
				}
			}
			if ( $id > 0 ) {
				$ids[] = $id;
			} else {
				$unknown[] = $text;
			}
		}

		return array( array_values( array_unique( $ids ) ), array_values( array_unique( $unknown ) ) );
	}

	private function ready(): bool {
		return WooCommerceConnector::is_active()
			&& WooCommerceConnector::is_ai_enabled()
			&& WooCommerceConnector::current_user_can_manage();
	}

	/** @return array{ok:false,code:string,errors:array<int,string>} */
	private function failure( string $code, string $message ): array {
		return array(
			'ok'     => false,
			'code'   => $code,
			'errors' => array( $message ),
		);
	}
}
