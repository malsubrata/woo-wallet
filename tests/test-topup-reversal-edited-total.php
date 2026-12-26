<?php
/**
 * Top-up refunded after its order total was edited (1.7.7).
 *
 * The reversal was sized by the order's current total: 100 paid and credited, edited to 40,
 * 40 refunded to the card, and the wallet lost all 100.
 *
 * Base USD. Raw ledger SUM asserted, never the filtered balance.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Wallet::wallet_credit_purchase
 * @covers Woo_Wallet_Wallet::reverse_topup_on_refund
 * @covers Woo_Wallet_Wallet::reverse_topup_on_status
 */
class Test_Topup_Reversal_Edited_Total extends WP_UnitTestCase {

	/**
	 * Active storefront currency.
	 *
	 * @var string
	 */
	public static $active = 'USD';

	/**
	 * Customer id.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * USD base and a test FX provider.
	 */
	public function setUp(): void {
		parent::setUp();
		update_option( 'woocommerce_currency', 'USD' );
		self::$active = 'USD';
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-topup-edit';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Topup_Reversal_Edited_Total::$active;
				}
				public function get_rate( $from, $to ) {
					$r = array( 'USD' => 1.0, 'KWD' => 0.32, 'INR' => 80.0 );
					return isset( $r[ $from ], $r[ $to ] ) ? $r[ $to ] / $r[ $from ] : null;
				}
			},
			1
		);
		$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
	}

	/**
	 * Unregister the provider.
	 */
	public function tearDown(): void {
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-topup-edit' );
		delete_option( '_wallet_settings_general' );
		parent::tearDown();
	}

	/**
	 * Order currency, active currency, amount paid (100 USD each).
	 *
	 * @return array
	 */
	public function currencies() {
		return array(
			'base order, active INR'   => array( 'USD', 'INR', 100.0 ),
			'KWD stronger, active USD' => array( 'KWD', 'USD', 32.0 ),
			'INR weaker, active KWD'   => array( 'INR', 'KWD', 8000.0 ),
		);
	}

	/**
	 * Paid and credited top-up.
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $amount   amount.
	 * @return WC_Order
	 */
	private function topup( $currency, $active, $amount ) {
		self::$active = $active;
		$item         = new WC_Order_Item_Product();
		$item->set_product_id( get_wallet_rechargeable_product()->get_id() );
		$item->set_quantity( 1 );
		$item->set_subtotal( $amount );
		$item->set_total( $amount );
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$order->add_item( $item );
		$order->set_payment_method( 'bacs' );
		$order->set_total( $amount );
		$order->save();
		$order->update_status( 'processing' );
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Edit the order total.
	 *
	 * @param WC_Order $order order.
	 * @param float    $total total.
	 */
	private function set_total( $order, $total ) {
		$order = wc_get_order( $order->get_id() );
		$order->set_total( $total );
		$order->save();
	}

	/**
	 * Refund to the card.
	 *
	 * @param WC_Order $order  order.
	 * @param float    $amount amount.
	 */
	private function refund( $order, $amount ) {
		$this->assertNotWPError( wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $amount ) ) );
	}

	/**
	 * Raw ledger balance.
	 *
	 * @return float
	 */
	private function raw() {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(IF(type='credit',amount,-amount)),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Lowered to 40%: refunds take back 40% together, in one go, in parts or by status.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 * @param float  $paid     amount paid.
	 */
	public function test_total_lowered( $currency, $active, $paid ) {
		$order = $this->topup( $currency, $active, $paid );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
		$this->set_total( $order, $paid * 0.4 );
		$this->refund( $order, $paid * 0.4 );
		$this->assertSame( 'refunded', wc_get_order( $order->get_id() )->get_status() );
		$this->assertEqualsWithDelta( 60.0, $this->raw(), 0.001, 'One refund.' );

		$order = $this->topup( $currency, $active, $paid );
		$this->set_total( $order, $paid * 0.4 );
		$this->refund( $order, $paid * 0.1 );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->refund( $order, $paid * 0.3 );
		$this->assertEqualsWithDelta( 120.0, $this->raw(), 0.001, 'Two refunds.' );

		$order = $this->topup( $currency, $active, $paid );
		$this->set_total( $order, $paid * 0.4 );
		wc_get_order( $order->get_id() )->update_status( 'refunded' );
		$this->assertEqualsWithDelta( 180.0, $this->raw(), 0.001, 'Refunded status.' );
	}

	/**
	 * Part refunded first, total lowered to less than that: nothing more, nothing given back.
	 */
	public function test_total_lowered_below_what_was_refunded() {
		$order = $this->topup( 'USD', 'USD', 100.0 );
		$this->refund( $order, 60 );
		$this->assertEqualsWithDelta( 40.0, $this->raw(), 0.001 );
		$this->set_total( $order, 50 );
		wc_get_order( $order->get_id() )->update_status( 'refunded' );
		$this->assertEqualsWithDelta( 40.0, $this->raw(), 0.001 );
	}

	/**
	 * A cancelled top-up is taken back whole, whatever its total is now.
	 */
	public function test_cancel_after_the_total_was_lowered_takes_all() {
		$order = $this->topup( 'USD', 'USD', 100.0 );
		$this->set_total( $order, 40 );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
	}

	/**
	 * Raised, unedited, moved to another currency, or credited before 1.7.7: as before.
	 */
	public function test_other_orders_are_reversed_as_before() {
		$order = $this->topup( 'USD', 'USD', 100.0 );
		$this->set_total( $order, 200 );
		$this->refund( $order, 100 );
		$this->assertEqualsWithDelta( 50.0, $this->raw(), 0.001, 'Raised, half refunded.' );
		$this->refund( $order, 100 );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );

		$order = $this->topup( 'USD', 'USD', 100.0 );
		$this->refund( $order, 33.33 );
		$this->assertEqualsWithDelta( 66.67, $this->raw(), 0.001 );
		$this->refund( $order, 66.67 );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001, 'Unedited.' );

		$order = $this->topup( 'INR', 'USD', 8000.0 );
		$order->set_currency( 'USD' );
		$order->set_total( 100 );
		$order->save();
		$this->refund( $order, 100 );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001, 'Other currency.' );

		$order = $this->topup( 'USD', 'USD', 100.0 );
		$order->delete_meta_data( '_wc_wallet_topup_paid_total' );
		$order->save();
		$this->set_total( $order, 40 );
		$this->refund( $order, 40 );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001, 'Before 1.7.7.' );
	}

	/**
	 * With a gateway charge: the share of what was credited, not of what was paid.
	 */
	public function test_total_lowered_with_a_gateway_charge() {
		update_option( '_wallet_settings_general', array( 'is_enable_gateway_charge' => 'on', 'gateway_charge_type' => 'percent', 'charge_amount_bacs' => 10 ) );
		$order = $this->topup( 'INR', 'USD', 8000.0 );
		$this->assertEqualsWithDelta( 90.0, $this->raw(), 0.001 );
		$this->set_total( $order, 3200 );
		$this->refund( $order, 3200 );
		$this->assertEqualsWithDelta( 54.0, $this->raw(), 0.001 );
	}
}
