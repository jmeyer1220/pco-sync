<?php
/**
 * Accessible checkbox styled as an asp- toggle.
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ToggleField {

	public static function render( string $id, bool $on, string $class = '', string $aria = '', string $name = '' ): void {
		$classes = trim( 'asp-toggle__input ' . $class );
		echo '<label class="asp-toggle">';
		if ( '' !== $name ) {
			printf(
				'<input type="hidden" name="%s" value="0" />',
				esc_attr( $name )
			);
		}
		printf(
			'<input class="%s" type="checkbox"%s data-rule-id="%s" value="1"%s%s />',
			esc_attr( $classes ),
			'' !== $name ? ' name="' . esc_attr( $name ) . '"' : '',
			esc_attr( $id ),
			$on ? ' checked' : '',
			'' !== $aria ? ' aria-label="' . esc_attr( sprintf( __( 'Enable %s', 'artspeak-framework' ), $aria ) ) . '"' : ''
		);
		echo '<span class="asp-toggle__track" aria-hidden="true"></span>';
		echo '</label>';
	}
}
