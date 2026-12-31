<?php
/**
 * Another plugin throws whenever an order is saved.
 *
 * WC_Order::save() then stores nothing (an Exception is swallowed, an Error escapes), so the
 * proof of a debit or credit, or the claim that goes before one, was lost and the next attempt
 * moved the money again (1.7.7). Asserts the raw ledger SUM.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers WOO_Wallet_Helper::save_order_money_state
 */
class Test_Throwing_Order_Save extends WP_UnitTestCase {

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
	 * Class to throw, '' = none.
	 *
	 * @var string
	 */
	private $throw = '';

	/**
	 * Times the hook threw.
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
		$this->throw  = '';
		$this->thrown = 0;
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-save';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Throwing_Order_Save::$active;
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
		add_action( 'woocommerce_before_order_object_save', array( $this, 'explode' ) );
	}

	/**
	 * Remove the provider and the hook.
	 */
	public function tear_down() {
		remove_action( 'woocommerce_before_order_object_save', array( $this, 'explode' ) );
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-save' );
		delete_option( '_wallet_settings_general' );
		delete_option( '_wallet_settings_credit' );
		parent::tear_down();
	}

	/**
	 * The other plugin's hook.
	 *
	 * @throws Throwable When armed.
	 */
	public function explode() {
		if ( $this->throw ) {
			++$this->thrown;
			throw new $this->throw( 'save hook failed' );
		}
	}

