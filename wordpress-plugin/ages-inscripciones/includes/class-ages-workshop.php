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
		add_filter( 'woocommerce_get_privacy_policy_text', array( __CLASS__, 'filter_privacy_policy_text' ), 20, 2 );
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
		if ( ! wp_style_is( 'ages-inscripciones', 'registered' ) ) {
			wp_register_style(
				'ages-inscripciones',
				AGES_INSCRIPCIONES_PLUGIN_URL . 'assets/css/ages-inscripciones.css',
				array(),
				AGES_SCENE_VERSION
			);
		}

		self::register_scene_script();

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
	 * Vector backdrop. The skyline stretches, while the robots keep their proportions.
	 */
	private static function render_city(): void {
		?>
		<svg class="ages-city-svg" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">
			<defs>
				<symbol id="ages-day" viewBox="0 0 24 24">
					<circle cx="12" cy="12" r="5" fill="currentColor" stroke="none"/>
					<path d="M12 1v2m0 18v2M1 12h2m18 0h2M4.2 4.2l1.5 1.5m12.6 12.6 1.5 1.5m0-15.6-1.5 1.5M5.7 18.3l-1.5 1.5"/>
				</symbol>
				<symbol id="ages-dusk" viewBox="0 0 24 24">
					<path fill="currentColor" stroke="none" d="M10 2A10 10 0 1 0 22 15 9 9 0 0 1 10 2M17 1l1.4 4.6L23 7l-4.6 1.4L17 13l-1.4-4.6L11 7l4.6-1.4Z"/>
				</symbol>
				<symbol id="ages-clock" viewBox="0 0 24 24">
					<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>
				</symbol>
				<symbol id="ages-kit" viewBox="0 0 24 24">
					<path d="m12 2 9 5v10l-9 5-9-5V7zM3 7l9 5 9-5m-9 5v10M7.5 4.5l9 5v4"/>
				</symbol>
				<symbol id="ages-gear" viewBox="0 0 24 24">
					<circle cx="12" cy="12" r="3"/>
					<path d="M10 2h4l.7 2.6 2.3 1.3 2.6-.6 2 3.4-1.9 2v2.6l1.9 2-2 3.4-2.6-.6-2.3 1.3L14 22h-4l-.7-2.6L7 18.1l-2.6.6-2-3.4 1.9-2v-2.6l-1.9-2 2-3.4 2.6.6 2.3-1.3Z"/>
				</symbol>
				<linearGradient id="ages-blue" x2="0" y2="1">
					<stop stop-color="#75ccff"/><stop offset=".68" stop-color="#e2f8ff"/>
				</linearGradient>
				<linearGradient id="ages-gold" x1=".45" y1="0" x2=".1" y2=".7">
					<stop stop-color="#ade8ff"/><stop offset=".6" stop-color="#fff8d1"/><stop offset="1" stop-color="#ffce89"/>
				</linearGradient>
				<linearGradient id="ages-indigo" x2=".06" y2="1">
					<stop stop-color="#0f172a"/><stop offset=".38" stop-color="#1e1b4b"/>
					<stop offset=".72" stop-color="#584fa4"/><stop offset="1" stop-color="#b77199"/>
				</linearGradient>
				<radialGradient id="ages-dusk-glow" cx=".88" cy=".52" r=".34">
					<stop stop-color="#ffb462"/><stop offset="1" stop-color="#ff7289" stop-opacity="0"/>
				</radialGradient>
				<linearGradient id="ages-sunshine" x2="0" y2="1">
					<stop stop-color="#fff581"/><stop offset="1" stop-color="#ffb52b"/>
				</linearGradient>
				<linearGradient id="ages-shell" x2=".35" y2="1">
					<stop stop-color="#fff"/><stop offset=".6" stop-color="#f4fcff"/><stop offset="1" stop-color="#a5c7ec"/>
				</linearGradient>
				<linearGradient id="ages-glass" x2=".3" y2="1">
					<stop stop-color="#285388"/><stop offset="1" stop-color="#0b1b43"/>
				</linearGradient>
				<pattern id="ages-stars" width="293" height="169" patternUnits="userSpaceOnUse">
					<path fill="#fff9dc" d="M55 54l2 6 5 2-5 1-2 7-1-7-6-1 6-2ZM210 116l1 4 4 1-4 1-1 4-1-4-4-1 4-1Z"/>
					<path stroke="#d3edff" stroke-width="3" stroke-linecap="round" d="M18 17h.1M156 120h.1M237 32h.1M96 143h.1"/>
					<path stroke="#fff" stroke-width="1.7" stroke-linecap="round" d="M72 24h.1M133 77h.1M26 133h.1M265 86h.1M177 19h.1M289 153h.1"/>
				</pattern>
				<g id="ages-cloud">
					<path d="M9 53a9 9 0 0 1 0-18h12a23 23 0 0 1 33-19 32 32 0 0 1 60 9 21 21 0 0 1 33 13h13a8 8 0 0 1 0 15Z"/>
					<path d="M43 62h65m12 0h13" stroke="currentColor" stroke-width="5" stroke-linecap="round" opacity=".65"/>
				</g>
				<pattern id="ages-panes" width="27" height="54" patternUnits="userSpaceOnUse">
					<path fill="#bbecff" d="M3 2h18v15H3zM3 29h18v15H3z"/>
					<path fill="#fff" opacity=".5" d="M3 2h18L3 16zM3 29h18L3 43z"/>
				</pattern>
				<pattern id="ages-warm" width="81" height="108" patternUnits="userSpaceOnUse">
					<path fill="#fde68a" d="M3 2h18v15H3zM30 2h18v15H30zM57 29h18v15H57zM3 56h18v15H3zM57 56h18v15H57zM30 83h18v15H30z"/>
				</pattern>
				<g id="ages-windows">
					<rect x="3" y="29" width="72" height="290" rx="3"/>
				</g>
				<g id="ages-tower">
					<path fill="currentColor" d="M0 320V15Q0 0 15 0h75q12 0 25 15v305Z"/>
					<path fill="#153b7e" opacity=".3" d="M94 1l21 14v305H94Z"/>
					<path fill="#fff" opacity=".55" d="M0 24V13Q0 0 14 0h76l9 6H16Q6 6 6 16v8Z"/>
					<rect x="15" y="12" width="55" height="6" rx="3" fill="#fff" opacity=".7"/>
					<use href="#ages-windows" x="9" fill="url(#ages-panes)"/>
					<use href="#ages-windows" x="9" fill="url(#ages-warm)" class="ages-night ages-windows"/>
				</g>
				<g id="ages-tree">
					<path fill="#187f91" d="M-8 1q-23-4-17-29C-20-50-15-74 0-74S20-50 25-28Q32 2-8 1"/>
					<path fill="#44d3ae" d="M-20-5Q-37-22-9-69 11-87 13-31 13-10-20-5"/>
					<path fill="#acf8b6" d="M-17-25Q-11-63 0-64Q-5-38-17-25"/>
					<path stroke="#285581" stroke-width="5" stroke-linecap="round" d="M0 28V-31M0-7l10-10"/>
				</g>
				<g id="ages-lamp">
					<path stroke="#193862" stroke-width="8" d="M0 0v-150"/>
					<rect x="-10" y="-24" width="20" height="24" fill="#286294" rx="4"/>
					<rect x="-16" y="-173" width="32" height="38" rx="12" fill="#dffaff" stroke="#285281" stroke-width="6"/>
					<path fill="#14365e" d="M-23-161Q0-202 23-161Z"/>
					<g class="ages-night ages-bloom">
						<rect x="-13" y="-161" width="26" height="22" rx="7" fill="#fff4aa"/>
						<circle cy="-152" r="36" fill="#ffd55d" opacity=".18"/>
					</g>
				</g>
			</defs>
			<g class="ages-sky">
				<rect width="100%" height="100%" fill="url(#ages-blue)"/>
				<rect class="ages-morning ages-dawn-sky" x="-24%" width="124%" height="100%" fill="url(#ages-gold)"/>
				<g class="ages-night">
					<rect width="100%" height="100%" fill="url(#ages-indigo)"/>
					<rect class="ages-horizon" width="100%" height="100%" fill="url(#ages-dusk-glow)"/>
					<rect class="ages-stars" width="115%" height="70%" fill="url(#ages-stars)"/>
				</g>
			</g>
			<g class="ages-sun">
				<g class="ages-orbit">
					<circle r="75" fill="#ffed91" opacity=".12"/>
					<circle r="54" fill="#ffef97" opacity=".24"/>
					<path d="M0-49v8m0 82v8M-49 0h8m82 0h8M-35-35l6 6m58 58 6 6m0-70-6 6m-58 58-6 6" stroke="#fff598" stroke-width="5" stroke-linecap="round"/>
					<circle r="33" fill="url(#ages-sunshine)" stroke="#fff6ad" stroke-width="3"/>
					<circle class="ages-morning" r="32" fill="#ffe588"/>
					<circle class="ages-night" r="34" fill="#ff9246"/>
				</g>
			</g>
			<g class="ages-clouds" fill="currentColor">
				<use href="#ages-cloud" x="4%" y="11%"/>
				<use href="#ages-cloud" x="84%" y="6%"/>
				<use href="#ages-cloud" x="18%" y="30%"/>
				<use href="#ages-cloud" x="77%" y="34%"/>
				<path d="M40 17q10-4 16 5 4-12 16-11M10 37q9-4 15 4 3-10 12-10" fill="none" stroke="#397bb6" stroke-width="3" stroke-linecap="round" transform="translate(250 76)"/>
			</g>
			<g class="ages-skyline">
				<svg y="31%" width="100%" height="56%" viewBox="0 0 1440 460" preserveAspectRatio="none">
					<g class="ages-skyline-back">
						<path fill="#75bbe9" opacity=".65" d="M0 460V115h74v62h56V92h58v76h43V54h12V35h38v19h15v106h50v-46h145v150h489V95h76v58h85V79h62v45h45V47h61v88h63V78h68v382Z"/>
						<path fill="#5796d3" opacity=".55" d="M0 460V235h156v-61h65v53h51v-84h88v101h660V134h110v108h72v-64h70v44h80V155h88v305Z"/>
						<path stroke="#e6fbff" stroke-width="7" opacity=".45" d="M243 70v123m16-123v123m16-123v123m987-130v120m15-120v120m16-120v120"/>
					</g>
					<g class="ages-skyline-front">
						<path fill="none" stroke="#3476ae" stroke-width="5" d="M45 87V22m13 50V46m1288 80V36m-18 55V64"/>
						<path fill="#4894ce" d="M18 90V55h54v35m1240 20V86h60v24"/>
						<path fill="#ff8659" d="M39 22a6 6 0 1 0 12 0 6 6 0 1 0-12 0M1340 36a6 6 0 1 0 12 0 6 6 0 1 0-12 0"/>
						<use href="#ages-tower" x="-14" y="75" color="#539de0"/>
						<use href="#ages-tower" x="1285" y="98" color="#817ed9"/>
						<use href="#ages-tower" x="90" y="156" color="#54c6d2"/>
						<use href="#ages-tower" x="1380" y="193" color="#3297ce"/>
						<use href="#ages-tower" x="194" y="205" color="#6588d0"/>
						<use href="#ages-tower" x="1180" y="208" color="#39b4ce"/>
						<use href="#ages-tower" transform="translate(370 145) scale(.95 1.1)" color="#5898d3"/>
						<use href="#ages-tower" transform="translate(470 230) scale(.85 .7)" color="#42b7ca"/>
						<use href="#ages-tower" transform="translate(782 253) scale(.85 .64)" color="#7e92dc"/>
						<use href="#ages-tower" transform="translate(953 220) scale(1.15 .75)" color="#429fd6"/>
						<use href="#ages-lamp" x="511" y="440"/>
						<use href="#ages-lamp" x="935" y="440"/>
						<path d="M0 297Q204 297 409 239H1040Q1260 307 1440 293" fill="none" stroke="#3274a5" stroke-width="27"/>
						<path d="M0 289Q204 289 409 231H1040Q1260 299 1440 285" fill="none" stroke="#bce7fa" stroke-width="12"/>
						<path fill="#22909e" d="M0 460V350q29-51 63 13 61-47 95 18 73-85 124 0 63-60 131 0h605q64-64 119-10 88-112 155 0 58-55 95-9 14-70 53-45v143Z"/>
						<use href="#ages-tree" transform="translate(72 410) scale(1.58)"/>
						<use href="#ages-tree" x="225" y="415"/>
						<use href="#ages-tree" transform="translate(1228 410) scale(1.7)"/>
						<use href="#ages-tree" transform="translate(1416 404) scale(1.4)"/>
						<path fill="#4abeac" d="M0 460v-50h1440v50Z"/>
						<path stroke="#aef2d3" stroke-width="10" d="M0 424h1440"/>
						<use href="#ages-lamp" x="32" y="442"/>
						<use href="#ages-lamp" x="1380" y="442"/>
					</g>
				</svg>
			</g>
			<svg y="87%" width="100%" height="13%" viewBox="0 0 1440 110" preserveAspectRatio="none">
				<path fill="#b1def5" d="M0 0h1440v110H0z"/>
				<path stroke="#80bbdc" stroke-width="4" d="M0 12h1440M0 64h1440M150 0 0 110M370 0 265 110M555 0l-46 110M885 0l46 110M1070 0l105 110M1290 0l150 110"/>
				<path stroke="#ddfaff" stroke-width="3" d="M0 15h1440M0 67h1440"/>
			</svg>
			<rect class="ages-night" width="100%" height="100%" fill="#151758" fill-opacity=".19"/>
			<defs>
				<g id="ages-face">
					<rect x="-95" y="-27" width="190" height="51" rx="17" fill="currentColor" stroke="#183964" stroke-width="5"/>
					<rect x="-81" y="-54" width="162" height="110" rx="43" fill="url(#ages-shell)" stroke="#193964" stroke-width="5"/>
					<rect x="-67" y="-40" width="134" height="81" rx="31" fill="url(#ages-glass)" stroke="#768eb6" stroke-width="3"/>
					<path d="M-53-10q2-16 18-17h28" stroke="white" stroke-width="6" opacity=".22" stroke-linecap="round" fill="none"/>
					<path d="M-48 12h9m78 0h9" stroke="#ff9891" stroke-width="6" stroke-linecap="round"/>
				</g>
				<g id="ages-smile" fill="none" stroke="currentColor" stroke-linecap="round">
					<path d="M-30-8V5M30-8V5" stroke-width="13"/>
					<path d="M-10 10Q0 21 10 10" stroke-width="5"/>
				</g>
				<g id="ages-laugh" stroke="currentColor" stroke-linecap="round">
					<path d="M-42 1q11-22 22 0M20 1q11-22 22 0" fill="none" stroke-width="8"/>
					<path d="M-12 8h24C10 26-10 26-12 8Z" fill="currentColor" stroke-linejoin="round" stroke-width="3"/>
				</g>
				<g id="ages-wink" stroke="currentColor" stroke-linecap="round">
					<circle cx="-28" cy="-3" r="11" fill="currentColor"/>
					<path d="M39-10 22-3 39 3M-9 10Q0 22 13 8" stroke-linejoin="round" fill="none" stroke-width="7"/>
				</g>
				<g id="ages-aerial" stroke="#193964" stroke-width="5">
					<path d="M0 0v-20"/>
					<circle cy="-27" r="11" fill="currentColor"/>
					<circle class="ages-night ages-bloom" cy="-27" r="10" fill="#fbbf24" stroke="none"/>
				</g>
				<path id="ages-leds" d="M-12-6V4M0-6V4M12-6V4" stroke="currentColor" stroke-width="6" stroke-linecap="round"/>
				<g id="ages-chassis" stroke="#193964" stroke-width="5">
					<rect x="-54" y="-43" width="108" height="84" rx="29" fill="currentColor"/>
					<path d="M-48 9Q-40 34 4 33T49 8Q49 39 25 39h-48Q-48 39-48 9" fill="#112556" opacity=".25" stroke="none"/>
					<rect x="-30" y="-20" width="60" height="39" rx="11" fill="#163760"/>
					<use href="#ages-leds" color="#6fe6ff"/>
					<use class="ages-night ages-panel-glow" href="#ages-leds" color="#bcffff"/>
				</g>
				<g id="ages-hand" stroke="#193964" stroke-width="5" stroke-linejoin="round">
					<rect x="-12" y="-6" width="24" height="51" rx="10" fill="url(#ages-shell)"/>
					<path fill="currentColor" d="M-10 0a23 23 0 0 1 0-42v20q10 7 20 0v-20A23 23 0 0 1 10 0Z"/>
				</g>
			</defs>
			<g class="ages-robots">
				<g class="ages-rover">
					<svg y="48%" width="20%" height="45%" viewBox="0 0 300 320" preserveAspectRatio="xMidYMax meet" color="#ffac29">
						<ellipse cx="150" cy="292" rx="110" ry="15" fill="#1d437c" opacity=".28"/>
						<g transform="translate(143 213)">
							<rect x="-71" y="26" width="142" height="54" rx="27" fill="#122b4f"/>
							<g fill="#7897be" stroke="#345580" stroke-width="7">
								<circle cx="-42" cy="53" r="17"/><circle cy="53" r="17"/><circle cx="42" cy="53" r="17"/>
							</g>
							<use href="#ages-hand" transform="translate(-75 23) rotate(204)"/>
							<use href="#ages-hand" transform="translate(91 -42) rotate(35)"/>
							<use href="#ages-chassis"/>
							<g transform="translate(0 -91) rotate(-7)">
								<use href="#ages-aerial" y="-54"/>
								<use href="#ages-face"/>
								<use href="#ages-smile" color="#78edff"/>
								<use href="#ages-smile" class="ages-night ages-robot-lights"/>
							</g>
							<path d="M110-112l11-13m-3 30 18-3" stroke="#fff6bd" stroke-width="7" stroke-linecap="round"/>
						</g>
					</svg>
				</g>
				<g class="ages-flyer">
					<svg x="80%" y="48%" width="20%" height="45%" viewBox="0 0 300 320" preserveAspectRatio="xMidYMax meet" color="#a895ff">
						<ellipse cx="153" cy="292" rx="88" ry="12" fill="#1d437c" opacity=".24"/>
						<g class="ages-hover-bot" transform="translate(150 196) rotate(7)">
							<path d="M-25 41Q-26 67 0 88 28 64 25 41Z" fill="#48d4ff"/>
							<path d="M-14 41Q-14 60 0 70 14 60 14 41Z" fill="#e6ffff"/>
							<rect x="-31" y="26" width="62" height="23" rx="9" fill="#6581b9" stroke="#193964" stroke-width="5"/>
							<use href="#ages-hand" transform="translate(-88 -32) rotate(-44)"/>
							<use href="#ages-hand" transform="translate(79 17) rotate(127)"/>
							<use href="#ages-chassis"/>
							<g transform="translate(0 -85)">
								<use href="#ages-aerial" transform="translate(-43 -42) rotate(-22)"/>
								<use href="#ages-aerial" transform="translate(43 -42) rotate(22)"/>
								<use href="#ages-face"/>
								<use href="#ages-laugh" color="#78edff"/>
								<use href="#ages-laugh" class="ages-night ages-robot-lights"/>
								<path d="M-53-42Q-48-69 0-69T53-42Z" fill="currentColor" stroke="#193964" stroke-width="5"/>
							</g>
						</g>
					</svg>
				</g>
				<g class="ages-drone">
					<svg x="73%" y="10%" width="10%" height="17%" viewBox="0 0 230 200" color="#40e1bd">
						<g class="ages-hover-drone" transform="translate(115 111) rotate(9)">
							<path d="M0-48v-30" stroke="#295475" stroke-width="8"/>
							<path class="ages-propeller" fill="currentColor" stroke="#193964" stroke-width="4" d="M0-78C-91-116-95-52 0-78 95-52 91-116 0-78Z"/>
							<use href="#ages-face"/>
							<use href="#ages-wink" color="#78edff"/>
							<use href="#ages-wink" class="ages-night ages-robot-lights"/>
							<path d="M-36 66v11M0 66v17m36-17v11" stroke="white" stroke-width="6" stroke-linecap="round"/>
						</g>
					</svg>
				</g>
			</g>
		</svg>
		<?php
	}

	/** Keep the selected scene outside the payment and pass panels that change live. */
	private static function render_group_city( string $group_code ): void {
		if ( ! in_array( $group_code, array( 'A', 'B' ), true ) ) {
			return;
		}

		wp_enqueue_script( 'ages-scene' );
		?>
		<div class="ages-checkout-city no-print" data-scene="<?php echo 'B' === $group_code ? 'evening' : 'morning'; ?>" aria-hidden="true">
			<?php self::render_city(); ?>
		</div>
		<?php
	}

	/**
	 * Block themes can render the shortcode before wp_enqueue_scripts.
	 */
	private static function register_scene_script(): void {
		if ( ! wp_script_is( 'ages-scene', 'registered' ) ) {
			wp_register_script(
				'ages-scene',
				AGES_INSCRIPCIONES_PLUGIN_URL . 'assets/js/ages-scene.js',
				array(),
				AGES_SCENE_VERSION,
				true
			);
		}
	}

	/**
	 * Render the [ages_taller] landing page with live seat availability and direct enrollment buttons.
	 *
	 * @return string HTML markup.
	 */
	public static function render_workshop_landing(): string {
		self::register_scene_script();
		wp_enqueue_script( 'ages-scene' );
		wp_enqueue_style( 'ages-inscripciones' );

		$defs       = AGES_Seeder::get_group_definitions();
		$taller_url = get_permalink() ?: home_url( '/pequenos-inventores/' );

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
		<div class="ages-wrap ages-landing" data-scene="noon">
			<?php self::render_city(); ?>
			<header class="ages-hero">
				<h1 class="ages-title"><?php esc_html_e( 'Pequeños Inventores', 'ages-inscripciones' ); ?></h1>
				<p class="ages-subtitle"><?php esc_html_e( 'Taller de robótica y creatividad para niñas y niños de 6 a 12 años', 'ages-inscripciones' ); ?></p>
				<?php self::render_steps( 1 ); ?>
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
					?>
					<article class="ages-card ages-group-card" data-ages-group="<?php echo esc_attr( $code ); ?>"<?php if ( ! $available ) : ?> tabindex="0"<?php endif; ?>>
						<div class="ages-group-card-head">
							<span class="ages-shift-icon" aria-hidden="true">
								<svg><use href="<?php echo 'A' === $code ? '#ages-day' : '#ages-dusk'; ?>"/></svg>
							</span>
							<h2 class="ages-group-title">
								<?php
								/* translators: %s: Group code A or B. */
								printf( esc_html__( 'Grupo %s', 'ages-inscripciones' ), esc_html( $code ) );
								?>
								<small><?php echo 'A' === $code ? esc_html__( 'Turno matutino', 'ages-inscripciones' ) : esc_html__( 'Turno vespertino', 'ages-inscripciones' ); ?></small>
							</h2>
							<span class="ages-badge <?php echo $available > 0 ? 'ages-badge--available' : 'ages-badge--full'; ?>">
								<?php
								if ( $available > 0 ) {
									/* translators: %d: available seats. */
									printf( esc_html( _n( '%d lugar libre', '%d lugares libres', $available, 'ages-inscripciones' ) ), absint( $available ) );
								} else {
									esc_html_e( 'Cupo lleno', 'ages-inscripciones' );
								}
								?>
							</span>
						</div>

						<div class="ages-specs">
							<p>
								<svg aria-hidden="true"><use href="#ages-clock"/></svg>
								<?php echo esc_html( $schedule ); ?>
							</p>
							<p>
								<svg aria-hidden="true"><use href="#ages-kit"/></svg>
								<?php echo esc_html( $kit_name ); ?>
							</p>
							<p>
								<svg aria-hidden="true"><use href="#ages-gear"/></svg>
								<?php echo 'A' === $code ? esc_html__( 'Electrónica y construcción de prototipos', 'ages-inscripciones' ) : esc_html__( 'Sensores y retos de robótica en equipo', 'ages-inscripciones' ); ?>
							</p>
						</div>

						<div class="ages-progress-wrap" role="meter" aria-valuemin="0" aria-valuemax="<?php echo absint( $capacity ); ?>" aria-valuenow="<?php echo absint( $occupied ); ?>" aria-label="<?php esc_attr_e( 'Ocupación del grupo', 'ages-inscripciones' ); ?>">
							<div class="ages-progress-track">
								<div class="ages-progress-fill" style="width: <?php echo esc_attr( (string) $pct ); ?>%;"></div>
							</div>
						</div>

						<div class="ages-price-box">
							<strong class="ages-price-demo">$<?php echo esc_html( AGES_DEMO_PRICE ); ?> MXN</strong>
							<span class="ages-price-tag"><?php esc_html_e( 'Pago seguro con CoDi', 'ages-inscripciones' ); ?></span>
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
									<svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 12h16m-7-7 7 7-7 7"/></svg>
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
				<p><?php esc_html_e( 'Reserva por 10 minutos y paga con CoDi por QR o notificación. Recibirás tu folio y pase imprimible.', 'ages-inscripciones' ); ?></p>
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
			wc_add_notice( __( 'Solo puedes inscribir 1 lugar por pedido.', 'ages-inscripciones' ), 'error' );
			return false;
		}

		// Replace any previous workshop group cleanly when switching via WooCommerce URL.
		if ( self::cart_has_workshop_product() ) {
			WC()->cart->empty_cart();
		}

		return true;
	}

	private static function render_steps( int $step ): void {
		$labels = array( 1 => 'Grupo', 'Inscripción', 'Pago', 'Pase' );
		?>
		<ol class="ages-steps no-print" aria-label="Progreso de inscripción">
			<?php foreach ( $labels as $number => $label ) : ?>
				<li <?php echo $number === $step ? 'aria-current="step"' : ''; ?>>
					<span aria-hidden="true"><?php echo absint( $number ); ?></span>
					<?php echo esc_html( $label ); ?>
				</li>
			<?php endforeach; ?>
		</ol>
		<?php
	}

	/**
	 * Show the selected group and the single demo notice before the form.
	 *
	 * @return void
	 */
	public static function render_checkout_demo_notice() {
		if ( ! self::cart_has_workshop_product() ) {
			return;
		}
		$group_info = self::get_cart_group_info();
		self::render_group_city( $group_info['group_code'] );
		?>
		<div class="ages-checkout-banner" role="note">
			<?php self::render_steps( 2 ); ?>
			<a class="ages-change-group" href="<?php echo esc_url( get_permalink( absint( get_option( 'ages_taller_page_id' ) ) ) ?: home_url( '/' ) ); ?>">Cambiar grupo</a>
			<?php if ( '' !== $group_info['group_code'] ) : ?>
				<strong>
					<?php
					/* translators: 1: group code, 2: schedule. */
					printf( esc_html__( 'Grupo %1$s · %2$s', 'ages-inscripciones' ), esc_html( $group_info['group_code'] ), esc_html( $group_info['schedule'] ) );
					?>
				</strong>
			<?php endif; ?>
			<p><?php esc_html_e( 'Entorno de demostración. Utiliza datos ficticios. El pago de $0.01 MXN mediante CoDi es real.', 'ages-inscripciones' ); ?></p>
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
			$fields['billing']['billing_email']['label']       = __( 'Correo electrónico', 'ages-inscripciones' );
			$fields['billing']['billing_email']['placeholder'] = 'familia@ejemplo.mx';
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
	 * Keep the privacy link without repeating the notice above the form.
	 *
	 * @param string $text Existing WooCommerce privacy text.
	 * @return string
	 */
	public static function filter_privacy_policy_text( string $text, string $type = 'checkout' ): string {
		if ( 'checkout' === $type && self::cart_has_workshop_product() ) {
			return get_the_privacy_policy_link();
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
			return __( 'Pagar $0.01 MXN con CoDi', 'ages-inscripciones' );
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
			<h3><?php esc_html_e( 'Datos de inscripción', 'ages-inscripciones' ); ?></h3>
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
					'label'       => __( 'Nombre del participante', 'ages-inscripciones' ),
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
					'label'             => __( 'Edad (6–12 años)', 'ages-inscripciones' ),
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
					'placeholder' => __( 'Ej. Ninguna', 'ages-inscripciones' ),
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
			wc_add_notice( __( 'Ingresa el nombre de padre/madre o tutor.', 'ages-inscripciones' ), 'error' );
		}

		if ( '' === trim( $child_name ) ) {
			wc_add_notice( __( 'Ingresa el nombre del pequeño inventor.', 'ages-inscripciones' ), 'error' );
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
		self::render_group_city( $group_info['group_code'] );
		?>
		<div class="ages-wrap ages-thankyou-section">
			<?php self::render_steps( $is_confirmed ? 4 : 3 ); ?>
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
