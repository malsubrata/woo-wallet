<?php
/**
 * Partial payments debited before 1.7.6 have no link to their order (N2; 1.7.7): deleting the
 * debit and cancelling or refunding the order, in either order, returned the money twice.
 * Asserts the raw ledger SUM; the active currency differs from base.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Wallet::delete_transaction
 * @covers Woo_Wallet_Wallet::get_delete_refusal
 * @covers Woo_Wallet_Wallet::keep_partial_payment_return
 */
class Test_Legacy_Partial_Debit extends WP_UnitTestCase {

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
					return 'test-fx-legacy';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Legacy_Partial_Debit::$active;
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
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-legacy' );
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
	 * Order of 100 USD, 50 of it debited by a version before 1.7.6.
	 *
	 * @param string $currency Order currency.
	 * @param float  $rate     Units per USD.
	 * @return int[] Order id, debit id.
	 */
	private function paid( $currency, $rate ) {
		$id = $this->order( $currency, 100 * $rate, 'bacs', 50 * $rate );
		woo_wallet()->wallet->debit_partial_payment_before_order_pay( wc_get_order( $id ) );
		wp_cache_flush();
		$tx = (int) wc_get_order( $id )->get_meta( '_partial_pay_through_wallet_compleate' );
		$this->assertGreaterThan( 1, $tx );
		$this->forget( $tx, '_partial_payment_order_id' );
		$order = wc_get_order( $id );
		$order->delete_meta_data( '_woo_wallet_records_order_id' );
		$order->save();
		$this->assertEqualsWithDelta( 950.0, $this->raw(), 0.01 );
		return array( $id, $tx );
	}

