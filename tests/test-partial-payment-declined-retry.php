<?php
/**
 * 1.7.7: a declined card, then a second click on "Place order".
 *
 * With the wallet share taken at checkout (the default), the retry must charge the card the
 * same reduced total again. Before, the share stayed on the first order while the card was
 * asked for the full total. Runs WooCommerce's real classic and Store API checkouts.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Wallet::woocommerce_order_processed
 * @covers Woo_Wallet_Frontend::woo_wallet_add_partial_payment_fee
 */
class Test_Partial_Payment_Declined_Retry extends WP_UnitTestCase {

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
	 * Totals the card was asked for.
	 *
	 * @var array
	 */
	public static $charged = array();

	/**
	 * Customer id.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Integration instance registered for this test.
	 *
	 * @var Woo_Wallet_Multicurrency_Integration
	 */
	private $integration;

	/**
	 * Flip the integration's once-per-request guard.
	 *
	 * @param bool $value New value.
	 */
	private function set_integration_registered( $value ) {
		$prop = new ReflectionProperty( 'Woo_Wallet_Multicurrency_Integration', 'hooks_registered' );
		$prop->setAccessible( true );
		$prop->setValue( null, $value );
	}

	/**
	 * Unhook every method of the matching objects.
	 *
	 * @param callable $matches Receives the object.
	 */
	private function remove_hooks_of( $matches ) {
		global $wp_filter;
		foreach ( $wp_filter as $hook => $callbacks ) {
			foreach ( $callbacks->callbacks as $priority => $entries ) {
				foreach ( $entries as $entry ) {
					if ( is_array( $entry['function'] ) && is_object( $entry['function'][0] ) && $matches( $entry['function'][0] ) ) {
						remove_filter( $hook, $entry['function'], $priority );
					}
				}
			}
		}
	}

	/**
	 * Provider and a declining card in place of the cheque gateway.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		delete_option( '_wallet_settings_general' );
		self::$active  = 'USD';
		self::$charged = array();
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-declined';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Partial_Payment_Declined_Retry::$active;
				}
				public function get_rate( $from, $to ) {
					$r = Test_Partial_Payment_Declined_Retry::$rates;
					return isset( $r[ $from ], $r[ $to ] ) ? $r[ $to ] / $r[ $from ] : null;
				}
			},
			1
		);
		add_filter(
			'woocommerce_currency',
			function () {
				return self::$active;
			},
			999
		);
		add_filter(
			'woocommerce_available_payment_gateways',
			function ( $gateways ) {
				$gateways['cheque'] = new class() extends WC_Payment_Gateway {
					public function __construct() {
						$this->id       = 'cheque';
						$this->enabled  = 'yes';
						$this->title    = 'Card';
						$this->supports = array( 'products' );
					}
					public function is_available() {
						return true;
					}
					public function process_payment( $order_id ) {
						Test_Partial_Payment_Declined_Retry::$charged[] = (float) wc_get_order( $order_id )->get_total();
						wc_add_notice( 'Declined', 'error' );
						return array( 'result' => 'failure' );
					}
				};
				return $gateways;
			},
			999
		);
		// WooCommerce adds this once, on the first Store API request; the test framework then drops it.
		if ( ! has_action( 'woocommerce_rest_checkout_process_payment_with_context' ) ) {
			( new \Automattic\WooCommerce\StoreApi\Legacy() )->init();
		}
		$this->set_integration_registered( false );
		$this->integration = new Woo_Wallet_Multicurrency_Integration();
		$this->user_id     = self::factory()->user->create( array( 'role' => 'customer' ) );
	}

	/**
	 * Unregister the provider and settings.
	 */
	public function tear_down() {
		$this->remove_hooks_of(
			function ( $instance ) {
				return $instance === $this->integration;
			}
		);
		$this->set_integration_registered( true );
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-declined' );
		delete_option( '_wallet_settings_general' );
		delete_option( '_wallet_settings_credit' );
		$_POST    = array();
		$_REQUEST = array();
		wc_clear_notices();
		parent::tear_down();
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
	 * The customer's orders, newest first.
	 *
	 * @return WC_Order[]
	 */
	private function orders() {
		return wc_get_orders(
			array(
				'customer_id' => $this->user_id,
				'limit'       => -1,
				'orderby'     => 'ID',
				'order'       => 'DESC',
			)
		);
	}

	/**
	 * Cart worth 100 USD (in the active currency) with a wallet balance and a chosen share.
	 *
	 * @param float $balance wallet balance, USD.
	 * @param float $share   chosen share, active currency.
	 * @param float $price   product price, active currency.
	 * @return int Product id.
	 */
	private function open_cart( $balance, $share, $price ) {
		woo_wallet()->wallet->credit( $this->user_id, $balance, 'seed', array( 'currency' => 'USD' ) );
		wp_set_current_user( $this->user_id );
		// A request has one cart. The replaced cart's hooks would keep writing its empty contents
		// to the session, which drops the Store API's draft order.
		$this->remove_hooks_of(
			function ( $instance ) {
				return $instance instanceof WC_Cart_Session;
			}
		);
		WC()->session  = null;
		WC()->customer = null;
		WC()->cart     = null;
		WC()->initialize_session();
		WC()->initialize_cart();
		$product = new WC_Product_Simple();
		$product->set_name( 'Declined retry' );
		$product->set_regular_price( $price );
		$product->set_virtual( true );
		$product->save();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id() );
		update_wallet_partial_payment_session( $share );
		WC()->cart->calculate_totals();
		return $product->get_id();
	}

