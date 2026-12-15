<?php
/**
 * Primary, quiet, or danger action: <button> for actions, <a> for navigation.
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Button {

	/**
	 * @param array<string, mixed> $args label, variant (primary|quiet|danger), small, type (submit|button),
	 *                                   name, value, form, href, disabled, command, commandfor, id, class, autofocus
	 */
	public static function render( array $args ): void {
		$label    = (string) ( $args['label'] ?? '' );
		$variant  = (string) ( $args['variant'] ?? 'primary' );
		$href     = (string) ( $args['href'] ?? '' );
		$disabled = ! empty( $args['disabled'] );

		$classes = array( 'asp-btn' );
		if ( in_array( $variant, array( 'quiet', 'danger' ), true ) ) {
			$classes[] = 'asp-btn--' . $variant;
		}
		if ( ! empty( $args['small'] ) ) {
			$classes[] = 'asp-btn--small';
		}
		if ( ! empty( $args['class'] ) ) {
			$classes[] = (string) $args['class'];
		}
		$class = implode( ' ', $classes );
		$id    = (string) ( $args['id'] ?? '' );
		$id_at = '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '';

		if ( '' !== $href ) {
			printf(
				'<a class="%s"%s href="%s"%s>%s</a>',
				esc_attr( $class ),
				$id_at,
				esc_url( $href ),
				$disabled ? ' aria-disabled="true" tabindex="-1"' : '',
				esc_html( $label )
			);
			return;
		}

		$type = 'button' === ( $args['type'] ?? 'submit' ) ? 'button' : 'submit';
		$attr = '';
		foreach ( array( 'name', 'value', 'form', 'command', 'commandfor' ) as $key ) {
			if ( isset( $args[ $key ] ) && '' !== (string) $args[ $key ] ) {
				$attr .= ' ' . $key . '="' . esc_attr( (string) $args[ $key ] ) . '"';
			}
		}
		printf(
			'<button class="%s"%s type="%s"%s%s%s>%s</button>',
			esc_attr( $class ),
			$id_at,
			esc_attr( $type ),
			$attr,
			! empty( $args['autofocus'] ) ? ' autofocus' : '',
			$disabled ? ' disabled' : '',
			esc_html( $label )
		);
	}
}
