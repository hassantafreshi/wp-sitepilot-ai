<?php
declare(strict_types=1);

namespace WSAISA\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the amount an AI wrote for a price and returns it as "1299.00".
 *
 * A JSON number is unambiguous. In a text, a symbol or code of the store's own
 * currency is ignored; one of another currency makes the price FOREIGN, because
 * its number means another amount. A symbol that several currencies share, such as
 * $, is the store's own where the store uses it. The separators are read in this order:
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
	public const FOREIGN   = 'foreign';

	/** What people also write for a currency beside the symbol WooCommerce lists for it. */
	private const OTHER_WORDS = array(
		'IRR' => array( 'ریال', 'ريال' ),
		'SAR' => array( 'ريال', 'ریال', '﷼', 'SR' ),
		'QAR' => array( 'ريال', 'ریال', '﷼', 'QR' ),
		'OMR' => array( 'ريال', 'ریال', '﷼', 'RO' ),
		'YER' => array( 'ريال', 'ریال' ),
		// The dollar, with the letters used locally or without those WooCommerce puts before it.
		'AUD' => array( 'A$' ),
		'BBD' => array( 'Bds$' ),
		'BMD' => array( 'BD$' ),
		'BND' => array( 'B$' ),
		'BRL' => array( 'BR$' ),
		'BSD' => array( 'B$' ),
		'CAD' => array( 'C$', 'CDN$', 'CAN$' ),
		'COP' => array( 'COL$' ),
		'DOP' => array( '$', 'DO$' ),
		'GYD' => array( 'G$' ),
		'JMD' => array( 'J$' ),
		'KYD' => array( 'CI$' ),
		'LRD' => array( 'L$' ),
		'MXN' => array( 'MEX$' ),
		'NAD' => array( '$', 'NA$' ),
		'SBD' => array( 'SI$' ),
		'SGD' => array( 'S$' ),
		'TWD' => array( '$', 'TW$', 'NTD', '元' ),
		'WST' => array( 'WS$' ),
		'XCD' => array( 'EC$' ),
		// The pound.
		'EGP' => array( 'E£', '£E', '£', 'LE', 'EG£', 'ج.م', 'جنيه' ),
		'GBP' => array( 'UK£' ),
		'LBP' => array( 'L£', '£L', 'LB£', 'LL', 'ليرة' ),
		'SYP' => array( 'S£', '£', 'SY£', 'ليرة' ),
		// A symbol or code WooCommerce lists only for another currency, or not at all.
		'AMD' => array( '֏' ),
		'AWG' => array( 'ƒ' ),
		'BTC' => array( '₿' ),
		'BYN' => array( 'р.', 'р', 'руб.', 'руб' ),
		'CHF' => array( 'Fr.', 'Fr', 'SFr.', 'SFr' ),
		'CNY' => array( 'RMB', '元' ),
		'CRC' => array( '¢' ),
		'GHS' => array( '¢', 'GH¢' ),
		'KES' => array( 'Sh', 'KShs', 'Shs' ),
		'KGS' => array( '⃀' ),
		'LKR' => array( '₨', 'Rs.', 'Rs' ),
		'MDL' => array( 'lei' ),
		'RMB' => array( 'CNY', '元' ),
		'RUB' => array( 'р.', 'р', 'руб.', 'руб' ),
		'UGX' => array( 'USh', 'Sh', 'Shs' ),
		// An abbreviation printed on price tags, where WooCommerce lists a sign or the code alone.
		'AED' => array( 'Dhs.', 'Dhs', 'Dh', 'درهم' ),
		'BDT' => array( 'Tk.', 'Tk' ),
		'BHD' => array( 'BD', 'دينار' ),
		'DZD' => array( 'DA', 'دينار' ),
		'HKD' => array( '元' ),
		'ILS' => array( 'NIS', 'ש"ח', 'ש״ח' ),
		'INR' => array( 'Rs.', 'Rs' ),
		'IQD' => array( 'دينار' ),
		'JOD' => array( 'JD', 'دينار' ),
		'JPY' => array( '円' ),
		'KRW' => array( '원' ),
		'KWD' => array( 'KD', 'دينار' ),
		'KZT' => array( 'тг.', 'тг' ),
		'LYD' => array( 'LD', 'دينار' ),
		'MAD' => array( 'Dhs.', 'Dhs', 'Dh', 'درهم' ),
		'MOP' => array( '元' ),
		'MUR' => array( 'Rs.', 'Rs' ),
		'NPR' => array( 'Rs.', 'Rs' ),
		'PKR' => array( 'Rs.', 'Rs' ),
		'PYG' => array( 'Gs.', 'Gs' ),
		'SCR' => array( 'Rs.', 'Rs' ),
		'SDG' => array( 'SD£', 'جنيه' ),
		'SOS' => array( 'Shs' ),
		'THB' => array( 'บาท' ),
		'TND' => array( 'DT', 'دينار' ),
		'TRY' => array( 'TL' ),
		'TZS' => array( 'TSh', 'Shs' ),
		'UAH' => array( 'грн.', 'грн' ),
		'VND' => array( 'đ', 'VNĐ' ),
		'XAF' => array( 'FCFA', 'F CFA', 'CFAF' ),
		'XOF' => array( 'FCFA', 'F CFA', 'CFAF' ),
		'XPF' => array( 'CFP', 'F CFP', 'FCFP', 'CFPF' ),
	);

	private int $decimals;
	private string $decimal_separator;
	private string $thousand_separator;

	/** @var string[] Symbols and codes of the store's currency, longest first. */
	private array $currency_words;

	/** @var string[]|null Symbols and codes of the other currencies, longest first; null when they are not known. */
	private ?array $foreign_words;
	private string $currency;

	/**
	 * @param string[]      $currency_words Symbols and codes of the store's currency, which may stand beside an amount.
	 * @param string[]|null $foreign_words  Those of every other currency. Without them any currency is accepted.
	 * @param string        $currency       Code of the store's currency.
	 */
	public function __construct( int $decimals = 2, string $decimal_separator = '.', string $thousand_separator = ',', array $currency_words = array(), ?array $foreign_words = null, string $currency = '' ) {
		$this->decimals           = max( 0, $decimals );
		$this->decimal_separator  = $decimal_separator;
		$this->thousand_separator = $thousand_separator;
		$this->currency           = $currency;

		$longest_first = static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a );
		usort( $currency_words, $longest_first );
		$this->currency_words = $currency_words;
		if ( null !== $foreign_words ) {
			usort( $foreign_words, $longest_first );
		}
		$this->foreign_words = $foreign_words;
	}

	/** Read prices the way WooCommerce is set up to write them. */
	public static function for_store(): self {
		if ( ! function_exists( 'wc_get_price_decimals' ) ) {
			return new self();
		}
		$own     = get_woocommerce_currency();
		$words   = self::words( $own, get_woocommerce_currency_symbol( $own ) );
		$foreign = array();
		foreach ( get_woocommerce_currency_symbols() as $code => $symbol ) {
			$code = (string) $code;
			if ( $own === $code ) {
				// A plugin can change or add the symbol of one currency, which this list does not show.
				$words = array_merge( $words, self::words( $code, (string) $symbol ) );
			} elseif ( 1 !== preg_match( '/^[A-Za-z]$/', (string) $symbol ) ) {
				$foreign = array_merge( $foreign, self::words( $code, (string) $symbol ) );
			} else {
				// "1.5K" is an amount in thousands, not kina: a lone letter counts only in its own store.
				$foreign = array_merge( $foreign, array( $code ), self::OTHER_WORDS[ $code ] ?? array() );
			}
		}
		$real    = static fn( string $word ): bool => '' !== trim( $word, '.' );
		$words   = array_filter( array_unique( $words ), $real );
		$foreign = array_filter( array_diff( array_unique( $foreign ), $words ), $real );

		return new self( wc_get_price_decimals(), wc_get_price_decimal_separator(), wc_get_price_thousand_separator(), $words, $foreign, $own );
	}

	/**
	 * What may stand beside an amount in this currency.
	 *
	 * @return string[]
	 */
	private static function words( string $code, string $symbol ): array {
		$symbol = self::plain_spaces( html_entity_decode( $symbol, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $symbol ) {
			return array_merge( array( $code ), self::OTHER_WORDS[ $code ] ?? array() );
		}
		$country = substr( $code, 0, 2 );

		// "kr." and "kr" are the same symbol, and "US$" or the French "$US" names the dollar that is meant.
		return array_merge(
			array( $code, $symbol, rtrim( $symbol, '.' ) . '.', rtrim( $symbol, '.' ), $country . $symbol, $symbol . $country ),
			self::OTHER_WORDS[ $code ] ?? array()
		);
	}

	/** The text without direction marks and with one ordinary space for every kind of space, such as the narrow one of French prices. */
	private static function plain_spaces( string $text ): string {
		$text = (string) preg_replace( '/[\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', $text );

		return trim( (string) preg_replace( '/[\s\x{a0}\x{202f}\x{2009}]+/u', ' ', $text ) );
	}

	/** Code of the store's currency, such as USD. */
	public function currency(): string {
		return $this->currency;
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
		if ( null === $raw || false === $raw || '' === $raw ) {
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
		if ( null === $text ) {
			return $this->result( '', self::FOREIGN );
		}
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

	/** The text without currency words, in ASCII digits; null when it names another currency. Anything else in it stays and makes it invalid. */
	private function number_text( string $raw ): ?string {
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
				'＄' => '$',
				'￡' => '£',
				'￥' => '¥',
				'￦' => '₩',
			)
		);
		$text = self::plain_spaces( $text );
		// Twice, for "$29.99 USD".
		$text = $this->without_word( $this->without_word( $text, $this->currency_words ), $this->currency_words );
		if ( null === $this->foreign_words ) {
			// Without WooCommerce's list: any currency symbol, or a code such as USD.
			return trim( (string) preg_replace( '/^(?:[A-Z]{3}(?![A-Za-z])|[A-Z]{0,3}\p{Sc})|(?:(?<![A-Za-z])[A-Z]{3}|\p{Sc})$/u', '', $text ) );
		}

		return $text !== $this->without_word( $text, $this->foreign_words ) || 1 === preg_match( '/^[A-Z]{0,3}\p{Sc}.*[0-9]|[0-9].*\p{Sc}$/u', $text ) ? null : $text;
	}

	/**
	 * The text without the first of these words that stands at its start or end.
	 *
	 * @param string[] $words
	 */
	private function without_word( string $text, array $words ): string {
		foreach ( $words as $word ) {
			foreach ( array( '/^' . preg_quote( $word, '/' ) . '(?![\p{L}])/iu', '/(?<![\p{L}])' . preg_quote( $word, '/' ) . '$/iu' ) as $pattern ) {
				$rest = preg_replace( $pattern, '', $text, 1, $count );
				if ( null !== $rest && $count > 0 ) {
					return trim( $rest );
				}
			}
		}

		return $text;
	}

	/** @return array{value:string,error:string} */
	private function result( string $value, string $error = '' ): array {
		return array(
			'value' => $value,
			'error' => $error,
		);
	}
}
