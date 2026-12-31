<?php
/**
 * Cashback of a cancelled order (F4, F5; 1.7.7).
 *
 * F4: a cancel took back what was left of a partly spent cashback and forgot the spent part, so
 * a reopened order was credited in full again. F5: cashback could be credited to an order that
 * was cancelled meanwhile. Asserts the raw ledger SUM.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Wallet::wallet_cashback
 * @covers Woo_Wallet_Wallet::process_cancelled_order
 * @covers Woo_Wallet_Wallet::adjust_cashback
 */
class Test_Cashback_Reopen extends WP_UnitTestCase {

	/**
	 * Active storefront currency.
	 *
	 * @var string
	 */
	public static $active = 'USD';

	/**
	 * Customer.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * General cashback, order currency.
	 *
	 * @var float
	 */
	private $general = 0;

	/**
	 * Coupon cashback, order currency.
	 *
	 * @var float
	 */
	private $coupon = 0;

	/**
	 * Base USD, test FX provider, cashback on.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		delete_option( '_wallet_settings_general' );
		update_option( '_wallet_settings_credit', array( 'is_enable_cashback_reward_program' => 'on' ) );
		self::$active  = 'USD';
		$this->general = 0;
		$this->coupon  = 0;
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-reopen';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Cashback_Reopen::$active;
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
		add_filter( 'woo_wallet_form_order_cashback_amount', array( $this, 'general' ) );
	}

	/**
	 * Remove fakes.
	 */
	public function tear_down() {
		remove_filter( 'woo_wallet_form_order_cashback_amount', array( $this, 'general' ) );
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-reopen' );
		delete_option( '_wallet_settings_credit' );
		parent::tear_down();
	}

