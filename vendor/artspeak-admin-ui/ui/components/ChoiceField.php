<?php
/**
 * Checkbox or radio with text and an optional hint (.asp-choice).
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ChoiceField {

	/**
	 * @param array<string, mixed> $args type (checkbox|radio), id, name, value, checked, label, hint, danger, disabled, required
	 */
	public static function render( array $args ): void {
		$type  = 'radio' === ( $args['type'] ?? 'checkbox' ) ? 'radio' : 'checkbox';
		$name  = (string) ( $args['name'] ?? '' );
		$id    = (string) ( $args['id'] ?? '' );
		$hint  = (string) ( $args['hint'] ?? '' );
		$class = ! empty( $args['danger'] ) ? 'asp-choice is-danger' : 'asp-choice';

		printf( '<label class="%s">', esc_attr( $class ) );
		printf(
			'<input type="%s"%s%s value="%s"%s%s%s />',
			esc_attr( $type ),
			'' !== $id ? ' id="' . esc_attr( $id ) . '"' : '',
			'' !== $name ? ' name="' . esc_attr( $name ) . '"' : '',
			esc_attr( (string) ( $args['value'] ?? '1' ) ),
			! empty( $args['checked'] ) ? ' checked' : '',
			! empty( $args['disabled'] ) ? ' disabled' : '',
			! empty( $args['required'] ) ? ' required' : ''
		);
		echo '<span class="asp-choice__text">' . esc_html( (string) ( $args['label'] ?? '' ) );
		if ( '' !== $hint ) {
			echo '<span class="asp-choice__hint">' . esc_html( $hint ) . '</span>';
		}
		echo '</span></label>';
	}
}
