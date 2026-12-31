<?php
declare(strict_types=1);

namespace WSAISA\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the amount an AI wrote for a price and returns it as "1299.00".
 *
 * A JSON number is unambiguous. In a text, a currency symbol or code is ignored
 * and the separators are read in this order:
 * - a space, an apostrophe or ٬ separates thousands and ٫ is the decimal sign;
 * - with both . and , the last one is the decimal sign;
 * - one that repeats separates thousands;
 * - a single one is the decimal sign, unless exactly three digits follow it.
 *
 * "1.250" and "1,250" can mean 1250 or 1.25. The store decides: without decimals
 * the sign separates thousands; otherwise it separates thousands when it is the
 * store's thousands separator, and is the decimal sign in a store with three
 * decimals. Where that gives no single answer the price is refused, never guessed.
 */
final class ProductPrice {

	public const INVALID   = 'invalid';
	public const AMBIGUOUS = 'ambiguous';

	private int $decimals;
	private string $decimal_separator;
	private string $thousand_separator;

	/** @var string[] Currency symbols and codes, longest first. */
	private array $currency_words;

	/** @param string[] $currency_words Currency symbols and codes that may stand beside an amount. */
	public function __construct( int $decimals = 2, string $decimal_separator = '.', string $thousand_separator = ',', array $currency_words = array() ) {
		$this->decimals           = max( 0, $decimals );
		$this->decimal_separator  = $decimal_separator;
		$this->thousand_separator = $thousand_separator;
		usort( $currency_words, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$this->currency_words = $currency_words;
	}

	/** Read prices the way WooCommerce is set up to write them. */
	public static function for_store(): self {
		if ( ! function_exists( 'wc_get_price_decimals' ) ) {
			return new self();
		}
		$own   = get_woocommerce_currency();
		$words = array();
		foreach ( get_woocommerce_currency_symbols() as $code => $symbol ) {
			$symbol  = html_entity_decode( (string) $symbol, ENT_QUOTES, 'UTF-8' );
			$words[] = (string) $code;
			// "1.5K" is an amount in thousands, not kina: a lone letter counts only in its own store.
			if ( $own === $code || 1 !== preg_match( '/^[A-Za-z]$/', $symbol ) ) {
				$words[] = $symbol;
			}
		}

		return new self( wc_get_price_decimals(), wc_get_price_decimal_separator(), wc_get_price_thousand_separator(), array_filter( $words ) );
	}

	/** Most digits after the decimal sign that a price may have. */
	private function max_fraction(): int {
		return max( 2, $this->decimals );
	}

	/** Whether the value already is an amount as parse() returns it. */
	public function is_canonical( string $value ): bool {
		return 1 === preg_match( '/^[0-9]+(?:\.[0-9]{1,' . $this->max_fraction() . '})?$/', $value );
	}

	/**
	 * @param mixed $raw
	 * @return array{value:string,error:string} The amount, or an empty string when there is none.
	 */
	public function parse( $raw ): array {
		if ( null === $raw || '' === $raw ) {
			return $this->result( '' );
		}
		if ( is_int( $raw ) || is_float( $raw ) ) {
			$rounded = round( (float) $raw, $this->max_fraction() );
			if ( ! is_finite( $rounded ) || $rounded < 0 || abs( $rounded - $raw ) > 0.000001 ) {
				return $this->result( '', self::INVALID );
			}
			$text = number_format( $rounded, $this->max_fraction(), '.', '' );

			return $this->result( rtrim( rtrim( $text, '0' ), '.' ) );
		}
		if ( ! is_string( $raw ) ) {
			return $this->result( '', self::INVALID );
		}

		$text = $this->number_text( $raw );
		if ( '' === $text ) {
			return '' === trim( $raw ) ? $this->result( '' ) : $this->result( '', self::INVALID );
		}
		if ( 1 !== preg_match( "/^[0-9](?:[0-9., '٬٫]*[0-9])?$/u", $text ) ) {
			return $this->result( '', self::INVALID );
		}

		$grouped = 1 === preg_match( "/[ '٬]/u", $text );
		if ( $grouped ) {
			if ( 1 !== preg_match( "/^[0-9]{1,3}(?:[ '٬][0-9]{3})+(?:[.,٫][0-9]+)?$/u", $text ) ) {
				return $this->result( '', self::INVALID );
			}
			$text = (string) preg_replace( "/[ '٬]/u", '', $text );
		}

		$signs = array_values( array_filter( array( '.', ',', '٫' ), static fn( string $sign ): bool => str_contains( $text, $sign ) ) );
		if ( array() === $signs ) {
			return $this->amount( $text, '' );
		}
		if ( count( $signs ) > 1 ) {
			usort( $signs, static fn( string $a, string $b ): int => strrpos( $text, $a ) <=> strrpos( $text, $b ) );
			$decimal = (string) array_pop( $signs );
			$parts   = explode( $decimal, $text );
			$whole   = $this->ungroup( $parts[0], $signs[0] );

			return 1 === count( $signs ) && 2 === count( $parts ) && null !== $whole
				? $this->amount( $whole, $parts[1] )
				: $this->result( '', self::INVALID );
		}

		$sign  = $signs[0];
		$parts = explode( $sign, $text );
		if ( count( $parts ) > 2 ) {
			$whole = '٫' === $sign ? null : $this->ungroup( $text, $sign );

			return null !== $whole ? $this->amount( $whole, '' ) : $this->result( '', self::INVALID );
		}
		if ( $grouped || '٫' === $sign || 3 !== strlen( $parts[1] ) || strlen( $parts[0] ) > 3 || '0' === $parts[0][0] ) {
			return $this->amount( $parts[0], $parts[1] );
		}

		return $this->three_digits( $sign, $parts );
	}

	/**
	 * "1.250" or "1,250": the store's own settings decide what it means.
	 *
	 * @param string[] $parts
	 * @return array{value:string,error:string}
	 */
	private function three_digits( string $sign, array $parts ): array {
		$three_decimals = $this->decimals >= 3;
		$is_thousands   = $sign === $this->thousand_separator;
		if ( 0 === $this->decimals || ( $is_thousands && ! ( $three_decimals && '.' === $sign ) ) ) {
			return $this->amount( $parts[0] . $parts[1], '' );
		}
		if ( $three_decimals && ! $is_thousands && ( '.' === $sign || $sign === $this->decimal_separator ) ) {
			return $this->amount( $parts[0], $parts[1] );
		}

		return $this->result( '', self::AMBIGUOUS );
	}

	/** Remove thousands separators; null when they do not stand between groups of three. */
	private function ungroup( string $text, string $sign ): ?string {
		return 1 === preg_match( '/^[0-9]{1,3}(?:' . preg_quote( $sign, '/' ) . '[0-9]{3})+$/', $text ) ? str_replace( $sign, '', $text ) : null;
	}

	/** @return array{value:string,error:string} */
	private function amount( string $whole, string $fraction ): array {
		if ( strlen( $fraction ) > $this->max_fraction() ) {
			$fraction = rtrim( $fraction, '0' );
		}
		if ( strlen( $fraction ) > $this->max_fraction() || strlen( $whole ) > 15 ) {
			return $this->result( '', self::INVALID );
		}
		$whole = ltrim( $whole, '0' );

		return $this->result( ( '' === $whole ? '0' : $whole ) . ( '' === $fraction ? '' : '.' . $fraction ) );
	}

	/** The text without currency words, in ASCII digits. Anything else in it stays and makes it invalid. */
	private function number_text( string $raw ): string {
		$text = strtr(
			$raw,
			array(
				'۰' => '0',
				'۱' => '1',
				'۲' => '2',
				'۳' => '3',
				'۴' => '4',
				'۵' => '5',
				'۶' => '6',
				'۷' => '7',
				'۸' => '8',
				'۹' => '9',
				'٠' => '0',
				'١' => '1',
				'٢' => '2',
				'٣' => '3',
				'٤' => '4',
				'٥' => '5',
				'٦' => '6',
				'٧' => '7',
				'٨' => '8',
				'٩' => '9',
				'’' => "'",
			)
		);
		// Direction marks and every kind of space, such as the narrow one of French prices.
		$text = (string) preg_replace( '/[\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', $text );
		$text = trim( (string) preg_replace( '/[\s\x{a0}\x{202f}\x{2009}]+/u', ' ', $text ) );
		foreach ( $this->currency_words as $word ) {
			foreach ( array( '/^' . preg_quote( $word, '/' ) . '(?![\p{L}])/iu', '/(?<![\p{L}])' . preg_quote( $word, '/' ) . '$/iu' ) as $pattern ) {
				$rest = preg_replace( $pattern, '', $text, 1, $count );
				if ( null !== $rest && $count > 0 ) {
					$text = $rest;
					break 2;
				}
			}
		}

		// Without WooCommerce's list: any currency symbol, or a code such as USD.
		return trim( (string) preg_replace( '/^(?:[A-Z]{3}(?![A-Za-z])|[A-Z]{0,3}\p{Sc})|(?:(?<![A-Za-z])[A-Z]{3}|\p{Sc})$/u', '', $text ) );
	}

	/** @return array{value:string,error:string} */
	private function result( string $value, string $error = '' ): array {
		return array(
			'value' => $value,
			'error' => $error,
		);
	}
}