	/**
	 * General cashback of every order.
	 *
	 * @return float
	 */
	public function general() {
		return $this->general;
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
	 * Unpaid order; its coupon pays $this->coupon as cashback.
	 *
	 * @param string $currency Currency.
	 * @return int Order id.
	 */
	private function order( $currency ) {
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$order->set_payment_method( 'bacs' );
		if ( $this->coupon ) {
			$code   = 'cb' . wp_generate_password( 8, false );
			$coupon = new WC_Coupon();
			$coupon->set_code( $code );
			$coupon->set_amount( 1 );
			$coupon->update_meta_data( '_is_coupon_cashback', 'yes' );
			$coupon->save();
			$item = new WC_Order_Item_Coupon();
			$item->set_code( $code );
			$item->set_discount( $this->coupon );
			$order->add_item( $item );
		}
		$order->set_total( 1000 );
		$order->save();
		return $order->get_id();
	}

	/**
	 * Real status change, as a new request.
	 *
	 * @param int    $id     Order id.
	 * @param string $status Status.
	 */
	private function status( $id, $status ) {
		wp_cache_flush();
		wc_get_order( $id )->update_status( $status );
	}

	/**
	 * Spend USD.
	 *
	 * @param float $usd Amount.
	 */
	private function spend( $usd ) {
		$this->assertNotEmpty( woo_wallet()->wallet->debit( $this->user_id, $usd, 'spend', array( 'currency' => 'USD' ) ) );
	}

	/**
	 * Order currency, active currency, amount worth 10 USD.
	 *
	 * @return array
	 */
	public function currencies() {
		return array(
			'KWD, active INR' => array( 'KWD', 'INR', 3.058 ),
			'INR, active KWD' => array( 'INR', 'KWD', 830.0 ),
			'USD, active INR' => array( 'USD', 'INR', 10.0 ),
		);
	}

	/**
	 * F4: 10 credited, 8 spent, cancel takes 2. Every reopen gives 2, not 10; every cancel takes it back.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $ten      10 USD.
	 */
	public function test_reopen_after_partial_clawback_does_not_recredit_spent_part( $currency, $active, $ten ) {
		self::$active  = $active;
		$this->general = $ten;
		$id            = $this->order( $currency );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 10.0, $this->raw(), 0.001 );
		$this->spend( 8 );
		foreach ( array( 1, 2 ) as $round ) {
			$this->status( $id, 'cancelled' );
			$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001, "Cancel $round" );
			$this->status( $id, 'processing' );
			$this->status( $id, 'completed' );
			$this->assertEqualsWithDelta( 2.0, $this->raw(), 0.001, "Reopen $round: 2 + 8 spent = 10." );
		}
		// Spends 1 more, cancel, tops up, reopen: 9 kept, 1 due.
		$this->spend( 1 );
		$this->status( $id, 'cancelled' );
		woo_wallet()->wallet->credit( $this->user_id, 100, 'top-up', array( 'currency' => 'USD' ) );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 101.0, $this->raw(), 0.001 );
	}

	/**
	 * Nothing spent, or everything spent: as before.
	 */
	public function test_reopen_with_nothing_or_all_spent() {
		$this->general = 830.0;
		$id            = $this->order( 'INR' );
		$this->status( $id, 'processing' );
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 10.0, $this->raw(), 0.001 );
		$this->spend( 10 );
		$this->status( $id, 'cancelled' );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
	}

	/**
	 * General 5 + coupon 10, 8 of the 15 spent: a reopen gives the other 7, also when run again.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $ten      10 USD.
	 */
	public function test_reopen_with_coupon_cashback( $currency, $active, $ten ) {
		self::$active  = $active;
		$this->general = $ten / 2;
		$this->coupon  = $ten;
		$id            = $this->order( $currency );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 15.0, $this->raw(), 0.001 );
		$this->spend( 8 );
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
		$this->status( $id, 'processing' );
		$this->status( $id, 'completed' );
		$this->assertEqualsWithDelta( 7.0, $this->raw(), 0.011 );
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
	}

	/**
	 * Recalculate after a reopen: the kept 8 counts, so 10 due means no change, 12 due means 2.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $ten      10 USD.
	 */
	public function test_recalculate_counts_the_kept_part( $currency, $active, $ten ) {
		self::$active  = $active;
		$this->general = $ten;
		$id            = $this->order( $currency );
		$this->status( $id, 'processing' );
		$this->spend( 8 );
		$this->status( $id, 'cancelled' );
		$this->status( $id, 'processing' );
		wp_cache_flush();
		woo_wallet()->wallet->adjust_cashback( wc_get_order( $id ), 1, 'manual_recalculate', $ten );
		$this->assertEqualsWithDelta( 2.0, $this->raw(), 0.001 );
		woo_wallet()->wallet->adjust_cashback( wc_get_order( $id ), 1, 'manual_recalculate', 1.2 * $ten );
		$this->assertEqualsWithDelta( 4.0, $this->raw(), 0.011 );
	}

	/**
	 * The admin's Recalculate after a reopen, with the coupon still there and with it removed.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $ten      10 USD.
	 */
	public function test_admin_recalculate_after_reopen( $currency, $active, $ten ) {
		if ( ! class_exists( 'Woo_Wallet_Admin' ) ) {
			require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
		}
		self::$active  = $active;
		$this->general = $ten / 2;
		$this->coupon  = $ten;
		$id            = $this->order( $currency );
		$this->status( $id, 'processing' );
		$this->spend( 8 );
		$this->status( $id, 'cancelled' );
		$this->status( $id, 'processing' );
		$before = $this->raw();
		$this->assertEqualsWithDelta( 7.0, $before, 0.011 );
		$admin  = ( new ReflectionClass( 'Woo_Wallet_Admin' ) )->newInstanceWithoutConstructor();
		foreach ( array( false, true ) as $remove ) {
			$order = wc_get_order( $id );
			if ( $remove ) {
				$order->remove_order_items( 'coupon' );
				$order->save();
			}
			wp_cache_flush();
			$admin->recalculate_order_cashback( wc_get_order( $id ) );
			$this->assertEqualsWithDelta( $before, $this->raw(), 0.011, $remove ? 'Coupon removed' : 'Coupon there' );
		}
	}

	/**
	 * Audit K1: a reopen credits only the coupon part, Recalculate adds general cashback; the
	 * next paid status must not credit the general part again.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $ten      10 USD.
	 */
	public function test_recalculate_then_completed_credits_once( $currency, $active, $ten ) {
		self::$active  = $active;
		$this->general = $ten / 2;
		$this->coupon  = $ten;
		$id            = $this->order( $currency );
		$this->status( $id, 'processing' );
		$this->spend( 8 );
		$this->status( $id, 'cancelled' );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 7.0, $this->raw(), 0.011 );
		$this->general = $ten;
		wp_cache_flush();
		if ( ! class_exists( 'Woo_Wallet_Admin' ) ) {
			require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
		}
		// The admin action: it also stores the new general amount, which the next status reads.
		( new ReflectionClass( 'Woo_Wallet_Admin' ) )->newInstanceWithoutConstructor()->recalculate_order_cashback( wc_get_order( $id ) );
		$this->assertEqualsWithDelta( 12.0, $this->raw(), 0.011, '8 kept + 12 = 20.' );
		$this->status( $id, 'completed' );
		$this->assertEqualsWithDelta( 12.0, $this->raw(), 0.011 );
	}

	/**
	 * Audit K2: the kept part cannot be stored: a reopen credits nothing rather than everything.
	 */
	public function test_kept_part_not_stored() {
		$this->general = 830.0;
		$id            = $this->order( 'INR' );
		$this->status( $id, 'processing' );
		$this->spend( 8 );
		$refuse = function ( $q ) {
			return preg_match( '/^\s*(INSERT|UPDATE)/i', $q ) && false !== strpos( $q, '_cashback_kept_after_cancel' ) ? '' : $q;
		};
		add_filter( 'query', $refuse );
		$this->status( $id, 'cancelled' );
		remove_filter( 'query', $refuse );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
	}

	/**
	 * Audit K3: the order moves to another customer, who kept nothing.
	 */
	public function test_reassigned_order_gets_its_full_cashback() {
		$this->general = 830.0;
		$id            = $this->order( 'INR' );
		$this->status( $id, 'processing' );
		$this->spend( 8 );
		$this->status( $id, 'cancelled' );
		$this->user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$order         = wc_get_order( $id );
		$order->set_customer_id( $this->user_id );
		$order->save();
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 10.0, $this->raw(), 0.001 );
	}

	/**
	 * K6: a half refund took back half the cashback. After cancel and reopen only the other half
	 * is due, every time; a later quarter refund takes a quarter of the whole (K5).
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $ten      10 USD.
	 */
	public function test_reopen_after_a_refund_took_its_share( $currency, $active, $ten ) {
		update_option( '_wallet_settings_credit', array( 'is_enable_cashback_reward_program' => 'on', 'cashback_clawback_on_refund' => 'on' ) );
		self::$active  = $active;
		$this->general = $ten;
		$id            = $this->order( $currency );
		$this->status( $id, 'processing' );
		wc_create_refund( array( 'order_id' => $id, 'amount' => 500 ) );
		$this->assertEqualsWithDelta( 5.0, $this->raw(), 0.001, 'Half refund.' );
		foreach ( array( 1, 2 ) as $round ) {
			$this->status( $id, 'cancelled' );
			$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001, "Cancel $round" );
			$this->status( $id, 'processing' );
			$this->assertEqualsWithDelta( 5.0, $this->raw(), 0.001, "Reopen $round" );
		}
		wc_create_refund( array( 'order_id' => $id, 'amount' => 250 ) );
		$this->assertEqualsWithDelta( 2.5, $this->raw(), 0.011, 'Quarter refund.' );
		// Spends 1 of the 2.5 left: 7.5 taken by refunds + 1 spent, 1.5 due.
		$this->spend( 1 );
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 1.5, $this->raw(), 0.011 );
	}

	/**
	 * A copy of the order (duplicator, renewal) does not inherit what the original kept.
	 */
	public function test_copied_order_gets_its_full_cashback() {
		$this->general = 830.0;
		$id            = $this->order( 'INR' );
		$this->status( $id, 'processing' );
		$this->spend( 8 );
		$this->status( $id, 'cancelled' );
		$copy = wc_get_order( $this->order( 'INR' ) );
		wp_cache_flush();
		foreach ( wc_get_order( $id )->get_meta_data() as $meta ) {
			$copy->add_meta_data( $meta->key, $meta->value );
		}
		$copy->save();
		$this->status( $copy->get_id(), 'processing' );
		$this->assertEqualsWithDelta( 10.0, $this->raw(), 0.001 );
	}

	/**
	 * F5: the paid hook arrives after the order was cancelled, refunded, failed or trashed.
	 *
	 * @dataProvider dead_statuses
	 *
	 * @param string $status Status.
	 */
	public function test_late_cashback_is_not_credited( $status ) {
		$this->general = 830.0;
		$this->coupon  = 830.0;
		$id            = $this->order( 'INR' );
		$this->status( $id, $status );
		wp_cache_flush();
		woo_wallet()->wallet->wallet_cashback( $id );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
		woo_wallet()->wallet->adjust_cashback( wc_get_order( $id ), 1, 'manual_recalculate', 830.0 );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001, 'Recalculate.' );
	}

	/**
	 * Statuses without cashback.
	 *
	 * @return array
	 */
	public function dead_statuses() {
		return array( array( 'cancelled' ), array( 'refunded' ), array( 'failed' ), array( 'trash' ) );
	}

	/**
	 * F5: the order is cancelled by another request while the cashback is being credited, and that
	 * request gave up waiting: the credit takes itself back.
	 */
	public function test_cancelled_during_the_credit() {
		$this->general = 830.0;
		$id            = $this->order( 'INR' );
		$cancel        = function () use ( $id, &$cancel ) {
			remove_action( 'woo_wallet_transaction_recorded', $cancel );
			global $wpdb; // Another request: this one's order object does not know.
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'wc-cancelled' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB
			$wpdb->update( $wpdb->prefix . 'wc_orders', array( 'status' => 'wc-cancelled' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
		};
		add_action( 'woo_wallet_transaction_recorded', $cancel );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.001 );
		$this->assertCount( 2, get_wallet_transactions( array( 'user_id' => $this->user_id ) ), 'Credited, then taken back.' );
	}

	/**
	 * F5: a cancel that cannot get the cashback lock says so, also when no cashback is seen yet.
	 */
	public function test_busy_cancel_leaves_a_note() {
		$id    = $this->order( 'INR' );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', 'woo_wallet_cashback_' . $id ) );
		add_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$this->status( $id, 'cancelled' );
		remove_filter( 'woo_wallet_db_lock_timeout', '__return_zero' );
		$other->close();
		$this->assertStringContainsString( 'cashback of this order was busy', implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) ) );
	}

	/**
	 * The debit that took back the cashback of a cancelled order cannot be deleted: a reopen
	 * credits the cashback again, so the customer had it twice.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency at the reopen.
	 * @param float  $ten      10 USD in the order currency.
	 */
	public function test_cancel_debit_cannot_be_deleted( $currency, $active, $ten ) {
		global $wpdb;
		$this->general = $ten;
		$id            = $this->order( $currency );
		$this->status( $id, 'completed' );
		$this->assertEqualsWithDelta( 10.0, $this->raw(), 0.01 );
		self::$active = $active;
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.01 );
		$debit = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(transaction_id) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND type='debit'", $this->user_id ) ); // phpcs:ignore WordPress.DB
		$this->assertWPError( woo_wallet()->wallet->get_delete_refusal( $debit ) );
		$this->assertWPError( woo_wallet()->wallet->delete_transaction( $debit ) );
		$this->status( $id, 'completed' );
		$this->assertEqualsWithDelta( 10.0, $this->raw(), 0.01, 'Once.' );

		// Both rows of a cancelled order can go: the credit first, then the debit.
		$this->status( $id, 'cancelled' );
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT transaction_id FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d ORDER BY transaction_id DESC LIMIT 2", $this->user_id ) ); // phpcs:ignore WordPress.DB
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $rows[1] ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $rows[0] ) );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.01 );
		$this->status( $id, 'completed' );
		$this->assertEqualsWithDelta( 10.0, $this->raw(), 0.01, 'Still once.' );
	}

	/**
	 * Cashback lowered by Recalculate, then the order cancelled: the debit that lowered it cannot be
	 * deleted either, or the reopened order gives more than its cashback.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency at the reopen.
	 * @param float  $ten      10 USD in the order currency.
	 */
	public function test_adjustment_debit_cannot_be_deleted_after_a_cancel( $currency, $active, $ten ) {
		$this->general = $ten;
		$id            = $this->order( $currency );
		$this->status( $id, 'completed' );
		$this->general = 0.7 * $ten;
		woo_wallet()->cashback->calculate_cashback( false, $id, true ); // As Recalculate does.
		$adjustment = woo_wallet()->wallet->adjust_cashback( wc_get_order( $id ), 0, '', $this->general );
		$this->assertEqualsWithDelta( 7.0, $this->raw(), 0.01 );
		self::$active = $active;
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 0.0, $this->raw(), 0.01 );
		foreach ( array( false, true ) as $hard ) {
			$this->assertWPError( woo_wallet()->wallet->delete_transaction( $adjustment, $hard ) );
		}
		$this->status( $id, 'completed' );
		$this->assertEqualsWithDelta( 7.0, $this->raw(), 0.01 );
	}
}