	/**
	 * Click "Place order".
	 *
	 * @param string $route    classic|store_api.
	 * @param string $postcode billing postcode.
	 * @param string $expected Store API: total the client displayed, minor units ('' = not sent).
	 * @return array Store API response data.
	 */
	private function place_order( $route, $postcode = '90210', $expected = '' ) {
		$address = array(
			'first_name' => 'A',
			'last_name'  => 'B',
			'address_1'  => '1 St',
			'city'       => 'Town',
			'state'      => 'CA',
			'postcode'   => $postcode,
			'country'    => 'US',
			'email'      => 'a@example.com',
			'phone'      => '5555555555',
		);
		if ( 'store_api' === $route ) {
			$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
			$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
			$request->set_body_params(
				array(
					'payment_method'  => 'cheque',
					'billing_address' => $address,
				)
			);
			if ( '' !== $expected ) {
				$request->set_param( 'expected_total', $expected );
			}
			$data = (array) rest_do_request( $request )->get_data();
		} else {
			$_POST = array( 'payment_method' => 'cheque' );
			foreach ( $address as $key => $value ) {
				$_POST[ 'billing_' . $key ] = $value;
			}
			$_REQUEST['woocommerce-process-checkout-nonce'] = wp_create_nonce( 'woocommerce-process_checkout' );
			wc_clear_notices();
			WC()->checkout()->process_checkout();
		}
		wc_clear_notices();
		return $data ?? array();
	}

	/**
	 * Route x currency (code, price, share, balance in USD, share in USD).
	 *
	 * @return array
	 */
	public function cases() {
		$cases = array();
		foreach ( array( 'classic', 'store_api' ) as $route ) {
			$cases[ "$route base, whole balance" ] = array( $route, 'USD', 100.0, 80.0, 80.0, 80.0 );
			$cases[ "$route base, part" ]          = array( $route, 'USD', 100.0, 50.0, 80.0, 50.0 );
			$cases[ "$route stronger" ]            = array( $route, 'KWD', 30.58, 15.29, 80.0, 50.0 );
			$cases[ "$route weaker" ]              = array( $route, 'INR', 8300.0, 4150.0, 80.0, 50.0 );
		}
		return $cases;
	}

	/**
	 * Three clicks, three declines: one order, one debit, the same reduced charge each time.
	 *
	 * @dataProvider cases
	 * @param string $route    route.
	 * @param string $currency active currency.
	 * @param float  $price    cart total.
	 * @param float  $share    wallet share.
	 * @param float  $balance  balance, USD.
	 * @param float  $base     share, USD.
	 */
	public function test_retry_charges_the_same_reduced_total( $route, $currency, $price, $share, $balance, $base ) {
		self::$active = $currency;
		$this->open_cart( $balance, $share, $price );
		$this->place_order( $route );
		$this->assertCount( 1, self::$charged, 'Premise: the card was asked once.' );
		$this->assertEqualsWithDelta( $price - $share, self::$charged[0], 0.01 );
		$this->assertEqualsWithDelta( $balance - $base, $this->raw(), 0.01 );

		$this->place_order( $route );
		$this->place_order( $route );
		$this->assertSame( array( self::$charged[0], self::$charged[0], self::$charged[0] ), self::$charged );
		$this->assertEqualsWithDelta( $balance - $base, $this->raw(), 0.01, 'Taken once.' );
		$this->assertCount( 1, $this->orders() );

		$this->orders()[0]->payment_complete( 'ch_1' );
		$this->assertContains( $this->orders()[0]->get_status(), array( 'processing', 'completed' ) );
		$this->assertEqualsWithDelta( $balance - $base, $this->raw(), 0.01 );
	}

