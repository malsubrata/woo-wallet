<?php
/**
 * Cashback fixed amounts and maximum on a multi-currency store.
 *
 * Fixed cashback (product meta, category term meta, global fixed fallback) and
 * the maximum are entered in the base currency. The computed cashback is
 * credited as the order currency, so those settings must be converted to it
 * first. Before 1.7.6 they were not: 5 USD fixed became 5 KWD (16.35 USD) on a
 * KWD order and 5 INR (0.06 USD) on an INR order.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Cashback::calculate_cashback
 * @covers Woo_Wallet_Cashback::get_product_cashback_amount
 * @covers Woo_Wallet_Cashback::get_product_category_wise_cashback_amount
 * @covers Woo_Wallet_Multicurrency_Integration::filter_cashback_amount
 */
class Test_Cashback_Multicurrency extends WP_UnitTestCase {

	/**
	 * Active storefront currency for the test provider.
	 *
	 * @var string
	 */
	public static $active = 'USD';

	/**
	 * Integration instance whose cashback filters are hooked for the test.
	 *
	 * @var Woo_Wallet_Multicurrency_Integration
	 */
	private $integration;

	/**
	 * Base USD, test FX provider (KWD stronger, INR weaker), integration hooks.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		delete_option( '_wallet_settings_general' );
		self::$active = 'USD';
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-cashback';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Cashback_Multicurrency::$active;
				}
				public function get_rate( $from, $to ) {
					$r = array(
						'USD' => 1.0,
						'KWD' => 0.3058,
						'INR' => 83.0,
					);
					return isset( $r[ $from ], $r[ $to ] ) ? $r[ $to ] / $r[ $from ] : null;
				}
			},
			1
		);
		// The integration registers these only when a real provider is active at boot.
		$this->integration = ( new ReflectionClass( 'Woo_Wallet_Multicurrency_Integration' ) )->newInstanceWithoutConstructor();
		add_filter( 'woo_wallet_form_cart_cashback_amount', array( $this->integration, 'filter_cashback_amount' ) );
		add_filter( 'woo_wallet_form_order_cashback_amount', array( $this->integration, 'filter_order_cashback_amount' ), 10, 2 );
	}

	/**
	 * Unhook and unregister.
	 */
	public function tear_down() {
		remove_filter( 'woo_wallet_form_cart_cashback_amount', array( $this->integration, 'filter_cashback_amount' ) );
		remove_filter( 'woo_wallet_form_order_cashback_amount', array( $this->integration, 'filter_order_cashback_amount' ), 10 );
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-cashback' );
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		delete_option( '_wallet_settings_credit' );
		parent::tear_down();
	}

	/**
	 * Cashback settings.
	 *
	 * @param array $overrides Settings.
	 */
	private function settings( array $overrides ) {
		update_option(
			'_wallet_settings_credit',
			array_merge(
				array(
					'is_enable_cashback_reward_program' => 'on',
					'cashback_rule'                     => 'product',
					'cashback_type'                     => 'percent',
					'cashback_amount'                   => 0,
					'max_cashback_amount'               => 0,
					'max_cashback_scope'                => 'per_order',
					'min_cart_amount'                   => 0.01,
					'exclude_role'                      => array(),
					'process_cashback_status'           => array( 'completed' ),
				),
				$overrides
			)
		);
	}

	/**
	 * A product priced 100 USD, optionally with fixed product or category cashback.
	 *
	 * @param float  $price         Regular price.
	 * @param float  $product_fixed Fixed product cashback, base currency.
	 * @param float  $term_fixed    Fixed category cashback, base currency.
	 * @return WC_Product_Simple
	 */
	private function product( $price = 100, $product_fixed = 0, $term_fixed = 0 ) {
		$p = new WC_Product_Simple();
		$p->set_regular_price( (string) $price );
		if ( $term_fixed ) {
			$t = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
			update_term_meta( $t, '_woo_cashback_type', 'fixed' );
			update_term_meta( $t, '_woo_cashback_amount', $term_fixed );
			$p->set_category_ids( array( $t ) );
		}
		$p->save();
		if ( $product_fixed ) {
			update_post_meta( $p->get_id(), '_cashback_type', 'fixed' );
			update_post_meta( $p->get_id(), '_cashback_amount', $product_fixed );
		}
		return $p;
	}

