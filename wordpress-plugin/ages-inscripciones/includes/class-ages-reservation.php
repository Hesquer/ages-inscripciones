<?php
/**
 * Synchronized temporary seat reservation and WP-Cron expiration release.
 *
 * @package AGES_Inscripciones
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates WooCommerce stock holds with AWS CoDi expiration + 90s grace window.
 */
class AGES_Reservation {

	/**
	 * Custom WP-Cron schedule identifier (120 seconds).
	 */
	const CRON_INTERVAL = 'ages_every_two_minutes';

	/**
	 * Custom WP-Cron hook name.
	 */
	const CRON_HOOK = 'ages_release_expired_reservations';

	/**
	 * Register cron schedules, hooks, and availability helpers.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_cron_schedule' ) );
		add_action( 'init', array( __CLASS__, 'maybe_ensure_cron_scheduled' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'release_expired_reservations' ) );
	}

	/**
	 * Schedule the expiration cron on plugin activation.
	 *
	 * @return void
	 */
	public static function activate() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_cron_schedule' ) );
		self::schedule_cron();
	}

	/**
	 * Clear the expiration cron on plugin deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Register the 2-minute custom cron interval.
	 *
	 * @param array $schedules Existing WP-Cron intervals.
	 * @return array
	 */
	public static function register_cron_schedule( array $schedules ): array {
		if ( ! isset( $schedules[ self::CRON_INTERVAL ] ) ) {
			$schedules[ self::CRON_INTERVAL ] = array(
				'interval' => 120,
				'display'  => __( 'Cada 2 minutos (AGES Reservas)', 'ages-inscripciones' ),
			);
		}
		return $schedules;
	}

	/**
	 * Ensure the reservation release cron event is scheduled.
	 *
	 * @return void
	 */
	public static function schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 120, self::CRON_INTERVAL, self::CRON_HOOK );
		}
	}

	/**
	 * Self-heal cron schedule if unscheduled or missing after manual plugin install.
	 *
	 * @return void
	 */
	public static function maybe_ensure_cron_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			self::schedule_cron();
		}
	}

	/**
	 * Release pending WooCommerce orders whose CoDi expiration + 90s grace window has elapsed.
	 *
	 * Strictly keeps pending reservations alive through AWS's 60s grace window (+30s safety buffer),
	 * uses HPOS-safe wc_get_orders(), cancels expired orders, adds an audit note, and restores stock.
	 *
	 * @return int Number of expired orders cancelled.
	 */
	public static function release_expired_reservations(): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}

		$orders = wc_get_orders(
			array(
				'status'     => array( 'pending' ),
				'limit'      => 100,
				'orderby'    => 'date',
				'order'      => 'ASC',
				'meta_query' => array(
					array(
						'key'     => '_codi_expires_at',
						'compare' => 'EXISTS',
					),
				),
			)
		);

		if ( empty( $orders ) || ! is_array( $orders ) ) {
			return 0;
		}

		$now       = time();
		$cancelled = 0;

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order || ! $order->has_status( 'pending' ) ) {
				continue;
			}

			// Do not auto-cancel if the order was already flagged for manual review.
			if ( '1' === (string) $order->get_meta( '_codi_needs_review', true ) ) {
				continue;
			}

			$expires_at = (int) $order->get_meta( '_codi_expires_at', true );
			if ( $expires_at <= 0 ) {
				continue;
			}

			if ( $now > ( $expires_at + AGES_RESERVATION_GRACE_SECONDS ) ) {
				$order->update_status(
					'cancelled',
					__( 'Reserva temporal expirada — cupo liberado automáticamente.', 'ages-inscripciones' )
				);

				if ( function_exists( 'wc_release_stock_for_order' ) ) {
					wc_release_stock_for_order( $order );
				}
				if ( function_exists( 'wc_maybe_increase_stock_levels' ) ) {
					wc_maybe_increase_stock_levels( $order );
				}

				$cancelled++;
			}
		}

		return $cancelled;
	}

	/**
	 * Compute live available seats for a workshop group product, accounting for WooCommerce held stock.
	 *
	 * @param WC_Product $product WooCommerce product.
	 * @return int Available seats clamped between 0 and AGES_GROUP_CAPACITY.
	 */
	public static function get_available_seats( WC_Product $product ): int {
		if ( ! $product->managing_stock() ) {
			return $product->is_in_stock() ? AGES_GROUP_CAPACITY : 0;
		}

		$stock_qty = (int) $product->get_stock_quantity();
		$held_qty  = function_exists( 'wc_get_held_stock_quantity' ) ? (int) wc_get_held_stock_quantity( $product ) : 0;
		$available = max( 0, $stock_qty - $held_qty );

		return min( AGES_GROUP_CAPACITY, $available );
	}
}
