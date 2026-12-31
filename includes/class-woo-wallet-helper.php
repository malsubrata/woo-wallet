<?php
/**
 * Helper class file.
 *
 * @package StandaleneTech
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Provides static methods as helpers.
 */
class WOO_Wallet_Helper {
	/**
	 * Order line-item meta on a top-up line created from 1.7.2 on. Such a line
	 * credits the amount the customer typed (pre-discount, tax-inclusive); a
	 * line without it predates 1.7.2 and keeps its original credit rule.
	 */
	const TOPUP_GROSS_META = '_woo_wallet_topup_gross';

	/**
	 * Net (pre-tax) price for a top-up whose typed amount is tax-inclusive, so
	 * the customer pays exactly the typed amount once tax is added back.
	 *
	 * @param float      $gross   Typed, tax-inclusive amount.
	 * @param WC_Product $product Top-up product.
	 * @param array      $rates   Tax rates that will apply (WC_Tax::get_rates() shape).
	 * @return float
	 */
	public static function get_topup_net_price( float $gross, WC_Product $product, array $rates ): float {
		if ( ! wc_tax_enabled() || ! $product->is_taxable() || empty( $rates ) ) {
			return $gross;
		}
		return $gross - array_sum( WC_Tax::calc_tax( $gross, $rates, true ) );
	}

	/**
	 * Wallet value a top-up order credits, before any gateway charge.
	 *
	 * From 1.7.2 a top-up line credits its pre-discount, tax-inclusive amount —
	 * the figure the customer typed — but from 1.7.4 never more than was paid
	 * for that line: its post-discount total + tax, minus its share of any
	 * negative fees. Positive fees never raise the credit. A store that turned on
	 * `allow_coupons_on_topup` keeps the documented promise: a coupon discount on
	 * the line still credits the typed amount (negative fees are still capped).
	 * Older lines (no TOPUP_GROSS_META) keep the pre-1.7.2 rule — post-discount,
	 * pre-tax — so orders still pending at upgrade credit exactly what they would have.
	 *
	 * @param WC_Order $order      Top-up order.
	 * @param int      $product_id Top-up product id.
	 * @return float
	 */
	public static function get_topup_credit_amount( WC_Order $order, int $product_id ): float {
		$coupon_is_credit = $order->get_coupon_codes() && 'on' === woo_wallet()->settings_api->get_option( 'allow_coupons_on_topup', '_wallet_settings_general', 'off' );

		$negative_fees = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$negative_fees += min( 0.0, (float) $fee->get_total() + (float) $fee->get_total_tax() );
		}
		$all_lines = 0.0;
		foreach ( $order->get_items() as $item ) {
			$all_lines += (float) $item->get_total() + (float) $item->get_total_tax();
		}