	/**
	 * Complete an order for a fresh customer and return the raw ledger SUM (base).
	 *
	 * @param WC_Product $product  Product.
	 * @param string     $currency Order currency.
	 * @return float
	 */
	private function cashback_for_order( $product, $currency ) {
		$order = $this->make_order( $product, $currency );
		$order->update_status( 'completed' );
		return $this->ledger( $order->get_customer_id() );
	}

	/**
	 * Raw ledger SUM (base) for a user.
	 *
	 * @param int $user User id.
	 * @return float
	 */
	private function ledger( $user ) {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $user ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * A pending order for a fresh customer, one item worth 100 USD in $currency.
	 *
	 * @param WC_Product $product  Product.
	 * @param string     $currency Order currency.
	 * @param int        $user     Customer, 0 = new.
	 * @return WC_Order
	 */
	private function make_order( $product, $currency, $user = 0 ) {
		$prices = array(
			'USD' => 100.0,
			'KWD' => 30.58,
			'INR' => 8300.0,
		);
		$user   = $user ? $user : self::factory()->user->create( array( 'role' => 'customer' ) );
		$order  = new WC_Order();
		$order->set_customer_id( $user );
		$order->set_currency( $currency );
		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( $prices[ $currency ] );
		$item->set_total( $prices[ $currency ] );
		$order->add_item( $item );
		$order->set_total( $prices[ $currency ] );
		$order->save();
		return $order;
	}

	/**
	 * Every setup below should credit 5 USD whatever the order currency.
	 *
	 * @return array
	 */
	public function provide_setups() {
		return array(
			'product meta fixed 5'          => array( array( 'cashback_rule' => 'product' ), 5, 0 ),
			'category term fixed 5'         => array( array( 'cashback_rule' => 'product_cat' ), 0, 5 ),
			'product rule, global fixed 5'  => array( array( 'cashback_rule' => 'product', 'cashback_type' => 'fixed', 'cashback_amount' => 5 ), 0, 0 ),
			'category rule, global fixed 5' => array( array( 'cashback_rule' => 'product_cat', 'cashback_type' => 'fixed', 'cashback_amount' => 5 ), 0, 0 ),
			'product 10%, max 5, per order' => array( array( 'cashback_rule' => 'product', 'cashback_amount' => 10, 'max_cashback_amount' => 5 ), 0, 0 ),
			'product 10%, max 5, per item'  => array( array( 'cashback_rule' => 'product', 'cashback_amount' => 10, 'max_cashback_amount' => 5, 'max_cashback_scope' => 'per_item' ), 0, 0 ),
			'category 10%, max 5, per item' => array( array( 'cashback_rule' => 'product_cat', 'cashback_amount' => 10, 'max_cashback_amount' => 5, 'max_cashback_scope' => 'per_item' ), 0, 0 ),
			'cart rule fixed 5 (control)'   => array( array( 'cashback_rule' => 'cart', 'cashback_type' => 'fixed', 'cashback_amount' => 5 ), 0, 0 ),
		);
	}

	/**
	 * Order path: base, stronger and weaker order currency all credit 5 USD.
	 *
	 * @dataProvider provide_setups
	 * @param array $settings      Settings.
	 * @param float $product_fixed Product fixed cashback.
	 * @param float $term_fixed    Category fixed cashback.
	 */
	public function test_order_cashback_is_the_base_amount_in_every_currency( $settings, $product_fixed, $term_fixed ) {
		$this->settings( $settings );
		$product = $this->product( 100, $product_fixed, $term_fixed );
		foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
			self::$active = $currency;
			$this->assertEqualsWithDelta( 5.0, $this->cashback_for_order( $product, $currency ), 0.01, $currency . ' order' );
		}
	}

