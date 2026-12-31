<?php
declare(strict_types=1);

namespace WSAISA\Connectors;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the registered connectors by ID.
 *
 * Callers select a connector by its ID. In particular, a generic form request
 * must never silently become an Easy Form Builder write merely because EFB was
 * activated after the request was made.
 */
final class ConnectorRegistry {

	/** @var ConnectorInterface[] */
	private array $connectors = array();

	public function register( ConnectorInterface $connector ): void {
		$this->connectors[ $connector->get_id() ] = $connector;
	}

	/** @return ConnectorInterface[] */
	public function all(): array {
		return array_values( $this->connectors );
	}

	public function get( string $id ): ?ConnectorInterface {
		return $this->connectors[ $id ] ?? null;
	}
}
