<?php
/**
 * Coupon cashback on a store that shows cart prices with tax (N3, 1.7.7).
 *
 * The checkout charged the coupon back with tax (12.10), the wallet was credited without (10).
 *
 * Base USD. Raw ledger SUM asserted, never the filtered balance.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Frontend::checkout_order_processed
 * @covers Woo_Wallet_Wallet::get_order_coupon_cashback_amount
 */
class Test_Coupon_Cashback_Tax extends WP_UnitTestCase {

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
	public static $rates = array( 'USD' => 1.0, 'KWD' => 0.25, 'INR' => 83.0 );

	/**
	 * USD base, 21% tax, a test FX provider.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'base' );
		update_option( 'woocommerce_tax_display_cart', 'incl' );
		WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => '', 'tax_rate_state' => '', 'tax_rate' => '21', 'tax_rate_name' => 'VAT', 'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 0, 'tax_rate_order' => 1, 'tax_rate_class' => '' ) );
		self::$active = 'USD';
		$this->legacy( 'no' );
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-coupon-tax';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Coupon_Cashback_Tax::$active;
				}
				public function get_rate( $from, $to ) {
					$r = Test_Coupon_Cashback_Tax::$rates;
					return isset( $r[ $from ], $r[ $to ] ) ? $r[ $to ] / $r[ $from ] : null;
				}
			},
			1
		);
		if ( is_null( WC()->cart ) ) {
			WC()->initialize_cart();
		}
	}

	/**
	 * Empty cart, no provider.
	 */
	public function tear_down() {
		WC()->cart->empty_cart();
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-coupon-tax' );
		delete_option( '_wallet_settings_credit' );
		parent::tear_down();
	}

	/**
	 * Cashback settings: no general cashback.
	 *
	 * @param string $legacy yes|no: order totals changed instead of a fee line.
	 */
	private function legacy( $legacy ) {
		update_option( '_wallet_settings_credit', array( 'is_enable_cashback_reward_program' => 'on', 'cashback_rule' => 'product', 'cashback_type' => 'percent', 'cashback_amount' => 0, 'process_cashback_status' => array( 'completed' ), 'woo_wallet_legacy_coupon_cashback_total_mutation' => $legacy ) );
	}

	/**
	 * Cashback coupon.
	 *
	 * @param string $type   discount type.
	 * @param float  $amount amount.
	 * @return string Code.
	 */
	private function coupon( $type, $amount ) {
		$coupon = new WC_Coupon();
		$coupon->set_code( 'cb' . wp_rand() );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( $amount );
		$coupon->save();
		update_post_meta( $coupon->get_id(), '_is_coupon_cashback', 'yes' );
		return $coupon->get_code();
	}

	/**
	 * Order placed from a cart, up to our checkout hook.
	 *
	 * @param string   $hook  checkout hook.
	 * @param float    $price product price, active currency.
	 * @param string[] $codes coupons.
	 * @return WC_Order
	 */
	private function checkout( $hook, $price, $codes ) {
		$product = new WC_Product_Simple();
		$product->set_regular_price( (string) $price );
		$product->set_virtual( true );
		$product->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		foreach ( $codes as $code ) {
			WC()->cart->apply_coupon( $code );
		}
		WC()->cart->calculate_totals();
		$order_id = WC()->checkout()->create_order( array( 'payment_method' => 'bacs' ) );
		$this->assertIsInt( $order_id );
		$order = wc_get_order( $order_id );
		$order->set_currency( self::$active );
		if ( 'woocommerce_checkout_order_processed' !== $hook ) {
			$order->calculate_totals(); // The Store API builds the total from the lines, not from the cart.
		}
		$order->save();
		do_action( $hook, 'woocommerce_checkout_order_processed' === $hook ? $order_id : wc_get_order( $order_id ) );
		return wc_get_order( $order_id );
	}