	/**
	 * Route x what happens between the decline and the second click.
	 *
	 * @return array
	 */
	public function changes() {
		$cases = array();
		foreach ( array( 'classic', 'store_api' ) as $route ) {
			// Second charge, balance after it.
			$cases[ "$route order cancelled" ]    = array( $route, 'cancel', 100.0, 80.0 );
			$cases[ "$route cart changed" ]       = array( $route, 'quantity', 200.0, 0.0 );
			$cases[ "$route wallet switched off" ] = array( $route, 'off', 100.0, 0.0 );
			$cases[ "$route order lost" ]         = array( $route, 'lost', 100.0, 0.0 );
		}
		return $cases;
	}

	/**
	 * The remembered share never discounts anything but the order that holds the debit.
	 *
	 * @dataProvider changes
	 * @param string     $route   route.
	 * @param string     $change  what changes.
	 * @param float      $charge  second charge.
	 * @param float      $balance balance after the second click.
	 */
	public function test_remembered_share_is_not_a_discount( $route, $change, $charge, $balance ) {
		$this->open_cart( 80.0, 80.0, 100.0 );
		$this->place_order( $route );
		$this->assertSame( array( 20.0 ), self::$charged, 'Premise.' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.01, 'Premise: the wallet is empty.' );
		$first = $this->orders()[0]->get_id();

		if ( 'cancel' === $change ) {
			$this->orders()[0]->update_status( 'cancelled' );
		} elseif ( 'quantity' === $change ) {
			WC()->cart->set_quantity( key( WC()->cart->get_cart() ), 2 );
		} elseif ( 'off' === $change ) {
			update_wallet_partial_payment_session();
		} else {
			WC()->session->set( 'store_api_draft_order', null );
			WC()->session->set( 'order_awaiting_payment', null );
		}
		WC()->cart->calculate_totals();
		$this->place_order( $route );

		$this->assertSame( array( 20.0, $charge ), self::$charged );
		$this->assertEqualsWithDelta( $balance, $this->raw(), 0.01 );
		if ( 'cancel' !== $change ) {
			wc_get_order( $first )->update_status( 'cancelled' );
			$this->assertEqualsWithDelta( 80.0, $this->raw(), 0.01, 'The first order gives its share back once.' );
		}
	}

	/**
	 * Both checkouts.
	 *
	 * @return array
	 */
	public function routes() {
		return array( array( 'classic' ), array( 'store_api' ) );
	}

	/**
	 * Postcode corrected after the decline. Classic checkout resumes the order; the block
	 * checkout opens a new one, which must not carry the first order's share (it was stopped on
	 * every click) nor take a second one.
	 *
	 * @dataProvider routes
	 * @param string $route route.
	 */
	public function test_address_changed( $route ) {
		foreach ( array( 80.0, 160.0 ) as $balance ) {
			self::$charged = array();
			$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
			update_option( 'woocommerce_calc_taxes', 'yes' );
			update_option( 'woocommerce_tax_based_on', 'billing' );
			// 200 for 160: a balance over the total would pay in full.
			$price = $balance > 100 ? 200.0 : 100.0;
			$this->open_cart( $balance, 80.0, $price );
			$this->place_order( $route );
			$this->place_order( $route, '90001' );
			$this->place_order( $route, '90001' );
			// Block: the first click with the new address is stopped, see the next test.
			$this->assertSame( 'classic' === $route ? array( $price - 80.0, $price - 80.0, $price - 80.0 ) : array( $price - 80.0, $price ), self::$charged );
			$this->assertEqualsWithDelta( $balance - 80.0, $this->raw(), 0.01, 'Taken once.' );
			$this->assertCount( 'classic' === $route ? 1 : 2, $this->orders() );
		}
	}

