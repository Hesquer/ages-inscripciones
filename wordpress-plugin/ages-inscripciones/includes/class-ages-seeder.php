<?php
/**
 * Idempotent demo seeder, roles/capabilities, classic checkout alignment, and admin controls.
 *
 * @package AGES_Inscripciones
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Seeds Pequeños Inventores workshop products, pages, roles, and WooCommerce demo options.
 */
class AGES_Seeder {

	/**
	 * Admin page slug under WooCommerce.
	 */
	const ADMIN_PAGE_SLUG = 'ages-inscripciones';

	/**
	 * Register WordPress hooks for admin settings, seeding catch-up, and notices.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_run_pending_seed' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_menu' ) );
		add_action( 'admin_post_ages_reseed_demo', array( __CLASS__, 'handle_reseed_action' ) );
		add_action( 'admin_post_ages_reset_demo_stock', array( __CLASS__, 'handle_reset_stock_action' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_admin_notices' ) );
	}

	/**
	 * Run initial seed on admin_init if plugin was activated before WooCommerce or copied directly.
	 *
	 * @return void
	 */
	public static function maybe_run_pending_seed() {
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Product_Simple' ) ) {
			return;
		}
		$pending = get_option( 'ages_inscripciones_pending_seed', '' );
		$seeded  = get_option( 'ages_inscripciones_seeded_version', '' );
		if ( '1' === $pending || '' === $seeded ) {
			self::seed_demo_data( false );
			delete_option( 'ages_inscripciones_pending_seed' );
		}
	}

	/**
	 * Return definitions for the two Pequeños Inventores workshop groups.
	 *
	 * @return array<string, array<string, string|int>>
	 */
	public static function get_group_definitions(): array {
		return array(
			'A' => array(
				'code'        => 'A',
				'sku'         => AGES_SKU_GROUP_A,
				'name'        => 'Pequeños Inventores — Grupo A (Sabatino Matutino 9:00–12:00 h)',
				'short_label' => 'Grupo A · Sabatino Matutino',
				'schedule'    => 'Sabatino Matutino · 9:00 a 12:00 h',
				'description' => 'Taller presencial de robótica creativa, electrónica segura y construcción de prototipos para niñas y niños de 6 a 12 años. Incluye 1 Kit Inventor Estándar por lugar reservado.',
				'kit_name'    => AGES_KIT_NAME,
				'capacity'    => AGES_GROUP_CAPACITY,
				'price'       => AGES_DEMO_PRICE,
				'ref_price'   => AGES_REGULAR_REF_PRICE,
			),
			'B' => array(
				'code'        => 'B',
				'sku'         => AGES_SKU_GROUP_B,
				'name'        => 'Pequeños Inventores — Grupo B (Sabatino Vespertino 15:00–18:00 h)',
				'short_label' => 'Grupo B · Sabatino Vespertino',
				'schedule'    => 'Sabatino Vespertino · 15:00 a 18:00 h',
				'description' => 'Sesión vespertina de robótica creativa, sensores y retos en equipo para niñas y niños de 6 a 12 años. Incluye 1 Kit Inventor Estándar por lugar reservado.',
				'kit_name'    => AGES_KIT_NAME,
				'capacity'    => AGES_GROUP_CAPACITY,
				'price'       => AGES_DEMO_PRICE,
				'ref_price'   => AGES_REGULAR_REF_PRICE,
			),
		);
	}

	/**
	 * Ensure the read-only reviewer role and dashboard capabilities exist.
	 *
	 * @return void
	 */
	public static function ensure_roles_and_capabilities() {
		add_role(
			AGES_REVIEWER_ROLE,
			__( 'Revisor AGES (Solo lectura)', 'ages-inscripciones' ),
			array(
				'read'               => true,
				AGES_DASHBOARD_CAP   => true,
			)
		);

		$reviewer = get_role( AGES_REVIEWER_ROLE );
		if ( $reviewer instanceof WP_Role ) {
			$reviewer->add_cap( 'read' );
			$reviewer->add_cap( AGES_DASHBOARD_CAP );
		}

		foreach ( array( 'administrator', 'shop_manager' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role instanceof WP_Role ) {
				$role->add_cap( AGES_DASHBOARD_CAP );
			}
		}
	}

	/**
	 * Seed all Pequeños Inventores products, pages, classic checkout, roles, and options idempotently.
	 *
	 * @param bool $reset_stock Whether to reset product stock back to 10 per group.
	 * @return array<string, mixed> Summary of seeded resource IDs.
	 */
	public static function seed_demo_data( bool $reset_stock = false ): array {
		self::ensure_roles_and_capabilities();
		self::configure_woocommerce_options();
		self::ensure_classic_checkout_page();

		$product_ids = array();
		foreach ( self::get_group_definitions() as $code => $def ) {
			$product_ids[ $code ] = self::seed_group_product( $def, $reset_stock );
		}

		$taller_page_id = self::ensure_page(
			'pequenos-inventores',
			'Pequeños Inventores — Inscripciones',
			'[ages_taller]',
			'ages_taller_page_id'
		);

		$tablero_page_id = self::ensure_page(
			'tablero-ages',
			'Tablero de Operaciones AGES',
			'[ages_tablero]',
			'ages_tablero_page_id'
		);

		// Optionally set landing page as static front page on first seed when none is configured.
		if ( $taller_page_id > 0 && '' === (string) get_option( 'ages_inscripciones_seeded_version', '' ) ) {
			$current_front_id = absint( get_option( 'page_on_front', 0 ) );
			if ( 0 === $current_front_id ) {
				update_option( 'show_on_front', 'page' );
				update_option( 'page_on_front', $taller_page_id );
			}
		}

		AGES_Reservation::schedule_cron();
		update_option( 'ages_inscripciones_seeded_version', AGES_INSCRIPCIONES_VERSION, false );

		return array(
			'products'        => $product_ids,
			'taller_page_id'  => $taller_page_id,
			'tablero_page_id' => $tablero_page_id,
		);
	}

	/**
	 * Configure WooCommerce stock reservation hold, guest checkout, and currency for demo speed.
	 *
	 * @return void
	 */
	public static function configure_woocommerce_options() {
		update_option( 'woocommerce_hold_stock_minutes', AGES_HOLD_STOCK_MINUTES );
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		update_option( 'woocommerce_enable_checkout_login_reminder', 'no' );
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
		update_option( 'woocommerce_enable_coupons', 'no' );
		update_option( 'woocommerce_currency', 'MXN' );
		if ( '' === trim( (string) get_option( 'woocommerce_default_country', '' ) ) ) {
			update_option( 'woocommerce_default_country', 'MX' );
		}
	}

	/**
	 * Ensure the WooCommerce Checkout page uses classic [woocommerce_checkout] shortcode.
	 *
	 * @return int Checkout page ID or 0 if unavailable.
	 */
	public static function ensure_classic_checkout_page(): int {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return 0;
		}
		$checkout_page_id = absint( wc_get_page_id( 'checkout' ) );
		if ( $checkout_page_id <= 0 ) {
			return 0;
		}

		$post = get_post( $checkout_page_id );
		if ( ! $post instanceof WP_Post ) {
			return 0;
		}

		if ( false === strpos( (string) $post->post_content, '[woocommerce_checkout]' ) ) {
			wp_update_post(
				array(
					'ID'           => $checkout_page_id,
					'post_content' => '[woocommerce_checkout]',
				)
			);
		}

		return $checkout_page_id;
	}

	/**
	 * Create or update a workshop group simple product idempotently by SKU.
	 *
	 * @param array $def         Group definition array.
	 * @param bool  $reset_stock Whether to restore stock to capacity.
	 * @return int Product ID.
	 */
	protected static function seed_group_product( array $def, bool $reset_stock ): int {
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			return 0;
		}

		$sku        = (string) $def['sku'];
		$product_id = function_exists( 'wc_get_product_id_by_sku' ) ? absint( wc_get_product_id_by_sku( $sku ) ) : 0;
		$is_new     = false;

		$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof WC_Product_Simple ) {
			$product = new WC_Product_Simple();
			$is_new  = true;
		}

		$product->set_name( (string) $def['name'] );
		$product->set_sku( $sku );
		$product->set_description( (string) $def['description'] );
		$product->set_short_description( (string) $def['schedule'] . ' · ' . (string) $def['kit_name'] );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'visible' );
		$product->set_virtual( true );
		$product->set_sold_individually( true );
		$product->set_regular_price( (string) $def['price'] );
		$product->set_price( (string) $def['price'] );
		$product->set_manage_stock( true );
		$product->set_backorders( 'no' );

		if ( $is_new || $reset_stock || null === $product->get_stock_quantity() ) {
			$capacity = absint( $def['capacity'] );
			$product->set_stock_quantity( $capacity );
			$product->set_stock_status( $capacity > 0 ? 'instock' : 'outofstock' );
		}

		$product->update_meta_data( '_ages_regular_ref_price', (string) $def['ref_price'] );
		$product->update_meta_data( '_ages_group_code', (string) $def['code'] );
		$product->update_meta_data( '_ages_schedule', (string) $def['schedule'] );
		$product->update_meta_data( '_ages_kit_name', (string) $def['kit_name'] );
		$product->update_meta_data( '_ages_workshop_name', AGES_WORKSHOP_NAME );

		return absint( $product->save() );
	}

	/**
	 * Create or recover a required plugin page idempotently by option ID and slug.
	 *
	 * @param string $slug        Page slug.
	 * @param string $title       Page title.
	 * @param string $shortcode   Required shortcode content.
	 * @param string $option_name Option storing page ID.
	 * @return int Page ID.
	 */
	protected static function ensure_page( string $slug, string $title, string $shortcode, string $option_name ): int {
		$stored_id = absint( get_option( $option_name, 0 ) );
		$page      = $stored_id > 0 ? get_post( $stored_id ) : null;

		if ( ! $page instanceof WP_Post || 'page' !== $page->post_type || 'trash' === $page->post_status ) {
			$by_path = get_page_by_path( $slug, OBJECT, 'page' );
			if ( $by_path instanceof WP_Post && 'trash' !== $by_path->post_status ) {
				$page = $by_path;
			} else {
				$page = null;
			}
		}

		if ( $page instanceof WP_Post ) {
			$updates = array();
			if ( 'publish' !== $page->post_status ) {
				$updates['post_status'] = 'publish';
			}
			if ( false === strpos( (string) $page->post_content, $shortcode ) ) {
				$updates['post_content'] = trim( (string) $page->post_content . "\n\n" . $shortcode );
			}
			if ( ! empty( $updates ) ) {
				$updates['ID'] = $page->ID;
				wp_update_post( $updates );
			}
			update_option( $option_name, $page->ID, false );
			return absint( $page->ID );
		}

		$page_id = wp_insert_post(
			array(
				'post_title'     => $title,
				'post_name'      => $slug,
				'post_content'   => $shortcode,
				'post_status'    => 'publish',
				'post_type'      => 'page',
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			)
		);

		if ( is_wp_error( $page_id ) ) {
			return 0;
		}

		$page_id = absint( $page_id );
		update_option( $option_name, $page_id, false );
		return $page_id;
	}

	/**
	 * Register WooCommerce submenu page for AGES demo configuration and diagnostics.
	 *
	 * @return void
	 */
	public static function register_admin_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'AGES Inscripciones', 'ages-inscripciones' ),
			__( 'AGES Inscripciones', 'ages-inscripciones' ),
			'manage_woocommerce',
			self::ADMIN_PAGE_SLUG,
			array( __CLASS__, 'render_admin_page' )
		);
	}

	/**
	 * Handle admin POST action to idempotently synchronize/repair demo setup.
	 *
	 * @return void
	 */
	public static function handle_reseed_action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permisos suficientes.', 'ages-inscripciones' ), 403 );
		}
		check_admin_referer( 'ages_reseed_demo_action' );

		self::seed_demo_data( false );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::ADMIN_PAGE_SLUG,
					'ages_notice' => 'reseeded',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle admin POST action to restore stock to 10 seats per group for demo prep.
	 *
	 * @return void
	 */
	public static function handle_reset_stock_action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permisos suficientes.', 'ages-inscripciones' ), 403 );
		}
		check_admin_referer( 'ages_reset_demo_stock_action' );

		self::seed_demo_data( true );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::ADMIN_PAGE_SLUG,
					'ages_notice' => 'stock_reset',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Show helpful setup notices in WP Admin when on AGES page or if gateway is not active.
	 *
	 * @return void
	 */
	public static function render_admin_notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only status feedback flag.
		$notice_code = isset( $_GET['ages_notice'] ) ? sanitize_key( wp_unslash( $_GET['ages_notice'] ) ) : '';
		if ( 'reseeded' === $notice_code ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'AGES Inscripciones: Productos, páginas, checkout clásico, rol de revisor y cron de reservas sincronizados correctamente.', 'ages-inscripciones' )
			);
		} elseif ( 'stock_reset' === $notice_code ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'AGES Inscripciones: El cupo de Grupo A y Grupo B fue restablecido a 10 lugares cada uno.', 'ages-inscripciones' )
			);
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false === strpos( (string) $screen->id, self::ADMIN_PAGE_SLUG ) && 'plugins' !== $screen->id ) {
			return;
		}

		$codi_settings = get_option( 'woocommerce_codi_pey_settings', array() );
		$codi_enabled  = is_array( $codi_settings ) && 'yes' === (string) ( $codi_settings['enabled'] ?? 'no' );
		if ( ! class_exists( 'WC_Codi_Pey_Gateway' ) || ! $codi_enabled ) {
			$gw_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=codi_pey' );
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'AGES Inscripciones funciona con la pasarela WooCommerce CoDi Gateway (Pey). Actívala y configúrala para probar cobros reales de $0.01 MXN.', 'ages-inscripciones' ),
				esc_url( $gw_url ),
				esc_html__( 'Ir a ajustes de CoDi', 'ages-inscripciones' )
			);
		}
	}

	/**
	 * Render the WooCommerce -> AGES Inscripciones admin page.
	 *
	 * @return void
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$taller_id     = absint( get_option( 'ages_taller_page_id', 0 ) );
		$tablero_id    = absint( get_option( 'ages_tablero_page_id', 0 ) );
		$taller_url    = $taller_id > 0 ? get_permalink( $taller_id ) : home_url( '/pequenos-inventores/' );
		$tablero_url   = $tablero_id > 0 ? get_permalink( $tablero_id ) : home_url( '/tablero-ages/' );
		$checkout_id   = function_exists( 'wc_get_page_id' ) ? absint( wc_get_page_id( 'checkout' ) ) : 0;
		$checkout_post = $checkout_id > 0 ? get_post( $checkout_id ) : null;
		$is_classic    = $checkout_post instanceof WP_Post && false !== strpos( (string) $checkout_post->post_content, '[woocommerce_checkout]' );
		$next_cron     = wp_next_scheduled( AGES_Reservation::CRON_HOOK );
		$hold_minutes  = absint( get_option( 'woocommerce_hold_stock_minutes', 0 ) );
		$codi_settings = get_option( 'woocommerce_codi_pey_settings', array() );
		$codi_enabled  = class_exists( 'WC_Codi_Pey_Gateway' ) && is_array( $codi_settings ) && 'yes' === (string) ( $codi_settings['enabled'] ?? 'no' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AGES Inscripciones — Pequeños Inventores', 'ages-inscripciones' ); ?></h1>
			<p><?php esc_html_e( 'Demo pública del Hackatón México — utiliza datos ficticios y monto simbólico de $0.01 MXN real vía CoDi. Integración independiente no afiliada oficialmente a Pey ni a Banco de México.', 'ages-inscripciones' ); ?></p>

			<div style="display:flex;gap:12px;flex-wrap:wrap;margin:16px 0;">
				<a class="button button-primary" href="<?php echo esc_url( (string) $taller_url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Abrir Landing /pequenos-inventores/', 'ages-inscripciones' ); ?>
				</a>
				<a class="button button-secondary" href="<?php echo esc_url( (string) $tablero_url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Abrir Tablero /tablero-ages/', 'ages-inscripciones' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=codi_pey' ) ); ?>">
					<?php esc_html_e( 'Configurar Pasarela CoDi', 'ages-inscripciones' ); ?>
				</a>
			</div>

			<h2><?php esc_html_e( 'Estado de Configuración y Grupos', 'ages-inscripciones' ); ?></h2>
			<table class="widefat striped" style="max-width:900px;margin-bottom:20px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Componente', 'ages-inscripciones' ); ?></th>
						<th><?php esc_html_e( 'Estado / Valor', 'ages-inscripciones' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( self::get_group_definitions() as $code => $def ) : ?>
						<?php
						$pid     = function_exists( 'wc_get_product_id_by_sku' ) ? absint( wc_get_product_id_by_sku( (string) $def['sku'] ) ) : 0;
						$product = $pid > 0 ? wc_get_product( $pid ) : null;
						?>
						<tr>
							<td><strong><?php echo esc_html( (string) $def['name'] ); ?></strong> (<code><?php echo esc_html( (string) $def['sku'] ); ?></code>)</td>
							<td>
								<?php if ( $product instanceof WC_Product ) : ?>
									<?php
									printf(
										/* translators: 1: available seats, 2: stock quantity, 3: price */
										esc_html__( 'ID #%1$d · Disponibles: %2$d / 10 (Stock físico: %3$d) · Precio demo: $%4$s MXN', 'ages-inscripciones' ),
										absint( $product->get_id() ),
										absint( AGES_Reservation::get_available_seats( $product ) ),
										absint( $product->get_stock_quantity() ),
										esc_html( (string) $product->get_price() )
									);
									?>
								<?php else : ?>
									<span style="color:#b32d2e;"><?php esc_html_e( 'No encontrado (presiona Sincronizar demo)', 'ages-inscripciones' ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<td><strong><?php esc_html_e( 'Checkout Clásico WooCommerce', 'ages-inscripciones' ); ?></strong></td>
						<td><?php echo $is_classic ? esc_html__( 'Activo ([woocommerce_checkout])', 'ages-inscripciones' ) : esc_html__( 'Requiere sincronización a [woocommerce_checkout]', 'ages-inscripciones' ); ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Retención de stock (woocommerce_hold_stock_minutes)', 'ages-inscripciones' ); ?></strong></td>
						<td><?php echo esc_html( (string) $hold_minutes . ' minutos' ); ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Cron de liberación de reservas (ages_every_two_minutes)', 'ages-inscripciones' ); ?></strong></td>
						<td>
							<?php
							echo $next_cron
								? esc_html( 'Programado (próxima ejecución: ' . wp_date( 'Y-m-d H:i:s', (int) $next_cron ) . ')' )
								: esc_html__( 'No programado (presiona Sincronizar demo)', 'ages-inscripciones' );
							?>
						</td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Pasarela CoDi (wc-codi-pey-gateway)', 'ages-inscripciones' ); ?></strong></td>
						<td><?php echo $codi_enabled ? esc_html__( 'Activa y lista', 'ages-inscripciones' ) : esc_html__( 'Inactiva o no instalada', 'ages-inscripciones' ); ?></td>
					</tr>
					<tr>
						<td><strong><?php esc_html_e( 'Rol de Revisor Solo Lectura', 'ages-inscripciones' ); ?></strong></td>
						<td><code><?php echo esc_html( AGES_REVIEWER_ROLE ); ?></code> (<?php echo esc_html( AGES_DASHBOARD_CAP ); ?>)</td>
					</tr>
				</tbody>
			</table>

			<div style="display:flex;gap:12px;flex-wrap:wrap;">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="ages_reseed_demo" />
					<?php wp_nonce_field( 'ages_reseed_demo_action' ); ?>
					<button type="submit" class="button button-primary">
						<?php esc_html_e( 'Sincronizar / Reparar demo Pequeños Inventores', 'ages-inscripciones' ); ?>
					</button>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="ages_reset_demo_stock" />
					<?php wp_nonce_field( 'ages_reset_demo_stock_action' ); ?>
					<button type="submit" class="button">
						<?php esc_html_e( 'Restablecer cupo demo (10 lugares por grupo)', 'ages-inscripciones' ); ?>
					</button>
				</form>
			</div>
		</div>
		<?php
	}
}
