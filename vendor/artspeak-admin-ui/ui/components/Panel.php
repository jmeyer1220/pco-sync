<?php
/**
 * Admin chrome shell: masthead, TOC, main.
 *
 * @package ArtSpeak_Framework
 */

declare( strict_types=1 );

namespace ArtSpeak\Framework\UI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Panel {

	public static function asset_ver( string $relative ): string {
		$path = ARTSPEAK_FRAMEWORK_PATH . ltrim( $relative, '/\\' );
		if ( is_readable( $path ) ) {
			return (string) filemtime( $path );
		}
		return defined( 'ARTSPEAK_FRAMEWORK_VERSION' ) ? (string) ARTSPEAK_FRAMEWORK_VERSION : '0';
	}

	public static function enqueue( string $hook ): void {
		if ( ! apply_filters( 'artspeak_ui_enqueue', str_contains( $hook, 'artspeak' ), $hook ) ) {
			return;
		}
		if ( wp_style_is( 'asp-plugin-ui', 'enqueued' ) ) {
			return;
		}

		wp_enqueue_style(
			'asp-fonts',
			'https://fonts.googleapis.com/css2?family=Fraunces:ital,opsz,wght@0,9..144,400;0,9..144,500;0,9..144,600;1,9..144,500&family=IBM+Plex+Sans:wght@400;500;600&family=IBM+Plex+Mono:wght@400;500&display=swap',
			array(),
			null
		);
		wp_enqueue_style(
			'asp-plugin-ui',
			ARTSPEAK_FRAMEWORK_URL . 'assets/css/plugin-ui.css',
			array( 'asp-fonts' ),
			self::asset_ver( 'assets/css/plugin-ui.css' )
		);
		wp_enqueue_script(
			'asp-plugin-ui',
			ARTSPEAK_FRAMEWORK_URL . 'assets/js/plugin-ui.js',
			array(),
			self::asset_ver( 'assets/js/plugin-ui.js' ),
			true
		);
	}

	public static function body_class( string $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen && isset( $screen->id ) ? (string) $screen->id : '';
		$active = '' !== $id && str_contains( $id, 'artspeak' );
		if ( apply_filters( 'artspeak_ui_active', $active, $id ) ) {
			$classes .= ' asp-app';
		}
		return $classes;
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public static function open( array $args ): void {
		$product    = (string) ( $args['product'] ?? '' );
		$kicker     = (string) ( $args['kicker'] ?? '' );
		$nav        = isset( $args['nav'] ) && is_array( $args['nav'] ) ? $args['nav'] : array();
		$current    = (string) ( $args['current'] ?? '' );
		$heading    = (string) ( $args['heading'] ?? '' );
		$lede       = (string) ( $args['lede'] ?? '' );
		$toc        = isset( $args['toc'] ) && is_array( $args['toc'] ) ? $args['toc'] : array();
		$elsewhere  = array_key_exists( 'elsewhere', $args ) && is_array( $args['elsewhere'] )
			? $args['elsewhere']
			: self::elsewhere_from_nav( $nav, $current );
		$toc_label  = (string) ( $args['toc_label'] ?? __( 'On this page', 'artspeak-framework' ) );
		$else_label = (string) ( $args['elsewhere_label'] ?? __( 'Elsewhere', 'artspeak-framework' ) );
		$aria       = (string) ( $args['nav_aria'] ?? $product );

		echo '<div class="asp-app">';
		echo '<header class="asp-masthead">';
		echo '<div class="asp-masthead__title">' . esc_html( $product );
		if ( '' !== $kicker ) {
			echo '<span>' . esc_html( $kicker ) . '</span>';
		}
		echo '</div>';
		Tabs::render( $nav, $current, $aria );
		echo '</header>';

		echo '<div class="asp-shell">';
		echo '<nav class="asp-toc" aria-label="' . esc_attr( $toc_label ) . '">';
		if ( $toc ) {
			echo '<div class="asp-toc__label">' . esc_html( $toc_label ) . '</div>';
			self::toc_list( $toc );
		}
		if ( $elsewhere ) {
			if ( $toc ) {
				echo '<hr class="asp-toc__divider" />';
			}
			echo '<div class="asp-toc__label">' . esc_html( $else_label ) . '</div>';
			self::toc_list( $elsewhere );
		}
		echo '</nav>';

		echo '<main class="asp-main">';
		if ( '' !== $heading || '' !== $lede ) {
			echo '<div class="asp-intro">';
			if ( '' !== $heading ) {
				echo '<h1>' . esc_html( $heading ) . '</h1>';
			}
			if ( '' !== $lede ) {
				echo '<p>' . esc_html( $lede ) . '</p>';
			}
			echo '</div>';
		}
	}

	public static function close(): void {
		echo '</main></div></div>';
	}

	/**
	 * @param array<int, array<string, mixed>> $items
	 */
	public static function toc_list( array $items ): void {
		echo '<ul class="asp-toc__list">';
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$href    = (string) ( $item['href'] ?? $item['url'] ?? '#' );
			$current = ! empty( $item['current'] ) ? ' is-current' : '';
			$count   = $item['count'] ?? null;
			echo '<li><a class="asp-toc__link' . esc_attr( $current ) . '" href="' . esc_url( $href ) . '">';
			echo esc_html( (string) ( $item['label'] ?? '' ) );
			if ( null !== $count && '' !== $count ) {
				echo ' <span class="asp-toc__count">' . esc_html( (string) $count ) . '</span>';
			}
			echo '</a></li>';
		}
		echo '</ul>';
	}

	public static function pill( string $severity ): void {
		$severity = in_array( $severity, array( 'fix', 'warn', 'info' ), true ) ? $severity : 'info';
		printf(
			'<span class="asp-pill %s">%s</span>',
			esc_attr( $severity ),
			esc_html( $severity )
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $nav
	 * @return array<int, array<string, mixed>>
	 */
	private static function elsewhere_from_nav( array $nav, string $current ): array {
		$out = array();
		foreach ( $nav as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( (string) ( $item['id'] ?? '' ) === $current ) {
				continue;
			}
			$out[] = array(
				'label' => (string) ( $item['label'] ?? '' ),
				'href'  => (string) ( $item['url'] ?? '#' ),
			);
		}
		return $out;
	}
}
