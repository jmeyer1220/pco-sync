<?php
/**
 * Long-running work: label row plus a native <progress>. No value = indeterminate.
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Progress {

	/**
	 * @param array<string, mixed> $args label, value (int|null), max, aria_label, id, live (adds role="status" to the label)
	 */
	public static function render( array $args ): void {
		$value = isset( $args['value'] ) && null !== $args['value'] ? max( 0, (int) $args['value'] ) : null;
		$max   = max( 1, (int) ( $args['max'] ?? 100 ) );
		$label = (string) ( $args['label'] ?? '' );
		$aria  = (string) ( $args['aria_label'] ?? $label );
		$id    = (string) ( $args['id'] ?? '' );

		printf( '<div class="asp-progress"%s>', '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' );
		printf(
			'<div class="asp-progress__label"%s><span>%s</span><span>%s</span></div>',
			! empty( $args['live'] ) ? ' role="status"' : '',
			esc_html( $label ),
			null !== $value ? esc_html( (string) min( 100, (int) round( $value * 100 / $max ) ) . '%' ) : ''
		);
		if ( null === $value ) {
			printf( '<progress class="asp-progress__bar" aria-label="%s"></progress>', esc_attr( $aria ) );
		} else {
			printf(
				'<progress class="asp-progress__bar" max="%d" value="%d" aria-label="%s">%s</progress>',
				$max,
				min( $value, $max ),
				esc_attr( $aria ),
				esc_html( sprintf( '%d / %d', min( $value, $max ), $max ) )
			);
		}
		echo '</div>';
	}
}
