<?php
/**
 * Collapsible rule/settings group (`<details class="asp-section">`).
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Section {

	public static function open( string $id, string $title, int $count = 0, bool $open = true ): void {
		printf(
			'<details class="asp-section" id="%s"%s>',
			esc_attr( $id ),
			$open ? ' open' : ''
		);
		echo '<summary class="asp-section__head">';
		echo '<span class="asp-section__chev" aria-hidden="true"></span>';
		echo '<h2>' . esc_html( $title ) . '</h2>';
		if ( $count > 0 ) {
			echo '<span class="asp-section__count">' . esc_html(
				sprintf(
					/* translators: %d: number of rules */
					_n( '%d rule', '%d rules', $count, 'artspeak-framework' ),
					$count
				)
			) . '</span>';
		}
		echo '</summary>';
		echo '<div class="asp-section__body">';
	}

	public static function close(): void {
		echo '</div></details>';
	}
}
