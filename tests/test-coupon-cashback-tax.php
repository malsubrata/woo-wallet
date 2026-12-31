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

	/**
	 * WooCommerce refuses a coupon when an unpaid order is paid later: its charge goes with it. It
	 * asked for 121 + 12.1. The charge of another cashback coupon stays.
	 *
	 * @dataProvider hooks
	 *
	 * @param string $hook checkout hook.
	 */
	public function test_removed_coupon_takes_its_charge_along( $hook ) {
		$validate = new ReflectionMethod( Automattic\WooCommerce\StoreApi\Utilities\OrderController::class, 'validate_coupons' );
		$validate->setAccessible( true );
		foreach ( self::$rates as $currency => $rate ) {
			foreach ( array( 1, 2 ) as $count ) {
				self::$active = $currency;
				$codes        = array_slice( array( $this->coupon( 'fixed_cart', 10 ), $this->coupon( 'fixed_cart', 20 ) ), 0, $count );
				$order        = $this->checkout( $hook, 100, $codes );
				$user_id      = $order->get_customer_id();
				$this->assertEqualsWithDelta( 121.0, (float) $order->get_total(), 0.001 );
				$coupon = new WC_Coupon( $codes[0] );
				$coupon->set_email_restrictions( array( 'somebody@else.test' ) );
				$coupon->save();
				wp_cache_flush();
				try {
					$validate->invoke( new Automattic\WooCommerce\StoreApi\Utilities\OrderController(), $order, true );
					$this->fail( 'WooCommerce refuses the coupon.' );
				} catch ( Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e ) {
					$this->assertSame( 'woocommerce_rest_order_coupon_errors', $e->getErrorCode() );
				}
				$order = wc_get_order( $order->get_id() );
				$left  = 2 === $count ? 24.2 : 0.0;
				$this->assertSame( $user_id, $order->get_customer_id() );
				$this->assertEqualsWithDelta( 121.0, (float) $order->get_total(), 0.011, "$currency, $count coupon(s)" );
				$this->assertEqualsWithDelta( $left, $this->fee( $order ), 0.001 );
				self::$active = 'USD';
				$order->update_status( 'completed' );
				$this->assertEqualsWithDelta( round( $left / $rate, 2 ), $this->raw( $order ), 0.011, "$currency, $count coupon(s) credited" );
			}
		}
	}

	/**
	 * A completed guest order is linked to an account, by each of the ways of WooCommerce: only its
	 * coupon cashback is credited, once.
	 *
	 * @testWith ["past orders"]
	 *           ["order confirmation"]
	 *
	 * @param string $way How it is linked.
	 */
	public function test_completed_guest_order_is_credited_when_linked( $way ) {
		$general = function () {
			return 7.0;
		};
		add_filter( 'woo_wallet_form_order_cashback_amount', $general );
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$order        = $this->guest_checkout( 'woocommerce_store_api_checkout_order_processed', $this->coupon( 'fixed_cart', 10 ) );
			$order->set_billing_email( strtolower( $currency ) . '@example.test' );
			$order->save();
			$order->update_status( 'completed' );
			$user_id      = self::factory()->user->create( array( 'user_email' => strtolower( $currency ) . '@example.test' ) );
			self::$active = 'KWD' === $currency ? 'INR' : 'KWD';
			if ( 'past orders' === $way ) {
				$this->assertSame( 1, wc_update_new_customer_past_orders( $user_id ) );
			} else {
				$order->set_customer_id( $user_id );
				$order->save();
			}
			$order = wc_get_order( $order->get_id() );
			$this->assertSame( $user_id, $order->get_customer_id() );
			$this->assertEqualsWithDelta( round( 12.1 / $rate, 2 ), $this->raw( $order ), 0.001, $currency );
			$order->set_customer_id( 0 );
			$order->save();
			$order->set_customer_id( $user_id );
			$order->save();
			$this->assertEqualsWithDelta( round( 12.1 / $rate, 2 ), $this->raw( $order ), 0.001, "$currency, linked twice" );
		}
		remove_filter( 'woo_wallet_form_order_cashback_amount', $general );
	}

	/**
	 * Nothing for a guest order that is not paid, cancelled, or whose coupon was not charged; only
	 * the rest of a part-refunded one when the store takes cashback back on refunds.
	 */
	public function test_linked_guest_order_without_a_claim() {
		$link = function ( $order ) {
			$order = wc_get_order( $order->get_id() );
			$order->set_customer_id( self::factory()->user->create() );
			$order->save();
			return $this->raw( $order );
		};
		foreach ( array( 'pending', 'cancelled' ) as $status ) {
			$order = $this->guest_checkout( 'woocommerce_store_api_checkout_order_processed', $this->coupon( 'fixed_cart', 10 ) );
			$order->update_status( $status );
			$this->assertEqualsWithDelta( 0.0, $link( $order ), 0.001, $status );
		}
		$order = $this->guest_checkout( 'woocommerce_store_api_checkout_order_processed', $this->coupon( 'fixed_cart', 10 ) );
		$order->remove_order_items( 'fee' );
		$order->calculate_totals( false );
		$order->update_status( 'completed' );
		$this->assertEqualsWithDelta( 0.0, $link( $order ), 0.001, 'Not charged.' );

		foreach ( array( 'no' => 12.1, 'on' => 6.05 ) as $clawback => $expected ) {
			update_option( '_wallet_settings_credit', array_merge( get_option( '_wallet_settings_credit' ), array( 'cashback_clawback_on_refund' => $clawback ) ) );
			$order = $this->guest_checkout( 'woocommerce_store_api_checkout_order_processed', $this->coupon( 'fixed_cart', 10 ) );
			$order->update_status( 'completed' );
			$this->assertNotWPError( wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 60.5 ) ) );
			$this->assertEqualsWithDelta( $expected, $link( $order ), 0.001, "Clawback $clawback" );
			$this->assertNotWPError( wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 60.5 ) ) );
			$this->assertEqualsWithDelta( 'on' === $clawback ? 0.0 : 12.1, $this->raw( wc_get_order( $order->get_id() ) ), 0.001, "Clawback $clawback, refunded in full" );
		}
	}

	/**
	 * A guest is told that the coupon needs an account; a customer is not.
	 */
	public function test_guest_is_told_about_the_account() {
		$this->checkout( 'woocommerce_store_api_checkout_order_processed', 100, array( $this->coupon( 'fixed_cart', 10 ) ) );
		$notice = function () {
			ob_start();
			Woo_Wallet_Frontend::instance()->display_guest_coupon_notice();
			return ob_get_clean();
		};
		$this->assertSame( '', $notice() );
		wp_set_current_user( 0 );
		$this->assertStringContainsString( 'full price', $notice() );
		WC()->cart->remove_coupons();
		WC()->cart->calculate_totals();
		$this->assertSame( '', $notice() );
	}

	/**
	 * The REST API takes all coupons off an order and puts them back: the charge comes back too, and
	 * a coupon that staff add is not charged.
	 */
	public function test_coupon_put_back_is_charged_again() {
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$code         = $this->coupon( 'fixed_cart', 10 );
			$order        = $this->checkout( 'woocommerce_store_api_checkout_order_processed', 100, array( $code ) );
			self::$active = 'KWD' === $currency ? 'INR' : 'KWD';
			$order->payment_complete();
			$order = wc_get_order( $order->get_id() );
			$order->remove_coupon( $code );
			$order = wc_get_order( $order->get_id() );
			$this->assertEqualsWithDelta( 121.0, (float) $order->get_total(), 0.011, "$currency removed" );
			$this->assertEqualsWithDelta( 0.0, $this->fee( $order ), 0.001 );
			$order->apply_coupon( $code );
			$order = wc_get_order( $order->get_id() );
			$this->assertEqualsWithDelta( 121.0, (float) $order->get_total(), 0.011, "$currency put back" );
			$this->assertEqualsWithDelta( 12.1, $this->fee( $order ), 0.001 );
			$other = $this->coupon( 'fixed_cart', 20 );
			$order->apply_coupon( $other );
			$this->assertEqualsWithDelta( 12.1, $this->fee( wc_get_order( $order->get_id() ) ), 0.011, "$currency other coupon" );
			$order = wc_get_order( $order->get_id() );
			$order->remove_coupon( $other );
			$order = wc_get_order( $order->get_id() );
			$this->assertCount( 1, $order->get_fees() );
			$this->assert_credited( $order, round( 12.1 / $rate, 2 ), $currency );
		}
	}

	/**
	 * The block cart tells guests about the account, customers not.
	 */
	public function test_block_cart_data_for_guests() {
		$this->checkout( 'woocommerce_store_api_checkout_order_processed', 100, array( $this->coupon( 'fixed_cart', 10 ) ) );
		foreach ( array( get_current_user_id() => false, 0 => true ) as $user_id => $expected ) {
			wp_set_current_user( $user_id );
			$data = json_decode( wp_json_encode( rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/cart' ) )->get_data() ), true );
			$this->assertSame( $expected, $data['extensions']['woo-wallet']['guest_cashback_coupon'] );
		}
	}

	/**
	 * A coupon that is only a discount.
	 *
	 * @param float $percent percent.
	 * @return string Code.
	 */
	private function plain_coupon( $percent ) {
		$code = $this->coupon( 'percent', $percent );
		delete_post_meta( wc_get_coupon_id_by_code( $code ), '_is_coupon_cashback' );
		return $code;
	}

	/**
	 * Notes of an order, as one text.
	 *
	 * @param int $order_id order id.
	 * @return string
	 */
	private function notes( $order_id ) {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order_id ) ), 'content' ) );
	}

	/**
	 * M1: a plain 99% coupon left 1 for the 50 cashback coupon. WooCommerce refuses the plain one
	 * when the order is paid later: the charge follows the cashback coupon. It stayed 1.21, so the
	 * customer paid 61.71 and got 60.50.
	 *
	 * @dataProvider hooks
	 *
	 * @param string $hook checkout hook.
	 */
	public function test_charge_follows_the_discount_of_an_unpaid_order( $hook ) {
		$controller = new Automattic\WooCommerce\StoreApi\Utilities\OrderController();
		$validate   = new ReflectionMethod( $controller, 'validate_coupons' );
		$validate->setAccessible( true );
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$plain        = $this->plain_coupon( 99 );
			$order        = $this->checkout( $hook, 100, array( $plain, $this->coupon( 'fixed_cart', 50 ) ) );
			$this->assertEqualsWithDelta( 1.21, (float) $order->get_total(), 0.001, "$currency placed" );
			$this->assertEqualsWithDelta( 1.21, $this->fee( $order ), 0.001, "$currency placed" );
			$coupon = new WC_Coupon( $plain );
			$coupon->set_email_restrictions( array( 'somebody@else.test' ) );
			$coupon->save();
			wp_cache_flush();
			try {
				$validate->invoke( $controller, $order, true );
				$this->fail( 'WooCommerce refuses the coupon.' );
			} catch ( Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e ) {
				$this->assertSame( 'woocommerce_rest_order_coupon_errors', $e->getErrorCode() );
			}
			$order = wc_get_order( $order->get_id() );
			$this->assertEqualsWithDelta( 121.0, (float) $order->get_total(), 0.011, "$currency asked" );
			$this->assertEqualsWithDelta( 60.5, $this->fee( $order ), 0.001, "$currency charge" );
			self::$active = 'KWD' === $currency ? 'INR' : 'KWD';
			$this->assert_credited( $order, round( 60.5 / $rate, 2 ), $currency );
		}
	}

	/**
	 * The same on a paid order, by staff: what was paid stays, and only that is credited.
	 *
	 * @testWith ["on-hold"]
	 *           ["completed"]
	 *           ["on-hold", false]
	 *
	 * @param string $status Not credited yet, or credited.
	 * @param bool   $dated  Has a paid date. A bank transfer waiting for staff has none.
	 */
	public function test_credit_is_at_most_the_charge_that_was_paid( $status, $dated = true ) {
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$plain        = $this->plain_coupon( 80 );
			$order        = $this->checkout( 'woocommerce_store_api_checkout_order_processed', 100, array( $plain, $this->coupon( 'fixed_cart', 50 ) ) );
			$this->assertEqualsWithDelta( 24.2, $this->fee( $order ), 0.001, "$currency placed" );
			self::$active = 'KWD' === $currency ? 'INR' : 'KWD';
			$order->set_date_paid( $dated ? time() : null );
			$order->update_status( $status );
			$order = wc_get_order( $order->get_id() );
			$order->remove_coupon( $plain );
			$order = wc_get_order( $order->get_id() );
			$this->assertEqualsWithDelta( 24.2, $this->fee( $order ), 0.001, "$currency charge" );
			$this->assert_credited( $order, round( 24.2 / $rate, 2 ), $currency );
		}
	}

	/**
	 * Staff lower the charge of an unpaid order: a recalculation keeps it, and it is the credit.
	 */
	public function test_charge_changed_by_staff_stays() {
		$order = $this->checkout( 'woocommerce_store_api_checkout_order_processed', 100, array( $this->coupon( 'fixed_cart', 10 ) ) );
		foreach ( $order->get_fees() as $fee ) {
			$fee->set_total( 5 );
			$fee->save();
		}
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 5.0, $this->fee( $order ), 0.001 );
		$this->assert_credited( $order, 5.0, 'lowered' );
	}

	/**
	 * Half of the order is refunded before the status that credits: half of the cashback is due.
	 *
	 * @testWith ["customer"]
	 *           ["linked"]
	 *
	 * @param string $who Customer's order, or a guest's that is linked after the refund.
	 */
	public function test_refund_before_the_credit_takes_its_share( $who ) {
		update_option( '_wallet_settings_credit', array_merge( get_option( '_wallet_settings_credit' ), array( 'cashback_clawback_on_refund' => 'on' ) ) );
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$code         = $this->coupon( 'fixed_cart', 10 );
			$hook         = 'woocommerce_store_api_checkout_order_processed';
			$order        = 'linked' === $who ? $this->guest_checkout( $hook, $code ) : $this->checkout( $hook, 100, array( $code ) );
			self::$active = 'KWD' === $currency ? 'INR' : 'KWD';
			$order->update_status( 'linked' === $who ? 'completed' : 'on-hold' );
			$this->assertNotWPError( wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 60.5 ) ) );
			$order = wc_get_order( $order->get_id() );
			if ( 'linked' === $who ) {
				$order->set_customer_id( self::factory()->user->create() );
				$order->save();
			} else {
				$order->update_status( 'completed' );
			}
			$this->assertEqualsWithDelta( 6.05 / $rate, $this->raw( $order ), 0.011, "$currency half" );
			$this->assertNotWPError( wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 60.5 ) ) );
			$this->assertEqualsWithDelta( 0.0, $this->raw( $order ), 0.011, "$currency all" );
		}
	}

	/**
	 * The credit fails while a guest order is linked: staff are told, and Recalculate credits the
	 * cashback of the order, less the share of earlier refunds, once.
	 *
	 * @testWith ["busy"]
	 *           ["locked"]
	 *
	 * @param string $why Order lock taken by another request, or the wallet is locked.
	 */
	public function test_failed_credit_while_linking( $why ) {
		require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
		update_option( '_wallet_settings_credit', array_merge( get_option( '_wallet_settings_credit' ), array( 'cashback_clawback_on_refund' => 'on' ) ) );
		$general = function () {
			return 7.0;
		};
		add_filter( 'woo_wallet_form_order_cashback_amount', $general );
		add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$order        = $this->guest_checkout( 'woocommerce_store_api_checkout_order_processed', $this->coupon( 'fixed_cart', 10 ) );
			self::$active = 'KWD' === $currency ? 'INR' : 'KWD';
			$id           = $order->get_id();
			$user_id      = self::factory()->user->create();
			$order->update_status( 'completed' );
			$this->assertNotWPError( wc_create_refund( array( 'order_id' => $id, 'amount' => 60.5 ) ) );
			if ( 'busy' === $why ) {
				$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_cashback_' . $id ) ) );
			} else {
				update_user_meta( $user_id, '_is_wallet_locked', true );
			}
			$order = wc_get_order( $id );
			$order->set_customer_id( $user_id );
			$order->save();
			$this->assertEqualsWithDelta( 0.0, $this->raw( $order ), 0.001, "$currency linked" );
			$this->assertSame( 1, substr_count( $this->notes( $id ), 'Recalculate order cashback' ), $this->notes( $id ) );
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', 'woo_wallet_cashback_' . $id ) );
			delete_user_meta( $user_id, '_is_wallet_locked' );
			foreach ( array( 1, 2 ) as $click ) {
				Woo_Wallet_Admin::instance()->recalculate_order_cashback( wc_get_order( $id ) );
				$this->assertEqualsWithDelta( ( 12.1 + 7.0 ) / 2 / $rate, $this->raw( $order ), 0.016, "$currency recalculated, click $click" );
			}
		}
		$other->close();
		remove_filter( 'woo_wallet_form_order_cashback_amount', $general );
		remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
	}

	/**
	 * The store credits on "processing" only, and the guest order is completed when it is linked:
	 * nothing would credit it any more, so staff are told. Not while a later status will credit.
	 */
	public function test_linked_in_a_status_without_cashback() {
		$hook  = 'woocommerce_store_api_checkout_order_processed';
		$cases = array(
			array( 'processing', 'completed', 1 ),
			array( 'completed', 'processing', 0 ),
			array( 'processing', 'cancelled', 0 ),
			array( 'processing', 'pending', 0 ),
		);
		foreach ( $cases as list( $credits_on, $status, $notes ) ) {
			update_option( '_wallet_settings_credit', array_merge( get_option( '_wallet_settings_credit' ), array( 'process_cashback_status' => array( $credits_on ) ) ) );
			$order = $this->guest_checkout( $hook, $this->coupon( 'fixed_cart', 10 ) );
			$order->update_status( $status );
			$order = wc_get_order( $order->get_id() );
			$order->set_customer_id( self::factory()->user->create() );
			$order->save();
			$this->assertEqualsWithDelta( 0.0, $this->raw( $order ), 0.001, $status );
			$this->assertSame( $notes, substr_count( $this->notes( $order->get_id() ), 'coupon cashback of this order was not credited' ), "$status: " . $this->notes( $order->get_id() ) );
		}
	}

	/**
	 * Staff or the REST API take all coupons off a paid order and put back only the cashback ones:
	 * the charge is what was paid for it, not today's larger discount.
	 */
	public function test_charge_of_a_paid_order_is_not_raised_by_putting_coupons_back() {
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$plain        = $this->plain_coupon( 80 );
			$codes        = array( $this->coupon( 'fixed_cart', 5 ), $this->coupon( 'fixed_cart', 45 ) );
			$order        = $this->checkout( 'woocommerce_store_api_checkout_order_processed', 100, array_merge( array( $plain ), $codes ) );
			$this->assertEqualsWithDelta( 24.2, $this->fee( $order ), 0.001, "$currency placed" );
			self::$active = 'KWD' === $currency ? 'INR' : 'KWD';
			$order->set_date_paid( time() );
			$order->update_status( 'on-hold' );
			foreach ( array_merge( $codes, array( $plain ) ) as $code ) {
				$order = wc_get_order( $order->get_id() );
				$order->remove_coupon( $code );
			}
			$this->assertEqualsWithDelta( 0.0, $this->fee( wc_get_order( $order->get_id() ) ), 0.001 );
			foreach ( $codes as $code ) {
				$order = wc_get_order( $order->get_id() );
				$this->assertTrue( $order->apply_coupon( $code ) );
			}
			$order = wc_get_order( $order->get_id() );
			$this->assertEqualsWithDelta( 24.2, $this->fee( $order ), 0.001, "$currency put back" );
			$this->assert_credited( $order, round( 24.2 / $rate, 2 ), $currency );
		}
	}

	/**
	 * The wallet is busy during a refund, and staff are told to take the share back by hand. The
	 * credit after a cancel and reopen does not take it a second time.
	 */
	public function test_refund_share_taken_back_by_hand_is_not_taken_again() {
		update_option( '_wallet_settings_credit', array_merge( get_option( '_wallet_settings_credit' ), array( 'cashback_clawback_on_refund' => 'on' ) ) );
		foreach ( self::$rates as $currency => $rate ) {
			self::$active = $currency;
			$order        = $this->checkout( 'woocommerce_store_api_checkout_order_processed', 100, array( $this->coupon( 'fixed_cart', 10 ) ) );
			self::$active = 'KWD' === $currency ? 'INR' : 'KWD';
			$id           = $order->get_id();
			$order->update_status( 'completed' );
			$lock  = 'woo_wallet_lock_user_' . $order->get_customer_id();
			$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );
			add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
			$this->assertNotWPError( wc_create_refund( array( 'order_id' => $id, 'amount' => 60.5 ) ) );
			remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
			$this->assertStringContainsString( 'reverse it manually', $this->notes( $id ) );
			$this->assertEqualsWithDelta( 12.1 / $rate, $this->raw( $order ), 0.011, "$currency not taken" );
			$this->assertNotFalse( woo_wallet()->wallet->debit( $order->get_customer_id(), round( 6.05 / $rate, 2 ), 'by hand', array( 'currency' => 'USD' ) ) );
			wc_get_order( $id )->update_status( 'cancelled' );
			$this->assertEqualsWithDelta( 0.0, $this->raw( $order ), 0.011, "$currency cancelled" );
			wc_get_order( $id )->update_status( 'completed' );
			$this->assertEqualsWithDelta( 6.05 / $rate, $this->raw( $order ), 0.016, "$currency reopened" );
		}
	}
}
