<?php
/**
 * The settings screen and the React app it hosts.
 *
 * @package Jcore\Viesti
 */

namespace Jcore\Viesti\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the settings page and enqueues its assets.
 */
final class Menu {

	/**
	 * Page slug, also the script and style handle.
	 */
	public const SLUG = 'jcore-viesti';

	/**
	 * Hook suffix `add_submenu_page()` returns for this screen.
	 */
	private const HOOK = 'settings_page_' . self::SLUG;

	/**
	 * Build entry the screen runs on.
	 */
	private const ENTRY = 'admin';

	/**
	 * Hooks the page and its assets.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
	}

	/**
	 * Returns the admin URL of the settings screen.
	 *
	 * @return string
	 */
	public static function url(): string {
		return is_multisite()
			? network_admin_url( 'settings.php?page=' . self::SLUG )
			: admin_url( 'options-general.php?page=' . self::SLUG );
	}

	/**
	 * Returns the capability for everything the plugin offers.
	 *
	 * @return string
	 */
	public static function capability(): string {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Registers the settings sub-page.
	 *
	 * @return void
	 */
	public static function add_page(): void {
		add_submenu_page(
			is_multisite() ? 'settings.php' : 'options-general.php',
			__( 'JCORE Viesti', 'jcore-viesti' ),
			__( 'JCORE Viesti', 'jcore-viesti' ),
			self::capability(),
			self::SLUG,
			array( self::class, 'render_page' )
		);
	}

	/**
	 * Outputs the mount point the React app renders into.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		require JCORE_VIESTI_PATH . 'views/admin/page.php';
	}

	/**
	 * Enqueues the React app, on this screen only.
	 *
	 * @param string $hook The current admin page hook.
	 *
	 * @return void
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( self::HOOK !== $hook ) {
			return;
		}

		$asset_file = JCORE_VIESTI_PATH . 'build/' . self::ENTRY . '.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;

		wp_enqueue_script(
			self::SLUG,
			JCORE_VIESTI_URL . 'build/' . self::ENTRY . '.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( self::SLUG, 'jcore-viesti', JCORE_VIESTI_PATH . 'languages' );

		$style_file = JCORE_VIESTI_PATH . 'build/style-' . self::ENTRY . '.css';
		if ( is_readable( $style_file ) ) {
			wp_enqueue_style(
				self::SLUG,
				JCORE_VIESTI_URL . 'build/style-' . self::ENTRY . '.css',
				array( 'wp-components' ),
				$asset['version']
			);
		}
	}
}
