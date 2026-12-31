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
	 * and leaves a "was busy" note (it used to read the total and claw unlocked,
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
		$this->assertNotEmpty( preg_grep( '/cashback of this order was busy/', $notes ) );

		// Following the note takes it back, once.
		foreach ( array( 1, 2 ) as $i ) {
			wc_get_order( $order->get_id() )->update_status( 'pending' );
			wc_get_order( $order->get_id() )->update_status( 'cancelled' );
			$this->assertEqualsWithDelta( 100.0, $this->ledger( $user ), 0.01, "Note followed, $i" );
		}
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

	/**
	 * What a concurrent request does while this one waits for the order lock: it has
	 * credited the wallet and saved its marker. Raw SQL, so this request's caches keep
	 * the copy they loaded before the wait. Fires once, on the first lock wait.
	 *
	 * @param int    $order_id Order id.
	 * @param string $key      Marker meta key.
	 * @param mixed  $value    Marker value.
	 */
	private function other_request_saves_marker_during_wait( $order_id, $key, $value ) {
		$done = false;
		add_filter(
			'woo_wallet_db_lock_timeout',
			function ( $timeout ) use ( &$done, $order_id, $key, $value ) {
				global $wpdb;
				if ( ! $done ) {
					$done = true;
					$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
					$wpdb->insert( // phpcs:ignore WordPress.DB
						$hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta,
						array(
							$hpos ? 'order_id' : 'post_id' => $order_id,
							'meta_key'                     => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
							'meta_value'                   => maybe_serialize( $value ), // phpcs:ignore WordPress.DB.SlowDBQuery
						)
					);
				}
				return $timeout;
			}
		);
	}

	/**
	 * F1: two paid-status requests for one top-up. The second must see the marker the
	 * first wrote while it waited, and credit nothing.
	 */
	public function test_topup_credit_sees_marker_written_while_waiting_for_lock() {
		foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
			$order = $this->make_order( get_wallet_rechargeable_product(), $currency );
			$user  = $order->get_customer_id();
			$this->other_request_saves_marker_during_wait( $order->get_id(), '_wc_wallet_purchase_credited', '1' );
			woo_wallet()->wallet->wallet_credit_purchase( $order->get_id() );
			remove_all_filters( 'woo_wallet_db_lock_timeout' );
			$this->assertEqualsWithDelta( 0.0, $this->ledger( $user ), 0.001, "$currency: credited by the other request" );

			// Control: without a concurrent request the same order type is credited.
			$order = $this->make_order( get_wallet_rechargeable_product(), $currency );
			woo_wallet()->wallet->wallet_credit_purchase( $order->get_id() );
			woo_wallet()->wallet->wallet_credit_purchase( $order->get_id() );
			$this->assertEqualsWithDelta( 100.0, $this->ledger( $order->get_customer_id() ), 0.01, "$currency: control, once" );
		}
	}

	/**
	 * F1, cashback: same race on wallet_cashback().
	 */
	public function test_cashback_credit_sees_marker_written_while_waiting_for_lock() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		$product = $this->product( 100, 5 );
		foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
			$order = $this->make_order( $product, $currency );
			$this->other_request_saves_marker_during_wait( $order->get_id(), '_general_cashback_transaction_id', array( 999999 ) );
			woo_wallet()->wallet->wallet_cashback( $order->get_id() );
			remove_all_filters( 'woo_wallet_db_lock_timeout' );
			$this->assertEqualsWithDelta( 0.0, $this->ledger( $order->get_customer_id() ), 0.001, $currency );
		}
	}

	/**
	 * The fee line with which the checkout charges a cashback coupon back.
	 *
	 * @param float $amount Order currency.
	 * @return WC_Order_Item_Fee
	 */
	private function coupon_charge( $amount ) {
		$fee = new WC_Order_Item_Fee();
		$fee->set_total( $amount );
		$fee->set_tax_status( 'none' );
		$fee->update_meta_data( '_wc_wallet_cashback_fee', '1' );
		return $fee;
	}

	/**
	 * A cashback coupon, created once per code.
	 *
	 * @param string $code   Coupon code.
	 * @param float  $amount Fixed cart amount.
	 */
	private function cashback_coupon( $code, $amount ) {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( $amount );
		$coupon->save();
		update_post_meta( $coupon->get_id(), '_is_coupon_cashback', 'yes' );
	}

	/**
	 * F2: Recalculate on an unchanged order with 5 USD general and 10 USD coupon cashback
	 * moves nothing, and never grants a coupon cashback the credit path withheld.
	 */
	public function test_recalculate_keeps_coupon_cashback() {
		require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
		$this->settings( array( 'cashback_rule' => 'product' ) );
		$this->cashback_coupon( 'f2cashback', 10 );
		$product = $this->product( 100, 5 );
		foreach ( array( 'USD' => 10.0, 'KWD' => 3.058, 'INR' => 830.0 ) as $currency => $ten_usd ) {
			foreach ( array( 15.0, 5.0 ) as $expected ) { // 5.0: coupon cashback withheld by the filter.
				$order = $this->make_order( $product, $currency );
				$user  = $order->get_customer_id();
				$item  = new WC_Order_Item_Coupon();
				$item->set_code( 'f2cashback' );
				$item->set_discount( $ten_usd );
				$order->add_item( $item );
				$order->add_item( $this->coupon_charge( $ten_usd ) );
				$order->save();
				if ( 5.0 === $expected ) {
					add_filter( 'process_woo_wallet_coupon_cashback', '__return_false' );
				}
				$order->update_status( 'completed' );
				remove_filter( 'process_woo_wallet_coupon_cashback', '__return_false' );
				$this->assertEqualsWithDelta( $expected, $this->ledger( $user ), 0.01, "$currency credited" );
				for ( $i = 1; $i <= 2; $i++ ) {
					Woo_Wallet_Admin::instance()->recalculate_order_cashback( wc_get_order( $order->get_id() ) );
					$this->assertEqualsWithDelta( $expected, $this->ledger( $user ), 0.01, "$currency recalculate $i" );
				}
			}
		}
	}

	/**
	 * F9: 417.30 INR is stored as 5.03 USD and reads back as 417.49 INR. The 0.19 INR
	 * residue is under one ledger unit: Recalculate writes no 0.00 row for it.
	 */
	public function test_recalculate_below_one_ledger_unit_writes_no_row() {
		global $wpdb;
		require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
		$this->settings( array( 'cashback_rule' => 'product', 'cashback_amount' => 5 ) );
		$order = $this->make_order( $this->product(), 'INR' );
		foreach ( $order->get_items() as $item ) {
			$item->set_subtotal( 8346 );
			$item->set_total( 8346 );
			$item->save();
		}
		$order = wc_get_order( $order->get_id() );
		$order->set_total( 8346 );
		$order->save();
		$order->update_status( 'completed' );
		$user = $order->get_customer_id();
		$this->assertEqualsWithDelta( 5.03, $this->ledger( $user ), 0.001 );
		$this->assertGreaterThan( 0.001, abs( 417.30 - get_total_order_cashback_amount( $order->get_id() ) ), 'There is a residue to ignore.' );

		Woo_Wallet_Admin::instance()->recalculate_order_cashback( wc_get_order( $order->get_id() ) );

		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d", $user ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * F3: a block checkout retried after a failed payment reuses the order and keeps our
	 * coupon-cashback line. The hook replaces it: one line, the total stays 100.
	 */
	public function test_store_api_retry_keeps_one_coupon_cashback_fee() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		if ( is_null( WC()->cart ) ) {
			WC()->initialize_cart();
		}
		$this->cashback_coupon( 'f3cashback', 10 );
		$product = $this->product( 100 );
		foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
			self::$active = $currency;
			$user         = self::factory()->user->create( array( 'role' => 'customer' ) );
			wp_set_current_user( $user );
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->cart->apply_coupon( 'f3cashback' );
			WC()->cart->calculate_totals();
			$order = $this->make_order( $product, $currency, $user );
			foreach ( $order->get_items() as $item ) {
				$item->set_subtotal( 100 );
				$item->set_total( 90 );
				$item->save();
			}
			$other = new WC_Order_Item_Fee(); // Another plugin's fee must survive.
			$other->set_name( 'Handling' );
			$other->set_total( 7 );
			$order = wc_get_order( $order->get_id() );
			$order->add_item( $other );
			$order->save();
			for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
				do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $order->get_id() ) );
				$fresh = wc_get_order( $order->get_id() );
				$this->assertCount( 2, $fresh->get_fees(), "$currency attempt $attempt" );
				$this->assertEqualsWithDelta( 107.0, (float) $fresh->get_total(), 0.001, "$currency attempt $attempt" );
			}
		}
		WC()->cart->remove_coupons();
	}

	/**
	 * F10: `order-pay` in the classic checkout URL is customer input. It must not switch
	 * off the cart snapshot.
	 */
	public function test_classic_checkout_ignores_order_pay_query_var() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		if ( is_null( WC()->cart ) ) {
			WC()->initialize_cart();
		}
		$product = $this->product( 100, 5 );
		foreach ( array( 'USD' => 5.0, 'KWD' => 1.529, 'INR' => 415.0 ) as $currency => $expected ) {
			self::$active = $currency;
			$user         = self::factory()->user->create( array( 'role' => 'customer' ) );
			wp_set_current_user( $user );
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->cart->calculate_totals();
			$order = $this->make_order( $product, $currency, $user );
			set_query_var( 'order-pay', 1 );
			try {
				do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
			} finally {
				set_query_var( 'order-pay', '' );
			}
			$this->assertEqualsWithDelta( $expected, (float) wc_get_order( $order->get_id() )->get_meta( '_wallet_cashback' ), 0.0001, $currency );
		}
	}

	/**
	 * N2: the re-read under a lock must not come from any cache: neither the order's meta
	 * nor its own fields. WOO_WALLET_TEST_HPOS=1 repeats this with HPOS data caching on.
	 */
	public function test_get_order_for_update_bypasses_hpos_datastore_cache() {
		global $wpdb;
		$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$this->assertSame( (bool) getenv( 'WOO_WALLET_TEST_HPOS' ), $hpos, 'The suite runs on the storage it was asked for.' );
		foreach ( array( false, true ) as $row_evicted ) {
			$order = $this->make_order( $this->product(), 'INR' );
			$id    = $order->get_id();
			$order->set_transaction_id( 'before' );
			$order->save();
			wc_get_order( $id )->get_meta( 'marker' ); // Every cache holds the old copy.
			if ( $hpos ) {
				$wpdb->update( $wpdb->prefix . 'wc_orders', array( 'transaction_id' => 'after' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
				$wpdb->insert( $wpdb->prefix . 'wc_orders_meta', array( 'order_id' => $id, 'meta_key' => 'marker', 'meta_value' => 'set' ) ); // phpcs:ignore WordPress.DB
				if ( $row_evicted ) { // WooCommerce's own clear then leaves the stale meta behind.
					wc_get_container()->get( \Automattic\WooCommerce\Caching\WPCacheEngine::class )->delete_cached_object( (string) $id, 'orders_data' );
				}
			} else {
				$wpdb->update( $wpdb->postmeta, array( 'meta_value' => 'after' ), array( 'post_id' => $id, 'meta_key' => '_transaction_id' ) ); // phpcs:ignore WordPress.DB
				$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => 'marker', 'meta_value' => 'set' ) ); // phpcs:ignore WordPress.DB
			}
			$fresh = WOO_Wallet_Helper::get_order_for_update( $id );
			$this->assertSame( 'set', $fresh->get_meta( 'marker' ) );
			$this->assertSame( 'after', $fresh->get_transaction_id() );
		}
	}

	/**
	 * N1: "Pay for order" submitted twice. The other request paid while this one waited for
	 * the order lock: this one debits nothing. Either way the order is debited exactly once.
	 */
	public function test_wallet_gateway_debits_once_when_other_request_paid_while_waiting() {
		global $wpdb;
		foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
			foreach ( array( true, false ) as $paid_meanwhile ) {
				$order = $this->make_order( $this->product(), $currency ); // 100 USD.
				$user  = $order->get_customer_id();
				$id    = $order->get_id();
				$order->set_payment_method( 'wallet' );
				$order->set_transaction_id( '' );
				$order->save();
				woo_wallet()->wallet->credit( $user, 300, 'seed', array( 'currency' => 'USD' ) );
				$done = ! $paid_meanwhile;
				add_filter(
					'woo_wallet_db_lock_timeout',
					function ( $timeout ) use ( &$done, $id, $user, $currency, $wpdb ) {
						if ( ! $done ) {
							$done = true;
							$txn  = woo_wallet()->wallet->debit( $user, wc_get_order( $id )->get_total(), 'other request', array( 'currency' => $currency ) );
							update_wallet_transaction_meta( $txn, '_order_payment_order_id', $id, $user );
							if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
								$wpdb->update( $wpdb->prefix . 'wc_orders', array( 'transaction_id' => $txn ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
							} else {
								$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => '_transaction_id' ) ); // phpcs:ignore WordPress.DB
								$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => '_transaction_id', 'meta_value' => $txn ) ); // phpcs:ignore WordPress.DB
							}
						}
						return $timeout;
					}
				);
				do_action( 'woocommerce_pre_payment_complete', $id, '' );
				do_action( 'woocommerce_pre_payment_complete', $id, '' );
				remove_all_filters( 'woo_wallet_db_lock_timeout' );
				$this->assertEqualsWithDelta( 200.0, $this->ledger( $user ), 0.01, $currency );
			}
		}
	}

	/**
	 * N1: a listener that throws after the debit must not lose the proof of payment.
	 */
	public function test_wallet_gateway_keeps_transaction_id_when_listener_throws() {
		$order = $this->make_order( $this->product(), 'INR' );
		$order->set_payment_method( 'wallet' );
		$order->save();
		$user = $order->get_customer_id();
		woo_wallet()->wallet->credit( $user, 300, 'seed', array( 'currency' => 'USD' ) );
		$boom = function () {
			throw new Exception( 'listener' );
		};
		add_action( 'woo_wallet_payment_processed', $boom );
		wc_get_order( $order->get_id() )->payment_complete();
		remove_action( 'woo_wallet_payment_processed', $boom );
		wc_get_order( $order->get_id() )->payment_complete();
		$this->assertEqualsWithDelta( 200.0, $this->ledger( $user ), 0.01, 'Debited once, the retry completes the order.' );
		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
	}

	/**
	 * N4: the cashback coupon is taken off a credited order. Recalculate moves nothing,
	 * whatever the checkout stored (tax-inclusive 12.10, or nothing), filters included.
	 */
	public function test_recalculate_after_coupon_removed_moves_nothing() {
		require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
		$this->settings( array( 'cashback_rule' => 'product' ) );
		$this->cashback_coupon( 'n4cashback', 10 );
		$product = $this->product( 100, 5 );
		$double  = function ( $amount ) {
			return $amount * 2;
		};
		foreach ( array( 'USD' => 10.0, 'KWD' => 3.058, 'INR' => 830.0 ) as $currency => $ten_usd ) {
			foreach ( array( 0, 1.21 ) as $stored ) {
				foreach ( array( false, true ) as $filtered ) {
					$order = $this->make_order( $product, $currency );
					$user  = $order->get_customer_id();
					$item  = new WC_Order_Item_Coupon();
					$item->set_code( 'n4cashback' );
					$item->set_discount( $ten_usd );
					$order->add_item( $item );
					$order->add_item( $this->coupon_charge( $ten_usd ) );
					if ( $stored ) {
						$order->update_meta_data( '_coupon_cashback_amount', $ten_usd * $stored );
					}
					$order->save();
					if ( $filtered ) {
						add_filter( 'woo_wallet_coupon_cashback_amount', $double );
					}
					$order->update_status( 'completed' );
					$expected = $filtered ? 25.0 : 15.0;
					$this->assertEqualsWithDelta( $expected, $this->ledger( $user ), 0.01, "$currency credited" );
					$order = wc_get_order( $order->get_id() );
					foreach ( $order->get_coupons() as $item_id => $coupon ) {
						$order->remove_item( $item_id );
					}
					$order->save();
					Woo_Wallet_Admin::instance()->recalculate_order_cashback( wc_get_order( $order->get_id() ) );
					remove_filter( 'woo_wallet_coupon_cashback_amount', $double );
					$this->assertEqualsWithDelta( $expected, $this->ledger( $user ), 0.01, "$currency stored x$stored" );
				}
			}
		}
	}

	/**
	 * N5: the retry no longer has the cashback coupon. Its fee line and stored amount go too.
	 */
	public function test_store_api_retry_without_cashback_coupon_drops_fee() {
		$this->settings( array( 'cashback_rule' => 'product' ) );
		if ( is_null( WC()->cart ) ) {
			WC()->initialize_cart();
		}
		$this->cashback_coupon( 'n5cashback', 10 );
		$product = $this->product( 100 );
		foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
			self::$active = $currency;
			$user         = self::factory()->user->create( array( 'role' => 'customer' ) );
			wp_set_current_user( $user );
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->cart->apply_coupon( 'n5cashback' );
			WC()->cart->calculate_totals();
			$order = $this->make_order( $product, $currency, $user );
			foreach ( $order->get_items() as $item ) {
				$item->set_subtotal( 100 );
				$item->set_total( 90 );
				$item->save();
			}
			do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $order->get_id() ) );
			$this->assertEqualsWithDelta( 100.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001, $currency );
			WC()->cart->remove_coupons();
			WC()->cart->calculate_totals();

			do_action( 'woocommerce_store_api_checkout_order_processed', wc_get_order( $order->get_id() ) );

			$fresh = wc_get_order( $order->get_id() );
			$this->assertCount( 0, $fresh->get_fees(), $currency );
			$this->assertEqualsWithDelta( 90.0, (float) $fresh->get_total(), 0.001, $currency );
			$this->assertSame( '', $fresh->get_meta( '_coupon_cashback_amount' ), $currency );
		}
	}

	/**
	 * N7: the order still carries the id of another gateway's failed attempt, or of a wallet
	 * debit made for another order or by another customer. Paying by wallet must debit it, once.
	 * A debit from before 1.7.6, not linked to an order, still counts as paid.
	 */
	public function test_wallet_gateway_debits_when_order_has_foreign_transaction_id() {
		$other = self::factory()->user->create( array( 'role' => 'customer' ) );
		woo_wallet()->wallet->credit( $other, 50, 'seed', array( 'currency' => 'USD' ) );
		$others_debit = woo_wallet()->wallet->debit( $other, 10, 'theirs', array( 'currency' => 'USD' ) );
		foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
			foreach ( array( 'ch_3Failed', '60123456789', '4E12', 'theirs', 'other order', 'legacy' ) as $case ) {
				$order = $this->make_order( $this->product(), $currency ); // 100 USD.
				$user  = $order->get_customer_id();
				woo_wallet()->wallet->credit( $user, 300, 'seed', array( 'currency' => 'USD' ) );
				$txn = $case;
				if ( 'theirs' === $case ) {
					$txn = $others_debit;
				} elseif ( 'other order' === $case || 'legacy' === $case ) {
					$txn = woo_wallet()->wallet->debit( $user, 100, $case, array( 'currency' => 'USD' ) );
					if ( 'other order' === $case ) {
						update_wallet_transaction_meta( $txn, '_order_payment_order_id', $order->get_id() + 1000000, $user );
					}
				}
				$order->set_payment_method( 'wallet' );
				$order->set_transaction_id( $txn );
				$order->set_status( 'failed' );
				$order->save();

				wc_get_order( $order->get_id() )->payment_complete();
				do_action( 'woocommerce_pre_payment_complete', $order->get_id(), '' );

				$this->assertEqualsWithDelta( 'other order' === $case ? 100.0 : 200.0, $this->ledger( $user ), 0.01, "$currency $case" );
				$this->assertTrue( wc_get_order( $order->get_id() )->is_paid(), "$currency $case" );
			}
		}
	}

	/**
	 * A logged-in customer pays a guest order (customer 0) by wallet. The debit is the payer's,
	 * so a second submit must recognise it by its order, and take nothing. An id left by
	 * another gateway is still no proof of payment.
	 */
	public function test_guest_order_paid_by_wallet_is_debited_once() {
		$bystander = self::factory()->user->create( array( 'role' => 'customer' ) );
		woo_wallet()->wallet->credit( $bystander, 300, 'seed', array( 'currency' => 'USD' ) );
		foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
			foreach ( array( '', 'ch_3Failed', '60123456789' ) as $old_id ) {
				$payer = self::factory()->user->create( array( 'role' => 'customer' ) );
				woo_wallet()->wallet->credit( $payer, 300, 'seed', array( 'currency' => 'USD' ) );
				$order = $this->make_order( $this->product(), $currency ); // 100 USD.
				$order->set_customer_id( 0 );
				$order->set_payment_method( 'wallet' );
				$order->set_transaction_id( $old_id );
				$order->set_status( 'pending' );
				$order->save();
				wp_set_current_user( $payer );
				woo_wallet()->wallet->get_wallet_balance( $bystander, 'edit' ); // The last user the wallet object handled.

				do_action( 'woocommerce_pre_payment_complete', $order->get_id(), '' );
				do_action( 'woocommerce_pre_payment_complete', $order->get_id(), '' );

				$this->assertEqualsWithDelta( 200.0, $this->ledger( $payer ), 0.01, "$currency '$old_id'" );
				$this->assertEqualsWithDelta( 300.0, $this->ledger( $bystander ), 0.01, "$currency '$old_id'" );
			}
		}
	}

	/**
	 * Product and category rules, percent and fixed: product fixed, category fixed, credit settings.
	 *
	 * @return array
	 */
	public function provide_free_line_setups() {
		return array(
			'product 10%'            => array( array( 'cashback_rule' => 'product', 'cashback_amount' => 10 ), 0, 0 ),
			'product fixed 5'        => array( array( 'cashback_rule' => 'product' ), 5, 0 ),
			'product rule, global 5' => array( array( 'cashback_rule' => 'product', 'cashback_type' => 'fixed', 'cashback_amount' => 5 ), 0, 0 ),
			'category 10%'           => array( array( 'cashback_rule' => 'product_cat', 'cashback_amount' => 10 ), 0, 0 ),
			'category fixed 5'       => array( array( 'cashback_rule' => 'product_cat' ), 0, 5 ),
			'per item, 10%'          => array( array( 'cashback_rule' => 'product', 'cashback_amount' => 10, 'max_cashback_scope' => 'per_item' ), 0, 0 ),
		);
	}

	/**
	 * A line given away for 0 earns nothing. It earned cashback on the product's normal price,
	 * read in the active currency and credited as the order currency (N-A).
	 *
	 * @dataProvider provide_free_line_setups
	 * @param array $settings      Credit settings.
	 * @param float $product_fixed Fixed product cashback.
	 * @param float $term_fixed    Fixed category cashback.
	 */
	public function test_free_order_line_earns_nothing( $settings, $product_fixed, $term_fixed ) {
		$this->settings( $settings );
		$gift = $this->product( 100, $product_fixed, $term_fixed );
		foreach ( array( 'USD', 'KWD', 'INR' ) as $currency ) {
			foreach ( array( 'USD', 'KWD', 'INR' ) as $active ) {
				self::$active = 'USD';
				$paid_only    = $this->make_order( $gift, $currency );
				$with_gift    = $this->make_order( $gift, $currency );
				$free_only    = $this->make_order( $gift, $currency );
				foreach ( $free_only->get_items() as $item ) {
					$item->set_subtotal( 0 );
					$item->set_total( 0 );
					$item->save();
				}
				$item = new WC_Order_Item_Product();
				$item->set_product( $gift );
				$item->set_quantity( 2 );
				$item->set_subtotal( 0 );
				$item->set_total( 0 );
				$with_gift->add_item( $item );
				$with_gift->save();
				self::$active = $active;
				foreach ( array( $paid_only, $with_gift, $free_only ) as $order ) {
					wc_get_order( $order->get_id() )->update_status( 'completed' );
				}
				$label = "order $currency, active $active";
				$this->assertGreaterThan( 4.9, $this->ledger( $paid_only->get_customer_id() ), $label );
				$this->assertEqualsWithDelta( $this->ledger( $paid_only->get_customer_id() ), $this->ledger( $with_gift->get_customer_id() ), 0.001, $label );
				$this->assertEqualsWithDelta( 0.0, $this->ledger( $free_only->get_customer_id() ), 0.001, $label );
			}
		}
	}

	/**
	 * The cart shows what the order will earn: nothing for a line another plugin set to 0.
	 *
	 * @dataProvider provide_free_line_setups
	 * @param array $settings      Credit settings.
	 * @param float $product_fixed Fixed product cashback.
	 * @param float $term_fixed    Fixed category cashback.
	 */
	public function test_free_cart_line_earns_nothing( $settings, $product_fixed, $term_fixed ) {
		$this->settings( $settings );
		$gift = $this->product( 100, $product_fixed, $term_fixed );
		if ( ! WC()->cart ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		$free = static function ( $cart ) {
			foreach ( $cart->get_cart() as $line ) {
				$line['data']->set_price( 0 );
			}
		};
		add_action( 'woocommerce_before_calculate_totals', $free );
		WC()->cart->add_to_cart( $gift->get_id(), 1 );
		WC()->cart->calculate_totals();
		remove_action( 'woocommerce_before_calculate_totals', $free );
		$this->assertCount( 1, WC()->cart->get_cart() );
		$this->assertEqualsWithDelta( 0.0, (float) woo_wallet()->cashback->calculate_cashback(), 0.001 );
	}

	/**
	 * Product pages ask without a price and still get the product's own.
	 */
	public function test_product_page_cashback_uses_the_product_price() {
		$this->settings( array( 'cashback_amount' => 10 ) );
		$product = $this->product( 100 );
		$this->assertEqualsWithDelta( 10.0, Woo_Wallet_Cashback::get_product_cashback_amount( $product ), 0.001 );
		$this->assertEqualsWithDelta( 10.0, Woo_Wallet_Cashback::get_product_category_wise_cashback_amount( $product ), 0.001 );
	}

	/**
	 * A small unit price is not a free line, and the session's decimals do not size the cashback.
	 *
	 * @dataProvider provide_small_unit_prices
	 * @param string $rule     Cashback rule.
	 * @param int    $decimals Price decimals of the session.
	 * @param float  $unit     Unit price, USD.
	 * @param int    $qty      Quantity.
	 * @param float  $expected Cashback at 10%, USD.
	 */
	public function test_small_unit_price_is_not_free( $rule, $decimals, $unit, $qty, $expected ) {
		$this->settings( array( 'cashback_rule' => $rule, 'cashback_amount' => 10 ) );
		$order = $this->make_order( $this->product( $unit ), 'USD' );
		foreach ( $order->get_items() as $item ) {
			$item->set_quantity( $qty );
			$item->set_subtotal( $unit * $qty );
			$item->set_total( $unit * $qty );
			$item->save();
		}
		$session = static function () use ( $decimals ) {
			return $decimals;
		};
		add_filter( 'wc_get_price_decimals', $session );
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		remove_filter( 'wc_get_price_decimals', $session );
		$this->assertEqualsWithDelta( $expected, $this->ledger( $order->get_customer_id() ), 0.001 );
	}

	/**
	 * Rule, session decimals, unit price, quantity, cashback.
	 *
	 * @return array
	 */
	public function provide_small_unit_prices() {
		$cases = array();
		foreach ( array( 'product', 'product_cat' ) as $rule ) {
			$cases[ "$rule, 1000 x 0.004" ]          = array( $rule, 2, 0.004, 1000, 0.4 );
			$cases[ "$rule, 100 x 0.40, 0 decimals" ] = array( $rule, 0, 0.4, 100, 4.0 );
			$cases[ "$rule, 100 x 0.60, 0 decimals" ] = array( $rule, 0, 0.6, 100, 6.0 );
		}
		return $cases;
	}

	/**
	 * The product of an order line was deleted: no cashback for it, and no fatal error.
	 */
	public function test_category_cashback_with_a_deleted_product() {
		$this->settings( array( 'cashback_rule' => 'product_cat', 'cashback_amount' => 10 ) );
		$product = $this->product( 100 );
		$order   = $this->make_order( $product, 'USD' );
		$product->delete( true );
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$this->assertEqualsWithDelta( 0.0, $this->ledger( $order->get_customer_id() ), 0.001 );
	}
}
