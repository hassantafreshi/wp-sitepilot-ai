<?php
declare(strict_types=1);

namespace WSAISA\Admin;

defined( 'ABSPATH' ) || exit;

use WSAISA\Content\ContentHooks;
use WSAISA\Content\ContentIndexer;
use WSAISA\Content\KnowledgeBase;
use WSAISA\Core\Settings;
use WSAISA\Core\WpConnectors;
use WSAISA\Providers\ProviderManager;
use WSAISA\Security\RateLimiter;

/**
 * Truthful read model for the seven Health checks in the redesign mockup, and an eighth where a proxy hides the visitors' addresses.
 *
 * Only the saved provider configuration is ever tested here. The persisted
 * result deliberately contains an HMAC fingerprint, outcome code, timestamp
 * and latency only; it never stores a credential, endpoint, model or raw
 * provider response.
 */
final class HealthDiagnostics {

	public const OPTION = 'wsaisa_health_diagnostics';

	private const SNAPSHOT_VERSION = 1;

	/**
	 * Build the current seven-check report without making an external request.
	 *
	 * @return array{checked_at:int,checks:array<int,array{id:string,label:string,detail:string,state:string,tone:string}>}
	 */
	public function report(): array {
		$config   = $this->saved_provider_config();
		$snapshot = $this->last_provider_snapshot( $config );

		return array(
			'checked_at' => null === $snapshot ? 0 : $snapshot['checked_at'],
			'checks'     => array_merge(
				array(
					$this->provider_row( $config, $snapshot ),
					$this->api_key_row( $config, $snapshot ),
					$this->key_storage_row( $config ),
					$this->embeddings_row(),
					$this->cron_row(),
					$this->index_freshness_row(),
					$this->runtime_row(),
				),
				$this->hidden_address_rows()
			),
		);
	}

	/**
	 * Run the one permitted outbound provider request, persist its safe result,
	 * then return all seven checks from the current site state.
	 *
	 * @return array{checked_at:int,checks:array<int,array{id:string,label:string,detail:string,state:string,tone:string}>}
	 */
	public function run(): array {
		$config  = $this->saved_provider_config();
		$started = microtime( true );
		$health  = array(
			'ok'   => false,
			'code' => 'invalid_config',
		);

		if ( $this->provider_is_configured( $config ) ) {
			try {
				$health = ProviderManager::build( $config )->health_check();
			} catch ( \Throwable $error ) {
				// Do not persist or display arbitrary provider/server exceptions.
				$health = array(
					'ok'   => false,
					'code' => 'provider_check_failed',
				);
			}
		}

		$ok   = ! empty( $health['ok'] );
		$code = sanitize_key( (string) ( $health['code'] ?? ( $ok ? 'connected' : 'health_failed' ) ) );
		if ( '' === $code ) {
			$code = $ok ? 'connected' : 'health_failed';
		}

		update_option(
			self::OPTION,
			array(
				'version'     => self::SNAPSHOT_VERSION,
				'fingerprint' => $this->provider_fingerprint( $config ),
				'checked_at'  => time(),
				'provider'    => array(
					'ok'         => $ok,
					'code'       => $code,
					'latency_ms' => min( 60000, max( 0, (int) round( ( microtime( true ) - $started ) * 1000 ) ) ),
				),
			),
			false
		);

		return $this->report();
	}

	/**
	 * @param array{provider:string,base_url:string,model:string,api_key:string} $config
	 * @param array{ok:bool,code:string,latency_ms:int,checked_at:int}|null      $snapshot
	 * @return array{id:string,label:string,detail:string,state:string,tone:string}
	 */
	private function provider_row( array $config, ?array $snapshot ): array {
		if ( ! $this->provider_is_configured( $config ) ) {
			return $this->row(
				'provider',
				__( 'Provider reachable', 'whitestudio-ai-site-assistant' ),
				( new ProviderManager() )->missing_message(),
				__( 'Failing', 'whitestudio-ai-site-assistant' ),
				'bad'
			);
		}

		if ( null === $snapshot ) {
			return $this->row(
				'provider',
				__( 'Provider reachable', 'whitestudio-ai-site-assistant' ),
				__( 'Configured, but not checked yet. Run all checks to test the saved provider.', 'whitestudio-ai-site-assistant' ),
				__( 'Not checked', 'whitestudio-ai-site-assistant' ),
				'idle'
			);
		}

		if ( $snapshot['ok'] ) {
			return $this->row(
				'provider',
				__( 'Provider reachable', 'whitestudio-ai-site-assistant' ),
				sprintf(
					/* translators: 1: measured health-check latency in milliseconds, 2: local check timestamp. */
					__( 'The saved provider responded in %1$d ms on %2$s.', 'whitestudio-ai-site-assistant' ),
					$snapshot['latency_ms'],
					$this->checked_label( $snapshot['checked_at'] )
				),
				__( 'Good', 'whitestudio-ai-site-assistant' ),
				'ok'
			);
		}

		return $this->row(
			'provider',
			__( 'Provider reachable', 'whitestudio-ai-site-assistant' ),
			$this->provider_failure_detail( $snapshot['code'] ),
			__( 'Failing', 'whitestudio-ai-site-assistant' ),
			'bad'
		);
	}