	/**
	 * Cart recalculated in admin-ajax, and the wallet switched off and on there by our own
	 * handler: the share survives both.
	 *
	 * @dataProvider routes
	 * @param string $route route.
	 */
	public function test_share_survives_admin_ajax( $route ) {
		require_once dirname( __DIR__ ) . '/includes/class-woo-wallet-ajax.php';
		$this->open_cart( 80.0, 80.0, 100.0 );
		$this->place_order( $route );
		$die = function () {
			return function () {
				throw new Exception( 'died' );
			};
		};
		add_filter( 'wp_die_handler', $die, 999 );
		add_filter( 'wp_die_ajax_handler', $die, 999 );
		set_current_screen( 'dashboard' );
		$this->assertTrue( is_admin(), 'Premise.' );
		WC()->cart->calculate_totals();
		foreach ( array( 'false', 'true' ) as $checked ) {
			$_POST['checked'] = $checked;
			try {
				Woo_Wallet_Ajax::instance()->woo_wallet_partial_payment_update_session();
			} catch ( Exception $e ) {
				$this->assertSame( 'died', $e->getMessage() );
			}
			WC()->cart->calculate_totals();
		}
		unset( $GLOBALS['current_screen'] );
		$this->assertFalse( is_admin() );
		$this->place_order( $route );
		$this->assertSame( array( 20.0, 20.0 ), self::$charged );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.01 );
		$this->assertCount( 1, $this->orders() );
	}

	/**
	 * Taxable fee before or after ours, in both tax modes: the same charge again.
	 *
	 * @dataProvider fees
	 * @param string $route    route.
	 * @param int    $priority fee hook priority (ours is 10).
	 * @param string $mode     partial payment tax mode.
	 */
	public function test_retry_with_a_taxable_fee( $route, $priority, $mode ) {
		update_option( '_wallet_settings_general', array( 'partial_payment_tax_treatment' => $mode ) );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'base' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate'          => '20',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_order'    => 1,
			)
		);
		add_action(
			'woocommerce_cart_calculate_fees',
			function () {
				WC()->cart->add_fee( 'Handling', 10, true );
			},
			$priority
		);
		$this->open_cart( 80.0, 80.0, 100.0 );
		$this->place_order( $route );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.01, 'Premise: 80 taken.' );
		$this->assertEqualsWithDelta( 52.0, self::$charged[0], 0.01, 'Premise: 132 - 80.' );
		$this->place_order( $route );
		$this->assertSame( array( self::$charged[0], self::$charged[0] ), self::$charged );
		$this->assertCount( 1, $this->orders() );
	}

	/**
	 * Route x fee priority x tax mode.
	 *
	 * @return array
	 */
	public function fees() {
		$cases = array();
		foreach ( array( 'classic', 'store_api' ) as $route ) {
			foreach ( array( 5, 20 ) as $priority ) {
				foreach ( array( 'payment', 'tax_inclusive_wallet' ) as $mode ) {
					$cases[] = array( $route, $priority, $mode );
				}
			}
		}
		return $cases;
	}

	/**
	 * Currency switched after the decline: the old amount is not reused in the new currency.
	 *
	 * @dataProvider routes
	 * @param string $route route.
	 */
	public function test_currency_switched( $route ) {
		$this->open_cart( 80.0, 80.0, 100.0 );
		$this->place_order( $route );
		self::$active = 'INR';
		WC()->cart->calculate_totals();
		$this->place_order( $route );
		$this->assertSame( array( 20.0, 100.0 ), self::$charged, 'The test product has one price in every currency.' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.01 );
	}

	/**
	 * A share on the cart does not hide the wallet for paying an existing order.
	 */
	public function test_wallet_gateway_on_order_pay() {
		$this->open_cart( 80.0, 80.0, 100.0 );
		$this->place_order( 'classic' );
		$order = $this->orders()[0];
		woo_wallet()->wallet->credit( $this->user_id, 50, 'top-up', array( 'currency' => 'USD' ) );
		$this->assertTrue( is_enable_wallet_partial_payment(), 'Premise: the share applies.' );
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		$gateway          = new Woo_Gateway_Wallet_payment();
		$gateway->enabled = 'yes';
		$this->assertFalse( $gateway->is_available(), 'Checkout: not next to a partial payment.' );
		$GLOBALS['wp']->query_vars['order-pay'] = $order->get_id();
		set_query_var( 'order-pay', $order->get_id() );
		$available = $gateway->is_available();
		unset( $GLOBALS['wp']->query_vars['order-pay'] );
		set_query_var( 'order-pay', '' );
		$this->assertTrue( $available, '130 - 80 = 50 pays the remaining 20.' );
	}

	/**
	 * Declined in one checkout, retried in the other (a store with both, or express pay): the
	 * same order again, unless the block checkout refuses its address.
	 *
	 * @dataProvider switches
	 * @param string $first    first route.
	 * @param string $second   second route.
	 * @param float  $balance  balance.
	 * @param float  $price    cart total.
	 * @param string $postcode postcode on the second route.
	 * @param float  $charge   charge on the second route.
	 */
	public function test_retry_in_the_other_checkout( $first, $second, $balance, $price, $postcode, $charge ) {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		$this->open_cart( $balance, 80.0, $price );
		$this->place_order( $first );
		$this->place_order( $second, $postcode );
		$this->place_order( $second, $postcode );
		// New address: the first click is stopped instead of charging more than was shown.
		$this->assertSame( $charge === $price ? array( $price - 80.0, $charge ) : array( $price - 80.0, $charge, $charge ), self::$charged );
		$this->assertEqualsWithDelta( $balance - 80.0, $this->raw(), 0.01, 'Taken once.' );
		$this->assertCount( $charge === $price ? 2 : 1, $this->orders() );
	}

	/**
	 * First route, second route, balance, price, postcode, second charge.
	 *
	 * @return array
	 */
	public function switches() {
		return array(
			'classic, block, wallet empty'            => array( 'classic', 'store_api', 80.0, 100.0, '90210', 20.0 ),
			'classic, block, wallet not empty'        => array( 'classic', 'store_api', 160.0, 200.0, '90210', 120.0 ),
			'classic, block, new address'             => array( 'classic', 'store_api', 80.0, 100.0, '90001', 100.0 ),
			'classic, block, new address, not empty'  => array( 'classic', 'store_api', 160.0, 200.0, '90001', 200.0 ),
			'block, classic, wallet empty'            => array( 'store_api', 'classic', 80.0, 100.0, '90210', 20.0 ),
			'block, classic, wallet not empty'        => array( 'store_api', 'classic', 160.0, 200.0, '90210', 120.0 ),
		);
	}

	/**
	 * A classic click is still paying the order when the block checkout arrives: no second order
	 * and no second charge, whether the order is still locked or was just paid.
	 */
	public function test_other_checkout_waits_for_the_first() {
		if ( ! method_exists( \Automattic\WooCommerce\StoreApi\Utilities\OrderController::class, 'lock_order' ) ) {
			$this->markTestSkipped( 'WooCommerce 11.3+' );
		}
		$prefix = ( new ReflectionClassConstant( \Automattic\WooCommerce\StoreApi\Utilities\OrderController::class, 'ORDER_LOCK_OPTION_PREFIX' ) )->getValue();
		foreach ( array( 'locked', 'paid' ) as $case ) {
			self::$charged = array();
			$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
			$this->open_cart( 160.0, 80.0, 200.0 );
			$this->place_order( 'classic' );
			$id = $this->orders()[0]->get_id();
			if ( 'locked' === $case ) {
				delete_option( $prefix . $id );
				add_option( $prefix . $id, number_format( microtime( true ) + 60, 6, '.', '' ), '', false );
			}
			$during = function ( $timeout, $order_id = 0 ) use ( $case, $id ) {
				if ( 'paid' === $case && absint( $order_id ) === $id && wc_get_order( $id )->needs_payment() ) {
					wc_get_order( $id )->payment_complete( 'ch_1' );
				}
				return 0;
			};
			add_filter( 'woo_wallet_db_lock_timeout', $during, 10, 2 );
			// As in a real request: no totals yet, so WooCommerce calculates them for its error response.
			$done = $GLOBALS['wp_actions']['woocommerce_after_calculate_totals'];
			unset( $GLOBALS['wp_actions']['woocommerce_after_calculate_totals'] );
			$data = $this->place_order( 'store_api', '90001' );
			$GLOBALS['wp_actions']['woocommerce_after_calculate_totals'] = $done; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			remove_filter( 'woo_wallet_db_lock_timeout', $during, 10 );
			$this->assertSame( 'woo_wallet_partial_payment_changed', $data['code'] ?? '', $case );
			$this->assertStringContainsString( 'another request', $data['message'], $case );
			$this->assertSame( 'paid' === $case ? '20000' : '12000', ( (array) $data['data']['cart']['totals'] )['total_price'], "$case: the response shows the new total." );

			$this->assertSame( array( 120.0 ), self::$charged, $case );
			$this->assertEqualsWithDelta( 80.0, $this->raw(), 0.01, $case );
			$this->assertCount( 1, $this->orders(), $case );
		}
	}

	/**
	 * The share is dropped inside the click (address changed, or the first order cancelled while
	 * the page was open): the card is never asked for more than the customer was shown.
	 *
	 * @dataProvider rises
	 * @param string $first    first route.
	 * @param string $change   address|cancel.
	 * @param string $expected displayed total sent by the client, or ''.
	 * @param string $code     expected error code.
	 * @param string $currency active currency.
	 */
	public function test_block_click_never_charges_more_than_shown( $first, $change, $expected, $code, $currency = 'USD' ) {
		self::$active = $currency;
		$rate         = self::$rates[ $currency ];
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		$this->open_cart( 80.0, 80.0 * $rate, 100.0 * $rate );
		$this->place_order( $first );
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta( 20.0 * $rate, (float) WC()->cart->get_total( 'edit' ), 0.01, 'Shown.' );
		if ( 'cancel' === $change ) {
			$this->orders()[0]->update_status( 'cancelled' );
		}
		$postcode = 'address' === $change ? '90001' : '90210';
		$data     = $this->place_order( 'store_api', $postcode, $expected );
		$this->assertSame( $code, $data['code'] ?? '' );
		$this->assertEqualsWithDelta( array( 20.0 * $rate ), self::$charged, 0.01, 'Stopped.' );
		$this->assertCount( 1, $this->orders(), 'No order left behind.' );
		$this->assertEqualsWithDelta( 100.0 * $rate, (float) WC()->cart->get_total( 'edit' ), 0.01, 'Now shown.' );

		$this->place_order( 'store_api', $postcode, '' === $expected ? '' : '10000' );
		$this->assertEqualsWithDelta( array( 20.0 * $rate, 100.0 * $rate ), self::$charged, 0.01, 'The next click goes through.' );
		$this->assertEqualsWithDelta( 'cancel' === $change ? 80.0 : 0.0, $this->raw(), 0.01 );
	}

	/**
	 * First route, change, displayed total sent, error.
	 *
	 * @return array
	 */
	public function rises() {
		$cases = array();
		foreach ( array( 'classic', 'store_api' ) as $first ) {
			foreach ( array( 'address', 'cancel' ) as $change ) {
				$cases[ "$first, $change, total not sent" ] = array( $first, $change, '', 'woo_wallet_partial_payment_changed' );
				$cases[ "$first, $change, total sent" ]     = array( $first, $change, '2000', 'woocommerce_rest_checkout_total_mismatch' );
			}
			$cases[ "$first, stronger currency" ] = array( $first, 'address', '', 'woo_wallet_partial_payment_changed', 'KWD' );
			$cases[ "$first, weaker currency" ]   = array( $first, 'address', '', 'woo_wallet_partial_payment_changed', 'INR' );
		}
		return $cases;
	}

	/**
	 * Coupon cashback charge: fee line or changed total, active currency, active currency later.
	 *
	 * @return array
	 */
	public function cashback_charges() {
		return array(
			'fee line, USD'             => array( 'no', 'USD', 'INR' ),
			'fee line, KWD stronger'    => array( 'no', 'KWD', 'USD' ),
			'fee line, INR weaker'      => array( 'no', 'INR', 'KWD' ),
			'total changed, USD'        => array( 'yes', 'USD', 'INR' ),
			'total changed, KWD strong' => array( 'yes', 'KWD', 'USD' ),
			'total changed, INR weak'   => array( 'yes', 'INR', 'KWD' ),
		);
	}

	/**
	 * Reload the block checkout page.
	 */
	private function reload_block_checkout() {
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	/**
	 * Card declined, checkout reloaded, clicked again: the order keeps
	 * the coupon's charge, once. Paid, the customer gets it back as cashback, not a discount too.
	 *
	 * @dataProvider cashback_charges
	 *
	 * @param string $legacy   woo_wallet_legacy_coupon_cashback_total_mutation.
	 * @param string $currency active currency at checkout.
	 * @param string $later    active currency when paid.
	 */
	public function test_block_checkout_reload_keeps_the_coupon_cashback_charge( $legacy, $currency, $later ) {
		self::$active = $currency;
		$rate         = self::$rates[ $currency ];
		update_option( '_wallet_settings_credit', array( 'process_cashback_status' => array( 'completed' ), 'woo_wallet_legacy_coupon_cashback_total_mutation' => $legacy ) );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'reload' . wp_rand() );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		update_post_meta( $coupon->get_id(), '_is_coupon_cashback', 'yes' );
		$total = function () {
			$order = $this->orders()[0];
			clean_post_cache( $order->get_id() );
			return (float) wc_get_order( $order->get_id() )->get_total();
		};

		$this->open_cart( 50.0, 0, 100.0 * $rate );
		update_wallet_partial_payment_session( 0 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		wc_clear_notices();
		WC()->cart->calculate_totals();
		$this->place_order( 'store_api' );
		$this->assertEqualsWithDelta( 100.0 * $rate, $total(), 0.01, 'First click.' );
		foreach ( array( 1, 2 ) as $time ) {
			$this->reload_block_checkout();
			$this->assertEqualsWithDelta( 100.0 * $rate, $total(), 0.01, "Reload $time." );
		}
		$this->place_order( 'store_api' );
		$this->assertEqualsWithDelta( array( 100.0 * $rate, 100.0 * $rate ), self::$charged, 0.01, 'Both clicks.' );
		$this->reload_block_checkout();
		$this->assertCount( 1, $this->orders() );

		self::$active = $later;
		$order        = wc_get_order( $this->orders()[0]->get_id() );
		$this->assertEqualsWithDelta( 100.0 * $rate, (float) $order->get_total(), 0.01, 'To pay from My Account.' );
		$order->payment_complete( 'ok' );
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$this->assertEqualsWithDelta( 60.0, $this->raw(), 0.01, '50 and the 10 cashback.' );
	}

	/**
	 * An order that is a draft again follows a changed cart: wallet share chosen, dropped, then
	 * the coupon taken off. The charge follows, and without the coupon there is no cashback.
	 *
	 * @dataProvider cashback_charges
	 *
	 * @param string $legacy   woo_wallet_legacy_coupon_cashback_total_mutation.
	 * @param string $currency active currency.
	 */
	public function test_block_checkout_reload_of_a_draft_follows_the_cart( $legacy, $currency ) {
		self::$active = $currency;
		$rate         = self::$rates[ $currency ];
		update_option( '_wallet_settings_credit', array( 'process_cashback_status' => array( 'completed' ), 'woo_wallet_legacy_coupon_cashback_total_mutation' => $legacy ) );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'gone' . wp_rand() );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		update_post_meta( $coupon->get_id(), '_is_coupon_cashback', 'yes' );
		$this->open_cart( 50.0, 0, 100.0 * $rate );
		update_wallet_partial_payment_session( 0 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();
		$this->place_order( 'store_api' );
		$this->orders()[0]->update_status( 'checkout-draft' );
		foreach ( array( 30.0, 0.0 ) as $share ) {
			update_wallet_partial_payment_session( $share * $rate );
			WC()->cart->calculate_totals();
			$this->reload_block_checkout();
			$this->assertEqualsWithDelta( ( 100.0 - $share ) * $rate, (float) wc_get_order( $this->orders()[0]->get_id() )->get_total(), 0.01, "Share $share." );
		}
		WC()->cart->remove_coupons();
		WC()->cart->calculate_totals();
		$this->reload_block_checkout();
		$order = wc_get_order( $this->orders()[0]->get_id() );
		$this->assertEqualsWithDelta( 100.0 * $rate, (float) $order->get_total(), 0.01 );
		$this->assertCount( 0, $order->get_fees() );
		$order->payment_complete( 'ok' );
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$this->assertEqualsWithDelta( 50.0, $this->raw(), 0.01 );
	}

	/**
	 * Unpaid order with a cashback coupon, from the block checkout.
	 *
	 * @param string $legacy   woo_wallet_legacy_coupon_cashback_total_mutation.
	 * @param string $currency active currency.
	 * @param bool   $both     Also apply the second coupon.
	 * @return string Code of the second coupon: 5% off, no cashback, twice per customer.
	 */
	private function declined_with_cashback_coupon( $legacy, $currency, $both = false ) {
		self::$active = $currency;
		update_option( '_wallet_settings_credit', array( 'process_cashback_status' => array( 'completed' ), 'woo_wallet_legacy_coupon_cashback_total_mutation' => $legacy ) );
		$codes = array();
		foreach ( array( 10, 5 ) as $percent ) {
			$coupon = new WC_Coupon();
			$coupon->set_code( 'line' . wp_rand() );
			$coupon->set_discount_type( 'percent' );
			$coupon->set_amount( $percent );
			$coupon->set_usage_limit_per_user( 5 === $percent ? 2 : 0 );
			$coupon->save();
			update_post_meta( $coupon->get_id(), '_is_coupon_cashback', 10 === $percent ? 'yes' : 'no' );
			$codes[] = $coupon->get_code();
		}
		$this->open_cart( 50.0, 0, 100.0 * self::$rates[ $currency ] );
		update_wallet_partial_payment_session( 0 );
		WC()->cart->apply_coupon( $codes[0] );
		if ( $both ) {
			WC()->cart->apply_coupon( $codes[1] );
		}
		WC()->cart->calculate_totals();
		$this->place_order( 'store_api' );
		return $codes[1];
	}

	/**
	 * Every store: the charge is a fee line, the coupon stays in the discount, and any
	 * recalculation of the order (WooCommerce's pay-for-order API does one) keeps the total.
	 *
	 * @dataProvider cashback_charges
	 *
	 * @param string $legacy   woo_wallet_legacy_coupon_cashback_total_mutation.
	 * @param string $currency active currency at checkout.
	 * @param string $later    active currency when paid.
	 */
	public function test_pay_for_order_api_charges_the_coupon_cashback( $legacy, $currency, $later ) {
		$rate = self::$rates[ $currency ];
		$this->declined_with_cashback_coupon( $legacy, $currency );
		$order = wc_get_order( $this->orders()[0]->get_id() );
		$this->assertCount( 1, $order->get_fees() );
		$this->assertEqualsWithDelta( 10.0 * $rate, (float) $order->get_discount_total(), 0.01 );

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $order->get_id() );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key'             => $order->get_order_key(),
				'billing_email'   => $order->get_billing_email(),
				'payment_method'  => 'cheque',
				'billing_address' => array_merge( $order->get_address( 'billing' ), array( 'email' => $order->get_billing_email() ) ),
			)
		);
		rest_do_request( $request );
		$this->assertCount( 2, self::$charged, 'The API reached the gateway.' );
		$this->assertEqualsWithDelta( array( 100.0 * $rate, 100.0 * $rate ), self::$charged, 0.01 );

		self::$active = $later;
		wc_get_order( $order->get_id() )->payment_complete( 'ok' );
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$this->assertEqualsWithDelta( 60.0, $this->raw(), 0.01, '50 and the 10 cashback.' );
	}

	/**
	 * A second coupon is refused at the next click, and WooCommerce rebuilds the order without
	 * it: the cashback coupon is still charged.
	 *
	 * @dataProvider cashback_charges
	 *
	 * @param string $legacy   woo_wallet_legacy_coupon_cashback_total_mutation.
	 * @param string $currency active currency.
	 */
	public function test_refused_second_coupon_keeps_the_coupon_cashback_charge( $legacy, $currency ) {
		$second = new WC_Coupon( $this->declined_with_cashback_coupon( $legacy, $currency, true ) );
		$second->increase_usage_count( 'a@example.com' ); // As a guest: the cart does not count it, the order does.
		$data = $this->place_order( 'store_api' );
		$this->assertSame( 'woocommerce_rest_cart_coupon_errors', $data['code'] ?? '', 'Refused on the order.' );
		$this->assertCount( 1, self::$charged, 'Refused before the gateway.' );
		$this->assertCount( 1, $this->orders() );
		$order = wc_get_order( $this->orders()[0]->get_id() );
		$this->assertCount( 1, $order->get_coupon_codes() );
		$this->assertEqualsWithDelta( 100.0 * self::$rates[ $currency ], (float) $order->get_total(), 0.01 );
	}

	/**
	 * Classic checkout, and another plugin takes a gift card off the cart total only: the charge
	 * is added without rebuilding the total, so the customer pays what was shown.
	 *
	 * @dataProvider cashback_charges
	 *
	 * @param string $legacy   woo_wallet_legacy_coupon_cashback_total_mutation.
	 * @param string $currency active currency.
	 */
	public function test_classic_checkout_with_a_cashback_coupon_charges_the_shown_total( $legacy, $currency ) {
		$rate = self::$rates[ $currency ];
		$gift = function ( $total ) use ( $rate ) {
			return $total - 20.0 * $rate;
		};
		$this->declined_with_cashback_coupon( $legacy, $currency );
		foreach ( $this->orders() as $order ) {
			$order->delete( true );
		}
		self::$charged = array();
		add_filter( 'woocommerce_calculated_total', $gift );
		WC()->cart->calculate_totals();
		$this->place_order( 'classic' );
		$this->place_order( 'classic' );
		remove_filter( 'woocommerce_calculated_total', $gift );
		$this->assertEqualsWithDelta( array( 80.0 * $rate, 80.0 * $rate ), self::$charged, 0.01 );
		$this->assertCount( 1, $this->orders()[0]->get_fees() );
	}
}
