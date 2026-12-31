<?php
declare(strict_types=1);

namespace WSAISA\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Allow-lists for wp_kses() on markup the plugin builds itself.
 *
 * Every icon, pill, chat widget and public form is passed through wp_kses()
 * with these rules right before it is printed, so output is escaped at the
 * point of echo instead of being trusted because "the builder escaped it".
 * The lists name exactly the tags and attributes the plugin's own templates
 * use; anything else is stripped.
 */
final class Kses {

	/** @var array<string, array<string, bool>>|null */
	private static ?array $rules = null;

	/**
	 * Allowed tags and attributes for plugin-generated markup.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function rules(): array {
		if ( null !== self::$rules ) {
			return self::$rules;
		}

		$global = array(
			'class'            => true,
			'id'               => true,
			'role'             => true,
			'dir'              => true,
			'lang'             => true,
			'title'            => true,
			'tabindex'         => true,
			'hidden'           => true,
			'style'            => true,
			'data-*'           => true,
			'aria-atomic'      => true,
			'aria-busy'        => true,
			'aria-controls'    => true,
			'aria-current'     => true,
			'aria-describedby' => true,
			'aria-disabled'    => true,
			'aria-expanded'    => true,
			'aria-haspopup'    => true,
			'aria-hidden'      => true,
			'aria-invalid'     => true,
			'aria-label'       => true,
			'aria-labelledby'  => true,
			'aria-live'        => true,
			'aria-modal'       => true,
			'aria-pressed'     => true,
			'aria-required'    => true,
			'aria-selected'    => true,
		);

		$svg_presentation = array(
			'fill'              => true,
			'fill-rule'         => true,
			'clip-rule'         => true,
			'stroke'            => true,
			'stroke-width'      => true,
			'stroke-linecap'    => true,
			'stroke-linejoin'   => true,
			'stroke-dasharray'  => true,
			'stroke-dashoffset' => true,
			'opacity'           => true,
			'fill-opacity'      => true,
			'stroke-opacity'    => true,
			'transform'         => true,
		);

		$html = array(
			'a'              => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'aside'          => array(),
			'br'             => array(),
			'button'         => array(
				'type'     => true,
				'name'     => true,
				'value'    => true,
				'disabled' => true,
			),
			'code'           => array(),
			'div'            => array(),
			'em'             => array(),
			'fieldset'       => array(),
			'form'           => array(
				'action'     => true,
				'method'     => true,
				'novalidate' => true,
				'enctype'    => true,
			),
			'h1'             => array(),
			'h2'             => array(),
			'h3'             => array(),
			'h4'             => array(),
			'hr'             => array(),
			'img'            => array(
				'src'      => true,
				'alt'      => true,
				'width'    => true,
				'height'   => true,
				'loading'  => true,
				'decoding' => true,
			),
			'input'          => array(
				'type'         => true,
				'name'         => true,
				'value'        => true,
				'placeholder'  => true,
				'required'     => true,
				'disabled'     => true,
				'readonly'     => true,
				'checked'      => true,
				'autocomplete' => true,
				'inputmode'    => true,
				'maxlength'    => true,
				'minlength'    => true,
				'pattern'      => true,
				'min'          => true,
				'max'          => true,
				'step'         => true,
				'accept'       => true,
				'multiple'     => true,
				'size'         => true,
			),
			'label'          => array( 'for' => true ),
			'legend'         => array(),
			'li'             => array(),
			'nav'            => array(),
			'ol'             => array(),
			'optgroup'       => array( 'label' => true ),
			'option'         => array(
				'value'    => true,
				'selected' => true,
				'disabled' => true,
			),
			'p'              => array(),
			'select'         => array(
				'name'         => true,
				'required'     => true,
				'disabled'     => true,
				'multiple'     => true,
				'autocomplete' => true,
			),
			'small'          => array(),
			'span'           => array(),
			'strong'         => array(),
			'template'       => array(),
			'textarea'       => array(
				'name'         => true,
				'rows'         => true,
				'cols'         => true,
				'placeholder'  => true,
				'required'     => true,
				'disabled'     => true,
				'readonly'     => true,
				'maxlength'    => true,
				'minlength'    => true,
				'autocomplete' => true,
				'inputmode'    => true,
			),
			'ul'             => array(),
			// Inline SVG. Element and attribute names are lower-case because
			// wp_kses() compares them lower-cased; the HTML parser restores the
			// SVG camel-case spelling (viewBox, linearGradient) when it builds
			// the DOM.
			'svg'            => array(
				'xmlns'               => true,
				'width'               => true,
				'height'              => true,
				'viewbox'             => true,
				'focusable'           => true,
				'preserveaspectratio' => true,
			) + $svg_presentation,
			'g'              => $svg_presentation,
			'defs'           => array(),
			'title'          => array(),
			'path'           => array( 'd' => true ) + $svg_presentation,
			'circle'         => array(
				'cx' => true,
				'cy' => true,
				'r'  => true,
			) + $svg_presentation,
			'ellipse'        => array(
				'cx' => true,
				'cy' => true,
				'rx' => true,
				'ry' => true,
			) + $svg_presentation,
			'rect'           => array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'ry'     => true,
			) + $svg_presentation,
			'line'           => array(
				'x1' => true,
				'y1' => true,
				'x2' => true,
				'y2' => true,
			) + $svg_presentation,
			'polyline'       => array( 'points' => true ) + $svg_presentation,
			'polygon'        => array( 'points' => true ) + $svg_presentation,
			'text'           => array(
				'x'                 => true,
				'y'                 => true,
				'font-size'         => true,
				'font-weight'       => true,
				'font-family'       => true,
				'text-anchor'       => true,
				'dominant-baseline' => true,
			) + $svg_presentation,
			'lineargradient' => array(
				'x1'            => true,
				'y1'            => true,
				'x2'            => true,
				'y2'            => true,
				'gradientunits' => true,
			),
			'stop'           => array(
				'offset'       => true,
				'stop-color'   => true,
				'stop-opacity' => true,
			),
		);

		foreach ( $html as $tag => $attributes ) {
			$html[ $tag ] = $attributes + $global;
		}

		self::$rules = $html;

		return self::$rules;
	}

	/**
	 * URL protocols allowed in plugin markup: WordPress' list plus `data`, which
	 * the chat widget needs for an administrator's uploaded raster icon. Only
	 * `data:image/png|jpeg|gif|webp` values are ever stored for those icons.
	 *
	 * @return string[]
	 */
	public static function protocols(): array {
		return array_values( array_unique( array_merge( wp_allowed_protocols(), array( 'data' ) ) ) );
	}
}
