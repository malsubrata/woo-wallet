<?php
/**
 * Partial payment on a resumed order.
 *
 * WooCommerce reuses a pending/failed order on a checkout retry (same cart hash)
 * and rebuilds its fee lines while keeping its meta. The wallet debit must follow
 * the fee now on the order, not the marker left by the earlier attempt.
 *
 * The resume is simulated by rewriting the order's "Via wallet" fee line and
 * running the checkout hook again — what WC does to the order on reuse.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Wallet::woocommerce_order_processed
 * @covers Woo_Wallet_Wallet::maybe_debit_partial_payment_on_status
 * @covers Woo_Wallet_Wallet::get_partial_payment_paid_amount
 * @covers Woo_Wallet_Wallet::process_cancelled_order
 * @covers Woo_Wallet_Wallet::process_partial_payment_refund
 * @covers Woo_Wallet_Wallet::verify_partial_payment_on_paid_status
 * @covers Woo_Wallet_Wallet::get_partial_payment_debit_row
 */
class Test_Partial_Payment_Resume extends WP_UnitTestCase {

	/**
	 * Active storefront currency for the test FX provider.
	 *
	 * @var string
	 */
	public static $active = 'USD';

	/**
	 * Units per 1 USD.
	 *
	 * @var array
	 */
	public static $rates = array(
		'USD' => 1.0,
		'KWD' => 0.3058,
		'INR' => 83.0,
	);

	/**
	 * Customer id.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Error shown by the last before_order_pay().
	 *
	 * @var string
	 */
	private $last_notice = '';

	/**
	 * Fresh customer, USD base, test FX provider.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		delete_option( '_wallet_settings_general' );
		self::$active = 'USD';
		self::$rates  = array(
			'USD' => 1.0,
			'KWD' => 0.3058,
			'INR' => 83.0,
		);
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-resume';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Partial_Payment_Resume::$active;
				}
				public function get_rate( $from, $to ) {
					if ( $from === $to ) {
						return 1.0;
					}
					$r = Test_Partial_Payment_Resume::$rates;
					return isset( $r[ $from ], $r[ $to ] ) ? $r[ $to ] / $r[ $from ] : null;
				}
			},
			1
		);
		$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
	}

	/**
	 * Unregister the provider and settings.
	 */
	public function tear_down() {
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-resume' );
		delete_option( '_wallet_settings_general' );
		parent::tear_down();
	}

	/**
	 * Raw ledger SUM for the customer (not the filtered balance).
	 *
	 * @return float
	 */
	private function raw() {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Ledger row count for the customer.
	 *
	 * @return int
	 */
	private function rows() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Order with a "Via wallet" fee.
	 *
	 * @param float  $gross    wallet amount.
	 * @param string $currency order currency.
	 * @return WC_Order
	 */
	private function make_order( $gross, $currency = 'USD' ) {
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$order->save();
		return $this->set_fee( $order->get_id(), $gross, $currency );
	}

	/**
	 * Rebuild the fee line the way WC does when it resumes an order.
	 *
	 * @param int         $order_id order id.
	 * @param float       $gross    new wallet amount (0 = line removed).
	 * @param string|null $currency new order currency, null = keep.
	 * @return WC_Order
	 */
	private function set_fee( $order_id, $gross, $currency = null ) {
		$order = wc_get_order( $order_id );
		$order->remove_order_items( 'fee' );
		if ( $currency ) {
			$order->set_currency( $currency );
		}
		if ( $gross > 0 ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( 'Via wallet' );
			$fee->set_total( -1 * $gross );
			$fee->set_total_tax( 0 );
			$order->add_item( $fee );
		}
		$order->save();
		return wc_get_order( $order_id );
	}

	/**
	 * Run the checkout hook (an order_created-mode debit attempt).
	 *
	 * @param int $order_id order id.
	 * @return string Error that stops the payment, '' = the gateway is called.
	 */
	private function checkout( $order_id ) {
		try {
			woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $order_id ) );
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
		return '';
	}

	/**
	 * The reported attack: fee 1 debited, order resumed with fee 101.
	 */
	public function test_resumed_order_with_larger_fee_debits_the_new_fee() {
		woo_wallet()->wallet->credit( $this->user_id, 1, 'seed' );
		$order = $this->make_order( 1 );
		$this->checkout( $order->get_id() );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );

		woo_wallet()->wallet->credit( $this->user_id, 101, 'top-up' );
		$this->set_fee( $order->get_id(), 101 );
		$this->checkout( $order->get_id() );

