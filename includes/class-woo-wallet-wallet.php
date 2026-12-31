<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Woo_Wallet_Wallet' ) ) {

	class Woo_Wallet_Wallet {

		/**
		 * Cart total before a block checkout click recalculates it; null = nothing to compare.
		 *
		 * @var float|null
		 */
		private $displayed_total = null;
		/**
		 * WordPress user ID.
		 *
		 * @var INT
		 */
		public $user_id = 0;
		/**
		 * Wallet balance.
		 *
		 * @var float
		 */
		public $wallet_balance = 0;
		/**
		 * Current wallet balance meta key.
		 *
		 * @var string
		 */
		public $meta_key = '_current_woo_wallet_balance';

		/**
		 * Per-request memo of the raw ledger SUM, keyed by user id then by
		 * mode/currency scope.
		 *
		 * Deliberately request-scoped (a static array, discarded at the end of
		 * the request) rather than `wp_cache_*`: on a site with a persistent
		 * object cache a balance that outlives the request would survive every
		 * write path that forgets to invalidate it — including third-party and
		 * direct-SQL writers — and a wallet that advertises a stale balance is
		 * a money bug, not a performance one.
		 *
		 * Only the raw SUM is memoized. The `woo_wallet_current_balance` filter
		 * and `clamp_to_ledger()` still run on every call, so third parties that
		 * recompute the advertised balance keep their say. The debit gates in
		 * `recode_transaction()` / `transfer()` issue their own SUM inside the
		 * lock and never read this memo — that is what keeps them TOCTOU-free.
		 *
		 * @since 1.7.1
		 * @var array
		 */
		private static $balance_sum_cache = array();

		/**
		 * Class constructor.
		 */
		public function __construct() {
		}

		/**
		 * Drop the memoized ledger SUM for a user (or for everyone).
		 *
		 * Called from `clear_woo_wallet_cache()`, which every ledger write path
		 * already invokes after it commits, so this needs no separate plumbing.
		 *
		 * @since 1.7.1
		 * @param int $user_id User id, or 0 to flush every user.
		 * @return void
		 */
		public static function flush_balance_cache( $user_id = 0 ) {
			$user_id = absint( $user_id );
			if ( $user_id ) {
				unset( self::$balance_sum_cache[ $user_id ] );
				return;
			}
			self::$balance_sum_cache = array();
		}

		/**
		 * Setter method
		 *
		 * The current-user fallback resolves lazily, on first use. This class is
		 * instantiated while WordPress is still including plugin files — before
		 * `wp-includes/pluggable.php` is loaded — so resolving it in the
		 * constructor asked for `wp_get_current_user()` before it existed and
		 * core's guard in `get_current_user_id()` silently returned 0. The
		 * property was therefore pinned to 0 for the whole request, and a
		 * `credit()`/`debit()` call that omitted the user id wrote to user 0
		 * instead of the current user.
		 *
		 * @since 1.6.12 Resolve the current user lazily instead of in the constructor.
		 * @param int $user_id User ID.
		 */
		private function set_user_id( $user_id = '' ) {
			if ( $user_id ) {
				$this->user_id = intval( $user_id );
				return;
			}
			if ( ! $this->user_id ) {
				$this->user_id = get_current_user_id();
			}
		}

		/**
		 * Get user wallet balance or display.
		 *
		 * Mode-aware:
		 *  - single_base (default): SUM over all rows, unfiltered by currency.
		 *    Every row is stored in shop base in this mode, so the SUM is meaningful.
		 *  - per_currency: SUM scoped to a single currency. Defaults to the active
		 *    provider's `get_active_currency()` when the caller does not pass one.
		 *
		 * The third filter arg `$balance_currency` is additive — existing 2-arg
		 * callbacks continue to receive what they always have, since WordPress
		 * only passes as many args as the callback declares.
		 *
		 * @global object $wpdb wpdb.
		 * @param int    $user_id  user_id.
		 * @param string $context  'view' for wc_price-formatted, otherwise raw.
		 * @param string $currency Optional ISO code. Only consulted in per_currency mode.
		 * @return mixed
		 */
		public function get_wallet_balance( $user_id = '', $context = 'view', $currency = '' ) {
			global $wpdb;
			if ( empty( $user_id ) ) {
				$user_id = get_current_user_id();
			}
			$this->set_user_id( $user_id );
			$this->wallet_balance = 0;

			$mode             = $this->get_currency_mode();
			$balance_currency = '' !== $currency ? strtoupper( (string) $currency ) : $this->resolve_active_currency();

			if ( $this->user_id ) {
				// In single_base mode every row is stored in base, so the SUM does not
				// vary by currency and one memo entry serves every caller. In
				// per_currency mode the SUM is scoped, so the currency joins the key.
				$cache_key = 'per_currency' === $mode ? 'per_currency|' . $balance_currency : 'single_base';

				if ( isset( self::$balance_sum_cache[ $this->user_id ][ $cache_key ] ) ) {
					$this->wallet_balance = self::$balance_sum_cache[ $this->user_id ][ $cache_key ];
				} else {
					if ( 'per_currency' === $mode ) {
						$this->wallet_balance = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(CASE WHEN t.type = 'credit' THEN t.amount ELSE -t.amount END) as balance FROM {$wpdb->base_prefix}woo_wallet_transactions AS t WHERE t.user_id=%d AND t.deleted=0 AND t.currency=%s", $this->user_id, $balance_currency ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					} else {
						$this->wallet_balance = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(CASE WHEN t.type = 'credit' THEN t.amount ELSE -t.amount END) as balance FROM {$wpdb->base_prefix}woo_wallet_transactions AS t WHERE t.user_id=%d AND t.deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					}
					self::$balance_sum_cache[ $this->user_id ][ $cache_key ] = $this->wallet_balance;
				}

				$raw_balance          = (float) $this->wallet_balance;
				$this->wallet_balance = (float) apply_filters( 'woo_wallet_current_balance', $this->wallet_balance, $this->user_id, $balance_currency );
				$this->wallet_balance = $this->clamp_to_ledger( $this->wallet_balance, $raw_balance, $balance_currency, $mode );
			}
			return 'view' === $context ? wc_price( $this->floor_to_price_decimals( $this->wallet_balance ), woo_wallet_wc_price_args( $this->user_id, array( 'currency' => $balance_currency ) ) ) : $this->floor_to_price_decimals( $this->wallet_balance );
		}

		/**
		 * Cap a filtered balance at what the ledger will actually release.
		 *
		 * `woo_wallet_current_balance` lets third parties (credit-expiry,
		 * redeemed-totals, marketplace plugins) recompute the advertised balance
		 * from columns they maintain themselves. The debit gate in
		 * `recode_transaction()` deliberately ignores that filter and uses the raw
		 * ledger SUM (see the comment there — filtering inside the lock reopens a
		 * TOCTOU window). So a filter that drifts *upward* creates a balance the
		 * store advertises but can never debit: checkout applies a wallet
		 * partial-payment fee larger than the gate allows, the debit is refused and
		 * the order is forced to on-hold. Observed in the wild with the Pro
		 * credit-expire module, where unallocated debit remainders are discarded
		 * and the lot total permanently exceeds the ledger.
		 *
		 * Capping here keeps the two authorities reconciled for every filter, not
		 * just the one that surfaced the bug. Filters that report *less* than the
		 * ledger (expiry, holds, reserved funds) are untouched — under-reporting is
		 * always safe. Stores that intentionally permit overdraft turn the gate off
		 * via `woo_wallet_disallow_negative_transaction`; the same signal turns off
		 * this cap, so the two can never disagree.
		 *
		 * @since 1.6.13
		 * @param float  $balance          Filtered balance.
		 * @param float  $raw_balance      Raw ledger SUM, denominated per $mode.
		 * @param string $balance_currency Currency the filtered balance is in.
		 * @param string $mode             Currency mode.
		 * @return float
		 */
		private function clamp_to_ledger( $balance, $raw_balance, $balance_currency, $mode ) {
			$cap = (float) $raw_balance;

			// In single_base mode the raw SUM is in base while the filter may have
			// converted its answer to the active currency (that is what the
			// multicurrency shim does). Convert the cap the same way before comparing.
			if ( 'per_currency' !== $mode && class_exists( 'Woo_Wallet_Currency_Manager' ) ) {
				$base = $this->resolve_base_currency();
				if ( '' !== $balance_currency && $balance_currency !== $base ) {
					$cap = (float) Woo_Wallet_Currency_Manager::instance()->convert( $cap, $base, $balance_currency );
				}
			}

			if ( (float) $balance <= $cap ) {
				return (float) $balance;
			}

			// Overdraft deliberately enabled store-wide: leave the filter's answer alone.
			if ( ! apply_filters( 'woo_wallet_disallow_negative_transaction', true, (float) $balance, $cap ) ) {
				return (float) $balance;
			}

			return $cap;
		}

		/**
		 * Floor a balance to the store's price decimals for the spendable
		 * (numeric, non-`view`) context.
		 *
		 * The raw ledger SUM can carry sub-cent "dust" (e.g. a multicurrency
		 * conversion of 1 EUR -> 111.111… INR). Reporting that raw value to a
		 * checkout that only renders/accepts two decimals causes the classic
		 * round-half-up loophole: a raw 124.12511111 displayed as 124.13 is not
		 * debitable (124.13 > raw), which blocks wallet-gateway payments and
		 * silently breaks partial payments. Flooring (never rounding up)
		 * guarantees the spendable value is always <= the true raw balance.
		 *
		 * Floors on the scaled integer after rounding away IEEE754 noise at a
		 * precision finer than a cent, so a clean value such as 124.13 — stored
		 * as 124.12999999… in a double — is not eroded down to 124.12.
		 *
		 * @since 1.6.3
		 * @param float $amount Raw ledger balance.
		 * @return float Balance floored to wc_get_price_decimals().
		 */
		private function floor_to_price_decimals( $amount ) {
			$decimals = (int) wc_get_price_decimals();
			if ( $decimals < 0 ) {
				$decimals = 0;
			}
			$factor = pow( 10, $decimals );
			$scaled = round( (float) $amount * $factor, 4 );
			return floor( $scaled ) / $factor;
		}

		/**
		 * Quantize an amount to the store's own (unfiltered) price decimals before it is written
		 * to the ledger, so no new sub-cent dust can enter the `amount` column.
		 *
		 * Uses WooCommerce's own rounding (`wc_format_decimal`) so stored amounts
		 * match the precision the rest of WooCommerce renders and validates
		 * against. The pre-conversion `original_amount` is intentionally left
		 * un-quantized — it is the audit record of what the customer actually
		 * transacted in the source currency.
		 *
		 * @since 1.6.3
		 * @param float $amount Canonical (already currency-converted) amount.
		 * @return float Amount rounded to the store's ledger decimals (see WOO_Wallet_Helper::get_ledger_decimals()).
		 */
		private function quantize_amount( $amount ) {
			return (float) wc_format_decimal( (float) $amount, WOO_Wallet_Helper::get_ledger_decimals() );
		}

		/**
		 * What credit()/debit() would store for an amount: the single conversion +
		 * quantize step shared by the writer and can_cover(), so the checkout
		 * pre-check can never disagree with the ledger gate.
		 *
		 * @since 1.7.5
		 * @param float  $amount   Amount in $currency.
		 * @param string $currency ISO code; '' means the active storefront currency.
		 * @return array { amount, currency, incoming_amount, incoming_currency, rate, priceable }
		 *               `priceable` false = the writer must refuse (non-finite amount, or a
		 *               named currency with no rate to base).
		 */
		private function to_ledger_amount( $amount, $currency = '' ) {
			$mode              = $this->get_currency_mode();
			$base_currency     = $this->resolve_base_currency();
			$incoming_currency = '' !== (string) $currency ? strtoupper( (string) $currency ) : $this->resolve_active_currency();
			$incoming_amount   = (float) $amount;
			$stored_currency   = 'per_currency' === $mode ? $incoming_currency : $base_currency;
			$stored_amount     = $incoming_amount;
			$original_rate     = 1.0;
			// is_finite(): INF/NAN pass `<= 0` and quantize to 0 ("inf" -> 0.0).
			$priceable = is_finite( $incoming_amount );

			if ( 'single_base' === $mode && $incoming_currency !== $base_currency && class_exists( 'Woo_Wallet_Currency_Manager' ) ) {
				$manager = Woo_Wallet_Currency_Manager::instance();
				// convert() falls open 1:1 without a rate. A currency we cannot price is refused,
				// named or active (8,300 INR refunded as 8,300 USD after INR left the switcher,
				// a typo "INRR", 30 KWD paid as 30 USD on an unsupported switcher, or a request
				// in which the switcher did not load, e.g. WOOCS on ?P3_NOCACHE). Never decided
				// from which provider loaded: only base itself is 1:1. Reversals debit in the
				// ledger currency, so they are never refused (1.7.5).
				if ( ! $manager->can_convert( $incoming_currency, $base_currency ) ) {
					$priceable = false;
				}
				$stored_amount = (float) $manager->convert( $incoming_amount, $incoming_currency, $base_currency );
				if ( $incoming_amount > 0 ) {
					$original_rate = $stored_amount / $incoming_amount;
				}
			}

			// Quantize the canonical amount to the store's price decimals before the
			// balance gate and insert, so currency conversion (or a sub-cent caller
			// amount) can never seed the ledger with dust. `original_amount` keeps the
			// un-quantized source value as the audit record; `original_rate` above is
			// computed from the pre-quantize conversion result.
			return array(
				'amount'            => $this->quantize_amount( $stored_amount ),
				'currency'          => $stored_currency,
				'incoming_amount'   => $incoming_amount,
				'incoming_currency' => $incoming_currency,
				'rate'              => $original_rate,
				'priceable'         => $priceable,
			);
		}

		/**
		 * Can credit()/debit() be called with `currency => $currency` at all? False when the
		 * store cannot price it (not base, and no exchange rate to base), so
		 * callers can refuse up front instead of half-completing (e.g. a WC refund row
		 * with no wallet credit).
		 *
		 * @since 1.7.5
		 * @param string $currency ISO code.
		 * @return bool
		 */
		public function accepts_currency( $currency ): bool {
			return $this->to_ledger_amount( 1.0, (string) $currency )['priceable'];
		}

		/**
		 * Is $order's currency one an inflow (top-up, cashback) cannot be valued in?
		 * Asked before the credit so the order gets a note and stays retryable.
		 *
		 * @since 1.7.5
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		private function is_unpriceable_inflow( $order ): bool {
			$currency = strtoupper( (string) $order->get_currency( 'edit' ) );
			$base     = $this->resolve_base_currency();
			if ( 'per_currency' === $this->get_currency_mode() || '' === $currency || $currency === $base || ! class_exists( 'Woo_Wallet_Currency_Manager' ) ) {
				return false;
			}
			return ! Woo_Wallet_Currency_Manager::instance()->can_convert( $currency, $base );
		}

		/**
		 * Was $order paid in full by the wallet gateway (a ledger debit id on the order)?
		 *
		 * @since 1.7.5
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		private function is_wallet_paid_order( $order ): bool {
			return 'wallet' === $order->get_payment_method( 'edit' ) && ctype_digit( (string) $order->get_transaction_id( 'edit' ) );
		}

		/**
		 * The wallet debit that paid $order in full, or null (other gateway, or no usable row).
		 *
		 * Soft-deleted rows count: `amount` is still what was debited and the refund cap
		 * must survive a purge of the customer's log (deleted only hides it from the SUM).
		 *
		 * @since 1.7.5
		 * @param WC_Order $order Order.
		 * @return object|null Transaction row.
		 */
		public function get_wallet_payment_row( $order ) {
			if ( ! $this->is_wallet_paid_order( $order ) ) {
				return null;
			}
			$row = get_wallet_transaction( absint( $order->get_transaction_id( 'edit' ) ) );
			if ( ! $row || 'debit' !== $row->type || (int) $row->user_id !== (int) $order->get_customer_id() || (float) $row->amount <= 0 ) {
				return null;
			}
			return $row;
		}

		/**
		 * Is the total of $order higher than what the wallet paid for it? Staff added an item to a
		 * paid order: its debit still counts as the payment, so paying again takes nothing (1.7.7).
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		private function is_wallet_payment_short( $order ): bool {
			if ( ! $this->is_order_debited( $order ) ) {
				return false;
			}
			$row = get_wallet_transaction( absint( $order->get_transaction_id( 'edit' ) ) );
			// Amounts in one currency only. The column stops at 1e8.
			return strtoupper( (string) $row->original_currency ) === strtoupper( (string) $order->get_currency( 'edit' ) )
				&& (float) $row->original_amount < 99999999
				&& (float) $order->get_total( 'edit' ) - (float) $row->original_amount > 1e-6;
		}

		/**
		 * Was the debit that paid $order in full deleted by delete_transaction()? Its money is
		 * back in the wallet. A purge ("Delete log") does not count: it keeps the money out.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		private function is_wallet_payment_deleted( $order ): bool {
			if ( ! $this->is_wallet_paid_order( $order ) ) {
				return false;
			}
			$transaction_id = absint( $order->get_transaction_id( 'edit' ) );
			// On the payment too: a split order carries the same transaction id.
			return absint( $order->get_meta( '_woo_wallet_payment_debit_deleted' ) ) === $transaction_id || get_wallet_transaction_meta( $transaction_id, '_order_payment_deleted' );
		}

		/**
		 * Has the wallet already been charged for $order?
		 *
		 * A transaction id alone is no proof: a failed attempt with another gateway leaves
		 * its own id on the order. It must be a debit linked to this order, whoever's it is:
		 * a guest order (customer 0) is paid from the wallet of the customer logged in. Debits
		 * from before 1.7.6 have no link and are accepted when they are this customer's.
		 *
		 * @since 1.7.6
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		public function is_order_debited( $order ): bool {
			$row = $this->is_wallet_paid_order( $order ) ? get_wallet_transaction( absint( $order->get_transaction_id( 'edit' ) ) ) : null;
			if ( ! $row || 'debit' !== $row->type || (float) $row->amount <= 0 || $this->is_wallet_payment_deleted( $order ) ) {
				return false;
			}
			$owner = absint( get_wallet_transaction_meta( $row->transaction_id, '_order_payment_order_id', 0 ) );
			if ( $owner ? $owner !== $order->get_id() : (int) $row->user_id !== $this->get_order_payer_id( $order ) ) {
				return false;
			}
			if ( ! $owner && WOO_Wallet_Helper::is_order_newer_than_transaction( $order, $row ) && $this->get_payment_order_id( $order, $row ) !== $order->get_id() ) {
				return false; // Copy of an order paid before 1.7.6 (1.7.7).
			}
			// Refunded to the wallet in full, then reopened: the store holds nothing (1.7.7).
			return ! $this->is_wallet_payment_returned( $order, $row );
		}

		/**
		 * Did the wallet refunds of a full payment return all of it?
		 *
		 * Only what the wallet's own counters say. A manual refund, or one from before 1.7.5, does
		 * not prove that the money went back, so such an order is not charged again.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order.
		 * @param object   $row   Wallet payment row.
		 * @return bool
		 */
		private function is_wallet_payment_returned( $order, $row ): bool {
			$done = get_wallet_transaction_meta( $row->transaction_id, '_order_payment_refunded' );
			if ( is_array( $done ) ) {
				$returned = (float) $done['base'];
			} else {
				// Refunded before 1.7.7: only the order knows, and its counter may be of another
				// payment (copied order, or paid again on 1.7.6). Count it only when refunds made
				// after this payment explain it.
				$owner_id = $this->get_payment_order_id( $order, $row );
				$owner    = $owner_id === $order->get_id() ? $order : WOO_Wallet_Helper::get_order_for_update( $owner_id );
				if ( ! $owner ) {
					return false;
				}
				$paid_at  = strtotime( get_gmt_from_date( $row->date ) . ' UTC' ); // The row has the site's local time.
				$refunded = 0.0;
				foreach ( $owner->get_refunds() as $refund ) {
					$created = $refund->get_date_created();
					if ( $created && $created->getTimestamp() >= $paid_at ) {
						$refunded += (float) $refund->get_amount();
					}
				}
				if ( $refunded <= 0 || $refunded + 1e-6 < (float) $owner->get_meta( '_woo_wallet_refunded_order_total' ) ) {
					return false;
				}
				$returned = (float) $owner->get_meta( '_woo_wallet_refunded_base_total' );
			}
			// Less than one ledger unit left cannot be refunded.
			return $returned > 0 && floor( ( (float) $row->amount - $returned ) * pow( 10, WOO_Wallet_Helper::get_ledger_decimals() ) + 1e-6 ) <= 0;
		}

		/**
		 * Name of the refund lock to hold while the wallet pays $order, or '' when it has no
		 * earlier wallet payment that could be refunded meanwhile.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order.
		 * @return string
		 */
		public function get_earlier_payment_refund_lock( $order ): string {
			$row = $this->is_wallet_paid_order( $order ) ? get_wallet_transaction( absint( $order->get_transaction_id( 'edit' ) ) ) : null;
			return $row && 'debit' === $row->type ? 'woo_wallet_order_refund_' . $this->get_payment_order_id( $order, $row ) : '';
		}

		/**
		 * The wallet is about to pay an order again: close its earlier payments, and start the
		 * refund counters on the order at zero for the new one.
		 *
		 * Call before the new debit, so that nothing here can throw after the money moved. The
		 * record on the earlier payments is true whether or not the debit follows; the counters
		 * are only changed on $order, not saved.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order.
		 * @return bool Whether an earlier wallet payment of this order was refunded.
		 */
		public function close_earlier_wallet_payments( $order ): bool {
			global $wpdb;
			$done = array(
				'base'  => (float) $order->get_meta( '_woo_wallet_refunded_base_total' ),
				'order' => (float) $order->get_meta( '_woo_wallet_refunded_order_total' ),
			);
			$again = false;
			$row   = $this->is_wallet_paid_order( $order ) ? get_wallet_transaction( absint( $order->get_transaction_id( 'edit' ) ) ) : null;
			if ( $row && 'debit' === $row->type && $this->get_payment_order_id( $order, $row ) === $order->get_id() ) {
				$again = $this->is_wallet_payment_returned( $order, $row );
				// The order stops pointing at this debit: only the link still tells whose it was.
				if ( ! get_wallet_transaction_meta( $row->transaction_id, '_order_payment_order_id', 0 ) ) {
					update_wallet_transaction_meta( $row->transaction_id, '_order_payment_order_id', $order->get_id(), (int) $row->user_id );
				}
			}
			if ( $done['base'] > 0 ) {
				// Refunded before 1.7.7: only the order knows. Keep it on its payments, or deleting such
				// a debit, or refunding a split order, would return it again. All of them: a failed
				// card attempt may have replaced the transaction id on the order.
				// Only this site's: on multisite the ledger is shared and order ids repeat.
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT m.transaction_id FROM {$wpdb->base_prefix}woo_wallet_transaction_meta m INNER JOIN {$wpdb->base_prefix}woo_wallet_transactions t ON t.transaction_id = m.transaction_id WHERE m.meta_key = '_order_payment_order_id' AND m.meta_value = %s AND t.type = 'debit' AND t.blog_id = %d", (string) $order->get_id(), get_current_blog_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				foreach ( $ids as $id ) {
					$again = true;
					if ( ! get_wallet_transaction_meta( $id, '_order_payment_refunded' ) ) {
						update_wallet_transaction_meta( $id, '_order_payment_refunded', $done, (int) $order->get_customer_id() );
					}
				}
			}
			if ( $done['base'] > 0 || $order->get_refunds() ) {
				$order->update_meta_data( '_woo_wallet_refunded_base_total', 0 );
				$order->update_meta_data( '_woo_wallet_refunded_order_total', 0 );
			}
			return $again;
		}

		/**
		 * Tell staff why WooCommerce may refuse to refund an order the wallet paid again.
		 * Never throws: the money has moved.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order.
		 * @return void
		 */
		public function note_paid_again( $order ): void {
			try {
				if ( (float) $order->get_total_refunded() > 0 ) {
					WOO_Wallet_Helper::add_wallet_order_note( $order, __( 'This order was paid with the wallet again after an earlier wallet payment was refunded. WooCommerce still counts the earlier refund, so it may refuse to refund this payment. To refund it, first delete the earlier refund from this order.', 'woo-wallet' ) );
				}
			} catch ( Throwable $e ) {
				wc_get_logger()->error( sprintf( 'Order #%d: paid-again note not added (%s).', $order->get_id(), $e->getMessage() ), array( 'source' => 'woo-wallet' ) );
			}
		}

		/**
		 * Whose wallet pays $order: its customer's, or for a guest order the logged-in user's.
		 *
		 * @since 1.7.6
		 * @param WC_Order $order Order.
		 * @return int 0 = nobody's.
		 */
		public function get_order_payer_id( $order ): int {
			$customer_id = (int) $order->get_customer_id( 'edit' );
			return $customer_id ? $customer_id : get_current_user_id();
		}

		/**
		 * When this site first ran the 1.7.5 refund counters (UTC timestamp). Refunds created
		 * before it are the pre-1.7.5 history the counters are derived from; refunds created
		 * since are counted only through the counters, so a manual refund never consumes
		 * wallet value and a concurrent, not yet credited refund is never taken for history.
		 * A timestamp, not a meta stamp: wc_create_refund() saves the refund (update_taxes)
		 * before any hook could stamp it, so a concurrent reader saw it unstamped.
		 *
		 * @since 1.7.5
		 * @return int
		 */
		public static function refund_ledger_since(): int {
			$since = (int) get_option( 'woo_wallet_refund_ledger_since', 0 );
			if ( $since <= 0 ) {
				$since = time();
				add_option( 'woo_wallet_refund_ledger_since', $since ); // No-op if a concurrent request won.
				$since = (int) get_option( 'woo_wallet_refund_ledger_since', $since );
			}
			return $since;
		}

		/**
		 * Base share of a wallet refund of $amount (order currency) for a wallet-paid order.
		 *
		 * Sized against what the wallet paid, not the order's current total: an order edited from
		 * 100 to 40 got the whole 100 back for a refund of 40 (1.7.7).
		 *
		 * `done_order` is the order-currency amount the WALLET has refunded (not
		 * get_total_refunded(): manual refunds must not complete the wallet's reversal),
		 * `done_base` what it credited. The refund that completes the wallet's part takes
		 * the exact base remainder; earlier ones a floored pro-rata share.
		 *
		 * @since 1.7.5
		 * @param WC_Order $order  Order (fresh, under the refund lock for the real write).
		 * @param object   $row    Wallet payment row.
		 * @param float    $amount Amount refunded now, order currency.
		 * @return array { base, done_base, done_order, undone }
		 */
		private function wallet_refund_share( $order, $row, float $amount ): array {
			$pow   = pow( 10, WOO_Wallet_Helper::get_ledger_decimals() );
			$floor = function ( $value ) use ( $pow ) {
				return max( 0.0, floor( (float) $value * $pow + 1e-6 ) / $pow );
			};
			$paid         = (float) $row->amount;
			$total        = $this->get_wallet_paid_total( $order, $row );
			$stored_base  = $order->get_meta( '_woo_wallet_refunded_base_total' );
			$stored_order = $order->get_meta( '_woo_wallet_refunded_order_total' );
			if ( '' !== $stored_order ) {
				$done_base  = (float) $stored_base;
				$done_order = (float) $stored_order;
			} elseif ( '' !== $stored_base ) {
				// Base counter without the order counter (1.7.5 pre-release builds).
				$done_base  = (float) $stored_base;
				$done_order = $paid > 0 ? $total * min( 1.0, $done_base / $paid ) : $total;
			} else {
				// No counter: refunds made before 1.7.5 (manual or wallet, indistinguishable)
				// are taken as consumed, pro rata, floored. Newer ones are not history.
				$legacy = 0.0;
				$since  = self::refund_ledger_since();
				foreach ( $order->get_refunds() as $refund ) {
					$created = $refund->get_date_created();
					if ( $created && $created->getTimestamp() < $since ) {
						$legacy += (float) $refund->get_amount();
					}
				}
				$done_order = min( $total, $legacy );
				$done_base  = $total > 0 ? $floor( $paid * min( 1.0, $legacy / $total ) ) : $paid;
			}
			// Refunds of other orders that carry this payment (split, copied) count too (1.7.7).
			$shared     = $this->get_payment_refunded( $order, $row );
			// Once a refund was undone, only the payment's own counter is right: other orders that
			// carry it still count that refund.
			$done_base  = $shared['undone'] ? $shared['base'] : max( $done_base, $shared['base'] );
			$done_order = $shared['undone'] ? $shared['order'] : max( $done_order, $shared['order'] );
			$remaining  = $floor( $paid - $done_base );
			// 1e-6 absorbs float sums (33.33 + 66.67); 0.001 made 9.999 of a 10.000 KD order "final".
			$is_final  = $total <= 0 || $done_order + $amount + 1e-6 >= $total;
			$base      = $is_final ? $remaining : min( $remaining, $floor( $paid * min( 1.0, $amount / $total ) ) );
			return array(
				'base'       => $base,
				'done_base'  => $done_base,
				'done_order' => $done_order,
				'undone'     => $shared['undone'],
			);
		}

		/**
		 * What the wallet paid for $order, in the order currency.
		 *
		 * The order's current total only when the debit does not tell: made in another
		 * currency than the order has now, or from before the original amount was stored.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order.
		 * @param object   $row   Wallet payment row.
		 * @return float
		 */
		private function get_wallet_paid_total( $order, $row ): float {
			$currency = $order->get_currency( 'edit' );
			$total    = (float) $order->get_total( 'edit' );
			// DECIMAL(16,8): 1e8 and up was clamped on insert, so the paid total is not known.
			if ( (float) $row->original_amount >= 99999999 || (float) $row->amount >= 99999999 ) {
				return $total;
			}
			if ( (float) $row->original_amount > 0 && '' !== (string) $row->original_currency ) {
				return $currency === $row->original_currency ? (float) $row->original_amount : $total;
			}
			$row_currency = '' !== (string) $row->currency ? $row->currency : $this->resolve_base_currency();
			// The row is rounded to the ledger's decimals: within one unit it is the same total.
			return $currency === $row_currency && abs( (float) $row->amount - $total ) >= pow( 10, -WOO_Wallet_Helper::get_ledger_decimals() ) ? (float) $row->amount : $total;
		}

		/**
		 * The order a full wallet payment belongs to: $order, or the one it was split or copied
		 * from. Names the refund lock, so all orders carrying the payment wait for each other.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order.
		 * @param object   $row   Wallet payment row.
		 * @return int Order id.
		 */
		private function get_payment_order_id( $order, $row ): int {
			$payment = $this->find_order_of_debit( (int) $row->transaction_id, true );
			return $payment && 'full' === $payment['kind'] ? $payment['order_id'] : $order->get_id();
		}

		/**
		 * What the wallet has refunded of a payment, whichever order it was refunded on.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order being refunded.
		 * @param object   $row   Wallet payment row.
		 * @return array{base: float, order: float, undone: bool}
		 */
		private function get_payment_refunded( $order, $row ): array {
			$done = get_wallet_transaction_meta( $row->transaction_id, '_order_payment_refunded' );
			if ( is_array( $done ) ) {
				return array(
					'base'   => (float) $done['base'],
					'order'  => (float) $done['order'],
					'undone' => ! empty( $done['undone'] ),
				);
			}
			// Refunded before 1.7.7: only the order knows.
			$owner_id = $this->get_payment_order_id( $order, $row );
			$owner    = $owner_id === $order->get_id() ? null : WOO_Wallet_Helper::get_order_for_update( $owner_id );
			return array(
				'base'   => $owner ? (float) $owner->get_meta( '_woo_wallet_refunded_base_total' ) : 0.0,
				'order'  => $owner ? (float) $owner->get_meta( '_woo_wallet_refunded_order_total' ) : 0.0,
				'undone' => false,
			);
		}

		/**
		 * Why a refund of $order cannot be credited to the wallet, or '' if it can.
		 * Asked before wc_create_refund(): once WooCommerce has saved a refund it has
		 * also restocked, changed the status and sent emails, which cannot be undone.
		 *
		 * @since 1.7.5
		 * @param WC_Order   $order  Order.
		 * @param float|null $amount Amount to refund now (order currency), or null to skip the share check.
		 * @return string
		 */
		public function refund_refusal_reason( $order, $amount = null ): string {
			if ( ! $order->get_customer_id() ) {
				// Guest order: no wallet to credit (and is_wallet_account_locked( 0 ) would
				// ask about the admin's own wallet).
				return __( 'This order has no customer account, so the refund cannot be credited to a wallet.', 'woo-wallet' );
			}
			if ( null !== $amount && ( ! is_finite( (float) $amount ) || (float) $amount <= 0 ) ) {
				return __( 'Enter a refund amount greater than zero.', 'woo-wallet' );
			}
			if ( is_wallet_account_locked( $order->get_customer_id() ) ) {
				return __( 'The customer\'s wallet is locked, so the refund cannot be credited to it.', 'woo-wallet' );
			}
			if ( 'wallet' === $order->get_payment_method( 'edit' ) && ! $this->is_wallet_paid_order( $order ) ) {
				// Wallet gateway but no debit recorded (e.g. a refused renewal completed by hand):
				// there is nothing to reverse, and crediting would pay out money never taken.
				return __( 'No wallet payment is recorded on this order, so the refund cannot be credited to the wallet. Refund it manually.', 'woo-wallet' );
			}
			if ( ! $this->is_wallet_paid_order( $order ) ) {
				return $this->accepts_currency( $order->get_currency( 'edit' ) ) ? '' : self::unpriceable_currency_message( $order->get_currency( 'edit' ) );
			}
			if ( $this->is_wallet_payment_deleted( $order ) ) {
				return __( 'The wallet payment of this order was deleted, so its amount is already back in the wallet.', 'woo-wallet' );
			}
			$row = $this->get_wallet_payment_row( $order );
			if ( ! $row ) {
				// The record of what was paid is gone: re-converting at today's rate is uncapped.
				return __( 'The wallet payment record of this order no longer exists, so the refund cannot be credited to the wallet. Refund it manually.', 'woo-wallet' );
			}
			$row_currency = '' !== (string) $row->currency ? $row->currency : $this->resolve_base_currency();
			if ( ! $this->accepts_currency( $row_currency ) ) {
				return self::unpriceable_currency_message( $row_currency );
			}
			if ( null !== $amount && $this->wallet_refund_share( $order, $row, (float) $amount )['base'] <= 0 ) {
				return __( 'The wallet payment of this order has already been refunded in full.', 'woo-wallet' );
			}
			return '';
		}

		/**
		 * Can a refund of $order be credited to the wallet at all?
		 *
		 * @since 1.7.5
		 * @param WC_Order   $order  Order.
		 * @param float|null $amount Amount to refund now, or null.
		 * @return bool
		 */
		public function can_refund_to_wallet( $order, $amount = null ): bool {
			return '' === $this->refund_refusal_reason( $order, $amount );
		}

		/**
		 * Credit a refund of $amount (order currency) to the customer's wallet.
		 *
		 * A wallet-paid order is reversed from its checkout debit, like partial payments:
		 * the base amount debited, pro rata, with running base + order-currency totals of
		 * what the wallet refunded, so the refunds of one order never add up to more than
		 * it took, at any later exchange rate and whatever was refunded manually (1.7.5;
		 * re-converting at today's rate turned 108 USD paid into 115 USD refunded). Other
		 * orders are credited in the order currency at today's rate, as before.
		 *
		 * @since 1.7.5
		 * @param WC_Order $order   Order (its WC refund row, if any, already saved).
		 * @param float    $amount  Amount refunded now, order currency.
		 * @param string   $details Transaction note.
		 * @return int|false Transaction id.
		 */
		public function refund_order_to_wallet( $order, float $amount, string $details ) {
			global $wpdb;
			if ( ! is_finite( $amount ) || $amount <= 0 ) {
				return false;
			}
			$row = $this->get_wallet_payment_row( $order );
			if ( ! $row ) {
				if ( 'wallet' === $order->get_payment_method( 'edit' ) || ! $order->get_customer_id() ) {
					return false; // No (usable) wallet payment, or a guest: see refund_refusal_reason().
				}
				return $this->credit( $order->get_customer_id(), $amount, $details, array( 'currency' => $order->get_currency( 'edit' ), 'order_id' => $order->get_order_number() ) );
			}
			$lock_name    = 'woo_wallet_order_refund_' . $this->get_payment_order_id( $order, $row );
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order->get_customer_id() );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== $got_lock && 1 !== $got_lock ) {
				return false;
			}
			try {
				$fresh = WOO_Wallet_Helper::get_order_for_update( $order->get_id() );
				$order = $fresh ? $fresh : $order;
				// Read again: the payment may have been deleted, row included, while this waited (1.7.7).
				$row = $this->get_wallet_payment_row( $order );
				if ( ! $row || $this->is_wallet_payment_deleted( $order ) ) {
					return false;
				}
				$share = $this->wallet_refund_share( $order, $row, $amount );
				if ( $share['base'] <= 0 ) {
					return false;
				}
				$row_currency   = '' !== (string) $row->currency ? $row->currency : $this->resolve_base_currency(); // Pre-1.6.4 rows: base.
				// For delete_transaction(): deleting this credit undoes the refund. From the hook, inside
				// the user lock: credit() sends emails before it returns, and the row is visible by then.
				$refund = array(
					'debit_id'         => (int) $row->transaction_id,
					'payment_order_id' => $this->get_payment_order_id( $order, $row ),
					'order_id'         => $order->get_id(),
					'base'             => $share['base'],
					'order'            => $amount,
				);
				$done   = array(
					'base'   => $share['done_base'] + $share['base'],
					'order'  => $share['done_order'] + $amount,
					'undone' => $share['undone'],
				);
				$link   = function ( $transaction_id, $user_id, $stored_amount, $type ) use ( &$link, $order, $row, $refund, $done ) {
					if ( 'credit' === $type && (int) $user_id === (int) $order->get_customer_id() ) {
						remove_action( 'woo_wallet_transaction_recorded', $link, PHP_INT_MIN );
						update_wallet_transaction_meta( $transaction_id, '_order_payment_refund', $refund, (int) $user_id );
						// Also here: a crash while the emails are sent must not leave the refund uncounted.
						update_wallet_transaction_meta( $row->transaction_id, '_order_payment_refunded', $done, (int) $row->user_id );
					}
				};
				add_action( 'woo_wallet_transaction_recorded', $link, PHP_INT_MIN, 4 );
				try {
					$transaction_id = $this->credit( $order->get_customer_id(), $share['base'], $details, array( 'currency' => $row_currency, 'order_id' => $order->get_order_number() ) );
				} finally {
					remove_action( 'woo_wallet_transaction_recorded', $link, PHP_INT_MIN );
				}
				if ( $transaction_id ) {
					$order->update_meta_data( '_woo_wallet_refunded_base_total', $done['base'] );
					$order->update_meta_data( '_woo_wallet_refunded_order_total', $done['order'] );
					WOO_Wallet_Helper::save_order_money_state( $order );
					// A debit from before 1.7.6 has no link to its order. Add it now (1.7.7): once the
					// order is paid another way, nothing else tells that this debit was refunded.
					$payment = $this->find_order_of_debit( (int) $row->transaction_id );
					if ( $payment && 'full' === $payment['kind'] && $payment['order_id'] === $order->get_id() && ! get_wallet_transaction_meta( $row->transaction_id, '_order_payment_order_id', 0 ) ) {
						update_wallet_transaction_meta( $row->transaction_id, '_order_payment_order_id', $order->get_id(), (int) $row->user_id );
					}
					$this->note_payment_not_fully_returned( $order, $row, $done );
				}
				return $transaction_id;
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}

		/**
		 * Tell staff when an order whose total was lowered after the wallet paid it is refunded
		 * in full, and part of the payment stays with the store.
		 *
		 * Never throws: the credit is made, and an exception would undo WooCommerce's refund.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order.
		 * @param object   $row   Wallet payment row.
		 * @param array    $done  Refunded of this payment so far: base, order.
		 * @return void
		 */
		private function note_payment_not_fully_returned( $order, $row, array $done ): void {
			try {
				$total    = (float) $order->get_total( 'edit' );
				$paid     = $this->get_wallet_paid_total( $order, $row );
				$refunded = max( $done['order'], (float) $order->get_total_refunded() );
				if ( $refunded + 1e-6 < $total || $total + 1e-6 >= $paid || (float) $row->amount - $done['base'] <= 1e-6 ) {
					return;
				}
				/* translators: 1: amount the wallet paid, 2: current order total */
				WOO_Wallet_Helper::add_wallet_order_note( $order, sprintf( __( 'The wallet paid %1$s, but the total of this order is now %2$s. Only the refunded amount was returned to the wallet. If the order was split, the rest belongs to the other order: refund it there. Otherwise, if the customer is owed the difference, credit their wallet by hand.', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $paid, $order ), WOO_Wallet_Helper::order_note_price( $total, $order ) ) );
			} catch ( Throwable $e ) {
				wc_get_logger()->error( sprintf( 'Order #%d: refund note not added (%s).', $order->get_id(), $e->getMessage() ), array( 'source' => 'woo-wallet' ) );
			}
		}

		/**
		 * Message for a write refused because the order currency cannot be priced.
		 *
		 * @since 1.7.5
		 * @param string $currency ISO code.
		 * @return string
		 */
		public static function unpriceable_currency_message( $currency ): string {
			/* translators: %s: currency code, e.g. JPY */
			return sprintf( __( 'TeraWallet has no exchange rate from %s to your store currency, so this cannot be recorded in the wallet. Add the currency back to your currency switcher, or handle it manually.', 'woo-wallet' ), strtoupper( (string) $currency ) );
		}

		/**
		 * Would debit( $user_id, $amount, [ 'currency' => $currency ] ) succeed right now?
		 *
		 * The checkout pre-checks must ask the ledger's question, in the ledger's unit.
		 * They used to compare the total with the balance converted to the active
		 * currency and floored for display, so a customer who topped up 10 KD was told
		 * "balance is low" for a 10 KD order the debit would accept (1.7.5).
		 *
		 * Advisory (no lock): the debit re-checks under its lock. Also honours balance
		 * filters (e.g. credit expiry), asked for the balance in the ledger currency,
		 * so expired-but-unswept credit stays unspendable at checkout as before.
		 *
		 * @since 1.7.5
		 * @param int    $user_id  User.
		 * @param float  $amount   Amount in $currency.
		 * @param string $currency ISO code; '' means the active storefront currency.
		 * @param bool   $honour_overdraft Apply `woo_wallet_disallow_negative_transaction` (overdraft
		 *                                stores). False = does the balance itself cover it — what
		 *                                gateway availability has always asked, so partial payment
		 *                                stays offered on overdraft stores.
		 * @return bool
		 */
		public function can_cover( $user_id, $amount, $currency = '', bool $honour_overdraft = true ): bool {
			global $wpdb;
			$user_id = absint( $user_id );
			if ( (float) $amount <= 0 ) {
				return true; // INF/NAN fall through: to_ledger_amount() marks them unpriceable.
			}
			if ( ! $user_id || is_wallet_account_locked( $user_id ) ) {
				return false;
			}
			$ledger = $this->to_ledger_amount( $amount, $currency );
			if ( ! $ledger['priceable'] ) {
				return false; // The debit would refuse it too.
			}
			if ( 'per_currency' === $this->get_currency_mode() ) {
				$raw = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0 AND currency=%s", $user_id, $ledger['currency'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			} else {
				$raw = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			// round( , 6 ): filters re-sum rows in PHP floats (9.999999999999998 for 10.00).
			$available = min( $raw, round( (float) apply_filters( 'woo_wallet_current_balance', $raw, $user_id, $ledger['currency'] ), 6 ) );
			$short     = ( $available <= 0 || $ledger['amount'] > $available );
			if ( ! $honour_overdraft ) {
				return ! $short;
			}
			return ! apply_filters( 'woo_wallet_disallow_negative_transaction', $short, $ledger['amount'], $available );
		}

		/**
		 * Currency mode for ledger reads/writes.
		 *
		 * Returns 'single_base' or 'per_currency'. Per-currency mode is gated by
		 * the `woo_wallet_enable_per_currency_mode` filter (default `false`)
		 * so PR2 can ship the storage schema and code paths without flipping
		 * semantics on existing sites. PR4 unhides the setting and flips the
		 * filter default.
		 *
		 * @return string
		 */
		public function get_currency_mode() {
			if ( ! apply_filters( 'woo_wallet_enable_per_currency_mode', false ) ) {
				return 'single_base';
			}
			$setting = woo_wallet()->settings_api->get_option( 'wallet_currency_mode', '_wallet_settings_general', 'single_base' );
			return 'per_currency' === $setting ? 'per_currency' : 'single_base';
		}

		/**
		 * Resolve the active storefront currency without crashing if the
		 * currency manager is somehow not loaded yet (e.g. during activation
		 * hooks before `init`).
		 *
		 * @return string ISO 4217 code.
		 */
		public function resolve_active_currency() {
			if ( class_exists( 'Woo_Wallet_Currency_Manager' ) ) {
				return Woo_Wallet_Currency_Manager::instance()->get_active_currency();
			}
			$base = get_option( 'woocommerce_currency' );
			return is_string( $base ) && '' !== $base ? strtoupper( $base ) : 'USD';
		}

		/**
		 * Resolve the shop base currency, with the same defensive fallback as
		 * `resolve_active_currency()`.
		 *
		 * @return string ISO 4217 code.
		 */
		private function resolve_base_currency() {
			if ( class_exists( 'Woo_Wallet_Currency_Manager' ) ) {
				return Woo_Wallet_Currency_Manager::instance()->get_base_currency();
			}
			$base = get_option( 'woocommerce_currency' );
			return is_string( $base ) && '' !== $base ? strtoupper( $base ) : 'USD';
		}

		/**
		 * Create wallet payment credit transaction
		 *
		 * @param int    $user_id user_id.
		 * @param float  $amount amount.
		 * @param string $details details.
		 * @param array  $args args.
		 * @return int transaction id
		 */
		public function credit( $user_id = '', $amount = 0, $details = '', $args = null ) {
			$this->set_user_id( $user_id );
			return $this->recode_transaction( $amount, 'credit', $details, $args );
		}

		/**
		 * Create wallet payment debit transaction
		 *
		 * @param int    $user_id user_id.
		 * @param float  $amount amount.
		 * @param string $details details.
		 * @param array  $args args.
		 * @return int transaction id
		 */
		public function debit( $user_id = '', $amount = 0, $details = '', $args = null ) {
			$this->set_user_id( $user_id );
			return $this->recode_transaction( $amount, 'debit', $details, $args );
		}

		/**
		 * Update the `details` note on an existing transaction row. Balance is
		 * untouched — this is admin-side metadata editing only. Emits the
		 * `woo_wallet_transaction_details_updated` hook so caches/integrations
		 * can react.
		 *
		 * @param int    $transaction_id Transaction id.
		 * @param string $details        New details text.
		 * @return bool|WP_Error
		 */
		public function update_transaction_details( $transaction_id, $details ) {
			global $wpdb;
			$transaction_id = absint( $transaction_id );
			if ( ! $transaction_id ) {
				return new WP_Error( 'woo_wallet_invalid_transaction', __( 'Invalid transaction id.', 'woo-wallet' ) );
			}
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT transaction_id, user_id, details FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE transaction_id = %d", $transaction_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! $row ) {
				return new WP_Error( 'woo_wallet_transaction_not_found', __( 'Transaction not found.', 'woo-wallet' ) );
			}
			if ( (string) $row->details !== (string) $details && false === get_wallet_transaction_meta( $transaction_id, '_original_details' ) ) {
				update_wallet_transaction_meta( $transaction_id, '_original_details', (string) $row->details, (int) $row->user_id );
			}
			$ok = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				"{$wpdb->base_prefix}woo_wallet_transactions",
				array( 'details' => (string) $details ),
				array( 'transaction_id' => $transaction_id ),
				array( '%s' ),
				array( '%d' )
			);
			if ( false === $ok ) {
				return new WP_Error( 'woo_wallet_update_failed', __( 'Could not update transaction details.', 'woo-wallet' ) );
			}
			do_action( 'woo_wallet_transaction_details_updated', $transaction_id, (int) $row->user_id, (string) $details );
			return true;
		}

		/**
		 * Soft-delete (sets `deleted=1`) or hard-delete a single transaction
		 * row. Atomic under the per-user GET_LOCK. Does NOT mutate balance —
		 * callers wanting balance preservation should use
		 * `woo_wallet_purge_user_transactions()` or follow up with their own
		 * credit/debit.
		 *
		 * @param int  $transaction_id Transaction id.
		 * @param bool $hard           True for permanent DELETE, false for soft.
		 * @return bool|WP_Error
		 */
		public function delete_transaction( $transaction_id, $hard = false ) {
			global $wpdb;
			$transaction_id = absint( $transaction_id );
			if ( ! $transaction_id ) {
				return new WP_Error( 'woo_wallet_invalid_transaction', __( 'Invalid transaction id.', 'woo-wallet' ) );
			}
			// Only names the lock; the row itself is read again inside it.
			$user_id = $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE transaction_id = %d", $transaction_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( null === $user_id ) {
				return new WP_Error( 'woo_wallet_transaction_not_found', __( 'Transaction not found.', 'woo-wallet' ) );
			}
			$user_id = (int) $user_id;

			$other_site = $this->get_other_site_refusal( $transaction_id );
			if ( $other_site ) {
				return $other_site;
			}

			// A debit that paid an order: take that order's refund lock first (refund lock, then
			// user lock, as every refund path does). Not waited for (1.7.7): whoever holds it is
			// returning this very debit, and deleting it afterwards would give the money back twice.
			// The same for the credit of such a refund.
			$payment     = $this->find_order_of_debit( $transaction_id ) ?? $this->find_payment_of_refund( $transaction_id );
			$refund_lock = $payment ? $payment['refund_lock'] : '';
			if ( $payment && '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $refund_lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return $this->order_being_refunded_error();
			}
			try {
				return $this->delete_transaction_locked( $transaction_id, $user_id, (bool) $hard, $payment );
			} finally {
				if ( $payment ) {
					$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $refund_lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
		}

		/**
		 * Why delete_transaction() would refuse this row because of the order it paid, or null.
		 *
		 * For callers that delete several rows and must not delete only some of them. Advisory:
		 * delete_transaction() checks again under the locks.
		 *
		 * @since 1.7.7
		 * @param int $transaction_id Transaction id.
		 * @return WP_Error|null
		 */
		public function get_delete_refusal( int $transaction_id ): ?WP_Error {
			global $wpdb;
			$other_site = $this->get_other_site_refusal( $transaction_id );
			if ( $other_site ) {
				return $other_site;
			}
			$payment = $this->find_order_of_debit( $transaction_id ) ?? $this->find_payment_of_refund( $transaction_id );
			if ( ! $payment ) {
				return $this->get_clawback_refusal( $transaction_id );
			}
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $payment['refund_lock'] ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return $this->order_being_refunded_error();
			}
			return $this->get_payment_refusal( $payment, $transaction_id );
		}

		/**
		 * Refusal: the order moved on, so deleting its debit, or the credit of its refund, would
		 * return or charge the money twice.
		 *
		 * @since 1.7.7
		 * @param array $payment        find_order_of_debit() or find_payment_of_refund().
		 * @param int   $transaction_id Transaction id.
		 * @return WP_Error|null
		 */
		private function get_payment_refusal( array $payment, int $transaction_id ): ?WP_Error {
			if ( 'refund' !== $payment['kind'] ) {
				return $this->is_order_debit_returned( $payment, $transaction_id ) ? $this->debit_already_returned_error( $payment['order_id'] ) : null;
			}
			if ( ! empty( $payment['refund']['unclear'] ) ) {
				/* translators: %d: order id */
				return new WP_Error( 'woo_wallet_refund_unclear', sprintf( __( 'This may be the credit of a wallet refund of order #%d, but another credit or order matches as well. To take the money back, debit the customer instead.', 'woo-wallet' ), $payment['order_id'] ) );
			}
			$order = $payment['order_gone'] ? null : WOO_Wallet_Helper::get_order_for_update( $payment['order_id'] );
			// The gateway too: cash on delivery leaves the old transaction id on the order.
			if ( ! $order || ( $this->is_wallet_paid_order( $order ) && absint( $order->get_transaction_id( 'edit' ) ) === $payment['refund']['debit_id'] ) ) {
				return null;
			}
			/* translators: %d: order id */
			return new WP_Error( 'woo_wallet_order_paid_again', sprintf( __( 'This credit refunded an earlier wallet payment of order #%d, and the order has another payment or payment method now. Deleting it could charge the customer twice.', 'woo-wallet' ), $payment['order_id'] ) );
		}

		/**
		 * Refusal: the debit took back the cashback of a cancelled order. Reopening the order
		 * credits the cashback again, so without the debit the customer would have it twice.
		 *
		 * @since 1.7.7
		 * @param int $transaction_id Transaction id.
		 * @return WP_Error|null
		 */
		private function get_clawback_refusal( int $transaction_id ): ?WP_Error {
			$cancel = get_wallet_transaction_meta( $transaction_id, '_cashback_cancel_order' );
			$row    = is_array( $cancel ) ? get_wallet_transaction( $transaction_id ) : null;
			if ( ! $row || (int) $row->deleted || ( is_multisite() && (int) $row->blog_id !== get_current_blog_id() ) || ! wc_get_order( $cancel['order_id'] ) ) {
				return null;
			}
			$live = array_filter(
				$cancel['credits'],
				function ( $id ) {
					$credit = get_wallet_transaction( $id );
					return $credit && 'credit' === $credit->type && ! (int) $credit->deleted; // Adjustments can be debits.
				}
			);
			if ( ! $live ) {
				return null; // The cashback itself was deleted: this debit takes back nothing.
			}
			/* translators: %d: order id */
			return new WP_Error( 'woo_wallet_cashback_taken_back', sprintf( __( 'This transaction took back the cashback of cancelled order #%d. The cashback is credited again if the order is reopened, so the customer could get it twice. To give it back, reopen the order.', 'woo-wallet' ), $cancel['order_id'] ) );
		}

		/**
		 * The wallet payment that a live credit refunded (full payments only).
		 *
		 * @since 1.7.7
		 * @param int $transaction_id Transaction id.
		 * @return array{kind: string, order_id: int, refund_lock: string, order_gone: bool, refund: array}|null
		 */
		private function find_payment_of_refund( int $transaction_id ): ?array {
			$row = get_wallet_transaction( $transaction_id );
			if ( ! $row || 'credit' !== $row->type || (int) $row->deleted ) {
				return null;
			}
			$refund = get_wallet_transaction_meta( $transaction_id, '_order_payment_refund' );
			$refund = is_array( $refund ) ? $refund : $this->find_payment_of_unlinked_refund( $row );
			if ( ! $refund ) {
				return null;
			}
			return array(
				'kind'        => 'refund',
				'order_id'    => (int) $refund['order_id'],
				'refund_lock' => 'woo_wallet_order_refund_' . $refund['payment_order_id'],
				'order_gone'  => is_multisite() && (int) $row->blog_id !== get_current_blog_id(),
				'refund'      => $refund,
			);
		}

		/**
		 * The wallet payment refunded by a credit from before 1.7.7, which has no link to it.
		 *
		 * Found by the description: the default text with the order number, or the reason of a
		 * WooCommerce refund of the same amount made at about the same time.
		 *
		 * @since 1.7.7
		 * @param object $row Credit row.
		 * @return array|null As stored in _order_payment_refund. debit_id 0: the order has another payment now.
		 *                    unclear: more than one credit or order fits.
		 */
		private function find_payment_of_unlinked_refund( $row ): ?array {
			if ( 'other' !== $row->category || ! (int) $row->user_id || (int) $row->blog_id !== get_current_blog_id() ) {
				return null;
			}
			$credited_at = strtotime( get_gmt_from_date( $row->date ) . ' UTC' ); // The row has the site's local time.
			$details     = $this->get_original_details( $row );
			$unit        = 2 * pow( 10, -WOO_Wallet_Helper::get_ledger_decimals() ); // Earlier partial refunds were rounded down.
			$linked      = $this->get_linked_refunds( (int) $row->user_id );
			$found       = array();
			foreach ( WOO_Wallet_Helper::get_wallet_refunded_order_ids( (int) $row->user_id ) as $order_id ) {
				$order = wc_get_order( $order_id );
				if ( ! $order || 'shop_order' !== $order->get_type() ) {
					continue;
				}
				$debit = $this->is_wallet_paid_order( $order ) ? get_wallet_transaction( absint( $order->get_transaction_id( 'edit' ) ) ) : null;
				$debit = $debit && 'debit' === $debit->type && (int) $debit->transaction_id < (int) $row->transaction_id ? $debit : null;
				// Refunds of this payment whose own credit is known: this credit is not one of them.
				$known = array();
				foreach ( $debit ? $linked : array() as $refund ) {
					if ( (int) $refund['debit_id'] === (int) $debit->transaction_id ) {
						$known[] = $refund;
					}
				}
				$left = 0.0;
				if ( $debit ) {
					// The payment's own counter first: orders split from this one refund it too.
					$done = get_wallet_transaction_meta( $debit->transaction_id, '_order_payment_refunded' );
					$left = (float) ( is_array( $done ) ? $done['base'] : $order->get_meta( '_woo_wallet_refunded_base_total' ) ) - array_sum( array_column( $known, 'base' ) );
					if ( $left + 1e-6 < (float) $row->amount ) {
						continue; // Its refunds do not include this credit.
					}
				}
				$paid    = $debit ? $this->get_wallet_paid_total( $order, $debit ) : 0.0;
				$match   = array(
					'debit_id'         => $debit ? (int) $debit->transaction_id : 0,
					'payment_order_id' => $debit ? $this->get_payment_order_id( $order, $debit ) : $order->get_id(),
					'order_id'         => $order->get_id(),
					'base'             => (float) $row->amount,
					'order'            => $debit && (float) $debit->amount > 0 ? $paid * (float) $row->amount / (float) $debit->amount : 0.0,
				);
				$refunds = $order->get_refunds();
				// Refunds of this amount. Not any other: that is a credit by hand with the same text.
				$same = array_filter(
					$refunds,
					function ( $refund ) use ( $row, $debit, $paid, $unit ) {
						return $paid <= 0 || abs( (float) $debit->amount * (float) $refund->get_amount() / $paid - (float) $row->amount ) <= $unit;
					}
				);
				if ( __( 'Wallet refund #', 'woo-wallet' ) . $order->get_order_number() === $details ) {
					if ( $refunds && ! $same ) {
						continue;
					}
					$match['order'] = $same ? (float) reset( $same )->get_amount() : $match['order'];
					// One credit per refund. More of them: one was made by hand, and nothing tells which.
					$known_same       = array_filter(
						$known,
						function ( $refund ) use ( $row, $order, $unit ) {
							return (int) $refund['order_id'] === $order->get_id() && abs( (float) $refund['base'] - (float) $row->amount ) <= $unit;
						}
					);
					$slots            = $refunds ? count( $same ) - count( $known_same ) : 1; // No refund: staff deleted it first.
					$credits          = $debit ? $this->count_unlinked_refund_credits( $row, $details, (int) $debit->transaction_id, $unit ) : 0;
					$match['unclear'] = $credits > $slots || $credits * ( (float) $row->amount - $unit ) > $left;
					return $match;
				}
				foreach ( $same as $refund ) {
					$created = $refund->get_date_created();
					$gap     = $created && '' !== $refund->get_reason() && $refund->get_reason() === $details ? $credited_at - $created->getTimestamp() : PHP_INT_MAX;
					// The refund is made first, then emails are sent, then its credit is made.
					if ( $gap >= -1 && $gap < 15 * MINUTE_IN_SECONDS ) {
						$match['order'] = (float) $refund->get_amount();
						$found[]        = $match;
						break;
					}
				}
			}
			if ( ! $found ) {
				return null;
			}
			$found[0]['unclear'] = count( $found ) > 1; // Two orders refunded at about the same time.
			return $found[0];
		}

		/**
		 * The description a transaction was made with, also after staff edited it: payments and
		 * refunds from older versions are matched to their order by it.
		 *
		 * @since 1.7.7
		 * @param object $row Ledger row.
		 * @return string
		 */
		private function get_original_details( $row ): string {
			return (string) get_wallet_transaction_meta( $row->transaction_id, '_original_details', $row->details );
		}

		/**
		 * Refunds of wallet payments that a live credit of this customer is linked to.
		 *
		 * @since 1.7.7
		 * @param int $user_id Customer.
		 * @return array[] As stored in _order_payment_refund.
		 */
		private function get_linked_refunds( int $user_id ): array {
			global $wpdb;
			$refunds = $wpdb->get_col( $wpdb->prepare( "SELECT m.meta_value FROM {$wpdb->base_prefix}woo_wallet_transactions t INNER JOIN {$wpdb->base_prefix}woo_wallet_transaction_meta m ON m.transaction_id = t.transaction_id AND m.meta_key = '_order_payment_refund' WHERE t.user_id = %d AND t.type = 'credit' AND t.deleted = 0", $user_id ) ); // phpcs:ignore WordPress.DB
			return array_filter( array_map( 'maybe_unserialize', $refunds ), 'is_array' );
		}

		/**
		 * Live credits like this one, itself included, that are not linked to a refund.
		 *
		 * @since 1.7.7
		 * @param object $row      Credit row.
		 * @param string $details  Its description.
		 * @param int    $debit_id Wallet payment: only credits made after it.
		 * @param float  $unit     Amount difference to ignore.
		 * @return int
		 */
		private function count_unlinked_refund_credits( $row, string $details, int $debit_id, float $unit ): int {
			global $wpdb;
			return 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->base_prefix}woo_wallet_transactions t LEFT JOIN {$wpdb->base_prefix}woo_wallet_transaction_meta m ON m.transaction_id = t.transaction_id AND m.meta_key = '_order_payment_refund' LEFT JOIN {$wpdb->base_prefix}woo_wallet_transaction_meta d ON d.transaction_id = t.transaction_id AND d.meta_key = '_original_details' WHERE t.user_id = %d AND t.blog_id = %d AND t.type = 'credit' AND t.category = 'other' AND t.deleted = 0 AND t.transaction_id > %d AND t.transaction_id <> %d AND COALESCE(d.meta_value, t.details) = %s AND ABS(t.amount - %f) <= %f AND m.meta_id IS NULL", $row->user_id, $row->blog_id, $debit_id, $row->transaction_id, $details, $row->amount, $unit ) ); // phpcs:ignore WordPress.DB
		}

		/**
		 * The credit of a refund was deleted: the store holds that part of the payment again. Take it
		 * off the refund counters, or a reopened order is charged a second time.
		 *
		 * Caller holds the refund lock of the payment.
		 *
		 * @since 1.7.7
		 * @param array $payment find_payment_of_refund().
		 * @return void
		 */
		private function undo_payment_refund( array $payment ): void {
			$refund = $payment['refund'];
			$left   = function ( $done, $part ) {
				return max( 0.0, round( (float) $done - (float) $part, 8 ) );
			};
			$debit  = get_wallet_transaction( $refund['debit_id'] );
			$done   = get_wallet_transaction_meta( $refund['debit_id'], '_order_payment_refunded' );
			if ( $debit && is_array( $done ) ) {
				$done = array(
					'base'   => $left( $done['base'], $refund['base'] ),
					'order'  => $left( $done['order'], $refund['order'] ),
					'undone' => true,
				);
				update_wallet_transaction_meta( $refund['debit_id'], '_order_payment_refunded', $done, (int) $debit->user_id );
			}
			$error = 'not saved';
			try {
				$order = $payment['order_gone'] ? null : WOO_Wallet_Helper::get_order_for_update( $payment['order_id'] );
				if ( ! $order ) {
					return;
				}
				$base = $left( $order->get_meta( '_woo_wallet_refunded_base_total' ), $refund['base'] );
				$order->update_meta_data( '_woo_wallet_refunded_base_total', $base );
				$order->update_meta_data( '_woo_wallet_refunded_order_total', $left( $order->get_meta( '_woo_wallet_refunded_order_total' ), $refund['order'] ) );
				$order->save_meta_data(); // Meta only: see mark_order_debit_deleted().
				$order = WOO_Wallet_Helper::get_order_for_update( $payment['order_id'] );
				if ( $order && abs( (float) $order->get_meta( '_woo_wallet_refunded_base_total' ) - $base ) < 1e-6 ) {
					return;
				}
			} catch ( Throwable $e ) {
				$error = $e->getMessage();
			}
			wc_get_logger()->error( sprintf( 'Order #%d: could not record that a wallet refund was deleted (%s). Check the order before refunding it again.', $payment['order_id'], $error ), array( 'source' => 'woo-wallet' ) );
		}

		/**
		 * Refusal: the debit paid, or the credit refunded, an order of another site of the network. The sites share the
		 * ledger but not the orders, and order ids repeat, so only that site can check whether the
		 * money went back and record the delete on the order.
		 *
		 * @since 1.7.7
		 * @param int $transaction_id Transaction id.
		 * @return WP_Error|null Null when it may be deleted here, also when that site no longer exists.
		 */
		private function get_other_site_refusal( int $transaction_id ): ?WP_Error {
			$row = is_multisite() ? get_wallet_transaction( $transaction_id ) : null;
			if ( ! $row || (int) $row->deleted || (int) $row->blog_id === get_current_blog_id() ) {
				return null;
			}
			$site = get_site( (int) $row->blog_id );
			// Without a link (before 1.7.6): by category, or by the order number in the description.
			$paid_order = 'debit' !== $row->type ? get_wallet_transaction_meta( $transaction_id, '_order_payment_refund' )
				: in_array( $row->category, array( 'purchase', 'partial_payment' ), true )
				|| get_wallet_transaction_meta( $transaction_id, '_cashback_cancel_order' )
				|| ( 'other' === $row->category && preg_match( '/#\S*\d/', $this->get_original_details( $row ) ) )
				|| get_wallet_transaction_meta( $transaction_id, '_partial_payment_order_id', 0 )
				|| get_wallet_transaction_meta( $transaction_id, '_order_payment_order_id', 0 )
				|| get_wallet_transaction_meta( $transaction_id, '_partial_payment_returned', 0 );
			if ( ! $site || ! $paid_order ) {
				return null;
			}
			/* translators: 1: site name, 2: site address */
			return new WP_Error( 'woo_wallet_other_site', sprintf( __( 'This transaction belongs to an order on another site of this network: %1$s (%2$s). Delete it there, where the order can be checked.', 'woo-wallet' ), $site->blogname, $site->home ) );
		}

		/**
		 * Refusal: another request holds the refund lock of the order.
		 *
		 * @since 1.7.7
		 * @return WP_Error
		 */
		private function order_being_refunded_error(): WP_Error {
			return new WP_Error( 'woo_wallet_lock_timeout', __( 'The order paid with this transaction is being refunded or cancelled right now. Check the order before you delete the transaction.', 'woo-wallet' ) );
		}

		/**
		 * Refusal: the debit's money already went back.
		 *
		 * @since 1.7.7
		 * @param int $order_id Order id.
		 * @return WP_Error
		 */
		private function debit_already_returned_error( int $order_id ): WP_Error {
			/* translators: %d: order id */
			return new WP_Error( 'woo_wallet_debit_already_returned', sprintf( __( 'This wallet payment was already refunded, in full or in part, or replaced on order #%d. Deleting it would give the customer the money twice.', 'woo-wallet' ), $order_id ) );
		}

		/**
		 * The order a live debit paid, in part (partial payment) or in full (wallet gateway).
		 *
		 * @since 1.7.7
		 * @param int  $transaction_id  Transaction id.
		 * @param bool $include_deleted Also a deleted row ("Delete log" keeps the money out).
		 * @return array{kind: string, order_id: int, refund_lock: string, order_gone?: bool}|null kind is partial|full.
		 *               order_gone: of a site that no longer exists; an order with this id here is another one. Null for any other
		 *               row, and when the order of a payment from before 1.7.6 (no link) is not found.
		 */
		private function find_order_of_debit( int $transaction_id, bool $include_deleted = false ): ?array {
			$row = get_wallet_transaction( $transaction_id );
			if ( ! $row || 'debit' !== $row->type || ( (int) $row->deleted && ! $include_deleted ) ) {
				return null;
			}
			$order_gone = is_multisite() && (int) $row->blog_id !== get_current_blog_id();
			foreach ( array( 'partial' => '_partial_payment_order_id', 'full' => '_order_payment_order_id' ) as $kind => $key ) {
				$order_id = absint( get_wallet_transaction_meta( $transaction_id, $key, 0 ) );
				if ( $order_id ) {
					return array(
						'kind'        => $kind,
						'order_id'    => $order_id,
						'refund_lock' => ( 'partial' === $kind ? 'woo_wallet_refund_partial_' : 'woo_wallet_order_refund_' ) . $order_id,
						'order_gone'  => $order_gone,
					);
				}
			}
			// Payments from before 1.7.6 have no link: the order carries the debit's id.
			// 'other' is what rows from before the category column (1.6.3) may still hold.
			if ( ! in_array( $row->category, array( 'purchase', 'partial_payment', 'other' ), true ) ) {
				return null;
			}
			$partial_id = $this->find_order_of_unlinked_partial_debit( $row );
			if ( $partial_id ) {
				return array(
					'kind'        => 'partial',
					'order_id'    => $partial_id,
					'refund_lock' => 'woo_wallet_refund_partial_' . $partial_id,
					'order_gone'  => $order_gone,
				);
			}
			if ( $order_gone ) {
				return null; // The look-ups below search this site's orders.
			}
			// Also for category partial_payment: 1.6.3 stored full payments with it.
			$ids = wc_get_orders(
				array(
					'type'           => 'shop_order',
					'status'         => 'any',
					'payment_method' => 'wallet',
					'transaction_id' => (string) $transaction_id,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'limit'          => 1, // The oldest: later ones are copies.
					'return'         => 'ids',
				)
			);
			if ( $ids ) {
				return array(
					'kind'        => 'full',
					'order_id'    => absint( $ids[0] ),
					'refund_lock' => 'woo_wallet_order_refund_' . absint( $ids[0] ),
				);
			}
			// Last: an order that has another customer now.
			$partial_id = 'partial_payment' === $row->category ? $this->find_order_of_unlinked_partial_debit( $row, true ) : 0;
			return ! $partial_id ? null : array(
				'kind'        => 'partial',
				'order_id'    => $partial_id,
				'refund_lock' => 'woo_wallet_refund_partial_' . $partial_id,
			);
		}

		/**
		 * The order of a partial payment debited before 1.7.6, which has no link to it.
		 *
		 * @since 1.7.7
		 * @param object $row          Debit row.
		 * @param bool   $any_customer Also an order of another customer.
		 * @return int Order id, 0 when none is found.
		 */
		private function find_order_of_unlinked_partial_debit( $row, bool $any_customer = false ): int {
			$transaction_id = (int) $row->transaction_id;
			$returned       = absint( get_wallet_transaction_meta( $transaction_id, '_partial_payment_returned', 0 ) );
			if ( $returned ) {
				return $returned; // Also once the order is deleted.
			}
			if ( (int) $row->blog_id !== get_current_blog_id() ) {
				return 0; // On multisite the ledger is shared, the orders are not.
			}
			// The order still holds the debit's id. Ids start again after the wallet tables were
			// emptied, so an order of another customer is the last choice. "1" is no id: the first versions
			// stored it for every part-paid order.
			foreach ( $transaction_id > 1 ? WOO_Wallet_Helper::get_order_ids_by_meta( '_partial_pay_through_wallet_compleate', (string) $transaction_id ) : array() as $id ) {
				$order = wc_get_order( $id );
				if ( ! $order || 'shop_order' !== $order->get_type() || WOO_Wallet_Helper::is_order_newer_than_transaction( $order, $row ) ) {
					continue; // An order made after the debit is a copy.
				}
				if ( $any_customer || (int) $order->get_customer_id() === (int) $row->user_id ) {
					return $id;
				}
			}
			// A cancel took the id off the order. Its number is in the description of the debit.
			$order = preg_match( '/#(\d+)\s*$/', $this->get_original_details( $row ), $match ) ? wc_get_order( absint( $match[1] ) ) : false;
			if ( ! $order || 'shop_order' !== $order->get_type() || (int) $order->get_customer_id() !== (int) $row->user_id
				|| ! $order->get_meta( '_woo_wallet_partial_payment_refunded' )
				|| absint( $order->get_transaction_id( 'edit' ) ) === $transaction_id // Paid in full with this debit later.
				|| WOO_Wallet_Helper::is_order_newer_than_transaction( $order, $row ) ) {
				return 0;
			}
			// Another debit that only names the order. Not asked for category partial_payment: an order
			// debited again after a reopen holds the amount of the second debit.
			$base = (float) $order->get_meta( '_partial_payment_base_amount' );
			if ( 'partial_payment' !== $row->category && $base > 0 && $order->get_meta( '_partial_payment_base_currency' ) === $row->currency && abs( $base - (float) $row->amount ) > 1e-6 ) {
				return 0;
			}
			return $order->get_id();
		}

		/**
		 * Delete one row under the user lock. Only for delete_transaction(), which holds the
		 * refund lock of the order the row is bound to.
		 *
		 * @since 1.7.7
		 * @param int  $transaction_id Transaction id.
		 * @param int  $user_id        Owner of the row.
		 * @param bool $hard           True for permanent DELETE, false for soft.
		 * @param array|null $payment  find_order_of_debit() or find_payment_of_refund(), whose refund lock is held.
		 * @return bool|WP_Error
		 */
		private function delete_transaction_locked( int $transaction_id, int $user_id, bool $hard, ?array $payment ) {
			global $wpdb;
			$lock_name    = 'woo_wallet_lock_user_' . $user_id;
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $user_id );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( '1' !== $got_lock && 1 !== $got_lock ) {
				return new WP_Error( 'woo_wallet_lock_timeout', __( 'Could not acquire wallet lock.', 'woo-wallet' ) );
			}
			try {
				// Inside the lock (1.7.7): a purge that finished during the wait soft-deletes the row
				// but keeps the money out, so a stale "live" row would mark the debit as returned.
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT type, deleted FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE transaction_id = %d", $transaction_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( ! $row ) {
					return new WP_Error( 'woo_wallet_transaction_not_found', __( 'Transaction not found.', 'woo-wallet' ) );
				}
				if ( (int) $row->deleted ) {
					$payment = null; // No longer live (purged during the wait): deleting it moves no money.
				} elseif ( ! $payment && ( get_wallet_transaction_meta( $transaction_id, '_partial_payment_order_id', 0 ) || get_wallet_transaction_meta( $transaction_id, '_order_payment_order_id', 0 ) || get_wallet_transaction_meta( $transaction_id, '_partial_payment_returned', 0 ) || get_wallet_transaction_meta( $transaction_id, '_order_payment_refund' ) ) ) {
					// Returned, or linked to its order after the look-up above, so its refund lock is not held.
					return new WP_Error( 'woo_wallet_lock_timeout', __( 'Could not acquire wallet lock.', 'woo-wallet' ) );
				}
				$refusal = $payment ? $this->get_payment_refusal( $payment, $transaction_id ) : $this->get_clawback_refusal( $transaction_id );
				if ( $refusal ) {
					return $refusal;
				}
				if ( $hard ) {
					$done = $wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transactions", array( 'transaction_id' => $transaction_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $transaction_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				} else {
					$done = $wpdb->update( "{$wpdb->base_prefix}woo_wallet_transactions", array( 'deleted' => 1 ), array( 'transaction_id' => $transaction_id ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
				if ( function_exists( 'clear_woo_wallet_cache' ) ) {
					clear_woo_wallet_cache( $user_id );
				}
				if ( $done && $payment && 'refund' === $payment['kind'] ) {
					$this->undo_payment_refund( $payment );
				} elseif ( $done && $payment ) {
					if ( 'full' === $payment['kind'] && ! $hard ) { // A hard delete leaves no row to refund.
						update_wallet_transaction_meta( $transaction_id, '_order_payment_deleted', 1, $user_id );
					}
					$this->mark_order_debit_deleted( $payment, $transaction_id );
				}
				do_action( 'woo_wallet_transaction_deleted', $transaction_id, $user_id, (bool) $hard );
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			return true;
		}

		/**
		 * Credit a top-up that wallet_credit_purchase() held until Completed.
		 * Hooked only when `wallet_credit_purchase_order_status` leaves out Completed.
		 *
		 * @since 1.7.3
		 * @param int $order_id order_id.
		 * @return void
		 */
		public function credit_held_topup( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order && $order->get_meta( '_wc_wallet_topup_awaiting_completion' ) ) {
				$this->wallet_credit_purchase( $order_id );
			}
		}

		/**
		 * Credit wallet balance through order payment
		 *
		 * @param int $order_id order_id.
		 * @return void
		 */
		public function wallet_credit_purchase( $order_id ) {
			global $wpdb;
			$order          = WOO_Wallet_Helper::get_order_for_update( $order_id ); // Without records copied from another order (1.7.7).
			$wallet_product = get_wallet_rechargeable_product();
			$charge_amount  = 0;
			if ( ! $order || ! $wallet_product ) {
				return;
			}
			if ( ! is_wallet_rechargeable_order( $order ) ) {
				return;
			}

			// Reopened after reverse_topup() took the top-up back: no automatic re-credit.
			if ( $order->get_meta( '_wc_wallet_topup_reversal_closed' ) ) {
				$order->delete_meta_data( '_wc_wallet_topup_reversal_closed' );
				WOO_Wallet_Helper::add_wallet_order_note( $order, __( 'Wallet top-up was taken back when this order was refunded or cancelled. It is not credited again automatically; credit the customer\'s wallet by hand if needed.', 'woo-wallet' ) );
				$order->save();
				return;
			}

			// Cash on delivery is collected later, so these top-ups are credited
			// only once the admin marks the order Completed.
			$credit_on_completed = (array) apply_filters( 'woo_wallet_topup_credit_on_completed_gateways', array( 'cod' ), $order );
			if ( in_array( $order->get_payment_method(), $credit_on_completed, true ) && ! $order->has_status( 'completed' ) && ! $order->get_meta( '_wc_wallet_purchase_credited' ) ) {
				if ( ! $order->get_meta( '_wc_wallet_topup_awaiting_completion' ) ) {
					WOO_Wallet_Helper::update_order_meta_data( $order, '_wc_wallet_topup_awaiting_completion', true );
					WOO_Wallet_Helper::add_wallet_order_note( $order, __( 'Wallet top-up not credited yet: cash on delivery. It will be credited when you mark this order Completed after you receive the payment.', 'woo-wallet' ) );
				}
				return;
			}

			// Serialize concurrent IPN deliveries for the same order. Without this, two webhooks
			// arriving inside the meta read→write window both pass the `_wc_wallet_purchase_credited`
			// guard and credit the wallet twice. The lock is released in the `finally` block so a
			// fatal mid-flow does not strand the order.
			$lock_name    = 'woo_wallet_credit_purchase_' . absint( $order_id );
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order->get_customer_id() );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== $got_lock && 1 !== $got_lock ) {
				return;
			}

			try {
				// Re-read the order inside the lock so we observe any meta the prior holder wrote.
				// Not wc_get_order(): it returns the copy cached before the wait, without the
				// marker, and the top-up would be credited twice (1.7.6).
				$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( ! $order || $order->get_meta( '_wc_wallet_purchase_credited' ) ) {
					return;
				}
				// Credit the amount the customer typed. Coupons are refused on top-ups
				// unless the store opts in (allow_coupons_on_topup) — the guard against
				// coupon-minted credit (CVE-2026-16538) — and an opted-in store accepts
				// the discount as free credit. Orders from before 1.7.2 keep their
				// original post-discount, pre-tax rule; see the helper.
				$collected       = WOO_Wallet_Helper::get_topup_credit_amount( $order, $wallet_product->get_id() );
				$recharge_amount = apply_filters( 'woo_wallet_credit_purchase_amount', $collected, $order_id );
				// Before the charge: a fixed charge that cannot be converted must not decide the amount.
				if ( $recharge_amount > 0 && $this->is_unpriceable_inflow( $order ) ) {
					// Not marked credited: retried on the next paid transition once the rate is back.
					WOO_Wallet_Helper::add_wallet_order_note( $order, self::unpriceable_currency_message( $order->get_currency( 'edit' ) ) );
					return;
				}
				if ( 'on' === woo_wallet()->settings_api->get_option( 'is_enable_gateway_charge', '_wallet_settings_general', 'off' ) ) {
					$charge_amount = woo_wallet()->settings_api->get_option( 'charge_amount_' . $order->get_payment_method(), '_wallet_settings_general', 0 );
					if ( 'percent' === woo_wallet()->settings_api->get_option( 'gateway_charge_type', '_wallet_settings_general', 'percent' ) ) {
						$recharge_amount -= $recharge_amount * ( $charge_amount / 100 );
					} else {
						// The setting is in the store currency, the top-up in the order's (1.7.7).
						$charge_amount    = Woo_Wallet_Currency_Manager::instance()->convert( (float) $charge_amount, $this->resolve_base_currency(), $order->get_currency( 'edit' ) );
						$recharge_amount -= $charge_amount;
					}
					WOO_Wallet_Helper::update_order_meta_data( $order, '_wc_wallet_purchase_gateway_charge', $charge_amount );
				}

				// A top-up fully consumed by a coupon or by a fixed gateway charge leaves
				// nothing to credit. Mark the order credited so the next paid-status
				// transition does not retry, and skip the empty ledger row and its email.
				if ( $recharge_amount <= 0 ) {
					WOO_Wallet_Helper::update_order_meta_data( $order, '_wc_wallet_purchase_credited', true );
					WOO_Wallet_Helper::add_wallet_order_note( $order, __( 'Top-up collected no wallet value; nothing credited.', 'woo-wallet' ) );
					return;
				}
				$transaction_id = $this->credit(
					$order->get_customer_id(),
					$recharge_amount,
					__( 'Wallet credit through purchase #', 'woo-wallet' ) . $order->get_order_number(),
					array(
						'for'      => 'credit_purchase',
						'category' => 'topup',
						'currency' => $order->get_currency( 'edit' ),
						'order_id' => $order->get_order_number(),
						'on_saved' => function ( $transaction_id ) use ( $order ) {
							WOO_Wallet_Helper::update_order_meta_data( $order, '_wc_wallet_purchase_credited', true, false );
							// What a later refund is a share of, also once the order total was edited (1.7.7).
							WOO_Wallet_Helper::update_order_meta_data( $order, '_wc_wallet_topup_paid_total', $order->get_total( 'edit' ), false );
							WOO_Wallet_Helper::update_order_meta_data( $order, '_wallet_payment_transaction_id', $transaction_id, false );
							WOO_Wallet_Helper::save_order_money_state( $order );
						},
					)
				);
				if ( $transaction_id ) {
					update_wallet_transaction_meta( $transaction_id, '_wc_wallet_purchase_gateway_charge', $charge_amount, $order->get_customer_id() );
					do_action( 'woo_wallet_credit_purchase_completed', $transaction_id, $order );
				}
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}

		/**
		 * Take a refund's share of a credited top-up back from the wallet.
		 * Hooks `woocommerce_order_refunded`.
		 *
		 * @since 1.7.4
		 * @param int $order_id  Order id.
		 * @param int $refund_id Refund id.
		 * @return void
		 */
		public function reverse_topup_on_refund( $order_id, $refund_id ) {
			$this->reverse_topup( $order_id, absint( $refund_id ) );
		}

		/**
		 * Take whatever is left of a credited top-up back from the wallet.
		 * Hooks `woocommerce_order_status_cancelled` and `woocommerce_order_status_refunded`.
		 *
		 * @since 1.7.4
		 * @param int $order_id Order id.
		 * @return void
		 */
		public function reverse_topup_on_status( $order_id ) {
			$this->reverse_topup( $order_id, 0 );
		}

		/**
		 * Debit a credited top-up when its order is refunded or cancelled.
		 *
		 * Works from the credit's ledger row (stored amount + currency), so the
		 * reversal never re-converts at today's rate. A refund takes its share
		 * (refund ÷ order total); a cancel, a Refunded status or the refund that
		 * completes the order total takes whatever is left. When the total was lowered
		 * after the credit, the share is of the total that was paid, and only a cancel
		 * takes more than was refunded (1.7.7). What was handled is
		 * kept in `_wc_wallet_topup_reversed_amount` (debited) and
		 * `_wc_wallet_topup_reversal_shortfall` (already spent, never retried),
		 * so the same money is never taken twice. The wallet never goes below 0.
		 *
		 * @since 1.7.4
		 * @param int $order_id  Order id.
		 * @param int $refund_id Refund id, 0 to take whatever is left.
		 * @return void
		 */
		private function reverse_topup( $order_id, $refund_id ) {
			global $wpdb;
			$order = WOO_Wallet_Helper::get_order_for_update( $order_id ); // Without records copied from another order (1.7.7).
			if ( ! $order || ! is_wallet_rechargeable_order( $order ) || ! $order->get_meta( '_wc_wallet_purchase_credited' ) ) {
				return;
			}
			/**
			 * Whether a refunded or cancelled top-up is taken back from the wallet.
			 *
			 * @since 1.7.4
			 * @param bool     $reverse Default true.
			 * @param WC_Order $order   Top-up order.
			 */
			if ( ! apply_filters( 'woo_wallet_reverse_topup_on_refund', true, $order ) ) {
				return;
			}

			// Same lock as wallet_credit_purchase(): a credit and a reversal of one order never overlap.
			$lock_name    = 'woo_wallet_credit_purchase_' . absint( $order_id );
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order->get_customer_id() );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== $got_lock && 1 !== $got_lock ) {
				WOO_Wallet_Helper::add_wallet_order_note( $order, $this->topup_reversal_skipped_note() );
				return;
			}

			try {
				$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( ! $order ) {
					return;
				}
				$customer_id = (int) $order->get_customer_id();
				$credit      = $wpdb->get_row( $wpdb->prepare( "SELECT amount, currency, original_currency FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE transaction_id = %d AND user_id = %d AND type = 'credit' AND deleted = 0", absint( $order->get_meta( '_wallet_payment_transaction_id' ) ), $customer_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				if ( ! $customer_id || ! $credit ) {
					// Legacy order without the credit id, credit row deleted, or customer changed. Say so once.
					if ( ! $order->get_meta( '_wc_wallet_topup_reversal_no_credit_noted' ) ) {
						$order->update_meta_data( '_wc_wallet_topup_reversal_no_credit_noted', 1 );
						WOO_Wallet_Helper::add_wallet_order_note( $order, __( 'Wallet top-up not taken back: no wallet credit for this order was found for its customer. If the wallet was credited, take it back by hand.', 'woo-wallet' ) );
						$order->save();
					}
					return;
				}

				$decimals  = WOO_Wallet_Helper::get_ledger_decimals();
				$credited  = (float) $credit->amount;
				$reversed  = (float) $order->get_meta( '_wc_wallet_topup_reversed_amount' );
				$shortfall = (float) $order->get_meta( '_wc_wallet_topup_reversal_shortfall' );
				// Floor, not round: a 1.7.4 row may hold 3 decimals (3.335); rounding would take 3.34.
				$left      = max( 0.0, floor( ( $credited - $reversed - $shortfall ) * pow( 10, $decimals ) + 1e-6 ) / pow( 10, $decimals ) );
				if ( $left <= 0 ) {
					return;
				}

				// One share per refund, even when woocommerce_order_refunded fires twice for it.
				$done_refunds = array_map( 'absint', (array) $order->get_meta( '_wc_wallet_topup_reversed_refunds' ) );
				if ( $refund_id && in_array( $refund_id, $done_refunds, true ) ) {
					return;
				}
				$order_total = (float) $order->get_total( 'edit' );
				$refund      = $refund_id ? wc_get_order( $refund_id ) : false;
				$take_all    = ! $refund_id || $order->has_status( array( 'cancelled', 'refunded' ) )
					|| ( $order_total > 0 && (float) $order->get_total_refunded() + 1e-6 >= $order_total ); // Not 0.001: 3-dp currencies.
				if ( ! $take_all && $order_total <= 0 ) {
					return; // A refund on a free top-up returns no money: nothing to share.
				}
				// Total paid, when higher than the total now and in the same currency. Top-ups credited
				// before 1.7.7 do not have it: their current total, as before.
				$paid_total = $credit->original_currency === $order->get_currency( 'edit' ) ? (float) $order->get_meta( '_wc_wallet_topup_paid_total' ) : 0.0;
				$paid_total = max( $order_total, $paid_total );
				if ( $take_all && $order_total > 0 && $paid_total > $order_total + 1e-6 && ! $order->has_status( 'cancelled' ) ) {
					// Refunded in full, but of a lowered total: the rest of what was paid did not go back.
					$share = min( 1.0, max( $order_total, (float) $order->get_total_refunded() ) / $paid_total );
					$due   = min( $left, max( 0.0, round( $credited * $share - $reversed - $shortfall, $decimals ) ) );
				} elseif ( $take_all ) {
					$due = $left;
				} elseif ( $refund ) {
					$due = min( $left, round( $credited * min( 1.0, abs( (float) $refund->get_amount() ) / $paid_total ), $decimals ) );
				} else {
					return;
				}
				if ( $due <= 0 ) {
					return;
				}

				$reason = $order->has_status( 'cancelled' )
					/* translators: %s: order number */
					? sprintf( __( 'Wallet top-up reversed: order #%s cancelled', 'woo-wallet' ), $order->get_order_number() )
					/* translators: %s: order number */
					: sprintf( __( 'Wallet top-up reversed: order #%s refunded', 'woo-wallet' ), $order->get_order_number() );
				$price  = function ( $amount ) use ( $customer_id, $credit ) {
					return wc_price( $amount, woo_wallet_wc_price_args( $customer_id, array( 'currency' => $credit->currency ) ) );
				};

				// Raw SUM under the user lock (never the filtered balance) so the cap holds.
				$per_currency = 'per_currency' === $this->get_currency_mode();
				$user_lock    = 'woo_wallet_lock_user_' . $customer_id . ( $per_currency ? '_' . $credit->currency : '' );
				$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $user_lock, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				if ( '1' !== $got_lock && 1 !== $got_lock ) {
					WOO_Wallet_Helper::add_wallet_order_note( $order, $this->topup_reversal_skipped_note() );
					return;
				}
				try {
					$balance = $per_currency
						? (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0 AND currency=%s", $customer_id, $credit->currency ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
						: (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $customer_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					// Floor to the store decimals so the debit can never exceed the balance.
					$debit   = floor( min( $due, max( 0.0, $balance ) ) * pow( 10, $decimals ) + 1e-6 ) / pow( 10, $decimals );
					$missing = round( $due - $debit, $decimals );

					// Claim before the debit: a crash afterwards under-reverses, never double-debits.
					$order->update_meta_data( '_wc_wallet_topup_reversed_amount', $reversed + $debit );
					if ( $missing > 0 ) {
						$order->update_meta_data( '_wc_wallet_topup_reversal_shortfall', $shortfall + $missing );
					}
					if ( $take_all ) {
						$order->update_meta_data( '_wc_wallet_topup_reversal_closed', 1 );
					}
					if ( $refund_id ) {
						$order->update_meta_data( '_wc_wallet_topup_reversed_refunds', array_merge( $done_refunds, array( $refund_id ) ) );
					}
					if ( ! WOO_Wallet_Helper::save_order_claim( $order ) ) {
						return;
					}

					if ( $debit > 0 ) {
						$transaction_id = $this->debit(
							$customer_id,
							$debit,
							$reason,
							array(
								'for'      => 'topup_reversal',
								'category' => 'topup_reversal',
								'currency' => $credit->currency,
								'order_id' => $order->get_order_number(),
							)
						);
						if ( ! $transaction_id ) {
							$order->update_meta_data( '_wc_wallet_topup_reversed_amount', $reversed );
							if ( $missing > 0 ) {
								$order->update_meta_data( '_wc_wallet_topup_reversal_shortfall', $shortfall );
							}
							if ( $take_all ) {
								$order->delete_meta_data( '_wc_wallet_topup_reversal_closed' );
							}
							$order->update_meta_data( '_wc_wallet_topup_reversed_refunds', $done_refunds );
							WOO_Wallet_Helper::save_order_money_state( $order );
							/* translators: %s: amount */
							WOO_Wallet_Helper::add_wallet_order_note( $order, sprintf( __( 'Wallet top-up refund: could not take %s back from the wallet. Check the wallet by hand.', 'woo-wallet' ), $price( $due ) ) );
							return;
						}
					}
				} finally {
					$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $user_lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				}

				if ( $missing > 0 ) {
					/* translators: 1: amount taken back, 2: amount due, 3: amount already spent */
					WOO_Wallet_Helper::add_wallet_order_note( $order, sprintf( __( 'Wallet top-up refund: took back %1$s of %2$s from the wallet. The customer had already spent %3$s.', 'woo-wallet' ), $price( $debit ), $price( $due ), $price( $missing ) ) );
				} else {
					/* translators: %s: amount */
					WOO_Wallet_Helper::add_wallet_order_note( $order, sprintf( __( 'Wallet top-up refund: %s taken back from the customer\'s wallet.', 'woo-wallet' ), $price( $debit ) ) );
				}
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}

		/**
		 * Order note when a top-up reversal could not get its lock.
		 *
		 * @since 1.7.4
		 * @return string
		 */
		private function topup_reversal_skipped_note() {
			return __( 'Wallet top-up not taken back: the wallet was busy. Nothing was debited; take it back by hand if needed.', 'woo-wallet' );
		}

		/**
		 * Append a cashback transaction id to the order meta array marker.
		 *
		 * The marker is stored as an array under the same keys used in earlier
		 * versions (`_general_cashback_transaction_id`,
		 * `_coupon_cashback_transaction_id`). Legacy scalar values are coerced
		 * to a single-element array on read so callers do not need to branch.
		 *
		 * @param WC_Order $order          Order object (must already be read inside the lock).
		 * @param string   $meta_key       Meta key to append to.
		 * @param int      $transaction_id Transaction id to append.
		 * @return void
		 *
		 * @since 1.6.1
		 */
		private function append_cashback_transaction_id( $order, $meta_key, $transaction_id ) {
			$existing = $order->get_meta( $meta_key, true );
			if ( is_array( $existing ) ) {
				$ids = $existing;
			} elseif ( $existing ) {
				$ids = array( (int) $existing );
			} else {
				$ids = array();
			}
			$ids[] = (int) $transaction_id;
			WOO_Wallet_Helper::update_order_meta_data( $order, $meta_key, $ids, false );
			WOO_Wallet_Helper::save_order_money_state( $order );
		}

		/**
		 * No cashback for an order in this status, whatever hook asks for it: a paid-status hook can
		 * arrive after another request cancelled the order. A status the store chose to credit counts.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order, read under the cashback lock.
		 * @return bool
		 */
		private function is_cashback_refused_by_status( $order ): bool {
			return $order->has_status( array_diff( array( 'cancelled', 'refunded', 'failed', 'trash' ), WOO_Wallet_Helper::get_cashback_order_statuses() ) );
		}

		/**
		 * Cashback that a new credit after a reopen must leave out: what the customer had already
		 * spent when a cancel took it back, and the share that refunds took back before the cancel.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order.
		 * @return float Order currency, 0 when none.
		 */
		public function get_kept_cashback( $order ): float {
			$parts = explode( '|', (string) $order->get_meta( '_cashback_kept_after_cancel' ) );
			if ( 4 !== count( $parts ) || (int) $parts[0] !== $order->get_id() || (int) $parts[1] !== $order->get_customer_id() ) {
				return 0.0; // None, copied from another order, or kept by an earlier customer.
			}
			$to = strtoupper( (string) $order->get_currency( 'edit' ) );
			return $parts[2] === $to || ! class_exists( 'Woo_Wallet_Currency_Manager' ) ? (float) $parts[3] : (float) Woo_Wallet_Currency_Manager::instance()->convert( (float) $parts[3], $parts[2], $to );
		}

		/**
		 * What an order's credited cashback should add up to, given what the customer already kept.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order  Order.
		 * @param float    $target Cashback due, order currency.
		 * @return float
		 */
		public function get_cashback_target( $order, float $target ): float {
			return max( 0.0, $target - $this->get_kept_cashback( $order ) );
		}

		/**
		 * Take kept cashback off an amount about to be credited.
		 *
		 * @since 1.7.7
		 * @param float    $amount Amount, order currency.
		 * @param float    $kept   Kept cashback, order currency; lowered by what is used up.
		 * @param WC_Order $order  Order.
		 * @return float Amount left to credit; 0 when under one ledger unit.
		 */
		private function take_off_kept_cashback( float $amount, float &$kept, $order ): float {
			if ( $kept <= 0 || $amount <= 0 ) {
				return $amount;
			}
			$used  = min( $kept, $amount );
			$kept -= $used;
			$left  = round( $amount - $used, 6 );
			$ledger = $this->to_ledger_amount( $left, $order->get_currency( 'edit' ) );
			return $left <= 0 || ( $ledger['priceable'] && $ledger['amount'] <= 0 ) ? 0.0 : $left;
		}

		/**
		 * Process wallet cashback.
		 *
		 * Serialized via a per-order GET_LOCK so that duplicate `processing`/
		 * `completed` status transitions or replayed gateway webhooks cannot
		 * double-credit cashback. The marker meta is re-read inside the lock
		 * to eliminate the TOCTOU window present before 1.6.1.
		 *
		 * @param integer $order_id    order_id.
		 * @param bool    $coupon_only Only the cashback of coupons (1.7.7).
		 * @return void
		 *
		 * @since 1.0.0
		 * @since 1.6.1 Wrapped in per-order GET_LOCK; marker meta stored as array;
		 *              expiry seam filter added.
		 */
		public function wallet_cashback( $order_id, $coupon_only = false ) {
			$coupon_only = true === $coupon_only; // Not what a hook may pass.
			global $wpdb;
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			// Serialize concurrent status transitions for the same order.
			// Without this, two near-simultaneous webhooks can both pass the
			// marker check before either writes back — mirroring the fix in
			// wallet_credit_purchase() from 1.6.0.
			$lock_name    = 'woo_wallet_cashback_' . absint( $order_id );
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order->get_customer_id() );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== $got_lock && 1 !== $got_lock ) {
				return;
			}

			try {
				// Re-read the order inside the lock so we observe meta written by any prior
				// lock holder (e.g. an earlier concurrent delivery). Not wc_get_order(): it
				// returns the copy cached before the wait (1.7.6).
				$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( ! $order ) {
					return;
				}
				if ( $this->is_cashback_refused_by_status( $order ) ) {
					return;
				}
				// Wallet share not paid (the 1.7.6 review hold): no cashback until it is paid or
				// an admin releases it. Only the hold: another plugin moving the order on (an
				// auto-complete) must not cost the customer the cashback.
				$review_state = $this->get_partial_payment_review_state( $order );
				if ( '' !== $review_state && ! $this->is_partial_payment_debit_still_due( $review_state, $order->get_status() ) ) {
					return;
				}

				if ( $this->is_unpriceable_inflow( $order ) ) {
					// Not credited, not marked: retried on a later status change. One note per order.
					if ( ! $order->get_meta( '_woo_wallet_cashback_unpriceable_noted' ) ) {
						WOO_Wallet_Helper::add_wallet_order_note( $order, self::unpriceable_currency_message( $order->get_currency( 'edit' ) ) );
						WOO_Wallet_Helper::update_order_meta_data( $order, '_woo_wallet_cashback_unpriceable_noted', true );
					}
					return;
				}

				$existing_general_ids = $order->get_meta( '_general_cashback_transaction_id', true );
				// A Recalculate adjustment already settled the general part, also when none was credited before (1.7.7).
				$has_general          = ! empty( $existing_general_ids ) || ! empty( $order->get_meta( '_cashback_adjustment_transaction_id' ) );

				$kept     = $this->get_kept_cashback( $order );
				$credited = false;

				/* General Cashback */
				$credit_general = ! $coupon_only && apply_filters( 'process_woo_wallet_general_cashback', ! $has_general && $order->get_customer_id(), $order );
				$general_amount = 0.0;
				if ( $credit_general || ( $kept > 0 && $has_general ) ) {
					// Also when credited before: the part it used up must not lower the coupon cashback again.
					$general_amount = $this->take_off_kept_cashback( (float) woo_wallet()->cashback->calculate_cashback( false, $order->get_id() ), $kept, $order );
				}
				if ( $credit_general && $general_amount ) {
					$transaction_id = $this->credit(
						$order->get_customer_id(),
						$general_amount,
						__( 'Wallet credit through cashback #', 'woo-wallet' ) . $order->get_order_number(),
						array(
							'for'      => 'cashback',
							'currency' => $order->get_currency( 'edit' ),
							'order_id' => $order->get_order_number(),
							'on_saved' => function ( $transaction_id ) use ( $order ) {
								$this->append_cashback_transaction_id( $order, '_general_cashback_transaction_id', $transaction_id );
							},
						)
					);
					if ( $transaction_id ) {
						$credited = true;

						/**
						 * Cashback expiry seam (R9).
						 *
						 * Return a Unix timestamp from this filter to mark the cashback row as
						 * expiring. Core does not enforce expiry — that is a Pro/addon concern.
						 * Return null (default) to skip writing any expiry meta.
						 *
						 * @since 1.6.1
						 * @param int|null $timestamp   Expiry timestamp, or null for no expiry.
						 * @param int      $transaction_id Transaction id just credited.
						 * @param WC_Order $order           The order object.
						 * @param string   $kind            'general' or 'coupon'.
						 */
						$expiry = apply_filters( 'woo_wallet_cashback_expiry_timestamp', null, $transaction_id, $order, 'general' );
						if ( ! is_null( $expiry ) && is_numeric( $expiry ) ) {
							update_wallet_transaction_meta( $transaction_id, 'cashback_expires_at', (int) $expiry, $order->get_customer_id() );
						}

						do_action( 'woo_wallet_general_cashback_credited', $transaction_id, $order );
					}
				}

				$existing_coupon_ids = $order->get_meta( '_coupon_cashback_transaction_id', true );
				$has_coupon          = ! empty( $existing_coupon_ids );

				/* Coupon Cashback — recompute from live order coupons at credit time (R7) */
				if ( apply_filters( 'process_woo_wallet_coupon_cashback', ! $has_coupon && $order->get_customer_id(), $order ) ) {
					$coupon_cashback_amount = $this->take_off_kept_cashback( (float) $this->get_order_coupon_cashback_amount( $order ), $kept, $order );
					if ( $coupon_cashback_amount ) {
						$transaction_id = $this->credit(
							$order->get_customer_id(),
							$coupon_cashback_amount,
							__( 'Wallet credit through cashback by applying coupon', 'woo-wallet' ),
							array(
								'for'      => 'cashback',
								'currency' => $order->get_currency( 'edit' ),
								'order_id' => $order->get_order_number(),
								'on_saved' => function ( $transaction_id ) use ( $order ) {
									$this->append_cashback_transaction_id( $order, '_coupon_cashback_transaction_id', $transaction_id );
								},
							)
						);
						if ( $transaction_id ) {
							$credited = true;

							/** @see woo_wallet_cashback_expiry_timestamp above */
							$expiry = apply_filters( 'woo_wallet_cashback_expiry_timestamp', null, $transaction_id, $order, 'coupon' );
							if ( ! is_null( $expiry ) && is_numeric( $expiry ) ) {
								update_wallet_transaction_meta( $transaction_id, 'cashback_expires_at', (int) $expiry, $order->get_customer_id() );
							}

							do_action( 'woo_wallet_coupon_cashback_credited', $transaction_id, $order );
						}
					}
				}
				if ( $credited ) {
					// Refunds from before this credit: there was no cashback to take back then (1.7.7).
					// Each refund counts once, so a reopened order does not lose its share again. Not
					// get_refunds(): it can return a list cached before a refund by another request.
					foreach ( wc_get_orders( array( 'type' => 'shop_order_refund', 'parent' => $order_id, 'limit' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $refund ) {
						if ( ! $refund->get_meta( '_woo_wallet_clawback_by_hand' ) ) {
							$this->process_refunded_order( $order_id, $refund->get_id() );
						}
					}
					$this->claw_back_if_cancelled( $order_id );
				}
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}

		/**
		 * Coupon cashback an order is due, in the order currency.
		 *
		 * Used by the credit (wallet_cashback()) and by "Recalculate order cashback", so both
		 * work from the same amount.
		 *
		 * @param WC_Order   $order    The order.
		 * @param float|null $credited What its coupon rows already credited (Recalculate). Returned when
		 *                             no cashback coupon is left on the order, instead of the amount
		 *                             stored at checkout, so a removed coupon moves no money.
		 * @return float
		 * @since 1.7.6
		 */
		public function get_order_coupon_cashback_amount( $order, ?float $credited = null ): float {
			if ( 'yes' === woo_wallet()->settings_api->get_option( 'woo_wallet_legacy_coupon_cashback_total_mutation', '_wallet_settings_credit', 'no' ) ) {
				// Upgraded through 1.6.1: credit the amount stored at checkout. The setting's name is
				// from when it also chose how the checkout charged it: always a fee line since 1.7.7.
				$amount = (float) $order->get_meta( '_coupon_cashback_amount' );
			} else {
				// R7 path: recompute from the live order's coupons so order edits are reflected;
				// the stored meta covers historical orders that pre-date live recompute.
				$amount = $this->compute_order_coupon_cashback( $order );
				if ( ! $amount && null === $credited ) {
					$amount = (float) $order->get_meta( '_coupon_cashback_amount' );
				}
			}
			$charged = $this->get_coupon_cashback_charge( $order );
			if ( null !== $charged ) {
				// Never more than the customer paid for it: the discount can have grown since (1.7.7).
				$amount = min( $amount, $charged );
			} elseif ( null === $credited && ! $this->is_coupon_cashback_in_total( $order, $amount ) ) {
				$amount = 0.0;
			}
			// $credited is returned as is: it was filtered when it was credited.
			return $amount ? (float) apply_filters( 'woo_wallet_coupon_cashback_amount', $amount, $order ) : (float) $credited;
		}

		/**
		 * What an order charges for its cashback coupons, by our fee line.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order The order.
		 * @return float|null Order currency. Null: no such line.
		 */
		private function get_coupon_cashback_charge( $order ): ?float {
			$charged = null;
			foreach ( $order->get_fees() as $item ) {
				if ( $item->get_meta( '_wc_wallet_cashback_fee' ) ) {
					$charged = (float) $charged + max( 0.0, (float) $item->get_total( 'edit' ) );
				}
			}
			return $charged;
		}

		/**
		 * Did the customer pay the coupon back in the order total, without a line? If not, the coupon
		 * was a plain discount, and cashback would give it twice: a guest's block checkout before
		 * 1.7.7, an order made in wp-admin.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order  The order.
		 * @param float    $amount Coupon cashback, order currency.
		 * @return bool
		 */
		private function is_coupon_cashback_in_total( $order, float $amount ): bool {
			$lines = (float) $order->get_shipping_total( 'edit' ) + (float) $order->get_cart_tax( 'edit' ) + (float) $order->get_shipping_tax( 'edit' );
			foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item ) {
				$lines += (float) $item->get_total( 'edit' );
			}
			// Classic checkout of a guest before 1.7.7. It is there or it is not, so half of it
			// tells, whatever the rounding and tax.
			return (float) $order->get_total( 'edit' ) - $lines > $amount / 2;
		}

		/**
		 * A guest's paid order gets a customer: credit the cashback of its coupons, which the guest
		 * was charged for. No status change follows that would do it.
		 *
		 * On every save, not on woocommerce_update_new_customer_past_order: the "Create account" form
		 * of the order confirmation page and wp-admin set the customer without that hook.
		 *
		 * When nothing is credited and nothing later will try again, staff are told on the order.
		 *
		 * @since 1.7.7
		 * @param WC_Order $order Order, about to be saved.
		 * @return void
		 */
		public function credit_linked_guest_order( $order ): void {
			if ( ! $order instanceof WC_Order || ! $order->get_id() || ! $order->get_customer_id() ) {
				return;
			}
			$changes = $order->get_changes();
			if ( empty( $changes['customer_id'] ) || ! empty( $order->get_base_data()['customer_id'] ) || $order->get_meta( '_coupon_cashback_transaction_id' ) || $this->is_cashback_refused_by_status( $order ) ) {
				return;
			}
			$credits = $order->has_status( WOO_Wallet_Helper::get_cashback_order_statuses() );
			// With a new status, that status credits. Not paid, or only processing: a later one does.
			if ( $credits ? isset( $changes['status'] ) : ( $order->has_status( 'processing' ) || ! ( $order->is_paid() || $order->get_date_paid() ) ) ) {
				return;
			}
			$order_id = $order->get_id();
			$credit   = function ( $saved ) use ( &$credit, $order_id, $credits ) {
				if ( $saved->get_id() !== $order_id ) {
					return;
				}
				remove_action( 'woocommerce_after_order_object_save', $credit );
				if ( $credits ) {
					$this->wallet_cashback( $order_id, true );
				}
				$linked = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( ! $linked || $linked->get_meta( '_coupon_cashback_transaction_id' ) || $this->is_cashback_refused_by_status( $linked ) || $this->get_order_coupon_cashback_amount( $linked ) <= 0 ) {
					return;
				}
				if ( $credits ) { // The order or the wallet was busy, or the wallet is locked.
					WOO_Wallet_Helper::add_wallet_order_note( $linked, __( 'The coupon cashback of this order could not be credited when the order was linked to a customer: the order or the wallet was busy, or the wallet is locked. Once the wallet is available, use the order action "Recalculate order cashback". It credits all cashback of the order, not only that of the coupon.', 'woo-wallet' ) );
				} else {
					WOO_Wallet_Helper::add_wallet_order_note( $linked, __( 'The coupon cashback of this order was not credited when the order was linked to a customer, because your settings give no cashback in this order status. If the order will not reach a status that does, credit the customer by hand.', 'woo-wallet' ) );
				}
			};
			add_action( 'woocommerce_after_order_object_save', $credit );
		}

		/**
		 * Charge an order only for the cashback coupons still on it. WooCommerce takes a coupon off that
		 * it refuses when the order is paid later; with our charge left, the customer paid more than the
		 * price. The REST API takes all coupons off and puts them back: then the charge comes back too.
		 *
		 * @since 1.7.7
		 * @param bool     $and_taxes Not used.
		 * @param WC_Order $order     Order whose totals are about to be calculated, and saved.
		 * @return void
		 */
		public function sync_coupon_cashback_charge( $and_taxes, $order ): void {
			if ( ! $order instanceof WC_Order ) {
				return; // A refund.
			}
			$line    = null;
			$line_id = 0;
			foreach ( $order->get_fees() as $item_id => $item ) {
				if ( $item->get_meta( '_wc_wallet_cashback_fee' ) ) {
					$line    = $item;
					$line_id = $item_id;
					break;
				}
			}
			$on_order = $order->get_coupon_codes();
			$charged  = $line ? $line->get_meta( '_wc_wallet_cashback_codes' ) : array();
			if ( ! is_array( $charged ) ) { // Charged before 1.7.7: which coupon is not known.
				if ( ! $on_order ) {
					$order->remove_item( $line_id );
					$order->delete_meta_data( '_coupon_cashback_amount' );
				}
				return;
			}
			// Taken off while charged. Only these are charged again: a line that staff deleted stays deleted.
			$parked = array_filter( (array) $order->get_meta( '_coupon_cashback_parked_codes' ) );
			$gone   = array_diff( $charged, $on_order );
			$back   = array_intersect( $parked, $on_order );
			// Another coupon went, came or limits this one no more: the charge follows, until it is paid.
			// Compared with the discount it was made for, so a charge that staff changed stays.
			// On hold: placed for this total, and a bank transfer or authorised card may have paid it.
			$paid     = $order->is_paid() || $order->get_date_paid() || $order->has_status( 'on-hold' );
			$made_for = $line && ! $paid ? $line->get_meta( '_wc_wallet_cashback_discount' ) : '';
			$changed  = is_numeric( $made_for ) && abs( (float) $made_for - $this->compute_order_coupon_cashback( $order, $charged ) ) > 0.0001;
			if ( ! $gone && ! $back && ! $changed ) {
				return;
			}
			$now    = array_values( array_unique( array_merge( array_diff( $charged, $gone ), $back ) ) );
			$parked = array_values( array_unique( array_merge( array_diff( $parked, $back ), $gone ) ) );
			$parked ? $order->update_meta_data( '_coupon_cashback_parked_codes', $parked ) : $order->delete_meta_data( '_coupon_cashback_parked_codes' );
			$amount = $this->compute_order_coupon_cashback( $order, $now );
			if ( $paid ) {
				// What was paid for the cashback stays the most it can be, also while the coupons are off.
				$most = $order->get_meta( '_coupon_cashback_paid_charge' );
				if ( $line ) {
					$most = max( (float) $most, (float) $line->get_total( 'edit' ) );
					$order->update_meta_data( '_coupon_cashback_paid_charge', $most );
				}
				$amount = is_numeric( $most ) ? min( $amount, (float) $most ) : $amount;
			}
			if ( $line ) {
				$order->remove_item( $line_id );
			}
			if ( $amount > 0 ) {
				$order->update_meta_data( '_coupon_cashback_amount', $amount );
				WOO_Wallet_Helper::add_coupon_cashback_charge( $order, $amount, $now );
			} else {
				$order->delete_meta_data( '_coupon_cashback_amount' );
			}
		}

		/**
		 * Compute coupon cashback from live order coupons (R7 helper).
		 *
		 * Iterates the order's applied coupons and sums the discount amounts for
		 * coupons that carry the `_is_coupon_cashback=yes` flag. This replicates
		 * the cart-side logic in `get_woowallet_coupon_cashback_amount()` but
		 * operates against a WC_Order instead of WC()->cart.
		 *
		 * With tax when the checkout charged it with tax (1.7.7). Orders placed before that
		 * have no record of it and keep the amount without tax, also when recalculated.
		 *
		 * @param WC_Order      $order The order.
		 * @param string[]|null $codes Only these coupons.
		 * @return float
		 *
		 * @since 1.6.1
		 */
		public function compute_order_coupon_cashback( $order, ?array $codes = null ) {
			$with_tax = (bool) $order->get_meta( '_coupon_cashback_with_tax' );
			$amount   = 0.0;
			foreach ( $order->get_coupons() as $coupon_item ) {
				if ( null !== $codes && ! in_array( $coupon_item->get_code(), $codes, true ) ) {
					continue;
				}
				$coupon              = new WC_Coupon( $coupon_item->get_code() );
				$_is_coupon_cashback = get_post_meta( $coupon->get_id(), '_is_coupon_cashback', true );
				if ( 'yes' === $_is_coupon_cashback ) {
					$amount += (float) $coupon_item->get_discount() + ( $with_tax ? (float) $coupon_item->get_discount_tax() : 0.0 );
				}
			}
			return $amount;
		}
		/**
		 * Actions after woocommerce create order from checkout page.
		 *
		 * @param WC_Order|int $order order.
		 * @return void
		 * @throws Exception When the wallet amount changed after it was taken: stops the payment (1.7.6).
		 */
		public function woocommerce_order_processed( $order ) {
			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( $order );
			}
			if ( ! $order ) {
				return;
			}
			if ( ! $this->lock_order_for_payment( $order->get_id() ) ) {
				$this->stop_checkout( null, $this->get_partial_payment_stop_message( 'busy:' ) );
			}
			// Deduct partial payment amount at order placement, unless configured to
			// wait until payment completes (handled by maybe_debit_partial_payment_on_status).
			if ( ! $this->is_partial_payment_debited_on_paid_status() ) {
				$this->debit_partial_payment_for_order( $order, true );
			}
			// Update order meta if wallet rechargable order.
			if ( is_wallet_rechargeable_order( $order ) ) {
				WOO_Wallet_Helper::update_order_meta_data( $order, '_wallet_rechargeable_order', true );
			} else {
				WOO_Wallet_Helper::update_order_meta_data( $order, '_wallet_rechargeable_order', false );
			}

			// The wallet share was not taken, or could not follow the changed fee: do not let the
			// gateway charge a total that counts on it.
			$state = $this->is_partial_payment_debited_on_paid_status() ? '' : $this->get_fresh_partial_payment_review_state( $order->get_id() );
			if ( $this->does_review_state_stop_payment( $state ) ) {
				$this->stop_checkout( $order, $this->get_partial_payment_stop_message( $state ) );
			}
			$this->record_started_wallet_share( $order->get_id() );
			// Update partial payment session. Kept when the payment is stopped, so the next click
			// does not silently drop the wallet amount the customer chose.
			// Also kept while the share is still to be taken, and once it was taken for this cart:
			// a retry after a declined card must carry the same share, or the order is held, or the
			// card is asked for the full total. Cleared with the cart instead.
			if ( ! $this->is_partial_payment_debited_on_paid_status() && ! $this->remember_cart_share( $order->get_id() ) ) {
				update_wallet_partial_payment_session();
			}
		}

		/**
		 * Remember that the wallet share on this cart was taken for this order.
		 *
		 * @param int $order_id order id.
		 * @return bool False when there is no such share.
		 * @since 1.7.7
		 */
		private function remember_cart_share( $order_id ): bool {
			$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
			$fees  = is_null( wc()->session ) || is_null( wc()->cart ) ? array() : wc()->cart->get_fees();
			if ( ! $order || ! isset( $fees['_via_wallet_partial_payment'] ) || ! $this->get_partial_payment_debit_row( $order ) ) {
				return false;
			}
			wc()->session->set(
				'woo_wallet_cart_share',
				array(
					'order_id' => $order->get_id(),
					'debit_id' => absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) ),
					'cart'     => $this->get_cart_share_key(),
					'chosen'   => (float) wc()->session->get( 'partial_payment_amount', 0 ),
					'fee'      => abs( (float) $fees['_via_wallet_partial_payment']->amount ),
					'share'    => (float) get_order_partial_payment_amount( $order->get_id() ),
				)
			);
			return true;
		}

		/**
		 * The cart a share was taken for: items, quantities, currency. No totals: they are not
		 * final while fees are added, and read as 0 in admin-ajax. drop_stale_cart_share() checks
		 * them through WooCommerce's own cart hash.
		 *
		 * @return string
		 * @since 1.7.7
		 */
		private function get_cart_share_key(): string {
			$items = array_map( 'strval', wp_list_pluck( wc()->cart->get_cart_contents(), 'quantity' ) );
			ksort( $items );
			return md5( wp_json_encode( array( $items, get_woocommerce_currency() ) ) );
		}

		/**
		 * The wallet share already taken for this same cart by its unpaid order.
		 *
		 * That money has left the balance, but a retry resumes the order and must not lose it.
		 * Only while checkout would come back to that order, so no other order gets its amount.
		 *
		 * @return array|null order_id, debit_id, cart, chosen (session amount), fee (cart fee
		 *                    before its tax), share (what the wallet paid).
		 * @since 1.7.7
		 */
		public function get_cart_share(): ?array {
			$share = is_null( wc()->session ) || is_null( wc()->cart ) ? null : wc()->session->get( 'woo_wallet_cart_share' );
			if ( ! is_array( $share ) || $this->get_cart_share_key() !== $share['cart'] ) {
				return null;
			}
			$order = wc_get_order( $share['order_id'] );
			if ( ! $order instanceof WC_Order || ! $order->needs_payment() || ! $this->is_session_order( $order ) || absint( $order->get_customer_id() ) !== get_current_user_id()
				|| absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) ) !== $share['debit_id']
				|| (float) $order->get_meta( '_woo_wallet_partial_refunded_total' ) > 0
				|| $this->partial_payment_debit_is_deleted( $order ) ) {
				return null;
			}
			return $share;
		}

		/**
		 * The cart share, when the customer still has the wallet amount switched on.
		 *
		 * @return array|null get_cart_share().
		 * @since 1.7.7
		 */
		public function get_applied_cart_share(): ?array {
			$share = $this->get_cart_share();
			if ( ! $share ) {
				return null;
			}
			return abs( (float) wc()->session->get( 'partial_payment_amount', 0 ) - $share['chosen'] ) < 1e-6 ? $share : null;
		}

		/**
		 * Whether this is the unpaid order the session's checkout looks at first.
		 *
		 * @param WC_Order $order order.
		 * @return bool
		 * @since 1.7.7
		 */
		private function is_session_order( WC_Order $order ): bool {
			$key = 'store-api' === $order->get_created_via() ? 'store_api_draft_order' : 'order_awaiting_payment';
			return absint( wc()->session->get( $key ) ) === $order->get_id();
		}

		/**
		 * Block checkout or express pay after a decline in classic checkout: hand it the same
		 * order. It only looks at its own draft, so it would open a second order with the share of
		 * the first. Runs before the totals; drop_stale_cart_share() then judges the order.
		 *
		 * @param WC_Customer     $customer customer.
		 * @param WP_REST_Request $request  request.
		 * @return void
		 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When another request is paying the order.
		 * @since 1.7.7
		 */
		public function resume_cart_share_order( $customer, $request ): void {
			$this->displayed_total = null;
			if ( $request['id'] ) { // Order-pay: not this cart.
				return;
			}
			if ( '' === (string) ( $request['expected_total'] ?? '' ) && wc()->session->get( 'woo_wallet_cart_share' ) ) {
				$this->displayed_total = (float) wc()->cart->get_total( 'edit' );
			}
			$share = $this->get_applied_cart_share();
			if ( ! $share || absint( wc()->session->get( 'store_api_draft_order' ) ) === $share['order_id'] ) {
				return;
			}
			// Read again under the lock: a classic click still running may just have paid it.
			if ( ! $this->lock_order_for_payment( $share['order_id'] ) || ! WOO_Wallet_Helper::get_order_for_update( $share['order_id'] ) || ! $this->get_applied_cart_share() ) {
				$this->displayed_total = null; // WooCommerce calculates the cart for the error response: do not stop that.
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'woo_wallet_partial_payment_changed', esc_html( $this->get_partial_payment_stop_message( 'busy:' ) ), 409 );
			}
			wc()->session->set( 'store_api_draft_order', $share['order_id'] );
		}

		/**
		 * Drop the cart share when checkout would open a new order instead of resuming the one
		 * holding it (total, coupon or address changed), and price the cart again without it.
		 *
		 * @param WC_Cart $cart cart whose totals were just calculated.
		 * @return void
		 * @since 1.7.7
		 */
		public function drop_stale_cart_share( $cart ): void {
			if ( wc()->cart !== $cart ) {
				return;
			}
			$share = $this->get_applied_cart_share();
			if ( ! $share || $this->does_cart_resume_order( wc_get_order( $share['order_id'] ) ) ) {
				return;
			}
			$this->clear_partial_payment_session();
			$cart->calculate_totals();
		}

		/**
		 * Stop a block checkout click whose total rose because the cart share was dropped in it.
		 *
		 * WooCommerce does this itself when the client sends the total it displayed; express pay
		 * may not. The next click pays what is now shown.
		 *
		 * @param WC_Cart $cart cart whose totals were just calculated.
		 * @return void
		 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the total rose.
		 * @since 1.7.7
		 */
		public function stop_risen_block_checkout( $cart ): void {
			if ( null === $this->displayed_total || wc()->cart !== $cart ) {
				return;
			}
			$displayed             = $this->displayed_total;
			$this->displayed_total = null; // Only the calculation right after the click.
			if ( ! wc()->session->get( 'woo_wallet_cart_share' ) && (float) $cart->get_total( 'edit' ) > $displayed + 1e-6 ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'woo_wallet_partial_payment_changed', esc_html__( 'The order total changed because the wallet amount no longer applies, so no payment was made. Please review the updated total and place your order again.', 'woo-wallet' ), 409 );
			}
		}

		/**
		 * WooCommerce's own test for resuming an unpaid order with the current cart.
		 *
		 * @param WC_Order $order order.
		 * @return bool
		 * @since 1.7.7
		 */
		private function does_cart_resume_order( WC_Order $order ): bool {
			if ( ! $order->has_cart_hash( wc()->cart->get_cart_hash() ) ) {
				return false;
			}
			// The block checkout also refuses an order whose address or coupons changed.
			$trait = '\Automattic\WooCommerce\StoreApi\Utilities\DraftOrderTrait';
			if ( absint( wc()->session->get( 'store_api_draft_order' ) ) !== $order->get_id() || ! trait_exists( $trait ) || ! method_exists( $trait, 'is_valid_draft_order' ) ) {
				return true;
			}
			$draft = new class() {
				use \Automattic\WooCommerce\StoreApi\Utilities\DraftOrderTrait;

				/**
				 * Public door to the trait's check.
				 *
				 * @param WC_Order $order order.
				 * @return bool
				 */
				public function resumes( WC_Order $order ): bool {
					return (bool) $this->is_valid_draft_order( $order );
				}
			};
			return $draft->resumes( $order );
		}

		/**
		 * Stop a checkout before the gateway is called.
		 *
		 * The Store API route gives back the stock and coupons it held when it is stopped; classic
		 * checkout does not, and has not stored the order in the session yet, so the customer's
		 * own next click would find the last unit taken.
		 *
		 * @param WC_Order|null $order   order, null = held by another request: leave it alone.
		 * @param string        $message what to tell the customer.
		 * @return void
		 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException On the Store API route.
		 * @throws Exception On classic checkout.
		 * @since 1.7.7
		 */
		private function stop_checkout( $order, string $message ): void {
			if ( doing_action( 'woocommerce_store_api_checkout_order_processed' ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'woo_wallet_partial_payment_changed', esc_html( $message ), 400 );
			}
			if ( $order ) {
				wc_release_stock_for_order( $order->get_id() );
				wc_release_coupons_for_order( $order->get_id() );
			}
			if ( $order && ! is_null( wc()->session ) ) {
				wc()->session->set( 'order_awaiting_payment', $order->get_id() ); // Resumed by the next click.
				wc()->session->set( 'refresh_totals', true ); // The wallet amount shown may be out of date.
			}
			throw new Exception( esc_html( $message ) );
		}

		/**
		 * Keep other checkout requests off an order until this request ends.
		 *
		 * A parallel checkout GET could otherwise change the wallet fee after it was checked here
		 * and before the gateway reads the total. This is WooCommerce's own order lock: checkout
		 * takes it already, order-pay does not. Safe to repeat in one request.
		 *
		 * @param int $order_id order id.
		 * @return bool False when another request holds the order.
		 * @since 1.7.7
		 */
		private function lock_order_for_payment( $order_id ): bool {
			$controller = '\Automattic\WooCommerce\StoreApi\Utilities\OrderController';
			// ponytail: WooCommerce before 11.3 has no order lock; the race stays open there.
			if ( ! is_callable( array( $controller, 'lock_order' ) ) ) {
				return true;
			}
			return (bool) $controller::lock_order( absint( $order_id ), (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order_id ) );
		}

		/**
		 * Forget the wallet shares recorded by record_started_wallet_share().
		 *
		 * @param WC_Order $order fresh order.
		 * @return void
		 * @since 1.7.7
		 */
		private function forget_started_wallet_shares( $order ): void {
			if ( $order->get_meta( '_woo_wallet_started_share' ) ) {
				$order->delete_meta_data( '_woo_wallet_started_share' );
				$order->save_meta_data();
			}
		}

		/**
		 * Forget the wallet amount chosen for a cart once that cart is emptied.
		 *
		 * @return void
		 * @since 1.7.7
		 */
		public function clear_partial_payment_session(): void {
			update_wallet_partial_payment_session();
			if ( ! is_null( wc()->session ) ) {
				wc()->session->set( 'woo_wallet_cart_share', null );
			}
		}

		/**
		 * Does this review state stop a payment before the gateway is called?
		 *
		 * Not a share already refunded: that payment is accepted and then held.
		 *
		 * @param string $state from get_partial_payment_review_state().
		 * @return bool
		 * @since 1.7.7
		 */
		private function does_review_state_stop_payment( string $state ): bool {
			return in_array( strtok( $state, ':' ), array( 'undebited', 'failed', 'debit' ), true );
		}

		/**
		 * Record the wallet share a gateway payment is about to be opened with.
		 *
		 * That payment is for the total less this share and can complete after WooCommerce has
		 * rebuilt the order without it, so get_partial_payment_review_state() compares the two.
		 * One meta row per share, only ever added: a parallel checkout cannot overwrite a higher
		 * one. The order id is in the value because order meta is copied to renewals and duplicates.
		 *
		 * @param int $order_id order id.
		 * @return void
		 * @since 1.7.7
		 */
		private function record_started_wallet_share( $order_id ): void {
			$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
			if ( ! $order ) {
				return;
			}
			wp_cache_delete( 'order-items-' . absint( $order_id ), 'orders' );
			$share = (float) get_order_partial_payment_amount( $order_id );
			$value = implode( '|', array( absint( $order_id ), strtoupper( $order->get_currency( 'edit' ) ), wc_format_decimal( $share ) ) );
			if ( $share > 0 && ! in_array( $value, wp_list_pluck( $order->get_meta( '_woo_wallet_started_share', false ), 'value' ), true ) ) {
				$order->add_meta_data( '_woo_wallet_started_share', $value );
				$order->save_meta_data();
			}
		}

		/**
		 * The share of an earlier started payment that the order's wallet fee no longer covers.
		 *
		 * A share in another currency than the order's is never covered: at a drifted rate the two
		 * cannot be compared, and the debit check treats a currency change the same way.
		 *
		 * @param WC_Order $order order.
		 * @param float    $fee   wallet fee now on the order, in the order currency.
		 * @return string "{amount} {currency}", or '' when every started share is covered.
		 * @since 1.7.7
		 */
		private function get_uncovered_started_share( $order, float $fee ): string {
			$highest = 0.0;
			foreach ( $order->get_meta( '_woo_wallet_started_share', false ) as $meta ) {
				$parts = explode( '|', (string) $meta->value );
				if ( 3 !== count( $parts ) || absint( $parts[0] ) !== absint( $order->get_id() ) ) {
					continue;
				}
				if ( strtoupper( $order->get_currency( 'edit' ) ) !== $parts[1] ) {
					return $parts[2] . ' ' . $parts[1];
				}
				$highest = max( $highest, (float) $parts[2] );
			}
			return $highest > $fee + 1e-6 ? wc_format_decimal( $highest ) . ' ' . strtoupper( $order->get_currency( 'edit' ) ) : '';
		}

		/**
		 * Note for an order held (or about to be accepted) in this review state.
		 *
		 * @param string $state from get_partial_payment_review_state().
		 * @return string
		 * @since 1.7.7
		 */
		private function get_partial_payment_hold_note( string $state ): string {
			$parts = explode( ':', $state );
			if ( 'short' === $parts[0] ) {
				/* translators: %s: wallet amount and currency code, e.g. "80 USD" */
				return sprintf( __( 'A payment for this order was started with %s to be paid from the wallet, but the wallet amount was lowered or removed afterwards. Check the amount received before you accept the order.', 'woo-wallet' ), $parts[1] );
			}
			return __( 'The wallet amount on this order was not fully paid from the wallet. Held for review.', 'woo-wallet' );
		}

		/**
		 * Review state of an order, read past every cache.
		 *
		 * @param int $order_id order id.
		 * @return string
		 * @since 1.7.6
		 */
		private function get_fresh_partial_payment_review_state( $order_id ): string {
			$fresh = WOO_Wallet_Helper::get_order_for_update( $order_id );
			return $fresh ? $this->get_partial_payment_review_state( $fresh ) : '';
		}

		/**
		 * What to tell the customer when the wallet share stops a payment.
		 *
		 * @param string $state from get_partial_payment_review_state().
		 * @return string
		 * @since 1.7.6
		 */
		private function get_partial_payment_stop_message( string $state ): string {
			switch ( strtok( $state, ':' ) ) {
				case 'debit':
					return __( 'The wallet amount on this order changed after it was taken from your wallet, so no payment was made. Cancel this order from your account to get the wallet amount back, then order again, or contact us.', 'woo-wallet' );
				case 'failed': // Still payable (1.7.7): retry, or drop the wallet amount.
					return __( 'The wallet amount on this order could not be taken from your wallet, so no payment was made. Check your wallet balance and try again, or contact us.', 'woo-wallet' );
				case 'busy':
					return __( 'This order is being updated by another request, so no payment was made. Please try again.', 'woo-wallet' );
				default: // Still payable: the wallet was busy.
					return __( 'The wallet amount on this order could not be taken from your wallet, so no payment was made. Please try again or contact us.', 'woo-wallet' );
			}
		}

		/**
		 * Debit the wallet partial-payment amount when the order reaches a paid status.
		 *
		 * Only active when the `partial_payment_debit_on` setting is `payment_complete`.
		 * Registered over the `wallet_debit_partial_payment_status` statuses.
		 *
		 * @param int $order_id order id.
		 * @return void
		 * @since 1.6.4
		 */
		public function maybe_debit_partial_payment_on_status( $order_id ) {
			if ( ! $this->is_partial_payment_debited_on_paid_status() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$this->debit_partial_payment_for_order( $order );
			}
		}

		/**
		 * Is the wallet share taken at a paid status instead of at checkout?
		 *
		 * @return bool
		 * @since 1.7.6
		 */
		private function is_partial_payment_debited_on_paid_status(): bool {
			return 'payment_complete' === woo_wallet()->settings_api->get_option( 'partial_payment_debit_on', '_wallet_settings_general', 'order_created' );
		}

		/**
		 * Take the wallet share of an order before its order-pay payment starts.
		 *
		 * WooCommerce rebuilds the fee lines of a pending/failed order outside the checkout
		 * hooks, so the fee on the order may not be debited yet, or may differ from the debit.
		 * When it cannot be taken, the error notice stops the payment: WC_Form_Handler::pay_action()
		 * calls the gateway only when there is none. Gateways that skip this hook are caught by
		 * the paid-status hold.
		 *
		 * @param WC_Order $order order about to be paid.
		 * @return void
		 * @since 1.7.6
		 */
		public function debit_partial_payment_before_order_pay( $order ) {
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			if ( ! $this->lock_order_for_payment( $order->get_id() ) ) {
				wc_add_notice( $this->get_partial_payment_stop_message( 'busy:' ), 'error' );
				return;
			}
			if ( $this->is_partial_payment_debited_on_paid_status() ) {
				$this->record_started_wallet_share( $order->get_id() );
				return;
			}
			$this->debit_partial_payment_for_order( $order, true );

			$state = $this->get_fresh_partial_payment_review_state( $order->get_id() );
			if ( $this->does_review_state_stop_payment( $state ) ) {
				wc_add_notice( $this->get_partial_payment_stop_message( $state ), 'error' );
				return;
			}
			$this->record_started_wallet_share( $order->get_id() );
		}

		/**
		 * Debit the wallet partial-payment amount for an order exactly once.
		 *
		 * Shared by the order-placement path (`woocommerce_order_processed`) and the
		 * payment-complete path (`maybe_debit_partial_payment_on_status`). Serialised by
		 * a per-order `GET_LOCK` and guarded by the `_partial_pay_through_wallet_compleate`
		 * meta so duplicate checkout calls or racing status webhooks cannot double-debit.
		 * When the debit is refused, `woo_wallet_partial_payment_debit_failed` fires instead of
		 * overdrafting the wallet: a paid order is put on-hold; at checkout and order-pay the
		 * order stays payable and the caller stops the payment (1.7.7). On success the
		 * base-currency amount actually debited is stored on the order so refunds can reverse
		 * it without FX drift.
		 *
		 * Only the checkout path ($reconcile = true) may adjust an existing debit to a changed
		 * fee: that is where WooCommerce resumes an order. A paid-status call never moves money
		 * for an already-debited order (an admin's recalculate must not silently re-debit);
		 * verify_partial_payment_on_paid_status() holds a mismatch instead.
		 *
		 * @param WC_Order $order     order.
		 * @param bool     $reconcile adjust an existing debit whose fee was raised (checkout and order-pay).
		 * @return void
		 * @since 1.6.4
		 */
		private function debit_partial_payment_for_order( $order, bool $reconcile = false ) {
			global $wpdb;
			$debited = false;

			$partial_payment_amount = (float) get_order_partial_payment_amount( $order->get_id() );
			// A marked order is not skipped here: WooCommerce rebuilds the fee lines of a
			// resumed pending/failed order, so the marker alone does not prove the CURRENT
			// fee was debited. It is reconciled under the lock below.
			if ( $partial_payment_amount <= 0 && ! $order->get_meta( '_partial_pay_through_wallet_compleate' ) ) {
				return;
			}

			$lock_name    = 'woo_wallet_debit_partial_' . absint( $order->get_id() );
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order->get_id() );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== (string) $got_lock ) {
				return;
			}

			try {
				// Re-fetch inside the lock, meta AND fee lines, so a concurrent debit or a
				// concurrent rebuild of the fee lines is seen (1.7.6).
				wp_cache_delete( 'order-items-' . absint( $order->get_id() ), 'orders' );
				$locked_order = WOO_Wallet_Helper::get_order_for_update( $order->get_id() );
				// Cancelled meanwhile (customer cancel link racing the checkout): never debit.
				if ( ! $locked_order || $locked_order->has_status( array( 'cancelled', 'refunded', 'trash' ) ) ) {
					return;
				}
				$partial_payment_amount = (float) get_order_partial_payment_amount( $locked_order->get_id() );
				// Wallet share already returned (cancel refund, refund button) and the order then
				// reopened or resumed: never take it again. Every refund path refuses a refunded
				// order, so a second debit could never be given back (1.7.6). Held for review by
				// get_partial_payment_review_state(); an admin's manual status change releases it.
				if ( ! $locked_order->get_meta( '_partial_pay_through_wallet_compleate' ) && $locked_order->get_meta( '_woo_wallet_partial_payment_refunded' ) ) {
					if ( $partial_payment_amount > 0 && ! $locked_order->get_meta( '_woo_wallet_partial_payment_redebit_refused' ) ) {
						$locked_order->update_meta_data( '_woo_wallet_partial_payment_redebit_refused', 1 );
						$locked_order->save();
						WOO_Wallet_Helper::add_wallet_order_note( $locked_order, __( 'The wallet amount on this order was already refunded to the wallet, so it was not taken again. Held for review.', 'woo-wallet' ) );
					}
					return;
				}
				if ( $locked_order->get_meta( '_partial_pay_through_wallet_compleate' ) ) {
					if ( ! $reconcile ) {
						return;
					}
					// Unchanged fee (duplicate checkout call): no-op.
					// Raised fee: the earlier debit is reversed and debited again below at the
					// new amount, so the order always carries exactly one live debit.
					// Lowered fee: the debit stays and the caller stops the payment.
					$locked_order = $this->reverse_stale_partial_payment_debit( $locked_order, $partial_payment_amount );
					if ( ! $locked_order ) {
						return;
					}
				}
				if ( $partial_payment_amount <= 0 ) {
					return;
				}

				// No customer (guest, or deleted account): debit( 0 ) would charge whoever is paying.
				$transaction_id = ! $locked_order->get_customer_id() ? false : $this->debit(
					$locked_order->get_customer_id(),
					$partial_payment_amount,
					__( 'For order payment #', 'woo-wallet' ) . $locked_order->get_order_number(),
					array(
						'for'      => 'partial_payment',
						'currency' => $locked_order->get_currency( 'edit' ),
						'order_id' => $locked_order->get_order_number(),
						'on_saved' => function ( $transaction_id ) use ( $locked_order ) {
							// Bind the ledger row to this order: order meta can be copied to other
							// orders (subscription renewals, order duplicators), the row cannot.
							update_wallet_transaction_meta( $transaction_id, '_partial_payment_order_id', $locked_order->get_id(), $locked_order->get_customer_id() );
							WOO_Wallet_Helper::update_order_meta_data( $locked_order, '_partial_pay_through_wallet_compleate', $transaction_id, false );
							$locked_order->delete_meta_data( '_woo_wallet_partial_payment_debit_failed' );
							// The base-currency amount actually debited, so refunds reverse the exact
							// value without re-converting at a later (drifted) FX rate.
							$base = $this->get_transaction_base_amount( $transaction_id );
							if ( $base ) {
								WOO_Wallet_Helper::update_order_meta_data( $locked_order, '_partial_payment_base_amount', $base['amount'], false );
								WOO_Wallet_Helper::update_order_meta_data( $locked_order, '_partial_payment_base_currency', $base['currency'], false );
							}
							WOO_Wallet_Helper::save_order_money_state( $locked_order );
						},
					)
				);

				if ( $transaction_id ) {
					/* translators: wallet amount */
					WOO_Wallet_Helper::add_wallet_order_note( $locked_order, sprintf( __( '%s paid through wallet', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $partial_payment_amount, $locked_order ) ) );
					$debited = true;
					do_action( 'woo_wallet_partial_payment_completed', $transaction_id, $locked_order );
				} else {
					// Debit refused (locked wallet, or balance spent before payment
					// cleared). Hold the order for review rather than undercharging.
					// Only claim "insufficient balance" when the balance really is short.
					// debit() also returns false on a lock timeout, a failed insert or a
					// guest order, and blaming the customer's balance for those sends
					// support down the wrong path.
					if ( is_wallet_account_locked( $locked_order->get_customer_id() ) ) {
						$fail_note = __( 'Wallet partial payment could not be debited (wallet is locked).', 'woo-wallet' );
					} elseif ( $this->get_wallet_balance( $locked_order->get_customer_id(), 'edit' ) < $partial_payment_amount ) {
						$fail_note = __( 'Wallet partial payment could not be debited (insufficient balance).', 'woo-wallet' );
					} else {
						$fail_note = __( 'Wallet partial payment could not be debited (the wallet refused the transaction).', 'woo-wallet' );
					}
					// Read by verify_partial_payment_on_paid_status(): a gateway that moves the
					// order to processing after this hook (COD) must not un-hold it.
					$locked_order->update_meta_data( '_woo_wallet_partial_payment_debit_failed', 1 );
					if ( $reconcile ) {
						// Before the gateway: the caller stops the payment. Stays payable, because
						// WooCommerce answers the next click on an on-hold order with "order received".
						$locked_order->save();
						WOO_Wallet_Helper::add_wallet_order_note( $locked_order, $fail_note . ' ' . __( 'The payment was stopped.', 'woo-wallet' ) );
					} else {
						$locked_order->update_status( 'on-hold', $fail_note . ' ' . __( 'Held for review.', 'woo-wallet' ) . ' ' );
					}
					do_action( 'woo_wallet_partial_payment_debit_failed', $locked_order, $partial_payment_amount );
				}
			} finally {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}

			// Cancelled after the status check above (its cancel hook saw no marker, or timed
			// out on the debit lock): refund now. The refund claims under both locks, so a
			// cancel still waiting for them cannot refund the same debit again (1.7.6).
			if ( $debited ) {
				$fresh = WOO_Wallet_Helper::get_order_for_update( $order->get_id() );
				if ( $fresh && $fresh->has_status( 'cancelled' ) ) {
					$this->process_cancelled_order( $order->get_id() );
				}
			}
		}

		/**
		 * Hold a paid order whose wallet fee was not debited in full.
		 *
		 * Defence in depth for the debit funnel. The checkout hook that debits (and may put
		 * the order on hold) runs BEFORE the gateway's process_payment(), so an offline
		 * gateway such as COD can move a held order straight to processing. This re-checks
		 * when the order reaches processing/completed and holds it when:
		 *  - it has a debit, and the amount debited is not the "Via wallet" fee now on the
		 *    order (same comparison as reverse_stale_partial_payment_debit()); or
		 *  - the debit was refused at checkout (`_woo_wallet_partial_payment_debit_failed`)
		 *    and a wallet fee is still on the order; or
		 *  - it carries a wallet fee and no debit was ever taken for it; or
		 *  - a payment was started with a higher wallet share than the order has now (1.7.7).
		 *
		 * Only an admin's manual status change releases it (WooCommerce's `manual` flag:
		 * order edit screen, list actions, bulk actions). That release is recorded against
		 * the exact debit and fee it was given for, so a gateway calling payment_complete()
		 * again (webhook after the return redirect; on-hold is a payment_complete status)
		 * holds the order again, and so does any later change of debit or fee. Also holds
		 * an order whose wallet share was refunded by a cancellation and that a gateway
		 * then moved to a paid status, and one whose wallet share was refunded and that was
		 * then reopened or resumed (the debit is refused, never taken twice), and one whose
		 * wallet share was refunded while it was unpaid. Orders whose debit has no row of their
		 * own to compare, orders whose wallet share was refunded while paid, and undebited orders
		 * that were already accepted (processing to completed) are left alone.
		 *
		 * Hooked at priority 11 on processing/completed: after the payment_complete-mode
		 * debit (maybe_debit_partial_payment_on_status, 10), before cashback (12).
		 *
		 * @param int           $order_id          order id.
		 * @param WC_Order|null $order             order instance passed by the status hook.
		 * @param array|null    $status_transition WC's transition (from, to, note, manual).
		 * @return void
		 * @since 1.7.6
		 */
		public function verify_partial_payment_on_paid_status( $order_id, $order = null, $status_transition = null ) {
			// Read fresh meta (the gateway's instance may predate the debit); write through
			// the instance the gateway holds so its in-memory status does not disagree.
			$fresh = WOO_Wallet_Helper::get_order_for_update( $order_id );
			if ( ! $fresh || ! $fresh->has_status( array( 'processing', 'completed' ) ) ) {
				return;
			}
			$state = $this->get_partial_payment_review_state( $fresh );
			if ( '' === $state || $this->is_partial_payment_debit_still_due( $state, $fresh->get_status() ) ) {
				// Accepted with its share covered: a merchant's later edit of the wallet fee is not a
				// lowered payment. Kept while the share is still to be taken.
				if ( '' === $state ) {
					$this->forget_started_wallet_shares( $fresh );
				}
				return;
			}
			// Not being paid now, only moved on: accepted before 1.7.6 checked for a missing debit.
			$from = is_array( $status_transition ) ? (string) ( $status_transition['from'] ?? '' ) : '';
			if ( 0 === strpos( $state, 'undebited:' ) && ! $this->is_partial_payment_debited_on_paid_status() && in_array( $from, array( 'processing', 'completed' ), true ) ) {
				return;
			}

			$target = $order instanceof WC_Order && $order->get_id() === $fresh->get_id() ? $order : $fresh;
			if ( $this->is_manual_status_change( $status_transition ) ) {
				// An admin moved it on knowingly: record what they released, do not fight them.
				if ( 0 === strpos( $state, 'short:' ) ) {
					// Released for the payments started so far; a later one is checked again.
					$this->forget_started_wallet_shares( $fresh );
				} else {
					$target->update_meta_data( '_woo_wallet_partial_payment_review_released', $state );
				}
				$target->save();
				WOO_Wallet_Helper::add_wallet_order_note( $target, __( 'The wallet amount on this order was not fully paid from the wallet. Released by a manual status change.', 'woo-wallet' ) );
				return;
			}
			$target->update_meta_data( '_woo_wallet_partial_payment_review_noted', $state );
			$target->update_status( 'on-hold', $this->get_partial_payment_hold_note( $state ) );
		}

		/**
		 * Tell the admin about an undebited wallet amount before they accept an on-hold order.
		 *
		 * Bank transfer, cheque and manual-capture gateways go straight to on-hold, where the
		 * paid-status checks do not look, and the admin's next status change counts as a release.
		 *
		 * @param int $order_id order id.
		 * @return void
		 * @since 1.7.6
		 */
		public function note_undebited_partial_payment_on_hold( $order_id ) {
			$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
			$state = $order ? $this->get_partial_payment_review_state( $order ) : '';
			$short = 0 === strpos( $state, 'short:' );
			if ( ! $short && ( 0 !== strpos( $state, 'undebited:' ) || $this->is_partial_payment_debited_on_paid_status() ) ) {
				return;
			}
			if ( $order->get_meta( '_woo_wallet_partial_payment_review_noted' ) === $state ) {
				return;
			}
			$order->update_meta_data( '_woo_wallet_partial_payment_review_noted', $state );
			$order->save_meta_data();
			WOO_Wallet_Helper::add_wallet_order_note( $order, $short ? $this->get_partial_payment_hold_note( $state ) : __( 'The wallet amount on this order has not been taken from the wallet. Check it before you accept the payment.', 'woo-wallet' ) );
		}

		/**
		 * Keep an under-paid order out of processing/completed when a gateway completes it.
		 *
		 * Filters `woocommerce_payment_complete_order_status` and
		 * `woocommerce_cod_process_payment_order_status`, so the order goes to on-hold
		 * directly: no processing emails, no processing listeners, no cashback for an order
		 * whose wallet share was not taken. verify_partial_payment_on_paid_status() remains
		 * the fallback for gateways that set the status themselves.
		 *
		 * @param string            $status   status the gateway is about to set.
		 * @param int|WC_Order|null $order    order or order id (the filters differ).
		 * @param WC_Order|null     $instance order instance (payment_complete filter only).
		 * @return string
		 * @since 1.7.6
		 */
		public function hold_underpaid_partial_payment_status( $status, $order = null, $instance = null ) {
			if ( ! in_array( $status, array( 'processing', 'completed' ), true ) ) {
				return $status;
			}
			// WooCommerce also asks this filter, on every status change of an order with no
			// date_paid, which status counts as paid (WC_Order::maybe_set_date_paid()). Answering
			// on-hold there would stamp date_paid on an order merely awaiting payment (cheque,
			// bank transfer). payment_complete() sets date_paid before it asks, so an instance
			// without one is that query: leave the answer alone.
			if ( $instance instanceof WC_Order && ! $instance->get_date_paid( 'edit' ) ) {
				return $status;
			}
			$order_id = $order instanceof WC_Order ? $order->get_id() : absint( $order );
			$fresh    = $order_id ? WOO_Wallet_Helper::get_order_for_update( $order_id ) : false;
			$state    = $fresh ? $this->get_partial_payment_review_state( $fresh ) : '';
			if ( '' === $state && $fresh && $this->is_wallet_payment_short( $fresh ) ) {
				$short = 'total:' . $fresh->get_total( 'edit' ); // One note per total: gateways replay payment_complete().
				if ( $fresh->get_meta( '_woo_wallet_partial_payment_review_noted' ) === $short ) {
					return 'on-hold';
				}
				$fresh->update_meta_data( '_woo_wallet_partial_payment_review_noted', $short );
				$fresh->save_meta_data();
				WOO_Wallet_Helper::add_wallet_order_note( $fresh, __( 'This order was paid from the wallet before its total was raised, and nothing more was taken now. Held for review. Collect the difference before you accept the order.', 'woo-wallet' ) );
				return 'on-hold';
			}
			if ( '' === $state ) {
				return $status;
			}
			if ( 0 === strpos( $state, 'undebited:' ) && $this->is_partial_payment_debited_on_paid_status() ) {
				return $status; // Taken by the status hook this status is about to fire, and verified after it.
			}
			// One note per review state: gateways replay payment_complete() (webhook after the
			// return redirect) and other code may ask this filter too.
			if ( $fresh->get_meta( '_woo_wallet_partial_payment_review_noted' ) !== $state ) {
				$fresh->update_meta_data( '_woo_wallet_partial_payment_review_noted', $state );
				$fresh->save_meta_data();
				WOO_Wallet_Helper::add_wallet_order_note( $fresh, $this->get_partial_payment_hold_note( $state ) );
			}
			return 'on-hold';
		}

		/**
		 * Why an order's wallet share is not covered by its own debit, or '' when it is.
		 *
		 * The returned string identifies the exact state (debit id and fee, or the failed /
		 * cancelled / undebited condition and fee), so an admin's release can be matched to it and any
		 * later change of debit or fee is reviewed again. A release already recorded for
		 * the current state returns ''.
		 *
		 * @param WC_Order $order fresh order.
		 * @return string
		 * @since 1.7.6
		 */
		private function get_partial_payment_review_state( $order ): string {
			wp_cache_delete( 'order-items-' . absint( $order->get_id() ), 'orders' );
			$fee   = (float) get_order_partial_payment_amount( $order->get_id() );
			$state = '';
			if ( $order->get_meta( '_woo_wallet_partial_payment_refunded' ) ) {
				// Refunded by a cancellation, then pushed to a paid status (a customer's cancel
				// link racing a COD checkout): the wallet share is back in the wallet. Also without a
				// wallet fee: it may have been dropped after a gateway payment for the rest was opened.
				if ( $order->get_meta( '_woo_wallet_partial_payment_cancel_reversed' ) ) {
					$state = 'cancelled:' . wc_format_decimal( $fee );
				} elseif ( $fee > 0 && ( $order->get_meta( '_woo_wallet_partial_payment_redebit_refused' ) || $order->get_meta( '_woo_wallet_partial_payment_refunded_unpaid' ) ) ) {
					// Refunded, then resumed or reopened (the debit was refused), or refunded while
					// unpaid and then paid by the other gateway without its wallet share (1.7.6).
					$state = 'refunded:' . wc_format_decimal( $fee );
				}
			} elseif ( $this->partial_payment_debit_is_deleted( $order ) ) {
				// An admin deleted the debit, so the share is back in the wallet (1.7.7). On a paid
				// order that is the merchant's decision, as for a refund of the share.
				if ( $fee > 0 && absint( $order->get_meta( '_woo_wallet_partial_debit_deleted_unpaid' ) ) === absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) ) ) {
					$state = 'undebited:' . wc_format_decimal( $fee );
				}
			} elseif ( $order->get_meta( '_partial_pay_through_wallet_compleate' ) ) {
				$debit = $this->get_partial_payment_debit_row( $order );
				if ( $debit && ! ( strtoupper( (string) $debit->original_currency ) === strtoupper( (string) $order->get_currency( 'edit' ) )
					&& abs( (float) $debit->original_amount - $fee ) < 1e-6 ) ) {
					$state = 'debit:' . absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) ) . ':' . wc_format_decimal( $fee );
				}
			} elseif ( $fee > 0 ) {
				// No debit: refused, or never attempted (WooCommerce added the fee outside the
				// checkout hooks, or the debit lock timed out).
				$state = ( $order->get_meta( '_woo_wallet_partial_payment_debit_failed' ) ? 'failed:' : 'undebited:' ) . wc_format_decimal( $fee );
			}
			// Nothing wrong with the fee now on the order (or its debit is simply not due yet), but a
			// payment was started when it was higher and may be the one that pays the order (1.7.7).
			if ( '' === $state || ( 0 === strpos( $state, 'undebited:' ) && $this->is_partial_payment_debited_on_paid_status() ) ) {
				$started = $this->get_uncovered_started_share( $order, $fee );
				if ( '' !== $started ) {
					$state = 'short:' . $started . ':' . wc_format_decimal( $fee );
				}
			}
			if ( '' !== $state && $order->get_meta( '_woo_wallet_partial_payment_review_released' ) === $state ) {
				return ''; // Already reviewed and released for exactly this state.
			}
			return $state;
		}

		/**
		 * Is an undebited wallet share simply not due yet at $status?
		 *
		 * Only when it is taken at a paid status and the store's
		 * `wallet_debit_partial_payment_status` filter leaves $status out (e.g. completed only).
		 *
		 * @param string $state  from get_partial_payment_review_state().
		 * @param string $status order status.
		 * @return bool
		 * @since 1.7.6
		 */
		private function is_partial_payment_debit_still_due( string $state, string $status ): bool {
			return 0 === strpos( $state, 'undebited:' ) && $this->is_partial_payment_debited_on_paid_status()
				&& ! in_array( $status, (array) apply_filters( 'wallet_debit_partial_payment_status', array( 'processing', 'completed' ) ), true );
		}

		/**
		 * Was this status change made by a person in wp-admin, not a gateway, webhook or checkout?
		 *
		 * WooCommerce passes `manual` in the transition array on its status hooks; it is true for
		 * the order edit screen, list status actions and bulk actions, and false for
		 * payment_complete(), gateways, webhooks, COD and the REST API.
		 *
		 * @param array|null $status_transition transition passed by `woocommerce_order_status_{to}`.
		 * @return bool
		 * @since 1.7.6
		 */
		private function is_manual_status_change( $status_transition ): bool {
			if ( is_array( $status_transition ) && array_key_exists( 'manual', $status_transition ) ) {
				return (bool) $status_transition['manual'];
			}
			// ponytail: WC builds without the 3rd hook arg; an admin screen request is the closest proxy.
			return is_admin() && ! wp_doing_ajax() && current_user_can( 'edit_shop_orders' );
		}

		/**
		 * Reverse an order's partial-payment debit when the wallet fee on the order is now
		 * higher than the amount that debit was taken for.
		 *
		 * WooCommerce reuses a pending/failed order on a checkout retry when the cart hash
		 * matches, and rebuilds its fee and shipping lines while keeping its meta. Without
		 * this, a larger "Via wallet" fee on the resumed order would never be debited.
		 *
		 * Compared in the order currency against the debit row's `original_amount`, so FX
		 * drift between two paid-status hooks never reads as a change. The reversal credits
		 * the row's own ledger amount and currency, so it returns exactly what was taken.
		 * Takes the per-order refund lock (always after the debit lock) so a concurrent
		 * cancel/refund cannot also reverse the same debit. Does not fire
		 * `woo_wallet_partial_payment_completed`.
		 *
		 * Caller must hold the `woo_wallet_debit_partial_<id>` lock.
		 *
		 * @param WC_Order $order       order carrying `_partial_pay_through_wallet_compleate`.
		 * @param float    $current_fee wallet fee now on the order, in the order currency.
		 * @return WC_Order|false Fresh order with the marker cleared (caller debits
		 *                        $current_fee), or false when nothing more must happen
		 *                        (fee unchanged or lowered, or order held for review).
		 * @since 1.7.6
		 */
		private function reverse_stale_partial_payment_debit( $order, float $current_fee ) {
			global $wpdb;

			$transaction_id = absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) );
			$debit          = $this->get_partial_payment_debit_row( $order );
			// ponytail: no debit row with an order-currency amount = nothing to compare against; leave as before 1.7.6.
			if ( ! $debit ) {
				return false;
			}
			if ( strtoupper( (string) $debit->original_currency ) === strtoupper( (string) $order->get_currency( 'edit' ) )
				&& abs( (float) $debit->original_amount - $current_fee ) < 1e-6 ) {
				return false;
			}
			// Only a raised fee on an unpaid order may move the debit. A gateway payment opened for
			// the old remainder can still complete: return any of the wallet share now and the store
			// is paid short. The kept debit no longer matches the fee, so the order is held if paid,
			// and cancelling it gives the customer the amount back.
			if ( strtoupper( (string) $debit->original_currency ) !== strtoupper( (string) $order->get_currency( 'edit' ) )
				|| $current_fee < (float) $debit->original_amount
				|| $order->get_date_paid( 'edit' )
				|| ! $order->has_status( array_merge( array( 'checkout-draft' ), (array) apply_filters( 'woocommerce_valid_order_statuses_for_payment', array( 'pending', 'failed' ), $order ) ) ) ) { // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core filter.
				return false;
			}

			$order_id     = $order->get_id();
			$lock_name    = 'woo_wallet_refund_partial_' . absint( $order_id );
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order_id );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== (string) $got_lock ) {
				$order->update_status( 'on-hold', __( 'The wallet amount on this order changed, but the earlier wallet payment could not be adjusted. Held for review.', 'woo-wallet' ) );
				return false;
			}

			try {
				$locked_order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( ! $locked_order || absint( $locked_order->get_meta( '_partial_pay_through_wallet_compleate' ) ) !== $transaction_id ) {
					return false; // Reversed or refunded by a concurrent request.
				}
				if ( $this->partial_payment_debit_is_deleted( $locked_order ) ) {
					return false; // Deleted while this request waited for the lock: its money is already back (1.7.7). A purge is not: it keeps the money out.
				}
				if ( (float) $locked_order->get_meta( '_woo_wallet_partial_refunded_total' ) > 0 || $locked_order->get_meta( '_woo_wallet_partial_payment_refunded' ) ) {
					$locked_order->update_status( 'on-hold', __( 'The wallet amount on this order changed after part of the wallet payment was refunded. Held for review.', 'woo-wallet' ) );
					return false;
				}

				$base_amount   = $locked_order->get_meta( '_partial_payment_base_amount' );
				$base_currency = $locked_order->get_meta( '_partial_payment_base_currency' );
				// Clear before the credit so no other path can reverse this debit a second time.
				$locked_order->delete_meta_data( '_partial_pay_through_wallet_compleate' );
				$locked_order->delete_meta_data( '_partial_payment_base_amount' );
				$locked_order->delete_meta_data( '_partial_payment_base_currency' );
				if ( ! WOO_Wallet_Helper::save_order_claim( $locked_order ) ) {
					return false; // Still tied to its debit, which no longer matches the fee: the caller stops the payment.
				}

				$restore = function () use ( $locked_order, $transaction_id, $base_amount, $base_currency ) {
					// Keep the order tied to its real debit, and hold it for review.
					$locked_order->update_meta_data( '_partial_pay_through_wallet_compleate', $transaction_id );
					if ( '' !== $base_amount ) {
						$locked_order->update_meta_data( '_partial_payment_base_amount', $base_amount );
						$locked_order->update_meta_data( '_partial_payment_base_currency', $base_currency );
					}
					WOO_Wallet_Helper::save_order_money_state( $locked_order );
					$locked_order->update_status( 'on-hold', __( 'The wallet amount on this order changed, but the earlier wallet payment could not be adjusted. Held for review.', 'woo-wallet' ) );
				};
				// credit() no longer lets a listener's exception out (1.7.7). Kept in case something
				// else throws after the row is saved: record whether it was.
				$recorded = 0;
				$track    = function ( $id, $user_id ) use ( &$recorded, $debit ) {
					if ( ! $recorded && (int) $user_id === (int) $debit->user_id ) {
						$recorded = (int) $id;
					}
				};
				add_action( 'woo_wallet_transaction_recorded', $track, PHP_INT_MIN, 2 );
				try {
					$credit_id = $this->credit(
						(int) $debit->user_id,
						(float) $debit->amount,
						__( 'Wallet amount changed for order #', 'woo-wallet' ) . $locked_order->get_order_number(),
						array(
							'for'      => 'partial_payment_refund',
							'currency' => $debit->currency,
							'order_id' => $locked_order->get_order_number(),
						)
					);
				} catch ( \Throwable $e ) {
					if ( $recorded ) {
						$this->mark_partial_payment_debit_returned( $transaction_id, (int) $debit->user_id, $order_id );
						// Reversed: the order must not point at that debit again (a cancel would
						// refund it twice). Its fee is now unpaid, so hold it as a failed debit.
						$locked_order->update_meta_data( '_woo_wallet_partial_payment_debit_failed', 1 );
						$locked_order->update_status( 'on-hold', __( 'The earlier wallet payment on this order was returned, but the new wallet amount was not taken. Held for review.', 'woo-wallet' ) );
					} else {
						// Not saved (throwing filter, DB error): keep the order tied to its debit,
						// or the next checkout would debit again. A fatal/timeout cannot be
						// caught; that window is the same as the cancel path's claim-before-credit.
						$restore();
					}
					throw $e;
				} finally {
					remove_action( 'woo_wallet_transaction_recorded', $track, PHP_INT_MIN );
				}

				if ( ! $credit_id ) {
					$restore(); // Credit refused (e.g. locked wallet).
					return false;
				}
				$this->mark_partial_payment_debit_returned( $transaction_id, (int) $debit->user_id, $order_id );

				/**
				 * The order's wallet payment was returned because its fee changed on a resumed
				 * checkout. Same signature as the proportional-refund event, so listeners that
				 * undo per-debit bookkeeping (Pro boost lots) treat it as a refund of the debit
				 * they last saw on `woo_wallet_partial_payment_completed`. A new debit, and a
				 * second `woo_wallet_partial_payment_completed`, follow when a fee remains.
				 *
				 * @since 1.7.6 also fired for a resume reversal.
				 */
				do_action( 'woo_wallet_partial_payment_refunded', $locked_order->get_id(), $credit_id, (float) $debit->original_amount );

				WOO_Wallet_Helper::add_wallet_order_note( $locked_order,
					sprintf(
						/* translators: 1: previous wallet amount, 2: new wallet amount */
						__( 'Wallet amount on this order changed from %1$s to %2$s. The earlier wallet payment was returned to the wallet.', 'woo-wallet' ),
						wc_price( (float) $debit->original_amount, woo_wallet_wc_price_args( $locked_order->get_customer_id(), array( 'currency' => $debit->original_currency ) ) ),
						WOO_Wallet_Helper::order_note_price( $current_fee, $locked_order )
					)
				);
				return $locked_order;
			} finally {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}

		/**
		 * The live partial-payment debit row an order's marker points at.
		 *
		 * @param WC_Order $order order.
		 * @return object|null Row (user_id, amount, currency, original_amount, original_currency),
		 *                     or null when there is no live debit with an order-currency amount
		 *                     (no marker, deleted row, or a row older than the original_* columns).
		 * @since 1.7.6
		 */
		private function get_partial_payment_debit_row( $order ) {
			global $wpdb;
			$transaction_id = absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) );
			if ( ! $transaction_id ) {
				return null;
			}
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, type, amount, currency, original_amount, original_currency, deleted FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE transaction_id = %d", $transaction_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( ! $row || 'debit' !== $row->type || (int) $row->deleted || null === $row->original_amount || '' === (string) $row->original_currency ) {
				return null;
			}
			// original_amount is DECIMAL(16,8): 1e8 and up was clamped on insert, so it cannot
			// be compared with the fee. Treat it as no row (fee-line fallback, no reconcile).
			if ( (float) $row->original_amount >= 99999999 ) {
				return null;
			}
			// ponytail: debits written before 1.7.6 carry no binding; they keep the pre-1.7.6
			// behaviour (no reconcile, reversals sized from the fee line), as for any legacy row.
			if ( absint( get_wallet_transaction_meta( $transaction_id, '_partial_payment_order_id', 0 ) ) !== absint( $order->get_id() ) ) {
				return null;
			}
			return $row;
		}

		/**
		 * Does the order's debit marker point at a debit that belongs to a DIFFERENT order?
		 *
		 * True when the marker was copied from another order (renewal, duplicate): this
		 * order paid nothing from the wallet, so nothing may be reversed or refunded for it.
		 *
		 * @param WC_Order $order order.
		 * @return bool
		 * @since 1.7.6
		 */
		private function partial_payment_marker_is_foreign( $order ): bool {
			$transaction_id = absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) );
			if ( ! $transaction_id ) {
				return false;
			}
			$owner = absint( get_wallet_transaction_meta( $transaction_id, '_partial_payment_order_id', 0 ) );
			return $owner && $owner !== absint( $order->get_id() );
		}

		/**
		 * Has any of this live debit already gone back to the wallet: cancel, refund button,
		 * refund, or a checkout retry that replaced it?
		 *
		 * Partial payment: every path that returns the whole debit takes the order's marker off
		 * it first. Full payment: refund_order_to_wallet()'s counters. When the order no longer
		 * exists only what is kept on the payment itself tells. Call inside the order's refund lock.
		 *
		 * @param array $payment        find_order_of_debit().
		 * @param int   $transaction_id live debit.
		 * @return bool
		 * @since 1.7.7
		 */
		private function is_order_debit_returned( array $payment, int $transaction_id ): bool {
			$done = 'full' === $payment['kind'] ? get_wallet_transaction_meta( $transaction_id, '_order_payment_refunded' ) : null;
			if ( is_array( $done ) && ! empty( $done['undone'] ) ) {
				return $done['base'] > 0; // A refund was deleted: the counters on the orders may still hold it.
			}
			if ( $done ) {
				return true; // On this order, on one split from it, or on one deleted since.
			}
			$order = empty( $payment['order_gone'] ) ? WOO_Wallet_Helper::get_order_for_update( $payment['order_id'] ) : null;
			if ( $order && 'full' === $payment['kind'] ) {
				// The counter first, whatever the order looks like now: it may since have been paid by
				// card, moved to another gateway or given to another customer.
				if ( (float) $order->get_meta( '_woo_wallet_refunded_base_total' ) > 0 ) {
					return true;
				}
				// No counter: refunds from before 1.7.5 count too. A total of 0 is not a refund.
				$row = absint( $order->get_transaction_id( 'edit' ) ) === $transaction_id && (float) $order->get_total( 'edit' ) > 0 ? get_wallet_transaction( $transaction_id ) : null;
				return $row && $this->wallet_refund_share( $order, $row, 0.0 )['done_base'] > 0;
			}
			if ( ! $order ) {
				return (bool) get_wallet_transaction_meta( $transaction_id, '_partial_payment_returned' );
			}
			return absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) ) !== $transaction_id
				|| (float) $order->get_meta( '_woo_wallet_partial_refunded_total' ) > 0
				|| (float) $order->get_meta( '_woo_wallet_partial_refunded_base_total' ) > 0
				// The Refund button of 1.2.6 to 1.6.8 kept the marker and stored only the id of its
				// credit. A debit newer than that credit was taken after a reopen, and is live.
				|| absint( $order->get_meta( '_partial_payment_refund_id' ) ) > $transaction_id;
		}

		/**
		 * Record on an order that its wallet debit was deleted on its own (1.7.7): the row no
		 * longer counts in SUM(credit - debit), so the money is back and no reversal or refund
		 * may return it again.
		 *
		 * Only delete_transaction() calls this. woo_wallet_purge_user_transactions() does not:
		 * its carry-over row keeps the balance net of the debit, so the money is not back.
		 *
		 * Caller holds the order's refund lock, so no cancel or refund can read the order
		 * between the delete and this stamp.
		 *
		 * @param array $payment        find_order_of_debit().
		 * @param int   $transaction_id deleted debit.
		 * @return void
		 * @since 1.7.7
		 */
		private function mark_order_debit_deleted( array $payment, int $transaction_id ): void {
			if ( ! empty( $payment['order_gone'] ) ) {
				return;
			}
			$order_id = $payment['order_id'];
			$key      = 'partial' === $payment['kind'] ? '_woo_wallet_partial_debit_deleted' : '_woo_wallet_payment_debit_deleted';
			// Meta only, not save(): WC_Order::save() runs third-party hooks and swallows an Exception
			// they throw, storing nothing. The row is already deleted, so a failure here cannot be
			// an error; it is logged, because an unstamped order can be returned twice.
			$error = 'not saved';
			try {
				$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( ! $order ) {
					return; // Order deleted: nothing left to return the debit from.
				}
				$order->update_meta_data( $key, $transaction_id );
				if ( 'partial' === $payment['kind'] && $this->is_order_unpaid_for_wallet_share( $order ) ) {
					// Read by get_partial_payment_review_state(): paying only the rest must not complete it.
					$order->update_meta_data( '_woo_wallet_partial_debit_deleted_unpaid', $transaction_id );
				}
				$order->save_meta_data();
				$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( $order && absint( $order->get_meta( $key ) ) === $transaction_id ) {
					return;
				}
			} catch ( Throwable $e ) {
				$error = $e->getMessage();
			}
			wc_get_logger()->error( sprintf( 'Order #%d: could not record that wallet debit %d was deleted (%s). Check the order before cancelling or refunding it.', $order_id, $transaction_id, $error ), array( 'source' => 'woo-wallet' ) );
		}

		/**
		 * Was the order's own wallet debit deleted by delete_transaction()?
		 *
		 * Read from the order, not from the row's `deleted` flag: a purge soft-deletes rows
		 * without giving the money back, a hard delete leaves no row, and the order's
		 * customer may have been changed since.
		 *
		 * @param WC_Order $order order.
		 * @return bool
		 * @since 1.7.7
		 */
		private function partial_payment_debit_is_deleted( $order ): bool {
			$transaction_id = absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) );
			return $transaction_id && absint( $order->get_meta( '_woo_wallet_partial_debit_deleted' ) ) === $transaction_id;
		}

		/**
		 * Record on a partial-payment debit that some of it goes back to the wallet.
		 *
		 * The order's own meta tells the same, until the order is deleted: then only this stops
		 * delete_transaction() from giving the money back a second time.
		 *
		 * @param int $transaction_id Debit.
		 * @param int $user_id        Its customer.
		 * @param int $order_id       Order it paid: names it for a debit without a link (before 1.7.6).
		 * @return void
		 * @since 1.7.7
		 */
		private function mark_partial_payment_debit_returned( int $transaction_id, int $user_id, int $order_id ): void {
			if ( $transaction_id && ! get_wallet_transaction_meta( $transaction_id, '_partial_payment_returned' ) ) {
				update_wallet_transaction_meta( $transaction_id, '_partial_payment_returned', $order_id, $user_id );
			}
		}

		/**
		 * An order is about to be deleted for good: keep on its partial-payment debits that they
		 * went back. Returns from before 1.7.7 are only recorded on the order.
		 *
		 * The posts screen deletes without the WooCommerce hook, so this also runs on
		 * before_delete_post, for every post type.
		 *
		 * @param int $order_id Order, or any post.
		 * @return void
		 * @since 1.7.7
		 */
		public function keep_partial_payment_return( $order_id ): void {
			global $wpdb;
			$order_id = absint( $order_id );
			if ( ! $order_id || ( 'before_delete_post' === current_action() && 'shop_order' !== get_post_type( $order_id ) ) ) {
				return;
			}
			// By the debit's link: a cancel takes the marker off the order. Debits from before 1.7.6
			// have none: by the marker, or by the order number in the description.
			$order  = wc_get_order( $order_id );
			$debits = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT t.transaction_id, t.user_id FROM {$wpdb->base_prefix}woo_wallet_transaction_meta m JOIN {$wpdb->base_prefix}woo_wallet_transactions t ON t.transaction_id = m.transaction_id WHERE m.meta_key = '_partial_payment_order_id' AND m.meta_value = %s AND t.blog_id = %d AND t.type = 'debit' AND t.deleted = 0
					UNION SELECT transaction_id, user_id FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE transaction_id = %d AND type = 'debit' AND deleted = 0
					UNION SELECT transaction_id, user_id FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id = %d AND user_id > 0 AND blog_id = %d AND type = 'debit' AND deleted = 0 AND (details LIKE %s OR transaction_id IN (SELECT transaction_id FROM {$wpdb->base_prefix}woo_wallet_transaction_meta WHERE meta_key = '_original_details' AND meta_value LIKE %s))",
					(string) $order_id,
					get_current_blog_id(),
					$order ? absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) ) : 0,
					$order ? $order->get_customer_id() : 0,
					get_current_blog_id(),
					'%#' . $order_id,
					'%#' . $order_id
				)
			);
			try {
				foreach ( $debits as $debit ) {
					$payment = $this->find_order_of_debit( (int) $debit->transaction_id );
					if ( $payment && 'partial' === $payment['kind'] && $payment['order_id'] === $order_id && $this->is_order_debit_returned( $payment, (int) $debit->transaction_id ) ) {
						$this->mark_partial_payment_debit_returned( (int) $debit->transaction_id, (int) $debit->user_id, $order_id );
					}
				}
			} catch ( Throwable $e ) { // Never stop the deletion.
				wc_get_logger()->error( sprintf( 'Order #%1$d is being deleted, and whether its wallet payment went back could not be recorded: %2$s', $order_id, $e->getMessage() ), array( 'source' => 'woo-wallet' ) );
			}
		}

		/**
		 * Flag an order's wallet share as refunded in full (the claim before the credit).
		 *
		 * Also records whether the order was unpaid at that moment (pending, on-hold, failed,
		 * cancelled, refunded, or a custom status with no payment date): a later move to a paid status would then complete it without
		 * its wallet share, so get_partial_payment_review_state() holds it. A share refunded
		 * on a paid order is the merchant's decision and is not held. Orders refunded before
		 * 1.7.6 carry no marker and are left alone. The caller saves the order.
		 *
		 * @param WC_Order $order Order, as the caller will save it.
		 * @return void
		 * @since 1.7.6
		 */
		public function mark_partial_payment_refunded( $order ): void {
			$order->update_meta_data( '_woo_wallet_partial_payment_refunded', true );
			if ( $this->is_order_unpaid_for_wallet_share( $order ) ) {
				$order->update_meta_data( '_woo_wallet_partial_payment_refunded_unpaid', true );
			}
		}

		/**
		 * Is the order unpaid at the moment its wallet share goes back?
		 *
		 * Named statuses, not "outside wc_get_is_paid_statuses()": a paid order may sit in a
		 * custom status ("shipped") that the store never registered as paid. There, the payment
		 * date tells it from an unpaid custom status ("awaiting payment").
		 *
		 * @param WC_Order $order Order.
		 * @return bool
		 * @since 1.7.7
		 */
		private function is_order_unpaid_for_wallet_share( $order ): bool {
			return $order->has_status( array( 'checkout-draft', 'pending', 'on-hold', 'failed', 'cancelled', 'refunded' ) )
				|| ( ! $order->has_status( wc_get_is_paid_statuses() ) && ! $order->get_date_paid( 'edit' ) );
		}

		/**
		 * Wallet amount the customer actually paid for an order, in the currency it was
		 * paid in (get_partial_payment_paid_currency()).
		 *
		 * The amount the live debit was taken for, not the "Via wallet" fee line now on the
		 * order: the fee line can be rebuilt (resumed checkout) or edited by an admin after
		 * the debit, and reversals keyed on it would skip or short a real debit. Falls back
		 * to the fee line when there is no debit row to read (not yet debited, or an order
		 * debited before the original_* columns existed).
		 * Returns 0 when the marker points at another order's debit (copied meta), or at a
		 * debit deleted by delete_transaction() (1.7.7).
		 *
		 * Used by every partial-payment reversal: cancellation, proportional WC refund and
		 * the fee-row refund button.
		 *
		 * @param WC_Order $order order.
		 * @return float
		 * @since 1.7.6
		 * @since 1.7.7 Reads the debit row even when the order currency changed since the
		 *              debit: the fee-line fallback then returned 0 once the fee was gone,
		 *              and a cancel returned nothing.
		 */
		public function get_partial_payment_paid_amount( $order ): float {
			if ( $this->partial_payment_marker_is_foreign( $order ) ) {
				return 0.0; // Marker copied from another order: nothing was paid for this one.
			}
			if ( $this->partial_payment_debit_is_deleted( $order ) ) {
				return 0.0; // Debit deleted by delete_transaction(): its money is already back (1.7.7).
			}
			$debit = $this->get_partial_payment_debit_row( $order );
			if ( $debit ) {
				return (float) $debit->original_amount;
			}
			return (float) get_order_partial_payment_amount( $order->get_id() );
		}

		/**
		 * Currency of get_partial_payment_paid_amount(): the debit row's original currency,
		 * else (fee-line fallback) the order currency.
		 *
		 * @param WC_Order $order order.
		 * @return string
		 * @since 1.7.7
		 */
		public function get_partial_payment_paid_currency( $order ): string {
			$debit = $this->partial_payment_marker_is_foreign( $order ) ? null : $this->get_partial_payment_debit_row( $order );
			return $debit ? strtoupper( (string) $debit->original_currency ) : (string) $order->get_currency( 'edit' );
		}

		/**
		 * Wallet share still owed: by a full reversal (cancellation, fee-row refund button),
		 * and the cap of a proportional refund.
		 *
		 * For a debit bound to this order (1.7.6+), sized from the base debited less the base
		 * already returned: the order-currency counter can be in another currency than the
		 * paid amount (order currency changed between refunds), and the fee line can be gone,
		 * so neither may decide that nothing is owed while base is left.
		 *
		 * Without a bound row (pre-1.7.6 debit, deleted row, copied marker) the base meta
		 * proves nothing about THIS order (renewals and duplicators copy it), so only the fee
		 * line counts, as before 1.7.7. 0 for a marker that belongs to another order.
		 *
		 * Call inside the per-order refund lock, before the claim.
		 *
		 * @param WC_Order $order order (locked, pre-claim).
		 * @return array{gross: float, currency: string, paid: float} gross in currency; paid is
		 *               get_partial_payment_paid_amount(), for prepare_partial_payment_reversal().
		 * @since 1.7.7
		 */
		public function get_partial_payment_unrefunded( $order ): array {
			$paid     = $this->get_partial_payment_paid_amount( $order );
			$currency = $this->get_partial_payment_paid_currency( $order );
			$owed     = array(
				'gross'    => 0.0,
				'currency' => $currency,
				'paid'     => $paid,
			);
			if ( $paid <= 0 ) {
				return $owed; // Copied marker, or no bound row and no fee line: nothing provable.
			}
			$base_amount   = (float) $order->get_meta( '_partial_payment_base_amount' );
			$base_refunded = $order->get_meta( '_woo_wallet_partial_refunded_base_total' );
			if ( $this->get_partial_payment_debit_row( $order ) && $base_amount > 0 && '' !== $base_refunded ) {
				$left = $base_amount - (float) $base_refunded;
				if ( $left >= pow( 10, -WOO_Wallet_Helper::get_ledger_decimals() ) - 1e-9 ) {
					$owed['gross'] = $paid * $left / $base_amount; // Base left, pro rata in the paid currency.
				}
				return $owed;
			}
			$owed['gross'] = max( 0.0, $paid - (float) $order->get_meta( '_woo_wallet_partial_refunded_total' ) );
			return $owed;
		}

		/**
		 * Note on an order whose debit marker is claimed with nothing returned: the wallet
		 * payment could not be matched to a debit this order made.
		 *
		 * @param WC_Order $order order.
		 * @return void
		 * @since 1.7.7
		 */
		public function note_unmatched_partial_payment( $order ): void {
			if ( $this->partial_payment_marker_is_foreign( $order ) ) {
				return; // Known copy of another order's marker: nothing was paid here, nothing to review.
			}
			WOO_Wallet_Helper::add_wallet_order_note( $order, __( 'The wallet payment on this order could not be matched to a wallet debit, so nothing was returned to the wallet. Review it manually.', 'woo-wallet' ) );
		}

		/**
		 * Read the stored (base-currency) amount and currency for a transaction row.
		 *
		 * @param int $transaction_id transaction id.
		 * @return array|false { amount, currency } or false.
		 * @since 1.6.4
		 */
		private function get_transaction_base_amount( $transaction_id ) {
			global $wpdb;
			if ( ! $transaction_id ) {
				return false;
			}
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT amount, currency FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE transaction_id = %d", $transaction_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $row ) {
				return array(
					'amount'   => (float) $row->amount,
					'currency' => $row->currency,
				);
			}
			return false;
		}

		/**
		 * Amount and currency to credit when reversing part of a wallet partial payment.
		 *
		 * FX-stable: reverses the stored base amount actually debited, pro rata, rather
		 * than re-converting the order-currency amount at today's rate. Cumulative: each
		 * credit is clamped to the base not yet returned, and the refund that completes
		 * the order-currency total returns the exact base remainder, so independently
		 * rounded splits can never sum to more (or less) than the debit. Falls back to
		 * the order currency for orders placed before the base meta existed.
		 *
		 * Shared by the proportional refund, cancellation and fee-row refund button.
		 * Call it inside the per-order refund lock BEFORE claiming (it reads the
		 * pre-claim `_woo_wallet_partial_refunded_total`); it stages the new
		 * `_woo_wallet_partial_refunded_base_total` on `$order`, which the caller's
		 * claim `save()` persists.
		 *
		 * @param WC_Order $order                  order (locked, pre-claim).
		 * @param float    $refund_gross           order-currency amount being returned now.
		 * @param float    $partial_payment_amount wallet amount originally paid, in the same currency as $refund_gross.
		 * @param bool|null $final                 true: return the whole base remainder (cancel, refund button, last
		 *                                         proportional refund); false: pro rata; null: decide from the
		 *                                         order-currency counter (before 1.7.7).
		 * @return array{amount: float, currency: string}
		 * @since 1.7.1
		 * @since 1.7.7 $final.
		 */
		public function prepare_partial_payment_reversal( $order, float $refund_gross, float $partial_payment_amount, ?bool $final = null ): array {
			$base_amount   = (float) $order->get_meta( '_partial_payment_base_amount' );
			$base_currency = (string) $order->get_meta( '_partial_payment_base_currency' );
			$debit_id      = absint( $order->get_meta( '_partial_pay_through_wallet_compleate' ) );
			if ( $base_amount <= 0 || ! $base_currency || $partial_payment_amount <= 0 ) {
				if ( $refund_gross > 0 && $this->accepts_currency( $this->get_partial_payment_paid_currency( $order ) ) ) {
					$this->mark_partial_payment_debit_returned( $debit_id, (int) $order->get_customer_id(), $order->get_id() );
				}
				return array(
					'amount'   => $refund_gross,
					'currency' => $this->get_partial_payment_paid_currency( $order ), // Currency of $refund_gross (1.7.7).
				);
			}

			$decimals       = WOO_Wallet_Helper::get_ledger_decimals();
			$order_refunded = (float) $order->get_meta( '_woo_wallet_partial_refunded_total' );
			$stored         = $order->get_meta( '_woo_wallet_partial_refunded_base_total' );
			// Orders partially refunded before 1.7.1 have no base counter: derive it pro rata.
			$base_refunded  = '' !== $stored
				? (float) $stored
				: round( $base_amount * min( 1.0, $order_refunded / $partial_payment_amount ), $decimals );
			// Floor, not round: a 1.7.4 debit may hold 3 decimals; never refund more than it took.
			$base_remaining = max( 0.0, floor( ( $base_amount - $base_refunded ) * pow( 10, $decimals ) + 1e-6 ) / pow( 10, $decimals ) );
			$is_final       = $final ?? ( $order_refunded + $refund_gross + 1e-6 >= $partial_payment_amount ); // Not 0.001: 3-dp currencies.

			$amount = $is_final
				? $base_remaining
				: min( round( $base_amount * ( $refund_gross / $partial_payment_amount ), $decimals ), $base_remaining );

			$order->update_meta_data( '_woo_wallet_partial_refunded_base_total', $base_refunded + $amount );
			if ( $amount > 0 && $this->accepts_currency( $base_currency ) ) {
				$this->mark_partial_payment_debit_returned( $debit_id, (int) $order->get_customer_id(), $order->get_id() );
			}
			return array(
				'amount'   => $amount,
				'currency' => $base_currency,
			);
		}

		/**
		 * Refund the wallet-paid portion proportionally on a partial WooCommerce refund.
		 *
		 * Hooks `woocommerce_order_refunded`. Opt-out via the
		 * `partial_payment_refund_on_partial_refund` setting (default on — symmetric with
		 * the full-cancellation refund). Idempotent on the refund id and capped so the
		 * cumulative wallet refund never exceeds the original wallet debit. Reverses the
		 * stored base amount (FX-stable) when available, falling back to an order-currency
		 * credit for orders created before this meta existed.
		 *
		 * @param int $order_id  order id.
		 * @param int $refund_id refund id.
		 * @return void
		 * @since 1.6.4
		 */
		public function process_partial_payment_refund( $order_id, $refund_id ) {
			if ( 'on' !== woo_wallet()->settings_api->get_option( 'partial_payment_refund_on_partial_refund', '_wallet_settings_general', 'on' ) ) {
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order || ! $order->get_meta( '_partial_pay_through_wallet_compleate' ) || $order->get_meta( '_woo_wallet_partial_payment_refunded' ) ) {
				return;
			}

			// What the wallet actually paid, not the current fee line (1.7.6).
			$via_wallet  = $this->get_partial_payment_paid_amount( $order );
			$order_total = (float) $order->get_total( 'edit' );
			if ( $via_wallet <= 0 || $order_total <= 0 ) {
				return;
			}

			$refund = wc_get_order( $refund_id );
			if ( ! $refund ) {
				return;
			}
			$refund_amount = abs( (float) $refund->get_amount() );
			if ( $refund_amount <= 0 ) {
				return;
			}

			if ( ! WOO_Wallet_Helper::lock_partial_payment( $order_id ) ) {
				$this->note_partial_payment_busy( $order_id, $refund_id );
				return;
			}

			try {
				$locked_order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( ! $locked_order || ! $locked_order->get_meta( '_partial_pay_through_wallet_compleate' ) || $locked_order->get_meta( '_woo_wallet_partial_payment_refunded' ) ) {
					return;
				}
				$via_wallet = $this->get_partial_payment_paid_amount( $locked_order );
				if ( $via_wallet <= 0 ) {
					return;
				}

				// Idempotency: never process the same refund id twice.
				$processed = array_map( 'strval', (array) $locked_order->get_meta( '_woo_wallet_partial_refund_ids' ) );
				if ( in_array( (string) $refund_id, $processed, true ) ) {
					return;
				}

				$already    = (float) $locked_order->get_meta( '_woo_wallet_partial_refunded_total' );
				$proration  = min( 1.0, $refund_amount / $order_total );
				// Order currency, unrounded: the LEDGER's decimals made a 6 USD share 1 USD on a 0-dp base,
				// and 6-dp shares summed short of $via_wallet by more than the is_final tolerance after a
				// few refunds. prepare_partial_payment_reversal() rounds/floors the base it returns (1.7.5).
				$refund_now = $via_wallet * $proration;
				// Cap so cumulative wallet refunds can never exceed the original debit. Sized from the
				// base left (1.7.7): the order counter may be in the order's previous currency.
				$owed       = $this->get_partial_payment_unrefunded( $locked_order );
				$refund_now = min( $refund_now, $owed['gross'] );
				$unfiltered = $refund_now;
				/**
				 * Wallet amount a proportional WC refund returns.
				 *
				 * Lowering it is honoured on every refund, including the one that completes the
				 * order: what it holds back stays on the order for cancel or the refund button.
				 *
				 * @param float    $refund_now Amount, in the currency the wallet share was paid in
				 *                             (since 1.7.7; the order currency unless it changed after the debit).
				 * @param WC_Order $order      Order.
				 * @param WC_Order_Refund $refund Refund.
				 */
				$refund_now = (float) apply_filters( 'woo_wallet_partial_payment_refund_amount', $refund_now, $locked_order, $refund );
				if ( $refund_now <= 0 ) {
					return;
				}
				// Final when it takes what is left, or when WC refunds now cover the order: the base
				// left after shares rounded down is larger than the last share, and it must still
				// come back. Both comparisons are same-currency (paid; order). Not the old counter
				// rule: a counter in another currency would make a half refund final. The order-total
				// rule only when no filter lowered the amount: final returns the whole remainder.
				$is_final = $refund_now + 1e-6 >= $owed['gross']
					|| ( $refund_now + 1e-6 >= $unfiltered && (float) $locked_order->get_total_refunded() + 1e-6 >= $order_total );

				$reversal = $this->prepare_partial_payment_reversal( $locked_order, $refund_now, $via_wallet, $is_final );
				if ( ! $this->accepts_currency( $reversal['currency'] ) ) {
					// Pre-1.6.4 order (no base meta) in a currency we cannot price: do not claim.
					WOO_Wallet_Helper::add_wallet_order_note( $locked_order, self::unpriceable_currency_message( $reversal['currency'] ) );
					return;
				}

				// Claim before credit so a concurrent cancel/refund cannot double-pay.
				$processed[] = (string) $refund_id;
				$new_total   = $already + $refund_now;
				$locked_order->update_meta_data( '_woo_wallet_partial_refunded_total', $new_total );
				$locked_order->update_meta_data( '_woo_wallet_partial_refund_ids', $processed );
				if ( $is_final ) {
					$this->mark_partial_payment_refunded( $locked_order );
				}
				if ( ! WOO_Wallet_Helper::save_order_claim( $locked_order ) ) {
					return;
				}
				if ( $reversal['amount'] <= 0 ) {
					return; // Under one ledger unit: claimed and counted, no 0.00 row; the final refund takes the remainder.
				}

				$transaction_id = $this->credit(
					$locked_order->get_customer_id(),
					$reversal['amount'],
					/* translators: order number */
					sprintf( __( 'Partial refund for order #%s credited to wallet', 'woo-wallet' ), $locked_order->get_order_number() ),
					array(
						'for'      => 'partial_payment_refund',
						'currency' => $reversal['currency'],
						'order_id' => $locked_order->get_order_number(),
					)
				);

				if ( $transaction_id ) {
					/* translators: wallet amount */
					WOO_Wallet_Helper::add_wallet_order_note( $locked_order, sprintf( __( '%s of the wallet payment refunded to the customer wallet (partial refund).', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $refund_now, $locked_order, $this->get_partial_payment_paid_currency( $locked_order ) ) ) );
					WOO_Wallet_Helper::save_order_money_state( $locked_order );
					do_action( 'woo_wallet_partial_payment_refunded', $order_id, $transaction_id, $refund_now );
				} else {
					WOO_Wallet_Helper::add_wallet_order_note( $locked_order, __( 'Wallet partial refund was claimed but the credit failed. Manual review required.', 'woo-wallet' ) );
					WOO_Wallet_Helper::save_order_money_state( $locked_order );
				}
			} finally {
				WOO_Wallet_Helper::unlock_partial_payment( $order_id );
			}
		}
		/**
		 * Tell staff a refund or cancel found the wallet payment locked by another request.
		 *
		 * Never "credit by hand": that request, or a later cancel or refund, may still return the
		 * same money. The Refund button and a cancel cannot return it twice.
		 *
		 * @since 1.7.7
		 * @param int $order_id  Order id.
		 * @param int $refund_id Refund id, 0 for a cancel.
		 * @return void
		 */
		private function note_partial_payment_busy( $order_id, $refund_id = 0 ): void {
			$order = WOO_Wallet_Helper::get_order_for_update( $order_id ); // The other request may have returned it.
			if ( ! $order || ! $order->get_meta( '_partial_pay_through_wallet_compleate' ) || $order->get_meta( '_woo_wallet_partial_payment_refunded' ) ) {
				return;
			}
			if ( $refund_id && in_array( (string) $refund_id, array_map( 'strval', (array) $order->get_meta( '_woo_wallet_partial_refund_ids' ) ), true ) ) {
				return;
			}
			if ( $this->get_partial_payment_unrefunded( $order )['gross'] <= 0 ) {
				$this->note_unmatched_partial_payment( $order ); // Nothing a later cancel would return.
				return;
			}
			$has_button = false; // The Refund button is drawn on the wallet line.
			foreach ( $order->get_items( 'fee' ) as $item_id => $item ) {
				$has_button = $has_button || is_partial_payment_order_item( $item_id, $item );
			}
			if ( $has_button ) {
				$how = __( 'To return all that is left of the wallet payment now, use the Refund button next to it (shown to users who can manage WooCommerce).', 'woo-wallet' );
			} elseif ( $order->has_status( 'cancelled' ) ) {
				$how = __( 'This order has no wallet line, so there is no Refund button. To return what is left of the wallet payment, change the order status to Pending payment, then to Cancelled. This also takes back any cashback of this order.', 'woo-wallet' );
			} elseif ( $order->has_status( 'refunded' ) ) {
				$how = __( 'This order has no wallet line, so there is no Refund button. To return what is left of the wallet payment, change the order status to Cancelled. This also takes back any cashback of this order.', 'woo-wallet' );
			} else {
				$how = __( 'This order has no wallet line, so there is no Refund button. Do not cancel the order only for this share.', 'woo-wallet' );
			}
			WOO_Wallet_Helper::add_wallet_order_note(
				$order,
				( $refund_id
					/* translators: %d: refund id */
					? sprintf( __( 'The wallet share of refund #%d was not returned, because the wallet payment was busy. A later cancel, or a refund of the rest of the order, returns it.', 'woo-wallet' ), $refund_id )
					: __( 'The wallet payment was busy when this order was cancelled. A later note says if it was returned after all.', 'woo-wallet' )
				) . ' ' . $how . ' ' . __( 'Do not credit it by hand.', 'woo-wallet' )
			);
		}

		/**
		 * Process cancelled order.
		 *
		 * Refunds the partial-payment amount and claws back cashback using the
		 * strategy defined by the `woo_wallet_cashback_clawback_strategy` filter.
		 *
		 * Strategy values:
		 *  - `partial`       (default): debit min(balance, cashback_total); log
		 *                    any gap to `_cashback_unreversed_amount` order meta
		 *                    and add an order note.
		 *  - `full_or_skip`  : debit only when balance >= cashback_total; otherwise
		 *                    skip with an explanatory order note (closes silent-
		 *                    failure bug C2 from the audit).
		 *  - `force_negative`: drive balance negative regardless of gate; requires
		 *                    the `cashback_clawback_allow_negative` setting to be
		 *                    enabled, otherwise falls back to `partial`.
		 *
		 * @param integer $order_id order_id.
		 * @return void
		 *
		 * @since 1.0.0
		 * @since 1.6.1 Replaced silent-fail with partial-debit + order-note policy;
		 *              added `woo_wallet_cashback_clawback_strategy` filter.
		 */
		public function process_cancelled_order( $order_id ) {
			global $wpdb;
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			/**
			 * Credit partial payment amount.
			 *
			 * Shares `woo_wallet_refund_partial_<id>` with
			 * `process_partial_payment_refund` so cancel and WC refund cannot
			 * race. Claims `_woo_wallet_partial_payment_refunded` before the
			 * ledger credit, and re-reads order meta via
			 * `WOO_Wallet_Helper::get_order_for_update()` so a stale WC order
			 * cache cannot re-admit a second credit after the first holder.
			 */
			// Gate on the debit marker, not the fee line: a debited order whose wallet line
			// was later removed or shrunk must still get its real debit back (1.7.6).
			// Checked only on the fresh read inside both locks: checkout clears the marker
			// while it reconciles, so a marker read before the lock can miss the new debit.
			{
				if ( ! WOO_Wallet_Helper::lock_partial_payment( $order_id ) ) {
					$this->note_partial_payment_busy( $order_id );
				} else {
					try {
						$locked_order = WOO_Wallet_Helper::get_order_for_update( $order_id );
						if ( $locked_order && $locked_order->get_meta( '_partial_pay_through_wallet_compleate' ) && ! $locked_order->get_meta( '_woo_wallet_partial_payment_refunded' ) ) {
							// Refund only the portion not already returned by earlier partial refunds,
							// sized from the debit itself (1.7.7: not 0 once the order currency changed
							// and the fee line went away).
							$owed             = $this->get_partial_payment_unrefunded( $locked_order );
							$already_refunded = (float) $locked_order->get_meta( '_woo_wallet_partial_refunded_total' );
							$refund_gross     = $owed['gross'];
							$reversal         = $refund_gross > 0 ? $this->prepare_partial_payment_reversal( $locked_order, $refund_gross, $owed['paid'], true ) : null;
							if ( $reversal && ! $this->accepts_currency( $reversal['currency'] ) ) {
								// Pre-1.6.4 order in a currency we cannot price: leave it unclaimed.
								WOO_Wallet_Helper::add_wallet_order_note( $locked_order, self::unpriceable_currency_message( $reversal['currency'] ) );
								return;
							}

							if ( ! $reversal ) {
								// Before the claim deletes the marker: a copied marker must not ask for a review.
								$this->note_unmatched_partial_payment( $locked_order );
							}

							// Claim before credit — first holder wins permanently.
							$this->mark_partial_payment_refunded( $locked_order );
							$locked_order->update_meta_data( '_woo_wallet_partial_refunded_total', $already_refunded + $refund_gross );
							$locked_order->delete_meta_data( '_partial_pay_through_wallet_compleate' );
							if ( $reversal ) {
								// Read by the paid-status hold: a gateway completing this order later
								// (COD racing the customer's cancel link) must not ship it unpaid.
								$locked_order->update_meta_data( '_woo_wallet_partial_payment_cancel_reversed', 1 );
							}
							if ( ! WOO_Wallet_Helper::save_order_claim( $locked_order ) ) {
								$reversal = null; // The cashback below is taken back all the same.
							}

							if ( $reversal ) {
								/* translators: Order number */
								$transaction_id = $this->credit(
									$locked_order->get_customer_id(),
									$reversal['amount'],
									// translators: %s: order number.
									sprintf( __( 'Your order with ID #%s has been cancelled and hence your wallet amount has been refunded!', 'woo-wallet' ), $locked_order->get_order_number() ),
									array(
										'for'      => 'partial_payment_refund',
										'currency' => $reversal['currency'],
										'order_id' => $order->get_order_number(),
									)
								);
								if ( $transaction_id ) {
									/* translators: wallet amount */
									WOO_Wallet_Helper::add_wallet_order_note( $locked_order, sprintf( __( 'Wallet amount %s has been credited to customer upon cancellation', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $refund_gross, $locked_order, $owed['currency'] ) ) );
								} else {
									WOO_Wallet_Helper::add_wallet_order_note( $locked_order, __( 'Wallet cancellation refund was claimed but the credit failed. Manual review required.', 'woo-wallet' ) );
								}
								WOO_Wallet_Helper::save_order_money_state( $locked_order ); // Must not throw: the cashback still has to be taken back.
							}
							$order = $locked_order;
						}
					} finally {
						WOO_Wallet_Helper::unlock_partial_payment( $order_id );
					}
				}
			}

			$this->claw_back_cancelled_cashback( $order_id );
		}

		/**
		 * After a cashback credit: another request may have cancelled the order meanwhile and given
		 * up waiting for the cashback lock. Caller holds that lock.
		 *
		 * @since 1.7.7
		 * @param int $order_id Order id.
		 * @return void
		 */
		private function claw_back_if_cancelled( $order_id ): void {
			$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
			if ( $order && $order->has_status( 'cancelled' ) && $this->is_cashback_refused_by_status( $order ) ) {
				$this->claw_back_cancelled_cashback( $order_id );
			}
		}

		/**
		 * Take the cashback of a cancelled order back.
		 *
		 * @since 1.7.7 Split from process_cancelled_order().
		 * @param int $order_id Order id.
		 * @return void
		 */
		private function claw_back_cancelled_cashback( $order_id ): void {
			global $wpdb;
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}
			// Under the per-order cashback lock, like process_refunded_order(): Recalculate
			// (adjust_cashback) and a late credit (wallet_cashback) take it too, so the total
			// read here cannot change before the clawback is written (1.7.6). Lock order is
			// cashback lock, then the user lock inside execute_cashback_clawback().
			$lock_name    = 'woo_wallet_cashback_' . absint( $order_id );
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order->get_customer_id() );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== $got_lock && 1 !== $got_lock ) {
				// Another request is crediting or taking back this cashback, and may finish the job: no
				// "by hand" here. Also when none is seen yet: that credit may just not be saved.
				WOO_Wallet_Helper::add_wallet_order_note( $order, __( 'The cashback of this order was busy when it was cancelled. If cashback was credited and no later note says it was taken back, change the order status to Pending payment, then to Cancelled. Do not take it back by hand.', 'woo-wallet' ) );
				return;
			}

			try {
				$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( ! $order || ! apply_filters( 'woo_wallet_debit_cashback_upon_cancellation', get_total_order_cashback_amount( $order_id ) ) ) {
					return;
				}

				$total_cashback_amount = get_total_order_cashback_amount( $order_id );
				if ( ! $total_cashback_amount ) {
					return;
				}

				$this->execute_cashback_clawback( $order, $total_cashback_amount, 'cancelled' );
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}

		/**
		 * Execute cashback clawback with strategy resolution.
		 *
		 * Central helper used by both `process_cancelled_order` and
		 * `process_refunded_order`. Reads the raw ledger SUM inside the per-user
		 * lock (never via `apply_filters('woo_wallet_current_balance')`) to
		 * determine available balance before deciding how much to debit.
		 *
		 * @param WC_Order $order         The order being clawed back.
		 * @param float    $clawback_amount Amount to attempt to debit.
		 * @param string   $reason         'cancelled' or 'refunded' — used in order notes.
		 * @param bool     $clear_markers  Whether to delete the cashback meta markers on success.
		 * @param int      $refund_id      Refund this clawback handles (recorded with the tracking), 0 for a cancel.
		 * @return bool|null True if any ledger movement was recorded; false otherwise; null when
		 *                   the clawback could not run (wallet lock not acquired or debit refused):
		 *                   it stays outstanding and an order note asks for a manual reversal.
		 *
		 * @since 1.6.1
		 * @since 1.7.4 Capped at what earlier clawbacks of the order left; returns null when it could not run.
		 */
		private function execute_cashback_clawback( $order, $clawback_amount, $reason = 'cancelled', $clear_markers = true, $refund_id = 0 ) {
			global $wpdb;

			$customer_id = (int) $order->get_customer_id();
			if ( ! $customer_id || $clawback_amount <= 0 ) {
				return false;
			}

			/**
			 * Filter the cashback clawback strategy.
			 *
			 * @since 1.6.1
			 * @param string   $strategy     'partial' | 'full_or_skip' | 'force_negative'.
			 * @param WC_Order $order         The order being clawed back.
			 * @param float    $clawback_amount Amount being reversed.
			 */
			$strategy = apply_filters( 'woo_wallet_cashback_clawback_strategy', 'partial', $order, $clawback_amount );

			// `force_negative` requires opt-in setting; fall back to `partial` when not enabled.
			if ( 'force_negative' === $strategy ) {
				$allow_negative = woo_wallet()->settings_api->get_option( 'cashback_clawback_allow_negative', '_wallet_settings_credit', 'no' );
				if ( 'on' !== $allow_negative ) {
					$strategy = 'partial';
				}
			}

			// Read raw balance inside a lock — see CLAUDE.md guidance on why we never
			// call apply_filters('woo_wallet_current_balance') inside a locked region.
			// Same lock name as recode_transaction(), per currency bucket in per_currency mode.
			$order_currency  = strtoupper( (string) $order->get_currency( 'edit' ) );
			$per_currency    = 'per_currency' === $this->get_currency_mode();
			$ledger_currency = $per_currency ? $order_currency : $this->resolve_base_currency();
			$lock_name       = 'woo_wallet_lock_user_' . $customer_id . ( $per_currency ? '_' . $order_currency : '' );
			$lock_timeout    = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $customer_id );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== $got_lock && 1 !== $got_lock ) {
				$this->add_clawback_not_completed_note( $order, $clawback_amount );
				return null;
			}

			$moved   = false;
			$refused = false;

			try {
				// Every clawback of this order (refund or cancel) takes at most what earlier ones
				// left: credited − taken back − already recorded as spent (no retry). The tracking
				// meta is kept in the ledger currency (like the credit rows) and converted at the
				// same rate as the total, so a rate change between clawbacks cannot over-claw.
				$fresh = WOO_Wallet_Helper::get_order_for_update( $order->get_id() );
				if ( $fresh ) {
					$order = $fresh;
				}
				// Store precision, not the shopper's: a switcher reports the ACTIVE currency's decimals,
				// which would make the clawback depend on whose session triggered it (1.7.5).
				$decimals        = WOO_Wallet_Helper::get_ledger_decimals();
				$convert         = function ( $amount, $from, $to ) {
					return $from === $to || ! class_exists( 'Woo_Wallet_Currency_Manager' ) ? (float) $amount : (float) Woo_Wallet_Currency_Manager::instance()->convert( $amount, $from, $to );
				};
				$total_cashback  = (float) get_total_order_cashback_amount( $order->get_id() );
				$clawed_back     = (float) $order->get_meta( '_cashback_clawed_back_amount' );
				$shortfall       = (float) $order->get_meta( '_cashback_clawback_shortfall' );
				$handled         = $convert( $clawed_back + $shortfall, $ledger_currency, $order_currency );
				// Cap AFTER rounding, with the unrounded remainder: rounding the capped value could
				// round it up past what was credited ($1.616 = £4.04 -> $1.62 = £4.05). The debit
				// converts the remainder back to exactly the credited base amount (1.7.5).
				$clawback_amount = min( round( (float) $clawback_amount, 6 ), round( $total_cashback - $handled, 6 ) ); // Order currency: not $decimals (ledger).
				// And never more, in the ledger unit, than is left: floored, since a 1.7.4 row may
				// hold 3 decimals (3.335) that the debit's half-up quantize would make 3.34.
				$pow         = pow( 10, $decimals );
				$left_ledger = max( 0.0, floor( ( $convert( $total_cashback, $order_currency, $ledger_currency ) - $clawed_back - $shortfall ) * $pow + 1e-6 ) / $pow );
				if ( $clawback_amount > 0 && $this->to_ledger_amount( $clawback_amount, $order_currency )['amount'] > $left_ledger ) {
					$clawback_amount = $order_currency === $ledger_currency ? $left_ledger : round( $convert( $left_ledger, $ledger_currency, $order_currency ), 6 );
				}
				if ( $clawback_amount > 0 && $this->to_ledger_amount( $clawback_amount, $order_currency )['amount'] <= 0 ) {
					$clawback_amount = 0.0; // Float residue that would store a 0.00 debit.
				}
				$claim_refund    = function () use ( $order, $refund_id ) {
					$done = array_filter( array_map( 'absint', (array) $order->get_meta( '_cashback_clawback_refunds' ) ) );
					if ( $refund_id && ! in_array( absint( $refund_id ), $done, true ) ) {
						$order->update_meta_data( '_cashback_clawback_refunds', array_merge( $done, array( absint( $refund_id ) ) ) );
					}
				};
				if ( $clawback_amount <= 0 ) {
					$claim_refund();
					WOO_Wallet_Helper::save_order_money_state( $order );
					return false;
				}

				// Note text: "partly reversed" whenever less than the order's whole
				// cashback is taken back (e.g. a prorated partial refund).
				$reversed_note = function ( $amount ) use ( $order, $total_cashback, $reason ) {
					if ( $total_cashback - $amount > 0.001 ) {
						/* translators: 1: amount taken back, 2: order's total cashback */
						return sprintf( __( 'Cashback partly reversed: %1$s of %2$s.', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $amount, $order ), WOO_Wallet_Helper::order_note_price( $total_cashback, $order ) );
					}
					return 'refunded' === $reason
						/* translators: %s: amount taken back */
						? sprintf( __( 'Cashback %s fully reversed upon refund.', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $amount, $order ) )
						/* translators: %s: amount taken back */
						: sprintf( __( 'Cashback %s fully reversed upon cancellation.', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $amount, $order ) );
				};

				// Raw SUM — the only race-free source of truth (see recode_transaction comment at line 661).
				$balance = $per_currency
					? (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0 AND currency=%s", $customer_id, $ledger_currency ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					: (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $customer_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				// Decide in the LEDGER unit, as the debit stores it: an order-currency balance floored at
				// the ledger's decimals hid 0.67 USD of a 1000 JPY balance (0-dp base), so the clawback
				// took 900 JPY and booked 600 as spent (1.7.5).
				// Floored: a 1.7.4 row may leave 3.335 (or 1000.55 JPY), which the debit's half-up
				// quantize would make 3.34 and the gate refuse.
				$balance_ledger = max( 0.0, floor( $balance * pow( 10, $decimals ) + 1e-6 ) / pow( 10, $decimals ) );
				$claw_ledger    = $this->to_ledger_amount( $clawback_amount, $order_currency )['amount'];
				// The row is durable once inserted, and a later recorded listener may throw out of
				// debit(): save the tracking and the refund claim first, from the hook itself.
				$debit_and_track = function ( $amount, $spent = 0.0, $ledger_amount = null ) use ( $order, $customer_id, $clawed_back, $shortfall, $convert, $order_currency, $ledger_currency, $claim_refund, $clear_markers, &$refused ) {
					$tracked = false;
					$track   = function ( $transaction_id, $user_id, $stored_amount, $type ) use ( &$tracked, $order, $customer_id, $clawed_back, $shortfall, $spent, $convert, $order_currency, $ledger_currency, $claim_refund, $clear_markers ) {
						if ( $tracked || (int) $user_id !== $customer_id || 'debit' !== $type ) {
							return;
						}
						$tracked = true;
						if ( $clear_markers ) { // A reopen credits again: see get_clawback_refusal().
							$credits = array();
							foreach ( array( '_general_cashback_transaction_id', '_coupon_cashback_transaction_id', '_cashback_adjustment_transaction_id' ) as $key ) {
								$credits = array_merge( $credits, array_filter( array_map( 'absint', (array) $order->get_meta( $key ) ) ) );
							}
							$cancel = array(
								'order_id' => $order->get_id(),
								'credits'  => $credits,
							);
							update_wallet_transaction_meta( $transaction_id, '_cashback_cancel_order', $cancel, $customer_id );
							foreach ( $credits as $id ) { // A debit that lowered the cashback: the same.
								$row = get_wallet_transaction( $id );
								if ( $row && 'debit' === $row->type ) {
									update_wallet_transaction_meta( $id, '_cashback_cancel_order', $cancel, $customer_id );
								}
							}
						}
						$order->update_meta_data( '_cashback_clawed_back_amount', $clawed_back + (float) $stored_amount );
						if ( $spent > 0.001 ) {
							$order->update_meta_data( '_cashback_clawback_shortfall', $shortfall + $convert( $spent, $order_currency, $ledger_currency ) );
						}
						$claim_refund();
						WOO_Wallet_Helper::save_order_money_state( $order );
					};
					add_action( 'woo_wallet_transaction_recorded', $track, PHP_INT_MIN, 4 );
					try {
						// Debit in the LEDGER currency: base is never refused, so a cashback credited
						// in the checkout session (active-currency fallback) is still taken back
						// from wp-admin or a webhook. Same conversion the debit would apply (1.7.5).
						$transaction_id = $this->debit(
							$customer_id,
							$ledger_amount ?? ( $order_currency === $ledger_currency ? $amount : $convert( $amount, $order_currency, $ledger_currency ) ),
							// translators: %s: order number.
							sprintf( __( 'Cashback for #%s debited upon cancellation', 'woo-wallet' ), $order->get_order_number() ),
							array(
								'currency' => $ledger_currency,
								'for'      => 'refund',
								'order_id' => $order->get_order_number(),
							)
						);
					} finally {
						remove_action( 'woo_wallet_transaction_recorded', $track, PHP_INT_MIN );
					}
					$refused = ! $transaction_id;
					return $transaction_id;
				};

				if ( 'force_negative' === $strategy ) {
					// Allow the debit to go negative for this single call only.
					$allow_negative_cb = function ( $disallow, $amount, $bal ) {
						return false; // never disallow.
					};
					add_filter( 'woo_wallet_disallow_negative_transaction', $allow_negative_cb, PHP_INT_MAX, 3 );
					$debit_result = $debit_and_track( $clawback_amount );
					remove_filter( 'woo_wallet_disallow_negative_transaction', $allow_negative_cb, PHP_INT_MAX );

					if ( $debit_result ) {
						WOO_Wallet_Helper::add_wallet_order_note( $order,
							'cancelled' === $reason
								/* translators: 1: formatted amount */
								? sprintf( __( 'Cashback %s fully reversed upon cancellation (wallet driven negative by setting).', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $clawback_amount, $order ) )
								: $reversed_note( $clawback_amount )
						);
						$moved = true;
					}
				} elseif ( 'full_or_skip' === $strategy ) {
					if ( $balance_ledger >= $claw_ledger ) { // Both in the ledger unit.
						if ( $debit_and_track( $clawback_amount ) ) {
							WOO_Wallet_Helper::add_wallet_order_note( $order, $reversed_note( $clawback_amount ) );
							$moved = true;
						}
					} else {
						/* translators: 1: formatted cashback total, 2: formatted available balance */
						WOO_Wallet_Helper::add_wallet_order_note( $order, sprintf( __( 'Cashback reversal skipped: cashback total is %1$s but customer balance is only %2$s (full_or_skip policy). No ledger row written.', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $clawback_amount, $order ), wc_price( max( 0, $balance ), woo_wallet_wc_price_args( $customer_id, array( 'currency' => $ledger_currency ) ) ) ) ); // The balance in the ledger currency.
					}
				} else {
					// 'partial' (default): debit whatever is available. Balance-limited: debit the
					// ledger balance itself, so no re-conversion can round past it.
					$debit_ledger = null;
					$debit_amount = $clawback_amount;
					if ( $balance_ledger < $claw_ledger ) {
						$debit_ledger = $balance_ledger;
						$debit_amount = $balance_ledger <= 0 ? 0.0 : ( $order_currency === $ledger_currency ? $balance_ledger : round( $convert( $balance_ledger, $ledger_currency, $order_currency ), 6 ) );
					}
					// Only what the balance could not cover is "spent" (never retried); a debit that
					// failed for another reason stays outstanding, whole, for a later clawback.
					$spent = max( 0.0, $clawback_amount - $debit_amount );

					if ( $debit_amount > 0 ) {
						$moved = (bool) $debit_and_track( $debit_amount, $spent, $debit_ledger );
					} elseif ( $spent > 0.001 ) {
						$order->update_meta_data( '_cashback_clawback_shortfall', $shortfall + $convert( $spent, $order_currency, $ledger_currency ) );
					}

					$unreversed = $clawback_amount - ( $moved ? $debit_amount : 0 );
					if ( $unreversed > 0.001 && ! $refused ) {
						WOO_Wallet_Helper::update_order_meta_data( $order, '_cashback_unreversed_amount', $unreversed, false );
						WOO_Wallet_Helper::save_order_money_state( $order );
						/* translators: 1: formatted debit amount, 2: formatted unreversed amount */
						WOO_Wallet_Helper::add_wallet_order_note( $order, sprintf( __( 'Cashback partially reversed: %1$s debited from wallet. %2$s could not be recovered because the customer had already spent the cashback.', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $moved ? $debit_amount : 0, $order ), WOO_Wallet_Helper::order_note_price( $unreversed, $order ) ) );
					} elseif ( $moved ) {
						WOO_Wallet_Helper::add_wallet_order_note( $order, $reversed_note( $clawback_amount ) );
					}
				}
				if ( $refused ) {
					$this->add_clawback_not_completed_note( $order, $clawback_amount );
				} else {
					$claim_refund();
				}
				WOO_Wallet_Helper::save_order_money_state( $order ); // Tracking meta lands before the next clawback can read it.
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}

			if ( $moved && $clear_markers ) {
				// Clearing the markers lets wallet_cashback() credit the order again (e.g. reopened);
				// reset the tracking with them so that new credit is clawed back in full.
				// Adjustment ids go too: get_total_order_cashback_amount() counts them, and with
				// the tracking reset a stale one would be clawed again on every re-cancel (1.7.6).
				// What was spent stays known, in the ledger currency, or a reopen would credit it again (1.7.7).
				// Same for what refunds took back before this cancel: that share is not due again.
				$shortfall = (float) $order->get_meta( '_cashback_clawback_shortfall' ) + $clawed_back;
				if ( $shortfall > 0 ) {
					$kept = $convert( $this->get_kept_cashback( $order ), $order_currency, $ledger_currency );
					$kept = implode( '|', array( $order->get_id(), $customer_id, $ledger_currency, wc_format_decimal( $kept + $shortfall, 6 ) ) );
					$order->update_meta_data( '_cashback_kept_after_cancel', $kept );
					// First, and on its own: with the markers gone and this not stored, a reopen would
					// credit everything. With the markers kept, it credits nothing.
					WOO_Wallet_Helper::save_order_money_state( $order );
					if ( $order->get_meta( '_cashback_kept_after_cancel' ) !== $kept ) {
						return $moved;
					}
				}
				$order->delete_meta_data( '_general_cashback_transaction_id' );
				$order->delete_meta_data( '_coupon_cashback_transaction_id' );
				$order->delete_meta_data( '_cashback_adjustment_transaction_id' );
				$order->delete_meta_data( '_cashback_clawed_back_amount' );
				$order->delete_meta_data( '_cashback_clawback_shortfall' );
				WOO_Wallet_Helper::save_order_money_state( $order );
			} elseif ( $clear_markers && 'full_or_skip' !== $strategy ) {
				// Even when no movement was recorded in partial mode, save the
				// order to persist the unreversed-amount meta and the order note.
				$order->save();
			} else {
				// full_or_skip skip case — just save the note.
				$order->save();
			}

			return $refused ? null : $moved;
		}

		/**
		 * Tell the merchant a cashback clawback could not run and nothing retries it.
		 *
		 * @param WC_Order $order  Order.
		 * @param float    $amount Amount not taken back, in the order currency.
		 * @return void
		 *
		 * @since 1.7.4
		 */
		private function add_clawback_not_completed_note( $order, $amount ) {
			/* translators: %s: amount not taken back */
			WOO_Wallet_Helper::add_wallet_order_note( $order, sprintf( __( 'Cashback reversal of %s did not complete: the wallet was busy or refused the debit. Nothing was taken back; please reverse it manually.', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $amount, $order ) ) );
		}

		/**
		 * Staff were asked to take a refund's cashback share back by hand: a later credit of the
		 * order must not take it too. On the refund, because the order may be busy.
		 *
		 * @since 1.7.7
		 * @param WC_Order_Refund $refund Refund.
		 * @return void
		 */
		private function mark_clawback_by_hand( $refund ): void {
			$refund->update_meta_data( '_woo_wallet_clawback_by_hand', 1 );
			$refund->save_meta_data();
		}

		/**
		 * Process refunded order (R3).
		 *
		 * Hooks `woocommerce_order_refunded`. Off by default — merchants opt in via
		 * the `cashback_clawback_on_refund` setting. When enabled, claws back
		 * cashback prorated against the refunded fraction of the order total.
		 *
		 * @param int $order_id  Order id.
		 * @param int $refund_id Refund id (WC_Order_Refund post id).
		 * @return void
		 *
		 * @since 1.6.1
		 */
		public function process_refunded_order( $order_id, $refund_id ) {
			global $wpdb;

			// Feature is off by default for upgrade safety.
			if ( 'on' !== woo_wallet()->settings_api->get_option( 'cashback_clawback_on_refund', '_wallet_settings_credit', 'no' ) ) {
				return;
			}

			$order = WOO_Wallet_Helper::get_order_for_update( $order_id ); // Without records copied from another order (1.7.7).
			if ( ! $order ) {
				return;
			}

			$total_cashback = get_total_order_cashback_amount( $order_id );
			if ( ! $total_cashback ) {
				return;
			}

			$order_total = (float) $order->get_total( 'edit' );
			if ( $order_total <= 0 ) {
				return;
			}

			$refund = wc_get_order( $refund_id );
			if ( ! $refund ) {
				return;
			}
			$refund_amount = abs( (float) $refund->get_amount() );
			if ( $refund_amount <= 0 ) {
				return;
			}

			// Prorated clawback: clawback = total_cashback * ( refund / order_total ).
			$proration = min( 1.0, $refund_amount / $order_total );
			// A share of the whole cashback, also after a reopen credited only the rest (1.7.7); capped below.
			$clawback  = round( ( $total_cashback + $this->get_kept_cashback( $order ) ) * $proration, 6 ); // Order currency: not the ledger's decimals; the debit quantizes in the ledger unit (1.7.5).

			/**
			 * Filter the cashback clawback amount on refund.
			 *
			 * Marketplace plugins (e.g. Dokan vendor refunds) can zero this out so
			 * platform-funded cashback is not clawed back for vendor-side refunds.
			 *
			 * @since 1.6.1
			 * @param float            $clawback Prorated cashback amount to reverse.
			 * @param WC_Order         $order    Parent order.
			 * @param WC_Order_Refund  $refund   Refund object.
			 */
			$clawback = (float) apply_filters( 'woo_wallet_cashback_refund_clawback_amount', $clawback, $order, $refund );
			if ( $clawback <= 0 ) {
				return;
			}

			// Acquire the same per-order cashback lock from R1 so that a concurrent
			// re-credit (e.g. a late webhook) serializes against this reversal.
			$lock_name    = 'woo_wallet_cashback_' . absint( $order_id );
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order->get_customer_id() );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== $got_lock && 1 !== $got_lock ) {
				$this->add_clawback_not_completed_note( $order, $clawback );
				$this->mark_clawback_by_hand( $refund );
				return;
			}

			try {
				// One clawback per refund, even when woocommerce_order_refunded fires twice for it.
				// Duplicates serialize on this order lock. The id is saved together with the tracking, and
				// not at all when the clawback could not run: WooCommerce does not re-fire this hook, so that
				// case gets an order note, and only a manual re-fire of the hook would take the share.
				$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				$done  = $order ? array_map( 'absint', (array) $order->get_meta( '_cashback_clawback_refunds' ) ) : array();
				if ( ! $order || in_array( absint( $refund_id ), $done, true ) ) {
					return;
				}

				// Route through the shared clawback helper (same partial/skip/negative strategy logic).
				if ( null === $this->execute_cashback_clawback( $order, $clawback, 'refunded', false, $refund_id ) ) {
					$this->mark_clawback_by_hand( $refund );
				}
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}

		/**
		 * Adjust cashback by writing a compensating ledger row (R4).
		 *
		 * Replaces the old direct `update_wallet_transaction(amount=...)` pattern
		 * with an append-only credit or debit row tagged `cashback_adjustment`.
		 * Acquiring the per-order lock ensures the adjustment serializes with
		 * any concurrent `wallet_cashback()` call for the same order.
		 *
		 * When `$delta === 0.0` the method is a no-op and returns false.
		 *
		 * @param WC_Order $order   Order whose cashback is being adjusted.
		 * @param float    $delta   Positive = credit extra; negative = debit back.
		 * @param string   $reason  Human-readable reason stored in transaction details.
		 * @param float|null $target Cashback the order should total; when given, the delta is recomputed
		 *                         under the lock from the net total and $delta is only a hint (1.7.6).
		 * @return int|false New adjustment transaction id, or false on no-op / failure.
		 *
		 * @since 1.6.1
		 */
		public function adjust_cashback( $order, $delta, $reason = '', $target = null ) {
			global $wpdb;

			$delta = (float) $delta;
			if ( null === $target && abs( $delta ) < 0.001 ) {
				return false; // No-op: skip writing a zero-amount row.
			}

			$order_id     = (int) $order->get_id();
			$customer_id  = (int) $order->get_customer_id();
			$lock_name    = 'woo_wallet_cashback_' . $order_id;
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $customer_id );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== $got_lock && 1 !== $got_lock ) {
				return false;
			}

			$transaction_id = false;

			try {
				$fresh = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( $fresh ) {
					$order = $fresh;
				}
				if ( null !== $target ) {
					// Delta from the net total read under the lock: a second click, or two
					// concurrent ones, finds the first adjustment and writes nothing (1.7.6).
					// Kept cashback counts as credited; what was spent is not taken again (1.7.7).
					$delta = $this->get_cashback_target( $order, (float) $target ) - (float) get_total_order_cashback_amount( $order_id );
					if ( abs( $delta ) < 0.001 || ( $delta > 0 && $this->is_cashback_refused_by_status( $order ) ) ) {
						return false;
					}
				}
				$amount = abs( $delta );
				$ledger = $this->to_ledger_amount( $amount, $order->get_currency( 'edit' ) );
				if ( $ledger['priceable'] && $ledger['amount'] <= 0 ) {
					return false; // Under one ledger unit (FX rounding residue): no 0.00 row (1.7.6).
				}
				$note   = $reason
					/* translators: 1: order number, 2: reason */
					? sprintf( __( 'Cashback adjustment for order #%1$s (%2$s)', 'woo-wallet' ), $order->get_order_number(), $reason )
					/* translators: 1: order number */
					: sprintf( __( 'Cashback adjustment for order #%s', 'woo-wallet' ), $order->get_order_number() );

				$args = array(
					'for'      => 'cashback_adjustment',
					'currency' => $order->get_currency( 'edit' ),
					'order_id' => $order->get_order_number(),
					// Counted by get_total_order_cashback_amount(), so the order's cashback total
					// (Recalculate, cancel/refund clawback) is net of every adjustment (1.7.6).
					'on_saved' => function ( $transaction_id ) use ( $order ) {
						$this->append_cashback_transaction_id( $order, '_cashback_adjustment_transaction_id', $transaction_id );
					},
				);

				if ( $delta > 0 ) {
					$transaction_id = $this->credit( $customer_id, $amount, $note, $args );
				} else {
					$transaction_id = $this->debit( $customer_id, $amount, $note, $args );
				}
				if ( $transaction_id && $delta > 0 ) {
					$this->claw_back_if_cancelled( $order_id );
				}
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}

			return $transaction_id;
		}

		/**
		 * Atomically move funds from one user's wallet to another.
		 *
		 * Wraps the debit + credit pair in a single InnoDB transaction and
		 * holds per-user GET_LOCKs (in deterministic id order, to avoid
		 * deadlock when A→B and B→A interleave) so that a concurrent
		 * recode_transaction() on either user serializes against the transfer.
		 * The balance check is inside the lock — there is no TOCTOU window.
		 *
		 * On failure, both inserts are rolled back so the ledger is never
		 * left half-applied. Cache updates and hooks fire only after COMMIT.
		 *
		 * @param int    $from_user_id Sender user id.
		 * @param int    $to_user_id   Recipient user id.
		 * Currency contract (same as credit()/debit()): $amount and $credit_amount are
		 * in `$args['currency']`, else the active storefront currency. In single_base
		 * mode both are converted to base and quantized BEFORE the balance gate, so the
		 * gate compares like with like; a currency with no known rate is refused.
		 *
		 * @param float  $amount       Positive amount to move (sender-side; charge is included by caller).
		 * @param string $debit_note   Detail string for the sender's debit row.
		 * @param string $credit_note  Detail string for the recipient's credit row.
		 * @param float  $credit_amount Optional recipient credit amount (defaults to $amount). Caller passes a smaller value when a transfer charge is taken.
		 * @param array  $args         Extra args forwarded to the inserted rows. `currency` names the currency of the amounts.
		 * @return array|false { 'debit' => int, 'credit' => int } on success, false on any failure.
		 * @throws Exception Re-throws any exception raised by underlying $wpdb calls after rolling back.
		 */
		public function transfer( $from_user_id, $to_user_id, $amount, $debit_note, $credit_note, $credit_amount = null, $args = array() ) {
			global $wpdb;

			$from_user_id  = absint( $from_user_id );
			$to_user_id    = absint( $to_user_id );
			$amount        = (float) $amount;
			$credit_amount = null === $credit_amount ? $amount : (float) $credit_amount;

			if ( ! $from_user_id || ! $to_user_id || $from_user_id === $to_user_id ) {
				return false;
			}
			// is_finite(): INF/NAN pass `<= 0`; only a MySQL syntax error stopped them before.
			if ( ! is_finite( $amount ) || ! is_finite( $credit_amount ) || $amount <= 0 || $credit_amount < 0 ) {
				return false;
			}
			if ( is_wallet_account_locked( $from_user_id ) || is_wallet_account_locked( $to_user_id ) ) {
				return false;
			}

			$mode            = $this->get_currency_mode();
			$base_currency   = $this->resolve_base_currency();
			$explicit        = isset( $args['currency'] ) && '' !== $args['currency'];
			$source_currency = $explicit ? strtoupper( (string) $args['currency'] ) : $this->resolve_active_currency();

			// $amount / $credit_amount are denominated in $source_currency (the caller's
			// currency, else the active storefront one) — the same contract as
			// recode_transaction(). Both modes hand insert_transaction_row() an amount
			// already in the currency it stores, so the gate, the rows, the cache and
			// the hooks below all speak ONE unit. Never compare a typed amount against
			// the ledger SUM without converting it first (1.7.5 overdraw fix).
			if ( 'per_currency' === $mode ) {
				// Sub-balances are scoped per currency; no conversion.
				$transfer_currency = $source_currency;
				$args['currency']  = $source_currency;
			} else {
				$transfer_currency = $base_currency;
				if ( $source_currency !== $base_currency ) {
					$manager = class_exists( 'Woo_Wallet_Currency_Manager' ) ? Woo_Wallet_Currency_Manager::instance() : null;
					$rate    = $manager ? $manager->get_rate( $source_currency, $base_currency ) : null;
					if ( null === $rate || ! is_numeric( $rate ) || (float) $rate <= 0 ) {
						// A caller-named currency we cannot price is refused (convert() would
						// silently go 1:1). An active currency with no rate means no supported
						// switcher (generic provider): the amount is treated as base, exactly
						// what the writer did before 1.7.5. Gate and rows agree either way.
						if ( $explicit ) {
							return false;
						}
					} else {
						$args['original_amount']   = $amount;
						$args['original_currency'] = $source_currency;
						$args['original_rate']     = (float) $rate;
						$original_credit           = $credit_amount;
						$amount                    = (float) $manager->convert( $amount, $source_currency, $base_currency );
						$credit_amount             = (float) $manager->convert( $credit_amount, $source_currency, $base_currency );
					}
				}
				$amount           = $this->quantize_amount( $amount );
				$credit_amount    = $this->quantize_amount( $credit_amount );
				$args['currency'] = $base_currency; // Already base: the writer must not convert again.
				if ( $amount <= 0 ) {
					return false;
				}
			}
			// The recipient can never receive more than the sender loses: a charge or
			// credit/debit filter that inverts the pair would mint money.
			if ( $credit_amount > $amount ) {
				return false;
			}
			$credit_args = $args;
			if ( isset( $original_credit ) ) {
				$credit_args['original_amount'] = $original_credit;
			}

			$first_id     = min( $from_user_id, $to_user_id );
			$second_id    = max( $from_user_id, $to_user_id );
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $from_user_id );
			// Lock-key suffix is the SAME on both participants, so the deterministic
			// min/max ordering above still yields a strict total order across all
			// transfers regardless of currency. Two transfers in different currencies
			// for the same pair therefore proceed in parallel without deadlocking.
			$lock_suffix = 'per_currency' === $mode ? '_' . $transfer_currency : '';
			$lock1_name  = 'woo_wallet_lock_user_' . $first_id . $lock_suffix;
			$lock2_name  = 'woo_wallet_lock_user_' . $second_id . $lock_suffix;

			$got_lock1 = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock1_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( '1' !== $got_lock1 && 1 !== $got_lock1 ) {
				return false;
			}
			$got_lock2 = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock2_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( '1' !== $got_lock2 && 1 !== $got_lock2 ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock1_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return false;
			}

			$debit_id         = false;
			$credit_id        = false;
			$new_from_balance = 0;
			$new_to_balance   = 0;
			$committed        = false;

			try {
				$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				// Security gate uses the raw ledger SUM only, NOT apply_filters('woo_wallet_current_balance').
				// Third-party balance filters (e.g. credit-expiry) recompute balance from a separate
				// `amount_redeemed` column that is only updated by the post-commit
				// 'woo_wallet_transaction_recorded' hook — which fires AFTER our lock is released.
				// A second concurrent transfer that ran the filter between our RELEASE_LOCK and the
				// async amount_redeemed update would see the pre-debit balance and proceed to debit
				// again. The raw SUM is the only authoritative, race-free source of truth.
				if ( 'per_currency' === $mode ) {
					$from_balance = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0 AND currency=%s", $from_user_id, $transfer_currency ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				} else {
					$from_balance = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $from_user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}

				if ( $from_balance <= 0 || $amount > $from_balance ) {
					$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				} else {
					if ( 'per_currency' === $mode ) {
						$to_balance = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0 AND currency=%s", $to_user_id, $transfer_currency ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					} else {
						$to_balance = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $to_user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					}

					$category                = isset( $args['category'] ) && '' !== $args['category'] ? $args['category'] : 'transfer';
					$args['category']        = $category;
					$credit_args['category'] = $category;
					$debit_id                = $this->insert_transaction_row( $from_user_id, 'debit', $amount, $debit_note, $args );
					$credit_id               = $credit_amount > 0 ? $this->insert_transaction_row( $to_user_id, 'credit', $credit_amount, $credit_note, $credit_args ) : 0;

					if ( $debit_id && ( $credit_id || 0 === $credit_amount ) ) {
						$new_from_balance = $from_balance - $amount;
						$new_to_balance   = $to_balance + $credit_amount;
						$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						$committed = true;
					} else {
						$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						$debit_id  = false;
						$credit_id = false;
					}
				}
			} catch ( Throwable $e ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock2_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock1_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				throw $e;
			}

			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock2_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock1_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

			if ( ! $committed ) {
				return false;
			}

			$this->save_cached_balance( $from_user_id, $new_from_balance );
			$this->save_cached_balance( $to_user_id, $new_to_balance );

			WOO_Wallet_Helper::announce_transaction( $debit_id, $from_user_id, $amount, 'debit' );
			if ( $credit_id ) {
				WOO_Wallet_Helper::announce_transaction( $credit_id, $to_user_id, $credit_amount, 'credit' );
			}

			return array(
				'debit'  => $debit_id,
				'credit' => $credit_id,
			);
		}

		/**
		 * Resolve the canonical category slug for a parsed-args array and, if
		 * the admin has configured a description template for that category,
		 * substitute its tokens and return the rendered string in place of the
		 * caller-supplied `details`.
		 *
		 * Resolution order:
		 *  1. `$parsed_args['category']` if non-empty.
		 *  2. `$parsed_args['for']` if non-empty (legacy).
		 *  3. `'other'`.
		 *
		 * @since 1.6.3
		 * @param array  $parsed_args Already-parsed args (must include `for`).
		 * @param int    $user_id     User the transaction belongs to.
		 * @param float  $amount      Stored amount.
		 * @param string $currency    Stored currency.
		 * @param string $details     Caller-supplied details.
		 * @return array { category: string, details: string } The resolved category
		 *               and the final details string to persist.
		 */
		private function resolve_category_and_details( array $parsed_args, $user_id, $amount, $currency, $details ) {
			$category = '';
			if ( ! empty( $parsed_args['category'] ) && is_string( $parsed_args['category'] ) ) {
				$category = sanitize_key( $parsed_args['category'] );
			} elseif ( ! empty( $parsed_args['for'] ) && is_string( $parsed_args['for'] ) ) {
				$category = sanitize_key( $parsed_args['for'] );
			}

			$alias = array(
				'credit_purchase' => 'topup',
			);
			if ( isset( $alias[ $category ] ) ) {
				$category = $alias[ $category ];
			}
			if ( '' === $category ) {
				$category = 'other';
			}
			$category = substr( $category, 0, 32 );

			// Validate against the registered category set. Unknown slugs (e.g. a
			// typo or a third-party kind that was never registered via the
			// `woo_wallet_transaction_types` filter) collapse to 'other' so they
			// can't pollute the first-class `category` column with values the
			// admin filters and label lookups don't recognise.
			if ( 'other' !== $category && function_exists( 'woo_wallet_is_known_transaction_type' ) && ! woo_wallet_is_known_transaction_type( $category ) ) {
				$category = 'other';
			}

			$rendered = $details;
			if ( function_exists( 'woo_wallet_get_transaction_type_template' ) ) {
				$template = woo_wallet_get_transaction_type_template( $category );
				if ( '' !== $template ) {
					$user_name = '';
					$user      = $user_id ? get_user_by( 'id', (int) $user_id ) : false;
					if ( $user ) {
						$user_name = $user->display_name;
					}
					$tokens = array(
						'order_id'         => isset( $parsed_args['order_id'] ) ? (string) $parsed_args['order_id'] : '',
						'amount'           => (string) $amount,
						'currency'         => (string) $currency,
						'user_name'        => $user_name,
						'original_details' => (string) $details,
					);
					// The `details` column is plain text and is echoed by theme-
					// overridable email/list-table templates. Strip any markup the
					// tokens carry in (a `{user_name}` of `<script>…` or attacker-
					// controlled `{original_details}`) so a configured template can
					// never become a stored-XSS vector.
					$rendered = wp_strip_all_tags( woo_wallet_render_transaction_template( $template, $tokens ) );
				}
			}

			return array(
				'category' => $category,
				'details'  => $rendered,
			);
		}

		/**
		 * Insert a single ledger row. Used by transfer() inside an active DB transaction.
		 * Does not acquire locks, fire emails, or update the user_meta cache — those are
		 * handled by the caller after COMMIT so a ROLLBACK leaves no side-effects behind.
		 *
		 * @param int    $user_id  Owner of the row.
		 * @param string $type     'credit' or 'debit'.
		 * @param float  $amount   Positive amount.
		 * @param string $details  Detail string.
		 * @param array  $args     Optional overrides.
		 * @return int|false Inserted transaction_id, or false on insert failure.
		 */
		private function insert_transaction_row( $user_id, $type, $amount, $details, $args = array() ) {
			global $wpdb;

			$mode              = $this->get_currency_mode();
			$base_currency     = $this->resolve_base_currency();
			$incoming_currency = isset( $args['currency'] ) && '' !== $args['currency']
				? strtoupper( (string) $args['currency'] )
				: $this->resolve_active_currency();
			$incoming_amount   = (float) $amount;
			$stored_currency   = 'per_currency' === $mode ? $incoming_currency : $base_currency;
			$stored_amount     = $incoming_amount;
			$original_rate     = 1.0;

			if ( 'single_base' === $mode && $incoming_currency !== $base_currency && class_exists( 'Woo_Wallet_Currency_Manager' ) ) {
				$stored_amount = (float) Woo_Wallet_Currency_Manager::instance()->convert( $incoming_amount, $incoming_currency, $base_currency );
				if ( $incoming_amount > 0 ) {
					$original_rate = $stored_amount / $incoming_amount;
				}
			}

			$defaults    = array(
				'blog_id'           => get_current_blog_id(),
				'user_id'           => $user_id,
				'type'              => $type,
				'category'          => '',
				'amount'            => $stored_amount,
				'original_amount'   => $incoming_amount,
				'original_currency' => $incoming_currency,
				'original_rate'     => $original_rate,
				'mode'              => 'per_currency' === $mode ? 1 : 0,
				'currency'          => $stored_currency,
				'details'           => $details,
				'date'              => current_time( 'mysql' ),
				'created_by'        => get_current_user_id(),
				'for'               => '',
			);
			$parsed_args = wp_parse_args( $args, $defaults );
			// Caller-supplied 'currency' is always the source-side currency; derived
			// `currency` and `amount` columns must reflect storage decisions.
			$parsed_args['currency'] = $stored_currency;
			$parsed_args['amount']   = $stored_amount;

			$resolved                = $this->resolve_category_and_details( $parsed_args, $user_id, $stored_amount, $stored_currency, $parsed_args['details'] );
			$parsed_args['category'] = $resolved['category'];
			$parsed_args['details']  = $resolved['details'];

			$row_data = apply_filters(
				'woo_wallet_transactions_args',
				array(
					'blog_id'           => $parsed_args['blog_id'],
					'user_id'           => $parsed_args['user_id'],
					'type'              => $parsed_args['type'],
					'category'          => $parsed_args['category'],
					'amount'            => $parsed_args['amount'],
					'original_amount'   => $parsed_args['original_amount'],
					'original_currency' => $parsed_args['original_currency'],
					'original_rate'     => $parsed_args['original_rate'],
					'mode'              => $parsed_args['mode'],
					'currency'          => $parsed_args['currency'],
					'details'           => $parsed_args['details'],
					'date'              => $parsed_args['date'],
					'created_by'        => $parsed_args['created_by'],
				),
				array(
					'%d',
					'%d',
					'%s',
					'%s',
					'%f',
					'%f',
					'%s',
					'%f',
					'%d',
					'%s',
					'%s',
					'%s',
					'%d',
				)
			);
			$inserted = $wpdb->insert( "{$wpdb->base_prefix}woo_wallet_transactions", $row_data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( ! $inserted ) {
				return false;
			}
			$transaction_id = (int) $wpdb->insert_id;
			if ( $parsed_args['for'] ) {
				update_wallet_transaction_meta( $transaction_id, '_type', $parsed_args['for'], $parsed_args['user_id'] );
			}
			return $transaction_id;
		}

		/**
		 * Cache a balance after its ledger row is saved. Never throws: see
		 * WOO_Wallet_Helper::announce_transaction().
		 *
		 * @since 1.7.7
		 * @param int   $user_id User id.
		 * @param float $balance Raw ledger balance.
		 * @return void
		 */
		private function save_cached_balance( $user_id, $balance ): void {
			try {
				update_user_meta( $user_id, $this->meta_key, $balance );
				clear_woo_wallet_cache( $user_id );
			} catch ( Throwable $e ) {
				wc_get_logger()->error( sprintf( 'Cached wallet balance of user #%d not updated: %s', $user_id, $e->getMessage() ), array( 'source' => 'woo-wallet' ) );
			}
		}

		/**
		 * Record wallet transactions.
		 *
		 * Mode-aware writer:
		 *  - single_base: row stored in shop base. The amount the caller passed
		 *    is treated as denominated in `$args['currency']` (or the active
		 *    storefront currency); we convert it through the currency manager
		 *    to base before persisting. Audit columns capture the source-side
		 *    presentation so receipts can render the original number alongside
		 *    the canonical ledger value.
		 *  - per_currency: row stored in the source currency unchanged; audit
		 *    columns mirror the canonical fields (rate=1.0). Lock keys are
		 *    suffixed with the currency so concurrent transactions in two
		 *    different currencies can proceed in parallel.
		 *
		 * Pre-debit balance check uses the canonical (post-conversion) value in
		 * single_base, or the per-currency scoped balance in per_currency. In
		 * both modes the gate runs an inline raw SUM directly against the ledger —
		 * NOT `get_wallet_balance()`, which applies `woo_wallet_current_balance` filters.
		 * This matches the property documented at the top of `transfer()`: third-party
		 * balance filters fire post-commit, so the raw SUM is the only race-free
		 * source of truth.
		 *
		 * @global object $wpdb wpdb.
		 * @param int    $amount amount.
		 * @param string $type type.
		 * @param string $details details.
		 * @param array  $args args. 'on_saved' (Closure, gets the transaction id): what stops the caller
		 *                     from moving this money again. It runs right after the row is saved, inside
		 *                     the user lock: PHP may be killed while the emails are sent (1.7.7).
		 * @return boolean | transaction id
		 */
		private function recode_transaction( $amount, $type, $details, $args = null ) {
			global $wpdb;

			// Kept: a listener that credits or debits somebody else changes $this->user_id (1.7.7).
			$owner_id = $this->user_id;
			if ( ! $owner_id ) {
				return false;
			}
			if ( is_wallet_account_locked( $owner_id ) ) {
				return false;
			}
			if ( ! is_finite( (float) $amount ) ) {
				return false;
			}
			if ( $amount < 0 ) {
				$amount = 0;
			}
			// Not left in $args: filters get those. A Closure only, so that no request can name a function.
			$on_saved = is_array( $args ) && isset( $args['on_saved'] ) && $args['on_saved'] instanceof Closure ? $args['on_saved'] : null;
			if ( is_array( $args ) ) {
				unset( $args['on_saved'] );
			}

			$mode   = $this->get_currency_mode();
			$ledger = $this->to_ledger_amount( $amount, isset( $args['currency'] ) ? $args['currency'] : '' );
			if ( ! $ledger['priceable'] ) {
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->warning( sprintf( 'Wallet %s refused: no exchange rate from %s to the store currency (user %d).', $type, $ledger['incoming_currency'], $owner_id ), array( 'source' => 'woo-wallet-currency' ) );
				}
				return false;
			}

			$incoming_currency = $ledger['incoming_currency'];
			$incoming_amount   = $ledger['incoming_amount'];
			$stored_currency   = $ledger['currency'];
			$stored_amount     = $ledger['amount'];
			$original_rate     = $ledger['rate'];

			// Acquire a per-user (per-currency in mode B) DB lock to serialize concurrent requests.
			$lock_acquired = false;
			$lock_suffix   = 'per_currency' === $mode ? '_' . $stored_currency : '';
			$lock_name     = 'woo_wallet_lock_user_' . $owner_id . $lock_suffix;
			$lock_timeout  = apply_filters( 'woo_wallet_db_lock_timeout', 5, $owner_id );
			$got_lock      = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( '1' !== $got_lock && 1 !== $got_lock ) {
				return false;
			}
			$lock_acquired = true;

			try {
				// Security gate uses the raw ledger SUM only, NOT apply_filters('woo_wallet_current_balance').
				// Third-party balance filters (credit-expiry, redeemed-totals plugins) recompute balance from
				// columns maintained by `woo_wallet_transaction_recorded` listeners. This method fires that
				// hook inside the lock (below); transfer() fires it AFTER releasing its locks, so on that path
				// a concurrent debit running the filter between RELEASE_LOCK and the listener's update would
				// see an inflated balance and overdraft. The raw SUM is the only source of truth that is
				// race-free on both paths — same property documented at the top of transfer(). Keep this gate
				// on the raw SUM regardless of where the hook fires.
				if ( 'per_currency' === $mode ) {
					$balance = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0 AND currency=%s", $owner_id, $stored_currency ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				} else {
					$balance = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END), 0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $owner_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
				if ( 'debit' === $type && apply_filters( 'woo_wallet_disallow_negative_transaction', ( $balance <= 0 || $stored_amount > $balance ), $stored_amount, $balance ) ) {
					return false;
				}
				if ( 'credit' === $type ) {
					$balance += $stored_amount;
				} elseif ( 'debit' === $type ) {
					$balance -= $stored_amount;
				}
				$defaults = array(
					'blog_id'           => get_current_blog_id(),
					'user_id'           => $owner_id,
					'type'              => $type,
					'category'          => '',
					'amount'            => $stored_amount,
					'original_amount'   => $incoming_amount,
					'original_currency' => $incoming_currency,
					'original_rate'     => $original_rate,
					'mode'              => 'per_currency' === $mode ? 1 : 0,
					'currency'          => $stored_currency,
					'details'           => $details,
					'date'              => current_time( 'mysql' ),
					'created_by'        => get_current_user_id(),
					'for'               => '',
				);

				$parsed_args = wp_parse_args( $args, $defaults );
				// Caller-supplied 'currency' is always the source-side currency; derived
				// `currency` and `amount` columns must reflect storage decisions.
				$parsed_args['currency'] = $stored_currency;
				$parsed_args['amount']   = $stored_amount;

				$resolved                = $this->resolve_category_and_details( $parsed_args, $owner_id, $stored_amount, $stored_currency, $parsed_args['details'] );
				$parsed_args['category'] = $resolved['category'];
				$parsed_args['details']  = $resolved['details'];

				if ( $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					"{$wpdb->base_prefix}woo_wallet_transactions",
					apply_filters(
						'woo_wallet_transactions_args',
						array(
							'blog_id'           => $parsed_args['blog_id'],
							'user_id'           => $parsed_args['user_id'],
							'type'              => $parsed_args['type'],
							'category'          => $parsed_args['category'],
							'amount'            => $parsed_args['amount'],
							'original_amount'   => $parsed_args['original_amount'],
							'original_currency' => $parsed_args['original_currency'],
							'original_rate'     => $parsed_args['original_rate'],
							'mode'              => $parsed_args['mode'],
							'currency'          => $parsed_args['currency'],
							'details'           => $parsed_args['details'],
							'date'              => $parsed_args['date'],
							'created_by'        => $parsed_args['created_by'],
						),
						array( '%d', '%d', '%s', '%s', '%f', '%f', '%s', '%f', '%d', '%s', '%s', '%s', '%d' )
					)
				) ) {
					$transaction_id = $wpdb->insert_id;
					// Saved from here on: nothing below may throw, or the caller loses the id (1.7.7).
					// Cached first: what is saved next may make another plugin move wallet money.
					$this->save_cached_balance( $owner_id, $balance );
					if ( $on_saved ) {
						try {
							$on_saved( $transaction_id );
						} catch ( Throwable $e ) {
							wc_get_logger()->error( sprintf( 'Transaction #%d is saved, but not what its caller keeps about it: %s in %s:%d', $transaction_id, $e->getMessage(), $e->getFile(), $e->getLine() ), array( 'source' => 'woo-wallet' ) );
						}
					}
					if ( $parsed_args['for'] ) {
						try {
							update_wallet_transaction_meta( $transaction_id, '_type', $parsed_args['for'], $parsed_args['user_id'] );
						} catch ( Throwable $e ) {
							wc_get_logger()->error( sprintf( 'Type of transaction #%d not saved: %s', $transaction_id, $e->getMessage() ), array( 'source' => 'woo-wallet' ) );
						}
					}
					WOO_Wallet_Helper::announce_transaction( $transaction_id, $owner_id, $stored_amount, $type );
				} else {
					return false;
				}
			} finally {
				if ( ! empty( $lock_acquired ) ) {
					$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				}
			}

			// Emails are sent AFTER the lock is released — same shape as transfer(),
			// which fires its post-commit work after RELEASE_LOCK. Sending inside the
			// lock held every other wallet write for this user behind an SMTP round
			// trip, and stretched the window in which a dying request could leave the
			// row committed but its caller's bookkeeping unwritten.
			//
			// Notification failure must never mask a committed transaction: the row
			// is already durable and the balance cache already updated, so throwing
			// here would return false to a caller whose money HAS moved, and the
			// linkage those callers write afterwards (transfer charge meta, order
			// meta) would never be recorded. Log and carry on.
			try {
				$wallet_emails = WC()->mailer()->emails;
				$email_admin   = isset( $wallet_emails['Woo_Wallet_Email_New_Transaction'] ) ? $wallet_emails['Woo_Wallet_Email_New_Transaction'] : null;
				if ( ! is_null( $email_admin ) && apply_filters( 'is_enable_email_notification_for_transaction', true, $transaction_id ) ) {
					$email_admin->trigger( $transaction_id );
				}
				$low_balance_email = isset( $wallet_emails['Woo_Wallet_Email_Low_Wallet_Balance'] ) ? $wallet_emails['Woo_Wallet_Email_Low_Wallet_Balance'] : null;
				if ( ! is_null( $low_balance_email ) ) {
					$low_balance_email->trigger( $owner_id, $type, $stored_amount );
				}
			} catch ( Throwable $e ) {
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->error(
						sprintf( 'Wallet notification failed for transaction #%d: %s', $transaction_id, $e->getMessage() ),
						array( 'source' => 'woo-wallet' )
					);
				}
			}

			return $transaction_id;
		}
	}

}