		$amount = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( $product_id !== $item->get_product_id() ) {
				continue;
			}
			if ( ! $item->get_meta( self::TOPUP_GROSS_META ) ) {
				$amount += (float) $item->get_total();
				continue;
			}
			$typed     = (float) $item->get_subtotal() + (float) $item->get_subtotal_tax();
			$line_paid = (float) $item->get_total() + (float) $item->get_total_tax();
			$paid      = $coupon_is_credit ? $typed : $line_paid;
			if ( $negative_fees < 0 && $all_lines > 0 ) {
				// Negative fees are shared across lines by what each line costs.
				$paid += round( $negative_fees * $line_paid / $all_lines, 6 ); // Order currency: not the session's/ledger's decimals (1.7.5).
			}
			$amount += max( 0.0, min( $typed, $paid ) );
		}
		return $amount;
	}

	/**
	 * Decimals ledger amounts (always base in single_base) are rounded to: the store's
	 * own WooCommerce setting.
	 *
	 * Read straight from the options table on purpose. Currency switchers rewrite the
	 * store's decimals to the SHOPPER's currency for display — WOOCS through
	 * `pre_option_woocommerce_price_num_decimals`, YayCurrency and others through
	 * `wc_get_price_decimals` — so the filtered value rounded base rows to the
	 * shopper's precision (JPY browsing: USD rows to whole dollars).
	 * Never use this for display or for amounts in the order/active currency.
	 *
	 * @since 1.7.5
	 * @return int
	 */
	public static function get_ledger_decimals(): int {
		global $wpdb;
		// ponytail: one uncached query per ledger write; writes are rare. Cache per request if profiling says so.
		// get_row, not get_var: get_var() returns null for '' too, hiding "row exists but empty".
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'woocommerce_price_num_decimals' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// Same reading as WooCommerce: absint( get_option( 'woocommerce_price_num_decimals', 2 ) ).
		$decimals = null === $row ? 2 : absint( $row->option_value );
		/**
		 * Filter the precision ledger amounts are rounded to.
		 *
		 * For stores that run a finer-grained wallet (points, crypto) and used to raise
		 * it through `wc_get_price_decimals`, which the ledger no longer reads because
		 * currency switchers rewrite it per shopper. Must not depend on the shopper's
		 * session. The amount column holds up to 8 decimals.
		 *
		 * @since 1.7.5
		 * @param int $decimals Store decimals.
		 */
		return min( 8, absint( apply_filters( 'woo_wallet_ledger_decimals', $decimals ) ) );
	}

	/**
	 * Store base currency symbol (optionally with the ISO code) for admin amount fields.
	 *
	 * Reads the symbol table directly instead of get_woocommerce_currency_symbol(),
	 * whose filter multi-currency switchers hijack to return the active currency.
	 *
	 * @param bool $with_code Append the ISO code, e.g. "₹ INR".
	 * @return string Plain text (no HTML entities).
	 */
	public static function get_base_currency_symbol( bool $with_code = false ): string {
		if ( class_exists( 'Woo_Wallet_Currency_Manager' ) ) {
			$code = Woo_Wallet_Currency_Manager::instance()->get_base_currency();
		} else {
			$code = strtoupper( (string) get_option( 'woocommerce_currency' ) );
		}
		$code    = '' !== $code ? $code : 'USD';
		$symbols = get_woocommerce_currency_symbols();
		$symbol  = html_entity_decode( $symbols[ $code ] ?? $code, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return ( $with_code && $symbol !== $code ) ? $symbol . ' ' . $code : $symbol;
	}

	/**
	 * Name shown for the other party on a wallet transfer row: first + last
	 * name, else a display name that is not the username, else a masked email
	 * (j***@example.com). Never the username or the full email.
	 *
	 * @param WP_User $user User.
	 * @return string
	 */
	public static function get_transfer_party_name( WP_User $user ): string {
		// Names can hold markup when written straight to user meta; keep plain text only.
		$name    = trim( wp_strip_all_tags( $user->first_name . ' ' . $user->last_name ) );
		$display = trim( wp_strip_all_tags( $user->display_name ) );
		if ( '' === $name && '' !== $display && $display !== $user->user_login && $display !== $user->user_email ) {
			$name = $display;
		}
		if ( '' === $name ) {
			$parts = explode( '@', (string) $user->user_email, 2 );
			$name  = substr( $parts[0], 0, 1 ) . '***' . ( isset( $parts[1] ) ? '@' . $parts[1] : '' );
		}
		return $name;
	}

	/**
	 * Format an amount for an order note in the ORDER's currency — not the
	 * currency of whoever triggers the note (admin cookie, cron, webhook).
	 *
	 * @param float    $amount   Amount in the order currency, or in $currency.
	 * @param WC_Order $order    Order.
	 * @param string   $currency Currency of $amount when it is not the order's (1.7.7), '' = order currency.
	 * @return string
	 */
	public static function order_note_price( $amount, $order, string $currency = '' ): string {
		return wc_price( $amount, woo_wallet_wc_price_args( $order->get_customer_id(), array( 'currency' => $currency ? $currency : $order->get_currency() ) ) );
	}

	/**
	 * Tell listeners about a ledger row that is saved. Never throws.
	 *
	 * The money has moved: an exception here made the caller lose the transaction id, and the
	 * next attempt moved it again (1.7.7). Listeners after the one that threw do not run, as before.
	 *
	 * @since 1.7.7
	 * @param int    $transaction_id Transaction id.
	 * @param int    $user_id        Wallet owner.
	 * @param float  $amount         Stored amount.
	 * @param string $type           credit|debit.
	 * @return void
	 */
	public static function announce_transaction( $transaction_id, $user_id, $amount, $type ): void {
		try {
			do_action( 'woo_wallet_transaction_recorded', $transaction_id, $user_id, $amount, $type );
		} catch ( Throwable $e ) {
			wc_get_logger()->error( sprintf( 'Transaction #%d is saved, but a woo_wallet_transaction_recorded listener failed: %s in %s:%d', $transaction_id, $e->getMessage(), $e->getFile(), $e->getLine() ), array( 'source' => 'woo-wallet' ) );
		}
	}

	/**
	 * Save what an order records about wallet money: the id of a debit or credit just made, or
	 * the claim made before one. Never throws.
	 *
	 * WC_Order::save() stores nothing when another plugin's before-save hook throws (it swallows
	 * an Exception, an Error escapes), and the next attempt moved the money again (1.7.7). So the
	 * meta is stored first, without that hook, and the props directly if save() did not get to them.
	 *
	 * Afterwards $order has the meta that is really stored. A caller that makes a claim reads it
	 * back, and moves no money without it.
	 *
	 * Not for an order with a status change pending: the direct update would skip its hooks.
	 *
	 * @since 1.7.7
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function save_order_money_state( $order ): void {
		self::bind_wallet_records( $order );
		$steps = array(
			function () use ( $order ) {
				$order->save_meta_data();
			},
			function () use ( $order ) {
				$order->save();
			},
			function () use ( $order ) {
				if ( $order->get_changes() ) {
					$order->get_data_store()->update( $order );
				}
			},
			// Last: an interrupted delete leaves the deleted row in memory, and a later value for
			// that key would update a row that is gone.
			function () use ( $order ) {
				$order->read_meta_data( true );
			},
		);
		foreach ( $steps as $step ) {
			try {
				$step();
			} catch ( Throwable $e ) {
				wc_get_logger()->error( sprintf( 'Order #%d: another plugin failed while the wallet data was saved: %s in %s:%d', $order->get_id(), $e->getMessage(), $e->getFile(), $e->getLine() ), array( 'source' => 'woo-wallet' ) );
			}
		}
	}

	/**
	 * Save the claim an order makes before wallet money moves: all of it or nothing. Never throws.
	 *
	 * @since 1.7.7
	 * @param WC_Order $order Order with the claim set, not saved yet.
	 * @return bool False: the claim was undone and staff told. The caller must move no money.
	 */
	public static function save_order_claim( $order ): bool {
		self::bind_wallet_records( $order );
		$before = self::get_order_for_update( $order->get_id() );
		$wanted = self::get_claim_meta( $order );
		self::save_order_money_state( $order );
		$stored = self::get_claim_meta( $order );
		if ( $wanted === $stored ) {
			return true;
		}
		try {
			// Only what changed: some keys have several rows, and update_meta_data() keeps one.
			$old = $before ? self::get_claim_meta( $before ) : $stored;
			foreach ( array_keys( $old + $stored ) as $key ) {
				if ( ! isset( $old[ $key ] ) ) {
					$order->delete_meta_data( $key );
				} elseif ( ! isset( $stored[ $key ] ) || $old[ $key ] !== $stored[ $key ] ) {
					$order->update_meta_data( $key, $before->get_meta( $key ) );
				}
			}
			self::save_order_money_state( $order );
			self::add_wallet_order_note( $order, __( 'The wallet was not changed, because this could not be recorded on the order. Check the WooCommerce log, then adjust the wallet by hand if needed.', 'woo-wallet' ) );
		} catch ( Throwable $e ) {
			wc_get_logger()->error( sprintf( 'Order #%d: refused wallet claim not undone or noted: %s', $order->get_id(), $e->getMessage() ), array( 'source' => 'woo-wallet' ) );
		}
		return false;
	}

	/**
	 * Add an order note about wallet money. Never throws: another plugin's note hook must not
	 * skip what follows, such as taking cashback back after a cancel.
	 *
	 * @since 1.7.7
	 * @param WC_Order $order Order.
	 * @param string   $note  Note.
	 * @return void
	 */
	public static function add_wallet_order_note( $order, $note ): void {
		try {
			$order->add_order_note( $note );
		} catch ( Throwable $e ) {
			wc_get_logger()->error( sprintf( 'Order #%d: wallet note not added (%s): %s', $order->get_id(), $e->getMessage(), $note ), array( 'source' => 'woo-wallet' ) );
		}
	}

	/**
	 * Lock an order's partial payment before its money goes back.
	 *
	 * The debit lock too: checkout stores the debit id and its base amount one after the other
	 * under it. Always debit, then refund, as checkout takes them.
	 *
	 * @since 1.7.7
	 * @param int $order_id Order id.
	 * @return bool False when busy; no lock is held then.
	 */
	public static function lock_partial_payment( $order_id ): bool {
		global $wpdb;
		$timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order_id );
		$held    = array();
		foreach ( array( 'woo_wallet_debit_partial_', 'woo_wallet_refund_partial_' ) as $prefix ) {
			$name = $prefix . absint( $order_id );
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				foreach ( $held as $lock ) {
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				}
				return false;
			}
			$held[] = $name;
		}
		return true;
	}

	/**
	 * Release the locks of lock_partial_payment().
	 *
	 * @since 1.7.7
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function unlock_partial_payment( $order_id ): void {
		global $wpdb;
		foreach ( array( 'woo_wallet_refund_partial_', 'woo_wallet_debit_partial_' ) as $prefix ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $prefix . absint( $order_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * The order meta that claims write, as text, so that set and stored values compare. Not all
	 * wallet meta: `_woo_wallet_started_share` and the `_noted` flags are written without the lock.
	 *
	 * @since 1.7.7
	 * @param WC_Order $order Order.
	 * @return array<string, string[]> Values by key.
	 */
	private static function get_claim_meta( $order ): array {
		$values = array();
		foreach ( $order->get_meta_data() as $meta ) {
			if ( preg_match( '/^_(partial_pay|woo_wallet_partial_refund|woo_wallet_partial_payment_(refunded|cancel_reversed)|wc_wallet_topup_revers(ed_|al_closed|al_shortfall))/', $meta->key ) ) {
				$values[ $meta->key ][] = (string) maybe_serialize( $meta->value );
			}
		}
		ksort( $values );
		return $values;
	}

	/**
	 * Save order meta data.
	 *
	 * @param WC_Order|int $order order.
	 * @param string       $key key.
	 * @param mixed        $value value.
	 * @param bool         $do_save do_save.
	 * @return void
	 */
	public static function update_order_meta_data( $order, $key, $value, $do_save = true ) : void {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order );
		}
		if ( is_callable( array( $order, 'update_meta_data' ) ) ) {
			$order->update_meta_data( $key, $value );
		}
		if ( is_callable( array( $order, 'save' ) ) && $do_save ) {
			$order->save();
		}
	}

	/**
	 * Load an order with meta re-read from the datastore.
	 *
	 * Drops in-request / object-cache copies first so a concurrent cancel or
	 * refund that already claimed markers is visible inside a GET_LOCK critical
	 * section (plain `wc_get_order()` often returns the stale cached instance).
	 *
	 * @param int $order_id Order id.
	 * @return WC_Order|false
	 */
	public static function get_order_for_update( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return false;
		}

		wp_cache_delete( 'order-' . $order_id, 'orders' );
		wp_cache_delete( $order_id, 'posts' );
		wp_cache_delete( $order_id, 'post_meta' ); // Posts storage reads order props (transaction id, payment method) from here.

		// WooCommerce's optional "HPOS Data Caching" keeps the order row and its meta in two more
		// caches, which even read_meta_data( true ) reads from (1.7.6). Cleared one by one: the order
		// store's own clear skips the meta when the order row is no longer cached.
		foreach ( array( 'OrdersTableDataStoreMeta', 'OrdersTableDataStore' ) as $store ) {
			$store = 'Automattic\WooCommerce\Internal\DataStores\Orders\\' . $store;
			if ( method_exists( $store, 'clear_cached_data' ) && function_exists( 'wc_get_container' ) ) {
				try {
					wc_get_container()->get( $store )->clear_cached_data( array( $order_id ) );
				} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
					// Container unavailable: nothing was cached through it.
				}
			}
		}

		if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) && function_exists( 'wc_get_container' ) ) {
			try {
				$order_cache = wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class );
				if ( $order_cache && is_callable( array( $order_cache, 'remove' ) ) ) {
					$order_cache->remove( $order_id );
				}
			} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Container/cache unavailable — fall through to read_meta_data.
			}
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}
		if ( is_callable( array( $order, 'read_meta_data' ) ) ) {
			$order->read_meta_data( true );
		}
		self::drop_copied_wallet_records( $order );
		return $order;
	}

	/**
	 * Note on the order whose wallet records it holds, so a copy of its meta can be recognised.
	 *
	 * @since 1.7.7
	 * @param WC_Order $order Order, saved by the caller.
	 * @return void
	 */
	private static function bind_wallet_records( $order ): void {
		// Orders only: a subscription hands the id of its first order on to the renewals.
		if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() && $order->get_id() && ! $order->get_meta( '_woo_wallet_records_order_id' ) ) {
			$order->update_meta_data( '_woo_wallet_records_order_id', $order->get_id() );
		}
	}

	/**
	 * What an order records about wallet money, by kind. The "ids" keys hold transaction ids.
	 */
	const ORDER_WALLET_RECORDS = array(
		'partial'  => array(
			'ids'  => array( '_partial_pay_through_wallet_compleate' ),
			'keys' => array( '_partial_payment_base_amount', '_partial_payment_base_currency', '_partial_payment_refund_id', '_woo_wallet_partial_debit_deleted', '_woo_wallet_partial_debit_deleted_unpaid', '_woo_wallet_partial_payment_cancel_reversed', '_woo_wallet_partial_payment_debit_failed', '_woo_wallet_partial_payment_redebit_refused', '_woo_wallet_partial_payment_refunded', '_woo_wallet_partial_payment_refunded_unpaid', '_woo_wallet_partial_payment_review_noted', '_woo_wallet_partial_payment_review_released', '_woo_wallet_partial_refunded_base_total', '_woo_wallet_partial_refunded_total', '_woo_wallet_partial_refund_ids', '_woo_wallet_started_share' ),
		),
		'topup'    => array(
			'ids'  => array( '_wallet_payment_transaction_id' ),
			'keys' => array( '_wc_wallet_purchase_credited', '_wc_wallet_purchase_gateway_charge', '_wc_wallet_topup_awaiting_completion', '_wc_wallet_topup_paid_total', '_wc_wallet_topup_reversal_closed', '_wc_wallet_topup_reversal_no_credit_noted', '_wc_wallet_topup_reversal_shortfall', '_wc_wallet_topup_reversed_amount', '_wc_wallet_topup_reversed_refunds' ),
		),
		'cashback' => array(
			'ids'  => array( '_general_cashback_transaction_id', '_coupon_cashback_transaction_id', '_cashback_adjustment_transaction_id' ),
			'keys' => array( '_cashback_clawback_refunds', '_cashback_clawback_shortfall', '_cashback_clawed_back_amount', '_cashback_kept_after_cancel', '_cashback_unreversed_amount', '_woo_wallet_cashback_unpriceable_noted', '_wallet_cashback', '_wallet_cashback_currency' ),
		),
		'payment'  => array(
			'ids'  => array(), // The transaction id of the order itself: see is_order_debited().
			'keys' => array( '_woo_wallet_refunded_base_total', '_woo_wallet_refunded_order_total', '_woo_wallet_payment_debit_deleted' ),
		),
	);

	/**
	 * Remove wallet records copied from another order (order duplicators, subscription renewals).
	 *
	 * With them a copy skips its own wallet payment, credit or cashback, and cancelling it takes
	 * back, or pays out, the money of the original (1.7.7).
	 *
	 * @since 1.7.7
	 * @param WC_Order $order Order with fresh meta.
	 * @return void
	 */
	private static function drop_copied_wallet_records( $order ): void {
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		$owner_id = absint( $order->get_meta( '_woo_wallet_records_order_id' ) );
		if ( $owner_id === $order->get_id() ) {
			return;
		}
		$copied = array();
		$found  = false;
		if ( $owner_id ) {
			// The original is older. Gone, or a later order: this one was imported or moved, and
			// the records are its own.
			$found   = true;
			$owner   = wc_get_order( $owner_id );
			$created = $owner && absint( $owner->get_meta( '_woo_wallet_records_order_id' ) ) === $owner_id ? $owner->get_date_created( 'edit' ) : null;
			if ( $created && $order->get_date_created( 'edit' ) && $created->getTimestamp() <= $order->get_date_created( 'edit' )->getTimestamp() ) {
				$copied = array_keys( self::ORDER_WALLET_RECORDS );
			}
		} else {
			// Last changed before 1.7.7. Kind by kind: a copy may have earned its own cashback since.
			foreach ( self::ORDER_WALLET_RECORDS as $kind => $records ) {
				$ids = array_filter( array_combine( $records['ids'], array_map( array( $order, 'get_meta' ), $records['ids'] ) ) );
				if ( ! $ids ) {
					continue;
				}
				$found = true;
				foreach ( $ids as $key => $value ) {
					if ( ! self::is_transaction_of_older_order( $order, $key, $value ) ) {
						continue 2;
					}
				}
				$copied[] = $kind;
			}
		}
		if ( ! $found ) {
			return;
		}
		foreach ( $copied as $kind ) {
			foreach ( array_merge( ...array_values( self::ORDER_WALLET_RECORDS[ $kind ] ) ) as $key ) {
				$order->delete_meta_data( $key );
			}
		}
		if ( in_array( 'cashback', $copied, true ) && ! $order->get_coupons() && ! array_filter(
			$order->get_fees(),
			function ( $fee ) {
				return $fee->get_meta( '_wc_wallet_cashback_fee' );
			}
		) ) {
			// Neither the coupon nor its charge was copied: the amount stored for it is not due.
			$order->delete_meta_data( '_coupon_cashback_amount' );
			$order->delete_meta_data( '_coupon_cashback_with_tax' );
			$order->delete_meta_data( '_coupon_cashback_parked_codes' );
			$order->delete_meta_data( '_coupon_cashback_paid_charge' );
		}
		$order->update_meta_data( '_woo_wallet_records_order_id', $order->get_id() );
		if ( $copied ) {
			self::save_order_money_state( $order );
			return;
		}
		try {
			$order->save_meta_data();
		} catch ( Throwable $e ) {
			wc_get_logger()->error( sprintf( 'Order #%d: %s', $order->get_id(), $e->getMessage() ), array( 'source' => 'woo-wallet' ) );
		}
	}

	/**
	 * Was the order made after the transaction? Then the transaction is of the order it was copied
	 * from: an order is always older than its own. In the same second: not known, so false.
	 *
	 * @since 1.7.7
	 * @param WC_Order    $order Order.
	 * @param object|null $row   Ledger row.
	 * @return bool
	 */
	public static function is_order_newer_than_transaction( $order, $row ): bool {
		$created = $order->get_date_created( 'edit' );
		// The row has the site's local time.
		return $row && $created && $created->getTimestamp() > strtotime( get_gmt_from_date( $row->date ) . ' UTC' );
	}

	/**
	 * Whether a transaction id held by an order was copied from an older order.
	 *
	 * The same id on two orders is no proof: the first versions stored "1" for every part-paid
	 * order, and ids start again after the wallet tables were emptied.
	 *
	 * @since 1.7.7
	 * @param WC_Order $order Order.
	 * @param string   $key   Meta key.
	 * @param mixed    $value Transaction id, or a list of them.
	 * @return bool
	 */
	private static function is_transaction_of_older_order( $order, string $key, $value ): bool {
		$ids = array_filter( array_map( 'absint', (array) $value ) );
		// The latest one: a copy that added its own to a copied list keeps the list.
		if ( ! $ids || max( $ids ) <= 1 || ! self::is_order_newer_than_transaction( $order, get_wallet_transaction( max( $ids ) ) ) ) {
			return false;
		}
		$same = self::get_order_ids_by_meta( $key, maybe_serialize( $value ) );
		return $same && $same[0] < $order->get_id();
	}

	/**
	 * Orders that hold a meta value, oldest first. At most 20.
	 *
	 * @since 1.7.7
	 * @param string $key   Meta key.
	 * @param string $value Stored value.
	 * @return int[] Order ids.
	 */
	public static function get_order_ids_by_meta( string $key, string $value ): array {
		global $wpdb;
		$hpos  = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$table = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$id    = $hpos ? 'order_id' : 'post_id';
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT {$id} FROM {$table} WHERE meta_key = %s AND meta_value = %s ORDER BY {$id} LIMIT 20", $key, $value ) ) ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Add the fee line that charges an order for its cashback coupons. The caller calculates the totals.
	 *
	 * @since 1.7.7
	 * @param WC_Order $order  Order.
	 * @param float    $amount Coupon cashback, order currency.
	 * @param string[] $codes  Its cashback coupons.
	 * @return void
	 */
	public static function add_coupon_cashback_charge( $order, float $amount, array $codes ): void {
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( __( 'Wallet Cashback (coupon)', 'woo-wallet' ) );
		$fee->set_amount( $amount );
		$fee->set_total( $amount );
		$fee->set_tax_class( '' );
		$fee->set_tax_status( 'none' );
		$fee->update_meta_data( '_wc_wallet_cashback_fee', '1' );
		$fee->update_meta_data( '_wc_wallet_cashback_codes', $codes );
		// To see later that the discount changed: see sync_coupon_cashback_charge().
		$fee->update_meta_data( '_wc_wallet_cashback_discount', woo_wallet()->wallet->compute_order_coupon_cashback( $order, $codes ) );
		$order->add_item( $fee );
	}

	/**
	 * Orders of a customer with a counter of wallet refunds, also when it is 0 again.
	 *
	 * @since 1.7.7
	 * @param int $user_id Customer.
	 * @return int[] Order ids.
	 */
	public static function get_wallet_refunded_order_ids( int $user_id ): array {
		global $wpdb;
		$sql = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
			? "SELECT DISTINCT o.id FROM {$wpdb->prefix}wc_orders o INNER JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = o.id AND m.meta_key = '_woo_wallet_refunded_base_total' WHERE o.customer_id = %d"
			: "SELECT DISTINCT c.post_id FROM {$wpdb->postmeta} c INNER JOIN {$wpdb->postmeta} m ON m.post_id = c.post_id AND m.meta_key = '_woo_wallet_refunded_base_total' WHERE c.meta_key = '_customer_user' AND c.meta_value = %s";
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $user_id ) ) ); // phpcs:ignore WordPress.DB
	}


	/**
	 * Hold a select field to the values it actually offers.
	 *
	 * The settings UI posts every field in a section, falling back to the
	 * field's declared `default` for anything the admin never touched — so a
	 * select with no `default` in its schema arrives as an empty string while
	 * the browser displays its first option as though it were selected. An
	 * enum field has no empty state, so an empty or unknown value is resolved
	 * to the declared default rather than persisted.
	 *
	 * @param mixed $value Raw posted value.
	 * @param array $field Field definition.
	 * @return string
	 */
	public static function constrain_select_value( $value, array $field ): string {
		$value   = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
		$options = array_map( 'strval', array_keys( (array) ( $field['options'] ?? array() ) ) );

		if ( in_array( $value, $options, true ) ) {
			return $value;
		}

		if ( isset( $field['default'] ) && is_scalar( $field['default'] ) ) {
			return (string) $field['default'];
		}

		return isset( $options[0] ) ? $options[0] : '';
	}

	/**
	 * Order statuses that trigger cashback, in the shape the rest of the
	 * plugin speaks.
	 *
	 * The `process_cashback_status` setting offers `wc_get_order_statuses()`
	 * as its options, whose keys are prefixed (`wc-processing`), while the
	 * field default, the `woocommerce_order_status_{$status}` hook name and
	 * `WC_Order::get_status()` are all unprefixed. A store that never saved
	 * the setting therefore ran on the correct shape and a store that saved
	 * it once did not. Both readers go through here so they cannot drift.
	 *
	 * The `wallet_cashback_order_status` filter keeps its existing contract:
	 * it still receives the stored value and still decides the final list.
	 * Normalisation runs after it, and is a no-op on unprefixed input.
	 *
	 * @return array Unprefixed order statuses.
	 */
	public static function get_cashback_order_statuses(): array {
		$statuses = woo_wallet()->settings_api->get_option(
			'process_cashback_status',
			'_wallet_settings_credit',
			array( 'processing', 'completed' )
		);

		return self::normalize_order_statuses( apply_filters( 'wallet_cashback_order_status', $statuses ) );
	}

	/**
	 * Offline gateway ids, left out of the default "Allowed Payment Gateways"
	 * for top-ups. An admin can still select them on purpose.
	 *
	 * @since 1.7.3
	 * @return array Gateway ids.
	 */
	public static function get_topup_offline_gateways(): array {
		$gateways  = array( 'bacs', 'cheque', 'cod' );
		$providers = 'Automattic\WooCommerce\Internal\Admin\Settings\PaymentsProviders';
		// WooCommerce internal class, newer WooCommerce only — read it when present.
		if ( class_exists( $providers ) && defined( $providers . '::OFFLINE_METHODS' ) ) {
			$gateways = array_merge( $gateways, (array) constant( $providers . '::OFFLINE_METHODS' ) );
		}
		return array_values( array_unique( (array) apply_filters( 'woo_wallet_topup_offline_gateways', $gateways ) ) );
	}

	/**
	 * Gateway ids allowed to pay a wallet top-up ("Allowed Payment Gateways").
	 * One list for cart checkout, the order-pay page and the REST top-up.
	 * The wallet gateway is never allowed.
	 *
	 * @since 1.7.4
	 * @return array Gateway ids.
	 */
	public static function get_topup_allowed_gateways(): array {
		$default = array();
		$offline = self::get_topup_offline_gateways();
		foreach ( WC()->payment_gateways()->payment_gateways as $gateway ) {
			if ( 'yes' === $gateway->enabled && 'wallet' !== $gateway->id && ! in_array( $gateway->id, $offline, true ) ) {
				$default[] = $gateway->id;
			}
		}
		// get_option() swaps an empty saved value for the default; a list the admin
		// cleared stays empty, only a never-saved one gets the default.
		$saved = get_option( '_wallet_settings_general' );
		if ( is_array( $saved ) && array_key_exists( 'allowed_payment_gateways', $saved ) && empty( $saved['allowed_payment_gateways'] ) ) {
			$default = array();
		}
		$allowed = (array) woo_wallet()->settings_api->get_option( 'allowed_payment_gateways', '_wallet_settings_general', $default );
		return array_values( array_diff( $allowed, array( 'wallet' ) ) );
	}

	/**
	 * Drop WooCommerce's `wc-` status prefix.
	 *
	 * Anchored and applied once: a status slug that legitimately contains
	 * `wc-` further along keeps it, and `wc-wc-shipped` becomes `wc-shipped`.
	 *
	 * @param mixed $statuses Order statuses, in either shape. A scalar from a
	 *                        third-party filter is tolerated.
	 * @return array Unprefixed, de-duplicated order statuses.
	 */
	public static function normalize_order_statuses( $statuses ): array {
		$normalized = array();

		foreach ( (array) $statuses as $status ) {
			if ( ! is_scalar( $status ) ) {
				continue;
			}
			$status = preg_replace( '/^wc-/', '', (string) $status );
			if ( '' !== $status && ! in_array( $status, $normalized, true ) ) {
				$normalized[] = $status;
			}
		}

		return $normalized;
	}

	/**
	 * Client IP address, without trusting headers the visitor can set.
	 *
	 * Uses REMOTE_ADDR. A forwarded header is read only when REMOTE_ADDR is a
	 * trusted proxy: listed in the `woo_wallet_trusted_proxies` filter, or a
	 * private/reserved address (a reverse proxy on the same network). Then
	 * X-Forwarded-For (right-most address that is not a proxy), else X-Real-IP.
	 * A fingerprint for abuse checks, not an authoritative address.
	 *
	 * @since 1.7.4
	 * @return string IP address, or '' when unknown.
	 */
	public static function get_client_ip(): string {
		$remote = self::clean_ip( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by clean_ip().
		/**
		 * Proxy addresses (IPs or CIDR ranges) whose forwarded headers are
		 * trusted for the client IP. Private and reserved addresses are always
		 * treated as proxies. A public proxy or CDN in front of the site (e.g.
		 * Cloudflare, a public load balancer) must be listed here, unless the
		 * server already restores the visitor address in REMOTE_ADDR; otherwise
		 * every visitor is seen as the proxy. The proxy must append to (or
		 * overwrite) X-Forwarded-For. Invalid entries are ignored.
		 *
		 * @since 1.7.4
		 *
		 * @param string[] $proxies IPs or CIDR ranges. Default empty.
		 */
		$trusted   = array_filter( array_map( 'strval', (array) apply_filters( 'woo_wallet_trusted_proxies', array() ) ) );
		$is_proxy  = function ( $ip ) use ( $trusted ) {
			return ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || self::ip_in_ranges( $ip, $trusted );
		};
		$client_ip = $remote;
		if ( $remote && $is_proxy( $remote ) ) {
			$found = '';
			if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				// Right to left: the first address that is not a proxy is the client.
				// Addresses a visitor adds sit to the left of it and are never reached.
				// An invalid hop stops the walk (REMOTE_ADDR is used).
				$hops = array_reverse( explode( ',', wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by clean_ip().
				$last = '';
				foreach ( $hops as $raw_hop ) {
					$hop = self::clean_ip( $raw_hop );
					if ( '' === $hop ) {
						$last = '';
						break;
					}
					$last = $hop;
					if ( ! $is_proxy( $hop ) ) {
						$found = $hop;
						break;
					}
				}
				if ( '' === $found ) {
					$found = $last; // Every hop is a proxy: the client is on the private network.
				}
			}
			if ( '' === $found && empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) && ! empty( $_SERVER['HTTP_X_REAL_IP'] ) ) {
				$found = self::clean_ip( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by clean_ip().
			}
			$client_ip = '' !== $found ? $found : $remote;
		}
		/**
		 * Filters the client IP address used by the plugin's checks.
		 *
		 * @since 1.7.4
		 *
		 * @param string $client_ip   Client IP ('' when unknown).
		 * @param string $remote_addr Validated REMOTE_ADDR ('' when invalid).
		 */
		return (string) apply_filters( 'woo_wallet_client_ip', $client_ip, $remote );
	}

	/**
	 * A valid IP address from a header value, port and brackets removed, in
	 * canonical form (IPv4-mapped IPv6 becomes IPv4), or ''.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean_ip( $value ): string {
		$value = trim( is_string( $value ) ? $value : '' );
		// '1.2.3.4:80', '[2001:db8::1]', '[2001:db8::1]:80'.
		$value = (string) preg_replace( '/^(\d+\.\d+\.\d+\.\d+):\d+$|^\[([^\]]+)\](?::\d+)?$/', '$1$2', $value );
		if ( ! filter_var( $value, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		$bin = inet_pton( $value );
		if ( 16 === strlen( $bin ) && "\0\0\0\0\0\0\0\0\0\0\xff\xff" === substr( $bin, 0, 12 ) ) {
			$bin = substr( $bin, 12 );
		}
		return (string) inet_ntop( $bin );
	}

	/**
	 * Whether an IP is in any of the given IPs / CIDR ranges.
	 *
	 * @param string   $ip     Valid IP address.
	 * @param string[] $ranges IPs or CIDR ranges; invalid entries are ignored.
	 * @return bool
	 */
	private static function ip_in_ranges( string $ip, array $ranges ): bool {
		$ip_bin = inet_pton( $ip );
		foreach ( $ranges as $range ) {
			$parts = explode( '/', trim( $range ), 2 );
			if ( ! filter_var( $parts[0], FILTER_VALIDATE_IP ) ) {
				continue;
			}
			$net_bin = inet_pton( $parts[0] );
			$max     = strlen( $net_bin ) * 8;
			if ( strlen( $net_bin ) !== strlen( $ip_bin ) || ( isset( $parts[1] ) && ( ! preg_match( '/^\d{1,3}$/', $parts[1] ) || (int) $parts[1] > $max ) ) ) {
				continue;
			}
			$bits  = isset( $parts[1] ) ? (int) $parts[1] : $max;
			$bytes = intdiv( $bits, 8 );
			$rest  = $bits % 8;
			if ( substr( $ip_bin, 0, $bytes ) === substr( $net_bin, 0, $bytes )
				&& ( ! $rest || ( ord( $ip_bin[ $bytes ] ) >> ( 8 - $rest ) ) === ( ord( $net_bin[ $bytes ] ) >> ( 8 - $rest ) ) ) ) {
				return true;
			}
		}
		return false;
	}
}