	/**
	 * @param array{provider:string,base_url:string,model:string,api_key:string} $config
	 * @param array{ok:bool,code:string,latency_ms:int,checked_at:int}|null      $snapshot
	 * @return array{id:string,label:string,detail:string,state:string,tone:string}
	 */
	private function api_key_row( array $config, ?array $snapshot ): array {
		if ( Settings::uses_wp_ai_client() ) {
			return $this->wordpress_managed_row( 'api_key', __( 'API key', 'whitestudio-ai-site-assistant' ) );
		}
		if ( '' === $config['provider'] ) {
			return $this->no_provider_row( 'api_key', __( 'API key', 'whitestudio-ai-site-assistant' ) );
		}

		if ( '' === $config['api_key'] ) {
			return $this->row(
				'api_key',
				__( 'API key', 'whitestudio-ai-site-assistant' ),
				( new ProviderManager() )->missing_message(),
				__( 'Failing', 'whitestudio-ai-site-assistant' ),
				'bad'
			);
		}

		if ( null === $snapshot ) {
			return $this->row(
				'api_key',
				__( 'API key', 'whitestudio-ai-site-assistant' ),
				__( 'A key is configured but has not been verified by the saved provider check.', 'whitestudio-ai-site-assistant' ),
				__( 'Unknown', 'whitestudio-ai-site-assistant' ),
				'idle'
			);
		}

		if ( $snapshot['ok'] ) {
			return $this->row(
				'api_key',
				__( 'API key', 'whitestudio-ai-site-assistant' ),
				__( 'Accepted during the saved provider check.', 'whitestudio-ai-site-assistant' ),
				__( 'Good', 'whitestudio-ai-site-assistant' ),
				'ok'
			);
		}

		if ( in_array( $snapshot['code'], array( 'no_api_key', 'provider_unauthorized' ), true ) ) {
			return $this->row(
				'api_key',
				__( 'API key', 'whitestudio-ai-site-assistant' ),
				__( 'The saved provider rejected the configured credential. Add or replace the key in Setup & Connection.', 'whitestudio-ai-site-assistant' ),
				__( 'Failing', 'whitestudio-ai-site-assistant' ),
				'bad'
			);
		}

		return $this->row(
			'api_key',
			__( 'API key', 'whitestudio-ai-site-assistant' ),
			__( 'A key is configured, but the last provider check could not verify it.', 'whitestudio-ai-site-assistant' ),
			__( 'Unknown', 'whitestudio-ai-site-assistant' ),
			'warn'
		);
	}

	/**
	 * @param array{provider:string,base_url:string,model:string,api_key:string} $config
	 * @return array{id:string,label:string,detail:string,state:string,tone:string}
	 */
	private function key_storage_row( array $config ): array {
		if ( Settings::uses_wp_ai_client() ) {
			return $this->wordpress_managed_row( 'key_storage', __( 'Key storage', 'whitestudio-ai-site-assistant' ) );
		}
		if ( '' === $config['provider'] ) {
			return $this->no_provider_row( 'key_storage', __( 'Key storage', 'whitestudio-ai-site-assistant' ) );
		}

		$mode   = WpConnectors::get_active_mode();
		$source = WpConnectors::get_effective_api_key_source();

		if ( 'none' === $mode || '' === $config['api_key'] ) {
			return $this->row(
				'key_storage',
				__( 'Key storage', 'whitestudio-ai-site-assistant' ),
				__( 'No readable effective key is available to the saved provider.', 'whitestudio-ai-site-assistant' ),
				__( 'Failing', 'whitestudio-ai-site-assistant' ),
				'bad'
			);
		}

		if ( 'keyvault' === $mode && 'keyvault' === $source ) {
			return $this->row(
				'key_storage',
				__( 'Key storage', 'whitestudio-ai-site-assistant' ),
				__( 'Encrypted in the AI Site Assistant vault on this site.', 'whitestudio-ai-site-assistant' ),
				__( 'Good', 'whitestudio-ai-site-assistant' ),
				'ok'
			);
		}

		$detail = match ( $source ) {
			'environment' => __( 'Supplied by the WSAISA_API_KEY environment variable; the plugin does not store it.', 'whitestudio-ai-site-assistant' ),
			'constant'    => __( 'Supplied by the WSAISA_API_KEY PHP constant; the plugin does not store it.', 'whitestudio-ai-site-assistant' ),
			default       => __( 'Managed by WordPress Connectors; this plugin does not assert its storage encryption.', 'whitestudio-ai-site-assistant' ),
		};

		return $this->row(
			'key_storage',
			__( 'Key storage', 'whitestudio-ai-site-assistant' ),
			$detail,
			__( 'Good', 'whitestudio-ai-site-assistant' ),
			'ok'
		);
	}

