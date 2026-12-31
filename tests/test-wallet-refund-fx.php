<?php
/**
 * 1.7.5: refunds of a wallet-paid order reverse the checkout debit, not today's rate.
 *
 * 1.7.4 credited the order-currency refund converted at the CURRENT rate, while the
 * debit stored base at the checkout rate: 100 EUR paid at 1.08 (108 USD) and refunded
 * at 1.15 came back as 115 USD. Asserts the raw ledger SUM.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Wallet::refund_order_to_wallet
 * @covers Woo_Gateway_Wallet_payment::process_refund
 */
class Test_Wallet_Refund_Fx extends WP_UnitTestCase {

	/**
	 * USD per 1 EUR.
	 *
	 * @var float
	 */
	public static $usd_per_eur = 1.08;

	/**
	 * Active currency.
	 *
	 * @var string
	 */
	public static $active = 'EUR';

	/**
	 * Customer.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Base USD, EUR storefront, 200 USD balance.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		self::$usd_per_eur = 1.08;
		self::$active      = 'EUR';
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-refund';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Wallet_Refund_Fx::$active;
				}
				public function get_rate( $from, $to ) {
					$usd = array( 'USD' => 1.0, 'EUR' => Test_Wallet_Refund_Fx::$usd_per_eur, 'INR' => 1 / 83, 'IDR' => 0.00006 );
					return isset( $usd[ $from ], $usd[ $to ] ) ? $usd[ $from ] / $usd[ $to ] : null;
				}
			},
			1
		);
		$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed', array( 'currency' => 'USD' ) );
	}

	/**
	 * Remove the provider.
	 */
	public function tear_down() {
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-refund' );
		parent::tear_down();
	}

	/**
	 * Raw ledger SUM (USD).
	 *
	 * @return float
	 */
	private function raw() {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A 100 EUR order paid in full by wallet at the current rate.
	 *
	 * @param string $method Payment method.
	 * @return WC_Order
	 */
	private function paid_order( $method = 'wallet' ) {
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( 'EUR' );
		$order->set_payment_method( $method );
		$order->set_total( 100 );
		$order->save();
		if ( 'wallet' === $method ) {
			$id = woo_wallet()->wallet->debit( $this->user_id, 100, 'pay', array( 'currency' => 'EUR' ) );
			$order->set_transaction_id( $id );
		}
		$order->set_status( 'processing' );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Refund through WooCommerce, through the wallet gateway.
	 *
	 * @param WC_Order $order  Order.
	 * @param float    $amount Order-currency amount.
	 */
	private function refund( $order, $amount ) {
		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => $amount,
				'refund_payment' => true,
			)
		);
		$this->assertNotWPError( $refund );
	}

	/**
	 * Full refund after the rate moved either way returns exactly what was debited.
	 */
	public function test_full_refund_returns_the_checkout_debit_whatever_the_rate() {
		foreach ( array( 1.15, 1.00 ) as $later ) { // Stronger EUR (overpay direction), weaker (underpay).
			self::$usd_per_eur = 1.08;
			$start             = $this->raw();
			$order             = $this->paid_order();
			$this->assertEqualsWithDelta( $start - 108.0, $this->raw(), 0.0001 );

			self::$usd_per_eur = $later;
			$this->refund( $order, 100 );
			$this->assertEqualsWithDelta( $start, $this->raw(), 0.0001, "rate $later" );
		}
	}

