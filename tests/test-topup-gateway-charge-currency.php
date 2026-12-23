<?php
/**
 * Top-up gateway charge in a multi-currency store (N-B, 1.7.7).
 *
 * The fixed charge is a store-currency setting. Before 1.7.7 it was subtracted as is from
 * the order-currency amount: a 5 USD charge took 5 INR (0.06 USD) from an INR top-up and
 * 5 KWD (16.35 USD) from a KWD one.
 *
 * Base USD. Raw ledger SUM asserted, never the filtered balance.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Wallet::wallet_credit_purchase
 */
class Test_Topup_Gateway_Charge_Currency extends WP_UnitTestCase {

	/**
	 * Active storefront currency.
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
	 * USD base and a test FX provider.
	 */
	public function setUp(): void {
		parent::setUp();
		update_option( 'woocommerce_currency', 'USD' );
		self::$active = 'USD';
		self::$rates  = array(
			'USD' => 1.0,
			'KWD' => 0.3058,
			'INR' => 83.0,
		);
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-charge';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Topup_Gateway_Charge_Currency::$active;
				}
				public function get_rate( $from, $to ) {
					$r = Test_Topup_Gateway_Charge_Currency::$rates;
					return isset( $r[ $from ], $r[ $to ] ) ? $r[ $to ] / $r[ $from ] : null;
				}
			},
			1
		);
		$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
	}

	/**
	 * Unregister the provider, clear settings.
	 */
	public function tearDown(): void {
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-charge' );
		delete_option( '_wallet_settings_general' );
		parent::tearDown();
	}

	/**
	 * Gateway charge settings.
	 *
	 * @param string $type   fixed|percent.
	 * @param mixed  $amount charge, store currency or percent.
	 */
	private function charge( $type, $amount ) {
		update_option(
			'_wallet_settings_general',
			array(
				'is_enable_gateway_charge' => 'on',
				'gateway_charge_type'      => $type,
				'charge_amount_bacs'       => $amount,
			)
		);
	}

	/**
	 * Credit a top-up order.
	 *
	 * @param string $currency order currency.
	 * @param float  $amount   top-up, order currency.
	 * @return WC_Order the order, re-read.
	 */
	private function topup( $currency, $amount ) {
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$order->set_payment_method( 'bacs' );
		$item = new WC_Order_Item_Product();
		$item->set_product_id( get_wallet_rechargeable_product()->get_id() );
		$item->set_subtotal( $amount );
		$item->set_total( $amount );
		$order->add_item( $item );
		$order->set_total( $amount );
		$order->save();
		woo_wallet()->wallet->wallet_credit_purchase( $order->get_id() );
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Raw ledger SUM, base currency.
	 *
	 * @return float
	 */
	private function raw() {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Order currency, active currency. The order's currency decides, not the session's.
	 *
	 * @return array
	 */
	public function currencies() {
		return array(
			'base'                    => array( 'USD', 'USD' ),
			'base order, active INR'  => array( 'USD', 'INR' ),
			'weaker, active INR'      => array( 'INR', 'INR' ),
			'weaker, active KWD'      => array( 'INR', 'KWD' ),
			'stronger, active KWD'    => array( 'KWD', 'KWD' ),
			'stronger, active USD'    => array( 'KWD', 'USD' ),
		);
	}

	/**
	 * 100 USD worth topped up, 5 USD fixed charge: 95 USD credited in every currency.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 */
	public function test_fixed_charge_is_taken_in_store_currency( $currency, $active ) {
		self::$active = $active;
		$this->charge( 'fixed', '5' );
		$order = $this->topup( $currency, 100 * self::$rates[ $currency ] );

		$this->assertEqualsWithDelta( 95.0, $this->raw(), 0.001 );
		// Order meta: what was taken, order currency (the dashboard subtracts it from the order amount).
		$this->assertEqualsWithDelta( 5 * self::$rates[ $currency ], (float) $order->get_meta( '_wc_wallet_purchase_gateway_charge' ), 0.0001 );
	}

	/**
	 * A percent charge has no currency: unchanged.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency order currency.
	 * @param string $active   active currency.
	 */
	public function test_percent_charge_is_not_converted( $currency, $active ) {
		self::$active = $active;
		$this->charge( 'percent', '5' );
		$order = $this->topup( $currency, 100 * self::$rates[ $currency ] );

		$this->assertEqualsWithDelta( 95.0, $this->raw(), 0.001 );
		$this->assertEqualsWithDelta( 5.0, (float) $order->get_meta( '_wc_wallet_purchase_gateway_charge' ), 0.0001 );
	}

	/**
	 * A gateway whose charge field was left empty (saved as '') charges nothing and does
	 * not stop the credit.
	 *
	 * @dataProvider charge_types
	 *
	 * @param string $type fixed|percent.
	 */
	public function test_empty_charge_credits_in_full( $type ) {
		$this->charge( $type, '' );
		$this->topup( 'INR', 8300 );
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * Charge types.
	 *
	 * @return array
	 */
	public function charge_types() {
		return array( array( 'fixed' ), array( 'percent' ) );
	}

	/**
	 * No rate for the order currency: held for retry, never closed as "nothing to credit"
	 * by a charge that could not be converted. Credited once the rate is back.
	 */
	public function test_unpriceable_currency_is_held_not_closed() {
		$this->charge( 'fixed', '5' );
		unset( self::$rates['KWD'] );
		$order = $this->topup( 'KWD', 3.058 ); // 10 USD; an unconverted 5 would eat it all.
		$this->assertEmpty( $order->get_meta( '_wc_wallet_purchase_credited' ) );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );

		self::$rates['KWD'] = 0.3058;
		woo_wallet()->wallet->wallet_credit_purchase( $order->get_id() );
		$this->assertEqualsWithDelta( 5.0, $this->raw(), 0.001 );
	}

	/**
	 * Cancelling takes back exactly what was credited after the charge.
	 */
	public function test_cancel_takes_back_the_net_credit() {
		$this->charge( 'fixed', '5' );
		$order              = $this->topup( 'INR', 8300 );
		self::$rates['INR'] = 90.0;
		woo_wallet()->wallet->reverse_topup_on_status( $order->get_id() );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
	}
}
