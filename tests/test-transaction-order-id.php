<?php
/**
 * `{order_id}` in transaction description templates.
 *
 * The renderer takes the token from `$args['order_id']`; a writer that has an
 * order but omits the arg renders an empty string.
 *
 * @package WooWallet\Tests
 */

class Test_Transaction_Order_Id extends WP_UnitTestCase {

	private $user_id;

	public function set_up() {
		parent::set_up();
		delete_option( '_wallet_settings_general' );
		update_option(
			'_wallet_settings_transaction_descriptions',
			array_fill_keys( array_keys( woo_wallet_get_transaction_types() ), 'Order {order_id}' )
		);
		$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		woo_wallet()->wallet->credit( $this->user_id, 100, 'seed', array( 'currency' => get_woocommerce_currency() ) );
	}

	private function order( $payment_method ) {
		$order = wc_create_order( array( 'customer_id' => $this->user_id ) );
		$order->set_currency( get_woocommerce_currency() );
		$order->set_payment_method( $payment_method );
		$order->set_total( 10 );
		$order->save();
		return $order;
	}

	private function assert_names_order( $transaction_id, $order ) {
		global $wpdb;
		$this->assertNotEmpty( $transaction_id );
		$details = $wpdb->get_var( $wpdb->prepare( "SELECT details FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE transaction_id = %d", $transaction_id ) );
		$this->assertSame( 'Order ' . $order->get_order_number(), $details );
	}

	private function pay_with_wallet() {
		$order = $this->order( 'wallet' );
		( new Woo_Gateway_Wallet_Payment() )->woocommerce_pre_payment_complete( $order->get_id() );
		return wc_get_order( $order->get_id() );
	}

	public function test_full_wallet_payment() {
		$order = $this->pay_with_wallet();
		$this->assert_names_order( $order->get_transaction_id(), $order );
	}

	public function test_refund_of_wallet_paid_order() {
		$order = $this->pay_with_wallet();
		$this->assert_names_order( woo_wallet()->wallet->refund_order_to_wallet( $order, 5, 'refund' ), $order );
	}

	public function test_refund_of_order_paid_otherwise() {
		$order = $this->order( 'bacs' );
		$this->assert_names_order( woo_wallet()->wallet->refund_order_to_wallet( $order, 5, 'refund' ), $order );
	}

	public function test_cashback_adjustment() {
		$order = $this->order( 'bacs' );
		$this->assert_names_order( woo_wallet()->wallet->adjust_cashback( $order, 5 ), $order );
		$this->assert_names_order( woo_wallet()->wallet->adjust_cashback( $order, -2 ), $order );
	}
}
