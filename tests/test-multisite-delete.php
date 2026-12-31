<?php
/**
 * Multisite: the sites share one ledger, but each has its own orders and their ids repeat (N3).
 * Run with WP_MULTISITE=1. Asserts the raw ledger SUM.
 *
 * @package WooWallet\Tests
 */

/**
 * @group ms-required
 * @covers Woo_Wallet_Wallet::delete_transaction
 * @covers Woo_Wallet_Wallet::get_delete_refusal
 */
class Test_Multisite_Delete extends WP_UnitTestCase {

	/**
	 * Customer.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Another site of the network.
	 *
	 * @var int
	 */
	private $other_site;

	/**
	 * 1000 USD in the shared wallet.
	 */
	public function set_up() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs WP_MULTISITE=1.' );
		}
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		$this->user_id    = self::factory()->user->create( array( 'role' => 'customer' ) );
		$this->other_site = self::factory()->blog->create( array( 'title' => 'Second shop' ) );
		woo_wallet()->wallet->credit( $this->user_id, 1000, 'seed' );
	}

	/**
	 * Raw ledger SUM.
	 *
	 * @return float
	 */
	private function raw(): float {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(CASE WHEN type='credit' THEN amount ELSE -amount END) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * A debit of 80 taken on a site.
	 *
	 * @param int    $site     Site id.
	 * @param string $category Category.
	 * @param string $details  Description.
	 * @param array  $meta     Transaction meta.
	 * @return int Transaction id.
	 */
	private function debit_on( int $site, string $category, string $details, array $meta = array() ): int {
		global $wpdb;
		$id = (int) woo_wallet()->wallet->debit( $this->user_id, 80, $details, array( 'category' => $category ) );
		$wpdb->update( "{$wpdb->base_prefix}woo_wallet_transactions", array( 'blog_id' => $site ), array( 'transaction_id' => $id ) ); // phpcs:ignore WordPress.DB
		foreach ( $meta as $key => $value ) {
			update_wallet_transaction_meta( $id, $key, $value, $this->user_id );
		}
		return $id;
	}

	/**
	 * An order on this site whose id the other site also uses.
	 *
	 * @return WC_Order
	 */
	private function local_order(): WC_Order {
		$order = wc_create_order( array( 'customer_id' => $this->user_id ) );
		$order->set_total( 80 );
		$order->save();
		return $order;
	}

	/**
	 * Payments of an order on the other site, with a link (1.7.6 and later) and without.
	 *
	 * @return array category, description, meta key holding the order id.
	 */
	public function payments(): array {
		return array(
			'full'              => array( 'purchase', 'For order payment #', '_order_payment_order_id' ),
			'partial'           => array( 'partial_payment', 'For order payment #', '_partial_payment_order_id' ),
			'full, no link'     => array( 'purchase', 'For order payment #', '' ),
			'partial, no link'  => array( 'partial_payment', 'Custom text', '' ),
			'other, by number'  => array( 'other', 'For order payment #', '' ),
			'other, prefix'     => array( 'other', 'For order payment #WC-10', '' ),
			'other, suffix'     => array( 'other', 'For order payment #1001-A', '' ),
			'returned, no link' => array( 'other', 'Custom text', '_partial_payment_returned' ),
		);
	}

	/**
	 * Refused, whether soft, hard or asked first, and the order with that id here is not touched.
	 *
	 * @dataProvider payments
	 * @param string $category Category.
	 * @param string $details  Description.
	 * @param string $key      Meta key.
	 */
	public function test_payment_of_another_site_is_refused( string $category, string $details, string $key ) {
		$order = $this->local_order();
		$id    = $this->debit_on( $this->other_site, $category, '#' === substr( $details, -1 ) ? $details . $order->get_id() : $details, $key ? array( $key => $order->get_id() ) : array() );
		$meta  = wc_get_order( $order->get_id() )->get_meta_data();
		$check = array( woo_wallet()->wallet->get_delete_refusal( $id ), woo_wallet()->wallet->delete_transaction( $id ), woo_wallet()->wallet->delete_transaction( $id, true ) );
		foreach ( $check as $error ) {
			$this->assertWPError( $error );
			$this->assertSame( 'woo_wallet_other_site', $error->get_error_code() );
			$this->assertStringContainsString( 'Second shop', $error->get_error_message() );
		}
		$this->assertEqualsWithDelta( 920.0, $this->raw(), 0.001 );
		$this->assertEquals( $meta, wc_get_order( $order->get_id() )->get_meta_data() );
	}

	/**
	 * Rows that paid no order, and this site's own payments, are deleted as before.
	 */
	public function test_other_rows_can_be_deleted() {
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $this->debit_on( $this->other_site, 'adjustment', 'By hand' ) ) );
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $this->debit_on( $this->other_site, 'other', 'By hand' ) ) );
		$own = $this->local_order();
		$this->assertTrue( woo_wallet()->wallet->delete_transaction( $this->debit_on( get_current_blog_id(), 'purchase', 'x', array( '_order_payment_order_id' => $own->get_id() ) ) ) );
		$this->assertEqualsWithDelta( 1000.0, $this->raw(), 0.001 );
		$this->assertNotEmpty( wc_get_order( $own->get_id() )->get_meta( '_woo_wallet_payment_debit_deleted' ) );
	}

	/**
	 * The site is gone: allowed, without touching the order with the same id here. Not when the
	 * payment itself says that its money went back.
	 */
	public function test_payment_of_a_removed_site() {
		$order = $this->local_order();
		$link  = array( '_order_payment_order_id' => $order->get_id() );
		$part  = array( '_partial_payment_order_id' => $order->get_id() );
		$ids   = array(
			$this->debit_on( $this->other_site, 'purchase', 'x', $link ),
			$this->debit_on( $this->other_site, 'partial_payment', 'x', $part ),
			$this->debit_on( $this->other_site, 'purchase', 'x' ),
		);
		$back  = array(
			$this->debit_on( $this->other_site, 'purchase', 'x', $link + array( '_order_payment_refunded' => array( 'base' => 80, 'order' => 80 ) ) ),
			$this->debit_on( $this->other_site, 'partial_payment', 'x', $part + array( '_partial_payment_returned' => $order->get_id() ) ),
			$this->debit_on( $this->other_site, 'partial_payment', 'x', array( '_partial_payment_returned' => $order->get_id() ) ),
		);
		wp_delete_site( $this->other_site );
		foreach ( $back as $id ) {
			$this->assertWPError( woo_wallet()->wallet->get_delete_refusal( $id ) );
			$this->assertWPError( woo_wallet()->wallet->delete_transaction( $id ) );
		}
		foreach ( $ids as $id ) {
			$this->assertNull( woo_wallet()->wallet->get_delete_refusal( $id ) );
			$this->assertTrue( woo_wallet()->wallet->delete_transaction( $id ) );
		}
		$this->assertEqualsWithDelta( 760.0, $this->raw(), 0.001 );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_woo_wallet_payment_debit_deleted' ) );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_woo_wallet_partial_debit_deleted' ) );
	}

	/**
	 * The credit of a refund, and the debit that took back a cancelled order's cashback, belong
	 * to an order too. Once the site is gone they can be deleted, and the order here is not touched.
	 */
	public function test_refund_credit_and_cashback_debit_of_another_site() {
		global $wpdb;
		$order = $this->local_order();
		$order->update_meta_data( '_woo_wallet_refunded_base_total', 80 );
		$order->save();
		$debit  = $this->debit_on( $this->other_site, 'purchase', 'x', array( '_order_payment_order_id' => $order->get_id(), '_order_payment_refunded' => array( 'base' => 80, 'order' => 80 ) ) );
		$credit = (int) woo_wallet()->wallet->credit( $this->user_id, 80, 'refund' );
		$wpdb->update( "{$wpdb->base_prefix}woo_wallet_transactions", array( 'blog_id' => $this->other_site ), array( 'transaction_id' => $credit ) ); // phpcs:ignore WordPress.DB
		update_wallet_transaction_meta( $credit, '_order_payment_refund', array( 'debit_id' => $debit, 'payment_order_id' => $order->get_id(), 'order_id' => $order->get_id(), 'base' => 80, 'order' => 80 ), $this->user_id );
		$clawback = $this->debit_on( $this->other_site, 'refund', 'x', array( '_cashback_cancel_order' => array( 'order_id' => $order->get_id(), 'credits' => array( $credit ) ) ) );
		foreach ( array( $credit, $clawback ) as $id ) {
			$this->assertSame( 'woo_wallet_other_site', woo_wallet()->wallet->get_delete_refusal( $id )->get_error_code() );
			$this->assertWPError( woo_wallet()->wallet->delete_transaction( $id ) );
		}
		wp_delete_site( $this->other_site );
		foreach ( array( $credit, $clawback ) as $id ) {
			$this->assertTrue( woo_wallet()->wallet->delete_transaction( $id ) );
		}
		$this->assertEqualsWithDelta( 920.0, $this->raw(), 0.001 );
		$this->assertEquals( 80, wc_get_order( $order->get_id() )->get_meta( '_woo_wallet_refunded_base_total' ) );
		$this->assertEquals( 0, get_wallet_transaction_meta( $debit, '_order_payment_refunded' )['base'] );
	}
}
