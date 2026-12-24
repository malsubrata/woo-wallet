<?php
/**
 * 1.7.7: the wallet share a payment was started with cannot be dropped afterwards.
 *
 * WooCommerce rebuilds the fee lines of a pending order (Store API checkout GET, a resumed
 * checkout). A gateway payment opened for "total less wallet share" can still complete after
 * that, so the order must be held when its share is now lower. And no gateway may be called
 * while the share has not been taken.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Wallet::woocommerce_order_processed
 * @covers Woo_Wallet_Wallet::debit_partial_payment_before_order_pay
 * @covers Woo_Wallet_Wallet::verify_partial_payment_on_paid_status
 * @covers Woo_Wallet_Wallet::hold_underpaid_partial_payment_status
 */
class Test_Partial_Payment_Started_Share extends WP_UnitTestCase {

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
	 * Customer with 200 USD, USD base, test FX provider.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		delete_option( '_wallet_settings_general' );
		self::$active = 'USD';
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-started';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Partial_Payment_Started_Share::$active;
				}
				public function get_rate( $from, $to ) {
					$r = Test_Partial_Payment_Started_Share::$rates;
					return isset( $r[ $from ], $r[ $to ] ) ? $r[ $to ] / $r[ $from ] : null;
				}
			},
			1
		);
		$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed', array( 'currency' => 'USD' ) );
	}

	/**
	 * Unregister the provider and settings.
	 */
	public function tear_down() {
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-started' );
		delete_option( '_wallet_settings_general' );
		parent::tear_down();
	}

	/**
	 * Take the wallet share at the paid status.
	 */
	private function debit_on_paid() {
		update_option( '_wallet_settings_general', array( 'partial_payment_debit_on' => 'payment_complete' ) );
	}

	/**
	 * Raw ledger SUM for the customer.
	 *
	 * @return float
	 */
	private function raw() {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Order with a "Via wallet" fee.
	 *
	 * @param float  $fee      wallet amount.
	 * @param string $currency order currency.
	 * @return int
	 */
	private function make_order( $fee, $currency = 'USD' ) {
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$order->save();
		$this->set_fee( $order->get_id(), $fee );
		return $order->get_id();
	}

	/**
	 * Rebuild the fee line the way WC does when it resumes an order.
	 *
	 * @param int         $order_id order id.
	 * @param float       $fee      wallet amount, 0 = none.
	 * @param string|null $currency new order currency.
	 */
	private function set_fee( $order_id, $fee, $currency = null ) {
		$order = wc_get_order( $order_id );
		$order->remove_order_items( 'fee' );
		if ( $currency ) {
			$order->set_currency( $currency );
		}
		if ( $fee > 0 ) {
			$item = new WC_Order_Item_Fee();
			$item->set_name( 'Via wallet' );
			$item->set_total( -1 * $fee );
			$item->set_total_tax( 0 );
			$order->add_item( $item );
		}
		$order->save();
	}

	/**
	 * Start a payment on a route.
	 *
	 * @param string $route    checkout|order_pay.
	 * @param int    $order_id order id.
	 * @return string Error that stops it, '' = the gateway is called.
	 */
	private function start( $route, $order_id ) {
		if ( 'checkout' === $route ) {
			try {
				woo_wallet()->wallet->woocommerce_order_processed( $order_id );
			} catch ( Exception $e ) {
				return $e->getMessage();
			}
			return '';
		}
		wc_load_cart();
		wc_clear_notices();
		do_action( 'woocommerce_before_pay_action', wc_get_order( $order_id ) );
		$errors = wc_get_notices( 'error' );
		wc_clear_notices();
		return $errors ? $errors[0]['notice'] : '';
	}

	/**
	 * Fresh status.
	 *
	 * @param int $order_id order id.
	 * @return string
	 */
	private function status( $order_id ) {
		return wc_get_order( $order_id )->get_status();
	}

	/**
	 * Route x currency (code, wallet fee, base value).
	 *
	 * @return array
	 */
	public function routes_and_currencies() {
		$cases = array();
		foreach ( array( 'checkout', 'order_pay' ) as $route ) {
			$cases[ "$route base" ]     = array( $route, 'USD', 80.0, 80.0 );
			$cases[ "$route stronger" ] = array( $route, 'KWD', 30.58, 100.0 );
			$cases[ "$route weaker" ]   = array( $route, 'INR', 8300.0, 100.0 );
		}
		return $cases;
	}

	/**
	 * F1: payment_complete mode, share dropped or lowered while a payment is open.
	 *
	 * @dataProvider routes_and_currencies
	 * @param string $route    route.
	 * @param string $currency order currency.
	 * @param float  $fee      wallet fee.
	 */
	public function test_share_lowered_after_payment_started_is_held( $route, $currency, $fee ) {
		$this->debit_on_paid();
		self::$active = 'USD' === $currency ? 'KWD' : 'USD';
		foreach ( array( 0, $fee / 2 ) as $lowered ) {
			$id = $this->make_order( $fee, $currency );
			$this->assertSame( '', $this->start( $route, $id ) );
			$this->set_fee( $id, $lowered );
			wc_get_order( $id )->payment_complete( 'ch_old' );
			$this->assertSame( 'on-hold', $this->status( $id ) );
			wc_get_order( $id )->payment_complete( 'ch_old' ); // Webhook replay.
			$this->assertSame( 'on-hold', $this->status( $id ) );
			$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );

			$cod = $this->make_order( $fee, $currency );
			$this->start( $route, $cod );
			$this->set_fee( $cod, $lowered );
			$this->assertSame( 'on-hold', apply_filters( 'woocommerce_cod_process_payment_order_status', 'processing', wc_get_order( $cod ) ) );
		}
		$direct = $this->make_order( $fee, $currency );
		$this->start( $route, $direct );
		$this->set_fee( $direct, 0 );
		wc_get_order( $direct )->update_status( 'processing' ); // Gateway setting the status itself.
		$this->assertSame( 'on-hold', $this->status( $direct ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Unchanged, raised or never-started shares are accepted and debited as before.
	 *
	 * @dataProvider routes_and_currencies
	 * @param string $route    route.
	 * @param string $currency order currency.
	 * @param float  $fee      wallet fee.
	 * @param float  $base     its base value.
	 */
	public function test_unchanged_and_raised_shares_are_accepted( $route, $currency, $fee, $base ) {
		$this->debit_on_paid();
		self::$active = 'USD' === $currency ? 'KWD' : 'USD';
		$id           = $this->make_order( $fee / 2, $currency );
		$this->start( $route, $id );
		$this->set_fee( $id, $fee );
		$this->start( $route, $id );
		$this->start( $route, $id );
		wc_get_order( $id )->payment_complete( 'ch_1' );
		$this->assertContains( $this->status( $id ), array( 'processing', 'completed' ) );
		$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001 );

		$none = $this->make_order( 0, $currency );
		$this->start( $route, $none );
		wc_get_order( $none )->payment_complete( 'ch_2' );
		$this->assertContains( $this->status( $none ), array( 'processing', 'completed' ) );
	}

	/**
	 * A later, lower start must not replace the higher one; a currency switch does not escape it.
	 */
	public function test_second_start_or_currency_switch_does_not_hide_the_first_share() {
		$this->debit_on_paid();
		$id = $this->make_order( 80 );
		$this->start( 'checkout', $id );
		$this->set_fee( $id, 40 );
		$this->start( 'checkout', $id );
		wc_get_order( $id )->payment_complete( 'ch_old' );
		$this->assertSame( 'on-hold', $this->status( $id ) );

		$id = $this->make_order( 80 );
		$this->start( 'checkout', $id );
		$this->set_fee( $id, 100, 'INR' ); // 100 INR is a higher number but a far lower share.
		$this->start( 'checkout', $id );
		wc_get_order( $id )->payment_complete( 'ch_old' );
		$this->assertSame( 'on-hold', $this->status( $id ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * An admin can release a held order; it stays released, and says why it was held.
	 */
	public function test_admin_release_and_note() {
		$this->debit_on_paid();
		$id = $this->make_order( 80 );
		$this->start( 'checkout', $id );
		$this->set_fee( $id, 0 );
		wc_get_order( $id )->payment_complete( 'ch_old' );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );
		$this->assertCount( 1, preg_grep( '/80 USD.*Check the amount received/', $notes ) );

		wc_get_order( $id )->update_status( 'processing', '', true );
		$this->assertSame( 'processing', $this->status( $id ) );
		wc_get_order( $id )->update_status( 'completed' );
		$this->assertSame( 'completed', $this->status( $id ) );
	}

	/**
	 * Bank transfer goes straight to on-hold: the admin is told before accepting it.
	 */
	public function test_on_hold_order_with_lowered_share_is_noted() {
		$this->debit_on_paid();
		$id = $this->make_order( 80 );
		$this->start( 'checkout', $id );
		$this->set_fee( $id, 0 );
		wc_get_order( $id )->update_status( 'on-hold' );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );
		$this->assertCount( 1, preg_grep( '/80 USD.*Check the amount received/', $notes ) );
	}

	/**
	 * Once accepted, a merchant's later edit does not pull the order back.
	 */
	public function test_accepted_order_is_not_held_after_a_later_edit() {
		$id = $this->make_order( 80 );
		$this->start( 'checkout', $id );
		wc_get_order( $id )->update_status( 'processing' );
		$order = wc_get_order( $id );
		woo_wallet()->wallet->mark_partial_payment_refunded( $order ); // The refund button's claim.
		$order->delete_meta_data( '_partial_pay_through_wallet_compleate' );
		$order->save();
		$this->set_fee( $id, 0 );
		wc_get_order( $id )->update_status( 'completed' );
		$this->assertSame( 'completed', $this->status( $id ) );
	}

	/**
	 * Order meta copied to another order (renewal, duplicate) does not hold that order.
	 */
	public function test_copied_meta_does_not_hold_another_order() {
		$this->debit_on_paid();
		$id = $this->make_order( 80 );
		$this->start( 'checkout', $id );
		$copy = wc_get_order( $this->make_order( 0 ) );
		foreach ( wc_get_order( $id )->get_meta_data() as $meta ) {
			$copy->add_meta_data( $meta->key, $meta->value );
		}
		$copy->save();
		wc_get_order( $copy->get_id() )->payment_complete( 'ch_1' );
		$this->assertContains( $this->status( $copy->get_id() ), array( 'processing', 'completed' ) );
	}

	/**
	 * M1: default mode, share given back on the unpaid order, by refund or by deleting the
	 * debit, then dropped while the first payment is open.
	 */
	public function test_share_returned_while_unpaid_then_dropped_is_held() {
		$refunded = $this->make_order( 80 );
		$this->start( 'checkout', $refunded );
		$order = wc_get_order( $refunded );
		woo_wallet()->wallet->mark_partial_payment_refunded( $order );
		$order->delete_meta_data( '_partial_pay_through_wallet_compleate' );
		$order->save();
		$this->set_fee( $refunded, 0 );
		wc_get_order( $refunded )->payment_complete( 'ch_old' );
		$this->assertSame( 'on-hold', $this->status( $refunded ) );

		$deleted = $this->make_order( 80 );
		$this->start( 'checkout', $deleted );
		woo_wallet()->wallet->delete_transaction( absint( wc_get_order( $deleted )->get_meta( '_partial_pay_through_wallet_compleate' ) ) );
		$this->set_fee( $deleted, 0 );
		wc_get_order( $deleted )->payment_complete( 'ch_old' );
		$this->assertSame( 'on-hold', $this->status( $deleted ) );
	}

	/**
	 * F2: a refused debit stops the payment and leaves the order payable: retried after a
	 * top-up, or paid in full without the wallet, neither is held.
	 *
	 * @dataProvider routes_and_currencies
	 * @param string $route    route.
	 * @param string $currency order currency.
	 * @param float  $fee      wallet fee.
	 * @param float  $base     its base value.
	 */
	public function test_refused_debit_stops_the_payment_and_stays_payable( $route, $currency, $fee, $base ) {
		self::$active = 'USD' === $currency ? 'KWD' : 'USD';
		woo_wallet()->wallet->debit( $this->user_id, 195, 'moved away', array( 'currency' => 'USD' ) );
		$retry = $this->make_order( $fee, $currency );
		$full  = $this->make_order( $fee, $currency );
		foreach ( array( $retry, $full ) as $id ) {
			$this->assertNotSame( '', $this->start( $route, $id ) );
			$this->assertSame( 'pending', $this->status( $id ) );
		}
		$this->assertEqualsWithDelta( 5.0, $this->raw(), 0.001 );

		$this->set_fee( $full, 0 );
		$this->assertSame( '', $this->start( $route, $full ) );
		wc_get_order( $full )->payment_complete( 'ch_1' );
		$this->assertContains( $this->status( $full ), array( 'processing', 'completed' ) );

		woo_wallet()->wallet->credit( $this->user_id, 195, 'top-up', array( 'currency' => 'USD' ) );
		$this->assertSame( '', $this->start( $route, $retry ) );
		wc_get_order( $retry )->payment_complete( 'ch_2' );
		$this->assertContains( $this->status( $retry ), array( 'processing', 'completed' ) );
		$this->assertEqualsWithDelta( 200.0 - $base, $this->raw(), 0.001 );
	}

	/**
	 * Raised share whose new debit is refused, then dropped: the first payment is still short.
	 */
	public function test_refused_raise_then_dropped_share_is_held() {
		$id = $this->make_order( 50 );
		$this->assertSame( '', $this->start( 'checkout', $id ) );
		$this->set_fee( $id, 300 );
		$this->assertNotSame( '', $this->start( 'checkout', $id ) );
		$this->set_fee( $id, 0 );
		wc_get_order( $id )->payment_complete( 'ch_old' );
		$this->assertSame( 'on-hold', $this->status( $id ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Another request is changing the order (a checkout GET rebuilding its fees): no payment
	 * starts, nothing is taken, in either debit mode.
	 */
	public function test_payment_does_not_start_while_another_request_holds_the_order() {
		if ( ! method_exists( \Automattic\WooCommerce\StoreApi\Utilities\OrderController::class, 'lock_order' ) ) {
			$this->markTestSkipped( 'WooCommerce without order locks.' );
		}
		add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		foreach ( array( 'order_created', 'payment_complete' ) as $mode ) {
			update_option( '_wallet_settings_general', array( 'partial_payment_debit_on' => $mode ) );
			foreach ( array( 'checkout', 'order_pay' ) as $route ) {
				$id     = $this->make_order( 80 );
				$prefix = ( new ReflectionClassConstant( \Automattic\WooCommerce\StoreApi\Utilities\OrderController::class, 'ORDER_LOCK_OPTION_PREFIX' ) )->getValue();
				add_option( $prefix . $id, number_format( microtime( true ) + 60, 6, '.', '' ), '', false );
				$this->assertNotSame( '', $this->start( $route, $id ), "$mode $route" );
				$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
				delete_option( $prefix . $id );
				$this->assertSame( '', $this->start( $route, $id ), "$mode $route retry" );
				wc_get_order( $id )->update_status( 'cancelled' );
				$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
			}
		}
		remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
	}

	/**
	 * Classic checkout refused: the last unit is free again, the order is resumed by the next
	 * click, and the page is told to refresh its totals.
	 */
	public function test_refused_classic_checkout_releases_stock_and_can_be_retried() {
		wc_load_cart();
		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( 'woocommerce_hold_stock_minutes', '60' );
		$product = new WC_Product_Simple();
		$product->set_name( 'Last one' );
		$product->set_regular_price( 100 );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1 );
		$product->save();
		$id    = $this->make_order( 300 ); // More than the balance: refused.
		$order = wc_get_order( $id );
		$order->add_product( $product, 1 );
		$order->save();
		wc_reserve_stock_for_order( $order );
		$this->assertEquals( 1, wc_get_held_stock_quantity( $product ), 'Premise: the unit is held.' );

		$this->assertNotSame( '', $this->start( 'checkout', $id ) );
		$this->assertEquals( 0, wc_get_held_stock_quantity( $product ) );
		$this->assertSame( $id, WC()->session->get( 'order_awaiting_payment' ) );
		$this->assertTrue( isset( WC()->session->refresh_totals ) );
		WC()->session->set( 'order_awaiting_payment', null );
		unset( WC()->session->refresh_totals );
	}

	/**
	 * Released or accepted once is not released for a later payment of the reopened order.
	 */
	public function test_reopened_order_is_checked_again() {
		$this->debit_on_paid();
		$id = $this->make_order( 80 );
		$this->start( 'checkout', $id );
		$this->set_fee( $id, 0 );
		wc_get_order( $id )->payment_complete( 'ch_old' );
		wc_get_order( $id )->update_status( 'processing', '', true ); // Admin release.
		wc_get_order( $id )->update_status( 'pending', '', true );
		$this->set_fee( $id, 80 );
		$this->start( 'checkout', $id );
		$this->set_fee( $id, 0 );
		wc_get_order( $id )->payment_complete( 'ch_2' );
		$this->assertSame( 'on-hold', $this->status( $id ) );

		// Debit due at completed only: processing is not the end of it.
		$completed = function () {
			return array( 'completed' );
		};
		$debit     = array( woo_wallet()->wallet, 'maybe_debit_partial_payment_on_status' );
		add_filter( 'wallet_debit_partial_payment_status', $completed );
		remove_action( 'woocommerce_order_status_processing', $debit );
		$id = $this->make_order( 80 );
		$this->start( 'checkout', $id );
		wc_get_order( $id )->update_status( 'processing' );
		$this->assertSame( 'processing', $this->status( $id ) );
		wc_get_order( $id )->update_status( 'pending', '', true );
		$this->set_fee( $id, 0 );
		wc_get_order( $id )->update_status( 'processing' );
		$held = $this->status( $id );
		add_action( 'woocommerce_order_status_processing', $debit );
		remove_filter( 'wallet_debit_partial_payment_status', $completed );
		$this->assertSame( 'on-hold', $held );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Cart with a 100 USD product and a wallet share, for the real Store API routes.
	 *
	 * @param float $share wallet share.
	 */
	private function open_cart( $share ) {
		wp_set_current_user( $this->user_id );
		// Less than the cart: a balance that covers it is offered as full payment, not as a share.
		woo_wallet()->wallet->debit( $this->user_id, 200 - $share, 'spent' );
		WC()->session  = null;
		WC()->customer = null;
		WC()->cart     = null;
		WC()->initialize_session();
		WC()->initialize_cart();
		update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes' ) );
		WC()->payment_gateways()->init();
		$product = new WC_Product_Simple();
		$product->set_name( 'Started share' );
		$product->set_regular_price( 100 );
		$product->set_virtual( true );
		$product->save();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id() );
		update_wallet_partial_payment_session( $share );
		WC()->cart->calculate_totals();
	}

	/**
	 * Call the Store API checkout route.
	 *
	 * @param string $method GET|POST.
	 * @return WP_REST_Response
	 */
	private function store_api( $method ) {
		$request = new WP_REST_Request( $method, '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		if ( 'POST' === $method ) {
			$request->set_body_params(
				array(
					'payment_method'  => 'cod',
					'billing_address' => array(
						'first_name' => 'A',
						'last_name'  => 'B',
						'address_1'  => '1 St',
						'city'       => 'Town',
						'state'      => 'CA',
						'postcode'   => '90210',
						'country'    => 'US',
						'email'      => 'a@example.com',
						'phone'      => '5555555555',
					),
				)
			);
		}
		return rest_do_request( $request );
	}

	/**
	 * F1 through WooCommerce's own checkout GET, which drops the fee.
	 */
	public function test_store_api_get_dropping_the_share_is_held() {
		$this->debit_on_paid();
		$this->open_cart( 80 );
		$order = ( new \Automattic\WooCommerce\StoreApi\Utilities\OrderController() )->create_order_from_cart();
		$order->set_customer_id( $this->user_id );
		$order->set_status( 'pending' );
		$order->save();
		$id = $order->get_id();
		WC()->session->set( 'store_api_draft_order', $id );
		$this->assertSame( '', $this->start( 'checkout', $id ) );
		update_wallet_partial_payment_session( 0 ); // The customer takes the wallet amount off.
		$this->assertSame( 200, $this->store_api( 'GET' )->get_status() );
		clean_post_cache( $id );
		$this->assertEqualsWithDelta( 0.0, get_order_partial_payment_amount( $id ), 0.001, 'Premise: WooCommerce dropped the fee.' );

		wc_get_order( $id )->payment_complete( 'ch_old' );
		$this->assertSame( 'on-hold', $this->status( $id ) );
	}

	/**
	 * Payment_complete mode: a declined card, then a second click. The wallet choice survives,
	 * so the retry carries the same share and is accepted; it goes away with the cart.
	 */
	public function test_retry_after_a_declined_card_keeps_the_share() {
		$this->debit_on_paid();
		$this->open_cart( 80 );
		$decline = function ( $order ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'declined', 'Declined', 400 );
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $decline, 100 ); // Where the gateway would run.
		$this->assertSame( 'declined', $this->store_api( 'POST' )->get_data()['code'] );
		$this->assertSame( 'declined', $this->store_api( 'POST' )->get_data()['code'] );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $decline, 100 );

		// WooCommerce may reuse the order or open a new one; either carries the share.
		$orders = wc_get_orders(
			array(
				'customer_id' => $this->user_id,
				'limit'       => -1,
				'orderby'     => 'ID',
				'order'       => 'DESC',
			)
		);
		foreach ( $orders as $order ) {
			$this->assertEqualsWithDelta( 80.0, get_order_partial_payment_amount( $order->get_id() ), 0.001 );
		}
		wc_get_order( $orders[0]->get_id() )->payment_complete( 'ch_1' );
		$this->assertContains( $this->status( $orders[0]->get_id() ), array( 'processing', 'completed' ) );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );

		WC()->cart->empty_cart();
		$this->assertEquals( 0, WC()->session->get( 'partial_payment_amount' ) );
	}

	/**
	 * F2 through the real checkout POST: refused, gateway not called, and pressing the button
	 * again is not answered with "order received".
	 */
	public function test_store_api_post_with_refused_debit_is_an_error_twice() {
		$this->open_cart( 80 );
		$refuse = function ( $order ) {
			if ( $this->raw() > 0 ) {
				woo_wallet()->wallet->debit( $order->get_customer_id(), $this->raw(), 'moved away' );
			}
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $refuse, 1 );
		$first = $this->store_api( 'POST' );
		$this->assertSame( 400, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$this->assertSame( 'woo_wallet_partial_payment_changed', $first->get_data()['code'] );
		$orders = wc_get_orders( array( 'customer_id' => $this->user_id, 'limit' => -1 ) );
		$this->assertCount( 1, $orders );
		$this->assertSame( 'pending', $orders[0]->get_status() );

		$this->assertNull( \Automattic\WooCommerce\Internal\Checkout\PaymentRecovery::get_session_order_moved_past_payment( $orders[0]->get_id() ) );
		$this->assertFalse( WC()->cart->is_empty() );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $refuse, 1 );
	}
}
