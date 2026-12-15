<?php
/**
 * Before / after preview (.asp-diff).
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Diff {

	public static function render( string $before, string $after, string $label = '' ): void {
		printf( '<div class="asp-diff"%s>', '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' );
		if ( '' !== $before ) {
			echo '<del>' . esc_html( $before ) . '</del>';
		}
		if ( '' !== $before && '' !== $after ) {
			echo '<span class="asp-diff__arrow" aria-hidden="true">→</span>';
		}
		if ( '' !== $after ) {
			echo '<ins>' . esc_html( $after ) . '</ins>';
		}
		echo '</div>';
	}
}
