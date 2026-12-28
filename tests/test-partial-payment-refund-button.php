<?php
/**
 * The "Refund" button on the "Via wallet" fee row.
 *
 * Covers the two defects fixed in 1.7.1: the AJAX handler must reject a
 * request without the `order-item` nonce (CSRF), and it must reverse the
 * stored base-currency amount like the cancel/proportional paths instead of
 * re-converting the order-currency amount at today's rate.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Ajax::woo_wallet_refund_partial_payment
 */
class Test_Partial_Payment_Refund_Button extends WP_Ajax_UnitTestCase {

	/**
	 * Customer id.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Shop manager acting on the order screen; load the AJAX handlers.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );

		if ( ! class_exists( 'Woo_Wallet_Ajax' ) ) {
			require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-ajax.php';
		}
		new Woo_Wallet_Ajax();
	}

	/**
	 * Wallet balance as float.
	 *
	 * @return float
	 */
	private function balance() {
		return (float) woo_wallet()->wallet->get_wallet_balance( $this->user_id, 'edit' );
	}

	/**
	 * An order whose $100 wallet share has been debited.
	 *
	 * @return WC_Order
	 */
	private function make_debited_order() {
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed' );
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( get_woocommerce_currency() );
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Via wallet' );
		$fee->set_total( -100 );
		$order->add_item( $fee );
		$order->set_total( 20 );
		$order->save();
		woo_wallet()->wallet->woocommerce_order_processed( $order );
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Run the AJAX action and return the decoded JSON response (null on wp_die).
	 *
	 * @return array|null
	 */
	private function dispatch() {
		try {
			$this->_handleAjax( 'woo_wallet_refund_partial_payment' );
		} catch ( WPAjaxDieContinueException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// wp_send_json() always dies; the response is already captured.
		} catch ( WPAjaxDieStopException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// check_ajax_referer() failure: wp_die( -1 ).
		}
		return json_decode( (string) $this->_last_response, true );
	}

	/**
	 * Click the button on an order.
	 *
	 * @param int $id Order id.
	 * @return array|null
	 */
	private function click( $id ) {
		$_POST['order_id'] = $id;
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$this->_last_response = '';
		wp_cache_flush();
		return $this->dispatch();
	}

	/**
	 * Checkout still holds the debit lock: nothing is returned; free again, it is, once.
	 */
	public function test_waits_for_the_debit() {
		$id    = $this->make_debited_order()->get_id();
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_debit_partial_' . $id ) ) );
		add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$this->assertFalse( $this->click( $id )['success'] );
		remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$other->close();
		$this->assertEquals( 100.0, $this->balance() );
		$this->assertTrue( $this->click( $id )['success'] );
		$this->click( $id );
		$this->assertEquals( 200.0, $this->balance() );
	}

	/**
	 * The claim cannot be stored: nothing is returned until it can.
	 */
	public function test_no_refund_without_its_claim() {
		$id     = $this->make_debited_order()->get_id();
		$refuse = function ( $q ) {
			return preg_match( '/^\s*(INSERT|UPDATE)/i', $q ) && false !== strpos( $q, '_woo_wallet_partial_payment_refunded' ) ? '' : $q;
		};
		add_filter( 'query', $refuse );
		$this->assertFalse( $this->click( $id )['success'] );
		remove_filter( 'query', $refuse );
		$this->assertEquals( 100.0, $this->balance() );
		$this->assertTrue( $this->click( $id )['success'] );
		$this->assertEquals( 200.0, $this->balance() );
	}

	/**
	 * A throwing note hook: returned once, success reported, refund id stored.
	 */
	public function test_throwing_note() {
		$id   = $this->make_debited_order()->get_id();
		$boom = function () {
			throw new Error( 'note failed' );
		};
		add_filter( 'woocommerce_new_order_note_data', $boom );
		$this->assertTrue( $this->click( $id )['success'] );
		$this->click( $id );
		remove_filter( 'woocommerce_new_order_note_data', $boom );
		$this->assertEquals( 200.0, $this->balance() );
		$this->assertNotEmpty( wc_get_order( $id )->get_meta( '_partial_payment_refund_id' ) );
	}

	/**
	 * Clear request superglobals between tests.
	 */
	public function tearDown(): void {
		unset( $_POST['order_id'], $_POST['security'], $_REQUEST['security'] );
		parent::tearDown();
	}

	/**
	 * Without the order-item nonce nothing is credited (CSRF).
	 */
	public function test_rejects_request_without_nonce() {
		$order            = $this->make_debited_order();
		$_POST['order_id'] = $order->get_id();

		$this->dispatch();

		$this->assertEquals( 100.0, $this->balance() );
		$this->assertEmpty( wc_get_order( $order->get_id() )->get_meta( '_woo_wallet_partial_payment_refunded' ) );
	}

	/**
	 * A forged nonce is rejected too.
	 */
	public function test_rejects_request_with_bad_nonce() {
		$order             = $this->make_debited_order();
		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = 'not-a-nonce';

		$this->dispatch();

		$this->assertEquals( 100.0, $this->balance() );
	}

	/**
	 * A marketplace-vendor-like role (edit_shop_orders, no manage_woocommerce) is rejected
	 * by both wallet refund handlers even with a valid nonce.
	 */
	public function test_rejects_role_without_manage_woocommerce() {
		$order = $this->make_debited_order();
		add_role( 'woo_wallet_test_vendor', 'Vendor', array( 'read' => true, 'edit_shop_orders' => true ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'woo_wallet_test_vendor' ) ) );

		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$this->dispatch();

		$_POST['refund_amount']   = '10';
		$_POST['refunded_amount'] = '0';
		try {
			$this->_handleAjax( 'woo_wallet_order_refund' );
		} catch ( WPAjaxDieStopException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// wp_die( -1 ) from the capability check.
		} catch ( WPAjaxDieContinueException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Would only be reached if the handler ran.
		}
		unset( $_POST['refund_amount'], $_POST['refunded_amount'] );
		remove_role( 'woo_wallet_test_vendor' );

		$this->assertEquals( 100.0, $this->balance() );
		$this->assertEquals( 0.0, (float) wc_get_order( $order->get_id() )->get_total_refunded() );
		$this->assertEmpty( wc_get_order( $order->get_id() )->get_meta( '_woo_wallet_partial_payment_refunded' ) );
	}

