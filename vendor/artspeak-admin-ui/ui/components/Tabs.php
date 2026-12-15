<?php
/**
 * Masthead navigation. Real links, not a client-side view switcher.
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Tabs {

	/**
	 * @param array<int, array<string, mixed>> $items
	 */
	public static function render( array $items, string $current = '', string $aria = '' ): void {
		echo '<nav class="asp-masthead__nav"';
		if ( '' !== $aria ) {
			echo ' aria-label="' . esc_attr( $aria ) . '"';
		}
		echo '>';
		foreach ( $items as $item ) {
			if ( is_array( $item ) ) {
				Tab::render( $item, $current );
			}
		}
		echo '</nav>';
	}
}
