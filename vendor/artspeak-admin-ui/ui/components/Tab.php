<?php
/**
 * Single masthead nav item.
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Tab {

	/**
	 * @param array<string, mixed> $item
	 */
	public static function render( array $item, string $current = '' ): void {
		$id     = (string) ( $item['id'] ?? '' );
		$active = $id === $current ? ' is-active' : '';
		printf(
			'<a class="%s" href="%s">%s</a>',
			esc_attr( 'asp-masthead__link' . $active ),
			esc_url( (string) ( $item['url'] ?? '#' ) ),
			esc_html( (string) ( $item['label'] ?? '' ) )
		);
	}
}
