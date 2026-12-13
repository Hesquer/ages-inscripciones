<?php
/**
 * Workshop landing page, direct-to-checkout, simplified checkout, atomic folio generator, and Enrollment Pass.
 *
 * @package AGES_Inscripciones
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the Pequeños Inventores enrollment experience and CoDi payment lifecycle integration.
 */
class AGES_Workshop {

	/**
	 * Per-order lock TTL in seconds for atomic folio assignment.
	 */
	const LOCK_TTL_SECONDS = 20;

	/**
	 * Max microseconds to wait for an atomic folio lock (2.5 seconds).
	 */
	const LOCK_MAX_WAIT_USEC = 2500000;

	/**
	 * Retry interval in microseconds while waiting for an atomic folio lock (100ms).
	 */
	const LOCK_RETRY_USEC = 100000;

	/**
	 * Register WordPress and WooCommerce hooks.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_shortcode( 'ages_taller', array( __CLASS__, 'render_workshop_landing' ) );

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_direct_enroll_redirect' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_single_group_cart' ), 10, 3 );

		// Simplified Classic Checkout for workshop enrollments.
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'render_checkout_demo_notice' ), 5 );
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'filter_checkout_fields' ), 99 );
		add_filter( 'woocommerce_checkout_posted_data', array( __CLASS__, 'filter_checkout_posted_data' ), 20 );
		add_filter( 'default_checkout_billing_country', array( __CLASS__, 'filter_default_billing_country' ), 20, 2 );
		add_filter( 'woocommerce_cart_needs_shipping_address', array( __CLASS__, 'filter_needs_shipping_address' ), 99 );
		add_filter( 'woocommerce_enable_order_notes_field', array( __CLASS__, 'filter_enable_order_notes_field' ), 99 );
		add_filter( 'woocommerce_checkout_privacy_policy_text', array( __CLASS__, 'filter_privacy_policy_text' ), 20 );
		add_filter( 'woocommerce_order_button_text', array( __CLASS__, 'filter_order_button_text' ), 20 );
		add_action( 'woocommerce_after_checkout_billing_form', array( __CLASS__, 'render_checkout_enrollment_fields' ), 20 );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'validate_checkout_enrollment_fields' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_checkout_enrollment_meta' ), 20, 2 );

		// Payment confirmation, manual review, and status polling contract with wc-codi-pey-gateway.
		add_action( 'codi_gw_payment_confirmed', array( __CLASS__, 'handle_payment_confirmed' ), 10, 2 );
		add_action( 'codi_gw_payment_review_required', array( __CLASS__, 'handle_payment_review_required' ), 10, 2 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'handle_order_status_confirmed' ), 10, 2 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'handle_order_status_confirmed' ), 10, 2 );
		add_filter( 'codi_gw_order_status_response', array( __CLASS__, 'filter_order_status_response' ), 10, 2 );

		// Thank-You / View-Order Enrollment Pass + WP Admin order meta box.
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'render_thankyou_pass' ), 20, 1 );
		add_action( 'woocommerce_view_order', array( __CLASS__, 'render_view_order_pass' ), 20, 1 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'render_admin_order_enrollment_meta' ), 20, 1 );
	}

	/**
	 * Register frontend styles and scripts so shortcodes and thank-you hooks can enqueue them cleanly.
	 *
	 * @return void
	 */
	public static function register_assets() {
		wp_register_style(
			'ages-inscripciones',
			AGES_INSCRIPCIONES_PLUGIN_URL . 'assets/css/ages-inscripciones.css',
			array(),
			AGES_INSCRIPCIONES_VERSION
		);

		wp_register_script(
			'ages-thankyou-pass',
			AGES_INSCRIPCIONES_PLUGIN_URL . 'assets/js/ages-thankyou-pass.js',
			array(),
			AGES_INSCRIPCIONES_VERSION,
			true
		);

		if ( function_exists( 'is_checkout' ) && ( is_checkout() || is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'view-order' ) ) ) {
			wp_enqueue_style( 'ages-inscripciones' );
		}
	}

	/**
	 * Return the supported Pequeños Inventores SKUs.
	 *
	 * @return string[]
	 */
	public static function get_workshop_skus(): array {
		return array( AGES_SKU_GROUP_A, AGES_SKU_GROUP_B );
	}

	/**
	 * Map a workshop product SKU to its group code ('A' or 'B').
	 *
	 * @param string $sku Product SKU.
	 * @return string Group code or empty string.
	 */
	public static function get_group_code_by_sku( string $sku ): string {
		if ( AGES_SKU_GROUP_A === $sku ) {
			return 'A';
		}
		if ( AGES_SKU_GROUP_B === $sku ) {
			return 'B';
		}
		return '';
	}

	/**
	 * Determine whether the current WooCommerce cart contains a Pequeños Inventores workshop product.
	 *
	 * @return bool
	 */
	public static function cart_has_workshop_product(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		$skus = self::get_workshop_skus();
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( isset( $item['data'] ) && $item['data'] instanceof WC_Product ) {
				if ( in_array( (string) $item['data']->get_sku(), $skus, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Extract the workshop group metadata from the current cart item.
	 *
	 * @return array<string, string>
	 */
	protected static function get_cart_group_info(): array {
		$defs = AGES_Seeder::get_group_definitions();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				if ( isset( $item['data'] ) && $item['data'] instanceof WC_Product ) {
					$product = $item['data'];
					$code    = self::get_group_code_by_sku( (string) $product->get_sku() );
					if ( '' !== $code && isset( $defs[ $code ] ) ) {
						$def = $defs[ $code ];
						return array(
							'group_code' => $code,
							'group_name' => (string) $def['name'],
							'schedule'   => (string) ( $product->get_meta( '_ages_schedule', true ) ?: $def['schedule'] ),
							'kit_name'   => (string) ( $product->get_meta( '_ages_kit_name', true ) ?: $def['kit_name'] ),
						);
					}
				}
			}
		}
		return array(
			'group_code' => '',
			'group_name' => '',
			'schedule'   => '',
			'kit_name'   => AGES_KIT_NAME,
		);
	}

	/**
	 * Determine whether a WooCommerce order belongs to Pequeños Inventores (HPOS-safe).
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return bool
	 */
	public static function order_is_workshop( WC_Order $order ): bool {
		$code = (string) $order->get_meta( '_ages_group_code', true );
		if ( in_array( $code, array( 'A', 'B' ), true ) ) {
			return true;
		}

		$skus = self::get_workshop_skus();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$product = $item->get_product();
				if ( $product instanceof WC_Product && in_array( (string) $product->get_sku(), $skus, true ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Resolve normalized group information for an order (order meta with product fallback).
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return array<string, string>
	 */
	public static function resolve_order_group_info( WC_Order $order ): array {
		$defs       = AGES_Seeder::get_group_definitions();
		$group_code = strtoupper( (string) $order->get_meta( '_ages_group_code', true ) );
		$group_name = (string) $order->get_meta( '_ages_group_name', true );
		$schedule   = (string) $order->get_meta( '_ages_schedule', true );
		$kit_name   = (string) $order->get_meta( '_ages_kit_name', true );

		if ( '' === $group_code ) {
			foreach ( $order->get_items() as $item ) {
				if ( $item instanceof WC_Order_Item_Product ) {
					$product = $item->get_product();
					if ( $product instanceof WC_Product ) {
						$detected = self::get_group_code_by_sku( (string) $product->get_sku() );
						if ( '' !== $detected ) {
							$group_code = $detected;
							if ( '' === $group_name ) {
								$group_name = (string) $product->get_name();
							}
							if ( '' === $schedule ) {
								$schedule = (string) $product->get_meta( '_ages_schedule', true );
							}
							if ( '' === $kit_name ) {
								$kit_name = (string) $product->get_meta( '_ages_kit_name', true );
							}
							break;
						}
					}
				}
			}
		}

		if ( isset( $defs[ $group_code ] ) ) {
			$def        = $defs[ $group_code ];
			$group_name = '' !== $group_name ? $group_name : (string) $def['name'];
			$schedule   = '' !== $schedule ? $schedule : (string) $def['schedule'];
			$kit_name   = '' !== $kit_name ? $kit_name : (string) $def['kit_name'];
		}

		return array(
			'group_code' => $group_code,
			'group_name' => $group_name,
			'schedule'   => $schedule,
			'kit_name'   => '' !== $kit_name ? $kit_name : AGES_KIT_NAME,
		);
	}

	/**
	 * Render the [ages_taller] landing page with live seat availability and direct enrollment buttons.
	 *
	 * @return string HTML markup.
	 */
	public static function render_workshop_landing(): string {
		wp_enqueue_style( 'ages-inscripciones' );

		$defs        = AGES_Seeder::get_group_definitions();
		$taller_url  = get_permalink() ?: home_url( '/pequenos-inventores/' );
		$tablero_id  = absint( get_option( 'ages_tablero_page_id', 0 ) );
		$tablero_url = $tablero_id > 0 ? get_permalink( $tablero_id ) : home_url( '/tablero-ages/' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Fixed key lookup for error display.
		$error_key     = isset( $_GET['ages_error'] ) ? sanitize_key( wp_unslash( $_GET['ages_error'] ) ) : '';
		$error_message = '';
		if ( 'sold_out' === $error_key ) {
			$error_message = __( 'Lo sentimos, ese grupo ya no tiene lugares disponibles en este momento. Selecciona el otro horario o intenta en unos minutos.', 'ages-inscripciones' );
		} elseif ( 'invalid_sku' === $error_key ) {
			$error_message = __( 'El grupo seleccionado no es válido. Elige Grupo A o Grupo B.', 'ages-inscripciones' );
		} elseif ( 'cart_error' === $error_key ) {
			$error_message = __( 'No pudimos preparar tu inscripción en el carrito. Intenta nuevamente.', 'ages-inscripciones' );
		}

		ob_start();
		?>
		<div class="ages-wrap ages-landing">
			<header class="ages-hero ages-hero--branded">
				<div class="ages-hero-top">
					<span class="ages-eyebrow"><?php esc_html_e( 'Hackatón México 2026 · Inscripciones Instantáneas con CoDi', 'ages-inscripciones' ); ?></span>
					<span class="ages-hero-demo-pill"><?php esc_html_e( 'Demo pública · Datos ficticios · $0.01 MXN real', 'ages-inscripciones' ); ?></span>
				</div>
				<h1 class="ages-title"><?php echo esc_html( AGES_WORKSHOP_NAME ); ?></h1>
				<p class="ages-subtitle">
					<?php esc_html_e( 'Elige tu grupo, paga $0.01 MXN real vía QR o Notificación Push CoDi sin crear cuenta y recibe al instante tu folio único y pase imprimible.', 'ages-inscripciones' ); ?>
				</p>
				<div class="ages-hero-pills" aria-label="<?php esc_attr_e( 'Beneficios del registro con CoDi', 'ages-inscripciones' ); ?>">
					<span class="ages-hero-pill"><?php esc_html_e( '✓ 0% comisión CoDi', 'ages-inscripciones' ); ?></span>
					<span class="ages-hero-pill"><?php esc_html_e( '✓ Reserva temporal 10 min', 'ages-inscripciones' ); ?></span>
					<span class="ages-hero-pill"><?php esc_html_e( '✓ Folio y kit confirmados al instante', 'ages-inscripciones' ); ?></span>
				</div>
			</header>

			<?php if ( '' !== $error_message ) : ?>
				<div class="ages-alert ages-alert--error" role="alert">
					<?php echo esc_html( $error_message ); ?>
				</div>
			<?php endif; ?>

			<div class="ages-groups-grid">
				<?php foreach ( $defs as $code => $def ) : ?>
					<?php
					$sku        = (string) $def['sku'];
					$product_id = function_exists( 'wc_get_product_id_by_sku' ) ? absint( wc_get_product_id_by_sku( $sku ) ) : 0;
					$product    = $product_id > 0 ? wc_get_product( $product_id ) : null;
					$capacity   = absint( $def['capacity'] );
					$available  = ( $product instanceof WC_Product ) ? AGES_Reservation::get_available_seats( $product ) : 0;
					$occupied   = max( 0, $capacity - $available );
					$pct        = $capacity > 0 ? min( 100, (int) round( ( $occupied / $capacity ) * 100 ) ) : 0;
					$enroll_url = add_query_arg( 'ages_enroll_sku', $sku, (string) $taller_url );
					$schedule   = ( $product instanceof WC_Product && '' !== (string) $product->get_meta( '_ages_schedule', true ) )
						? (string) $product->get_meta( '_ages_schedule', true )
						: (string) $def['schedule'];
					$kit_name   = ( $product instanceof WC_Product && '' !== (string) $product->get_meta( '_ages_kit_name', true ) )
						? (string) $product->get_meta( '_ages_kit_name', true )
						: (string) $def['kit_name'];
					$ref_price  = ( $product instanceof WC_Product && '' !== (string) $product->get_meta( '_ages_regular_ref_price', true ) )
						? (string) $product->get_meta( '_ages_regular_ref_price', true )
						: (string) $def['ref_price'];
					?>
					<article class="ages-card ages-group-card">
						<div class="ages-group-card-head">
							<span class="ages-badge ages-badge--group">
								<?php
								printf(
									/* translators: %s: Group code A or B */
									esc_html__( 'Grupo %s', 'ages-inscripciones' ),
									esc_html( $code )
								);
								?>
							</span>
							<span class="ages-badge <?php echo $available > 0 ? 'ages-badge--available' : 'ages-badge--full'; ?>">
								<?php
								if ( $available > 0 ) {
									printf(
										/* translators: 1: available seats, 2: total capacity */
										esc_html__( '%1$d de %2$d lugares disponibles', 'ages-inscripciones' ),
										absint( $available ),
										absint( $capacity )
									);
								} else {
									esc_html_e( 'Cupo lleno (0 disponibles)', 'ages-inscripciones' );
								}
								?>
							</span>
						</div>

						<h2 class="ages-group-title"><?php echo esc_html( (string) $def['name'] ); ?></h2>
						<p class="ages-group-desc"><?php echo esc_html( (string) $def['description'] ); ?></p>

						<dl class="ages-specs">
							<div class="ages-spec-row">
								<dt><?php esc_html_e( 'Horario', 'ages-inscripciones' ); ?></dt>
								<dd><?php echo esc_html( $schedule ); ?></dd>
							</div>
							<div class="ages-spec-row">
								<dt><?php esc_html_e( 'Kit incluido', 'ages-inscripciones' ); ?></dt>
								<dd><?php echo esc_html( $kit_name ); ?></dd>
							</div>
							<div class="ages-spec-row">
								<dt><?php esc_html_e( 'Edades', 'ages-inscripciones' ); ?></dt>
								<dd><?php esc_html_e( '6 a 12 años', 'ages-inscripciones' ); ?></dd>
							</div>
						</dl>

						<div class="ages-progress-wrap" aria-label="<?php esc_attr_e( 'Ocupación del grupo', 'ages-inscripciones' ); ?>">
							<div class="ages-progress-track">
								<div class="ages-progress-fill" style="width: <?php echo esc_attr( (string) $pct ); ?>%;"></div>
							</div>
							<span class="ages-progress-caption">
								<?php
								printf(
									/* translators: 1: occupied seats, 2: capacity */
									esc_html__( '%1$d / %2$d lugares reservados o confirmados', 'ages-inscripciones' ),
									absint( $occupied ),
									absint( $capacity )
								);
								?>
							</span>
						</div>

						<div class="ages-price-box">
							<del class="ages-price-ref">$<?php echo esc_html( $ref_price ); ?> MXN</del>
							<strong class="ages-price-demo">$<?php echo esc_html( AGES_DEMO_PRICE ); ?> MXN</strong>
							<span class="ages-price-tag"><?php esc_html_e( '(Modo Demo Hackatón)', 'ages-inscripciones' ); ?></span>
						</div>

						<div class="ages-card-actions">
							<?php if ( $available > 0 && $product instanceof WC_Product ) : ?>
								<a class="ages-btn ages-btn--primary" href="<?php echo esc_url( $enroll_url ); ?>">
									<?php
									printf(
										/* translators: %s: Group code A or B */
										esc_html__( 'Inscribirme en Grupo %s', 'ages-inscripciones' ),
										esc_html( $code )
									);
									?>
								</a>
							<?php else : ?>
								<button type="button" class="ages-btn ages-btn--disabled" disabled>
									<?php esc_html_e( 'Cupo agotado temporalmente', 'ages-inscripciones' ); ?>
								</button>
							<?php endif; ?>
						</div>
					</article>
				<?php endforeach; ?>
			</div>

			<footer class="ages-landing-footer">
				<p class="ages-disclaimer">
					<?php esc_html_e( 'Integración independiente construida para el Hackatón México sobre WooCommerce y la pasarela CoDi (Pey). No representa afiliación oficial con Pey ni con Banco de México.', 'ages-inscripciones' ); ?>
				</p>
				<p class="ages-staff-link">
					<a href="<?php echo esc_url( (string) $tablero_url ); ?>">
						<?php esc_html_e( 'Ir al Tablero de Operaciones AGES (Personal y Revisores)', 'ages-inscripciones' ); ?>
					</a>
				</p>
			</footer>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Handle direct-to-checkout URL parameter (?ages_enroll_sku=AGES-PI-GPO-A|B).
	 *
	 * Validates SKU, checks live seat availability, enforces single-group qty=1 cart,
	 * initializes guest WC session cookie, and redirects directly to Classic Checkout.
	 *
	 * @return void
	 */
	public static function handle_direct_enroll_redirect() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public enrollment GET action validated against strict SKU allowlist.
		if ( is_admin() || ! isset( $_GET['ages_enroll_sku'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$sku          = sanitize_text_field( wp_unslash( $_GET['ages_enroll_sku'] ) );
		$redirect_err = remove_query_arg( array( 'ages_enroll_sku', 'ages_error' ) );

		if ( ! in_array( $sku, self::get_workshop_skus(), true ) ) {
			wp_safe_redirect( add_query_arg( 'ages_error', 'invalid_sku', $redirect_err ) );
			exit;
		}

		$product_id = function_exists( 'wc_get_product_id_by_sku' ) ? absint( wc_get_product_id_by_sku( $sku ) ) : 0;
		$product    = $product_id > 0 ? wc_get_product( $product_id ) : null;

		if ( ! $product instanceof WC_Product || ! $product->is_purchasable() ) {
			wp_safe_redirect( add_query_arg( 'ages_error', 'cart_error', $redirect_err ) );
			exit;
		}

		if ( AGES_Reservation::get_available_seats( $product ) <= 0 ) {
			wp_safe_redirect( add_query_arg( 'ages_error', 'sold_out', $redirect_err ) );
			exit;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			wp_safe_redirect( add_query_arg( 'ages_error', 'cart_error', $redirect_err ) );
			exit;
		}

		if ( WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		WC()->cart->empty_cart();
		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
		if ( ! $cart_item_key ) {
			wp_safe_redirect( add_query_arg( 'ages_error', 'cart_error', $redirect_err ) );
			exit;
		}

		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * Ensure only 1 workshop group (qty 1) can be in the cart at a time if added manually.
	 *
	 * @param bool|mixed $passed     Current validation state.
	 * @param int|mixed  $product_id Product being added.
	 * @param int|mixed  $quantity   Quantity requested.
	 * @return bool
	 */
	public static function validate_single_group_cart( $passed, $product_id, $quantity ): bool {
		$is_passed = (bool) $passed;
		$pid       = absint( $product_id );
		$qty       = absint( $quantity );

		if ( ! $is_passed || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $is_passed;
		}

		$product = wc_get_product( $pid );
		if ( ! $product instanceof WC_Product ) {
			return $is_passed;
		}

		$sku = (string) $product->get_sku();
		if ( ! in_array( $sku, self::get_workshop_skus(), true ) ) {
			return $is_passed;
		}

		if ( $qty > 1 ) {
			wc_add_notice( __( 'Solo puedes inscribir 1 lugar por pedido en esta demo.', 'ages-inscripciones' ), 'error' );
			return false;
		}

		// Replace any previous workshop group cleanly when switching via WooCommerce URL.
		if ( self::cart_has_workshop_product() ) {
			WC()->cart->empty_cart();
		}

		return true;
	}

	/**
	 * Display the mandatory hackathon demo privacy & $0.01 notice above Classic Checkout.
	 *
	 * @return void
	 */
	public static function render_checkout_demo_notice() {
		if ( ! self::cart_has_workshop_product() ) {
			return;
		}
		$group_info = self::get_cart_group_info();
		?>
		<div class="ages-demo-banner ages-checkout-banner" role="note">
			<p>
				<strong><?php esc_html_e( 'Pequeños Inventores:', 'ages-inscripciones' ); ?></strong>
				<?php esc_html_e( 'Demo pública del Hackatón México — utiliza datos ficticios y monto simbólico de $0.01 MXN real vía CoDi.', 'ages-inscripciones' ); ?>
			</p>
			<?php if ( '' !== $group_info['group_name'] ) : ?>
				<p class="ages-checkout-summary">
					<?php
					printf(
						/* translators: 1: group name, 2: schedule, 3: kit name */
						esc_html__( 'Grupo seleccionado: %1$s · %2$s · Incluye: %3$s', 'ages-inscripciones' ),
						esc_html( $group_info['group_name'] ),
						esc_html( $group_info['schedule'] ),
						esc_html( $group_info['kit_name'] )
					);
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Simplify WooCommerce checkout fields for workshop orders so judges complete checkout in 15 seconds.
	 *
	 * @param array $fields Checkout fields array.
	 * @return array
	 */
	public static function filter_checkout_fields( array $fields ): array {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $fields;
		}
		if ( ! self::cart_has_workshop_product() ) {
			return $fields;
		}

		$remove_billing = array(
			'billing_address_1',
			'billing_address_2',
			'billing_city',
			'billing_postcode',
			'billing_state',
			'billing_country',
			'billing_company',
			'billing_last_name',
			'billing_first_name',
		);

		foreach ( $remove_billing as $key ) {
			if ( isset( $fields['billing'][ $key ] ) ) {
				$fields['billing'][ $key ]['required'] = false;
				unset( $fields['billing'][ $key ] );
			}
		}

		if ( isset( $fields['billing']['billing_email'] ) ) {
			$fields['billing']['billing_email']['required']    = false;
			$fields['billing']['billing_email']['label']       = __( 'Correo electrónico (ficticio)', 'ages-inscripciones' );
			$fields['billing']['billing_email']['placeholder'] = 'familia.demo@ejemplo.mx';
			$fields['billing']['billing_email']['priority']    = 10;
		}

		if ( isset( $fields['billing']['billing_phone'] ) ) {
			$fields['billing']['billing_phone']['required']    = false;
			$fields['billing']['billing_phone']['label']       = __( 'Teléfono de contacto', 'ages-inscripciones' );
			$fields['billing']['billing_phone']['placeholder'] = '5512345678';
			$fields['billing']['billing_phone']['priority']    = 20;
		}

		unset( $fields['shipping'] );
		if ( isset( $fields['order']['order_comments'] ) ) {
			unset( $fields['order']['order_comments'] );
		}

		return $fields;
	}

	/**
	 * Resolve default country for simplified workshop checkouts before validation.
	 *
	 * @return string Two-letter ISO country code.
	 */
	protected static function resolve_default_country(): string {
		$base = ( function_exists( 'WC' ) && WC()->countries ) ? (string) WC()->countries->get_base_country() : '';
		return '' !== $base ? $base : 'MX';
	}

	/**
	 * Ensure billing_country is populated in posted checkout data before WC_Checkout::validate_posted_data().
	 *
	 * Prevents WooCommerce 8.x/9.x from aborting guest checkout when billing_country is unset from the form.
	 *
	 * @param array|mixed $data Posted checkout data.
	 * @return array
	 */
	public static function filter_checkout_posted_data( $data ): array {
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		if ( self::cart_has_workshop_product() && empty( $data['billing_country'] ) ) {
			$data['billing_country'] = self::resolve_default_country();
		}
		return $data;
	}

	/**
	 * Provide a default billing_country for guest workshop sessions when customer location is empty.
	 *
	 * @param mixed $value Current default country value.
	 * @param mixed $input Checkout field key.
	 * @return mixed
	 */
	public static function filter_default_billing_country( $value, $input = '' ) {
		if ( self::cart_has_workshop_product() && ( null === $value || '' === trim( (string) $value ) ) ) {
			return self::resolve_default_country();
		}
		return $value;
	}

	/**
	 * Disable shipping address requirements for workshop carts.
	 *
	 * @param bool|mixed $needs_shipping Existing flag.
	 * @return bool
	 */
	public static function filter_needs_shipping_address( $needs_shipping ): bool {
		if ( self::cart_has_workshop_product() ) {
			return false;
		}
		return (bool) $needs_shipping;
	}

	/**
	 * Hide WooCommerce order notes textarea for workshop carts (replaced by ages_notes).
	 *
	 * @param bool|mixed $enabled Existing flag.
	 * @return bool
	 */
	public static function filter_enable_order_notes_field( $enabled ): bool {
		if ( self::cart_has_workshop_product() ) {
			return false;
		}
		return (bool) $enabled;
	}

	/**
	 * Provide clean Spanish privacy notice on workshop checkout (avoiding mixed English defaults).
	 *
	 * @param string $text Existing WooCommerce privacy text.
	 * @return string
	 */
	public static function filter_privacy_policy_text( string $text ): string {
		if ( self::cart_has_workshop_product() ) {
			return __( 'Demo pública del Hackatón México: usa únicamente datos ficticios. Al continuar, se generará un cobro real simbólico de $0.01 MXN vía CoDi.', 'ages-inscripciones' );
		}
		return $text;
	}

	/**
	 * Customize primary checkout submit button copy for workshop CoDi enrollments.
	 *
	 * @param string $text Default button label.
	 * @return string
	 */
	public static function filter_order_button_text( string $text ): string {
		if ( self::cart_has_workshop_product() ) {
			return __( 'Generar cobro CoDi ($0.01 MXN)', 'ages-inscripciones' );
		}
		return $text;
	}

	/**
	 * Render custom Pequeños Inventores family/child fields inside Classic Checkout.
	 *
	 * @param WC_Checkout $checkout WooCommerce checkout instance.
	 * @return void
	 */
	public static function render_checkout_enrollment_fields( $checkout ) {
		if ( ! self::cart_has_workshop_product() ) {
			return;
		}
		?>
		<div id="ages-enrollment-checkout-fields" class="ages-checkout-section">
			<h3><?php esc_html_e( 'Datos ficticios de la inscripción (Pequeños Inventores)', 'ages-inscripciones' ); ?></h3>
			<p class="ages-checkout-hint">
				<?php esc_html_e( 'Para cuidar tu privacidad en esta demo pública, usa nombres ficticios.', 'ages-inscripciones' ); ?>
			</p>
			<?php
			woocommerce_form_field(
				'ages_tutor_name',
				array(
					'type'        => 'text',
					'class'       => array( 'form-row-wide' ),
					'label'       => __( 'Nombre de padre/madre o tutor', 'ages-inscripciones' ),
					'placeholder' => __( 'Ej. Sofía Hernández', 'ages-inscripciones' ),
					'required'    => true,
				),
				$checkout instanceof WC_Checkout ? $checkout->get_value( 'ages_tutor_name' ) : ''
			);

			woocommerce_form_field(
				'ages_child_name',
				array(
					'type'        => 'text',
					'class'       => array( 'form-row-first' ),
					'label'       => __( 'Nombre del pequeño inventor', 'ages-inscripciones' ),
					'placeholder' => __( 'Ej. Mateo Hernández', 'ages-inscripciones' ),
					'required'    => true,
				),
				$checkout instanceof WC_Checkout ? $checkout->get_value( 'ages_child_name' ) : ''
			);

			woocommerce_form_field(
				'ages_child_age',
				array(
					'type'              => 'number',
					'class'             => array( 'form-row-last' ),
					'label'             => __( 'Edad del niño/a (6–12 años)', 'ages-inscripciones' ),
					'placeholder'       => '9',
					'required'          => true,
					'custom_attributes' => array(
						'min'  => '6',
						'max'  => '12',
						'step' => '1',
					),
				),
				$checkout instanceof WC_Checkout ? $checkout->get_value( 'ages_child_age' ) : ''
			);

			woocommerce_form_field(
				'ages_notes',
				array(
					'type'        => 'textarea',
					'class'       => array( 'form-row-wide' ),
					'label'       => __( 'Alergias o notas', 'ages-inscripciones' ),
					'placeholder' => __( 'Ej. Ninguna (dato ficticio)', 'ages-inscripciones' ),
					'required'    => false,
				),
				$checkout instanceof WC_Checkout ? $checkout->get_value( 'ages_notes' ) : ''
			);
			?>
		</div>
		<?php
	}

	/**
	 * Validate required family/child fields during Classic Checkout processing.
	 *
	 * @return void
	 */
	public static function validate_checkout_enrollment_fields() {
		if ( ! self::cart_has_workshop_product() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce checkout before this hook.
		$tutor_name = isset( $_POST['ages_tutor_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ages_tutor_name'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$child_name = isset( $_POST['ages_child_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ages_child_name'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$child_age_raw = isset( $_POST['ages_child_age'] ) ? wp_unslash( $_POST['ages_child_age'] ) : '';

		if ( '' === trim( $tutor_name ) ) {
			wc_add_notice( __( 'Ingresa el nombre de padre/madre o tutor (puede ser ficticio).', 'ages-inscripciones' ), 'error' );
		}

		if ( '' === trim( $child_name ) ) {
			wc_add_notice( __( 'Ingresa el nombre del pequeño inventor (puede ser ficticio).', 'ages-inscripciones' ), 'error' );
		}

		$child_age = is_numeric( $child_age_raw ) ? (int) $child_age_raw : 0;
		if ( $child_age < 6 || $child_age > 12 ) {
			wc_add_notice( __( 'La edad del niño/a debe estar entre 6 y 12 años.', 'ages-inscripciones' ), 'error' );
		}
	}

	/**
	 * Persist workshop enrollment fields and group metadata on the WooCommerce order (HPOS-safe).
	 *
	 * @param WC_Order $order WooCommerce order being created.
	 * @param array    $data  Posted checkout data.
	 * @return void
	 */
	public static function save_checkout_enrollment_meta( WC_Order $order, array $data ) {
		if ( ! self::cart_has_workshop_product() && ! self::order_is_workshop( $order ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce checkout.
		$tutor_name = isset( $_POST['ages_tutor_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ages_tutor_name'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$child_name = isset( $_POST['ages_child_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ages_child_name'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$child_age = isset( $_POST['ages_child_age'] ) ? absint( wp_unslash( $_POST['ages_child_age'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$notes = isset( $_POST['ages_notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ages_notes'] ) ) : '';

		$group_info = self::get_cart_group_info();

		$order->update_meta_data( '_ages_tutor_name', $tutor_name );
		$order->update_meta_data( '_ages_child_name', $child_name );
		$order->update_meta_data( '_ages_child_age', (string) $child_age );
		$order->update_meta_data( '_ages_notes', $notes );
		$order->update_meta_data( '_ages_group_code', $group_info['group_code'] );
		$order->update_meta_data( '_ages_group_name', $group_info['group_name'] );
		$order->update_meta_data( '_ages_schedule', $group_info['schedule'] );
		$order->update_meta_data( '_ages_kit_name', $group_info['kit_name'] );

		if ( '' !== $tutor_name && '' === (string) $order->get_billing_first_name() ) {
			$order->set_billing_first_name( $tutor_name );
		}
		if ( '' === (string) $order->get_billing_country() ) {
			$order->set_billing_country( 'MX' );
		}
	}

	/**
	 * Handle CoDi payment confirmation hook fired by wc-codi-pey-gateway.
	 *
	 * @param WC_Order $order   Confirmed WooCommerce order.
	 * @param array    $payload CoDi payment event payload.
	 * @return void
	 */
	public static function handle_payment_confirmed( $order, $payload = array() ) {
		if ( ! $order instanceof WC_Order || ! self::order_is_workshop( $order ) ) {
			return;
		}
		self::ensure_order_folio( $order );
	}

	/**
	 * Handle CoDi manual review hook fired by wc-codi-pey-gateway without issuing a confirmed folio.
	 *
	 * @param WC_Order $order   Order flagged for review.
	 * @param array    $payload CoDi payment event payload.
	 * @return void
	 */
	public static function handle_payment_review_required( $order, $payload = array() ) {
		if ( ! $order instanceof WC_Order || ! self::order_is_workshop( $order ) ) {
			return;
		}

		$reason = sanitize_text_field( (string) ( $payload['reason'] ?? $order->get_meta( '_codi_review_reason', true ) ) );
		$order->add_order_note(
			sprintf(
				/* translators: %s: review reason code */
				__( 'AGES Inscripciones: Caso enviado al Tablero de Operaciones para revisión manual (%s). No se asignará kit adicional hasta resolver.', 'ages-inscripciones' ),
				'' !== $reason ? $reason : 'REVIEW_REQUIRED'
			)
		);
		$order->save();
	}

	/**
	 * Handle manual or gateway transition into processing/completed to ensure folio assignment.
	 *
	 * @param int|mixed     $order_id Order ID.
	 * @param WC_Order|null $order    Optional order object passed by WooCommerce.
	 * @return void
	 */
	public static function handle_order_status_confirmed( $order_id, $order = null ) {
		$resolved = $order instanceof WC_Order ? $order : wc_get_order( absint( $order_id ) );
		if ( ! $resolved instanceof WC_Order || ! self::order_is_workshop( $resolved ) ) {
			return;
		}
		self::ensure_order_folio( $resolved );
	}

	/**
	 * Append Pequeños Inventores Enrollment Pass fields to Task 4's order-status polling JSON response.
	 *
	 * @param array|mixed $response Existing response array from wc-codi-pey-gateway.
	 * @param WC_Order    $order    WooCommerce order object.
	 * @return array
	 */
	public static function filter_order_status_response( $response, $order ): array {
		if ( ! is_array( $response ) ) {
			$response = array();
		}
		if ( ! $order instanceof WC_Order || ! self::order_is_workshop( $order ) ) {
			return $response;
		}

		if ( $order->has_status( array( 'processing', 'completed' ) ) ) {
			$folio      = self::ensure_order_folio( $order );
			$group_info = self::resolve_order_group_info( $order );

			$response['folio']     = $folio;
			$response['groupName'] = $group_info['group_name'];
			$response['childName'] = (string) $order->get_meta( '_ages_child_name', true );
			$response['childAge']  = (string) $order->get_meta( '_ages_child_age', true );
			$response['tutorName'] = (string) $order->get_meta( '_ages_tutor_name', true );
			$response['schedule']  = $group_info['schedule'];
			$response['kitName']   = $group_info['kit_name'];
		}

		return $response;
	}

	/**
	 * Generate and persist an idempotent, concurrency-safe enrollment folio (PI-2026-A-001 / PI-2026-B-001).
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string Generated or existing folio, or empty string if not a workshop order.
	 */
	public static function ensure_order_folio( WC_Order $order ): string {
		$order_id = absint( $order->get_id() );
		if ( $order_id <= 0 ) {
			return '';
		}

		$fresh_pre = wc_get_order( $order_id );
		if ( ! $fresh_pre instanceof WC_Order || ! self::order_is_workshop( $fresh_pre ) ) {
			return '';
		}

		$existing_pre = (string) $fresh_pre->get_meta( '_ages_folio', true );
		if ( '' !== $existing_pre ) {
			return $existing_pre;
		}

		$lock_option = 'ages_folio_lock_' . $order_id;
		$acquired    = self::acquire_option_lock( $lock_option );
		if ( ! $acquired ) {
			return '';
		}

		try {
			$fresh = wc_get_order( $order_id );
			if ( ! $fresh instanceof WC_Order ) {
				return '';
			}

			$existing = (string) $fresh->get_meta( '_ages_folio', true );
			if ( '' !== $existing ) {
				return $existing;
			}

			$group_info = self::resolve_order_group_info( $fresh );
			$group_code = in_array( $group_info['group_code'], array( 'A', 'B' ), true ) ? $group_info['group_code'] : 'A';
			$seq        = self::increment_group_sequence_atomic( $group_code );
			$folio      = sprintf( 'PI-2026-%s-%03d', $group_code, $seq );

			$fresh->update_meta_data( '_ages_folio', $folio );
			$fresh->update_meta_data( '_ages_confirmed_at', (string) time() );
			$fresh->update_meta_data( '_ages_group_code', $group_code );
			$fresh->update_meta_data( '_ages_group_name', $group_info['group_name'] );
			$fresh->update_meta_data( '_ages_schedule', $group_info['schedule'] );
			$fresh->update_meta_data( '_ages_kit_name', $group_info['kit_name'] );
			$fresh->add_order_note(
				sprintf(
					/* translators: 1: folio, 2: group name, 3: kit name */
					__( 'Folio de inscripción asignado: %1$s (%2$s). Kit reservado: %3$s.', 'ages-inscripciones' ),
					$folio,
					$group_info['group_name'],
					$group_info['kit_name']
				)
			);
			$fresh->save();

			return $folio;
		} finally {
			delete_option( $lock_option );
		}
	}

	/**
	 * Atomically increment the per-group folio sequence counter via $wpdb SQL + fallback option lock.
	 *
	 * @param string $group_code Group identifier ('A' or 'B').
	 * @return int Incremented positive sequence number.
	 */
	protected static function increment_group_sequence_atomic( string $group_code ): int {
		global $wpdb;

		$option_name = 'ages_folio_seq_' . $group_code;
		add_option( $option_name, '0', '', 'no' );

		if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) ) {
			// Atomic InnoDB row-level increment using MySQL LAST_INSERT_ID(expr).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID( CAST( option_value AS UNSIGNED ) + 1 ) WHERE option_name = %s",
					$option_name
				)
			);
			if ( false !== $updated && $updated > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$next_seq = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
				wp_cache_delete( $option_name, 'options' );
				if ( $next_seq > 0 ) {
					return $next_seq;
				}
			}
		}

		// Safe locked fallback if direct $wpdb LAST_INSERT_ID was unavailable.
		$seq_lock = 'ages_folio_seq_lock_' . $group_code;
		self::acquire_option_lock( $seq_lock );
		try {
			wp_cache_delete( $option_name, 'options' );
			$current = absint( get_option( $option_name, 0 ) );
			$next    = $current + 1;
			update_option( $option_name, (string) $next, false );
			return $next;
		} finally {
			delete_option( $seq_lock );
		}
	}

	/**
	 * Acquire an atomic WordPress option lock with stale lock recovery.
	 *
	 * @param string $lock_option Option key used as mutex.
	 * @return bool
	 */
	protected static function acquire_option_lock( string $lock_option ): bool {
		$waited_usec = 0;

		while ( true ) {
			if ( add_option( $lock_option, (string) time(), '', 'no' ) ) {
				return true;
			}

			wp_cache_delete( $lock_option, 'options' );
			$lock_ts = absint( get_option( $lock_option, 0 ) );
			if ( $lock_ts > 0 && ( time() - $lock_ts ) > self::LOCK_TTL_SECONDS ) {
				delete_option( $lock_option );
				if ( add_option( $lock_option, (string) time(), '', 'no' ) ) {
					return true;
				}
			}

			if ( $waited_usec >= self::LOCK_MAX_WAIT_USEC ) {
				return false;
			}

			usleep( self::LOCK_RETRY_USEC );
			$waited_usec += self::LOCK_RETRY_USEC;
		}
	}

	/**
	 * Render the Enrollment Pass card (or live awaiting placeholder) on the Thank-You page.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return void
	 */
	public static function render_thankyou_pass( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		self::output_enrollment_pass( $order );
	}

	/**
	 * Render the Enrollment Pass card on View Order outside the Thank-You endpoint.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return void
	 */
	public static function render_view_order_pass( $order_id ) {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		self::output_enrollment_pass( $order );
	}

	/**
	 * Output the printable Enrollment Pass HTML + live JS listener markup for workshop orders.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return void
	 */
	protected static function output_enrollment_pass( WC_Order $order ) {
		if ( ! self::order_is_workshop( $order ) ) {
			return;
		}

		wp_enqueue_style( 'ages-inscripciones' );
		wp_enqueue_script( 'ages-thankyou-pass' );

		$is_confirmed = $order->has_status( array( 'processing', 'completed' ) );
		$needs_review = ( '1' === (string) $order->get_meta( '_codi_needs_review', true ) ) || $order->has_status( 'on-hold' );
		$is_pending   = $order->has_status( 'pending' );
		$folio        = $is_confirmed ? self::ensure_order_folio( $order ) : (string) $order->get_meta( '_ages_folio', true );
		$group_info   = self::resolve_order_group_info( $order );
		$tutor_name   = (string) $order->get_meta( '_ages_tutor_name', true );
		$child_name   = (string) $order->get_meta( '_ages_child_name', true );
		$child_age    = (string) $order->get_meta( '_ages_child_age', true );
		$taller_id    = absint( get_option( 'ages_taller_page_id', 0 ) );
		$taller_url   = $taller_id > 0 ? get_permalink( $taller_id ) : home_url( '/pequenos-inventores/' );
		?>
		<div class="ages-wrap ages-thankyou-section">
			<div
				id="ages-pass-waiting"
				class="ages-alert ages-alert--info"
				<?php echo ( $is_pending && ! $is_confirmed && ! $needs_review ) ? '' : 'hidden style="display:none;"'; ?>
			>
				<strong><?php esc_html_e( 'Pase de Inscripción pendiente:', 'ages-inscripciones' ); ?></strong>
				<?php esc_html_e( 'Tu folio y pase imprimible de Pequeños Inventores aparecerán aquí automáticamente en cuanto se confirme el pago CoDi.', 'ages-inscripciones' ); ?>
			</div>

			<div
				id="ages-pass-review"
				class="ages-alert ages-alert--warning"
				<?php echo ( $needs_review && ! $is_confirmed ) ? '' : 'hidden style="display:none;"'; ?>
			>
				<strong><?php esc_html_e( 'Inscripción en revisión manual:', 'ages-inscripciones' ); ?></strong>
				<span id="ages-pass-review-detail">
					<?php esc_html_e( 'Detectamos una incidencia en el pago CoDi. Nuestro equipo revisará tu orden en el Tablero de Operaciones antes de emitir el folio.', 'ages-inscripciones' ); ?>
				</span>
			</div>

			<section
				id="ages-enrollment-pass"
				class="ages-pass-card"
				aria-live="polite"
				<?php echo $is_confirmed ? '' : 'hidden style="display:none;"'; ?>
			>
				<div class="ages-pass-header">
					<div>
						<span class="ages-eyebrow"><?php esc_html_e( 'Pase de Inscripción Confirmado', 'ages-inscripciones' ); ?></span>
						<h2 class="ages-pass-title"><?php echo esc_html( AGES_WORKSHOP_NAME ); ?></h2>
					</div>
					<div class="ages-pass-folio-box">
						<span class="ages-pass-folio-label"><?php esc_html_e( 'Folio único', 'ages-inscripciones' ); ?></span>
						<strong id="ages-pass-folio" class="ages-pass-folio-code"><?php echo esc_html( $folio ); ?></strong>
					</div>
				</div>

				<dl class="ages-pass-grid">
					<div class="ages-pass-item">
						<dt><?php esc_html_e( 'Grupo', 'ages-inscripciones' ); ?></dt>
						<dd id="ages-pass-group"><?php echo esc_html( $group_info['group_name'] ); ?></dd>
					</div>
					<div class="ages-pass-item">
						<dt><?php esc_html_e( 'Horario', 'ages-inscripciones' ); ?></dt>
						<dd id="ages-pass-schedule"><?php echo esc_html( $group_info['schedule'] ); ?></dd>
					</div>
					<div class="ages-pass-item">
						<dt><?php esc_html_e( 'Pequeño inventor', 'ages-inscripciones' ); ?></dt>
						<dd id="ages-pass-child">
							<?php
							echo esc_html( $child_name );
							if ( '' !== $child_age ) {
								echo esc_html( ' (' . $child_age . ' años)' );
							}
							?>
						</dd>
					</div>
					<div class="ages-pass-item">
						<dt><?php esc_html_e( 'Padre / Madre / Tutor', 'ages-inscripciones' ); ?></dt>
						<dd id="ages-pass-tutor"><?php echo esc_html( $tutor_name ); ?></dd>
					</div>
					<div class="ages-pass-item">
						<dt><?php esc_html_e( 'Kit asignado', 'ages-inscripciones' ); ?></dt>
						<dd id="ages-pass-kit"><?php echo esc_html( $group_info['kit_name'] ); ?></dd>
					</div>
					<div class="ages-pass-item">
						<dt><?php esc_html_e( 'Pedido WooCommerce', 'ages-inscripciones' ); ?></dt>
						<dd>#<?php echo esc_html( (string) $order->get_order_number() ); ?></dd>
					</div>
				</dl>

				<div class="ages-pass-actions no-print">
					<button type="button" id="ages-print-pass-btn" class="ages-btn ages-btn--primary">
						<?php esc_html_e( 'Imprimir Pase de Inscripción', 'ages-inscripciones' ); ?>
					</button>
					<a class="ages-btn ages-btn--secondary" href="<?php echo esc_url( (string) $taller_url ); ?>">
						<?php esc_html_e( 'Volver a Pequeños Inventores', 'ages-inscripciones' ); ?>
					</a>
				</div>
			</section>
		</div>
		<?php
	}

	/**
	 * Display Pequeños Inventores metadata inside WP Admin Order view (HPOS-safe).
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return void
	 */
	public static function render_admin_order_enrollment_meta( $order ) {
		if ( ! $order instanceof WC_Order || ! self::order_is_workshop( $order ) ) {
			return;
		}

		$folio      = (string) $order->get_meta( '_ages_folio', true );
		$tutor      = (string) $order->get_meta( '_ages_tutor_name', true );
		$child      = (string) $order->get_meta( '_ages_child_name', true );
		$age        = (string) $order->get_meta( '_ages_child_age', true );
		$notes      = (string) $order->get_meta( '_ages_notes', true );
		$group_info = self::resolve_order_group_info( $order );
		?>
		<div class="ages-admin-order-meta" style="margin-top:12px;padding:10px;border:1px solid #dcdcde;background:#f8fafc;">
			<h4 style="margin:0 0 6px;"><?php esc_html_e( 'Inscripción Pequeños Inventores (AGES)', 'ages-inscripciones' ); ?></h4>
			<p style="margin:0;">
				<strong><?php esc_html_e( 'Folio:', 'ages-inscripciones' ); ?></strong>
				<?php echo '' !== $folio ? esc_html( $folio ) : esc_html__( 'Pendiente de confirmación', 'ages-inscripciones' ); ?><br />
				<strong><?php esc_html_e( 'Grupo:', 'ages-inscripciones' ); ?></strong> <?php echo esc_html( $group_info['group_name'] ); ?><br />
				<strong><?php esc_html_e( 'Pequeño inventor:', 'ages-inscripciones' ); ?></strong>
				<?php echo esc_html( $child . ( '' !== $age ? ' (' . $age . ' años)' : '' ) ); ?><br />
				<strong><?php esc_html_e( 'Tutor:', 'ages-inscripciones' ); ?></strong> <?php echo esc_html( $tutor ); ?><br />
				<strong><?php esc_html_e( 'Kit:', 'ages-inscripciones' ); ?></strong> <?php echo esc_html( $group_info['kit_name'] ); ?>
				<?php if ( '' !== $notes ) : ?>
					<br /><strong><?php esc_html_e( 'Alergias / Notas:', 'ages-inscripciones' ); ?></strong> <?php echo esc_html( $notes ); ?>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}
}
