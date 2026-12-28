<?php
/**
 * A third-party listener on woo_wallet_transaction_recorded that throws.
 *
 * The row is committed before the listeners run. The exception used to escape credit(),
 * debit() and transfer(), so the caller never saved the transaction id and the next
 * attempt moved the money again (1.7.7). Asserts the raw ledger SUM.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers WOO_Wallet_Helper::announce_transaction
 * @covers Woo_Wallet_Wallet::credit
 * @covers Woo_Wallet_Wallet::debit
 * @covers Woo_Wallet_Wallet::transfer
 */
class Test_Throwing_Listener extends WP_UnitTestCase {

	/**
	 * Active storefront currency.
	 *
	 * @var string
	 */
	public static $active = 'USD';

	/**
	 * Customer with 200 USD.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Times the listener threw.
	 *
	 * @var int
	 */
	private $thrown = 0;

	/**
	 * Base USD, test FX provider.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		delete_option( '_wallet_settings_general' );
		self::$active = 'USD';
		$this->thrown = 0;
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-throw';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Throwing_Listener::$active;
				}
				public function get_rate( $from, $to ) {
					$r = array( 'USD' => 1.0, 'KWD' => 0.3058, 'INR' => 83.0 );
					return isset( $r[ $from ], $r[ $to ] ) ? $r[ $to ] / $r[ $from ] : null;
				}
			},
			1
		);
		$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $this->user_id );
		woo_wallet()->wallet->credit( $this->user_id, 200, 'seed', array( 'currency' => 'USD' ) );
		add_action( 'woo_wallet_transaction_recorded', array( $this, 'explode' ) );
	}

	/**
	 * Remove the provider and the listener.
	 */
	public function tear_down() {
		remove_action( 'woo_wallet_transaction_recorded', array( $this, 'explode' ) );
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-throw' );
		delete_option( '_wallet_settings_general' );
		parent::tear_down();
	}

	/**
	 * The listener. An Error, not an Exception: both must be survived.
	 *
	 * @throws Error Always.
	 */
	public function explode() {
		++$this->thrown;
		throw new Error( 'listener failed' );
	}