	/**
	 * Our fee line.
	 *
	 * @param WC_Order $order order.
	 * @return float
	 */
	private function fee( $order ) {
		$total = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$total += $fee->get_meta( '_wc_wallet_cashback_fee' ) ? (float) $fee->get_total() : 0.0;
		}
		return $total;
	}

	/**
	 * Raw ledger balance of the customer.
	 *
	 * @param WC_Order $order order.
	 * @return float
	 */
	private function raw( $order ) {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(IF(type='credit',amount,-amount)),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $order->get_customer_id() ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Complete the order, then recalculate twice: the ledger holds $expected each time.
	 *
	 * @param WC_Order $order    order.
	 * @param float    $expected base amount.
	 * @param string   $label    label.
	 */
	private function assert_credited( $order, $expected, $label ) {
		require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
		$order->update_status( 'completed' );
		$this->assertEqualsWithDelta( $expected, $this->raw( $order ), 0.001, "$label credited" );
		for ( $i = 1; $i <= 2; $i++ ) {
			Woo_Wallet_Admin::instance()->recalculate_order_cashback( wc_get_order( $order->get_id() ) );
			$this->assertEqualsWithDelta( $expected, $this->raw( $order ), 0.001, "$label recalculated" );
		}
	}

	/**
	 * Both checkouts.
	 *
	 * @return array
	 */
	public function hooks() {
		return array(
			'classic' => array( 'woocommerce_checkout_order_processed' ),
			'block'   => array( 'woocommerce_store_api_checkout_order_processed' ),
		);
	}

	/**
	 * Credited what was charged: 12.10 with tax shown, 10 without, also when the total is
	 * changed instead of a fee added, and whatever the shop displays by then.
	 *
	 * @dataProvider hooks
	 *
	 * @param string $hook checkout hook.
	 */
	public function test_credit_equals_what_was_charged( $hook ) {
		foreach ( self::$rates as $currency => $rate ) {
			foreach ( array( 'incl' => 12.1, 'excl' => 10.0 ) as $display => $charged ) {
				foreach ( array( 'no', 'yes' ) as $legacy ) {
					self::$active = $currency;
					update_option( 'woocommerce_tax_display_cart', $display );
					$this->legacy( $legacy );
					$label = "$currency $display legacy=$legacy";
					$order = $this->checkout( $hook, 100, array( $this->coupon( 'fixed_cart', 10 ) ) );
					$this->assertEqualsWithDelta( 108.9 + $charged, (float) $order->get_total(), 0.001, "$label total" );
					self::$active = 'KWD' === $currency ? 'INR' : 'KWD';
					update_option( 'woocommerce_tax_display_cart', 'incl' === $display ? 'excl' : 'incl' );
					$this->assert_credited( $order, round( $charged / $rate, 2 ), $label );
				}
			}
		}
	}

	/**
	 * Uneven prices, two coupons: the credit is the fee, to the cent.
	 */
	public function test_credit_equals_the_fee_to_the_cent() {
		$codes = array( $this->coupon( 'percent', 15 ), $this->coupon( 'percent', 7 ) );
		foreach ( array( 'yes', 'no' ) as $inclusive ) {
			update_option( 'woocommerce_prices_include_tax', $inclusive );
			foreach ( array( 9.97, 13.37, 19.99, 47.11 ) as $price ) {
				$order = $this->checkout( 'woocommerce_checkout_order_processed', $price, $codes );
				$this->assertGreaterThan( 0, $this->fee( $order ) );
				$this->assert_credited( $order, $this->fee( $order ), "$price $inclusive" );
			}
		}
	}

	/**
	 * Placed before 1.7.7: the old amount, also when recalculated.
	 */
	public function test_order_from_before_the_update_keeps_its_amount() {
		$order = $this->checkout( 'woocommerce_checkout_order_processed', 100, array( $this->coupon( 'fixed_cart', 10 ) ) );
		$order->delete_meta_data( '_coupon_cashback_with_tax' );
		$order->save();
		$this->assert_credited( wc_get_order( $order->get_id() ), 10.0, 'old order' );
	}

	/**
	 * Coupon halved by an order edit before the credit: half, with tax.
	 */
	public function test_edited_coupon_is_credited_with_its_tax() {
		$order = $this->checkout( 'woocommerce_checkout_order_processed', 100, array( $this->coupon( 'fixed_cart', 10 ) ) );
		foreach ( $order->get_coupons() as $coupon ) {
			$coupon->set_discount( 5 );
			$coupon->set_discount_tax( 1.05 );
			$coupon->save();
		}
		$this->assert_credited( wc_get_order( $order->get_id() ), 6.05, 'edited' );
	}

	/**
	 * Checkout tried again on the same order after the shop stopped showing tax, or without
	 * the coupon: nothing of the first try is left.
	 */
	public function test_retry_replaces_the_first_try() {
		$order = $this->checkout( 'woocommerce_store_api_checkout_order_processed', 100, array( $this->coupon( 'fixed_cart', 10 ) ) );
		$this->assertEqualsWithDelta( 121.0, (float) $order->get_total(), 0.001 );
		update_option( 'woocommerce_tax_display_cart', 'excl' );
		do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $order->get_id() ) );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 118.9, (float) $order->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 10.0, woo_wallet()->wallet->get_order_coupon_cashback_amount( $order ), 0.001 );

		update_option( 'woocommerce_tax_display_cart', 'incl' );
		do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $order->get_id() ) );
		WC()->cart->remove_coupons();
		WC()->cart->calculate_totals();
		do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $order->get_id() ) );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_coupon_cashback_with_tax' ) );
		$this->assertSame( '', $order->get_meta( '_coupon_cashback_amount' ) );
	}

	/**
	 * Order placed by a guest.
	 *
	 * @param string $hook checkout hook.
	 * @param string $code coupon.
	 * @return WC_Order
	 */
	private function guest_checkout( $hook, $code ) {
		$out = function () {
			wp_set_current_user( 0 );
		};
		add_action( 'woocommerce_before_calculate_totals', $out );
		$order = $this->checkout( $hook, 100, array( $code ) );
		remove_action( 'woocommerce_before_calculate_totals', $out );
		$this->assertSame( 0, $order->get_customer_id() );
		return $order;
	}

	/**
	 * A guest pays the coupon back like everybody else, and gets the cashback once the order is
	 * linked to an account. The block checkout did not charge it, but the wallet credited it.
	 *
	 * @dataProvider hooks
	 *
	 * @param string $hook checkout hook.
	 */
	public function test_guest_order_linked_to_an_account( $hook ) {
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$order        = $this->guest_checkout( $hook, $this->coupon( 'fixed_cart', 10 ) );
			$this->assertEqualsWithDelta( 121.0, (float) $order->get_total(), 0.001, "$currency charged" );
			$order->set_customer_id( self::factory()->user->create() );
			$order->save();
			self::$active = 'KWD' === $currency ? 'INR' : 'KWD';
			$this->assert_credited( $order, round( 12.1 / $rate, 2 ), $currency );
		}
	}

	/**
	 * Guest, declined card, logs in, the block checkout rebuilds the order: still charged. Also
	 * logged out and in again (a Cart-Token request without cookies).
	 */
	public function test_guest_logs_in_and_the_order_is_rebuilt() {
		$controller = new Automattic\WooCommerce\StoreApi\Utilities\OrderController();
		$order      = $this->guest_checkout( 'woocommerce_store_api_checkout_order_processed', $this->coupon( 'fixed_cart', 10 ) );
		$user_id    = self::factory()->user->create( array( 'role' => 'customer' ) );
		foreach ( array( $user_id, 0, $user_id ) as $current ) {
			wp_set_current_user( $current );
			$order = wc_get_order( $order->get_id() );
			$controller->update_order_from_cart( $order );
			do_action( 'woocommerce_store_api_checkout_update_order_meta', $order );
			$order->save();
			$this->assertEqualsWithDelta( 121.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001 );
		}
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $user_id, $order->get_customer_id() );
		$this->assert_credited( $order, 12.1, 'rebuilt' );
	}

	/**
	 * Placed before the update, or in wp-admin: the coupon was only a discount, so no cashback.
	 *
	 * @testWith ["no"]
	 *           ["yes"]
	 *
	 * @param string $legacy store upgraded through 1.6.1.
	 */
	public function test_uncharged_coupon_is_not_credited( $legacy ) {
		$this->legacy( $legacy );
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$order        = $this->checkout( 'woocommerce_store_api_checkout_order_processed', 100, array( $this->coupon( 'fixed_cart', 10 ) ) );
			foreach ( $order->get_fees() as $id => $fee ) {
				$order->remove_item( $id );
			}
			$order->calculate_totals( false );
			$this->assertEqualsWithDelta( 108.9, (float) $order->get_total(), 0.001 );
			// Also with the amount still stored: a rebuild on 1.7.6 dropped only the fee.
			$this->assert_credited( wc_get_order( $order->get_id() ), 0.0, $currency );
		}
	}

	/**
	 * Classic guest order from before the update, linked later: charged in the total, no fee line.
	 */
	public function test_charge_in_the_total_only_is_credited() {
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$order        = $this->checkout( 'woocommerce_checkout_order_processed', 100, array( $this->coupon( 'fixed_cart', 10 ) ) );
			$total        = $order->get_total();
			foreach ( $order->get_fees() as $id => $fee ) {
				$order->remove_item( $id );
			}
			$order->delete_meta_data( '_coupon_cashback_amount' );
			$order->delete_meta_data( '_coupon_cashback_with_tax' );
			$order->set_total( $total );
			$order->save();
			$this->assert_credited( wc_get_order( $order->get_id() ), round( 10 / $rate, 2 ), $currency );
		}
	}
}
