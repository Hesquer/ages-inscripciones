<?php
/**
 * Plugin Name: AGES Inscripciones — Pequeños Inventores
 * Plugin URI: https://github.com/hector-esquer/ages-inscripciones
 * Description: Flujo de inscripción, reserva temporal sincronizada, folios atómicos, pase imprimible y tablero operativo en vivo para Pequeños Inventores sobre WooCommerce y la pasarela CoDi (Pey). Demo pública del Hackatón México sin afiliación oficial con Pey ni Banco de México.
 * Version: 1.3.1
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

define( 'AGES_INSCRIPCIONES_VERSION', '1.3.1' );
define( 'AGES_SCENE_VERSION', AGES_INSCRIPCIONES_VERSION . '-1' );
define( 'AGES_INSCRIPCIONES_PLUGIN_FILE', __FILE__ );
define( 'AGES_INSCRIPCIONES_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AGES_INSCRIPCIONES_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

define( 'AGES_WORKSHOP_NAME', 'Pequeños Inventores' );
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
	add_filter( 'pre_get_document_title', 'ages_inscripciones_page_title', 99 );
	add_action( 'wp_head', 'ages_inscripciones_page_metadata', 100 );
	add_filter( 'body_class', 'ages_inscripciones_body_classes' );
	add_action( 'wp_enqueue_scripts', 'ages_inscripciones_enqueue_app_shell_assets', 20 );
	add_action( 'wp_body_open', 'ages_inscripciones_render_app_header', 5 );
	add_action( 'wp_footer', 'ages_inscripciones_render_app_footer', 5 );
}
add_action( 'plugins_loaded', 'ages_inscripciones_init', 25 );

/**
 * Determine which AGES app page is currently being viewed (empty string if non-app page).
 *
 * @return string One of 'landing', 'checkout', 'dashboard', or ''.
 */
function ages_inscripciones_current_page_type(): string {
	if ( is_admin() ) {
		return '';
	}
	if ( function_exists( 'is_checkout' ) && ( is_checkout() || is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'view-order' ) ) ) {
		return 'checkout';
	}
	$post = get_queried_object();
	if ( $post instanceof WP_Post ) {
		$content    = (string) $post->post_content;
		$taller_id  = absint( get_option( 'ages_taller_page_id', 0 ) );
		$tablero_id = absint( get_option( 'ages_tablero_page_id', 0 ) );
		if ( ( $tablero_id > 0 && (int) $post->ID === $tablero_id ) || has_shortcode( $content, 'ages_tablero' ) ) {
			return 'dashboard';
		}
		if ( ( $taller_id > 0 && (int) $post->ID === $taller_id ) || has_shortcode( $content, 'ages_taller' ) ) {
			return 'landing';
		}
	}
	return '';
}

function ages_inscripciones_page_title( string $title ): string {
	switch ( ages_inscripciones_current_page_type() ) {
		case 'landing':
			return 'Pequeños Inventores · Inscripciones AGES';
		case 'dashboard':
			return 'Tablero de inscripciones · AGES';
		case 'checkout':
			return is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'view-order' )
				? 'Estado de inscripción · AGES' : 'Inscripción y pago · AGES';
		default:
			return $title;
	}
}

function ages_inscripciones_page_metadata(): void {
	$type = ages_inscripciones_current_page_type();
	if ( ! $type ) {
		return;
	}
	?>
	<link rel="icon" type="image/svg+xml" sizes="any" href="<?php echo esc_url( AGES_INSCRIPCIONES_PLUGIN_URL . 'assets/ages.svg' ); ?>">
	<?php if ( 'landing' === $type ) : ?>
		<meta name="description" content="Inscripciones a Pequeños Inventores, taller sabatino de robótica y creatividad de AGES para niñas y niños de 6 a 12 años. Elige tu horario y paga con CoDi.">
	<?php endif; ?>
	<?php
}

