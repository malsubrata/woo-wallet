<?php
/**
 * Copied orders and edited wallet orders (R2, R3, M5, T6; 1.7.7).
 *
 * Order duplicators and renewals copy order meta. A copy must not use, or give back, the wallet
 * money of the original. And a wallet payment must not complete an order whose total has grown
 * since. Asserts the raw ledger SUM; the active currency differs from base.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers WOO_Wallet_Helper::drop_copied_wallet_records
 * @covers Woo_Wallet_Wallet::is_order_debited
 * @covers Woo_Wallet_Wallet::hold_underpaid_partial_payment_status
 */
class Test_Copied_Order extends WP_UnitTestCase {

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
	 * Base USD, test FX provider, 1000 USD in the wallet.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		delete_option( '_wallet_settings_general' );
		delete_option( '_wallet_settings_credit' );
		self::$active = 'USD';
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-copy';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Copied_Order::$active;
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
		woo_wallet()->wallet->credit( $this->user_id, 1000, 'seed', array( 'currency' => 'USD' ) );
	}

	/**
	 * Remove fakes.
	 */
	public function tear_down() {
		remove_all_filters( 'woo_wallet_form_order_cashback_amount' );
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-copy' );
		delete_option( '_wallet_settings_general' );
		delete_option( '_wallet_settings_credit' );
		parent::tear_down();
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
	 * Unpaid order.
	 *
	 * @param string $currency Currency.
	 * @param float  $total    Total.
	 * @param string $method   Gateway.
	 * @param float  $share    Wallet share (fee line).
	 * @param bool   $topup    Top-up order.
	 * @return int
	 */
	private function order( $currency, $total, $method, $share = 0, $topup = false ) {
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$order->set_payment_method( $method );
		if ( $share ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( 'Via wallet' );
			$fee->set_amount( -$share );
			$fee->set_total( -$share );
			$fee->add_meta_data( '_legacy_fee_key', '_via_wallet_partial_payment', true );
			$order->add_item( $fee );
		}
		if ( $topup ) {
			$item = new WC_Order_Item_Product();
			$item->set_product_id( get_wallet_rechargeable_product()->get_id() );
			$item->set_quantity( 1 );
			$item->set_subtotal( $total );
			$item->set_total( $total );
			$order->add_item( $item );
		}
		$order->set_total( $total - $share );
		$order->save();
		return $order->get_id();
	}

	/**
	 * What order duplicators do: new pending order, same items, all meta and the transaction id.
	 *
	 * @param int  $id     Original.
	 * @param bool $legacy True: both orders are without the owner id, as before 1.7.7.
	 * @return int
	 */
	private function copy( $id, $legacy = false ) {
		wp_cache_flush();
		$from = wc_get_order( $id );
		if ( $legacy ) {
			$from->delete_meta_data( '_woo_wallet_records_order_id' );
			$from->save();
		}
		$to = new WC_Order();
		$to->set_customer_id( $from->get_customer_id() );
		$to->set_currency( $from->get_currency() );
		$to->set_payment_method( $from->get_payment_method() );
		$to->set_transaction_id( $from->get_transaction_id() );
		$to->set_total( $from->get_total( 'edit' ) );
		foreach ( $from->get_items( array( 'line_item', 'fee' ) ) as $item ) {
			$new = clone $item;
			$new->set_id( 0 );
			$to->add_item( $new );
		}
		foreach ( $from->get_meta_data() as $meta ) {
			$to->add_meta_data( $meta->key, $meta->value );
		}
		if ( $legacy ) {
			$to->set_date_created( time() + MINUTE_IN_SECONDS ); // The transaction is older than the copy.
		}
		$to->save();
		wp_cache_flush();
		return $to->get_id();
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
		wp_cache_flush();
	}

	/**
	 * Notes of an order.
	 *
	 * @param int $id Order id.
	 * @return string
	 */
	private function notes( $id ) {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
	}

	/**
	 * Order currency, active currency, units per USD, made before 1.7.7.
	 *
	 * @return array
	 */
	public function currencies() {
		return array(
			'KWD, active INR'         => array( 'KWD', 'INR', 0.3058, false ),
			'INR, active KWD'         => array( 'INR', 'KWD', 83.0, false ),
			'USD, active INR'         => array( 'USD', 'INR', 1.0, false ),
			'INR, active KWD, legacy' => array( 'INR', 'KWD', 83.0, true ),
		);
	}

	/**
	 * T6: cancelling a copied top-up leaves the original's credit; paying it credits its own.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $rate     Units per USD.
	 * @param bool   $legacy   Made before 1.7.7.
	 */
	public function test_copied_topup( $currency, $active, $rate, $legacy ) {
		self::$active = $active;
		$id           = $this->order( $currency, 100 * $rate, 'bacs', 0, true );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 1100.0, $this->raw(), 0.001 );

		$unpaid = $this->copy( $id, $legacy );
		$this->status( $unpaid, 'cancelled' );
		$this->assertEqualsWithDelta( 1100.0, $this->raw(), 0.001, 'The copy never credited anything.' );

		$paid = $this->copy( $id, $legacy );
		$this->status( $paid, 'processing' );
		$this->status( $paid, 'completed' );
		$this->assertEqualsWithDelta( 1200.0, $this->raw(), 0.001, 'The paid copy is credited, once.' );
		$this->status( $paid, 'cancelled' );
		$this->assertEqualsWithDelta( 1100.0, $this->raw(), 0.001 );
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.001, 'The original keeps its own records.' );
	}

	/**
	 * A copy of a taken-back top-up is a new top-up.
	 */
	public function test_copy_of_a_reversed_topup_is_credited() {
		$id = $this->order( 'USD', 100, 'bacs', 0, true );
		$this->status( $id, 'processing' );
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.001 );
		$copy = $this->copy( $id );
		$this->status( $copy, 'processing' );
		$this->assertEqualsWithDelta( 1100.0, $this->raw(), 0.001 );
	}

	/**
	 * Same class: a copy gets its own cashback, and cancelling it leaves the original's.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $rate     Units per USD.
	 * @param bool   $legacy   Made before 1.7.7.
	 */
	public function test_copied_cashback( $currency, $active, $rate, $legacy ) {
		self::$active = $active;
		update_option( '_wallet_settings_credit', array( 'is_enable_cashback_reward_program' => 'on' ) );
		add_filter(
			'woo_wallet_form_order_cashback_amount',
			function () use ( $rate ) {
				return 10 * $rate;
			}
		);
		$id = $this->order( $currency, 100 * $rate, 'bacs' );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 1010.0, $this->raw(), 0.001 );

		$unpaid = $this->copy( $id, $legacy );
		$this->status( $unpaid, 'cancelled' );
		$this->assertEqualsWithDelta( 1010.0, $this->raw(), 0.001, 'The copy never earned anything.' );
		$paid = $this->copy( $id, $legacy );
		$this->status( $paid, 'processing' );
		$this->assertEqualsWithDelta( 1020.0, $this->raw(), 0.001 );
		$this->status( $paid, 'cancelled' );
		$this->assertEqualsWithDelta( 1010.0, $this->raw(), 0.001 );
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.001 );
	}

	/**
	 * R3: the copied debit marker does not pay the copy's wallet share.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $rate     Units per USD.
	 * @param bool   $legacy   Made before 1.7.7.
	 */
	public function test_copied_partial_payment_marker_does_not_skip_the_debit( $currency, $active, $rate, $legacy ) {
		self::$active = $active;
		$id           = $this->order( $currency, 100 * $rate, 'bacs', 50 * $rate );
		woo_wallet()->wallet->debit_partial_payment_before_order_pay( wc_get_order( $id ) );
		$this->assertEqualsWithDelta( 950.0, $this->raw(), 0.01 );

		$copy = $this->copy( $id, $legacy );
		woo_wallet()->wallet->debit_partial_payment_before_order_pay( wc_get_order( $copy ) );
		wc_clear_notices();
		$this->assertEqualsWithDelta( 900.0, $this->raw(), 0.01, 'Its own share.' );
		wp_cache_flush();
		wc_get_order( $copy )->payment_complete();
		$this->assertTrue( wc_get_order( $copy )->is_paid() );
		$this->status( $copy, 'cancelled' );
		$this->assertEqualsWithDelta( 950.0, $this->raw(), 0.01 );
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.01 );
	}

	/**
	 * M5: a copy of a cancelled, refunded order is not held for the original's refund.
	 */
	public function test_duplicated_order_does_not_inherit_refund_flags() {
		$id = $this->order( 'USD', 100, 'bacs', 50 );
		woo_wallet()->wallet->debit_partial_payment_before_order_pay( wc_get_order( $id ) );
		$this->status( $id, 'cancelled' );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.01 );

		$copy = $this->copy( $id );
		woo_wallet()->wallet->debit_partial_payment_before_order_pay( wc_get_order( $copy ) );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
		$this->assertEqualsWithDelta( 950.0, $this->raw(), 0.01 );
		wp_cache_flush();
		wc_get_order( $copy )->payment_complete();
		$this->assertTrue( wc_get_order( $copy )->is_paid() );
	}

	/**
	 * A copy of a fully wallet-paid order pays for itself, also when the debit has no link (before 1.7.6).
	 */
	public function test_copy_of_a_wallet_paid_order_is_charged() {
		global $wpdb;
		$id = $this->order( 'USD', 100, 'wallet' );
		wc_get_order( $id )->payment_complete();
		$this->assertEqualsWithDelta( 900.0, $this->raw(), 0.01 );
		$linked = $this->copy( $id );
		wc_get_order( $linked )->payment_complete();
		$this->assertEqualsWithDelta( 800.0, $this->raw(), 0.01 );

		$tx = wc_get_order( $id )->get_transaction_id();
		$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $tx, 'meta_key' => '_order_payment_order_id' ) ); // phpcs:ignore WordPress.DB
		$unlinked = $this->copy( $id, true );
		wc_get_order( $unlinked )->payment_complete();
		$this->assertEqualsWithDelta( 700.0, $this->raw(), 0.01 );
		// The original is still paid.
		$this->status( $id, 'pending' );
		wc_get_order( $id )->payment_complete();
		$this->assertEqualsWithDelta( 700.0, $this->raw(), 0.01 );
	}

	/**
	 * Not copies: the "1" the first versions stored, and transaction ids used again after the
	 * wallet tables were emptied. These orders keep their records.
	 */
	public function test_old_orders_sharing_a_value_keep_their_records() {
		foreach ( array( 1, 2 ) as $i ) {
			$id    = $this->order( 'USD', 100, 'bacs', 50 );
			$order = wc_get_order( $id );
			$order->update_meta_data( '_partial_pay_through_wallet_compleate', '1' );
			$order->save();
			wp_cache_flush();
			$this->assertSame( '1', (string) WOO_Wallet_Helper::get_order_for_update( $id )->get_meta( '_partial_pay_through_wallet_compleate' ), "Order $i" );
		}

		$old = wc_get_order( $this->order( 'USD', 100, 'bacs', 0, true ) );
		$new = $this->order( 'USD', 100, 'bacs', 0, true );
		$row = wc_get_order( $new );
		$row->set_date_created( time() - DAY_IN_SECONDS );
		$row->save();
		$this->status( $new, 'processing' );
		$this->assertEqualsWithDelta( 1100.0, $this->raw(), 0.001 );
		$row = wc_get_order( $new );
		$old->update_meta_data( '_wallet_payment_transaction_id', $row->get_meta( '_wallet_payment_transaction_id' ) );
		$old->save();
		$row->delete_meta_data( '_woo_wallet_records_order_id' );
		$row->save();
		$this->status( $new, 'completed' );
		$this->assertEqualsWithDelta( 1100.0, $this->raw(), 0.001, 'Credited once.' );
		$this->status( $new, 'cancelled' );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.001, 'And taken back.' );
	}

	/**
	 * A copy made before 1.7.7 with a copied partial payment, which has earned its own cashback
	 * (or credited its own top-up) since: only the copied records go.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $rate     Units per USD.
	 */
	public function test_legacy_copy_keeps_what_it_earned_itself( $currency, $active, $rate ) {
		self::$active = $active;
		$id           = $this->order( $currency, 100 * $rate, 'bacs', 50 * $rate );
		woo_wallet()->wallet->debit_partial_payment_before_order_pay( wc_get_order( $id ) );
		$this->assertEqualsWithDelta( 950.0, $this->raw(), 0.01 );
		foreach ( array( 'completed', 'cancelled' ) as $next ) {
			$copy = $this->copy( $id, true );
			$tx   = woo_wallet()->wallet->credit( $this->user_id, 10, 'cashback', array( 'for' => 'cashback', 'currency' => 'USD' ) );
			$own  = wc_get_order( $copy );
			$own->update_meta_data( '_general_cashback_transaction_id', array( $tx ) );
			$own->save();
			$this->assertEqualsWithDelta( 960.0, $this->raw(), 0.01 );
			update_option( '_wallet_settings_credit', array( 'is_enable_cashback_reward_program' => 'on' ) );
			$ten = function () use ( $rate ) {
				return 10 * $rate;
			};
			add_filter( 'woo_wallet_form_order_cashback_amount', $ten );
			WOO_Wallet_Helper::get_order_for_update( $copy );
			wp_cache_flush();
			$this->assertSame( '', wc_get_order( $copy )->get_meta( '_partial_pay_through_wallet_compleate' ), 'The original\'s.' );
			if ( 'completed' === $next ) {
				woo_wallet()->wallet->wallet_cashback( $copy );
				$this->assertEqualsWithDelta( 960.0, $this->raw(), 0.01, 'Credited once.' );
				wp_cache_flush();
			}
			woo_wallet()->wallet->process_cancelled_order( $copy );
			$this->assertEqualsWithDelta( 950.0, $this->raw(), 0.01, 'Taken back.' );
			remove_filter( 'woo_wallet_form_order_cashback_amount', $ten );
		}
	}

	/**
	 * An imported order carries an id that this store gives to another order later.
	 */
	public function test_imported_order_keeps_its_records_when_the_id_is_used_later() {
		$id = $this->order( 'USD', 100, 'bacs', 0, true );
		$this->status( $id, 'processing' );
		$this->assertEqualsWithDelta( 1100.0, $this->raw(), 0.001 );
		$later = wc_get_order( $this->order( 'USD', 5, 'bacs' ) );
		$later->set_date_created( time() + HOUR_IN_SECONDS );
		$later->update_meta_data( '_woo_wallet_records_order_id', $later->get_id() );
		$later->save();
		$order = wc_get_order( $id );
		$order->update_meta_data( '_woo_wallet_records_order_id', $later->get_id() );
		$order->save();
		$this->status( $id, 'completed' );
		$this->assertEqualsWithDelta( 1100.0, $this->raw(), 0.001, 'Credited once.' );
		$this->assertSame( $id, (int) wc_get_order( $id )->get_meta( '_woo_wallet_records_order_id' ) );
	}

	/**
	 * Checkout stores the cashback amount before the wallet share is taken: that must not make a
	 * copied marker the copy's own.
	 */
	public function test_other_order_data_does_not_adopt_copied_records() {
		$id = $this->order( 'USD', 100, 'bacs', 50 );
		woo_wallet()->wallet->debit_partial_payment_before_order_pay( wc_get_order( $id ) );
		$copy = $this->copy( $id, true );
		WOO_Wallet_Helper::update_order_meta_data( $copy, '_wallet_cashback', 1 );
		wp_cache_flush();
		woo_wallet()->wallet->debit_partial_payment_before_order_pay( wc_get_order( $copy ) );
		$this->assertEqualsWithDelta( 900.0, $this->raw(), 0.01 );
	}

	/**
	 * A copy with a lower total does not get the cashback stored for the original.
	 */
	public function test_copy_does_not_keep_the_stored_cashback_amount() {
		$id = $this->order( 'USD', 100, 'bacs' );
		$o  = wc_get_order( $id );
		$o->update_meta_data( '_wallet_cashback', 10 );
		$o->update_meta_data( '_wallet_cashback_currency', 'USD' );
		$o->update_meta_data( '_coupon_cashback_amount', 10 );
		$o->save();
		WOO_Wallet_Helper::save_order_money_state( $o );
		update_option( '_wallet_settings_credit', array( 'is_enable_cashback_reward_program' => 'on' ) );
		$copy = $this->copy( $id );
		$this->status( $copy, 'processing' );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.001, 'No rule and no coupon on the copy: nothing.' );
	}

	/**
	 * An imported order (new id, the original is gone) keeps its records: no second credit.
	 */
	public function test_moved_order_keeps_its_records() {
		$id = $this->order( 'USD', 100, 'bacs', 0, true );
		$this->status( $id, 'processing' );
		$moved = $this->copy( $id );
		wc_get_order( $id )->delete( true );
		$this->status( $moved, 'processing' );
		$this->status( $moved, 'completed' );
		$this->assertEqualsWithDelta( 1100.0, $this->raw(), 0.001 );
	}

	/**
	 * R2: an item added after a full wallet payment; paying again takes nothing, so hold the order.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $rate     Units per USD.
	 */
	public function test_raised_total_is_held( $currency, $active, $rate ) {
		self::$active = $active;
		$id           = $this->order( $currency, 100 * $rate, 'wallet' );
		wc_get_order( $id )->payment_complete();
		$this->assertTrue( wc_get_order( $id )->is_paid(), 'A normal payment is not held.' );
		$this->assertEqualsWithDelta( 900.0, $this->raw(), 0.01 );

		$this->status( $id, 'pending' );
		$order = wc_get_order( $id );
		$order->set_total( 130 * $rate );
		$order->save();
		wp_cache_flush();
		wc_get_order( $id )->payment_complete();
		$this->assertSame( 'on-hold', wc_get_order( $id )->get_status() );
		$this->assertEqualsWithDelta( 900.0, $this->raw(), 0.01 );
		$this->assertStringContainsString( 'Collect the difference', $this->notes( $id ) );

		$this->status( $id, 'processing' );
		$this->assertTrue( wc_get_order( $id )->is_paid(), 'Staff decide.' );
	}

	/**
	 * Same or lower total: completes as before.
	 */
	public function test_same_or_lowered_total_is_not_held() {
		foreach ( array( 100, 70 ) as $total ) {
			$id = $this->order( 'USD', 100, 'wallet' );
			wc_get_order( $id )->payment_complete();
			$this->status( $id, 'pending' );
			$order = wc_get_order( $id );
			$order->set_total( $total );
			$order->save();
			wp_cache_flush();
			wc_get_order( $id )->payment_complete();
			$this->assertTrue( wc_get_order( $id )->is_paid() );
		}
		$this->assertEqualsWithDelta( 800.0, $this->raw(), 0.01 );
	}
}