	/**
	 * @return array{id:string,label:string,detail:string,state:string,tone:string}
	 */
	private function embeddings_row(): array {
		$manager = new ProviderManager();

		if ( ! $manager->is_configured() ) {
			return $this->row(
				'embeddings',
				__( 'Embeddings', 'whitestudio-ai-site-assistant' ),
				__( 'Configure the AI provider before embedding status can be checked.', 'whitestudio-ai-site-assistant' ),
				__( 'Limited', 'whitestudio-ai-site-assistant' ),
				'warn'
			);
		}

		if ( ! $manager->embeddings_enabled() ) {
			$gap = Settings::get( 'embeddings_enabled', false ) ? Settings::semantic_search_gap( Settings::all(), Settings::has_embedding_key() ) : '';
			return $this->row(
				'embeddings',
				__( 'Embeddings', 'whitestudio-ai-site-assistant' ),
				'' !== $gap ? ProviderManager::semantic_search_message( $gap ) : __( 'Off. Knowledge search falls back to keyword ranking.', 'whitestudio-ai-site-assistant' ),
				__( 'Limited', 'whitestudio-ai-site-assistant' ),
				'warn'
			);
		}

		$kb    = new KnowledgeBase();
		$model = $manager->embedding_model();
		if ( ! $kb->table_exists() ) {
			return $this->row(
				'embeddings',
				__( 'Embeddings', 'whitestudio-ai-site-assistant' ),
				__( 'No Knowledge Base entries have been indexed yet.', 'whitestudio-ai-site-assistant' ),
				__( 'Limited', 'whitestudio-ai-site-assistant' ),
				'warn'
			);
		}

		$stats    = $kb->get_stats();
		$total    = max( 0, (int) ( $stats['total'] ?? 0 ) );
		$embedded = $kb->count_with_embeddings( $model );
		if ( 0 === $total ) {
			return $this->row(
				'embeddings',
				__( 'Embeddings', 'whitestudio-ai-site-assistant' ),
				__( 'No Knowledge Base entries have been indexed yet.', 'whitestudio-ai-site-assistant' ),
				__( 'Limited', 'whitestudio-ai-site-assistant' ),
				'warn'
			);
		}

		if ( $embedded < $total ) {
			return $this->row(
				'embeddings',
				__( 'Embeddings', 'whitestudio-ai-site-assistant' ),
				sprintf(
					/* translators: 1: vector count, 2: indexed-entry count, 3: embedding model identifier. */
					__( '%1$s of %2$s indexed entries have vectors for %3$s.', 'whitestudio-ai-site-assistant' ),
					number_format_i18n( $embedded ),
					number_format_i18n( $total ),
					$model
				),
				__( 'Limited', 'whitestudio-ai-site-assistant' ),
				'warn'
			);
		}

		return $this->row(
			'embeddings',
			__( 'Embeddings', 'whitestudio-ai-site-assistant' ),
			sprintf(
				/* translators: 1: indexed-entry count, 2: embedding model identifier. */
				__( '%1$s indexed entries have vectors for %2$s.', 'whitestudio-ai-site-assistant' ),
				number_format_i18n( $embedded ),
				$model
			),
			__( 'Good', 'whitestudio-ai-site-assistant' ),
			'ok'
		);
	}