	/**
	 * The order currency, not the active one, decides: a KWD order completed while
	 * the storefront is on INR (wp-admin, webhook) still credits 5 USD.
	 */
	public function test_order_currency_not_active_currency() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		$product      = $this->product( 100, 5 );
		self::$active = 'INR';
		$this->assertEqualsWithDelta( 5.0, $this->cashback_for_order( $product, 'KWD' ), 0.01 );
	}

	/**
	 * Cart path (saved on the order at checkout): fixed product cashback is in the
	 * active currency, worth 5 USD.
	 */
	public function test_cart_cashback_is_in_the_active_currency() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		if ( is_null( WC()->cart ) ) {
			WC()->initialize_cart();
		}
		foreach ( array( 'KWD' => 1.529, 'INR' => 415.0, 'USD' => 5.0 ) as $currency => $expected ) {
			self::$active = $currency;
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $this->product( 100, 5 )->get_id(), 1 );
			WC()->cart->calculate_totals();
			$this->assertEqualsWithDelta( $expected, (float) woo_wallet()->cashback->calculate_cashback(), 0.0001, $currency );
		}
	}

	/**
	 * Cart rule: the base-currency minimum is compared with the cart in the
	 * active currency. A 100 USD cart in KWD qualifies for a 10 USD minimum; a
	 * 100 USD cart in INR does not qualify for a 200 USD minimum.
	 */
	public function test_cart_rule_minimum_is_converted() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		if ( is_null( WC()->cart ) ) {
			WC()->initialize_cart();
		}
		// The test provider does not reprice products, so price them in the active currency.
		$cases = array(
			array( 'KWD', 30.58, 10, 1.529 ),
			array( 'INR', 8300, 200, 0.0 ),
		);
		foreach ( $cases as list( $currency, $price, $minimum, $expected ) ) {
			$this->settings(
				array(
					'cashback_rule'   => 'cart',
					'cashback_type'   => 'fixed',
					'cashback_amount' => 5,
					'min_cart_amount' => $minimum,
				)
			);
			self::$active = $currency;
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $this->product( $price )->get_id(), 1 );
			WC()->cart->calculate_totals();
			$this->assertEqualsWithDelta( $expected, (float) woo_wallet()->cashback->calculate_cashback(), 0.0001, $currency );
		}
	}

	/**
	 * An order placed on 1.7.5 carries `_wallet_cashback` = 5 (the unconverted 5 USD
	 * setting) and no currency stamp. Completing it after the upgrade must credit 5 USD,
	 * not 5 KWD (16.35 USD) or 5 INR (0.06 USD). A base-currency order's snapshot was
	 * right and is still trusted.
	 */
	public function test_pre_176_snapshot_is_recomputed_at_credit() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		$product = $this->product( 100, 5 );
		foreach ( array( 'KWD' => 5.0, 'INR' => 5.0, 'USD' => 7.0 ) as $currency => $expected ) {
			$order = $this->make_order( $product, $currency );
			$order->update_meta_data( '_wallet_cashback', $currency === 'USD' ? 7 : 5 );
			$order->save();
			$order->update_status( 'completed' );
			$this->assertEqualsWithDelta( $expected, $this->ledger( $order->get_customer_id() ), 0.01, $currency );
		}
	}

	/**
	 * Checkout snapshot through the real writer: stamped with the cart's (active)
	 * currency. Same currency as the order: credited as is. Cart priced in INR but the
	 * order placed in USD: recomputed, never 415 USD.
	 */
	public function test_checkout_snapshot_is_credited_only_in_its_own_currency() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		if ( is_null( WC()->cart ) ) {
			WC()->initialize_cart();
		}
		$product = $this->product( 100, 5 );
		foreach ( array( array( 'KWD', 'KWD' ), array( 'INR', 'USD' ), array( 'KWD', 'INR' ) ) as list( $active, $order_currency ) ) {
			$user = self::factory()->user->create( array( 'role' => 'customer' ) );
			wp_set_current_user( $user );
			self::$active = $active;
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->cart->calculate_totals();
			$order = $this->make_order( $product, $order_currency, $user );
			Woo_Wallet_Frontend::instance()->checkout_order_processed( $order );
			$this->assertSame( $active, wc_get_order( $order->get_id() )->get_meta( '_wallet_cashback_currency' ) );

			wc_get_order( $order->get_id() )->update_status( 'completed' );

			$this->assertEqualsWithDelta( 5.0, $this->ledger( $user ), 0.01, "cart $active, order $order_currency" );
		}
	}

	/**
	 * Paying an existing order through the Store API order-pay route fires
	 * woocommerce_store_api_checkout_order_processed with an unrelated session cart
	 * loaded. The cart (50 USD product cashback + a cashback coupon) must not become
	 * the order's snapshot: the order (5 USD cashback) credits 5 USD. Checked for both
	 * signals — the route recorded by remember_store_api_pay_order() and the
	 * order-pay query var — in the base, a stronger and a weaker currency.
	 */
	public function test_store_api_order_pay_does_not_snapshot_the_cart() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		if ( is_null( WC()->cart ) ) {
			WC()->initialize_cart();
		}
		$coupon = new WC_Coupon();
		$coupon->set_code( 'b2cashback' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 10 );
		$coupon->save();
		update_post_meta( $coupon->get_id(), '_is_coupon_cashback', 'yes' );
		$cheap     = $this->product( 100, 5 );
		$expensive = $this->product( 100, 50 );
		$frontend  = Woo_Wallet_Frontend::instance();
		$route     = ( new ReflectionClass( 'Automattic\WooCommerce\StoreApi\Routes\V1\CheckoutOrder' ) )->newInstanceWithoutConstructor();

		foreach ( array( 'route', 'query_var' ) as $signal ) {
			foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
				$user = self::factory()->user->create( array( 'role' => 'customer' ) );
				wp_set_current_user( $user );
				self::$active = $currency;
				$order        = $this->make_order( $cheap, $currency, $user );
				$fees_before  = count( $order->get_fees() );
				WC()->cart->empty_cart();
				WC()->cart->add_to_cart( $expensive->get_id(), 1 );
				WC()->cart->apply_coupon( 'b2cashback' );
				WC()->cart->calculate_totals();
				$this->assertGreaterThan( 0, (float) woo_wallet()->cashback->calculate_cashback(), 'The cart offers cashback' );

				$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $order->get_id() );
				$request->set_url_params( array( 'id' => $order->get_id() ) );
				if ( 'route' === $signal ) {
					$frontend->remember_store_api_pay_order( null, array( 'callback' => array( $route, 'get_response' ) ), $request );
				} else {
					set_query_var( 'order-pay', $order->get_id() );
				}
				try {
					do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $order->get_id() ) );
				} finally {
					$frontend->remember_store_api_pay_order( null, array( 'callback' => 'strlen' ), $request ); // Resets the recorded route.
					set_query_var( 'order-pay', '' );
				}

				$fresh = wc_get_order( $order->get_id() );
				$label = "$signal $currency";
				$this->assertSame( '', $fresh->get_meta( '_wallet_cashback' ), "$label: no cart snapshot" );
				$this->assertSame( '', $fresh->get_meta( '_wallet_cashback_currency' ), "$label: no stamp" );
				$this->assertSame( '', $fresh->get_meta( '_coupon_cashback_amount' ), "$label: no coupon snapshot" );
				$this->assertCount( $fees_before, $fresh->get_fees(), "$label: no fee item added" );

				$fresh->update_status( 'completed' );
				$this->assertEqualsWithDelta( 5.0, $this->ledger( $user ), 0.01, "$label: the order's cashback" );
			}
		}
		WC()->cart->remove_coupons();
	}

	/**
	 * An order credited the 1.7.5 amount (5 KWD = 16.35 USD, or 5 INR = 0.06 USD).
	 * Recalculate corrects it to 5 USD once; clicking again changes nothing; a later
	 * cancel claws back the 5 USD the customer actually kept, not the original row.
	 */
	public function test_recalculate_is_idempotent_and_clawback_takes_the_net() {
		require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
		$this->settings( array( 'cashback_rule' => 'product' ) );
		$product = $this->product( 100, 5 );
		foreach ( array( 'KWD', 'INR' ) as $currency ) {
			$order = $this->make_order( $product, $currency );
			$user  = $order->get_customer_id();
			woo_wallet()->wallet->credit( $user, 100, 'seed', array( 'currency' => 'USD' ) );
			$wrong = woo_wallet()->wallet->credit( $user, 5, 'cashback 1.7.5', array( 'for' => 'cashback', 'currency' => $currency ) );
			$order->update_meta_data( '_general_cashback_transaction_id', array( $wrong ) );
			$order->save();
			$order->update_status( 'completed' ); // Already credited: wallet_cashback() skips it.

			Woo_Wallet_Admin::instance()->recalculate_order_cashback( wc_get_order( $order->get_id() ) );
			$this->assertEqualsWithDelta( 105.0, $this->ledger( $user ), 0.01, "$currency first recalculate" );
			Woo_Wallet_Admin::instance()->recalculate_order_cashback( wc_get_order( $order->get_id() ) );
			$this->assertEqualsWithDelta( 105.0, $this->ledger( $user ), 0.01, "$currency second recalculate" );
			$net = Woo_Wallet_Currency_Manager::instance()->convert( get_total_order_cashback_amount( $order->get_id() ), $currency, 'USD' );
			$this->assertEqualsWithDelta( 5.0, $net, 0.01, "$currency net total" );

			wc_get_order( $order->get_id() )->update_status( 'cancelled' );
			$this->assertEqualsWithDelta( 100.0, $this->ledger( $user ), 0.01, "$currency cancel" );
		}
	}

	/**
	 * Two Recalculate requests that both computed their delta before either wrote
	 * (double-submitted form): the delta is re-derived under the lock, one row only.
	 */
	public function test_stale_recalculate_delta_writes_nothing() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		$order = $this->make_order( $this->product( 100, 5 ), 'KWD' );
		$user  = $order->get_customer_id();
		woo_wallet()->wallet->credit( $user, 100, 'seed', array( 'currency' => 'USD' ) );
		$wrong = woo_wallet()->wallet->credit( $user, 5, 'cashback 1.7.5', array( 'for' => 'cashback', 'currency' => 'KWD' ) );
		$order->update_meta_data( '_general_cashback_transaction_id', array( $wrong ) );
		$order->save();

		$this->assertNotFalse( woo_wallet()->wallet->adjust_cashback( $order, -3.471, 'manual_recalculate', 1.529 ) );
		$this->assertFalse( woo_wallet()->wallet->adjust_cashback( $order, -3.471, 'manual_recalculate', 1.529 ) );
		$this->assertEqualsWithDelta( 105.0, $this->ledger( $user ), 0.01 );
	}

	/**
	 * Cashback 5 USD plus a +5 USD adjustment; cancel claws 10. The cancel clears the
	 * markers, so the adjustment id must go with them: otherwise every later
	 * reopen → cancel claws the stale 5 USD again (unbounded).
	 */
	public function test_cancel_after_positive_adjustment_recancel_takes_nothing_more() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		$product = $this->product( 100, 5 );
		foreach ( array( 'KWD' => 1.529, 'INR' => 415.0 ) as $currency => $five_usd ) {
			$order = $this->make_order( $product, $currency );
			$user  = $order->get_customer_id();
			woo_wallet()->wallet->credit( $user, 100, 'seed', array( 'currency' => 'USD' ) );
			$order->update_status( 'completed' );
			$this->assertEqualsWithDelta( 105.0, $this->ledger( $user ), 0.01, "$currency cashback" );
			$this->assertNotFalse( woo_wallet()->wallet->adjust_cashback( wc_get_order( $order->get_id() ), $five_usd, 'manual_recalculate' ) );
			$this->assertEqualsWithDelta( 110.0, $this->ledger( $user ), 0.01, "$currency adjusted" );

			wc_get_order( $order->get_id() )->update_status( 'cancelled' );
			$this->assertEqualsWithDelta( 100.0, $this->ledger( $user ), 0.01, "$currency cancel" );
			for ( $i = 1; $i <= 2; $i++ ) {
				wc_get_order( $order->get_id() )->update_status( 'on-hold' ); // Not a cashback status: no credit.
				wc_get_order( $order->get_id() )->update_status( 'cancelled' );
				$this->assertEqualsWithDelta( 100.0, $this->ledger( $user ), 0.01, "$currency re-cancel $i" );
			}
		}
	}

	/**
	 * M3: the cancel clawback runs under the per-order cashback lock that Recalculate and
	 * the cashback credit take. While another request holds it, the cancel takes nothing
	 * and leaves a "did not complete" note (it used to read the total and claw unlocked,
	 * racing Recalculate's delta).
	 */
	public function test_cancel_clawback_waits_for_the_cashback_lock() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		$order = $this->make_order( $this->product( 100, 5 ), 'KWD' );
		$user  = $order->get_customer_id();
		woo_wallet()->wallet->credit( $user, 100, 'seed', array( 'currency' => 'USD' ) );
		$order->update_status( 'completed' );
		$this->assertEqualsWithDelta( 105.0, $this->ledger( $user ), 0.01 );

		$other   = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock    = 'woo_wallet_cashback_' . $order->get_id();
		$timeout = function () {
			return 0;
		};
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );
		add_filter( 'woo_wallet_db_lock_timeout', $timeout );
		try {
			wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		} finally {
			remove_filter( 'woo_wallet_db_lock_timeout', $timeout );
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
		}

		$this->assertEqualsWithDelta( 105.0, $this->ledger( $user ), 0.01, 'Nothing clawed while locked.' );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertNotEmpty( preg_grep( '/did not complete/', $notes ) );
	}

	/**
	 * A 1.7.5 row (5 KWD = 16.35 USD / 5 INR = 0.06 USD) corrected by Recalculate,
	 * then cancelled, reopened to completed (credits 5 USD afresh) and cancelled again:
	 * nets to the seed. A stale adjustment id would skew the second cancel — KWD claws
	 * nothing (customer keeps 5), INR over-claws the old +4.94.
	 */
	public function test_reopen_after_cancel_with_adjustment_nets_zero() {
		require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
		$this->settings( array( 'cashback_rule' => 'product' ) );
		$product = $this->product( 100, 5 );
		foreach ( array( 'KWD', 'INR' ) as $currency ) {
			$order = $this->make_order( $product, $currency );
			$user  = $order->get_customer_id();
			woo_wallet()->wallet->credit( $user, 100, 'seed', array( 'currency' => 'USD' ) );
			$wrong = woo_wallet()->wallet->credit( $user, 5, 'cashback 1.7.5', array( 'for' => 'cashback', 'currency' => $currency ) );
			$order->update_meta_data( '_general_cashback_transaction_id', array( $wrong ) );
			$order->save();
			$order->update_status( 'completed' );
			Woo_Wallet_Admin::instance()->recalculate_order_cashback( wc_get_order( $order->get_id() ) );
			$this->assertEqualsWithDelta( 105.0, $this->ledger( $user ), 0.01, "$currency recalculated" );

			wc_get_order( $order->get_id() )->update_status( 'cancelled' );
			$this->assertEqualsWithDelta( 100.0, $this->ledger( $user ), 0.01, "$currency cancel" );
			wc_get_order( $order->get_id() )->update_status( 'completed' );
			$this->assertEqualsWithDelta( 105.0, $this->ledger( $user ), 0.01, "$currency reopen" );
			wc_get_order( $order->get_id() )->update_status( 'cancelled' );
			$this->assertEqualsWithDelta( 100.0, $this->ledger( $user ), 0.01, "$currency second cancel" );
		}
	}
}