	/**
	 * Raw ledger SUM (USD).
	 *
	 * @return float
	 */
	private function raw() {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE -amount END),0) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Run something twice while every order save throws.
	 *
	 * @param string   $class   Exception or Error.
	 * @param callable $attempt One attempt.
	 */
	private function twice( $class, $attempt ) {
		$this->throw  = $class;
		$this->thrown = 0;
		foreach ( array( 1, 2 ) as $i ) {
			try {
				$attempt();
			} catch ( Throwable $e ) {
				unset( $e ); // The hook's, or the checkout's own stop.
			}
			wp_cache_flush(); // The next request.
		}
		$this->throw = '';
		$this->assertGreaterThan( 0, $this->thrown, 'The hook ran.' );
	}

	/**
	 * Order, with a wallet fee when $fee is given.
	 *
	 * @param string $currency Order currency.
	 * @param float  $total    Total.
	 * @param string $method   Payment method.
	 * @param float  $fee      Wallet share.
	 * @return int Order id.
	 */
	private function order( $currency, $total, $method, $fee = 0 ) {
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$order->set_payment_method( $method );
		if ( $fee ) {
			$item = new WC_Order_Item_Fee();
			$item->set_name( 'Via wallet' );
			$item->set_total( -$fee );
			$order->add_item( $item );
		}
		$order->set_total( $total );
		$order->save();
		return $order->get_id();
	}

	/**
	 * What is thrown, order currency, active currency, amount worth 50 USD.
	 *
	 * @return array
	 */
	public function cases() {
		return array(
			'Exception, KWD, active USD' => array( 'Exception', 'KWD', 'USD', 15.29 ),
			'Error, INR, active KWD'     => array( 'Error', 'INR', 'KWD', 4150.0 ),
			'Exception, USD, active INR' => array( 'Exception', 'USD', 'INR', 50.0 ),
		);
	}

	/**
	 * Full payment: taken once, and the order can be refunded from its debit.
	 *
	 * @dataProvider cases
	 *
	 * @param string $class    Thrown class.
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_wallet_gateway_debits_once( $class, $currency, $active, $amount ) {
		self::$active = $active;
		$id           = $this->order( $currency, $amount, 'wallet' );
		$this->twice(
			$class,
			function () use ( $id ) {
				do_action( 'woocommerce_pre_payment_complete', $id, '' );
			}
		);
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->assertTrue( woo_wallet()->wallet->is_order_debited( wc_get_order( $id ) ) );
		wc_get_order( $id )->payment_complete();
		$this->assertTrue( wc_get_order( $id )->is_paid() );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
	}

	/**
	 * Partial payment: taken once; cancelled twice: returned once.
	 *
	 * @dataProvider cases
	 *
	 * @param string $class    Thrown class.
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_partial_payment_and_cancel( $class, $currency, $active, $amount ) {
		self::$active = $active;
		$id           = $this->order( $currency, 2 * $amount, 'bacs', $amount );
		$this->twice(
			$class,
			function () use ( $id ) {
				woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
			}
		);
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->twice(
			$class,
			function () use ( $id ) {
				woo_wallet()->wallet->process_cancelled_order( $id );
			}
		);
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Partial payment, one WooCommerce refund handled twice: its share is returned once.
	 *
	 * @dataProvider cases
	 *
	 * @param string $class    Thrown class.
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_partial_payment_refund( $class, $currency, $active, $amount ) {
		self::$active = $active;
		$id           = $this->order( $currency, 2 * $amount, 'bacs', $amount );
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
		add_filter( 'woo_wallet_partial_payment_refund_amount', '__return_zero' );
		$refund = wc_create_refund( array( 'order_id' => $id, 'amount' => $amount ) );
		remove_filter( 'woo_wallet_partial_payment_refund_amount', '__return_zero' );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001, 'Not returned yet.' );
		$this->twice(
			$class,
			function () use ( $id, $refund ) {
				woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
			}
		);
		$this->assertEqualsWithDelta( 175.0, $this->raw(), 0.001 );
	}

	/**
	 * Partial payment raised on a resumed order: old amount returned once, new one taken once.
	 *
	 * @dataProvider cases
	 *
	 * @param string $class    Thrown class.
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_raised_partial_payment( $class, $currency, $active, $amount ) {
		self::$active = $active;
		$id           = $this->order( $currency, 3 * $amount, 'bacs', $amount );
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
		$order = wc_get_order( $id );
		foreach ( $order->get_items( 'fee' ) as $item ) {
			$item->set_total( -2 * $amount );
			$item->save();
		}
		wp_cache_flush();
		$this->twice(
			$class,
			function () use ( $id ) {
				woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
			}
		);
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
		woo_wallet()->wallet->process_cancelled_order( $id );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}

	/**
	 * Top-up: credited once; cancelled twice: taken back once.
	 *
	 * @dataProvider cases
	 *
	 * @param string $class    Thrown class.
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_topup_and_reversal( $class, $currency, $active, $amount ) {
		self::$active = $active;
		$id           = $this->order( $currency, $amount, 'bacs' );
		$order        = wc_get_order( $id );
		$item         = new WC_Order_Item_Product();
		$item->set_product( get_wallet_rechargeable_product() );
		$item->set_subtotal( $amount );
		$item->set_total( $amount );
		$order->add_item( $item );
		$order->save();
		$this->twice(
			$class,
			function () use ( $id ) {
				woo_wallet()->wallet->wallet_credit_purchase( $id );
			}
		);
		$this->assertEqualsWithDelta( 250.0, $this->raw(), 0.01 );
		$this->twice(
			$class,
			function () use ( $id ) {
				woo_wallet()->wallet->reverse_topup_on_status( $id );
			}
		);
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.01 );
	}

	/**
	 * Cashback: credited once; cancelled twice: taken back once.
	 *
	 * @dataProvider cases
	 *
	 * @param string $class    Thrown class.
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_cashback_and_clawback( $class, $currency, $active, $amount ) {
		self::$active = $active;
		update_option( '_wallet_settings_credit', array( 'is_enable_cashback_reward_program' => 'on' ) );
		$id  = $this->order( $currency, 2 * $amount, 'bacs' );
		$fix = function () use ( $amount ) {
			return $amount;
		};
		add_filter( 'woo_wallet_form_order_cashback_amount', $fix );
		$this->assertEqualsWithDelta( $amount, (float) woo_wallet()->cashback->calculate_cashback( false, $id ), 0.001 );
		// An Error stops the calculation before any money moves, so the credit is tried with an Exception.
		$this->twice(
			'Exception',
			function () use ( $id ) {
				woo_wallet()->wallet->wallet_cashback( $id );
			}
		);
		$this->assertEqualsWithDelta( 250.0, $this->raw(), 0.01 );
		$this->twice(
			$class,
			function () use ( $id ) {
				woo_wallet()->wallet->process_cancelled_order( $id );
			}
		);
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.01 );
	}

	/**
	 * Refund of a wallet-paid order: each WooCommerce refund is credited once.
	 */
	public function test_wallet_refund() {
		$id = $this->order( 'INR', 4150.0, 'wallet' );
		wc_get_order( $id )->payment_complete();
		foreach ( array( 'Exception', 'Error' ) as $class ) {
			$this->throw = $class;
			$this->assertNotEmpty( woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $id ), 2075.0, 'x' ), $class );
			$this->throw = '';
			wp_cache_flush();
		}
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		$this->assertFalse( woo_wallet()->wallet->can_refund_to_wallet( wc_get_order( $id ), 2075.0 ) );
	}

	/**
	 * Audit S1: HPOS kept in sync with posts. Deleting a marker saves the order inside
	 * WooCommerce; when that throws, the next marker was never stored.
	 */
	public function test_raised_partial_payment_with_hpos_sync() {
		if ( ! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'HPOS run only.' );
		}
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		$this->assertTrue( \Automattic\WooCommerce\Utilities\OrderUtil::is_custom_order_tables_in_sync() || 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) );
		foreach ( array( 'Error', 'Exception' ) as $class ) {
			$id = $this->order( 'INR', 12450.0, 'bacs', 4150.0 );
			woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
			$order = wc_get_order( $id );
			foreach ( $order->get_items( 'fee' ) as $item ) {
				$item->set_total( -8300.0 );
				$item->save();
			}
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->prefix . 'wc_orders', array( 'date_updated_gmt' => '2020-01-01 00:00:00' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
			wp_cache_flush();
			$this->twice(
				$class,
				function () use ( $id ) {
					woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
				}
			);
			$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001, $class );
			woo_wallet()->wallet->process_cancelled_order( $id );
			$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, $class );
			wp_cache_flush();
		}
	}

	/**
	 * Audit S2: the database refuses to store the claim. Nothing is credited or taken until it can be.
	 *
	 * @dataProvider claims
	 *
	 * @param string $claim  Meta key that cannot be stored.
	 * @param string $path   What is attempted.
	 * @param float  $before Balance that must stay.
	 * @param float  $after  Balance once the claim can be stored.
	 */
	public function test_no_money_moves_without_its_claim( $claim, $path, $before, $after ) {
		if ( 0 === strpos( $path, 'topup' ) ) {
			$id    = $this->order( 'INR', 4150.0, 'bacs' );
			$order = wc_get_order( $id );
			$item  = new WC_Order_Item_Product();
			$item->set_product( get_wallet_rechargeable_product() );
			$item->set_subtotal( 4150.0 );
			$item->set_total( 4150.0 );
			$order->add_item( $item );
			$order->save();
			woo_wallet()->wallet->wallet_credit_purchase( $id );
			$attempt = function () use ( $id ) {
				woo_wallet()->wallet->reverse_topup_on_status( $id );
			};
			if ( 'topup-refund' === $path ) {
				remove_action( 'woocommerce_order_refunded', array( woo_wallet()->wallet, 'reverse_topup_on_refund' ) );
				$refund  = wc_create_refund( array( 'order_id' => $id, 'amount' => 2075.0 ) );
				$attempt = function () use ( $id, $refund ) {
					woo_wallet()->wallet->reverse_topup_on_refund( $id, $refund->get_id() );
				};
			}
		} else {
			$id = $this->order( 'INR', 8300.0, 'bacs', 4150.0 );
			woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
			$attempt = function () use ( $id ) {
				woo_wallet()->wallet->process_cancelled_order( $id );
			};
			if ( 'refund' === $path ) {
				add_filter( 'woo_wallet_partial_payment_refund_amount', '__return_zero' );
				$refund = wc_create_refund( array( 'order_id' => $id, 'amount' => 4150.0 ) );
				remove_filter( 'woo_wallet_partial_payment_refund_amount', '__return_zero' );
				$attempt = function () use ( $id, $refund ) {
					woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
				};
			}
		}
		$this->assertEqualsWithDelta( $before, $this->raw(), 0.001 );
		$order = wc_get_order( $id );
		$order->add_meta_data( '_woo_wallet_started_share', $id . '|INR|50' );
		$order->add_meta_data( '_woo_wallet_started_share', $id . '|INR|100' );
		$order->save();
		$shares = count( $order->get_meta( '_woo_wallet_started_share', false ) );
		$refuse = function ( $q ) use ( $claim ) {
			return preg_match( '/^\s*(INSERT|UPDATE)/i', $q ) && false !== strpos( $q, $claim ) ? '' : $q;
		};
		add_filter( 'query', $refuse );
		$attempt();
		wp_cache_flush();
		$attempt();
		remove_filter( 'query', $refuse );
		wp_cache_flush();
		$this->assertEqualsWithDelta( $before, $this->raw(), 0.001, 'Not without the claim.' );
		$this->assertCount( $shares, wc_get_order( $id )->get_meta( '_woo_wallet_started_share', false ), 'The undo leaves other records alone.' );
		$attempt();
		wp_cache_flush();
		$attempt();
		$this->assertEqualsWithDelta( $after, $this->raw(), 0.001, 'Once, when the claim is stored.' );
	}

	/**
	 * Raised wallet share, and the old marker cannot be deleted: nothing moves until it can.
	 */
	public function test_raised_partial_payment_needs_its_claim() {
		$id = $this->order( 'INR', 12450.0, 'bacs', 4150.0 );
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
		foreach ( wc_get_order( $id )->get_items( 'fee' ) as $item ) {
			$item->set_total( -8300.0 );
			$item->save();
		}
		$attempt = function () use ( $id ) {
			wp_cache_flush();
			try {
				woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
			} catch ( Throwable $e ) {
				return 'stopped';
			}
			return '';
		};
		$refuse  = function ( $q ) {
			return preg_match( '/^\s*DELETE FROM\s+\S*(postmeta|orders_meta)/i', $q ) ? '' : $q;
		};
		add_filter( 'query', $refuse );
		$this->assertSame( 'stopped', $attempt() );
		remove_filter( 'query', $refuse );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$attempt();
		$attempt();
		$this->assertEqualsWithDelta( 100.0, $this->raw(), 0.001 );
	}

	/**
	 * Another payment page records its share while a cancel is under way: that must not refuse
	 * the claim, and the record stays.
	 */
	public function test_unlocked_record_does_not_refuse_a_claim() {
		$id = $this->order( 'INR', 8300.0, 'bacs', 4150.0 );
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
		$done  = false;
		$other = function () use ( $id, &$done ) {
			if ( ! $done ) {
				$done  = true;
				$order = WOO_Wallet_Helper::get_order_for_update( $id );
				$order->add_meta_data( '_woo_wallet_started_share', $id . '|INR|50' );
				$order->save_meta_data();
			}
		};
		add_action( 'woocommerce_before_order_object_save', $other );
		woo_wallet()->wallet->process_cancelled_order( $id );
		remove_action( 'woocommerce_before_order_object_save', $other );
		$this->assertTrue( $done );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
		wp_cache_flush();
		$this->assertContains( $id . '|INR|50', wp_list_pluck( wc_get_order( $id )->get_meta( '_woo_wallet_started_share', false ), 'value' ) );
	}

	/**
	 * Claims.
	 *
	 * @return array
	 */
	public function claims() {
		return array(
			'cancel'          => array( '_woo_wallet_partial_payment_refunded', 'cancel', 150.0, 200.0 ),
			'refund'          => array( '_woo_wallet_partial_refund_ids', 'refund', 150.0, 175.0 ),
			'refund, base counter' => array( '_woo_wallet_partial_refunded_base_total', 'refund', 150.0, 175.0 ),
			'top-up, refund list' => array( '_wc_wallet_topup_reversed_refunds', 'topup-refund', 250.0, 225.0 ),
			'top-up reversal' => array( '_wc_wallet_topup_reversed_amount', 'topup', 250.0, 200.0 ),
		);
	}

	/**
	 * Order debited 50 USD, with 50 USD cashback credited: ledger 200.
	 *
	 * @param string $currency Order currency.
	 * @param float  $amount   Amount worth 50 USD.
	 * @return int Order id.
	 */
	private function debited_order_with_cashback( $currency, $amount ) {
		update_option( '_wallet_settings_credit', array( 'is_enable_cashback_reward_program' => 'on' ) );
		$id  = $this->order( $currency, 2 * $amount, 'bacs', $amount );
		$fix = function () use ( $amount ) {
			return $amount;
		};
		add_filter( 'woo_wallet_form_order_cashback_amount', $fix );
		woo_wallet()->cashback->calculate_cashback( false, $id );
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
		woo_wallet()->wallet->wallet_cashback( $id );
		remove_filter( 'woo_wallet_form_order_cashback_amount', $fix );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.01, 'Debit and cashback.' );
		wp_cache_flush();
		return $id;
	}

	/**
	 * A plugin throws on every order note: cancel still returns the payment, takes the cashback
	 * back and clears its markers.
	 *
	 * @dataProvider cases
	 *
	 * @param string $class    Thrown class.
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_throwing_note_does_not_skip_the_clawback( $class, $currency, $active, $amount ) {
		self::$active = $active;
		$id           = $this->debited_order_with_cashback( $currency, $amount );
		$notes        = 0;
		$boom         = function () use ( $class, &$notes ) {
			++$notes;
			throw new $class( 'note failed' );
		};
		add_filter( 'woocommerce_new_order_note_data', $boom );
		foreach ( array( 1, 2 ) as $i ) {
			try {
				woo_wallet()->wallet->process_cancelled_order( $id );
			} catch ( Throwable $e ) {
				$this->assertSame( 'note failed', $e->getMessage() );
			}
			wp_cache_flush();
			if ( 1 === $i ) {
				$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.01, 'Payment returned and cashback taken back, first time.' );
			}
		}
		remove_filter( 'woocommerce_new_order_note_data', $boom );
		$this->assertGreaterThan( 1, $notes );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.01 );
		$this->assertEmpty( wc_get_order( $id )->get_meta( '_general_cashback_transaction_id' ) );
	}

	/**
	 * The cancel claim cannot be stored: the payment stays, the cashback is taken back all the same.
	 */
	public function test_refused_cancel_claim_still_claws_cashback_back() {
		$id     = $this->debited_order_with_cashback( 'INR', 4150.0 );
		$refuse = function ( $q ) {
			return preg_match( '/^\s*(INSERT|UPDATE)/i', $q ) && false !== strpos( $q, '_woo_wallet_partial_payment_refunded' ) ? '' : $q;
		};
		add_filter( 'query', $refuse );
		woo_wallet()->wallet->process_cancelled_order( $id );
		remove_filter( 'query', $refuse );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.01 );
		wp_cache_flush();
		woo_wallet()->wallet->process_cancelled_order( $id );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.01 );
	}

	/**
	 * A checkout still holds the debit lock (base amount maybe not stored yet): a WooCommerce
	 * refund returns nothing and says so; free again, it returns the exact share.
	 *
	 * @dataProvider cases
	 *
	 * @param string $class    Unused.
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_refund_waits_for_the_debit( $class, $currency, $active, $amount ) {
		self::$active = $active;
		$id           = $this->order( $currency, 2 * $amount, 'bacs', $amount );
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
		add_filter( 'woo_wallet_partial_payment_refund_amount', '__return_zero' );
		$refund = wc_create_refund( array( 'order_id' => $id, 'amount' => $amount ) );
		remove_filter( 'woo_wallet_partial_payment_refund_amount', '__return_zero' );
		$notes = count( wc_get_order_notes( array( 'order_id' => $id ) ) );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_debit_partial_' . $id ) ) );
		add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
		woo_wallet()->wallet->process_cancelled_order( $id );
		remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$other->close();
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		$this->assertCount( $notes + 2, wc_get_order_notes( array( 'order_id' => $id ) ), 'Staff are told.' );
		woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
		$this->assertEqualsWithDelta( 175.0, $this->raw(), 0.001 );
		// Busy again, for a refund already returned, then for an order already returned: no note.
		$notes = count( wc_get_order_notes( array( 'order_id' => $id ) ) );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_debit_partial_' . $id ) );
		add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		woo_wallet()->wallet->process_partial_payment_refund( $id, $refund->get_id() );
		$order = wc_get_order( $id );
		$order->update_meta_data( '_woo_wallet_partial_payment_refunded', true );
		$order->save();
		woo_wallet()->wallet->process_cancelled_order( $id );
		remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$other->query( 'SELECT RELEASE_ALL_LOCKS()' ); // The server frees them some time after close().
		$other->close();
		$this->assertCount( $notes, wc_get_order_notes( array( 'order_id' => $id ) ) );
		foreach ( array( 'debit', 'refund' ) as $lock ) {
			$this->assertSame( '1', (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT IS_FREE_LOCK(%s)', "woo_wallet_{$lock}_partial_{$id}" ) ), $lock ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * The busy note names a way that exists: the Refund button, or, when the wallet line (and
	 * with it the button) is gone, a cancel. Following it returns the payment, once.
	 *
	 * @dataProvider cases
	 *
	 * @param string $class    Unused.
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_busy_note_without_refund_button( $class, $currency, $active, $amount ) {
		self::$active = $active;
		foreach ( array( 'cancelled', 'refunded' ) as $case ) {
			foreach ( array( true, false ) as $has_line ) {
				$id = $this->order( $currency, 2 * $amount, 'bacs', $amount );
				woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
				if ( ! $has_line ) {
					$order = wc_get_order( $id );
					$order->remove_order_items( 'fee' );
					$order->save();
				}
				wp_cache_flush();
				$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
				$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_debit_partial_' . $id ) );
				add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
				if ( 'cancelled' === $case ) {
					wc_get_order( $id )->update_status( 'cancelled' );
				} else {
					wc_create_refund( array( 'order_id' => $id, 'amount' => 2 * $amount ) );
				}
				remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
				$other->close();
				$label = $case . ( $has_line ? ', line' : ', no line' );
				$this->assertSame( $case, wc_get_order( $id )->get_status(), $label );
				$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001, $label );
				$text = implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
				$this->assertStringContainsString( 'the wallet payment was busy', strtolower( $text ), $label );
				$this->assertSame( $has_line, false !== strpos( $text, 'use the Refund button' ), $label );
				$this->assertSame( ! $has_line && 'cancelled' === $case, false !== strpos( $text, 'then to Cancelled' ), $label );
				$this->assertSame( ! $has_line && 'refunded' === $case, false !== strpos( $text, 'status to Cancelled' ), $label );

				foreach ( array( 1, 2 ) as $i ) {
					if ( 'cancelled' === wc_get_order( $id )->get_status() ) {
						wc_get_order( $id )->update_status( 'pending' );
					}
					wc_get_order( $id )->update_status( 'cancelled' );
					$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, $label . ' ' . $i );
				}
			}
		}
	}

	/**
	 * Busy partial refund on an order the customer keeps, wallet line gone: the note does not
	 * send staff to cancel it, and refunding the rest returns the whole wallet payment.
	 * A marker with nothing behind it gets the "review" note, not a promise.
	 */
	public function test_busy_note_on_an_active_order() {
		$busy = function ( $id, $refund_id ) {
			$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_debit_partial_' . $id ) );
			add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
			if ( $refund_id ) {
				wc_create_refund( array( 'order_id' => $id, 'amount' => 4150.0 ) );
			} else {
				woo_wallet()->wallet->process_cancelled_order( $id );
			}
			remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
			$other->close();
			return implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
		};
		$id = $this->order( 'INR', 8300.0, 'bacs', 4150.0 );
		woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $id ) );
		$order = wc_get_order( $id );
		$order->remove_order_items( 'fee' );
		$order->set_status( 'on-hold' );
		$order->save();
		$text = $busy( $id, 1 );
		$this->assertStringContainsString( 'Do not cancel the order only for this share', $text );
		$this->assertStringNotContainsString( 'to Cancelled', $text );
		$this->assertEqualsWithDelta( 150.0, $this->raw(), 0.001 );
		wc_create_refund( array( 'order_id' => $id, 'amount' => 4150.0 ) );
		$this->assertSame( 'refunded', wc_get_order( $id )->get_status() );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001, 'The rest includes the share.' );

		$id    = $this->order( 'INR', 8300.0, 'bacs' );
		$order = wc_get_order( $id );
		$order->update_meta_data( '_partial_pay_through_wallet_compleate', 999999999 );
		$order->save();
		$this->assertStringNotContainsString( 'was busy', $busy( $id, 0 ) );
		$this->assertEqualsWithDelta( 200.0, $this->raw(), 0.001 );
	}
}
