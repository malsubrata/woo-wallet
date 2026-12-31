<?php
/**
 * Reversals after the order currency changed since the wallet debit (H1, 1.7.7).
 *
 * The wallet share was debited, then the order was resumed in another currency and its
 * "Via wallet" fee line went away. Before 1.7.7 get_partial_payment_paid_amount() fell back
 * to the fee line whenever the currencies differed, so cancelling (the way out the 1.7.6
 * stop message offers), the refund button and a proportional refund returned 0 and the
 * cancel deleted the debit marker. Every reversal must return the debit itself.
 *
 * Base USD. Raw ledger SUM asserted, never the filtered balance.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Wallet::get_partial_payment_paid_amount
 * @covers Woo_Wallet_Wallet::get_partial_payment_unrefunded
 * @covers Woo_Wallet_Wallet::prepare_partial_payment_reversal
 * @covers Woo_Wallet_Wallet::process_cancelled_order
 * @covers Woo_Wallet_Wallet::process_partial_payment_refund
 * @covers Woo_Wallet_Ajax::woo_wallet_refund_partial_payment
 */
class Test_Partial_Payment_Currency_Change_Reversal extends WP_Ajax_UnitTestCase {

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
	public static $rates = array();

	/**
	 * Customer id.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * USD base, test FX provider, shop manager, AJAX handlers.
	 */
	public function setUp(): void {
		parent::setUp();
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
					return 'test-fx-h1';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Partial_Payment_Currency_Change_Reversal::$active;
				}
				public function get_rate( $from, $to ) {
					if ( $from === $to ) {
						return 1.0;
					}
					$r = Test_Partial_Payment_Currency_Change_Reversal::$rates;
					return isset( $r[ $from ], $r[ $to ] ) ? $r[ $to ] / $r[ $from ] : null;
				}
			},
			1
		);
		$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		if ( ! class_exists( 'Woo_Wallet_Ajax' ) ) {
			require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-ajax.php';
		}
		new Woo_Wallet_Ajax();
	}

	/**
	 * Unregister the provider, clear settings and request globals.
	 */
	public function tearDown(): void {
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-h1' );
		delete_option( '_wallet_settings_general' );
		unset( $_POST['order_id'], $_POST['security'], $_REQUEST['security'] );
		parent::tearDown();
	}

	/**
	 * Raw ledger SUM for the customer, base currency.
	 *
	 * @return float
	 */
	private function raw() {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Debited order: 100 USD seeded (explicit currency, active may differ), $fee in $currency
	 * taken by the checkout hook, then the fee line removed and the order moved to $new_currency.
	 *
	 * @param float  $fee          wallet fee, $currency.
	 * @param string $currency     order currency at the debit.
	 * @param string $new_currency order currency after the resume.
	 * @param float  $new_fee      fee line after the resume, $new_currency (0 = removed).
	 * @return int order id.
	 */
	private function debited_then_moved( $fee, $currency, $new_currency, $new_fee = 0.0 ) {
		woo_wallet()->wallet->credit( $this->user_id, 100, 'seed', array( 'currency' => 'USD' ) );
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$item = new WC_Order_Item_Fee();
		$item->set_name( 'Via wallet' );
		$item->set_total( -1 * $fee );
		$order->add_item( $item );
		$order->set_total( 50 );
		$order->save();
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $order->get_id() ) );
		$this->assertNotEmpty( wc_get_order( $order->get_id() )->get_meta( '_partial_pay_through_wallet_compleate' ), 'debited' );

		$order = wc_get_order( $order->get_id() );
		$order->remove_order_items( 'fee' );
		$order->set_currency( $new_currency );
		if ( $new_fee > 0 ) {
			$item = new WC_Order_Item_Fee();
			$item->set_name( 'Via wallet' );
			$item->set_total( -1 * $new_fee );
			$order->add_item( $item );
		}
		$order->set_total( 50 );
		$order->save();
		return $order->get_id();
	}

	/**
	 * Order currency at the debit, currency after the resume, active currency, fee.
	 * KWD is stronger than base (overdraw direction), INR weaker (false refusal).
	 *
	 * @return array
	 */
	public function currency_moves() {
		return array(
			'USD to KWD, active INR' => array( 'USD', 'KWD', 'INR', 80.0 ),
			'USD to INR, active KWD' => array( 'USD', 'INR', 'KWD', 80.0 ),
			'KWD to INR, active USD' => array( 'KWD', 'INR', 'USD', 24.0 ),
			'INR to USD, active KWD' => array( 'INR', 'USD', 'KWD', 6640.0 ),
		);
	}

	/**
	 * Base debited for $fee in $currency (what the checkout hook took).
	 *
	 * @param float  $fee      fee.
	 * @param string $currency currency.
	 * @return float
	 */
	private function base_of( $fee, $currency ) {
		return round( $fee / self::$rates[ $currency ], 2 );
	}

	/**
	 * H1: cancel returns the whole debit, with a note in the paid currency, and does not
	 * claim a 0 refund. FX drift after the debit changes nothing.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_cancel_returns_the_debit( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency );
		$this->assertEqualsWithDelta( 100 - $this->base_of( $fee, $currency ), $this->raw(), 0.001 );

		self::$rates['KWD'] = 0.25;
		self::$rates['INR'] = 90.0;
		wc_get_order( $id )->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'The whole debit comes back.' );
		$order = wc_get_order( $id );
		$this->assertNotEmpty( $order->get_meta( '_woo_wallet_partial_payment_refunded' ) );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );
		$hit   = array_filter(
			$notes,
			function ( $n ) {
				return false !== strpos( $n, 'credited to customer upon cancellation' );
			}
		);
		$this->assertCount( 1, $hit, 'One cancellation note.' );
		$this->assertStringContainsString( html_entity_decode( get_woocommerce_currency_symbol( $currency ) ), wp_strip_all_tags( html_entity_decode( reset( $hit ) ) ), 'Note in the paid currency.' );

		wc_get_order( $id )->update_status( 'cancelled' );
		woo_wallet()->wallet->process_cancelled_order( $id );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'A second cancel returns nothing more.' );
	}

	/**
	 * H1, fee line still there but in the new currency and a different number: the
	 * debit comes back, not the new fee converted.
	 */
	public function test_cancel_with_rebuilt_fee_in_new_currency_returns_the_debit() {
		self::$active = 'KWD';
		$id           = $this->debited_then_moved( 80, 'USD', 'INR', 10 );
		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * H1 on the fee-row refund button.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_refund_button_returns_the_debit( $currency, $new_currency, $active, $fee ) {
		self::$active      = $active;
		$id                = $this->debited_then_moved( $fee, $currency, $new_currency );
		$_POST['order_id'] = $id;
		$_POST['security'] = wp_create_nonce( 'order-item' );
		try {
			$this->_handleAjax( 'woo_wallet_refund_partial_payment' );
		} catch ( WPAjaxDieContinueException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}
		$response = json_decode( (string) $this->_last_response, true );

		$this->assertTrue( $response['success'] );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * H1 on a proportional WC refund, then cancel: half, then the exact rest. Never more
	 * than the debit in total.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_proportional_refund_then_cancel_returns_the_debit_once( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency );
		$debited      = $this->base_of( $fee, $currency );

		$refund = wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => 25, // Half of the 50 order total.
			)
		);
		woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
		$this->assertEqualsWithDelta( 100 - $debited / 2, $this->raw(), 0.011, 'Half the debit.' );

		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'The rest, exactly.' );
	}

	/**
	 * Counter written in another currency (a 1.7.6 partial refund after the currency
	 * change, sized from the then fee line): cancel still returns the base left.
	 */
	public function test_cancel_with_counter_in_other_currency_returns_base_left() {
		self::$active = 'KWD';
		$id           = $this->debited_then_moved( 80, 'USD', 'INR' );
		$order        = wc_get_order( $id );
		// 1.7.6 refunded 20 USD of base and counted it as 6640 INR: larger than the 80 paid.
		$order->update_meta_data( '_woo_wallet_partial_refunded_total', 6640 );
		$order->update_meta_data( '_woo_wallet_partial_refunded_base_total', 20 );
		$order->save();
		woo_wallet()->wallet->credit( $this->user_id, 20, 'the 1.7.6 refund', array( 'currency' => 'USD' ) );

		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, '60 USD left of the 80 debit comes back (100 - 80 + 20 + 60).' );
	}

	/**
	 * Pre-1.7.6 debit (no order binding) whose marker and base meta were copied to a renewal
	 * with no "Via wallet" fee line: cancelling the copy must not credit (auditor C1).
	 */
	public function test_copied_unbound_marker_moves_no_money() {
		global $wpdb;
		$id = $this->debited_then_moved( 80, 'USD', 'USD', 80 );
		$tx = wc_get_order( $id )->get_meta( '_partial_pay_through_wallet_compleate' );
		$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $tx, 'meta_key' => '_partial_payment_order_id' ) ); // phpcs:ignore WordPress.DB
		wp_cache_flush();
		$parent = wc_get_order( $id );
		$copy   = new WC_Order();
		$copy->set_customer_id( $this->user_id );
		$copy->set_currency( 'INR' );
		$copy->set_total( 50 );
		foreach ( array( '_partial_pay_through_wallet_compleate', '_partial_payment_base_amount', '_partial_payment_base_currency' ) as $key ) {
			$copy->update_meta_data( $key, $parent->get_meta( $key ) );
		}
		$copy->save();
		$before = $this->raw();

		$copy->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( $before, $this->raw(), 0.001, 'Nothing for a debit this order never made.' );
	}

	/**
	 * Debit row soft-deleted (admin) and fee line gone: no credit, the debit is not there.
	 */
	public function test_deleted_debit_row_moves_no_money() {
		global $wpdb;
		$id = $this->debited_then_moved( 80, 'USD', 'INR' );
		$tx = wc_get_order( $id )->get_meta( '_partial_pay_through_wallet_compleate' );
		$wpdb->update( "{$wpdb->base_prefix}woo_wallet_transactions", array( 'deleted' => 1 ), array( 'transaction_id' => $tx ) ); // phpcs:ignore WordPress.DB
		$before = $this->raw();

		wc_get_order( $id )->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( $before, $this->raw(), 0.001 );
		$notes = implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
		$this->assertStringContainsString( 'could not be matched', $notes, 'Says why nothing came back.' );
	}

	/**
	 * 1.7.6 counter in the old order currency (larger than the paid amount), then a
	 * proportional refund: half the base left comes back, not 0 (auditor M1).
	 */
	public function test_proportional_refund_with_counter_in_other_currency() {
		self::$active = 'KWD';
		$id           = $this->debited_then_moved( 80, 'USD', 'INR' );
		$order        = wc_get_order( $id );
		$order->update_meta_data( '_woo_wallet_partial_refunded_total', 6640 ); // 20 USD of base, counted in INR.
		$order->update_meta_data( '_woo_wallet_partial_refunded_base_total', 20 );
		$order->save();
		$before = $this->raw();

		$refund = wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => 25, // Half of the order.
			)
		);
		woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
		$this->assertEqualsWithDelta( $before + 40, $this->raw(), 0.001, 'Half of the 80 debit.' );
		$this->assertEmpty( wc_get_order( $id )->get_meta( '_woo_wallet_partial_payment_refunded' ), 'Not fully refunded yet.' );

		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( $before + 60, $this->raw(), 0.001, 'Cancel returns the 20 left: 80 in total.' );
	}

	/**
	 * Two proportional refunds after a currency change, then the button: the debit, once.
	 */
	public function test_two_refunds_then_button_total_the_debit() {
		self::$active = 'INR';
		$id           = $this->debited_then_moved( 24, 'KWD', 'INR' );
		$debited      = $this->base_of( 24, 'KWD' );
		foreach ( array( 10, 15 ) as $amount ) {
			$refund = wc_create_refund(
				array(
					'order_id' => $id,
					'amount'   => $amount,
				)
			);
			woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
		}
		$this->assertEqualsWithDelta( 100 - $debited / 2, $this->raw(), 0.011 );
		$_POST['order_id'] = $id;
		$_POST['security'] = wp_create_nonce( 'order-item' );
		try {
			$this->_handleAjax( 'woo_wallet_refund_partial_payment' );
		} catch ( WPAjaxDieContinueException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * Same-currency bound debit, split WC refunds whose shares round down: the last refund
	 * returns the remainder and marks the order refunded (re-audit HIGH).
	 *
	 * @dataProvider split_refunds
	 *
	 * @param int   $decimals ledger decimals.
	 * @param array $amounts  WC refund amounts on a 30 order.
	 */
	public function test_split_refunds_return_the_whole_debit( $decimals, $amounts ) {
		add_filter(
			'woo_wallet_ledger_decimals',
			function () use ( $decimals ) {
				return $decimals;
			}
		);
		woo_wallet()->wallet->credit( $this->user_id, 100, 'seed', array( 'currency' => 'USD' ) );
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( 'USD' );
		$item = new WC_Order_Item_Fee();
		$item->set_name( 'Via wallet' );
		$item->set_total( -10 );
		$order->add_item( $item );
		$order->set_total( 30 );
		$order->save();
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $order->get_id() ) );
		$this->assertEqualsWithDelta( 90.0, $this->raw(), 0.001 );

		foreach ( $amounts as $amount ) {
			$refund = wc_create_refund(
				array(
					'order_id' => $order->get_id(),
					'amount'   => $amount,
				)
			);
			woo_wallet()->wallet->process_partial_payment_refund( $order->get_id(), $refund->get_id() );
		}

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'The whole 10 debit comes back.' );
		$this->assertNotEmpty( wc_get_order( $order->get_id() )->get_meta( '_woo_wallet_partial_payment_refunded' ) );
	}

	/**
	 * Ledger decimals and refund splits that round each share down.
	 *
	 * @return array
	 */
	public function split_refunds() {
		return array(
			'2 dp, thirds'      => array( 2, array( 10, 10, 10 ) ),
			'0 dp, thirds'      => array( 0, array( 10, 10, 10 ) ),
			'0 dp, 1 x 6 + 24'  => array( 0, array( 1, 1, 1, 1, 1, 1, 24 ) ),
		);
	}

	/**
	 * Cancel of an order carrying another order's (bound) marker: no credit, no "review" note.
	 */
	public function test_cancel_foreign_marker_writes_no_review_note() {
		$id     = $this->debited_then_moved( 80, 'USD', 'USD', 80 );
		$parent = wc_get_order( $id );
		$copy   = new WC_Order();
		$copy->set_customer_id( $this->user_id );
		$copy->set_currency( 'USD' );
		foreach ( array( '_partial_pay_through_wallet_compleate', '_partial_payment_base_amount', '_partial_payment_base_currency' ) as $key ) {
			$copy->update_meta_data( $key, $parent->get_meta( $key ) );
		}
		$copy->save();
		$before = $this->raw();

		$copy->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( $before, $this->raw(), 0.001 );
		$notes = implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $copy->get_id() ) ), 'content' ) );
		$this->assertStringNotContainsString( 'could not be matched', $notes );
	}

	/**
	 * Debit deleted by the admin (delete_transaction(), soft) with the fee line still on
	 * the order: cancel must not credit it a second time from the fee line (1.7.7 review).
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume (fee line rebuilt in it).
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_deleted_debit_row_with_fee_line_cancel_moves_no_money( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency, $this->fee_in( $fee, $currency, $new_currency ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $this->marker( $id ) ) );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'Deleting the debit gave it back.' );

		wc_get_order( $id )->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'Not credited again.' );
		$notes = implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
		$this->assertStringContainsString( 'could not be matched', $notes );
	}

	/**
	 * Same with the fee-row refund button.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume (fee line rebuilt in it).
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_deleted_debit_row_with_fee_line_button_moves_no_money( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency, $this->fee_in( $fee, $currency, $new_currency ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $this->marker( $id ) ) );

		$_POST['order_id'] = $id;
		$_POST['security'] = wp_create_nonce( 'order-item' );
		try {
			$this->_handleAjax( 'woo_wallet_refund_partial_payment' );
		} catch ( WPAjaxDieContinueException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * A filter lowering the wallet share of the refund that completes the order is honoured:
	 * the rest stays on the order, and cancel returns it (1.7.7 review: it was bypassed).
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_filter_lowering_the_completing_refund_is_honoured( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency );
		$debited      = $this->base_of( $fee, $currency );
		$halve        = function ( $amount ) {
			return $amount / 2;
		};
		add_filter( 'woo_wallet_partial_payment_refund_amount', $halve );

		$refund = wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => 50, // The whole order.
			)
		);
		woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
		remove_filter( 'woo_wallet_partial_payment_refund_amount', $halve );

		$this->assertEqualsWithDelta( 100 - $debited / 2, $this->raw(), 0.011, 'Half, as the filter said.' );
		$this->assertEmpty( wc_get_order( $id )->get_meta( '_woo_wallet_partial_payment_refunded' ), 'Not fully refunded.' );

		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'Cancel returns the rest, exactly.' );
	}

	/**
	 * Accepted 1.7.7 behaviour: a refund that returned nothing (refund-on-partial-refund off
	 * at the time) is made up by the refund that completes the order; never above the debit.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_completing_refund_returns_what_an_earlier_refund_did_not( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency );
		$debited      = $this->base_of( $fee, $currency );

		update_option( '_wallet_settings_general', array( 'partial_payment_refund_on_partial_refund' => 'off' ) );
		$refund = wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => 25,
			)
		);
		woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
		$this->assertEqualsWithDelta( 100 - $debited, $this->raw(), 0.001, 'Setting off: nothing.' );

		update_option( '_wallet_settings_general', array( 'partial_payment_refund_on_partial_refund' => 'on' ) );
		$refund = wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => 25, // Completes the order.
			)
		);
		woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'The whole debit, once.' );
		$this->assertNotEmpty( wc_get_order( $id )->get_meta( '_woo_wallet_partial_payment_refunded' ) );

		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'Cancel adds nothing.' );
	}

	/**
	 * Debit marker (transaction id) on an order.
	 *
	 * @param int $id order id.
	 * @return int
	 */
	private function marker( $id ) {
		return absint( wc_get_order( $id )->get_meta( '_partial_pay_through_wallet_compleate' ) );
	}

	/**
	 * $fee in $currency re-priced in $to (the fee line a resumed checkout rebuilds).
	 *
	 * @param float  $fee      fee.
	 * @param string $currency its currency.
	 * @param string $to       target currency.
	 * @return float
	 */
	private function fee_in( $fee, $currency, $to ) {
		return round( $fee / self::$rates[ $currency ] * self::$rates[ $to ], 2 );
	}

	/**
	 * Raw ledger SUM for any user, base currency.
	 *
	 * @param int $user_id user.
	 * @return float
	 */
	private function raw_of( $user_id ) {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Run the real purge inside this test's rollback: its START TRANSACTION would commit the
	 * per-test transaction and leak this test's rows into later tests (see test-purge-keep-balance).
	 * ponytail: its all-or-nothing COMMIT/ROLLBACK is not exercised here; test-purge-keep-balance covers it.
	 *
	 * @param string $mode    soft|hard.
	 * @param string $balance keep|wipe.
	 * @return mixed purge result.
	 */
	private function purge_keep( $mode, $balance = 'keep' ) {
		$no_tx = function ( $q ) {
			return in_array( strtoupper( trim( $q ) ), array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ? 'SELECT 1' : $q;
		};
		add_filter( 'query', $no_tx );
		try {
			return woo_wallet_purge_user_transactions( $this->user_id, $mode, $balance );
		} finally {
			remove_filter( 'query', $no_tx );
		}
	}

	/**
	 * Hard delete (REST force) of the debit, fee line rebuilt: cancel credits nothing more.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_hard_deleted_debit_cancel_moves_no_money( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency, $this->fee_in( $fee, $currency, $new_currency ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $this->marker( $id ), true ) );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );

		wc_get_order( $id )->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'Not credited again.' );
	}

	/**
	 * "Delete log" (purge, soft, keep balance): the carry-over row keeps the balance net of
	 * the debit, so the money is NOT back and cancel / the button must still return it.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency debit currency (fee line kept: a purged row cannot be read).
	 * @param string $unused   unused.
	 * @param string $active   active currency.
	 * @param float  $fee      wallet fee, $currency.
	 */
	public function test_purge_keep_then_cancel_returns_the_debit( $currency, $unused, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $currency, $fee );
		$after_debit  = $this->raw();
		$this->assertNotWPError( $this->purge_keep( 'soft' ) );
		$this->assertEqualsWithDelta( $after_debit, $this->raw(), 0.001, 'Purge keeps the balance.' );

		wc_get_order( $id )->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'The debit comes back.' );
	}

	/**
	 * Same, refund button.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency debit currency.
	 * @param string $unused   unused.
	 * @param string $active   active currency.
	 * @param float  $fee      wallet fee, $currency.
	 */
	public function test_purge_keep_then_button_returns_the_debit( $currency, $unused, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $currency, $fee );
		$this->assertNotWPError( $this->purge_keep( 'hard' ) );

		$_POST['order_id'] = $id;
		$_POST['security'] = wp_create_nonce( 'order-item' );
		try {
			$this->_handleAjax( 'woo_wallet_refund_partial_payment' );
		} catch ( WPAjaxDieContinueException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * Customer A's debit deleted (A has it back), order reassigned to B, cancelled: B gets
	 * nothing, A nothing more (auditor: customer-id check missed this).
	 */
	public function test_deleted_debit_then_reassigned_customer_moves_no_money() {
		self::$active = 'INR';
		$id           = $this->debited_then_moved( 80, 'USD', 'USD', 80 );
		woo_wallet()->wallet->delete_transaction( $this->marker( $id ) );
		$other = self::factory()->user->create( array( 'role' => 'customer' ) );
		$order = wc_get_order( $id );
		$order->set_customer_id( $other );
		$order->save();

		wc_get_order( $id )->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
		$this->assertEqualsWithDelta( 0.0, $this->raw_of( $other ), 0.001 );
	}

	/**
	 * A filter RAISING the share of a half refund is capped at the debit; cancel adds nothing.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_filter_raising_the_refund_is_capped_at_the_debit( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency );
		$triple       = function ( $amount ) {
			return $amount * 3;
		};
		add_filter( 'woo_wallet_partial_payment_refund_amount', $triple );
		$refund = wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => 25,
			)
		);
		woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
		remove_filter( 'woo_wallet_partial_payment_refund_amount', $triple );

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'Never above the debit.' );
		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'Cancel adds nothing.' );
	}

	/**
	 * A hard delete that waits for the user lock while "Delete log" soft-deletes the debit:
	 * the purge kept the balance net of the debit, so the money is NOT back and cancel must
	 * still return it. The row has to be read inside the lock.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency debit currency.
	 * @param string $unused   unused.
	 * @param string $active   active currency.
	 * @param float  $fee      wallet fee, $currency.
	 */
	public function test_hard_delete_racing_a_purge_does_not_mark_the_debit_returned( $currency, $unused, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $currency, $fee );
		$tx           = $this->marker( $id );
		// The timeout filter runs just before GET_LOCK: the purge "wins" the wait here.
		$race = function ( $timeout ) use ( &$race ) {
			remove_filter( 'woo_wallet_db_lock_timeout', $race );
			$this->assertNotWPError( $this->purge_keep( 'soft' ) );
			return $timeout;
		};
		add_filter( 'woo_wallet_db_lock_timeout', $race );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx, true ) );
		$this->assertEmpty( wc_get_order( $id )->get_meta( '_woo_wallet_partial_debit_deleted' ) );

		wc_get_order( $id )->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'The debit comes back.' );
	}

	/**
	 * A row hard-deleted by someone else during the lock wait is reported as not found.
	 */
	public function test_delete_of_a_row_gone_during_the_lock_wait_is_not_found() {
		$id   = $this->debited_then_moved( 80, 'USD', 'USD', 80 );
		$tx   = $this->marker( $id );
		$race = function ( $timeout ) use ( &$race ) {
			remove_filter( 'woo_wallet_db_lock_timeout', $race );
			$this->assertNotWPError( $this->purge_keep( 'hard' ) );
			return $timeout;
		};
		add_filter( 'woo_wallet_db_lock_timeout', $race );
		$result = woo_wallet()->wallet->delete_transaction( $tx );
		$this->assertWPError( $result );
		$this->assertSame( 'woo_wallet_transaction_not_found', $result->get_error_code() );
	}

	/**
	 * Third-party code failing while the order is stamped: the delete stands, the cached
	 * balance is right, the deleted hook still fires and the stamp is stored.
	 */
	public function test_failing_order_save_hook_does_not_break_the_delete() {
		$id    = $this->debited_then_moved( 80, 'USD', 'USD', 80 );
		$tx    = $this->marker( $id );
		$fired = did_action( 'woo_wallet_transaction_deleted' );
		$this->assertEqualsWithDelta( 20.0, (float) woo_wallet()->wallet->get_wallet_balance( $this->user_id, 'edit' ), 0.001 );
		// Exception before the save: WC_Order::save() swallows it and stores nothing. Error after it: not caught by WooCommerce.
		$before = function () {
			throw new Exception( 'third-party before-save hook' );
		};
		$after = function () {
			throw new Error( 'third-party after-save hook' );
		};
		add_action( 'woocommerce_before_order_object_save', $before );
		add_action( 'woocommerce_after_order_object_save', $after );
		try {
			$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx ) );
		} finally {
			remove_action( 'woocommerce_before_order_object_save', $before );
			remove_action( 'woocommerce_after_order_object_save', $after );
		}
		$this->assertSame( $tx, absint( wc_get_order( $id )->get_meta( '_woo_wallet_partial_debit_deleted' ) ), 'Stamp stored.' );

		$this->assertEqualsWithDelta( 100.0, (float) woo_wallet()->wallet->get_wallet_balance( $this->user_id, 'edit' ), 0.001 );
		$this->assertSame( $fired + 1, did_action( 'woo_wallet_transaction_deleted' ) );
		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'Not credited again.' );
	}

	/**
	 * Soft delete (money back), then hard delete of the same row: cancel credits nothing more.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_soft_then_hard_deleted_debit_cancel_moves_no_money( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency, $this->fee_in( $fee, $currency, $new_currency ) );
		$tx           = $this->marker( $id );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx, true ) );

		wc_get_order( $id )->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, 'Not credited again.' );
	}

	/**
	 * Purge that wipes the balance, then cancel: the wallet share of the cancelled order is
	 * still returned, as in 1.7.6 (only the share, not the wiped balance).
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency debit currency.
	 * @param string $unused   unused.
	 * @param string $active   active currency.
	 * @param float  $fee      wallet fee, $currency.
	 */
	public function test_purge_wipe_then_cancel_returns_only_the_share( $currency, $unused, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $currency, $fee );
		$this->assertNotWPError( $this->purge_keep( 'soft', 'wipe' ) );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );

		wc_get_order( $id )->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( $this->base_of( $fee, $currency ), $this->raw(), 0.001 );
	}

	/**
	 * KNOWN LIMIT, same as 1.7.6: "Delete log", then the currency changes and the fee line
	 * goes away. Nothing proves the debit any more, so cancel returns nothing, and it must
	 * say so on the order instead of failing silently.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_purge_then_currency_change_asks_for_manual_review( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency );
		$after_debit  = $this->raw();
		$this->assertNotWPError( $this->purge_keep( 'soft' ) );

		wc_get_order( $id )->update_status( 'cancelled' );

		$this->assertEqualsWithDelta( $after_debit, $this->raw(), 0.001 );
		$notes = implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
		$this->assertStringContainsString( 'Review it manually', $notes );
	}

	/**
	 * A cancel / refund holding the order's refund lock in another request: the delete is
	 * refused. Waiting for it would delete a debit that was just returned (money twice).
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_delete_is_refused_while_the_order_is_being_refunded( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency );
		$tx           = $this->marker( $id );
		$after_debit  = $this->raw();
		$other        = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_refund_partial_' . $id ) ) );
		try {
			foreach ( array( false, true ) as $hard ) {
				$result = woo_wallet()->wallet->delete_transaction( $tx, $hard );
				$this->assertWPError( $result );
				$this->assertSame( 'woo_wallet_lock_timeout', $result->get_error_code() );
			}
			$this->assertEqualsWithDelta( $after_debit, $this->raw(), 0.001, 'Row kept.' );
		} finally {
			$other->query( 'SELECT RELEASE_ALL_LOCKS()' ); // The server frees them some time after close().
			$other->close();
		}

		// Lock free again (and not leaked by the refusals): the delete works, cancel adds nothing.
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx ) );
		$this->assertSame( '1', $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT IS_FREE_LOCK(%s)', 'woo_wallet_refund_partial_' . $id ) ) );
		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * The debit deleted while a checkout retry with a higher wallet fee waits for the refund
	 * lock: the retry must not return the deleted debit again.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency debit currency.
	 * @param string $unused   unused.
	 * @param string $active   active currency.
	 * @param float  $fee      wallet fee, $currency.
	 */
	public function test_debit_deleted_during_a_checkout_retry_is_not_returned_again( $currency, $unused, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $currency, $fee * 1.1 );
		$tx           = $this->marker( $id );
		$calls        = 0;
		$race         = function ( $timeout, $for = 0 ) use ( &$race, &$calls, $id, $tx ) {
			// The retry asks three times with the order id: order lock, debit lock, refund lock.
			if ( (int) $for === $id && 3 === ++$calls ) {
				remove_filter( 'woo_wallet_db_lock_timeout', $race );
				$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx ) );
			}
			return $timeout;
		};
		add_filter( 'woo_wallet_db_lock_timeout', $race, 10, 2 );
		$stopped = false;
		try {
			woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
		} catch ( Exception $e ) {
			$stopped = true;
		}
		$this->assertTrue( $stopped, 'The gateway is not called for a share that is not taken.' );
		$this->assertFalse( has_filter( 'woo_wallet_db_lock_timeout', $race ), 'The race ran.' );

		$this->assertLessThanOrEqual( 100.001, $this->raw(), 'Never more than the customer had.' );
		$order = wc_get_order( $id );
		$order->set_payment_method( 'bacs' );
		$order->payment_complete();
		$this->assertSame( 'on-hold', wc_get_order( $id )->get_status(), 'Not accepted without its wallet share.' );
		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * Soft and hard delete of a debit whose money already went back are refused.
	 *
	 * @param int   $tx       debit.
	 * @param float $expected raw balance, unchanged.
	 */
	private function assert_delete_refused( $tx, $expected ) {
		foreach ( array( false, true ) as $hard ) {
			$result = woo_wallet()->wallet->delete_transaction( $tx, $hard );
			$this->assertWPError( $result );
			$this->assertSame( 'woo_wallet_debit_already_returned', $result->get_error_code() );
		}
		$this->assertEqualsWithDelta( $expected, $this->raw(), 0.001 );
	}

	/**
	 * Order cancelled (debit returned), then the debit row deleted: refused, not returned twice.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_delete_after_cancel_is_refused( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency );
		$tx           = $this->marker( $id );
		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assert_delete_refused( $tx, 100.0 );
	}

	/**
	 * Part of the debit refunded, then the row deleted: refused; the rest still comes back on cancel.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_delete_after_partial_refund_is_refused( $currency, $new_currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $new_currency );
		$tx           = $this->marker( $id );
		$before       = $this->raw();
		$this->assertNotWPError( wc_create_refund( array( 'order_id' => $id, 'amount' => 25 ) ) );
		$half = $this->raw();
		$this->assertGreaterThan( $before, $half );
		$this->assert_delete_refused( $tx, $half );
		wc_get_order( $id )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * A checkout retry replaced the debit with a higher one: the old row was returned, so its
	 * delete is refused; the new one can be deleted.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency debit currency.
	 * @param string $unused   unused.
	 * @param string $active   active currency.
	 * @param float  $fee      wallet fee, $currency.
	 */
	public function test_delete_of_a_replaced_debit_is_refused( $currency, $unused, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $currency, $fee * 1.1 );
		$old          = $this->marker( $id );
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
		$new = $this->marker( $id );
		$this->assertNotSame( $old, $new );
		$this->assert_delete_refused( $old, 100.0 - $this->base_of( $fee * 1.1, $currency ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $new ) );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * The order no longer exists: nothing to compare with, the admin may delete the row.
	 */
	public function test_delete_debit_of_a_deleted_order_is_allowed() {
		$id = $this->debited_then_moved( 80, 'USD', 'USD', 80 );
		$tx = $this->marker( $id );
		wc_get_order( $id )->delete( true );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx ) );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * Debit returned by a cancel, a partial refund, the refund button or a raised-fee retry, then
	 * the order deleted for good: the row still tells that its money went back.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_delete_of_a_returned_debit_is_refused_after_its_order_is_deleted( $currency, $new_currency, $active, $fee ) {
		foreach ( array( 'cancel', 'refund', 'button', 'retry' ) as $how ) {
			self::$active = $active;
			$id           = 'retry' === $how ? $this->debited_then_moved( $fee, $currency, $currency, $fee * 1.1 ) : $this->debited_then_moved( $fee, $currency, $new_currency );
			$tx           = $this->marker( $id );
			$before       = $this->raw();
			if ( 'cancel' === $how ) {
				wc_get_order( $id )->update_status( 'cancelled' );
			} elseif ( 'refund' === $how ) {
				$this->assertNotWPError( wc_create_refund( array( 'order_id' => $id, 'amount' => 25 ) ) );
			} elseif ( 'button' === $how ) {
				$order = wc_get_order( $id );
				$owed  = woo_wallet()->wallet->get_partial_payment_unrefunded( $order );
				$back  = woo_wallet()->wallet->prepare_partial_payment_reversal( $order, $owed['gross'], $owed['paid'], true );
				woo_wallet()->wallet->credit( $order->get_customer_id(), $back['amount'], 'button', array( 'currency' => $back['currency'] ) );
			} else {
				woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
			}
			$after = $this->raw();
			$this->assertNotEqualsWithDelta( $before, $after, 0.001, $how );
			wc_get_order( $id )->delete( true );
			$this->assert_delete_refused( $tx, $after );
			woo_wallet()->wallet->credit( get_wallet_transaction( $tx )->user_id, 100.0 - $after, 'reset', array( 'currency' => 'USD' ) );
		}
	}

	/**
	 * Returned before 1.7.7, so without a record on the debit: deleting the order writes it,
	 * from the order API and from the posts screen. A debit that never went back gets none.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency     currency at the debit.
	 * @param string $new_currency currency after the resume.
	 * @param string $active       active currency.
	 * @param float  $fee          wallet fee, $currency.
	 */
	public function test_deleting_an_order_records_a_return_from_before_177( $currency, $new_currency, $active, $fee ) {
		global $wpdb;
		self::$active = $active;
		foreach ( array( 'cancel', 'refund', 'post' ) as $how ) {
			$id = $this->debited_then_moved( $fee, $currency, $new_currency );
			$tx = $this->marker( $id );
			if ( 'refund' === $how ) {
				$this->assertNotWPError( wc_create_refund( array( 'order_id' => $id, 'amount' => 25 ) ) );
			} else {
				wc_get_order( $id )->update_status( 'cancelled' );
			}
			$after = $this->raw();
			$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $tx, 'meta_key' => '_partial_payment_returned' ) ); // phpcs:ignore WordPress.DB
			if ( 'post' === $how && 'shop_order' === get_post_type( $id ) ) {
				wp_delete_post( $id, true );
			} else {
				wc_get_order( $id )->delete( true );
			}
			$this->assertFalse( wc_get_order( $id ) );
			$this->assert_delete_refused( $tx, $after );
			woo_wallet()->wallet->credit( get_wallet_transaction( $tx )->user_id, 100.0 - $after, 'reset', array( 'currency' => 'USD' ) );
		}
		$id = $this->debited_then_moved( $fee, $currency, $new_currency );
		$tx = $this->marker( $id );
		wc_get_order( $id )->delete( true );
		$this->assertEmpty( get_wallet_transaction_meta( $tx, '_partial_payment_returned' ) );
	}

	/**
	 * When the wallet share is taken, and the currencies.
	 *
	 * @return array
	 */
	public function debit_modes() {
		return array(
			'checkout, USD, active INR' => array( 'order_created', 'USD', 'INR', 80.0 ),
			'checkout, KWD, active USD' => array( 'order_created', 'KWD', 'USD', 24.0 ),
			'checkout, INR, active KWD' => array( 'order_created', 'INR', 'KWD', 6640.0 ),
			'paid, USD, active INR'     => array( 'payment_complete', 'USD', 'INR', 80.0 ),
			'paid, INR, active KWD'     => array( 'payment_complete', 'INR', 'KWD', 6640.0 ),
		);
	}

	/**
	 * Debit deleted on an unpaid order, then the gateway part is paid: held, not accepted short.
	 *
	 * @dataProvider debit_modes
	 *
	 * @param string $mode     partial_payment_debit_on.
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $fee      wallet fee.
	 */
	public function test_unpaid_order_with_a_deleted_debit_is_held_when_paid( $mode, $currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $currency, $fee );
		update_option( '_wallet_settings_general', array( 'partial_payment_debit_on' => $mode ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $this->marker( $id ) ) );
		$order = wc_get_order( $id );
		$order->set_payment_method( 'bacs' );
		$order->payment_complete();
		$this->assertSame( 'on-hold', wc_get_order( $id )->get_status() );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * Debit deleted on an order already paid: the merchant's decision, like a refund of the
	 * share there. Completing it is not blocked.
	 *
	 * @dataProvider debit_modes
	 *
	 * @param string $mode     partial_payment_debit_on.
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $fee      wallet fee.
	 */
	public function test_paid_order_with_a_deleted_debit_is_not_held( $mode, $currency, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $currency, $fee );
		update_option( '_wallet_settings_general', array( 'partial_payment_debit_on' => $mode ) );
		$order = wc_get_order( $id );
		$order->set_payment_method( 'bacs' );
		$order->payment_complete();
		$this->assertContains( wc_get_order( $id )->get_status(), array( 'processing', 'completed' ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $this->marker( $id ) ) );
		wc_get_order( $id )->update_status( 'processing' );
		wc_get_order( $id )->update_status( 'completed' );
		$this->assertSame( 'completed', wc_get_order( $id )->get_status() );
	}

	/**
	 * "Delete log" (keep) finishing while a checkout retry with a higher fee waits for the
	 * refund lock: the money is still out, so the old debit is returned and the new fee taken.
	 *
	 * @dataProvider currency_moves
	 *
	 * @param string $currency debit currency.
	 * @param string $unused   unused.
	 * @param string $active   active currency.
	 * @param float  $fee      wallet fee, $currency.
	 */
	public function test_purge_during_a_checkout_retry_still_takes_the_new_fee( $currency, $unused, $active, $fee ) {
		self::$active = $active;
		$id           = $this->debited_then_moved( $fee, $currency, $currency, $fee * 1.1 );
		$calls        = 0;
		$race         = function ( $timeout, $for = 0 ) use ( &$race, &$calls, $id ) {
			if ( (int) $for === $id && 3 === ++$calls ) {
				remove_filter( 'woo_wallet_db_lock_timeout', $race );
				$this->assertNotWPError( $this->purge_keep( 'soft' ) );
			}
			return $timeout;
		};
		add_filter( 'woo_wallet_db_lock_timeout', $race, 10, 2 );
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
		$this->assertFalse( has_filter( 'woo_wallet_db_lock_timeout', $race ), 'The race ran.' );
		$this->assertEqualsWithDelta( 100.0 - $this->base_of( $fee * 1.1, $currency ), $this->raw(), 0.001 );
	}
}