	/**
	 * Raw ledger SUM (USD).
	 *
	 * @param int $user_id User, default the customer.
	 * @return float
	 */
	private function raw( $user_id = 0 ) {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $user_id ? $user_id : $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Run something twice, as a customer or webhook retrying. An exception must not stop the retry.
	 *
	 * @param callable $attempt One attempt.
	 */
	private function twice( $attempt ) {
		foreach ( array( 1, 2 ) as $i ) {
			try {
				$attempt();
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
		$this->assertGreaterThan( 0, $this->thrown, 'The listener ran.' );
	}

	/**
	 * Pending order.
	 *
	 * @param string $currency Order currency.
	 * @param float  $total    Total.
	 * @param string $method   Payment method.
	 * @return int Order id.
	 */
	private function order( $currency, $total, $method ) {
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$order->set_payment_method( $method );
		$order->set_total( $total );
		$order->save();
		return $order->get_id();
	}

	/**
	 * Currency (stronger, weaker, base), active currency, amount worth 50 USD.
	 *
	 * @return array
	 */
	public function currencies() {
		return array(
			'KWD, active USD' => array( 'KWD', 'USD', 15.29 ),
			'INR, active KWD' => array( 'INR', 'KWD', 4150.0 ),
			'USD, active INR' => array( 'USD', 'INR', 50.0 ),
		);
	}

	/**
	 * N-D: full payment by the wallet gateway.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_wallet_gateway_debits_once( $currency, $active, $amount ) {
		self::$active = $active;
		$id           = $this->order( $currency, $amount, 'wallet' );
		$this->twice(
			function () use ( $id ) {
				do_action( 'woocommerce_pre_payment_complete', $id, '' );
			}
		);
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->assertTrue( woo_wallet()->wallet->is_order_debited( wc_get_order( $id ) ) );
	}

	/**
	 * F2: partial payment at checkout, then cancelled: taken once, returned once.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_partial_payment_debits_once_and_is_returned_once( $currency, $active, $amount ) {
		self::$active = $active;
		$id           = $this->order( $currency, 100, 'bacs' );
		$order        = wc_get_order( $id );
		$fee          = new WC_Order_Item_Fee();
		$fee->set_name( 'Via wallet' );
		$fee->set_total( -$amount );
		$order->add_item( $fee );
		$order->save();
		$this->assertEqualsWithDelta( $amount, (float) get_order_partial_payment_amount( $id ), 0.001, 'The order has a wallet fee.' );
		$this->twice(
			function () use ( $id ) {
				woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
			}
		);
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->twice(
			function () use ( $id ) {
				woo_wallet()->wallet->process_cancelled_order( $id );
			}
		);
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * An order note listener throws right after the partial debit: the debit stays tied to the order.
	 */
	public function test_partial_payment_debits_once_when_a_note_listener_throws() {
		remove_action( 'woo_wallet_transaction_recorded', array( $this, 'explode' ) );
		$id    = $this->order( 'USD', 100, 'bacs' );
		$order = wc_get_order( $id );
		$fee   = new WC_Order_Item_Fee();
		$fee->set_name( 'Via wallet' );
		$fee->set_total( -50 );
		$order->add_item( $fee );
		$order->save();
		add_action( 'woocommerce_order_note_added', array( $this, 'explode' ) );
		$this->twice(
			function () use ( $id ) {
				woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
			}
		);
		remove_action( 'woocommerce_order_note_added', array( $this, 'explode' ) );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
	}

	/**
	 * F6: top-up credited once when the paid status fires again.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_topup_is_credited_once( $currency, $active, $amount ) {
		self::$active = $active;
		$id           = $this->order( $currency, 0, 'bacs' );
		$order        = wc_get_order( $id );
		$item         = new WC_Order_Item_Product();
		$item->set_product( get_wallet_rechargeable_product() );
		$item->set_subtotal( $amount );
		$item->set_total( $amount );
		$order->add_item( $item );
		$order->set_total( $amount );
		$order->save();
		$this->twice(
			function () use ( $id ) {
				woo_wallet()->wallet->wallet_credit_purchase( $id );
			}
		);
		$this->assertEqualsWithDelta( 250.0, $this->raw(), 0.01 );
	}

	/**
	 * F6: cashback credited once when the paid status fires again.
	 */
	public function test_cashback_is_credited_once() {
		update_option( '_wallet_settings_credit', array( 'is_enable_cashback_reward_program' => 'on' ) );
		$id     = $this->order( 'USD', 100, 'bacs' );
		$amount = function () {
			return 5.0;
		};
		add_filter( 'woo_wallet_form_order_cashback_amount', $amount, 999 );
		$due = (float) woo_wallet()->cashback->calculate_cashback( false, $id );
		$this->assertSame( 5.0, $due, 'The order has cashback.' );
		$this->twice(
			function () use ( $id ) {
				woo_wallet()->wallet->wallet_cashback( $id );
			}
		);
		$this->assertEqualsWithDelta( 200.0 + $due, $this->raw(), 0.001 );
	}

	/**
	 * Wallet refund: WooCommerce undoes the refund when the gateway throws, so staff try again.
	 */
	public function test_wallet_refund_is_credited_once() {
		$id = $this->order( 'INR', 4150, 'wallet' );
		wc_get_order( $id )->payment_complete();
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->twice(
			function () use ( $id ) {
				wc_create_refund( array( 'order_id' => $id, 'amount' => 2075, 'refund_payment' => true ) );
				if ( 1 === count( wc_get_order( $id )->get_refunds() ) ) {
					$this->assertEqualsWithDelta( 175.0, $this->raw(), 0.001, 'One refund, one credit.' );
				}
			}
		);
		$this->assertCount( 2, wc_get_order( $id )->get_refunds() );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * A transfer reports success: the money has moved. Both rows are announced.
	 */
	public function test_transfer_reports_the_committed_rows() {
		$to     = self::factory()->user->create();
		$result = woo_wallet()->wallet->transfer( $this->user_id, $to, 50, 'out', 'in', null, array( 'currency' => 'USD' ) );
		$this->assertIsArray( $result );
		$this->assertSame( 2, $this->thrown, 'The credit is announced although the debit listener threw.' );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->assertEqualsWithDelta( 50.0, $this->raw( $to ), 0.001 );
	}

	/**
	 * The user lock is free again and the cached balance is right.
	 */
	public function test_lock_and_cached_balance_after_a_throw() {
		global $wpdb;
		$this->assertNotEmpty( woo_wallet()->wallet->debit( $this->user_id, 50, 'x', array( 'currency' => 'USD' ) ) );
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', 'woo_wallet_lock_user_' . $this->user_id ) ) ); // phpcs:ignore WordPress.DB
		$this->assertEqualsWithDelta( 150.0, (float) get_user_meta( $this->user_id, '_current_woo_wallet_balance', true ), 0.001 );
	}

	/**
	 * The cached balance is written after the row is saved: a listener on that throws too.
	 */
	public function test_user_meta_listener_throwing_does_not_lose_the_debit() {
		remove_action( 'woo_wallet_transaction_recorded', array( $this, 'explode' ) );
		$to = self::factory()->user->create();
		$id = $this->order( 'USD', 50, 'wallet' );
		add_action( 'update_user_meta', array( $this, 'explode' ) );
		$this->twice(
			function () use ( $id ) {
				do_action( 'woocommerce_pre_payment_complete', $id, '' );
			}
		);
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->assertIsArray( woo_wallet()->wallet->transfer( $this->user_id, $to, 50, 'out', 'in', null, array( 'currency' => 'USD' ) ) );
		remove_action( 'update_user_meta', array( $this, 'explode' ) );
	}

	/**
	 * The row's type is written after the row: a failure there does not lose the debit either.
	 */
	public function test_failing_type_meta_does_not_lose_the_debit() {
		remove_action( 'woo_wallet_transaction_recorded', array( $this, 'explode' ) );
		$boom = function ( $q ) {
			if ( false !== strpos( $q, 'woo_wallet_transaction_meta' ) && false !== strpos( $q, '_type' ) ) {
				$this->explode();
			}
			return $q;
		};
		add_filter( 'query', $boom );
		try {
			$id = woo_wallet()->wallet->debit( $this->user_id, 50, 'x', array( 'currency' => 'USD', 'for' => 'partial_payment' ) );
		} finally {
			remove_filter( 'query', $boom );
		}
		$this->assertNotEmpty( $id );
		$this->assertSame( 1, $this->thrown );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
	}

	/**
	 * An Error before a transfer is committed: nothing moved, locks free.
	 */
	public function test_error_inside_a_transfer_rolls_back() {
		global $wpdb;
		$to      = self::factory()->user->create();
		$queries = array();
		$watch   = function ( $q ) use ( &$queries ) {
			$queries[] = $q;
			return preg_match( '/^(START TRANSACTION|ROLLBACK|COMMIT)/', $q ) ? 'SELECT 1' : $q; // Stay in the test's own transaction.
		};
		add_filter( 'query', $watch );
		add_filter( 'woo_wallet_transactions_args', array( $this, 'explode' ) );
		try {
			woo_wallet()->wallet->transfer( $this->user_id, $to, 50, 'out', 'in', null, array( 'currency' => 'USD' ) );
			$this->fail( 'Must propagate.' );
		} catch ( Error $e ) {
			$this->assertSame( 'listener failed', $e->getMessage() );
		} finally {
			remove_filter( 'woo_wallet_transactions_args', array( $this, 'explode' ) );
			remove_filter( 'query', $watch );
		}
		$this->assertContains( 'ROLLBACK', $queries );
		foreach ( array( $this->user_id, $to ) as $user ) {
			$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', 'woo_wallet_lock_user_' . $user ) ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Before the row is saved an exception still reaches the caller, and nothing has moved.
	 */
	public function test_exception_before_the_insert_still_propagates() {
		$boom = function () {
			throw new RuntimeException( 'before insert' );
		};
		add_filter( 'woo_wallet_transactions_args', $boom );
		try {
			woo_wallet()->wallet->debit( $this->user_id, 50, 'x', array( 'currency' => 'USD' ) );
			$this->fail( 'Must propagate.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'before insert', $e->getMessage() );
		} finally {
			remove_filter( 'woo_wallet_transactions_args', $boom );
		}
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}
}