	/**
	 * Remove what older versions did not write.
	 *
	 * @param int    $tx  Transaction id.
	 * @param string $key Meta key.
	 */
	private function forget( $tx, $key ) {
		global $wpdb;
		$wpdb->delete( "{$wpdb->base_prefix}woo_wallet_transaction_meta", array( 'transaction_id' => $tx, 'meta_key' => $key ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * The debit cannot be deleted: singly, permanently, or in bulk.
	 *
	 * @param int   $tx  Transaction id.
	 * @param float $raw Expected balance.
	 */
	private function assert_closed( $tx, $raw ) {
		wp_cache_flush();
		$this->assertEqualsWithDelta( $raw, $this->raw(), 0.01 );
		$this->assertWPError( woo_wallet()->wallet->get_delete_refusal( $tx ) );
		$this->assertWPError( woo_wallet()->wallet->delete_transaction( $tx ) );
		$this->assertWPError( woo_wallet()->wallet->delete_transaction( $tx, true ) );
		$this->assertEqualsWithDelta( $raw, $this->raw(), 0.01 );
	}

	/**
	 * Order currency, active currency, units per USD.
	 *
	 * @return array
	 */
	public function currencies() {
		return array(
			'KWD, active INR' => array( 'KWD', 'INR', 0.3058 ),
			'INR, active KWD' => array( 'INR', 'KWD', 83.0 ),
			'USD, active INR' => array( 'USD', 'INR', 1.0 ),
		);
	}

	/**
	 * Deleted first: cancel and refund return nothing more.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $rate     Units per USD.
	 */
	public function test_deleted_debit_is_not_returned_again( $currency, $active, $rate ) {
		self::$active = $active;
		foreach ( array( false, true ) as $hard ) {
			foreach ( array( 'cancel', 'refund' ) as $how ) {
				woo_wallet()->wallet->credit( $this->user_id, 1000 - $this->raw() + 0.0000001, 'reset', array( 'currency' => 'USD' ) );
				list( $id, $tx ) = $this->paid( $currency, $rate );
				$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx, $hard ) );
				$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.01 );
				wp_cache_flush();
				if ( 'cancel' === $how ) {
					$this->status( $id, 'cancelled' );
				} else {
					wc_create_refund( array( 'order_id' => $id, 'amount' => wc_get_order( $id )->get_total( 'edit' ) ) );
				}
				$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.01, "$how, hard: " . (int) $hard );
			}
		}
	}

	/**
	 * Returned first, by this version or by an older one, order kept or deleted: cannot be deleted.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $rate     Units per USD.
	 */
	public function test_returned_debit_cannot_be_deleted( $currency, $active, $rate ) {
		self::$active = $active;
		foreach ( array( 'new', 'old' ) as $version ) {
			foreach ( array( false, true ) as $gone ) {
				list( $id, $tx ) = $this->paid( $currency, $rate );
				$this->status( $id, 'cancelled' );
				if ( 'old' === $version ) {
					$this->forget( $tx, '_partial_payment_returned' );
					$order = wc_get_order( $id );
					$order->delete_meta_data( '_woo_wallet_records_order_id' );
					$order->save();
				}
				if ( $gone ) {
					wc_get_order( $id )->delete( true );
				}
				$this->assert_closed( $tx, 1000.0 );
			}
		}
	}

	/**
	 * A half refund, order kept or deleted since: the debit cannot be deleted.
	 */
	public function test_partly_returned_debit_cannot_be_deleted() {
		foreach ( array( false, true ) as $gone ) {
			list( $id, $tx ) = $this->paid( 'INR', 83.0 );
			wc_create_refund( array( 'order_id' => $id, 'amount' => wc_get_order( $id )->get_total( 'edit' ) / 2 ) );
			$this->forget( $tx, '_partial_payment_returned' );
			if ( $gone ) {
				wc_get_order( $id )->delete( true );
			}
			$this->assert_closed( $tx, 975.0 );
			woo_wallet()->wallet->credit( $this->user_id, 25, 'reset', array( 'currency' => 'USD' ) );
		}
	}

	/**
	 * The Refund button of 1.2.6 to 1.6.8 left the debit's id on the order and stored no total.
	 * An order reopened after that and debited again holds a newer, live debit.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $rate     Units per USD.
	 */
	public function test_debit_returned_by_the_old_button_cannot_be_deleted( $currency, $active, $rate ) {
		self::$active = $active;
		foreach ( array( false, true ) as $gone ) {
			list( $id, $tx ) = $this->paid( $currency, $rate );
			$credit          = woo_wallet()->wallet->credit( $this->user_id, 50, "Wallet refund #$id", array( 'currency' => 'USD' ) );
			$order           = wc_get_order( $id );
			$order->update_meta_data( '_woo_wallet_partial_payment_refunded', true );
			$order->update_meta_data( '_partial_payment_refund_id', $credit );
			$order->save();
			if ( $gone ) {
				wc_get_order( $id )->delete( true );
			}
			$this->assert_closed( $tx, 1000.0 );
		}

		list( $id, $tx ) = $this->paid( $currency, $rate );
		$order           = wc_get_order( $id );
		$order->update_meta_data( '_woo_wallet_partial_payment_refunded', true );
		$order->update_meta_data( '_partial_payment_refund_id', $tx - 1 );
		$order->save();
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx ), 'Newer than the refund: live.' );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.01 );
	}

	/**
	 * Debits that only name an order whose wallet share was returned.
	 */
	public function test_debit_that_names_a_returned_order_can_be_deleted() {
		list( $id ) = $this->paid( 'USD', 1.0 );
		$this->status( $id, 'cancelled' );
		$fine = woo_wallet()->wallet->debit( $this->user_id, 10, "Fine for order #$id", array( 'currency' => 'USD' ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $fine ), 'Other amount.' );

		// Reopened and paid in full by wallet, before 1.7.6: that payment is live.
		$full  = woo_wallet()->wallet->debit( $this->user_id, 50, "For order payment #$id", array( 'category' => 'purchase', 'currency' => 'USD' ) );
		$order = wc_get_order( $id );
		$order->set_payment_method( 'wallet' );
		$order->set_transaction_id( $full );
		$order->save();
		wp_cache_flush();
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $full ), 'Full payment.' );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.01 );
	}

	/**
	 * Ids used again after the wallet tables were emptied: another customer's old order holds the
	 * id of this customer's full payment. The payment is matched to its own order.
	 */
	public function test_reused_id_on_a_strangers_order() {
		$old = wc_get_order( $this->order( 'USD', 100, 'bacs', 50 ) );
		$old->set_customer_id( self::factory()->user->create() );
		$id = $this->order( 'USD', 100, 'wallet' );
		wc_get_order( $id )->payment_complete();
		wp_cache_flush();
		$tx = (int) wc_get_order( $id )->get_transaction_id();
		$this->forget( $tx, '_order_payment_order_id' );
		$old->update_meta_data( '_partial_pay_through_wallet_compleate', $tx );
		$old->save();
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx ) );
		wp_cache_flush();
		$this->assertSame( '', wc_get_order( $old->get_id() )->get_meta( '_woo_wallet_partial_debit_deleted' ) );
		$this->assertSame( $tx, (int) wc_get_order( $id )->get_meta( '_woo_wallet_payment_debit_deleted' ) );
	}

	/**
	 * Returned by an old version, reopened and debited again at another rate: the order holds the
	 * base amount of the second debit. The first still cannot be deleted.
	 */
	public function test_first_of_two_old_debits_cannot_be_deleted() {
		list( $id, $tx ) = $this->paid( 'INR', 83.0 );
		$this->status( $id, 'cancelled' );
		$this->forget( $tx, '_partial_payment_returned' );
		$order = wc_get_order( $id );
		$order->update_meta_data( '_partial_payment_base_amount', 49.5 );
		$order->save();
		$this->assert_closed( $tx, 1000.0 );
	}

	/**
	 * Version 1.6.3 stored full wallet payments in the partial_payment category.
	 */
	public function test_full_payment_stored_as_partial_is_not_returned_twice() {
		global $wpdb;
		foreach ( array( 'delete', 'refund' ) as $first ) {
			$id = $this->order( 'INR', 8300, 'wallet' );
			wc_get_order( $id )->payment_complete();
			wp_cache_flush();
			$this->assertEqualsWithDelta( 900.0, $this->raw(), 0.01 );
			$tx = (int) wc_get_order( $id )->get_transaction_id();
			$this->forget( $tx, '_order_payment_order_id' );
			$wpdb->update( "{$wpdb->base_prefix}woo_wallet_transactions", array( 'category' => 'partial_payment' ), array( 'transaction_id' => $tx ) ); // phpcs:ignore WordPress.DB
			if ( 'delete' === $first ) {
				$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx ) );
				wp_cache_flush();
				$this->assertFalse( woo_wallet()->wallet->can_refund_to_wallet( wc_get_order( $id ), 8300.0 ) );
			} else {
				$this->assertNotEmpty( woo_wallet()->wallet->refund_order_to_wallet( wc_get_order( $id ), 8300.0, 'refund' ) );
				$this->forget( $tx, '_order_payment_refunded' );
				$this->forget( $tx, '_order_payment_order_id' );
				$this->assert_closed( $tx, 1000.0 );
			}
			$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.01, $first );
		}
	}

	/**
	 * Other debits can still be deleted: one of another customer's order number, one of no order,
	 * and that of an order deleted without a refund.
	 */
	public function test_unrelated_debits_can_be_deleted() {
		list( $id, $tx ) = $this->paid( 'USD', 1.0 );
		$this->status( $id, 'cancelled' );
		$other = self::factory()->user->create();
		woo_wallet()->wallet->credit( $other, 100, 'seed', array( 'currency' => 'USD' ) );
		$debit = woo_wallet()->wallet->debit( $other, 10, "For order payment #$id", array( 'for' => 'partial_payment', 'currency' => 'USD' ) );
		$this->assertNull( woo_wallet()->wallet->get_delete_refusal( $debit ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $debit ) );

		$debit = woo_wallet()->wallet->debit( $this->user_id, 10, 'By hand', array( 'currency' => 'USD' ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $debit ) );

		list( $id, $tx ) = $this->paid( 'USD', 1.0 );
		wc_get_order( $id )->delete( true );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $tx ) );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.01 );
	}
}
