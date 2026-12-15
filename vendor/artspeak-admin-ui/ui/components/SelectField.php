<?php
/**
 * Styled select.
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SelectField {

	/**
	 * @param array<string, string> $options value => label
	 */
	public static function render( string $id, string $name, array $options, string $value = '', string $class = 'asp-select' ): void {
		printf(
			'<select class="%s" id="%s" name="%s">',
			esc_attr( $class ),
			esc_attr( $id ),
			esc_attr( $name )
		);
		foreach ( $options as $opt_value => $opt_label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( (string) $opt_value ),
				selected( $value, (string) $opt_value, false ),
				esc_html( (string) $opt_label )
			);
		}
		echo '</select>';
	}
}
