<?php
/**
 * Labeled field wrapper.
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FieldGroup {

	public static function open( string $id = '', string $label = '', string $hint = '', string $for = '' ): void {
		printf( '<div class="asp-field"%s>', '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' );
		if ( '' !== $label ) {
			printf(
				'<label class="asp-field__label"%s>%s</label>',
				'' !== $for ? ' for="' . esc_attr( $for ) . '"' : '',
				esc_html( $label )
			);
		}
		if ( '' !== $hint ) {
			echo '<span class="asp-field__hint">' . esc_html( $hint ) . '</span>';
		}
	}

	public static function close(): void {
		echo '</div>';
	}
}
