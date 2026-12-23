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
					$usd = array( 'USD' => 1.0, 'EUR' => Test_Wallet_Refund_Fx::$usd_per_eur, 'INR' => 1 / 83 );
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
}