	/**
	 * A row about the key while no provider was chosen: whether a key exists does not matter yet.
	 *
	 * @return array{id:string,label:string,detail:string,state:string,tone:string}
	 */
	private function no_provider_row( string $id, string $label ): array {
		return $this->row( $id, $label, __( 'Choose an AI provider first.', 'whitestudio-ai-site-assistant' ), __( 'Not checked', 'whitestudio-ai-site-assistant' ), 'idle' );
	}

	/**
	 * A row about the API key when WordPress itself connects to the AI provider and this plugin needs no key.
	 *
	 * @return array{id:string,label:string,detail:string,state:string,tone:string}
	 */
	private function wordpress_managed_row( string $id, string $label ): array {
		return $this->row(
			$id,
			$label,
			__( 'Managed by WordPress in Settings → Connectors. This plugin needs no key of its own.', 'whitestudio-ai-site-assistant' ),
			__( 'Good', 'whitestudio-ai-site-assistant' ),
			'ok'
		);
	}

	/** When the first waiting index job is due. wp_next_scheduled() needs the post ID each job was queued with. */
	private function next_index_job(): ?int {
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			if ( isset( $hooks[ ContentHooks::CRON_ACTION ] ) ) {
				return (int) $time;
			}
		}

		return null;
	}

	/**
	 * @return array{id:string,label:string,detail:string,state:string,tone:string}
	 */
	private function cron_row(): array {
		$next = $this->next_index_job();
		if ( null !== $next && $next < time() - HOUR_IN_SECONDS ) {
			return $this->row(
				'cron',
				__( 'Background jobs (WP-Cron)', 'whitestudio-ai-site-assistant' ),
				sprintf(
					/* translators: %s: local timestamp at which the oldest waiting index job was due. */
					__( 'An index job has been waiting since %s. Make sure WP-Cron can run, or that a server cron job calls wp-cron.php.', 'whitestudio-ai-site-assistant' ),
					$this->checked_label( $next )
				),
				__( 'Failing', 'whitestudio-ai-site-assistant' ),
				'bad'
			);
		}

		if ( ! (bool) Settings::get( 'kb_auto_index', true ) ) {
			return $this->row(
				'cron',
				__( 'Background jobs (WP-Cron)', 'whitestudio-ai-site-assistant' ),
				__( 'WP-Cron is available, but automatic Knowledge Base indexing is switched off.', 'whitestudio-ai-site-assistant' ),
				__( 'Limited', 'whitestudio-ai-site-assistant' ),
				'warn'
			);
		}

		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return $this->row(
				'cron',
				__( 'Background jobs (WP-Cron)', 'whitestudio-ai-site-assistant' ),
				__( 'DISABLE_WP_CRON is on, so index jobs run only when a server cron job calls wp-cron.php. No job is overdue.', 'whitestudio-ai-site-assistant' ),
				__( 'Limited', 'whitestudio-ai-site-assistant' ),
				'warn'
			);
		}

		if ( null !== $next ) {
			return $this->row(
				'cron',
				__( 'Background jobs (WP-Cron)', 'whitestudio-ai-site-assistant' ),
				sprintf(
					/* translators: %s: local timestamp for the next deferred AI Site Assistant index job. */
					__( 'WP-Cron is enabled; an AI Site Assistant index job is queued for %s.', 'whitestudio-ai-site-assistant' ),
					$this->checked_label( $next )
				),
				__( 'Good', 'whitestudio-ai-site-assistant' ),
				'ok'
			);
		}

		return $this->row(
			'cron',
			__( 'Background jobs (WP-Cron)', 'whitestudio-ai-site-assistant' ),
			__( 'WP-Cron is enabled. No AI Site Assistant index job is currently queued.', 'whitestudio-ai-site-assistant' ),
			__( 'Good', 'whitestudio-ai-site-assistant' ),
			'ok'
		);
	}

	/**
	 * @return array{id:string,label:string,detail:string,state:string,tone:string}
	 */
	private function index_freshness_row(): array {
		$indexer = new ContentIndexer();
		$total   = max( 0, $indexer->get_total_posts() );
		$kb      = new KnowledgeBase();
		$stats   = $kb->table_exists()
			? $kb->get_stats()
			: array(
				'indexed'      => 0,
				'pending'      => 0,
				'last_indexed' => null,
			);
		$indexed = max( 0, (int) ( $stats['indexed'] ?? 0 ) );
		$pending = max( 0, (int) ( $stats['pending'] ?? 0 ) );

		if ( 0 === $total ) {
			return $this->row(
				'index_freshness',
				__( 'Index freshness', 'whitestudio-ai-site-assistant' ),
				__( 'There are no published posts or pages in the current index scope.', 'whitestudio-ai-site-assistant' ),
				__( 'Good', 'whitestudio-ai-site-assistant' ),
				'ok'
			);
		}

		$hidden  = min( $total, $indexer->get_hidden_posts() );
		$total  -= $hidden;
		$skipped = 0 === $hidden ? '' : ' ' . sprintf(
			/* translators: %s: number of published posts and pages that were not indexed because visitors cannot read them. */
			_n( '%s more is left out because visitors cannot read it.', '%s more are left out because visitors cannot read them.', $hidden, 'whitestudio-ai-site-assistant' ),
			number_format_i18n( $hidden )
		);
		if ( 0 === $total ) {
			// A site for members only, or one that was still closed when it was indexed. Only a new pass can tell.
			return $this->row(
				'index_freshness',
				__( 'Index freshness', 'whitestudio-ai-site-assistant' ),
				__( 'Visitors could not read any post or page when your site was last indexed, so none of them has an index entry. If your site is open now, index it again in Site Knowledge.', 'whitestudio-ai-site-assistant' ),
				__( 'Needs attention', 'whitestudio-ai-site-assistant' ),
				'warn'
			);
		}
		$covered = min( $indexed, $total );
		$behind  = max( 0, $total - $covered ) + $pending;
		if ( $behind > 0 ) {
			return $this->row(
				'index_freshness',
				__( 'Index freshness', 'whitestudio-ai-site-assistant' ),
				sprintf(
					/* translators: 1: indexed current-scope count, 2: total current-scope count, 3: remaining/pending count. */
					__( '%1$s of %2$s current sources are indexed; %3$s still need attention.', 'whitestudio-ai-site-assistant' ),
					number_format_i18n( $covered ),
					number_format_i18n( $total ),
					number_format_i18n( $behind )
				) . $skipped,
				__( 'Catching up', 'whitestudio-ai-site-assistant' ),
				'warn'
			);
		}

		$last   = isset( $stats['last_indexed'] ) && is_string( $stats['last_indexed'] )
			? trim( $stats['last_indexed'] )
			: '';
		$detail = sprintf(
			/* translators: 1: indexed current-scope count, 2: total current-scope count. */
			__( '%1$s of %2$s current sources have index entries.', 'whitestudio-ai-site-assistant' ),
			number_format_i18n( $covered ),
			number_format_i18n( $total )
		) . $skipped;
		if ( '' !== $last ) {
			$detail .= ' ' . sprintf(
				/* translators: %s: stored Knowledge Base index timestamp. */
				__( 'Last index update: %s.', 'whitestudio-ai-site-assistant' ),
				KnowledgeBase::time_label( $last )
			);
		}

		return $this->row(
			'index_freshness',
			__( 'Index freshness', 'whitestudio-ai-site-assistant' ),
			$detail,
			__( 'Good', 'whitestudio-ai-site-assistant' ),
			'ok'
		);
	}

	/**
	 * @return array{id:string,label:string,detail:string,state:string,tone:string}
	 */
	private function runtime_row(): array {
		global $wp_version;

		$wordpress = is_string( $wp_version ) && '' !== $wp_version ? $wp_version : '—';

		return $this->row(
			'runtime',
			__( 'PHP and WordPress', 'whitestudio-ai-site-assistant' ),
			sprintf(
				/* translators: 1: PHP version, 2: WordPress version. */
				__( 'PHP %1$s · WordPress %2$s.', 'whitestudio-ai-site-assistant' ),
				PHP_VERSION,
				$wordpress
			),
			__( 'Good', 'whitestudio-ai-site-assistant' ),
			'ok'
		);
	}

	/**
	 * Behind a proxy that does not pass on the visitors' addresses, all visitors share one limit on questions and forms.
	 *
	 * @return array<int, array{id:string,label:string,detail:string,state:string,tone:string}>
	 */
	private function hidden_address_rows(): array {
		// The address of a proxy is one of the private network, or none at all behind a socket. The header is only looked for, never believed.
		if ( ! isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) || has_filter( 'wsaisa_client_ip' )
			|| false !== filter_var( RateLimiter::client_ip(), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return array();
		}

		return array(
			$this->row(
				'visitor_address',
				__( 'Visitor addresses', 'whitestudio-ai-site-assistant' ),
				__( 'Your site runs behind a proxy and sees every visitor with the address of that proxy, so all visitors together share the limits for questions and forms. Ask your host to pass on the visitor’s address, or see the FAQ in the plugin’s readme.', 'whitestudio-ai-site-assistant' ),
				__( 'Limited', 'whitestudio-ai-site-assistant' ),
				'warn'
			),
		);
	}

	/**
	 * @param array{provider:string,base_url:string,model:string,api_key:string} $config
	 * @return array{ok:bool,code:string,latency_ms:int,checked_at:int}|null
	 */
	private function last_provider_snapshot( array $config ): ?array {
		$snapshot = get_option( self::OPTION, array() );
		if ( ! is_array( $snapshot )
			|| self::SNAPSHOT_VERSION !== (int) ( $snapshot['version'] ?? 0 )
			|| ! isset( $snapshot['fingerprint'] )
			|| ! is_string( $snapshot['fingerprint'] )
			|| ! hash_equals( $this->provider_fingerprint( $config ), $snapshot['fingerprint'] )
			|| ! isset( $snapshot['provider'] )
			|| ! is_array( $snapshot['provider'] ) ) {
			return null;
		}

		$checked_at = max( 0, (int) ( $snapshot['checked_at'] ?? 0 ) );
		if ( 0 === $checked_at ) {
			return null;
		}

		return array(
			'ok'         => ! empty( $snapshot['provider']['ok'] ),
			'code'       => sanitize_key( (string) ( $snapshot['provider']['code'] ?? 'health_failed' ) ),
			'latency_ms' => min( 60000, max( 0, (int) ( $snapshot['provider']['latency_ms'] ?? 0 ) ) ),
			'checked_at' => $checked_at,
		);
	}

	/**
	 * @return array{provider:string,base_url:string,model:string,api_key:string}
	 */
	private function saved_provider_config(): array {
		return array(
			'provider' => (string) Settings::get( 'provider', '' ),
			'base_url' => (string) Settings::get( 'base_url', '' ),
			'model'    => (string) Settings::get( 'model', '' ),
			'api_key'  => WpConnectors::get_effective_api_key(),
		);
	}

	/**
	 * @param array{provider:string,base_url:string,model:string,api_key:string} $config
	 */
	private function provider_is_configured( array $config ): bool {
		if ( '' !== trim( $config['provider'] ) && ! Settings::preset_needs_key( $config['provider'] ) ) {
			return '' !== trim( $config['model'] ) && \WSAISA\Providers\WordPressAiClientProvider::is_available();
		}

		return '' !== trim( $config['provider'] )
			&& '' !== trim( $config['base_url'] )
			&& '' !== trim( $config['model'] )
			&& '' !== trim( $config['api_key'] );
	}

	/**
	 * @param array{provider:string,base_url:string,model:string,api_key:string} $config
	 */
	private function provider_fingerprint( array $config ): string {
		$payload = implode(
			"\n",
			array(
				$config['provider'],
				$config['base_url'],
				$config['model'],
				$config['api_key'],
			)
		);

		return hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	private function checked_label( int $timestamp ): string {
		return wp_date(
			get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
			$timestamp
		);
	}

	private function provider_failure_detail( string $code ): string {
		return match ( $code ) {
			'no_api_key'               => __( 'No API key is configured for the saved provider.', 'whitestudio-ai-site-assistant' ),
			'invalid_config'           => __( 'The saved provider configuration is incomplete.', 'whitestudio-ai-site-assistant' ),
			'provider_unreachable'     => __( 'The saved provider did not respond during the last Health check.', 'whitestudio-ai-site-assistant' ),
			'provider_unauthorized'    => __( 'The saved provider rejected the configured credential.', 'whitestudio-ai-site-assistant' ),
			'model_not_found'          => __( 'The saved provider could not use the selected model.', 'whitestudio-ai-site-assistant' ),
			'provider_payment_required' => __( 'The saved provider requires billing or available credit.', 'whitestudio-ai-site-assistant' ),
			'provider_rate_limited'    => __( 'The saved provider rate-limited the last Health check.', 'whitestudio-ai-site-assistant' ),
			default                    => __( 'The saved provider check did not complete. Review Setup & Connection and run all checks again.', 'whitestudio-ai-site-assistant' ),
		};
	}

	/**
	 * @return array{id:string,label:string,detail:string,state:string,tone:string}
	 */
	private function row( string $id, string $label, string $detail, string $state, string $tone ): array {
		return array(
			'id'     => $id,
			'label'  => $label,
			'detail' => $detail,
			'state'  => $state,
			'tone'   => $tone,
		);
	}
}
