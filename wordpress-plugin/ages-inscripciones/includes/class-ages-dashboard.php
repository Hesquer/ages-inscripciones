<?php
/**
 * Live Operations Dashboard shortcode [ages_tablero] and REST endpoint GET /wp-json/ages/v1/dashboard.
 *
 * @package AGES_Inscripciones
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides authenticated live seat KPIs, kit counts, review alert banners, and enrollments feed.
 */
class AGES_Dashboard {

	/**
	 * REST API namespace.
	 */
	const REST_NAMESPACE = 'ages/v1';

	/**
	 * REST API route for live dashboard snapshot.
	 */
	const REST_ROUTE = '/dashboard';

	/**
	 * Auto-refresh interval in milliseconds (4 seconds).
	 */
	const POLL_INTERVAL_MS = 4000;

	/**
	 * Register shortcode, REST API routes, and script registration hooks.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_shortcode( 'ages_tablero', array( __CLASS__, 'render_dashboard_shortcode' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	/**
	 * Register dashboard JS/CSS assets.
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

		if ( ! wp_script_is( 'ages-dashboard', 'registered' ) ) {
			wp_register_script(
				'ages-dashboard',
				AGES_INSCRIPCIONES_PLUGIN_URL . 'assets/js/ages-dashboard.js',
				array(),
				AGES_INSCRIPCIONES_VERSION,
				true
			);
		}
	}

	/**
	 * Register authenticated REST route GET /wp-json/ages/v1/dashboard.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle_dashboard_request' ),
				'permission_callback' => array( __CLASS__, 'check_dashboard_permission' ),
			)
		);
	}

	/**
	 * Require authenticated user with view_ages_dashboard capability.
	 *
	 * @return bool
	 */
	public static function check_dashboard_permission(): bool {
		return is_user_logged_in() && current_user_can( AGES_DASHBOARD_CAP );
	}

	/**
	 * Map upstream CoDi review reason codes to clear Spanish operational descriptions.
	 *
	 * @param string $reason_code Upstream reason code from _codi_review_reason.
	 * @return string
	 */
	public static function translate_review_reason( string $reason_code ): string {
		$code = strtoupper( trim( $reason_code ) );
		$map  = array(
			'AMOUNT_MISMATCH'         => __( 'Monto recibido distinto al total del pedido ($0.01 MXN).', 'ages-inscripciones' ),
			'REFERENCE_MISMATCH'      => __( 'La referencia numérica CoDi recibida no coincide con la generada.', 'ages-inscripciones' ),
			'PAID_AFTER_EXPIRATION'   => __( 'Pago acreditado después de vencer la ventana CoDi (y su margen de tolerancia).', 'ages-inscripciones' ),
			'DUPLICATE_PAYMENT_ON_QR' => __( 'Se recibió un pago adicional sobre el mismo código QR ya confirmado.', 'ages-inscripciones' ),
			'PAID_ON_CANCELLED_ORDER' => __( 'Pago acreditado sobre una reserva que ya había expirado y sido cancelada.', 'ages-inscripciones' ),
		);

		if ( isset( $map[ $code ] ) ) {
			return $map[ $code ];
		}

		return __( 'Incidencia de pago CoDi detectada; requiere validación manual en WooCommerce.', 'ages-inscripciones' );
	}