	/**
	 * With a valid nonce the wallet share is returned once.
	 */
	public function test_valid_nonce_refunds_wallet_share() {
		$order             = $this->make_debited_order();
		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );

		$response = $this->dispatch();

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 200.0, $this->balance() );
		$this->assertNotEmpty( wc_get_order( $order->get_id() )->get_meta( '_woo_wallet_partial_payment_refunded' ) );
	}

	/**
	 * Wallet share refunded with the button while the order is still unpaid (pending), then
	 * the other gateway completes it: it would be processing without its wallet share. Held
	 * for review instead, and nothing is debited again (1.7.6).
	 */
	public function test_refund_on_unpaid_order_then_payment_complete_is_held() {
		$order             = $this->make_debited_order();
		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$this->dispatch();
		$this->assertEquals( 200.0, $this->balance() );

		wc_get_order( $order->get_id() )->payment_complete( 'txn_m1' );

		$this->assertSame( 'on-hold', WOO_Wallet_Helper::get_order_for_update( $order->get_id() )->get_status() );
		$this->assertEquals( 200.0, $this->balance() );
	}

	/**
	 * Control: the merchant refunds the wallet share of an order that is already paid
	 * (processing). An automatic move to completed afterwards is not held.
	 */
	public function test_refund_on_paid_order_then_auto_complete_is_not_held() {
		$order = $this->make_debited_order();
		$order->update_status( 'processing' );
		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );
		$this->dispatch();
		$this->assertEquals( 200.0, $this->balance() );

		wc_get_order( $order->get_id() )->update_status( 'completed' );

		$this->assertSame( 'completed', WOO_Wallet_Helper::get_order_for_update( $order->get_id() )->get_status() );
	}

	/**
	 * The button reverses the stored base amount, not a fresh FX conversion.
	 */
	public function test_uses_stored_base_amount() {
		$order = $this->make_debited_order();
		// Simulate a cross-currency debit whose base value was 80, not 100.
		$order->update_meta_data( '_partial_payment_base_amount', 80 );
		$order->update_meta_data( '_partial_payment_base_currency', get_woocommerce_currency() );
		$order->save();
		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );

		$this->dispatch();

		$this->assertEquals( 180.0, $this->balance() ); // 100 left + 80 base.
	}

	/**
	 * After a proportional refund the button returns only the base remainder.
	 */
	public function test_remainder_after_partial_refund_uses_base_amount() {
		$order = $this->make_debited_order();
		$order->update_meta_data( '_partial_payment_base_amount', 80 );
		$order->update_meta_data( '_partial_payment_base_currency', get_woocommerce_currency() );
		$order->update_meta_data( '_woo_wallet_partial_refunded_total', 25 ); // 25 of 100 already returned.
		$order->save();
		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );

		$this->dispatch();

		$this->assertEquals( 160.0, $this->balance() ); // 100 + 80 * 75/100.
	}

	/**
	 * Button after the wallet fee line was zeroed: returns the real debit, not 0 (1.7.6).
	 */
	public function test_returns_debited_amount_when_fee_line_zeroed() {
		$order = $this->make_debited_order(); // balance 100.
		foreach ( $order->get_items( 'fee' ) as $item ) {
			$item->set_total( 0 );
			$item->save();
		}
		$_POST['order_id'] = $order->get_id();
		$_POST['security'] = wp_create_nonce( 'order-item' );

		$response = $this->dispatch();

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 200.0, $this->balance() );
	}

	/**
	 * F8: a paid order in a custom status the store never registered as paid ("shipped").
	 * Refunding its wallet share is the merchant's decision: not held when it completes.
	 */
	public function test_refund_in_custom_paid_status_is_not_held() {
		$statuses = function ( $list ) {
			return $list + array( 'wc-shipped' => 'Shipped' );
		};
		add_filter( 'wc_order_statuses', $statuses );
		// Else admin_init takes a shop with only a custom-status order for a new one and switches order storage.
		update_option( 'woocommerce_newly_installed', 'no' );
		try {
			$order = $this->make_debited_order();
			// Physical goods: WooCommerce stamps the payment date at "processing" (this order has no products).
			$processing = function () {
				return 'processing';
			};
			add_filter( 'woocommerce_payment_complete_order_status', $processing );
			$order->update_status( 'processing' );
			remove_filter( 'woocommerce_payment_complete_order_status', $processing );
			$this->assertNotNull( $order->get_date_paid() );
			$order->update_status( 'shipped' );
			$this->assertSame( 'shipped', wc_get_order( $order->get_id() )->get_status() );
			$_POST['order_id'] = $order->get_id();
			$_POST['security'] = wp_create_nonce( 'order-item' );
			$this->dispatch();
			$this->assertEquals( 200.0, $this->balance() );

			wc_get_order( $order->get_id() )->update_status( 'completed' );

			$this->assertSame( 'completed', WOO_Wallet_Helper::get_order_for_update( $order->get_id() )->get_status() );
		} finally {
			remove_filter( 'wc_order_statuses', $statuses );
		}
	}

	/**
	 * N6: an unpaid order in a custom status ("awaiting payment"). Its wallet share is
	 * refunded, then the gateway collects only the rest: held, not completed short.
	 */
	public function test_refund_in_custom_unpaid_status_is_held() {
		$statuses = function ( $list ) {
			return $list + array( 'wc-awaiting' => 'Awaiting payment' );
		};
		add_filter( 'wc_order_statuses', $statuses );
		update_option( 'woocommerce_newly_installed', 'no' ); // See the test above.
		try {
			$order = $this->make_debited_order();
			$order->update_status( 'awaiting' );
			$this->assertSame( 'awaiting', wc_get_order( $order->get_id() )->get_status() );
			$_POST['order_id'] = $order->get_id();
			$_POST['security'] = wp_create_nonce( 'order-item' );
			$this->dispatch();
			$this->assertEquals( 200.0, $this->balance() );

			wc_get_order( $order->get_id() )->update_status( 'processing' );

			$this->assertSame( 'on-hold', WOO_Wallet_Helper::get_order_for_update( $order->get_id() )->get_status() );
		} finally {
			remove_filter( 'wc_order_statuses', $statuses );
		}
	}
}
