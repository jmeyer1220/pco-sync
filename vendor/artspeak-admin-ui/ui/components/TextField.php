<?php
/**
 * Text input, search, password (never echoes a saved value), or lined glossary textarea.
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TextField {

	/**
	 * @param array<string, mixed> $args type, id, name, value, placeholder, class, describedby;
	 *                                   for type password: saved (bool), autocomplete
	 */
	public static function render( array $args ): void {
		$type        = (string) ( $args['type'] ?? 'text' );
		$id          = (string) ( $args['id'] ?? '' );
		$name        = (string) ( $args['name'] ?? '' );
		$value       = (string) ( $args['value'] ?? '' );
		$placeholder = (string) ( $args['placeholder'] ?? '' );

		if ( 'textarea' === $type || 'glossary' === $type ) {
			$wrap    = 'glossary' === $type;
			$compact = ! empty( $args['compact'] );
			if ( $wrap ) {
				printf( '<div class="%s">', esc_attr( $compact ? 'asp-glossary asp-glossary--compact' : 'asp-glossary' ) );
			}
			printf(
				'<textarea%s%s%s>%s</textarea>',
				'' !== $id ? ' id="' . esc_attr( $id ) . '"' : '',
				'' !== $name ? ' name="' . esc_attr( $name ) . '"' : '',
				'' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : '',
				esc_textarea( $value )
			);
			if ( $wrap ) {
				echo '</div>';
			}
			return;
		}

		if ( 'password' === $type ) {
			self::render_password( $id, $name, $args );
			return;
		}

		$input_type = in_array( $type, array( 'search', 'text', 'url', 'email' ), true ) ? $type : 'text';
		$class      = (string) ( $args['class'] ?? ( 'search' === $input_type ? '' : '' ) );
		printf(
			'<input type="%s"%s%s%s%s value="%s" />',
			esc_attr( $input_type ),
			'' !== $id ? ' id="' . esc_attr( $id ) . '"' : '',
			'' !== $name ? ' name="' . esc_attr( $name ) . '"' : '',
			'' !== $class ? ' class="' . esc_attr( $class ) . '"' : '',
			'' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : '',
			esc_attr( $value )
		);
	}

	/**
	 * Secret input. The value attribute is always empty: a saved secret is never printed,
	 * not even masked. When one is saved, the placeholder and hint say so, and a blank
	 * submit keeps it (see keep_or_replace()).
	 *
	 * @param array<string, mixed> $args
	 */
	private static function render_password( string $id, string $name, array $args ): void {
		$saved        = ! empty( $args['saved'] );
		$placeholder  = (string) ( $args['placeholder'] ?? ( $saved ? __( 'Saved. Leave blank to keep.', 'artspeak-framework' ) : '' ) );
		$autocomplete = (string) ( $args['autocomplete'] ?? 'new-password' );
		$describedby  = (string) ( $args['describedby'] ?? '' );
		printf(
			'<input type="password" class="asp-secret"%s%s value="" autocomplete="%s" spellcheck="false"%s%s data-saved="%s" />',
			'' !== $id ? ' id="' . esc_attr( $id ) . '"' : '',
			'' !== $name ? ' name="' . esc_attr( $name ) . '"' : '',
			esc_attr( $autocomplete ),
			'' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : '',
			'' !== $describedby ? ' aria-describedby="' . esc_attr( $describedby ) . '"' : '',
			$saved ? '1' : '0'
		);
	}

	/**
	 * Save-side partner of the password field: a blank (or whitespace) submit keeps the existing
	 * secret; $clear (from a separate "Remove saved secret" choice) empties it.
	 */
	public static function keep_or_replace( $submitted, string $existing, bool $clear = false ): string {
		if ( $clear ) {
			return '';
		}
		$submitted = is_string( $submitted ) ? trim( $submitted ) : '';
		return '' === $submitted ? $existing : $submitted;
	}
}
