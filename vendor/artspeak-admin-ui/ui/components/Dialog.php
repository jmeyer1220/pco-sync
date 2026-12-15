<?php
/**
 * Native modal <dialog> for confirmations. Open with Button command="show-modal" commandfor="{id}".
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Dialog {

	/**
	 * Prints <dialog> and its heading; the caller prints the body and actions, then calls close().
	 * Put autofocus on the safe action (Cancel) in a destructive confirmation.
	 *
	 * @param array<string, mixed> $args title, closedby (any|closerequest|none), danger
	 */
	public static function open( string $id, array $args = array() ): void {
		$title    = (string) ( $args['title'] ?? '' );
		$closedby = (string) ( $args['closedby'] ?? 'closerequest' );
		$closedby = in_array( $closedby, array( 'any', 'closerequest', 'none' ), true ) ? $closedby : 'closerequest';
		printf(
			'<dialog class="%s" id="%s" closedby="%s" aria-labelledby="%s">',
			esc_attr( ! empty( $args['danger'] ) ? 'asp-dialog is-danger' : 'asp-dialog' ),
			esc_attr( $id ),
			esc_attr( $closedby ),
			esc_attr( $id . '-title' )
		);
		printf( '<h2 class="asp-dialog__title" id="%s">%s</h2>', esc_attr( $id . '-title' ), esc_html( $title ) );
	}

	public static function actions_open(): void {
		echo '<div class="asp-dialog__actions">';
	}

	public static function actions_close(): void {
		echo '</div>';
	}

	public static function close(): void {
		echo '</dialog>';
	}
}