	/**
	 * Return HPOS-safe dashboard snapshot with strict no-store cache headers.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_dashboard_request( WP_REST_Request $request ): WP_REST_Response {
		$payload = self::build_dashboard_snapshot();

		$response = new WP_REST_Response( $payload, 200 );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * Aggregate live KPIs, kits, review alerts, and enrollments using HPOS-safe wc_get_orders().
	 *
	 * @return array<string, mixed>
	 */
	public static function build_dashboard_snapshot(): array {
		$defs             = AGES_Seeder::get_group_definitions();
		$can_manage_order = current_user_can( 'edit_shop_orders' ) || current_user_can( 'manage_woocommerce' );
		$now              = time();

		$groups = array();
		foreach ( $defs as $code => $def ) {
			$pid     = function_exists( 'wc_get_product_id_by_sku' ) ? absint( wc_get_product_id_by_sku( (string) $def['sku'] ) ) : 0;
			$product = $pid > 0 ? wc_get_product( $pid ) : null;

			$groups[ $code ] = array(
				'code'       => $code,
				'name'       => (string) $def['name'],
				'shortLabel' => (string) $def['short_label'],
				'schedule'   => (string) $def['schedule'],
				'capacity'   => absint( $def['capacity'] ),
				'confirmed'  => 0,
				'pending'    => 0,
				'review'     => 0,
				'available'  => ( $product instanceof WC_Product ) ? AGES_Reservation::get_available_seats( $product ) : absint( $def['capacity'] ),
			);
		}

		// Confirmations must not fall out of the totals as new attempts arrive.
		$orders = array();
		if ( function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders(
				array(
					'limit'   => 200,
					'orderby' => 'date',
					'order'   => 'DESC',
					'status'  => array( 'pending', 'processing', 'completed', 'on-hold', 'cancelled', 'failed' ),
				)
			);
			if ( count( $orders ) === 200 ) {
				$older = wc_get_orders(
					array(
						'limit'   => -1,
						'status'  => array( 'processing', 'completed' ),
						'exclude' => array_map( static fn( $item ) => $item->get_id(), $orders ),
						'orderby' => 'date',
						'order'   => 'DESC',
					)
				);
				$orders = array_merge( $orders, $older );
			}
		}

		$payments = array( 'cents' => 0, 'qr' => 0, 'pn' => 0 );

		$enrollments  = array();
		$review_cases = array();
		$kits_a       = 0;
		$kits_b       = 0;

		if ( is_array( $orders ) ) {
			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order || ! AGES_Workshop::order_is_workshop( $order ) ) {
					continue;
				}

				$group_info = AGES_Workshop::resolve_order_group_info( $order );
				$group_code = in_array( $group_info['group_code'], array( 'A', 'B' ), true ) ? $group_info['group_code'] : 'A';

				$is_confirmed_order = $order->has_status( array( 'processing', 'completed' ) );
				$needs_review       = ( '1' === (string) $order->get_meta( '_codi_needs_review', true ) ) || $order->has_status( 'on-hold' );
				$review_reason_raw  = (string) $order->get_meta( '_codi_review_reason', true );
				$review_reason_code = '' !== $review_reason_raw ? strtoupper( $review_reason_raw ) : ( $needs_review ? 'REVIEW_REQUIRED' : '' );
				$review_reason_desc = $needs_review ? self::translate_review_reason( $review_reason_code ) : '';

				$mode       = strtolower( (string) $order->get_meta( '_codi_mode', true ) );
				$mode_label = 'qr' === $mode ? __( 'QR CoDi', 'ages-inscripciones' ) : ( 'pn' === $mode ? __( 'Push CoDi', 'ages-inscripciones' ) : '—' );
				$charge_id  = (string) $order->get_meta( '_codi_charge_id', true );
				$num_ref    = (string) $order->get_meta( '_codi_num_ref', true );
				$tx_id      = (string) $order->get_meta( '_codi_transaction_id', true );
				$expires_at = absint( $order->get_meta( '_codi_expires_at', true ) );
				$folio      = (string) $order->get_meta( '_ages_folio', true );
				$tutor_name = (string) $order->get_meta( '_ages_tutor_name', true );
				$child_name = (string) $order->get_meta( '_ages_child_name', true );
				$child_age  = (string) $order->get_meta( '_ages_child_age', true );

				if ( $is_confirmed_order ) {
					$groups[ $group_code ]['confirmed']++;
					if ( 'codi_pey' === $order->get_payment_method() && 'MXN' === $order->get_currency() ) {
						$net = (float) $order->get_total() - (float) $order->get_total_refunded();
						$payments['cents'] += max( 0, (int) round( $net * 100 ) );
						if ( in_array( $mode, array( 'qr', 'pn' ), true ) ) {
							$payments[ $mode ]++;
						}
					}
					if ( 'A' === $group_code ) {
						$kits_a++;
					} else {
						$kits_b++;
					}
				} elseif ( $order->has_status( 'pending' ) ) {
					$groups[ $group_code ]['pending']++;
				}

				if ( $needs_review ) {
					$groups[ $group_code ]['review']++;
				}

				$status_key   = 'expired';
				$status_label = __( 'Expirado', 'ages-inscripciones' );

				if ( $needs_review ) {
					$status_key   = 'review';
					$status_label = $is_confirmed_order
						? __( 'Confirmado · En revisión', 'ages-inscripciones' )
						: __( 'En revisión', 'ages-inscripciones' );
				} elseif ( $is_confirmed_order ) {
					$status_key   = 'confirmed';
					$status_label = __( 'Confirmado', 'ages-inscripciones' );
				} elseif ( $order->has_status( 'pending' ) ) {
					if ( $expires_at > 0 && $now > ( $expires_at + AGES_RESERVATION_GRACE_SECONDS ) ) {
						$status_key   = 'expired';
						$status_label = __( 'Expirado', 'ages-inscripciones' );
					} else {
						$status_key   = 'pending';
						$status_label = __( 'Pendiente', 'ages-inscripciones' );
					}
				}

				$date_created = $order->get_date_created();
				$created_ts   = $date_created instanceof WC_DateTime ? $date_created->getTimestamp() : $now;
				$time_label   = function_exists( 'wp_date' ) ? wp_date( 'd/m H:i:s', $created_ts ) : gmdate( 'd/m H:i:s', $created_ts );
				$admin_url    = $can_manage_order
					? esc_url_raw( html_entity_decode( (string) $order->get_edit_order_url(), ENT_QUOTES, 'UTF-8' ) )
					: '';

				$enrollments[] = array(
					'orderId'           => absint( $order->get_id() ),
					'orderNumber'       => (string) $order->get_order_number(),
					'folio'             => '' !== $folio ? $folio : '—',
					'groupCode'         => $group_code,
					'groupName'         => $group_info['short_label'] ?? ( 'Grupo ' . $group_code ),
					'tutorName'         => '' !== $tutor_name ? $tutor_name : (string) $order->get_billing_first_name(),
					'childName'         => $child_name,
					'childAge'          => $child_age,
					'mode'              => $mode,
					'modeLabel'         => $mode_label,
					'chargeId'          => $charge_id,
					'numRef'            => '' !== $num_ref ? $num_ref : '—',
					'statusKey'         => $status_key,
					'statusLabel'       => $status_label,
					'expiresAt'         => $expires_at,
					'kitStatus'         => $is_confirmed_order ? __( 'Por preparar', 'ages-inscripciones' ) : '—',
					'timeLabel'         => $time_label,
					'transactionId'     => '' !== $tx_id ? $tx_id : '—',
					'reviewReason'      => $review_reason_code,
					'reviewReasonLabel' => $review_reason_desc,
					'adminUrl'          => $admin_url,
				);

				if ( $needs_review ) {
					$review_cases[] = array(
						'orderId'       => absint( $order->get_id() ),
						'orderNumber'   => (string) $order->get_order_number(),
						'groupCode'     => $group_code,
						'groupName'     => $group_info['group_name'],
						'childName'     => $child_name,
						'tutorName'     => '' !== $tutor_name ? $tutor_name : (string) $order->get_billing_first_name(),
						'reasonCode'    => $review_reason_code,
						'reasonLabel'   => $review_reason_desc,
						'chargeId'      => $charge_id,
						'transactionId' => $tx_id,
						'numRef'        => $num_ref,
						'orderStatus'   => (string) $order->get_status(),
						'adminUrl'      => $admin_url,
					);
				}
			}
		}

		return array(
			'generatedAt'      => gmdate( 'c', $now ),
			'generatedAtLabel' => function_exists( 'wp_date' ) ? wp_date( 'H:i:s', $now ) : gmdate( 'H:i:s', $now ),
			'serverTime'       => $now,
			'workshopName'     => AGES_WORKSHOP_NAME,
			'groups'           => $groups,
			'payments'         => $payments,
			'kits'             => array(
				'total'   => $kits_a + $kits_b,
				'groupA'  => $kits_a,
				'groupB'  => $kits_b,
				'kitName' => AGES_KIT_NAME,
			),
			'reviewCases'      => $review_cases,
			'enrollments'      => $enrollments,
		);
	}

	/**
	 * Render [ages_tablero] shortcode: login gate for guests, live dashboard for authorized reviewers/admins.
	 *
	 * @return string HTML markup.
	 */
	public static function render_dashboard_shortcode(): string {
		self::register_assets();
		wp_enqueue_style( 'ages-inscripciones' );

		$redirect_url = get_permalink() ?: home_url( '/tablero-ages/' );
		$taller_id    = absint( get_option( 'ages_taller_page_id', 0 ) );
		$taller_url   = $taller_id > 0 ? get_permalink( $taller_id ) : home_url( '/pequenos-inventores/' );

		if ( ! is_user_logged_in() ) {
			wp_enqueue_script( 'ages-dashboard' );
			ob_start();
			?>
			<div class="ages-wrap ages-login-gate">
				<div class="ages-card ages-login-card">
					<span class="ages-eyebrow"><?php esc_html_e( 'Acceso al tablero', 'ages-inscripciones' ); ?></span>
					<h1><?php esc_html_e( 'Tablero de inscripciones', 'ages-inscripciones' ); ?></h1>
					<p class="ages-login-note">
						<?php esc_html_e( 'Inicia sesión para consultar las inscripciones, los cupos y los pagos.', 'ages-inscripciones' ); ?>
					</p>
					<?php
					echo wp_login_form(
						array(
							'echo'     => false,
							'redirect' => esc_url_raw( (string) $redirect_url ),
							'label_username' => __( 'Usuario o correo', 'ages-inscripciones' ),
							'label_password' => __( 'Contraseña', 'ages-inscripciones' ),
							'label_log_in'   => __( 'Entrar al Tablero AGES', 'ages-inscripciones' ),
						)
					);
					?>
					<p class="ages-staff-link">
						<a href="<?php echo esc_url( (string) $taller_url ); ?>">
							<?php esc_html_e( '← Volver al registro público de Pequeños Inventores', 'ages-inscripciones' ); ?>
						</a>
					</p>
				</div>
			</div>
			<?php
			return (string) ob_get_clean();
		}

		if ( ! current_user_can( AGES_DASHBOARD_CAP ) ) {
			$logout_url = wp_logout_url( (string) $redirect_url );
			ob_start();
			?>
			<div class="ages-wrap ages-login-gate">
				<div class="ages-card ages-login-card">
					<div class="ages-alert ages-alert--error">
						<?php esc_html_e( 'Tu cuenta no tiene acceso al tablero de inscripciones.', 'ages-inscripciones' ); ?>
					</div>
					<p>
						<a class="ages-btn ages-btn--secondary" href="<?php echo esc_url( $logout_url ); ?>">
							<?php esc_html_e( 'Cerrar sesión e ingresar con otra cuenta', 'ages-inscripciones' ); ?>
						</a>
					</p>
				</div>
			</div>
			<?php
			return (string) ob_get_clean();
		}

		self::register_assets();
		wp_enqueue_script( 'ages-dashboard' );
		$rest_url          = esc_url_raw( rest_url( self::REST_NAMESPACE . self::REST_ROUTE ) );
		$rest_nonce        = wp_create_nonce( 'wp_rest' );
		$can_manage_orders = current_user_can( 'edit_shop_orders' ) || current_user_can( 'manage_woocommerce' );
		wp_localize_script(
			'ages-dashboard',
			'agesDashboardConfig',
			array(
				'restUrl'         => $rest_url,
				'nonce'           => $rest_nonce,
				'pollIntervalMs'  => self::POLL_INTERVAL_MS,
				'canManageOrders' => $can_manage_orders,
			)
		);

		ob_start();
		?>
		<div
			id="ages-dashboard-root"
			class="ages-wrap ages-dashboard"
			data-rest-url="<?php echo esc_url( $rest_url ); ?>"
			data-nonce="<?php echo esc_attr( $rest_nonce ); ?>"
			data-poll-ms="<?php echo esc_attr( (string) self::POLL_INTERVAL_MS ); ?>"
			data-can-manage="<?php echo $can_manage_orders ? '1' : '0'; ?>"
		>
			<header class="ages-dashboard-header">
				<div>
					<span class="ages-eyebrow"><?php esc_html_e( 'Tablero de inscripciones', 'ages-inscripciones' ); ?></span>
					<h1 class="ages-title"><?php echo esc_html( AGES_WORKSHOP_NAME ); ?></h1>
				</div>
				<div class="ages-dashboard-controls">
					<span id="ages-live-indicator" class="ages-live-pill ages-live-pill--ok">
						<?php esc_html_e( 'En vivo · cada 4 s', 'ages-inscripciones' ); ?>
					</span>
					<span id="ages-last-updated" class="ages-last-updated">
						<?php esc_html_e( 'Sincronizando…', 'ages-inscripciones' ); ?>
					</span>
					<button type="button" id="ages-refresh-btn" class="ages-btn ages-btn--secondary">
						<?php esc_html_e( 'Actualizar ahora', 'ages-inscripciones' ); ?>
					</button>
					<a class="ages-btn ages-btn--ghost" href="<?php echo esc_url( (string) $taller_url ); ?>">
						<?php esc_html_e( 'Ver taller', 'ages-inscripciones' ); ?>
					</a>
				</div>
			</header>

			<dl class="ages-summary" aria-label="Resumen del taller">
				<div><dt>Recaudado con CoDi</dt><dd id="ages-revenue">—</dd></div>
				<div><dt>Confirmados</dt><dd id="ages-confirmed">—</dd></div>
				<div><dt>Ocupación confirmada</dt><dd id="ages-occupancy">—</dd></div>
				<div><dt>Pagos CoDi</dt><dd id="ages-modes">—</dd></div>
			</dl>

			<section id="ages-review-banner" class="ages-review-banner" hidden style="display:none;" aria-live="polite"></section>

			<section class="ages-kpi-grid" aria-label="<?php esc_attr_e( 'Indicadores clave del taller', 'ages-inscripciones' ); ?>">
				<article id="ages-kpi-group-a" class="ages-card ages-kpi-card">
					<div class="ages-kpi-head">
						<h2><?php esc_html_e( 'Grupo A · Mañana', 'ages-inscripciones' ); ?></h2>
						<span class="ages-kpi-fraction" id="ages-kpi-a-fraction">0 / 10</span>
					</div>
					<div class="ages-progress-track">
						<div class="ages-progress-fill" id="ages-kpi-a-bar" style="width: 0%;"></div>
					</div>
					<p class="ages-kpi-sub" id="ages-kpi-a-meta"><?php esc_html_e( 'Cargando cupo…', 'ages-inscripciones' ); ?></p>
				</article>

				<article id="ages-kpi-group-b" class="ages-card ages-kpi-card">
					<div class="ages-kpi-head">
						<h2><?php esc_html_e( 'Grupo B · Tarde', 'ages-inscripciones' ); ?></h2>
						<span class="ages-kpi-fraction" id="ages-kpi-b-fraction">0 / 10</span>
					</div>
					<div class="ages-progress-track">
						<div class="ages-progress-fill" id="ages-kpi-b-bar" style="width: 0%;"></div>
					</div>
					<p class="ages-kpi-sub" id="ages-kpi-b-meta"><?php esc_html_e( 'Cargando cupo…', 'ages-inscripciones' ); ?></p>
				</article>

				<article id="ages-kpi-kits" class="ages-card ages-kpi-card">
					<div class="ages-kpi-head">
						<h2><?php esc_html_e( 'Kits por preparar', 'ages-inscripciones' ); ?></h2>
						<span class="ages-kpi-big" id="ages-kpi-kits-total">0</span>
					</div>
					<p class="ages-kpi-sub" id="ages-kpi-kits-breakdown"><?php esc_html_e( '1 kit por cada inscripción confirmada', 'ages-inscripciones' ); ?></p>
				</article>

				<article id="ages-kpi-reviews" class="ages-card ages-kpi-card">
					<div class="ages-kpi-head">
						<h2><?php esc_html_e( 'Casos en revisión', 'ages-inscripciones' ); ?></h2>
						<span class="ages-kpi-big" id="ages-kpi-reviews-total">0</span>
					</div>
					<p class="ages-kpi-sub" id="ages-kpi-reviews-note"><?php esc_html_e( 'Sin incidencias CoDi pendientes', 'ages-inscripciones' ); ?></p>
				</article>
			</section>

			<section class="ages-card ages-table-card">
				<div class="ages-table-head">
					<h2><?php esc_html_e( 'Inscripciones y reservas', 'ages-inscripciones' ); ?></h2>
					<span id="ages-enrollments-count" aria-live="polite" class="ages-muted">0 registros</span>
				</div>
				<div class="ages-filters" role="search" aria-label="Buscar inscripciones">
					<input type="search" id="ages-search" placeholder="Buscar por nombre o folio" aria-label="Buscar por participante, tutor o folio">
					<select id="ages-group-filter" aria-label="Grupo">
						<option value="">Todos los grupos</option>
						<option value="A">Grupo A</option>
						<option value="B">Grupo B</option>
					</select>
					<select id="ages-status-filter" aria-label="Estado">
						<option value="">Todos los estados</option>
						<option value="confirmed">Confirmado</option>
						<option value="pending">Pendiente</option>
						<option value="review">En revisión</option>
						<option value="expired">Expirado</option>
					</select>
					<button type="button" id="ages-clear" class="ages-btn ages-btn--ghost">Limpiar</button>
				</div>
				<div class="ages-table-scroll">
					<table class="ages-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Folio', 'ages-inscripciones' ); ?></th>
								<th><?php esc_html_e( 'Grupo', 'ages-inscripciones' ); ?></th>
								<th><?php esc_html_e( 'Participante', 'ages-inscripciones' ); ?></th>
								<th><?php esc_html_e( 'Modalidad', 'ages-inscripciones' ); ?></th>
								<th><?php esc_html_e( 'Estado', 'ages-inscripciones' ); ?></th>
								<th><?php esc_html_e( 'Kit', 'ages-inscripciones' ); ?></th>
								<th><?php esc_html_e( 'Hora', 'ages-inscripciones' ); ?></th>
								<th><?php esc_html_e( 'Detalles', 'ages-inscripciones' ); ?></th>
								<th id="ages-th-actions"><?php esc_html_e( 'Acciones', 'ages-inscripciones' ); ?></th>
							</tr>
						</thead>
						<tbody id="ages-enrollments-tbody">
							<tr>
								<td colspan="9" class="ages-table-empty"><?php esc_html_e( 'Cargando inscripciones en vivo…', 'ages-inscripciones' ); ?></td>
							</tr>
						</tbody>
					</table>
				</div>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