	/**
	 * Partial refunds at drifting rates never add up to more (or less) than the debit.
	 */
	public function test_partial_refunds_sum_to_the_debit() {
		$order = $this->paid_order(); // 108.00 USD.
		self::$usd_per_eur = 1.15;
		$this->refund( $order, 33.33 ); // 35.99 USD (floored share).
		$this->assertEqualsWithDelta( 92.0 + 35.99, $this->raw(), 0.0001 );
		self::$usd_per_eur = 0.95;
		$this->refund( wc_get_order( $order->get_id() ), 66.67 ); // Final: the exact remainder.
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.0001 );
	}

	/**
	 * The refund is the same whatever currency the admin's session is in.
	 */
	public function test_refund_ignores_the_session_currency() {
		$order        = $this->paid_order();
		self::$active = 'INR';
		$this->refund( $order, 100 );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.0001 );
	}

	/**
	 * An order partly refunded before 1.7.5 (no counter, refund older than the upgrade) gets the
	 * pro-rata remainder: 108 - floor(108 * 0.3333) = 72.01. (A refund made on 1.7.5
	 * would not complete the wallet's part, and the 66.67 share would be 72.00.)
	 */
	public function test_order_refunded_before_175_gets_the_remainder() {
		$order  = $this->paid_order(); // 108.00 USD.
		$legacy = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 33.33, 'refund_payment' => false ) );
		$legacy->set_date_created( time() - 3600 ); // Made on 1.7.4, an hour before the upgrade.
		$legacy->save();
		update_option( 'woo_wallet_refund_ledger_since', time() - 60 );
		$this->refund( wc_get_order( $order->get_id() ), 66.67 );
		$this->assertEqualsWithDelta( 92.0 + 72.01, $this->raw(), 0.0001 );
	}

	/**
	 * A manual refund between two wallet refunds must not make the second one "final":
	 * 1.7.5-rc credited the whole remainder (97.20 USD for 10 EUR). Rate moves both ways
	 * between the refunds; the shares are fixed at the checkout rate.
	 */
	public function test_manual_refund_in_between_is_not_paid_again() {
		foreach ( array( array( 10, 80, 10, 21.60 ), array( 50, 30, 20, 75.60 ) ) as $case ) {
			list( $first, $manual, $last, $expected ) = $case;
			self::$usd_per_eur = 1.08;
			$start             = $this->raw();
			$order             = $this->paid_order(); // -108.00.
			self::$usd_per_eur = 1.15;
			$this->refund( $order, $first );
			wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $manual, 'refund_payment' => false ) );
			self::$usd_per_eur = 1.00;
			$this->refund( wc_get_order( $order->get_id() ), $last );
			$this->assertEqualsWithDelta( $start - 108.0 + $expected, $this->raw(), 0.0001, implode( '/', $case ) );
		}
	}

	/**
	 * Two refunds saved before either is credited (two admins at once): the second must
	 * not be taken for pre-1.7.5 history. All refunds together return exactly 108.00.
	 */
	public function test_concurrent_first_refunds_return_the_whole_debit() {
		$order = $this->paid_order();
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 30, 'refund_payment' => false ) );
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 30, 'refund_payment' => false ) );
		woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $order->get_id() ), 30, 'A' );
		woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $order->get_id() ), 30, 'B' );
		$this->assertEqualsWithDelta( 92.0 + 64.80, $this->raw(), 0.0001 );
		$this->refund( wc_get_order( $order->get_id() ), 40 );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.0001 );
	}

	/**
	 * After the customer's log is purged (rows soft-deleted, balance kept) a refund is still
	 * capped by the checkout debit, not re-converted at today's rate (57.50).
	 */
	public function test_refund_after_purge_stays_capped() {
		$order = $this->paid_order();
		$this->refund( $order, 50 ); // +54.00.
		$this->assertNotWPError( woo_wallet_purge_user_transactions( $this->user_id, 'soft', 'keep' ) );
		$before            = $this->raw();
		self::$usd_per_eur = 1.15;
		$this->refund( wc_get_order( $order->get_id() ), 50 );
		$this->assertEqualsWithDelta( $before + 54.0, $this->raw(), 0.0001 );
	}

	/**
	 * A wallet-paid order whose payment row no longer exists is refused, not credited at
	 * today's rate with no cap; WooCommerce keeps no refund row.
	 */
	public function test_refund_with_missing_payment_row_is_refused() {
		$order = $this->paid_order();
		$order->set_transaction_id( 999999999 );
		$order->save();
		$before = $this->raw();
		$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 100, 'refund_payment' => true ) );
		$this->assertWPError( $refund );
		$this->assertCount( 0, wc_get_order( $order->get_id() )->get_refunds() );
		$this->assertEqualsWithDelta( $before, $this->raw(), 0.0001 );
	}

	/**
	 * A card-paid order refunded to the wallet still credits the order currency at today's rate.
	 */
	public function test_non_wallet_order_refund_uses_todays_rate() {
		$order             = $this->paid_order( 'cod' );
		self::$usd_per_eur = 1.15;
		woo_wallet()->wallet->refund_order_to_wallet( $order, 100, 'to wallet' );
		$this->assertEqualsWithDelta( 315.0, $this->raw(), 0.0001 );
	}

	/**
	 * 3-decimal order currency: a 9.999 refund of a 10.000 order is not the final one
	 * (0.001 tolerance made it return the whole debit).
	 */
	public function test_near_total_refund_is_not_final() {
		$order = $this->paid_order(); // 100 EUR = 108.00 USD.
		$this->refund( $order, 99.999 );
		$this->assertEqualsWithDelta( 92.0 + 107.99, $this->raw(), 0.0001 ); // floor(108 * 0.99999).
	}

	/**
	 * Order currency, active currency, order total, base debited (USD), linked to its order
	 * (1.7.6+) or not (older debits, found by the order's transaction id).
	 *
	 * @return array
	 */
	public function full_payments() {
		return array(
			'EUR stronger, active USD' => array( 'EUR', 'USD', 100.0, 108.0, true ),
			'INR weaker, active EUR'   => array( 'INR', 'EUR', 8300.0, 100.0, true ),
			'EUR, unlinked debit'      => array( 'EUR', 'EUR', 100.0, 108.0, false ),
			'INR, unlinked debit'      => array( 'INR', 'USD', 8300.0, 100.0, false ),
		);
	}

	/**
	 * Order paid in full by the wallet through the gateway's own debit.
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $total    order total.
	 * @param float  $base     base expected to be debited.
	 * @param bool   $linked   keep the debit's link to its order.
	 * @return WC_Order
	 */
	private function full_payment( $currency, $active, $total, $base, $linked ) {
		self::$active = $active;
		wp_set_current_user( $this->user_id );
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$order->set_payment_method( 'wallet' );
		$order->set_total( $total );
		$order->save();
		$order->payment_complete();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001, 'Paid.' );
		if ( ! $linked ) {
			global $wpdb;
			$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $order->get_transaction_id(), 'meta_key' => '_order_payment_order_id' ) ); // phpcs:ignore WordPress.DB
		}
		return $order;
	}

	/**
	 * Debit deleted (money back), then the order refunded: refused, not paid twice.
	 *
	 * @dataProvider full_payments
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $total    order total.
	 * @param float  $base     base debited.
	 * @param bool   $linked   debit linked to its order.
	 */
	public function test_refund_after_the_payment_was_deleted_is_refused( $currency, $active, $total, $base, $linked ) {
		foreach ( array( false, true ) as $hard ) {
			$before = $this->raw();
			$order  = $hard ? $this->full_payment_again( $currency, $total, $linked ) : $this->full_payment( $currency, $active, $total, $base, $linked );
			$this->assertTrue( woo_wallet()->wallet->delete_transaction( (int) $order->get_transaction_id(), $hard ) );
			$this->assertEqualsWithDelta( $before, $this->raw(), 0.001 );

			$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $total, 'refund_payment' => true ) );
			$this->assertWPError( $refund );
			$this->assertFalse( woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $order->get_id() ), $total, 'direct' ) );
			$this->assertCount( 0, wc_get_order( $order->get_id() )->get_refunds() );
			$this->assertEqualsWithDelta( $before, $this->raw(), 0.001, 'Not paid twice.' );
		}
	}

	/**
	 * A second full payment in the same test.
	 *
	 * @param string $currency order currency.
	 * @param float  $total    order total.
	 * @param bool   $linked   debit linked to its order.
	 * @return WC_Order
	 */
	private function full_payment_again( $currency, $total, $linked ) {
		return $this->full_payment( $currency, self::$active, $total, 'EUR' === $currency ? 108.0 : 100.0, $linked );
	}

	/**
	 * Order refunded in full or in part, then the debit deleted: refused.
	 *
	 * @dataProvider full_payments
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $total    order total.
	 * @param float  $base     base debited.
	 * @param bool   $linked   debit linked to its order.
	 */
	public function test_delete_after_a_refund_is_refused( $currency, $active, $total, $base, $linked ) {
		$order = $this->full_payment( $currency, $active, $total, $base, $linked );
		$tx    = (int) $order->get_transaction_id();
		foreach ( array( 200.0 - $base / 2, 200.0 ) as $expected ) {
			$this->refund( $order, $total / 2 );
			foreach ( array( false, true ) as $hard ) {
				$result = woo_wallet()->wallet->delete_transaction( $tx, $hard );
				$this->assertWPError( $result );
				$this->assertSame( 'woo_wallet_debit_already_returned', $result->get_error_code() );
			}
			$this->assertEqualsWithDelta( $expected, $this->raw(), 0.001 );
		}
	}

	/**
	 * "Delete log" (soft, keep) is not a return of the money: the refund still works, and a
	 * later delete of the already deleted row changes nothing.
	 */
	public function test_refund_after_delete_log_still_pays() {
		$order = $this->full_payment( 'EUR', 'EUR', 100.0, 108.0, true );
		$no_tx = function ( $q ) {
			return in_array( strtoupper( trim( $q ) ), array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ? 'SELECT 1' : $q;
		};
		add_filter( 'query', $no_tx );
		$this->assertNotWPError( woo_wallet_purge_user_transactions( $this->user_id, 'soft', 'keep' ) );
		remove_filter( 'query', $no_tx );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( (int) $order->get_transaction_id() ) );
		$this->refund( $order, 100 );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * A refund in another request holds the order's refund lock: the delete is refused.
	 */
	public function test_delete_during_a_refund_is_refused() {
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_order_refund_' . $order->get_id() ) ) );
		try {
			$result = woo_wallet()->wallet->delete_transaction( (int) $order->get_transaction_id() );
			$this->assertWPError( $result );
			$this->assertSame( 'woo_wallet_lock_timeout', $result->get_error_code() );
			$this->assertEqualsWithDelta( 92.0, $this->raw(), 0.001 );
		} finally {
			$other->close();
		}
	}

	/**
	 * The debit deleted while a refund waits for the lock: the refund credits nothing.
	 */
	public function test_payment_deleted_while_a_refund_waits_is_not_credited() {
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$race  = function ( $timeout ) use ( &$race, $order ) {
			remove_filter( 'woo_wallet_db_lock_timeout', $race );
			$this->assertTrue( woo_wallet()->wallet->delete_transaction( (int) $order->get_transaction_id() ) );
			return $timeout;
		};
		add_filter( 'woo_wallet_db_lock_timeout', $race );
		$this->assertFalse( woo_wallet()->wallet->refund_order_to_wallet( $order, 100.0, 'race' ) );
		$this->assertFalse( has_filter( 'woo_wallet_db_lock_timeout', $race ), 'The race ran.' );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Debit deleted, order reopened and paid by the wallet again: charged again, not free,
	 * and that new payment can be refunded once.
	 *
	 * @dataProvider full_payments
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $total    order total.
	 * @param float  $base     base debited.
	 * @param bool   $linked   debit linked to its order.
	 */
	public function test_reopened_order_with_a_deleted_payment_is_charged_again( $currency, $active, $total, $base, $linked ) {
		$order = $this->full_payment( $currency, $active, $total, $base, $linked );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( (int) $order->get_transaction_id() ) );
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001, 'Charged again.' );
		$this->refund( wc_get_order( $order->get_id() ), $total );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * N1: refunded in full to the wallet, reopened and paid by the wallet again: charged again,
	 * not free. The first payment stays closed and the second can be refunded once.
	 *
	 * @dataProvider full_payments
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $total    order total.
	 * @param float  $base     base debited.
	 * @param bool   $linked   debit linked to its order.
	 */
	public function test_reopened_order_with_a_refunded_payment_is_charged_again( $currency, $active, $total, $base, $linked ) {
		$order = $this->full_payment( $currency, $active, $total, $base, $linked );
		$first = (int) $order->get_transaction_id();
		$this->refund( $order, $total );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		// As if refunded before 1.7.7: only the order has the counters.
		$GLOBALS['wpdb']->delete( "{$GLOBALS['wpdb']->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $first, 'meta_key' => '_order_payment_refunded' ) ); // phpcs:ignore WordPress.DB

		wc_get_order( $order->get_id() )->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$this->assertNotSame( $first, (int) $order->get_transaction_id() );
		$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001, 'Charged again.' );

		do_action( 'woocommerce_pre_payment_complete', $order->get_id(), '' );
		$order->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001, 'Only once.' );

		$this->assertWPError( woo_wallet()->wallet->delete_transaction( $first ), 'The first payment was already returned.' );

		// WooCommerce counts the old refund against the total until staff delete it.
		foreach ( wc_get_order( $order->get_id() )->get_refunds() as $refund ) {
			$refund->delete( true );
		}
		wp_cache_flush(); // As in the next request: the order caches its refund total.
		$half = $total / 2;
		$this->refund( wc_get_order( $order->get_id() ), $half );
		$this->assertEqualsWithDelta( 200.0 - $base / 2, $this->raw(), 0.001 );
		$this->refund( wc_get_order( $order->get_id() ), $half );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		$this->assertFalse( woo_wallet()->wallet->can_refund_to_wallet( wc_get_order( $order->get_id() ), $total ) );
	}

	/**
	 * N1: part of the payment is still with the store, or it was refunded outside the wallet:
	 * the wallet did not return it all, so a reopened order is not charged again.
	 */
	public function test_reopened_order_with_a_payment_not_fully_returned_is_not_charged_again() {
		foreach ( array( 'partial', 'manual' ) as $case ) {
			$order  = $this->full_payment( 'INR', 'EUR', 830.0, 10.0, true );
			$before = $this->raw();
			if ( 'partial' === $case ) {
				$this->refund( $order, 415.0 );
				$before += 5.0;
			} else {
				wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 830.0, 'refund_payment' => false ) );
			}
			wc_get_order( $order->get_id() )->update_status( 'pending' );
			wc_get_order( $order->get_id() )->payment_complete();
			$this->assertEqualsWithDelta( $before, $this->raw(), 0.001, $case );
			woo_wallet()->wallet->credit( $this->user_id, 200.0 - $this->raw(), 'reset', array( 'currency' => 'USD' ) );
		}
	}

	/**
	 * N1: reopened, but the balance is spent: the payment is refused, the order stays unpaid and
	 * the first payment still counts as returned.
	 */
	public function test_reopened_order_without_balance_stays_unpaid() {
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$first = (int) $order->get_transaction_id();
		$this->refund( $order, 100.0 );
		woo_wallet()->wallet->debit( $this->user_id, 150, 'spent', array( 'currency' => 'USD' ) );
		wc_get_order( $order->get_id() )->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
		$this->assertEqualsWithDelta( 50.0, $this->raw(), 0.001 );
		$this->assertWPError( woo_wallet()->wallet->delete_transaction( $first ) );
		$this->assertFalse( woo_wallet()->wallet->can_refund_to_wallet( wc_get_order( $order->get_id() ), 100.0 ) );
	}

	/**
	 * N1: the order was split and its whole payment returned on both halves; the reopened half
	 * pays for itself, and the other half still cannot be refunded again.
	 */
	public function test_reopened_half_of_a_refunded_split_order_is_charged_again() {
		$order = $this->full_payment( 'INR', 'EUR', 8300.0, 100.0, true );
		list( $order, $other ) = $this->split( $order, 8300.0 );
		$this->refund( wc_get_order( $order->get_id() ), 4150.0 );
		$this->refund( wc_get_order( $other->get_id() ), 4150.0 );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		wc_get_order( $order->get_id() )->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->assertFalse( woo_wallet()->wallet->can_refund_to_wallet( wc_get_order( $other->get_id() ), 4150.0 ) );
	}

	/**
	 * Make a refunded payment look like one refunded by an older version: only the order's own
	 * counters, and before 1.7.6 no link from the debit to the order.
	 *
	 * @param int  $transaction_id Debit.
	 * @param bool $linked         Keep the link.
	 */
	private function age_refunded_payment( $transaction_id, $linked ) {
		global $wpdb;
		foreach ( $linked ? array( '_order_payment_refunded' ) : array( '_order_payment_refunded', '_order_payment_order_id' ) as $key ) {
			$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $transaction_id, 'meta_key' => $key ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Audit F1: refunded by an older version, reopened and paid again: the first debit still
	 * cannot be deleted, soft, hard or in bulk.
	 */
	public function test_first_payment_from_an_older_version_stays_closed_after_paying_again() {
		foreach ( array( true, false ) as $linked ) {
			$order = $this->full_payment( 'INR', 'EUR', 8300.0, 100.0, true );
			$first = (int) $order->get_transaction_id();
			$this->refund( $order, 8300.0 );
			$this->age_refunded_payment( $first, $linked );
			wc_get_order( $order->get_id() )->update_status( 'pending' );
			wc_get_order( $order->get_id() )->payment_complete();
			$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
			$this->assertWPError( woo_wallet()->wallet->get_delete_refusal( $first ) );
			$this->assertWPError( woo_wallet()->wallet->delete_transaction( $first ) );
			$this->assertWPError( woo_wallet()->wallet->delete_transaction( $first, true ) );
			woo_wallet()->wallet->credit( $this->user_id, 100, 'reset', array( 'currency' => 'USD' ) );
		}
	}

	/**
	 * Audit F1, second route: a failed card attempt replaced the transaction id in between.
	 */
	public function test_first_payment_stays_closed_after_a_card_attempt_and_paying_again() {
		$order = $this->full_payment( 'EUR', 'USD', 50.0, 54.0, true );
		$first = (int) $order->get_transaction_id();
		$this->refund( $order, 50.0 );
		$this->age_refunded_payment( $first, true );
		$order = wc_get_order( $order->get_id() );
		$order->set_transaction_id( 'pi_failed' );
		$order->set_status( 'pending' );
		$order->save();
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertEqualsWithDelta( 146.0, $this->raw(), 0.001 );
		$this->assertWPError( woo_wallet()->wallet->delete_transaction( $first ) );
	}

	/**
	 * Audit F2: the order's counter belongs to another payment (copied order, or an earlier
	 * payment replaced on 1.7.6). The live payment is not taken for returned, nor taken again.
	 */
	public function test_counter_of_another_payment_does_not_charge_again() {
		$order = $this->full_payment( 'INR', 'EUR', 8300.0, 100.0, true );
		$first = (int) $order->get_transaction_id();
		$order->update_meta_data( '_woo_wallet_refunded_base_total', 100 );
		$order->update_meta_data( '_woo_wallet_refunded_order_total', 8300 );
		$order->save();
		wc_get_order( $order->get_id() )->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'No refund on the order.' );

		// A refund older than the payment, and a small one after it, do not explain the counter either.
		$old = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 8000.0 ) );
		$old->set_date_created( time() - DAY_IN_SECONDS );
		$old->save();
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 83.0 ) );
		wp_cache_flush();
		wc_get_order( $order->get_id() )->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
		$this->assertSame( $first, (int) wc_get_order( $order->get_id() )->get_transaction_id() );
	}

	/**
	 * Audit F2 with the site clock away from UTC: the row's date is local, the refund's is not.
	 */
	public function test_refund_from_an_older_version_counts_in_any_time_zone() {
		foreach ( array( 'Pacific/Auckland', 'America/Los_Angeles' ) as $zone ) {
			update_option( 'timezone_string', $zone );
			$order = $this->full_payment( 'INR', 'EUR', 8300.0, 100.0, true );
			$this->refund( $order, 8300.0 );
			$this->age_refunded_payment( (int) $order->get_transaction_id(), false );
			wc_get_order( $order->get_id() )->update_status( 'pending' );
			wc_get_order( $order->get_id() )->payment_complete();
			$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, $zone );
			woo_wallet()->wallet->credit( $this->user_id, 100, 'reset', array( 'currency' => 'USD' ) );
		}
	}

	/**
	 * Audit F3: a refund of this payment is running: the wallet is not charged, the customer
	 * can try again. A first payment does not need the refund lock.
	 */
	public function test_paying_again_waits_for_a_running_refund() {
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$this->refund( $order, 100.0 );
		wc_get_order( $order->get_id() )->update_status( 'pending' );
		$other = new mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		$other->query( "SELECT GET_LOCK('woo_wallet_order_refund_" . $order->get_id() . "', 0)" );
		add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
		$other->query( 'SELECT RELEASE_ALL_LOCKS()' ); // The server frees them some time after close().
		$other->close();
		wc_get_order( $order->get_id() )->payment_complete();
		remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$this->assertEqualsWithDelta( 92.0, $this->raw(), 0.001 );
		$this->assertSame( '1', (string) $GLOBALS['wpdb']->get_var( "SELECT IS_FREE_LOCK('woo_wallet_order_refund_" . $order->get_id() . "')" ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Audit F8: a ledger with 8 decimals.
	 */
	public function test_reopened_order_is_charged_again_on_a_ledger_with_many_decimals() {
		$eight = function () {
			return 8;
		};
		add_filter( 'woo_wallet_ledger_decimals', $eight );
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$this->refund( $order, 100.0 );
		wc_get_order( $order->get_id() )->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		remove_filter( 'woo_wallet_ledger_decimals', $eight );
		$this->assertEqualsWithDelta( 92.0, $this->raw(), 0.001 );
	}

	/**
	 * WooCommerce refuses to refund the second payment while the old refund is there, so staff
	 * are told. Orders paid once get no such note.
	 */
	public function test_paying_again_leaves_a_note_for_staff() {
		$notes = function ( $order ) {
			return implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
		};
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$this->assertStringNotContainsString( 'paid with the wallet again', $notes( $order ) );
		$this->refund( $order, 100.0 );
		wc_get_order( $order->get_id() )->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertStringContainsString( 'paid with the wallet again', $notes( $order ) );
		$this->assertWPError( wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 100.0, 'refund_payment' => true ) ) );
		$this->assertEqualsWithDelta( 92.0, $this->raw(), 0.001 );
	}

	/**
	 * Audit: on multisite the sites share the ledger and their order ids repeat. Paying again
	 * here does not mark the payment of the same order id on another site as refunded.
	 */
	public function test_paying_again_leaves_the_payment_of_another_site_alone() {
		global $wpdb;
		$order = $this->full_payment( 'EUR', 'USD', 50.0, 54.0, true );
		$first = (int) $order->get_transaction_id();
		$other = woo_wallet()->wallet->debit( $this->user_id, 80, 'other site', array( 'currency' => 'USD' ) );
		update_wallet_transaction_meta( $other, '_order_payment_order_id', $order->get_id(), $this->user_id );
		$wpdb->update( "{$wpdb->base_prefix}woo_wallet_transactions", array( 'blog_id' => get_current_blog_id() + 1 ), array( 'transaction_id' => $other ) ); // phpcs:ignore WordPress.DB
		$this->refund( $order, 50.0 );
		$this->age_refunded_payment( $first, true );
		wc_get_order( $order->get_id() )->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertEqualsWithDelta( 66.0, $this->raw(), 0.001 );
		$this->assertIsArray( get_wallet_transaction_meta( $first, '_order_payment_refunded' ) );
		$this->assertFalse( get_wallet_transaction_meta( $other, '_order_payment_refunded' ) );
	}

	/**
	 * Bulk delete through REST, as an admin.
	 *
	 * @param int[] $ids   transaction ids.
	 * @param bool  $force hard delete.
	 * @return array id => ok.
	 */
	private function bulk_delete( $ids, $force ) {
		$admin = get_user_by( 'id', self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $admin->ID );
		$request = new WP_REST_Request( 'POST', '/terawallet/v1/admin/transactions/bulk' );
		$request->set_header( 'Idempotency-Key', 'bulk-' . wp_generate_password( 8, false ) );
		$request->set_body_params( array( 'action' => 'delete', 'ids' => $ids, 'force' => $force ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$results = $response->get_data()['results'];
		$this->assertSame( $ids, wp_list_pluck( $results, 'id' ), 'One result per id, in request order.' );
		return wp_list_pluck( $results, 'ok', 'id' );
	}

	/**
	 * Id order and delete mode.
	 *
	 * @return array
	 */
	public function bulk_modes() {
		return array(
			'debit first, soft'  => array( false, false ),
			'debit first, hard'  => array( false, true ),
			'credit first, soft' => array( true, false ),
			'credit first, hard' => array( true, true ),
		);
	}

	/**
	 * A refunded payment and its refund selected together: the payment cannot be deleted, so
	 * deleting only the refund would take the customer's money. Nothing at all is deleted.
	 *
	 * @dataProvider bulk_modes
	 *
	 * @param bool $credit_first refund row first.
	 * @param bool $force        hard delete.
	 */
	public function test_bulk_delete_of_a_refunded_payment_and_its_refund_moves_no_money( $credit_first, $force ) {
		foreach ( array( 'full', 'partial' ) as $kind ) {
			if ( 'full' === $kind ) {
				$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
				$debit = (int) $order->get_transaction_id();
				$this->refund( $order, 100 );
			} else {
				$order = new WC_Order();
				$order->set_customer_id( $this->user_id );
				$order->set_currency( 'INR' );
				$fee = new WC_Order_Item_Fee();
				$fee->set_name( 'Via wallet' );
				$fee->set_total( -4150 );
				$order->add_item( $fee );
				$order->set_total( 50 );
				$order->save();
				woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $order->get_id() ) );
				$debit = (int) wc_get_order( $order->get_id() )->get_meta( '_partial_pay_through_wallet_compleate' );
				wc_get_order( $order->get_id() )->update_status( 'cancelled' );
			}
			$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
			global $wpdb;
			$credit = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(transaction_id) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND type='credit'", $this->user_id ) ); // phpcs:ignore WordPress.DB
			$this->assertGreaterThan( $debit, $credit );
			$other = (int) woo_wallet()->wallet->credit( self::factory()->user->create(), 5, 'other', array( 'currency' => 'USD' ) );

			$ids = $credit_first ? array( $credit, $other, $debit ) : array( $debit, $other, $credit );
			$ok  = $this->bulk_delete( $ids, $force );

			$this->assertFalse( $ok[ $debit ], $kind );
			$this->assertFalse( $ok[ $credit ], $kind );
			$this->assertFalse( $ok[ $other ], $kind );
			$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, $kind );
		}
	}

	/**
	 * Ordinary rows are still deleted in bulk.
	 */
	public function test_bulk_delete_of_ordinary_rows() {
		$credit = (int) woo_wallet()->wallet->credit( $this->user_id, 30, 'a', array( 'currency' => 'USD' ) );
		$debit  = (int) woo_wallet()->wallet->debit( $this->user_id, 10, 'b', array( 'currency' => 'USD' ) );
		$this->assertSame( array( $credit => true, $debit => true ), $this->bulk_delete( array( $credit, $debit ), false ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * What happens to a refunded order before its debit is deleted.
	 *
	 * @return array
	 */
	public function order_changes() {
		$out = array();
		foreach ( array( 'EUR' => array( 100.0, 108.0 ), 'INR' => array( 8300.0, 100.0 ) ) as $currency => $amounts ) {
			foreach ( array( 'paid by card', 'method changed', 'reassigned' ) as $change ) {
				$out[ "$currency, $change" ]           = array( $currency, $amounts[0], $amounts[1], $change, true );
				$out[ "$currency, $change, unlinked" ] = array( $currency, $amounts[0], $amounts[1], $change, false );
			}
		}
		return $out;
	}

	/**
	 * A refunded wallet payment stays undeletable when its order no longer looks paid by it.
	 *
	 * @dataProvider order_changes
	 *
	 * @param string $currency order currency.
	 * @param float  $total    order total.
	 * @param float  $base     base debited.
	 * @param string $change   what changed on the order.
	 * @param bool   $linked   debit linked to its order before the refund.
	 */
	public function test_delete_after_a_refund_is_refused_when_the_order_changed( $currency, $total, $base, $change, $linked ) {
		$order = $this->full_payment( $currency, 'USD', $total, $base, $linked );
		$tx    = (int) $order->get_transaction_id();
		$this->refund( $order, $total );
		$order = wc_get_order( $order->get_id() );
		if ( 'reassigned' === $change ) {
			$order->set_customer_id( self::factory()->user->create() );
		} else {
			$order->set_payment_method( 'bacs' );
			if ( 'paid by card' === $change ) {
				$order->set_transaction_id( 'ch_123' );
			}
		}
		$order->save();
		foreach ( array( false, true ) as $hard ) {
			$this->assertWPError( woo_wallet()->wallet->delete_transaction( $tx, $hard ) );
		}
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Order total edited to 0 with nothing refunded: the debit may be deleted.
	 */
	public function test_delete_with_a_zero_total_and_no_refund_is_allowed() {
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$order->set_total( 0 );
		$order->save();
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( (int) $order->get_transaction_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * "Select all" with one refunded payment among other rows: nothing is deleted, so no
	 * debit is given back on its own, and the other paid order can still be refunded.
	 */
	public function test_bulk_delete_with_one_refunded_payment_deletes_nothing() {
		global $wpdb;
		$paid = $this->full_payment( 'EUR', 'USD', 50.0, 54.0, true );
		$back = new WC_Order();
		$back->set_customer_id( $this->user_id );
		$back->set_currency( 'INR' );
		$back->set_payment_method( 'wallet' );
		$back->set_total( 830 );
		$back->save();
		$back->payment_complete();
		$this->refund( $back, 830 );
		$this->assertEqualsWithDelta( 146.0, $this->raw(), 0.001 );

		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT transaction_id FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d ORDER BY transaction_id", $this->user_id ) ) ); // phpcs:ignore WordPress.DB
		$this->assertCount( 4, $ids );
		$this->assertSame( array( false ), array_values( array_unique( $this->bulk_delete( $ids, false ) ) ) );
		$this->assertEqualsWithDelta( 146.0, $this->raw(), 0.001 );
		$this->refund( wc_get_order( $paid->get_id() ), 50 );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * A transfer pair of two customers next to a refunded payment: the pair is not split.
	 */
	public function test_bulk_delete_does_not_split_a_transfer() {
		global $wpdb;
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$this->refund( $order, 100 );
		$sender = self::factory()->user->create();
		$from   = (int) woo_wallet()->wallet->credit( $sender, 50, 'seed', array( 'currency' => 'USD' ) );
		$out    = (int) woo_wallet()->wallet->debit( $sender, 50, 'transfer', array( 'currency' => 'USD' ) );
		$in     = (int) woo_wallet()->wallet->credit( $this->user_id, 50, 'transfer', array( 'currency' => 'USD' ) );
		$ok     = $this->bulk_delete( array( $out, $in, (int) $order->get_transaction_id() ), true );
		$this->assertSame( array( false ), array_values( array_unique( $ok ) ) );
		$this->assertEqualsWithDelta( 250.0, $this->raw(), 0.001 );
		$this->assertEqualsWithDelta( 0.0, (float) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(IF(type='credit',amount,-amount)) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $sender ) ), 0.001 ); // phpcs:ignore WordPress.DB
		$this->assertGreaterThan( 0, $from );
	}

	/**
	 * A refund in progress on one selected payment: nothing is deleted. Afterwards, with
	 * nothing refunded, duplicates and unknown ids do not stop the rest.
	 */
	public function test_bulk_delete_during_a_refund_deletes_nothing() {
		$order  = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$tx     = (int) $order->get_transaction_id();
		$credit = (int) woo_wallet()->wallet->credit( $this->user_id, 5, 'x', array( 'currency' => 'USD' ) );
		$other  = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_order_refund_' . $order->get_id() ) ) );
		try {
			$this->assertSame( array( $credit => false, $tx => false ), $this->bulk_delete( array( $credit, $tx ), false ) );
			$this->assertEqualsWithDelta( 97.0, $this->raw(), 0.001 );
		} finally {
			$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', 'woo_wallet_order_refund_' . $order->get_id() ) );
			$other->close();
		}
		$this->assertSame( array( $credit => true, $tx => true, 999999999 => false ), $this->bulk_delete( array( $credit, $tx, $tx, 999999999 ), false ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Give the order another total, as an admin edit does.
	 *
	 * @param WC_Order $order order.
	 * @param float    $total new total.
	 * @return WC_Order
	 */
	private function set_order_total( $order, $total ) {
		$order = wc_get_order( $order->get_id() );
		$order->set_total( $total );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Total edited after the payment: a refund returns its own share of what the wallet paid,
	 * and all refunds together never more than that.
	 *
	 * @dataProvider full_payments
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $total    order total.
	 * @param float  $base     base debited.
	 * @param bool   $linked   debit linked to its order.
	 */
	public function test_refund_after_the_total_was_edited( $currency, $active, $total, $base, $linked ) {
		// Down to 40%: half of that, then the other half.
		$order = $this->set_order_total( $this->full_payment( $currency, $active, $total, $base, $linked ), $total * 0.4 );
		$this->refund( $order, $total * 0.2 );
		$this->assertEqualsWithDelta( 200.0 - $base * 0.8, $this->raw(), 0.011 );
		$this->refund( $order, $total * 0.2 );
		$this->assertEqualsWithDelta( 200.0 - $base * 0.6, $this->raw(), 0.011, 'Was the whole payment.' );
		$notes = implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
		$this->assertStringContainsString( 'the total of this order is now', $notes );

		// Up to double: the wallet paid only the first half of it.
		woo_wallet()->wallet->credit( $this->user_id, 200.0 - $this->raw(), 'reset', array( 'currency' => 'USD' ) );
		$order = $this->set_order_total( $this->full_payment( $currency, $active, $total, $base, $linked ), $total * 2 );
		$this->refund( $order, $total );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		$this->assertNotSame( '', woo_wallet()->wallet->refund_refusal_reason( wc_get_order( $order->get_id() ), $total ) );
		$this->assertFalse( woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $order->get_id() ), $total, 'more' ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Debit from before the original amount was stored: the base amount is the paid total when
	 * the order is in base.
	 */
	public function test_refund_after_the_total_was_edited_without_an_original_amount() {
		global $wpdb;
		$order = $this->full_payment( 'USD', 'EUR', 100.0, 100.0, false );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->base_prefix}woo_wallet_transactions SET original_amount = NULL, original_currency = NULL WHERE transaction_id = %d", $order->get_transaction_id() ) ); // phpcs:ignore WordPress.DB
		$this->refund( $this->set_order_total( $order, 40 ), 40 );
		$this->assertEqualsWithDelta( 140.0, $this->raw(), 0.001 );
	}

	/**
	 * The order halved, and a second order for the other half carrying the same payment.
	 *
	 * @param WC_Order $order order.
	 * @param float    $total its total.
	 * @return WC_Order[]
	 */
	private function split( $order, $total ) {
		$other = new WC_Order();
		$other->set_customer_id( $this->user_id );
		$other->set_currency( $order->get_currency() );
		$other->set_payment_method( 'wallet' );
		$other->set_total( $total / 2 );
		$other->set_transaction_id( $order->get_transaction_id() );
		$other->set_status( 'processing' );
		$other->save();
		return array( $this->set_order_total( $order, $total / 2 ), wc_get_order( $other->get_id() ) );
	}

	/**
	 * Split order: the halves return the payment once, whichever is refunded first.
	 *
	 * @dataProvider full_payments
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $total    order total.
	 * @param float  $base     base debited.
	 * @param bool   $linked   debit linked to its order.
	 */
	public function test_split_order_returns_the_payment_once( $currency, $active, $total, $base, $linked ) {
		foreach ( array( false, true ) as $reverse ) {
			$orders = $this->split( $this->full_payment( $currency, $active, $total, $base, $linked ), $total );
			$tx     = (int) $orders[0]->get_transaction_id();
			$orders = $reverse ? array_reverse( $orders ) : $orders;
			$this->refund( $orders[0], $total / 2 );
			$this->assertEqualsWithDelta( 200.0 - $base / 2, $this->raw(), 0.001 );
			$result = woo_wallet()->wallet->delete_transaction( $tx );
			$this->assertWPError( $result, 'Half of it already went back.' );
			$this->refund( $orders[1], $total / 2 );
			$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );

			// Halves edited up afterwards: nothing left.
			foreach ( $orders as $order ) {
				$order = $this->set_order_total( $order, $total );
				$this->assertFalse( woo_wallet()->wallet->refund_order_to_wallet( $order, $total / 2, 'more' ) );
			}
			$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		}
	}

	/**
	 * One half refunded before 1.7.7, when only the order kept the count.
	 */
	public function test_split_order_counts_a_refund_from_before_the_shared_counter() {
		$orders = $this->split( $this->full_payment( 'EUR', 'EUR', 100.0, 108.0, true ), 100.0 );
		$orders[0]->update_meta_data( '_woo_wallet_refunded_base_total', 108 );
		$orders[0]->update_meta_data( '_woo_wallet_refunded_order_total', 50 );
		$orders[0]->save();
		$this->assertFalse( woo_wallet()->wallet->refund_order_to_wallet( $orders[1], 50, 'more' ) );
		$this->assertEqualsWithDelta( 92.0, $this->raw(), 0.001 );
	}

	/**
	 * Split order, payment deleted (money back): neither half can be refunded.
	 */
	public function test_split_order_after_the_payment_was_deleted_is_refused() {
		$orders = $this->split( $this->full_payment( 'INR', 'USD', 8300.0, 100.0, true ), 8300.0 );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( (int) $orders[0]->get_transaction_id() ) );
		foreach ( $orders as $order ) {
			$order = wc_get_order( $order->get_id() );
			$this->assertNotSame( '', woo_wallet()->wallet->refund_refusal_reason( $order, 4150 ) );
			$this->assertFalse( woo_wallet()->wallet->refund_order_to_wallet( $order, 4150, 'x' ) );
		}
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Both halves refunded at the same time: the second waits for the first.
	 */
	public function test_split_order_refunds_share_one_lock() {
		$orders = $this->split( $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true ), 100.0 );
		$other  = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock   = 'woo_wallet_order_refund_' . $orders[0]->get_id();
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );
		add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$this->assertFalse( woo_wallet()->wallet->refund_order_to_wallet( $orders[1], 50, 'x' ) );
		$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		$other->close();
		$this->assertNotFalse( woo_wallet()->wallet->refund_order_to_wallet( $orders[1], 50, 'x' ) );
		remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$this->assertEqualsWithDelta( 146.0, $this->raw(), 0.001 );
	}

	/**
	 * 1e8 and up does not fit the original amount column: sized by the order total.
	 */
	public function test_half_refund_of_an_order_too_large_for_the_column() {
		woo_wallet()->wallet->credit( $this->user_id, 9000, 'more', array( 'currency' => 'USD' ) );
		self::$active = 'IDR';
		wp_set_current_user( $this->user_id );
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( 'IDR' );
		$order->set_payment_method( 'wallet' );
		$order->set_total( 150000000 );
		$order->save();
		$order->payment_complete();
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, 'Paid 9000.' );
		$this->refund( wc_get_order( $order->get_id() ), 75000000 );
		$this->assertEqualsWithDelta( 4700.0, $this->raw(), 0.001 );
		$this->refund( wc_get_order( $order->get_id() ), 75000000 );
		$this->assertEqualsWithDelta( 9200.0, $this->raw(), 0.001 );
	}

	/**
	 * Order moved to the store currency after the payment: its own total is the measure.
	 */
	public function test_refund_after_the_order_currency_changed_to_base() {
		$order = $this->full_payment( 'INR', 'INR', 8300.0, 100.0, true );
		$order->set_currency( 'USD' );
		$order->save();
		$this->refund( $order, 4150 );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
	}

	/**
	 * Refunded in part, order deleted for good: the payment can still not be given back whole.
	 */
	public function test_delete_after_a_refund_and_a_deleted_order_is_refused() {
		foreach ( array( false, true ) as $on_split ) {
			$orders = $this->split( $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true ), 100.0 );
			$before = $this->raw();
			$tx     = (int) $orders[0]->get_transaction_id();
			$this->refund( $orders[ (int) $on_split ], 50 );
			wc_get_order( $orders[0]->get_id() )->delete( true );
			$this->assertWPError( woo_wallet()->wallet->delete_transaction( $tx ) );
			$this->assertWPError( woo_wallet()->wallet->delete_transaction( $tx, true ) );
			$this->assertEqualsWithDelta( $before + 54.0, $this->raw(), 0.001 );
			woo_wallet()->wallet->credit( $this->user_id, 200.0 - $this->raw(), 'reset', array( 'currency' => 'USD' ) );
		}
	}

	/**
	 * Payment deleted, row included, while the refund of a split half waits for the lock.
	 */
	public function test_split_refund_after_a_hard_delete_during_the_wait_pays_nothing() {
		$orders = $this->split( $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true ), 100.0 );
		$tx     = (int) $orders[0]->get_transaction_id();
		$delete = function ( $timeout ) use ( &$delete, $tx ) {
			remove_filter( 'woo_wallet_db_lock_timeout', $delete );
			$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx, true ) );
			return $timeout;
		};
		add_filter( 'woo_wallet_db_lock_timeout', $delete );
		$this->assertFalse( woo_wallet()->wallet->refund_order_to_wallet( $orders[1], 50, 'x' ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * A plugin that throws on the staff note does not undo the refund.
	 */
	public function test_throwing_note_listener_does_not_undo_the_refund() {
		$order = $this->set_order_total( $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true ), 40 );
		$throw = function ( $data ) {
			if ( false !== strpos( $data['comment_content'], 'the total of this order is now' ) ) {
				throw new Exception( 'boom' );
			}
			return $data;
		};
		add_filter( 'woocommerce_new_order_note_data', $throw );
		$this->refund( $order, 40 );
		remove_filter( 'woocommerce_new_order_note_data', $throw );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_refunds() );
		$this->assertEqualsWithDelta( 135.2, $this->raw(), 0.001 );
	}

	/**
	 * Id of the customer's newest live credit.
	 *
	 * @return int
	 */
	private function last_credit() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(transaction_id) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND type='credit' AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Staff undo a refund by deleting its credit: the store holds the payment again, so the
	 * reopened order is not charged a second time, and it can be refunded again.
	 *
	 * @dataProvider full_payments
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $total    order total.
	 * @param float  $base     base debited.
	 * @param bool   $linked   debit linked to its order.
	 */
	public function test_deleted_refund_credit_is_not_charged_again( $currency, $active, $total, $base, $linked ) {
		foreach ( array( false, true ) as $hard ) {
			$order = $this->full_payment( $currency, $active, $total, $base, $linked );
			$debit = (int) $order->get_transaction_id();
			$this->refund( $order, $total );
			$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, 'Refunded.' );
			$this->assertTrue( woo_wallet()->wallet->delete_transaction( $this->last_credit(), $hard ) );
			$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001, 'Undone.' );

			$order = wc_get_order( $order->get_id() );
			$order->update_status( 'pending' );
			wc_get_order( $order->get_id() )->payment_complete();
			$order = wc_get_order( $order->get_id() );
			$this->assertSame( $debit, (int) $order->get_transaction_id() );
			$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001, 'Not charged again.' );

			foreach ( $order->get_refunds() as $refund ) {
				$refund->delete( true );
			}
			wp_cache_flush();
			$this->refund( wc_get_order( $order->get_id() ), $total );
			$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, 'Refunded once more.' );
			$this->assertFalse( woo_wallet()->wallet->can_refund_to_wallet( wc_get_order( $order->get_id() ), $total ) );
		}
	}

	/**
	 * One of two partial refunds undone: only that part can be refunded again.
	 */
	public function test_one_deleted_refund_credit_of_two() {
		$order = $this->full_payment( 'INR', 'EUR', 8300.0, 100.0, true );
		$this->refund( $order, 2075 );
		$first = $this->last_credit();
		$this->refund( wc_get_order( $order->get_id() ), 4150 );
		$this->assertEqualsWithDelta( 175.0, $this->raw(), 0.001 );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $first ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $first ) ); // Again: moves nothing.
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->assertWPError( woo_wallet()->wallet->delete_transaction( (int) $order->get_transaction_id() ), 'Half is still refunded.' );
		$this->assertIsInt( woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $order->get_id() ), 8300.0, 'rest' ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, 'Never more than it paid.' );
	}

	/**
	 * Both the refund's credit and the payment deleted, one after the other: nothing happened.
	 */
	public function test_payment_can_be_deleted_after_its_refund_credit() {
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$this->refund( $order, 100 );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $this->last_credit() ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( (int) $order->get_transaction_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Paid again after the refund: deleting that refund's credit would charge two payments.
	 */
	public function test_refund_credit_of_an_order_paid_again_stays() {
		$order = $this->full_payment( 'INR', 'EUR', 8300.0, 100.0, true );
		$this->refund( $order, 8300 );
		$credit = $this->last_credit();
		wc_get_order( $order->get_id() )->update_status( 'pending' );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
		$this->assertWPError( woo_wallet()->wallet->get_delete_refusal( $credit ) );
		$this->assertWPError( woo_wallet()->wallet->delete_transaction( $credit ) );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * While the order is being paid or refunded in another request, the credit is not deleted.
	 */
	public function test_delete_of_a_refund_credit_waits_for_nobody() {
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$this->refund( $order, 100 );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_order_refund_' . $order->get_id() ) );
		$refused = woo_wallet()->wallet->delete_transaction( $this->last_credit() );
		$other->query( 'SELECT RELEASE_ALL_LOCKS()' );
		$other->close();
		$this->assertWPError( $refused );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * The refund was made before 1.7.7: its credit has no link to the payment.
	 *
	 * @dataProvider full_payments
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $total    order total.
	 * @param float  $base     base debited.
	 * @param bool   $linked   debit linked to its order.
	 */
	public function test_deleted_refund_credit_from_an_older_version( $currency, $active, $total, $base, $linked ) {
		global $wpdb;
		$other = $this->full_payment( $currency, $active, $total, $base, $linked ); // Same amount, refunded too.
		$this->refund( $other, $total );
		foreach ( array( 'default text', 'reason', 'WooCommerce refund deleted', 'paid again' ) as $case ) {
			$order  = $this->full_payment( $currency, $active, $total, $base, $linked );
			$debit  = (int) $order->get_transaction_id();
			$reason = 'reason' === $case ? 'Damaged' : '';
			$this->assertNotWPError( wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $total, 'reason' => $reason, 'refund_payment' => true ) ) );
			$credit = $this->last_credit();
			$this->age_refunded_payment( $debit, $linked );
			$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $credit, 'meta_key' => '_order_payment_refund' ) ); // phpcs:ignore WordPress.DB
			if ( 'WooCommerce refund deleted' === $case ) {
				foreach ( wc_get_order( $order->get_id() )->get_refunds() as $refund ) {
					$refund->delete( true );
				}
				wp_cache_flush();
			}
			if ( 'paid again' === $case ) {
				wc_get_order( $order->get_id() )->update_status( 'pending' );
				wc_get_order( $order->get_id() )->payment_complete();
				$this->assertWPError( woo_wallet()->wallet->delete_transaction( $credit ), $case );
			} else {
				$this->assertTrue( woo_wallet()->wallet->delete_transaction( $credit ), $case );
				wc_get_order( $order->get_id() )->update_status( 'pending' );
				wc_get_order( $order->get_id() )->payment_complete();
				$this->assertSame( $debit, (int) wc_get_order( $order->get_id() )->get_transaction_id(), $case );
			}
			$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001, "$case: charged once." );
			woo_wallet()->wallet->credit( $this->user_id, $base, 'reset', array( 'currency' => 'USD' ) );
		}
		$this->assertEqualsWithDelta( $base, (float) wc_get_order( $other->get_id() )->get_meta( '_woo_wallet_refunded_base_total' ), 0.001, 'The other order is not touched.' );
	}

	/**
	 * Refunded, then paid with a method that stores no transaction id (cash on delivery).
	 */
	public function test_refund_credit_of_an_order_paid_in_cash_stays() {
		$order = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		$this->refund( $order, 100 );
		$order = wc_get_order( $order->get_id() );
		$order->set_payment_method( 'cod' );
		$order->set_status( 'processing' );
		$order->save();
		$this->assertWPError( woo_wallet()->wallet->delete_transaction( $this->last_credit() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * A delete while the refund's emails are sent (the user lock is free by then) is refused.
	 */
	public function test_refund_credit_is_linked_before_other_plugins_run() {
		$linked = null;
		$look   = function ( $id, $user_id, $amount, $type ) use ( &$linked ) {
			$linked = 'credit' === $type ? get_wallet_transaction_meta( $id, '_order_payment_refund' ) : $linked;
		};
		$order  = $this->full_payment( 'EUR', 'USD', 100.0, 108.0, true );
		add_action( 'woo_wallet_transaction_recorded', $look, 1, 4 );
		$this->refund( $order, 100 );
		remove_action( 'woo_wallet_transaction_recorded', $look, 1 );
		$this->assertIsArray( $linked );
	}

	/**
	 * Split order: both refunds undone, then made again. Each half gets its own share back.
	 */
	public function test_split_order_with_both_refund_credits_deleted() {
		$order = $this->full_payment( 'INR', 'EUR', 8300.0, 100.0, true );
		list( $order, $half ) = $this->split( $order, 8300 );
		$w     = woo_wallet()->wallet;
		$a     = $w->refund_order_to_wallet( wc_get_order( $order->get_id() ), 4150.0, 'a' );
		$b     = $w->refund_order_to_wallet( wc_get_order( $half->get_id() ), 4150.0, 'b' );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		$this->assertTrue( $w->delete_transaction( $b ) );
		$this->assertTrue( $w->delete_transaction( $a ) );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
		$w->refund_order_to_wallet( wc_get_order( $half->get_id() ), 4150.0, 'b' );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$w->refund_order_to_wallet( wc_get_order( $order->get_id() ), 4150.0, 'a' );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		$this->assertFalse( $w->refund_order_to_wallet( wc_get_order( $half->get_id() ), 1.0, 'more' ) );

		// Undone in the order the refunds were made: the payment itself can be deleted then.
		$this->assertTrue( $w->delete_transaction( $this->last_credit() ) );
		$this->assertWPError( $w->delete_transaction( (int) $order->get_transaction_id() ) );
		$this->assertTrue( $w->delete_transaction( $this->last_credit() ) );
		$this->assertTrue( $w->delete_transaction( (int) $order->get_transaction_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Ledgers with 0, 3 and 8 decimals: thirds, all undone, leave nothing on the counters.
	 */
	public function test_deleted_refund_credits_on_other_decimals() {
		foreach ( array( 0, 3, 8 ) as $places ) {
			$decimals = function () use ( $places ) {
				return $places;
			};
			update_option( 'woocommerce_price_num_decimals', $places );
			add_filter( 'woo_wallet_ledger_decimals', $decimals );
			$start = $this->raw();
			$order = new WC_Order();
			$order->set_customer_id( $this->user_id );
			$order->set_currency( 'EUR' );
			$order->set_payment_method( 'wallet' );
			$order->set_total( 10 );
			$order->save();
			$order->payment_complete();
			$paid = $this->raw();
			$ids  = array();
			foreach ( array( 3.33, 3.33, 3.34 ) as $part ) {
				$ids[] = woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $order->get_id() ), $part, 'third' );
			}
			$this->assertEqualsWithDelta( $start, $this->raw(), 1e-7, "$places decimals" );
			foreach ( array_filter( $ids ) as $id ) {
				$this->assertTrue( woo_wallet()->wallet->delete_transaction( $id ) );
			}
			$this->assertEqualsWithDelta( $paid, $this->raw(), 1e-7 );
			woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $order->get_id() ), 10.0, 'all' );
			$this->assertEqualsWithDelta( $start, $this->raw(), 1e-7 );
			remove_filter( 'woo_wallet_ledger_decimals', $decimals );
		}
	}

	/**
	 * Old credits: a credit by hand with the refund's text is not taken for it, and of two orders
	 * refunded for the same reason and amount the right one is found.
	 */
	public function test_old_refund_credit_is_not_mixed_up() {
		global $wpdb;
		$orders = array();
		foreach ( array( 'a', 'b' ) as $key ) {
			$order = $this->full_payment( 'INR', 'EUR', 4150.0, 50.0, true );
			$debit = (int) $order->get_transaction_id();
			$this->assertNotWPError( wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 4150, 'reason' => 'Damaged', 'refund_payment' => true ) ) );
			$orders[ $key ] = array( $order->get_id(), $this->last_credit() );
			$this->age_refunded_payment( $debit, true );
			$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $this->last_credit(), 'meta_key' => '_order_payment_refund' ) ); // phpcs:ignore WordPress.DB
		}
		// Refund a, credit a 3 s later, refund b 2 s after that, credit b.
		$now = time() - 100;
		foreach ( array( 'a' => array( 0, 3 ), 'b' => array( 5, 8 ) ) as $key => $at ) {
			$refund = wc_get_order( $orders[ $key ][0] )->get_refunds()[0];
			$refund->set_date_created( $now + $at[0] );
			$refund->save();
			$wpdb->update( "{$wpdb->base_prefix}woo_wallet_transactions", array( 'date' => wp_date( 'Y-m-d H:i:s', $now + $at[1] ) ), array( 'transaction_id' => $orders[ $key ][1] ) ); // phpcs:ignore WordPress.DB
		}
		wp_cache_flush();
		$counter = function ( $key ) use ( $orders ) {
			return (float) wc_get_order( $orders[ $key ][0] )->get_meta( '_woo_wallet_refunded_base_total' );
		};
		$hand = woo_wallet()->wallet->credit( $this->user_id, 5, 'Wallet refund #' . $orders['a'][0], array( 'currency' => 'USD' ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $hand ) );
		$this->assertEqualsWithDelta( 50.0, $counter( 'a' ), 0.001 );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $orders['a'][1] ) );
		$this->assertEqualsWithDelta( 0.0, $counter( 'a' ), 0.001 );
		$this->assertEqualsWithDelta( 50.0, $counter( 'b' ), 0.001 );
	}

	/**
	 * Pay with the wallet, refund in full; the refund's credit as an older version made it.
	 *
	 * @param string $reason Reason; '' for the default text.
	 * @param bool   $old    From before 1.7.7: no link.
	 * @return array{0: int, 1: int} Order id, credit id.
	 */
	private function refunded_payment( $reason, $old ) {
		global $wpdb;
		$start = $this->raw();
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( 'INR' );
		$order->set_payment_method( 'wallet' );
		$order->set_total( 4150 );
		$order->save();
		$order->payment_complete();
		$this->assertEqualsWithDelta( $start - 50.0, $this->raw(), 0.001 );
		$this->assertNotWPError( wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 4150, 'reason' => $reason, 'refund_payment' => true ) ) );
		$this->assertEqualsWithDelta( $start, $this->raw(), 0.001 );
		$credit = $this->last_credit();
		if ( $old ) {
			$this->age_refunded_payment( (int) wc_get_order( $order->get_id() )->get_transaction_id(), true );
			$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $credit, 'meta_key' => '_order_payment_refund' ) ); // phpcs:ignore WordPress.DB
		}
		return array( $order->get_id(), $credit );
	}

	/**
	 * A credit by hand with the text and amount of the refund: not taken for it when the refund has
	 * its own credit; refused when nothing tells which is which.
	 */
	public function test_credit_by_hand_is_not_taken_for_the_refund() {
		self::$active = 'EUR';
		foreach ( array( false, true ) as $old ) {
			list( $id ) = $this->refunded_payment( '', $old );
			$start      = $this->raw();
			$hand       = woo_wallet()->wallet->credit( $this->user_id, 50, 'Wallet refund #' . $id, array( 'currency' => 'USD' ) );
			$result     = woo_wallet()->wallet->delete_transaction( $hand );
			if ( $old ) {
				$this->assertWPError( $result );
				$this->assertSame( 'woo_wallet_refund_unclear', $result->get_error_code() );
				$this->assertWPError( woo_wallet()->wallet->get_delete_refusal( $hand ) );
			} else {
				$this->assertTrue( $result );
			}
			$this->assertEqualsWithDelta( $old ? $start + 50 : $start, $this->raw(), 0.001 );
			$this->assertEqualsWithDelta( 50.0, (float) wc_get_order( $id )->get_meta( '_woo_wallet_refunded_base_total' ), 0.001, 'Still refunded.' );
			$this->assertWPError( woo_wallet()->wallet->delete_transaction( (int) wc_get_order( $id )->get_transaction_id() ) );
		}
	}

	/**
	 * Two orders refunded within seconds for the same reason and amount: the delete is refused.
	 */
	public function test_two_old_refunds_that_look_the_same_are_refused() {
		self::$active = 'EUR';
		$a            = $this->refunded_payment( 'Damaged', true );
		$b            = $this->refunded_payment( 'Damaged', true );
		$start        = $this->raw();
		foreach ( array( $a, $b ) as $one ) {
			$result = woo_wallet()->wallet->delete_transaction( $one[1] );
			$this->assertWPError( $result );
			$this->assertSame( 'woo_wallet_refund_unclear', $result->get_error_code() );
		}
		$this->assertEqualsWithDelta( $start, $this->raw(), 0.001 );
	}

	/**
	 * Staff edited the text of an old refund credit: its order is still found.
	 */
	public function test_edited_text_of_an_old_refund_credit() {
		self::$active = 'EUR';
		foreach ( array( '', 'Damaged' ) as $reason ) {
			list( $id, $credit ) = $this->refunded_payment( $reason, true );
			$start               = $this->raw();
			foreach ( array( 'Checked by staff', 'Checked twice' ) as $text ) {
				$this->assertTrue( woo_wallet()->wallet->update_transaction_details( $credit, $text ) );
			}
			$this->assertTrue( woo_wallet()->wallet->delete_transaction( $credit ) );
			$this->assertEqualsWithDelta( 0.0, (float) wc_get_order( $id )->get_meta( '_woo_wallet_refunded_base_total' ), 0.001 );
			wc_get_order( $id )->update_status( 'pending' );
			wc_get_order( $id )->payment_complete();
			$this->assertEqualsWithDelta( $start - 50.0, $this->raw(), 0.001, 'Charged once.' );
		}
	}

	/**
	 * The refund is counted before other plugins and emails run: a crash there cannot lose it.
	 */
	public function test_refund_is_counted_before_the_emails() {
		self::$active = 'EUR';
		$seen         = array();
		$listen       = function ( $transaction_id, $user_id, $amount, $type ) use ( &$seen ) {
			if ( 'credit' === $type ) {
				$refund = get_wallet_transaction_meta( $transaction_id, '_order_payment_refund' );
				$seen[] = get_wallet_transaction_meta( $refund['debit_id'], '_order_payment_refunded' )['base'];
			}
		};
		add_action( 'woo_wallet_transaction_recorded', $listen, 1, 4 );
		$this->refunded_payment( '', false );
		remove_action( 'woo_wallet_transaction_recorded', $listen, 1 );
		$this->assertEqualsWithDelta( array( 50.0 ), $seen, 0.001 );
	}

	/**
	 * A payment split over two orders: one half refunded before 1.7.7, the other since. Deleting the
	 * old credit still undoes the old refund, so the reopened half is not charged again.
	 */
	public function test_old_refund_credit_of_a_split_order() {
		global $wpdb;
		$order = $this->full_payment( 'INR', 'EUR', 8300.0, 100.0, true );
		$debit = (int) $order->get_transaction_id();
		$half  = new WC_Order();
		$half->set_customer_id( $this->user_id );
		$half->set_currency( 'INR' );
		$half->set_payment_method( 'wallet' );
		$half->set_transaction_id( (string) $debit );
		$half->set_total( 3320 );
		$half->set_status( 'processing' );
		$half->save();
		$order->set_total( 4980 );
		$order->save();
		$this->assertNotFalse( woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $order->get_id() ), 4980, 'Wallet refund #' . $order->get_id() ) );
		$credit = $this->last_credit();
		$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $credit, 'meta_key' => '_order_payment_refund' ) ); // phpcs:ignore WordPress.DB
		$this->assertNotFalse( woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $half->get_id() ), 3320, 'Half' ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.01 );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $credit ) );
		$this->assertEqualsWithDelta( 40.0, get_wallet_transaction_meta( $debit, '_order_payment_refunded' )['base'], 0.01 );
		$this->assertEqualsWithDelta( 0.0, (float) wc_get_order( $order->get_id() )->get_meta( '_woo_wallet_refunded_base_total' ), 0.01 );
	}
}