/**
 * Add body classes to activate the clean AGES app shell on workshop, checkout, and dashboard pages.
 *
 * @param array $classes Existing body classes.
 * @return array
 */
function ages_inscripciones_body_classes( array $classes ): array {
	$type = ages_inscripciones_current_page_type();
	if ( '' !== $type ) {
		$classes[] = 'ages-app-page';
		$classes[] = 'ages-page-' . $type;
	}
	return $classes;
}

/**
 * Enqueue AGES stylesheet early in <head> on all AGES app pages to prevent FOUC.
 *
 * @return void
 */
function ages_inscripciones_enqueue_app_shell_assets() {
	if ( '' === ages_inscripciones_current_page_type() ) {
		return;
	}
	if ( ! wp_style_is( 'ages-inscripciones', 'registered' ) ) {
		wp_register_style(
			'ages-inscripciones',
			AGES_INSCRIPCIONES_PLUGIN_URL . 'assets/css/ages-inscripciones.css',
			array(),
			AGES_SCENE_VERSION
		);
	}
	wp_enqueue_style( 'ages-inscripciones' );
}

/**
 * Render the minimal branded AGES header bar on workshop, checkout, and dashboard pages.
 *
 * @return void
 */
function ages_inscripciones_render_app_header() {
	$type = ages_inscripciones_current_page_type();
	if ( '' === $type ) {
		return;
	}

	$taller_id   = absint( get_option( 'ages_taller_page_id', 0 ) );
	$tablero_id  = absint( get_option( 'ages_tablero_page_id', 0 ) );
	$taller_url  = $taller_id > 0 ? get_permalink( $taller_id ) : home_url( '/' );
	$tablero_url = $tablero_id > 0 ? get_permalink( $tablero_id ) : home_url( '/tablero-ages/' );
	?>
	<div class="ages-topbar no-print" role="banner">
		<div class="ages-topbar-inner">
			<a class="ages-brand" href="<?php echo esc_url( (string) $taller_url ); ?>">
				<img class="ages-brand-mark" width="36" height="36" alt="" src="<?php echo esc_url( AGES_INSCRIPCIONES_PLUGIN_URL . 'assets/ages.svg' ); ?>">
				<span class="ages-brand-text">
					<strong><?php esc_html_e( 'AGES Inscripciones', 'ages-inscripciones' ); ?></strong>
					<small><?php esc_html_e( 'Pequeños Inventores', 'ages-inscripciones' ); ?></small>
				</span>
			</a>
			<nav class="ages-topbar-nav" aria-label="<?php esc_attr_e( 'Navegación principal AGES', 'ages-inscripciones' ); ?>">
				<a class="ages-nav-link <?php echo 'landing' === $type || 'checkout' === $type ? 'is-active' : ''; ?>" href="<?php echo esc_url( (string) $taller_url ); ?>">
					<?php esc_html_e( 'Inscripciones', 'ages-inscripciones' ); ?>
				</a>
				<a class="ages-nav-link <?php echo 'dashboard' === $type ? 'is-active' : ''; ?>" href="<?php echo esc_url( (string) $tablero_url ); ?>">
					<?php esc_html_e( 'Tablero AGES', 'ages-inscripciones' ); ?>
				</a>
				<span class="ages-codi-pill"><?php esc_html_e( 'CoDi · 0% comisión', 'ages-inscripciones' ); ?></span>
			</nav>
		</div>
	</div>
	<?php
}

/**
 * Render the minimal branded AGES footer on app pages.
 *
 * @return void
 */
function ages_inscripciones_render_app_footer() {
	$type = ages_inscripciones_current_page_type();
	if ( '' === $type ) {
		return;
	}
	?>
	<div class="ages-app-footer no-print" role="contentinfo">
		<div class="ages-app-footer-inner">
			<span><?php esc_html_e( 'AGES Inscripciones · Pequeños Inventores', 'ages-inscripciones' ); ?></span>
		</div>
	</div>
	<?php
}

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
