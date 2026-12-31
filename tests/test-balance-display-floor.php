<?php
/**
 * The displayed balance never exceeds what can be debited (#126).
 *
 * @package WooWallet\Tests
 */

/**
 * Ledger rows from before amounts were rounded on write can hold fractions of a cent.
 */
class Test_Balance_Display_Floor extends WP_UnitTestCase {

	/**
	 * Balance as shown, as a number.
	 *
	 * @param int $user_id User.
	 * @return float
	 */
	private function shown( int $user_id ): float {
		$text = html_entity_decode( wp_strip_all_tags( woo_wallet()->wallet->get_wallet_balance( $user_id ) ) );
		return (float) preg_replace( '/[^0-9.\-]/', '', $text );
	}

	/**
	 * Raw ledger sums and what must be shown.
	 *
	 * @return array
	 */
	public function balances(): array {
		return array(
			'issue example'      => array( 0.3953, 2, 0.39 ),
			'clean amount'       => array( 124.13, 2, 124.13 ),
			'below one cent'     => array( 0.0051, 2, 0.0 ),
			'zero decimals'      => array( 9.6, 0, 9.0 ),
			'three decimals'     => array( 1.2349, 3, 1.234 ),
		);
	}

	/**
	 * Shown = spendable, and the shown amount can be debited.
	 *
	 * @dataProvider balances
	 * @param float $raw      Ledger sum.
	 * @param int   $decimals Store decimals.
	 * @param float $expected Shown balance.
	 */
	public function test_shown_balance_is_debitable( float $raw, int $decimals, float $expected ) {
		update_option( 'woocommerce_price_num_decimals', $decimals );
		$precise = static function () {
			return 4;
		};
		add_filter( 'woo_wallet_ledger_decimals', $precise );
		$user_id = self::factory()->user->create();
		$this->assertNotFalse( woo_wallet()->wallet->credit( $user_id, $raw, 'old cashback' ) );
		remove_filter( 'woo_wallet_ledger_decimals', $precise );

		$this->assertEqualsWithDelta( $expected, $this->shown( $user_id ), 0.00001 );
		$this->assertEqualsWithDelta( (float) woo_wallet()->wallet->get_wallet_balance( $user_id, 'edit' ), $this->shown( $user_id ), 0.00001 );
		if ( $expected > 0 ) {
			$this->assertNotFalse( woo_wallet()->wallet->debit( $user_id, $this->shown( $user_id ), 'spend all shown' ) );
		}
	}
}
