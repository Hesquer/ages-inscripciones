<?php
/**
 * Plugin Name: AGES Inscripciones — Pequeños Inventores
 * Plugin URI: https://github.com/hector-esquer/ages-inscripciones
 * Description: Flujo de inscripción, reserva temporal sincronizada, folios atómicos, pase imprimible y tablero operativo en vivo para Pequeños Inventores sobre WooCommerce y la pasarela CoDi (Pey). Demo pública del Hackatón México sin afiliación oficial con Pey ni Banco de México.
 * Version: 1.0.1
 * Author: Héctor Esquer
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ages-inscripciones
 * Requires at least: 6.4
 * Tested up to: 6.7
 * Requires PHP: 8.1
 * WC requires at least: 8.0
 * WC tested up to: 9.5
 *
 * @package AGES_Inscripciones
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AGES_INSCRIPCIONES_VERSION', '1.0.1' );
define( 'AGES_INSCRIPCIONES_PLUGIN_FILE', __FILE__ );
define( 'AGES_INSCRIPCIONES_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AGES_INSCRIPCIONES_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

define( 'AGES_WORKSHOP_NAME', 'Pequeños Inventores — Taller de Robótica y Creatividad (Edición Demo)' );
define( 'AGES_SKU_GROUP_A', 'AGES-PI-GPO-A' );
define( 'AGES_SKU_GROUP_B', 'AGES-PI-GPO-B' );
define( 'AGES_GROUP_CAPACITY', 10 );
define( 'AGES_DEMO_PRICE', '0.01' );
define( 'AGES_REGULAR_REF_PRICE', '650' );
define( 'AGES_KIT_NAME', 'Kit Inventor Estándar (1 por lugar)' );
define( 'AGES_REVIEWER_ROLE', 'ages_reviewer' );
define( 'AGES_DASHBOARD_CAP', 'view_ages_dashboard' );
define( 'AGES_HOLD_STOCK_MINUTES', 15 );
define( 'AGES_RESERVATION_GRACE_SECONDS', 90 );

/**
 * Declare WooCommerce HPOS (custom order tables) compatibility.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

require_once AGES_INSCRIPCIONES_PLUGIN_DIR . 'includes/class-ages-seeder.php';
require_once AGES_INSCRIPCIONES_PLUGIN_DIR . 'includes/class-ages-reservation.php';
require_once AGES_INSCRIPCIONES_PLUGIN_DIR . 'includes/class-ages-workshop.php';
require_once AGES_INSCRIPCIONES_PLUGIN_DIR . 'includes/class-ages-dashboard.php';

/**
 * Run idempotent seeding and schedule reservation cron on plugin activation.
 *
 * @return void
 */
function ages_inscripciones_activate() {
	AGES_Seeder::ensure_roles_and_capabilities();
	AGES_Reservation::activate();

	if ( class_exists( 'WooCommerce' ) && class_exists( 'WC_Product_Simple' ) ) {
		AGES_Seeder::seed_demo_data( false );
		delete_option( 'ages_inscripciones_pending_seed' );
	} else {
		update_option( 'ages_inscripciones_pending_seed', '1', false );
	}
}
register_activation_hook( __FILE__, 'ages_inscripciones_activate' );

/**
 * Clean up scheduled cron events on plugin deactivation.
 *
 * @return void
 */
function ages_inscripciones_deactivate() {
	AGES_Reservation::deactivate();
}
register_deactivation_hook( __FILE__, 'ages_inscripciones_deactivate' );

/**
 * Render an admin error notice if WooCommerce is not active.
 *
 * @return void
 */
function ages_inscripciones_missing_woocommerce_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html__( 'AGES Inscripciones — Pequeños Inventores requiere que WooCommerce esté instalado y activo.', 'ages-inscripciones' )
	);
}

/**
 * Bootstrap plugin classes once WooCommerce is loaded.
 *
 * @return void
 */
function ages_inscripciones_init() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'ages_inscripciones_missing_woocommerce_notice' );
		return;
	}

	AGES_Seeder::register_hooks();
	AGES_Reservation::register_hooks();
	AGES_Workshop::register_hooks();
	AGES_Dashboard::register_hooks();

	add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'ages_inscripciones_plugin_action_links' );
}
add_action( 'plugins_loaded', 'ages_inscripciones_init', 25 );

/**
 * Add direct settings link in the Plugins list.
 *
 * @param array $links Existing action links.
 * @return array
 */
function ages_inscripciones_plugin_action_links( array $links ): array {
	$admin_url = admin_url( 'admin.php?page=ages-inscripciones' );
	$link      = sprintf(
		'<a href="%s">%s</a>',
		esc_url( $admin_url ),
		esc_html__( 'Configuración Demo', 'ages-inscripciones' )
	);
	array_unshift( $links, $link );
	return $links;
}