		$this->assertEqualsWithDelta( 1.0, $this->raw(), 0.001, 'Customer must have paid 101 in total, keeping only 1.' );
		$fresh = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 101.0, (float) $fresh->get_meta( '_partial_payment_base_amount' ), 0.001 );
		$this->assertNotEmpty( $fresh->get_meta( '_partial_pay_through_wallet_compleate' ) );
	}

	/**
	 * Fee shrinks or goes away after it was debited. A gateway payment for the old, smaller
	 * remainder may still be open, so the debit stays, the new payment is stopped on both
	 * routes, and the old payment completing the order is held.
	 *
	 * @dataProvider undebited_currencies
	 * @param string $currency order currency.
	 * @param float  $fee      wallet fee, order currency.
	 * @param float  $base     its base value.
	 */
	public function test_lowered_fee_keeps_the_debit_and_stops_the_payment( $currency, $fee, $base ) {
		self::$active = 'USD' === $currency ? 'KWD' : 'USD';
		foreach ( array( 0, $fee / 2 ) as $lowered ) {
			$before = $this->raw();
			woo_wallet()->wallet->credit( $this->user_id, 200, 'seed', array( 'currency' => 'USD' ) );
			$order = $this->make_order( $fee, $currency );
			$this->assertSame( '', $this->checkout( $order->get_id() ) );
			$this->set_fee( $order->get_id(), $lowered );

			$this->assertSame( 1, $this->before_order_pay( $order->get_id() ) );
			$this->assertNotSame( '', $this->checkout( $order->get_id() ) );
			$this->assertEqualsWithDelta( $before + 200.0 - $base, $this->raw(), 0.001 );
			$this->assertSame( 'pending', $this->status( $order->get_id() ) ); // The customer can still cancel it.

			wc_get_order( $order->get_id() )->payment_complete( 'ch_old' );
			$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
			$this->assertEqualsWithDelta( $before + 200.0 - $base, $this->raw(), 0.001 );
		}
	}

	/**
	 * Same, then the customer cancels to get the wallet amount back and the old payment lands.
	 */
	public function test_old_payment_after_lowered_fee_and_cancel_is_held() {
		woo_wallet()->wallet->credit( $this->user_id, 80, 'seed' );
		$order = $this->make_order( 80 );
		$this->checkout( $order->get_id() );
		$this->set_fee( $order->get_id(), 0 );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 80.0, $this->raw(), 0.001 );

		wc_get_order( $order->get_id() )->payment_complete( 'ch_old' );
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
	}

	/**
	 * A raised fee is not adjusted once the order is paid or awaiting confirmation.
	 */
	public function test_raised_fee_is_not_adjusted_once_payment_started() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 50 );
		$this->checkout( $order->get_id() );
		wc_get_order( $order->get_id() )->update_status( 'on-hold' );
		$this->set_fee( $order->get_id(), 80 );

		$this->assertSame( 1, $this->before_order_pay( $order->get_id() ) );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->assertSame( 2, $this->rows() );
	}

	/**
	 * The store API gets an error it can show, not a generic 500.
	 */
	public function test_store_api_checkout_with_lowered_fee_returns_a_route_error() {
		woo_wallet()->wallet->credit( $this->user_id, 80, 'seed' );
		$order = $this->make_order( 80 );
		$this->checkout( $order->get_id() );
		$this->set_fee( $order->get_id(), 0 );
		wc_load_cart();

		$this->expectException( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException::class );
		do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $order->get_id() ) );
	}

	/**
	 * An order without a customer has no wallet: never charge whoever pays it.
	 */
	public function test_order_pay_of_a_guest_order_takes_nothing_from_the_payer() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		wp_set_current_user( $this->user_id );
		$order = $this->make_order( 80 );
		$order->set_customer_id( 0 );
		$order->save();

		$this->assertSame( 1, $this->before_order_pay( $order->get_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Same fee twice (duplicate checkout call): still one debit row.
	 */
	public function test_unchanged_fee_is_idempotent() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 100 );
		$this->checkout( $order->get_id() );
		$rows = $this->rows();

		$this->checkout( $order->get_id() );

		$this->assertSame( $rows, $this->rows() );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * A change after part of the wallet payment was refunded is held, not recomputed.
	 */
	public function test_change_after_refund_holds_order() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 100 );
		$this->checkout( $order->get_id() );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( '_woo_wallet_partial_refunded_total', 10 );
		$order->save();
		$before = $this->raw();

		$this->set_fee( $order->get_id(), 150 );
		$this->checkout( $order->get_id() );

		$this->assertEqualsWithDelta( $before, $this->raw(), 0.001 );
		$this->assertSame( 'on-hold', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Credit refused (locked wallet): the order keeps its real debit and is held.
	 */
	public function test_locked_wallet_keeps_marker_and_holds() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 10 );
		$this->checkout( $order->get_id() );
		$tx = wc_get_order( $order->get_id() )->get_meta( '_partial_pay_through_wallet_compleate' );

		update_user_meta( $this->user_id, '_is_wallet_locked', true );
		$this->set_fee( $order->get_id(), 100 );
		$this->checkout( $order->get_id() );
		delete_user_meta( $this->user_id, '_is_wallet_locked' );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 190.0, $this->raw(), 0.001 );
		$this->assertEquals( $tx, $fresh->get_meta( '_partial_pay_through_wallet_compleate' ) );
		$this->assertEqualsWithDelta( 10.0, (float) $fresh->get_meta( '_partial_payment_base_amount' ), 0.001 );
		$this->assertSame( 'on-hold', $fresh->get_status() );
	}

	/**
	 * Stronger order currency (overdraw direction): 3 KWD → 30 KWD, ledger in USD.
	 * Active currency INR ≠ order currency, so the explicit `currency` arg is exercised.
	 */
	public function test_stronger_order_currency_debits_new_fee_in_base() {
		self::$active = 'INR';
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed', array( 'currency' => 'USD' ) );
		$order = $this->make_order( 3, 'KWD' );
		$this->checkout( $order->get_id() );

		$this->set_fee( $order->get_id(), 30 );
		$this->checkout( $order->get_id() );

		$this->assertEqualsWithDelta( 200 - round( 30 / 0.3058, 2 ), $this->raw(), 0.001 );
	}

	/**
	 * Weaker order currency (false-refusal direction): 83 INR → 830 INR.
	 */
	public function test_weaker_order_currency_debits_new_fee_in_base() {
		self::$active = 'KWD';
		woo_wallet()->wallet->credit( $this->user_id, 100, 'seed', array( 'currency' => 'USD' ) );
		$order = $this->make_order( 83, 'INR' );
		$this->checkout( $order->get_id() );

		$this->set_fee( $order->get_id(), 830 );
		$this->checkout( $order->get_id() );

		$this->assertEqualsWithDelta( 90.0, $this->raw(), 0.001 );
	}

	/**
	 * Same number, different currency on resume (10 USD to 10 INR): a change, and not one that
	 * can be called a raise, so the debit stays and the payment is stopped.
	 */
	public function test_currency_change_with_same_number_is_stopped() {
		woo_wallet()->wallet->credit( $this->user_id, 100, 'seed', array( 'currency' => 'USD' ) );
		$order = $this->make_order( 10, 'USD' );
		$this->checkout( $order->get_id() );

		$this->set_fee( $order->get_id(), 10, 'INR' );

		$this->assertNotSame( '', $this->checkout( $order->get_id() ) );
		$this->assertEqualsWithDelta( 90.0, $this->raw(), 0.001 );
	}

	/**
	 * FX drift between two paid statuses (payment_complete mode) is not a fee change.
	 */
	public function test_fx_drift_between_paid_statuses_is_not_a_change() {
		update_option( '_wallet_settings_general', array( 'partial_payment_debit_on' => 'payment_complete' ) );
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed', array( 'currency' => 'USD' ) );
		$order = $this->make_order( 30, 'KWD' );
		woo_wallet()->wallet->maybe_debit_partial_payment_on_status( $order->get_id() );
		$rows = $this->rows();
		$sum  = $this->raw();

		self::$rates['KWD'] = 0.25;
		woo_wallet()->wallet->maybe_debit_partial_payment_on_status( $order->get_id() );

		$this->assertSame( $rows, $this->rows() );
		$this->assertEqualsWithDelta( $sum, $this->raw(), 0.001 );
	}

	/**
	 * Cancel after the wallet line was removed (no new checkout): the real debit comes back.
	 */
	public function test_cancel_after_fee_removed_returns_the_debit() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 100 );
		$this->checkout( $order->get_id() );

		$this->set_fee( $order->get_id(), 0 ); // e.g. an admin deleted the fee line.
		woo_wallet()->wallet->process_cancelled_order( $order->get_id() );

		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		$this->assertNotEmpty( wc_get_order( $order->get_id() )->get_meta( '_woo_wallet_partial_payment_refunded' ) );
	}

	/**
	 * Cancel after the wallet line shrank, non-base order currency: the full base debit comes back.
	 */
	public function test_cancel_after_fee_shrunk_returns_full_debit_in_base() {
		self::$active = 'INR';
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed', array( 'currency' => 'USD' ) );
		$order = $this->make_order( 30, 'KWD' );
		$this->checkout( $order->get_id() );
		$this->assertEqualsWithDelta( 200 - round( 30 / 0.3058, 2 ), $this->raw(), 0.001 );

		$this->set_fee( $order->get_id(), 3 );
		self::$rates['KWD'] = 0.25; // FX drift must not change what comes back.
		woo_wallet()->wallet->process_cancelled_order( $order->get_id() );

		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Proportional WC refund after the wallet line was removed: sized from the debit.
	 */
	public function test_proportional_refund_after_fee_removed_uses_debited_amount() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 100 );
		$order->set_total( 100 );
		$order->save();
		$this->checkout( $order->get_id() );

		$order = $this->set_fee( $order->get_id(), 0 );
		$order->set_total( 100 );
		$order->save();
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 50,
			)
		);
		woo_wallet()->wallet->process_partial_payment_refund( $order->get_id(), $refund->get_id() );

		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001, 'Half of the 100 debit, although the fee line is gone.' );
	}

	/**
	 * Status of the order as stored.
	 *
	 * @param int $order_id order id.
	 * @return string
	 */
	private function status( $order_id ) {
		return WOO_Wallet_Helper::get_order_for_update( $order_id )->get_status();
	}

	/**
	 * Debit no longer matches the fee (step 1 could not reconcile, or an admin edited the
	 * fee line up): moving to processing, as COD does, holds the order.
	 */
	public function test_paid_status_holds_order_when_fee_exceeds_debit() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 1 );
		$this->checkout( $order->get_id() );
		$order = $this->set_fee( $order->get_id(), 101 ); // no checkout re-run.

		$order->update_status( 'processing' );

		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertSame( 'on-hold', $order->get_status(), 'The gateway\'s own instance must agree.' );
	}

	/**
	 * Checkout debit refused (balance spent in another tab), then COD moves it to processing.
	 */
	public function test_paid_status_holds_order_after_failed_checkout_debit() {
		woo_wallet()->wallet->credit( $this->user_id, 10, 'seed' );
		$order = $this->make_order( 50 );
		$this->assertNotSame( '', $this->checkout( $order->get_id() ) );
		$this->assertSame( 'pending', $this->status( $order->get_id() ) );

		wc_get_order( $order->get_id() )->update_status( 'processing' );

		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 10.0, $this->raw(), 0.001 );
	}

	/**
	 * After the review hold, an admin's manual status change releases it, and a gateway
	 * re-notifying afterwards (same debit, same fee) does not hold it again.
	 */
	public function test_admin_can_release_reviewed_order() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 1 );
		$this->checkout( $order->get_id() );
		$order = $this->set_fee( $order->get_id(), 101 );
		$order->update_status( 'processing' );
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );

		wc_get_order( $order->get_id() )->update_status( 'processing', '', true ); // admin.
		$this->assertSame( 'processing', $this->status( $order->get_id() ) );

		wc_get_order( $order->get_id() )->update_status( 'completed' ); // later automatic step.
		$this->assertSame( 'completed', $this->status( $order->get_id() ) );
	}

	/**
	 * A gateway calling payment_complete() again (webhook after the return redirect) must
	 * not release the hold: on-hold is a payment_complete status in WooCommerce.
	 */
	public function test_second_payment_complete_does_not_release_hold() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 1 );
		$this->checkout( $order->get_id() );
		$order = $this->set_fee( $order->get_id(), 101 );

		$order->payment_complete( 'txn_1' );
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );

		wc_get_order( $order->get_id() )->payment_complete( 'txn_1' );
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
	}

	/**
	 * Same for a failed checkout debit: a second non-manual paid transition keeps it held.
	 */
	public function test_failed_debit_hold_survives_second_automatic_transition() {
		woo_wallet()->wallet->credit( $this->user_id, 10, 'seed' );
		$order = $this->make_order( 50 );
		$this->checkout( $order->get_id() ); // refused, held.

		wc_get_order( $order->get_id() )->update_status( 'processing' );
		wc_get_order( $order->get_id() )->update_status( 'processing' );

		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
	}

	/**
	 * An admin release covers only the debit and fee it was given for: a later fee change
	 * followed by an automatic transition holds the order again.
	 */
	public function test_admin_release_does_not_cover_a_later_fee_change() {
		woo_wallet()->wallet->credit( $this->user_id, 300, 'seed' );
		$order = $this->make_order( 1 );
		$this->checkout( $order->get_id() );
		$order = $this->set_fee( $order->get_id(), 101 );
		$order->update_status( 'processing', '', true ); // admin releases fee 101 vs debit 1.
		$this->assertSame( 'processing', $this->status( $order->get_id() ) );

		$this->set_fee( $order->get_id(), 150 );
		wc_get_order( $order->get_id() )->update_status( 'completed' );

		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
	}

	/**
	 * Copy another order's debit marker onto a second order of the same customer (what a
	 * subscription renewal or an order duplicator does). Nothing may move for the copy.
	 *
	 * @param string $mode partial_payment_debit_on.
	 */
	private function assert_copied_marker_moves_no_money( $mode ) {
		update_option( '_wallet_settings_general', array( 'partial_payment_debit_on' => $mode ) );
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$parent = $this->make_order( 50 );
		if ( 'payment_complete' === $mode ) {
			wc_get_order( $parent->get_id() )->update_status( 'processing' );
		} else {
			$this->checkout( $parent->get_id() );
		}
		$parent = wc_get_order( $parent->get_id() );
		$this->assertNotEmpty( $parent->get_meta( '_partial_pay_through_wallet_compleate' ) );
		$sum = $this->raw();

		$copy = new WC_Order();
		$copy->set_customer_id( $this->user_id );
		$copy->set_currency( 'USD' );
		foreach ( array( '_partial_pay_through_wallet_compleate', '_partial_payment_base_amount', '_partial_payment_base_currency' ) as $key ) {
			$copy->update_meta_data( $key, $parent->get_meta( $key ) );
		}
		$copy->save();

		wc_get_order( $copy->get_id() )->update_status( 'processing' );
		$this->assertEqualsWithDelta( $sum, $this->raw(), 0.001, 'Reaching processing must not reverse the parent debit.' );
		$this->assertSame( 'processing', $this->status( $copy->get_id() ) );

		wc_get_order( $copy->get_id() )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( $sum, $this->raw(), 0.001, 'Cancelling the copy must not refund the parent debit.' );

		// The parent still owns its debit and can still be refunded.
		woo_wallet()->wallet->process_cancelled_order( $parent->get_id() );
		$this->assertEqualsWithDelta( $sum + 50, $this->raw(), 0.001 );
	}

	/**
	 * Copied marker, order_created mode.
	 */
	public function test_copied_marker_moves_no_money_order_created_mode() {
		$this->assert_copied_marker_moves_no_money( 'order_created' );
	}

	/**
	 * Copied marker, payment_complete mode.
	 */
	public function test_copied_marker_moves_no_money_payment_complete_mode() {
		$this->assert_copied_marker_moves_no_money( 'payment_complete' );
	}

	/**
	 * A debit written before 1.7.6 (no order binding) keeps the pre-1.7.6 behaviour:
	 * no reconcile and no hold.
	 */
	public function test_unbound_legacy_debit_is_left_alone() {
		global $wpdb;
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 10 );
		$this->checkout( $order->get_id() );
		$tx = wc_get_order( $order->get_id() )->get_meta( '_partial_pay_through_wallet_compleate' );
		$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $tx, 'meta_key' => '_partial_payment_order_id' ) ); // phpcs:ignore WordPress.DB
		$rows = $this->rows();

		$this->set_fee( $order->get_id(), 100 );
		$this->checkout( $order->get_id() );
		wc_get_order( $order->get_id() )->update_status( 'processing' );

		$this->assertSame( $rows, $this->rows() );
		$this->assertSame( 'processing', $this->status( $order->get_id() ) );
	}

	/**
	 * Normal order (debit matches fee) goes to processing untouched.
	 */
	public function test_paid_status_keeps_matching_order() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 100 );
		$this->checkout( $order->get_id() );

		wc_get_order( $order->get_id() )->update_status( 'processing' );

		$this->assertSame( 'processing', $this->status( $order->get_id() ) );
	}

	/**
	 * A later successful debit (checkout retry) clears the failed-debit flag.
	 */
	public function test_successful_retry_clears_failed_flag() {
		woo_wallet()->wallet->credit( $this->user_id, 10, 'seed' );
		$order = $this->make_order( 50 );
		$this->checkout( $order->get_id() ); // refused, held.
		woo_wallet()->wallet->credit( $this->user_id, 100, 'top-up' );
		$this->checkout( $order->get_id() ); // retry succeeds.

		wc_get_order( $order->get_id() )->update_status( 'processing' );

		$this->assertSame( 'processing', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 60.0, $this->raw(), 0.001 );
	}

	/**
	 * payment_complete mode: the debit at processing (priority 10) runs before the check (20).
	 */
	public function test_payment_complete_mode_debit_then_check_keeps_processing() {
		update_option( '_wallet_settings_general', array( 'partial_payment_debit_on' => 'payment_complete' ) );
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 100 );

		wc_get_order( $order->get_id() )->update_status( 'processing' );

		$this->assertSame( 'processing', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * M1: a full WooCommerce refund returns the wallet share (the order is already
	 * `refunded` when the hook runs). A gateway or plugin then moves it back to processing:
	 * held, no re-debit; an admin's manual change releases it. Base, stronger and weaker
	 * order currency, raw ledger SUM.
	 */
	public function test_wc_full_refund_then_reopen_is_held() {
		foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
			$rate = self::$rates[ $currency ];
			woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
			$before = $this->raw();
			$order  = $this->make_order( 50 * $rate, $currency );
			$order->set_total( 100 * $rate );
			$order->save();
			$this->checkout( $order->get_id() );
			$this->assertEqualsWithDelta( $before - 50, $this->raw(), 0.01, "$currency debit" );
			wc_get_order( $order->get_id() )->update_status( 'processing' );

			$refund = wc_create_refund(
				array(
					'order_id' => $order->get_id(),
					'amount'   => wc_get_order( $order->get_id() )->get_total(), // Stored total: 100 * 0.3058 overshoots it in float.
				)
			);
			$this->assertNotWPError( $refund, $currency );
			$this->assertSame( 'refunded', $this->status( $order->get_id() ), $currency );
			$this->assertEqualsWithDelta( $before, $this->raw(), 0.01, "$currency wallet share refunded" );

			wc_get_order( $order->get_id() )->update_status( 'processing' ); // Non-manual.
			$this->assertSame( 'on-hold', $this->status( $order->get_id() ), "$currency held" );
			$this->assertEqualsWithDelta( $before, $this->raw(), 0.01, "$currency no re-debit" );

			wc_get_order( $order->get_id() )->update_status( 'processing', '', true ); // Admin.
			$this->assertSame( 'processing', $this->status( $order->get_id() ), "$currency released" );
			$this->assertEqualsWithDelta( $before, $this->raw(), 0.01, "$currency release moves no money" );
		}
	}

	/**
	 * M2: WooCommerce asks the payment-complete status filter, on every status change of
	 * an order without date_paid, which status counts as paid. A held (failed-debit) order
	 * moved to on-hold must not be stamped paid, and replayed payment_complete() calls add
	 * no further hold note (one per review state, not one per call).
	 */
	public function test_held_order_is_not_stamped_paid_and_noted_once() {
		woo_wallet()->wallet->credit( $this->user_id, 10, 'seed' );
		$order = $this->make_order( 50 );
		$this->checkout( $order->get_id() ); // Debit refused: stays payable (1.7.7).
		wc_get_order( $order->get_id() )->update_status( 'on-hold' ); // Offline gateway that ignored the stop.
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertNull( wc_get_order( $order->get_id() )->get_date_paid(), 'Nothing was paid.' );

		$held_notes = function () use ( $order ) {
			$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
			return count( array_filter( $notes, function ( $n ) { return false !== strpos( $n->content, 'Held for review' ); } ) );
		};
		wc_get_order( $order->get_id() )->payment_complete( 'txn_m2' );
		$after_first = $held_notes();
		wc_get_order( $order->get_id() )->payment_complete( 'txn_m2' );
		wc_get_order( $order->get_id() )->payment_complete( 'txn_m2' );

		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertSame( $after_first, $held_notes(), 'Replays add no hold note.' );
		$this->assertEqualsWithDelta( 10.0, $this->raw(), 0.001 );
	}

	/**
	 * Customer's cancel link races a COD checkout: the cancel refunds the wallet share,
	 * then COD moves the order to processing. It must end on-hold.
	 */
	public function test_cancel_then_cod_processing_holds_order() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 50 );
		$this->checkout( $order->get_id() );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );

		wc_get_order( $order->get_id() )->update_status( 'processing' ); // COD, non-manual.

		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Same race through payment_complete(): the status filter keeps it out of processing.
	 */
	public function test_cancel_then_payment_complete_never_reaches_processing() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 50 );
		$this->checkout( $order->get_id() );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$before = did_action( 'woocommerce_order_status_processing' );

		wc_get_order( $order->get_id() )->payment_complete( 'txn_2' );

		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertSame( $before, did_action( 'woocommerce_order_status_processing' ) );
	}

	/**
	 * A checkout hook landing after the order was cancelled never debits.
	 */
	public function test_no_debit_on_cancelled_order() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 50 );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );

		$this->checkout( $order->get_id() );

		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * payment_complete() on an under-paid order goes straight to on-hold: no processing
	 * listeners (emails, cashback, fulfilment) ever see it as processing.
	 */
	public function test_payment_complete_on_mismatch_skips_processing_entirely() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 1 );
		$this->checkout( $order->get_id() );
		$order  = $this->set_fee( $order->get_id(), 101 );
		$before = did_action( 'woocommerce_order_status_processing' );

		$order->payment_complete( 'txn_3' );

		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertSame( $before, did_action( 'woocommerce_order_status_processing' ) );
	}

	/**
	 * A throwing credit during the resume reversal restores the order's tie to its debit.
	 */
	public function test_throwing_reversal_credit_restores_marker_and_holds() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 10 );
		$this->checkout( $order->get_id() );
		$tx = wc_get_order( $order->get_id() )->get_meta( '_partial_pay_through_wallet_compleate' );
		$this->set_fee( $order->get_id(), 50 );
		$boom = function ( $args ) {
			if ( 'credit' === $args['type'] ) {
				throw new RuntimeException( 'db gone' );
			}
			return $args;
		};
		add_filter( 'woo_wallet_transactions_args', $boom );
		try {
			woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $order->get_id() ) );
			$this->fail( 'Exception must propagate.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'db gone', $e->getMessage() );
		} finally {
			remove_filter( 'woo_wallet_transactions_args', $boom );
		}

		$fresh = WOO_Wallet_Helper::get_order_for_update( $order->get_id() );
		$this->assertEquals( $tx, $fresh->get_meta( '_partial_pay_through_wallet_compleate' ) );
		$this->assertEqualsWithDelta( 10.0, (float) $fresh->get_meta( '_partial_payment_base_amount' ), 0.001 );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertEqualsWithDelta( 190.0, $this->raw(), 0.001 );
	}

	/**
	 * A listener on woo_wallet_transaction_recorded throws after the reversal credit is
	 * saved: the order must not point at the reversed debit again, or a later cancel
	 * refunds it a second time.
	 */
	public function test_listener_throwing_after_reversal_credit_cannot_refund_twice() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 10 );
		$this->checkout( $order->get_id() );
		$this->set_fee( $order->get_id(), 50 );
		$boom = function ( $id, $user_id, $amount, $type ) {
			if ( 'credit' === $type ) {
				throw new RuntimeException( 'listener failed' );
			}
		};
		add_action( 'woo_wallet_transaction_recorded', $boom, 10, 4 );
		try {
			woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $order->get_id() ) );
			$this->fail( 'Exception must propagate.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'listener failed', $e->getMessage() );
		} finally {
			remove_action( 'woo_wallet_transaction_recorded', $boom, 10 );
		}
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, 'The 10 debit was returned.' );
		$fresh = WOO_Wallet_Helper::get_order_for_update( $order->get_id() );
		$this->assertEmpty( $fresh->get_meta( '_partial_pay_through_wallet_compleate' ) );
		$this->assertSame( 'on-hold', $fresh->get_status() );

		$fresh->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, 'Cancel must not refund the reversed debit again.' );

		// The unpaid 50 fee keeps the order out of a paid status.
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'pending' );
		$order->save();
		wc_get_order( $order->get_id() )->payment_complete( 'txn_listener' );
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
	}

	/**
	 * The order is cancelled while checkout reconciles it (customer cancel link or the
	 * unpaid-order cron): the cancel sees no marker, the new debit lands after it. The
	 * cancelled order must end up with no wallet money taken.
	 */
	public function test_cancel_during_reconcile_leaves_no_debit_on_cancelled_order() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 10 );
		$this->checkout( $order->get_id() );
		$this->set_fee( $order->get_id(), 50 );
		$cancel = function ( $order_id ) {
			wc_get_order( $order_id )->update_status( 'cancelled' );
		};
		add_action( 'woo_wallet_partial_payment_refunded', $cancel );
		try {
			$this->checkout( $order->get_id() );
		} finally {
			remove_action( 'woo_wallet_partial_payment_refunded', $cancel );
		}
		$this->assertSame( 'cancelled', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, 'A cancelled order keeps no wallet money.' );
	}

	/**
	 * Cashback rows credited to the customer.
	 *
	 * @return float
	 */
	private function cashback_total() {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND type='credit' AND category='cashback' AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Fixed 5 cashback on cart rule, credited on the given statuses.
	 *
	 * @param array $statuses cashback statuses.
	 */
	private function enable_cashback( array $statuses ) {
		update_option(
			'_wallet_settings_credit',
			array(
				'is_enable_cashback_reward_program' => 'on',
				'cashback_rule'                     => 'cart',
				'cashback_type'                     => 'fixed',
				'cashback_amount'                   => 5,
				'min_cart_amount'                   => 0.01,
				'exclude_role'                      => array(),
				'process_cashback_status'           => $statuses,
			)
		);
	}

	/**
	 * Cashback on processing only, and another plugin auto-completes the order on the
	 * processing hook before cashback runs: cashback is still credited (as before 1.7.6).
	 */
	public function test_cashback_survives_another_listener_moving_the_order_on() {
		$this->enable_cashback( array( 'processing' ) );
		// Boot registered the default statuses; this store hooks processing only.
		remove_action( 'woocommerce_order_status_completed', array( woo_wallet()->wallet, 'wallet_cashback' ), 12 );
		$auto_complete = function ( $order_id ) {
			wc_get_order( $order_id )->update_status( 'completed' );
		};
		add_action( 'woocommerce_order_status_processing', $auto_complete, 10 );
		try {
			woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
			$order = $this->make_order( 10 );
			$order->set_total( 100 );
			$order->save();
			$this->checkout( $order->get_id() );
			wc_get_order( $order->get_id() )->update_status( 'processing' );
		} finally {
			remove_action( 'woocommerce_order_status_processing', $auto_complete, 10 );
			add_action( 'woocommerce_order_status_completed', array( woo_wallet()->wallet, 'wallet_cashback' ), 12 );
			delete_option( '_wallet_settings_credit' );
		}
		$this->assertSame( 'completed', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 5.0, $this->cashback_total(), 0.001 );
	}

	/**
	 * An under-paid order held by the fallback status hook gets no cashback, even when
	 * on-hold is itself a cashback status.
	 */
	public function test_held_underpaid_order_gets_no_cashback() {
		$this->enable_cashback( array( 'processing', 'on-hold' ) );
		add_action( 'woocommerce_order_status_on-hold', array( woo_wallet()->wallet, 'wallet_cashback' ), 12 );
		try {
			woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
			$order = $this->make_order( 1 );
			$order->set_total( 100 );
			$order->save();
			$this->checkout( $order->get_id() );
			$order = $this->set_fee( $order->get_id(), 101 );
			$order->set_total( 100 );
			$order->save();
			wc_get_order( $order->get_id() )->update_status( 'processing' );
		} finally {
			remove_action( 'woocommerce_order_status_on-hold', array( woo_wallet()->wallet, 'wallet_cashback' ), 12 );
			delete_option( '_wallet_settings_credit' );
		}
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 0.0, $this->cashback_total(), 0.001 );
	}

	/**
	 * payment_complete mode: an admin edit of the fee after the debit, then Complete, moves
	 * no money. The automatic transition holds; the admin's manual one releases.
	 */
	public function test_payment_complete_mode_fee_edit_never_redebits() {
		update_option( '_wallet_settings_general', array( 'partial_payment_debit_on' => 'payment_complete' ) );
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 100 );
		wc_get_order( $order->get_id() )->update_status( 'processing' ); // debit 100.
		$rows = $this->rows();

		$this->set_fee( $order->get_id(), 60 ); // admin recalculated.
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$this->assertSame( $rows, $this->rows() );
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );

		wc_get_order( $order->get_id() )->update_status( 'completed', '', true );
		$this->assertSame( $rows, $this->rows() );
		$this->assertSame( 'completed', $this->status( $order->get_id() ) );
	}

	/**
	 * The reversal fires woo_wallet_partial_payment_refunded with the credit, BEFORE the new
	 * debit's woo_wallet_partial_payment_completed (Pro boost returns lots of the old debit).
	 */
	public function test_reversal_fires_refunded_event_before_new_completed() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 10 );
		$this->checkout( $order->get_id() );
		$this->set_fee( $order->get_id(), 50 );
		$events = array();
		$on_ref = function ( $order_id, $credit_id ) use ( &$events ) {
			$events[] = array( 'refunded', (int) $credit_id );
		};
		$on_cmp = function ( $debit_id ) use ( &$events ) {
			$events[] = array( 'completed', (int) $debit_id );
		};
		add_action( 'woo_wallet_partial_payment_refunded', $on_ref, 10, 2 );
		add_action( 'woo_wallet_partial_payment_completed', $on_cmp, 10, 1 );
		$this->checkout( $order->get_id() );
		remove_action( 'woo_wallet_partial_payment_refunded', $on_ref, 10 );
		remove_action( 'woo_wallet_partial_payment_completed', $on_cmp, 10 );

		$this->assertCount( 2, $events );
		$this->assertSame( 'refunded', $events[0][0] );
		$this->assertGreaterThan( 0, $events[0][1] );
		$this->assertSame( 'completed', $events[1][0] );
	}

	/**
	 * original_amount clamped by DECIMAL(16,8) (fee >= 1e8, e.g. IDR/VND): no false hold,
	 * reversals sized from the fee line.
	 */
	public function test_overflowed_original_amount_falls_back_to_fee_line() {
		global $wpdb;
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 100 );
		$this->checkout( $order->get_id() );
		$tx = wc_get_order( $order->get_id() )->get_meta( '_partial_pay_through_wallet_compleate' );
		$wpdb->update( "{$wpdb->base_prefix}woo_wallet_transactions", array( 'original_amount' => '99999999.99999999' ), array( 'transaction_id' => $tx ) ); // phpcs:ignore WordPress.DB

		$this->assertEqualsWithDelta( 100.0, woo_wallet()->wallet->get_partial_payment_paid_amount( wc_get_order( $order->get_id() ) ), 0.001 );
		wc_get_order( $order->get_id() )->update_status( 'processing' );
		$this->assertSame( 'processing', $this->status( $order->get_id() ) );
	}

	/**
	 * payment_complete mode: debited at processing, cancelled (wallet share refunded),
	 * then reopened. The wallet share is never taken a second time: a second debit could
	 * never be refunded. A gateway reopening holds it; an admin reopening releases it.
	 * Cancelling again returns nothing more and loses nothing.
	 */
	public function test_reopened_order_after_cancel_refund_is_not_debited_again() {
		update_option( '_wallet_settings_general', array( 'partial_payment_debit_on' => 'payment_complete' ) );
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 50 );
		wc_get_order( $order->get_id() )->update_status( 'processing' );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );

		wc_get_order( $order->get_id() )->update_status( 'processing' ); // gateway / webhook.
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );

		wc_get_order( $order->get_id() )->update_status( 'processing', '', true ); // admin.
		$this->assertSame( 'processing', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );

		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * order_created mode, KWD order: the wallet share was refunded (refund button state:
	 * flag set, marker cleared) and the customer then resumes the order. Not debited
	 * again, and payment_complete() holds it instead of shipping it with the share unpaid.
	 */
	public function test_resumed_order_after_wallet_refund_is_held_not_debited() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 15.29, 'KWD' ); // 50 USD.
		$this->checkout( $order->get_id() );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.01 );
		woo_wallet()->wallet->credit( $this->user_id, 15.29, 'refund', array( 'currency' => 'KWD' ) );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( '_woo_wallet_partial_payment_refunded', true );
		$order->delete_meta_data( '_partial_pay_through_wallet_compleate' );
		$order->save();

		$this->checkout( $order->get_id() ); // resumed.
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.01 );

		wc_get_order( $order->get_id() )->payment_complete( 'txn_resume' );
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.01 );
	}

	/**
	 * Currencies for the undebited-fee tests: code => [ wallet fee, base debit ].
	 *
	 * @return array
	 */
	public function undebited_currencies() {
		return array(
			'base'     => array( 'USD', 80.0, 80.0 ),
			'stronger' => array( 'KWD', 30.58, 100.0 ),
			'weaker'   => array( 'INR', 8300.0, 100.0 ),
		);
	}

	/**
	 * Run what WC_Form_Handler::pay_action() fires before it takes a payment.
	 *
	 * @param int $order_id order id.
	 * @return int Error notices raised (any stops the payment).
	 */
	private function before_order_pay( $order_id ) {
		wc_load_cart();
		wc_clear_notices();
		do_action( 'woocommerce_before_pay_action', wc_get_order( $order_id ) );
		$errors            = wc_notice_count( 'error' );
		$this->last_notice = $errors ? wc_get_notices( 'error' )[0]['notice'] : '';
		wc_clear_notices();
		return $errors;
	}

	/**
	 * A fee written on an order without the checkout hook, then paid: held, for
	 * payment_complete(), COD and a gateway that sets the status itself.
	 *
	 * @dataProvider undebited_currencies
	 * @param string $currency order currency.
	 * @param float  $fee      wallet fee, order currency.
	 */
	public function test_undebited_fee_is_held_however_it_is_paid( $currency, $fee ) {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed', array( 'currency' => 'USD' ) );

		$card = $this->make_order( $fee, $currency );
		$card->payment_complete( 'ch_1' );
		$this->assertSame( 'on-hold', $this->status( $card->get_id() ) );

		$cod = $this->make_order( $fee, $currency );
		$this->assertSame( 'on-hold', apply_filters( 'woocommerce_cod_process_payment_order_status', 'processing', $cod ) );

		$direct = $this->make_order( $fee, $currency );
		$direct->update_status( 'processing' );
		$this->assertSame( 'on-hold', $this->status( $direct->get_id() ) );

		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Order-pay takes the wallet share first, once, in the order currency.
	 *
	 * @dataProvider undebited_currencies
	 * @param string $currency order currency.
	 * @param float  $fee      wallet fee, order currency.
	 * @param float  $base     expected ledger debit.
	 */
	public function test_order_pay_debits_the_wallet_share_once( $currency, $fee, $base ) {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed', array( 'currency' => 'USD' ) );
		// The shopper browses in another currency than the order's.
		self::$active = 'USD' === $currency ? 'KWD' : 'USD';
		$order        = $this->make_order( $fee, $currency );

		$this->assertSame( 0, $this->before_order_pay( $order->get_id() ) );
		$this->assertSame( 0, $this->before_order_pay( $order->get_id() ) ); // Declined card, second try.
		wc_get_order( $order->get_id() )->payment_complete( 'ch_2' );

		$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001 );
		$this->assertSame( 2, $this->rows() );
		$this->assertContains( $this->status( $order->get_id() ), array( 'processing', 'completed' ) );
	}

	/**
	 * Order-pay stops before the gateway when the wallet cannot pay its share.
	 *
	 * @dataProvider undebited_currencies
	 * @param string $currency order currency.
	 * @param float  $fee      wallet fee, order currency.
	 */
	public function test_order_pay_is_stopped_when_the_wallet_share_is_refused( $currency, $fee ) {
		woo_wallet()->wallet->credit( $this->user_id, 5, 'seed', array( 'currency' => 'USD' ) );
		$order = $this->make_order( $fee, $currency );

		$this->assertSame( 1, $this->before_order_pay( $order->get_id() ) );
		$this->assertEqualsWithDelta( 5.0, $this->raw(), 0.001 );
		$this->assertSame( 'pending', $this->status( $order->get_id() ) );
		$this->assertStringContainsString( 'try again', $this->last_notice ); // Still payable (1.7.7).
	}

	/**
	 * A wallet fee WooCommerce itself adds to a pending order is debited on order-pay.
	 */
	public function test_store_api_checkout_get_then_order_pay_debits() {
		wp_set_current_user( $this->user_id );
		woo_wallet()->wallet->credit( $this->user_id, 80, 'seed' );
		WC()->session  = null;
		WC()->customer = null;
		WC()->cart     = null;
		WC()->initialize_session();
		WC()->initialize_cart();
		$product = new WC_Product_Simple();
		$product->set_name( 'Undebited fee' );
		$product->set_regular_price( 100 );
		$product->set_virtual( true );
		$product->save();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id() );
		WC()->cart->calculate_totals();
		$order = ( new \Automattic\WooCommerce\StoreApi\Utilities\OrderController() )->create_order_from_cart();
		$order->set_customer_id( $this->user_id );
		$order->set_status( 'pending' );
		$order->save();
		$this->checkout( $order->get_id() );
		WC()->session->set( 'store_api_draft_order', $order->get_id() );

		update_wallet_partial_payment_session( 80 );
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		clean_post_cache( $order->get_id() );
		// The premise: WooCommerce wrote the fee on the same order and nothing was debited.
		$this->assertEqualsWithDelta( 80.0, get_order_partial_payment_amount( $order->get_id() ), 0.001 );
		$this->assertEqualsWithDelta( 80.0, $this->raw(), 0.001 );

		$this->assertSame( 0, $this->before_order_pay( $order->get_id() ) );
		$order = wc_get_order( $order->get_id() );
		$order->set_payment_method( 'bacs' ); // Chosen on the order-pay form.
		$order->save();
		$order->payment_complete( 'ch_3' );

		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
		$this->assertContains( $this->status( $order->get_id() ), array( 'processing', 'completed' ) );
	}

	/**
	 * Debit lock busy: nothing taken, payment stopped, order still payable; if a gateway
	 * completes it anyway it is held.
	 */
	public function test_debit_lock_timeout_stops_order_pay_and_is_held() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = $this->make_order( 80 );
		add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_debit_partial_' . $order->get_id() ) ) );
		try {
			$this->assertSame( 1, $this->before_order_pay( $order->get_id() ) );
			$this->assertSame( 'pending', $this->status( $order->get_id() ) );
			$this->checkout( $order->get_id() );
			wc_get_order( $order->get_id() )->payment_complete( 'ch_4' );
		} finally {
			$other->close();
			remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		}
		$this->assertSame( 'on-hold', $this->status( $order->get_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Payment_complete mode takes the share at the paid status: never held before that, also
	 * when the store debits on completed only.
	 */
	public function test_payment_complete_mode_is_not_held_before_its_debit() {
		update_option( '_wallet_settings_general', array( 'partial_payment_debit_on' => 'payment_complete' ) );
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );

		$order = $this->make_order( 80 );
		$this->assertSame( 0, $this->before_order_pay( $order->get_id() ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		$this->assertSame( 'processing', apply_filters( 'woocommerce_cod_process_payment_order_status', 'processing', $order ) );
		$order->payment_complete( 'ch_5' );
		$this->assertContains( $this->status( $order->get_id() ), array( 'processing', 'completed' ) );
		$this->assertEqualsWithDelta( 120.0, $this->raw(), 0.001 );

		$on_completed = function () {
			return array( 'completed' );
		};
		add_filter( 'wallet_debit_partial_payment_status', $on_completed );
		$later = $this->make_order( 80 );
		remove_action( 'woocommerce_order_status_processing', array( woo_wallet()->wallet, 'maybe_debit_partial_payment_on_status' ) );
		$later->update_status( 'processing' );
		$this->assertSame( 'processing', $this->status( $later->get_id() ) );
		add_action( 'woocommerce_order_status_processing', array( woo_wallet()->wallet, 'maybe_debit_partial_payment_on_status' ) );
		wc_get_order( $later->get_id() )->update_status( 'completed' );
		remove_filter( 'wallet_debit_partial_payment_status', $on_completed );
		$this->assertSame( 'completed', $this->status( $later->get_id() ) );
		$this->assertEqualsWithDelta( 40.0, $this->raw(), 0.001 );
	}

	/**
	 * An order accepted before this check existed is not pulled back when it is completed,
	 * and an admin can release a held one.
	 */
	public function test_undebited_fee_accepted_orders_and_manual_release() {
		$accepted = $this->make_order( 80 );
		$verify   = array( woo_wallet()->wallet, 'verify_partial_payment_on_paid_status' );
		remove_action( 'woocommerce_order_status_processing', $verify, 11 );
		$accepted->update_status( 'processing' );
		add_action( 'woocommerce_order_status_processing', $verify, 11, 3 );
		wc_get_order( $accepted->get_id() )->update_status( 'completed' );
		$this->assertSame( 'completed', $this->status( $accepted->get_id() ) );

		$held = $this->make_order( 80 );
		$held->payment_complete( 'ch_6' );
		$this->assertSame( 'on-hold', $this->status( $held->get_id() ) );
		wc_get_order( $held->get_id() )->update_status( 'processing', '', true );
		$this->assertSame( 'processing', $this->status( $held->get_id() ) );
	}

	/**
	 * Wallet-amount warnings on an order.
	 *
	 * @param int $order_id order id.
	 * @return int
	 */
	private function review_notes( $order_id ) {
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order_id ) ), 'content' );
		return count( preg_grep( '/^The wallet amount on this order (was not fully paid|has not been taken)/', $notes ) );
	}

	/**
	 * An undebited order going on-hold (bank transfer) tells the admin once; a held one is
	 * not noted twice; a debited one is not noted.
	 */
	public function test_undebited_on_hold_order_is_noted_once() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$bacs = $this->make_order( 80 );
		$bacs->update_status( 'on-hold' );
		$this->assertSame( 1, $this->review_notes( $bacs->get_id() ) );

		$direct = $this->make_order( 80 );
		$direct->update_status( 'processing' );
		$this->assertSame( 'on-hold', $this->status( $direct->get_id() ) );
		$this->assertSame( 1, $this->review_notes( $direct->get_id() ) );

		$paid = $this->make_order( 80 );
		$this->checkout( $paid->get_id() );
		wc_get_order( $paid->get_id() )->update_status( 'on-hold' );
		$this->assertSame( 0, $this->review_notes( $paid->get_id() ) );
	}

	/**
	 * Fee changed after it was debited: order-pay returns the old debit and takes the new one.
	 *
	 * @dataProvider undebited_currencies
	 * @param string $currency order currency.
	 * @param float  $fee      wallet fee, order currency.
	 * @param float  $base     its base value.
	 */
	public function test_order_pay_reconciles_a_changed_fee( $currency, $fee, $base ) {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed', array( 'currency' => 'USD' ) );
		$order = $this->make_order( $fee / 2, $currency );
		$this->checkout( $order->get_id() );
		$this->assertEqualsWithDelta( 200.0 - $base / 2, $this->raw(), 0.001 );
		$this->set_fee( $order->get_id(), $fee );

		$this->assertSame( 0, $this->before_order_pay( $order->get_id() ) );
		$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001 );
	}
}
