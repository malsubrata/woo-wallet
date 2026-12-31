<?php
/**
 * PHP is killed (timeout, memory) while the emails of a transaction are sent (1.7.7).
 *
 * The row is saved by then. What stops a second one was saved after the emails, so the next
 * attempt moved the money again. Here the next attempt runs from inside the email step, where it
 * sees exactly what a killed request leaves behind. Base USD, raw ledger SUM asserted.
 *
 * @package WooWallet\Tests
 */

/**
 * @covers Woo_Wallet_Wallet::credit
 * @covers Woo_Wallet_Wallet::debit
 */
class Test_Killed_Request extends WP_UnitTestCase {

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
	 * Base USD, test FX provider.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'woocommerce_currency', 'USD' );
		delete_option( '_wallet_settings_general' );
		self::$active = 'USD';
		Woo_Wallet_Currency_Manager::instance()->register_provider(
			new class() extends Woo_Wallet_Abstract_Currency_Provider {
				public function get_id() {
					return 'test-fx-killed';
				}
				public function get_label() {
					return 'Test FX';
				}
				public function is_available() {
					return true;
				}
				public function get_active_currency() {
					return Test_Killed_Request::$active;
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
	}

	/**
	 * Remove the provider and the settings.
	 */
	public function tear_down() {
		Woo_Wallet_Currency_Manager::instance()->unregister_provider( 'test-fx-killed' );
		delete_option( '_wallet_settings_general' );
		delete_option( '_wallet_settings_credit' );
		delete_option( '_wallet_settings_actions' );
		unset( $GLOBALS['post'], $_POST['amount'], $_POST['tw_buy_content_nonce'] );
		parent::tear_down();
	}

	/**
	 * Run an attempt, and the same attempt again while the emails of each of its rows are sent.
	 *
	 * @param callable $attempt  The attempt.
	 * @param float    $expected Raw ledger SUM of the customer afterwards.
	 */
	private function assert_moved_once( $attempt, $expected ) {
		global $wpdb;
		$emails = &WC()->mailer()->emails;
		$before = $emails;
		$email  = new class() {
			public $attempt;
			public $sent = 0;
			public function trigger() {
				if ( ++$this->sent <= 3 ) {
					( $this->attempt )();
				}
			}
		};
		$email->attempt                             = $attempt;
		$emails['Woo_Wallet_Email_New_Transaction'] = $email;
		$attempt();
		$emails = $before;
		$this->assertGreaterThan( 0, $email->sent, 'The email step was reached.' );
		$raw = (float) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(IF(type='credit',amount,-amount)) FROM {$wpdb->base_prefix}woo_wallet_transactions WHERE user_id=%d AND deleted=0", $this->user_id ) ); // phpcs:ignore WordPress.DB
		$this->assertEqualsWithDelta( $expected, $raw, 0.01 );
	}

	/**
	 * Order of the customer.
	 *
	 * @param string             $currency Order currency.
	 * @param float              $total    Total.
	 * @param string             $method   Payment method.
	 * @param WC_Order_Item|null $item     A line.
	 * @return int Order id.
	 */
	private function order( $currency, $total, $method, $item = null ) {
		$order = new WC_Order();
		$order->set_customer_id( $this->user_id );
		$order->set_currency( $currency );
		$order->set_payment_method( $method );
		if ( $item ) {
			$order->add_item( $item );
		}
		$order->set_total( $total );
		$order->save();
		return $order->get_id();
	}

	/**
	 * Order currency (stronger, weaker, base), active currency, amount worth 50 USD.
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
	 * Top-up.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_topup( $currency, $active, $amount ) {
		self::$active = $active;
		$item         = new WC_Order_Item_Product();
		$item->set_product( get_wallet_rechargeable_product() );
		$item->set_subtotal( $amount );
		$item->set_total( $amount );
		$id = $this->order( $currency, $amount, 'bacs', $item );
		$this->assert_moved_once(
			function () use ( $id ) {
				woo_wallet()->wallet->wallet_credit_purchase( $id );
			},
			250.0
		);
	}

	/**
	 * General and coupon cashback, then a Recalculate that raises and one that lowers it.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_cashback_and_recalculate( $currency, $active, $amount ) {
		require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
		update_option( '_wallet_settings_credit', array( 'is_enable_cashback_reward_program' => 'on', 'process_cashback_status' => array( 'completed' ), 'woo_wallet_legacy_coupon_cashback_total_mutation' => 'yes' ) );
		self::$active = $active;
		$id           = $this->order( $currency, $amount * 4, 'bacs' );
		$order        = wc_get_order( $id );
		$order->update_meta_data( '_coupon_cashback_amount', $amount / 5 );
		$order->save();
		$due     = $amount;
		$general = function () use ( &$due ) {
			return $due;
		};
		add_filter( 'woo_wallet_form_order_cashback_amount', $general, 999 );
		$credit = function () use ( $id ) {
			woo_wallet()->wallet->wallet_cashback( $id );
		};
		// One at a time: a killed request does not go on to the coupon part, this one would.
		add_filter( 'process_woo_wallet_coupon_cashback', '__return_false', 999 );
		$this->assert_moved_once( $credit, 250.0 );
		remove_filter( 'process_woo_wallet_coupon_cashback', '__return_false', 999 );
		$this->assert_moved_once( $credit, 260.0 );
		$order = wc_get_order( $id );
		$order->set_status( 'completed' );
		$order->save();
		$recalculate = function () use ( $id ) {
			Woo_Wallet_Admin::instance()->recalculate_order_cashback( wc_get_order( $id ) );
		};
		$due         = $amount * 2;
		$this->assert_moved_once( $recalculate, 310.0 );
		$due = $amount / 2;
		$this->assert_moved_once( $recalculate, 235.0 );
	}

	/**
	 * Wallet gateway, and the wallet share of an order: the customer is charged once.
	 *
	 * @dataProvider currencies
	 *
	 * @param string $currency Order currency.
	 * @param string $active   Active currency.
	 * @param float  $amount   Amount worth 50 USD.
	 */
	public function test_payments( $currency, $active, $amount ) {
		self::$active = $active;
		$full         = $this->order( $currency, $amount, 'wallet' );
		$this->assert_moved_once(
			function () use ( $full ) {
				do_action( 'woocommerce_pre_payment_complete', $full, '' );
			},
			150.0
		);
		$this->assertTrue( woo_wallet()->wallet->is_order_debited( wc_get_order( $full ) ) );
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Via wallet' );
		$fee->set_total( -$amount );
		$partial = $this->order( $currency, $amount * 2, 'bacs', $fee );
		$this->assert_moved_once(
			function () use ( $partial ) {
				woo_wallet()->wallet->woocommerce_order_processed( wc_get_order( $partial ) );
			},
			100.0
		);
	}

	/**
	 * Rewards and paid content, in the base currency whatever is active.
	 *
	 * @testWith ["KWD"]
	 *           ["INR"]
	 *
	 * @param string $active Active currency.
	 */
	public function test_rewards_and_paid_content( $active ) {
		self::$active = $active;
		$settings     = array();
		foreach ( array( 'daily_visits', 'new_registration', 'product_review' ) as $action ) {
			$settings += array( "{$action}__enabled" => 'yes', "{$action}__amount" => '10', "{$action}__description" => 'Reward' );
		}
		update_option( '_wallet_settings_actions', $settings );
		$this->assert_moved_once(
			function () {
				( new Action_Daily_Visits() )->woo_wallet_site_visit_credit();
			},
			210.0
		);
		$this->assertEqualsWithDelta( 10.0, (float) get_user_meta( $this->user_id, '_woo_wallet_daily_visit_notice', true ), 0.001 );
		$this->assert_moved_once(
			function () {
				( new Action_New_Registration() )->woo_wallet_new_user_registration_credit( $this->user_id );
			},
			220.0
		);
		$expected = 220.0;
		foreach ( array( 'approved', 'auto' ) as $how ) {
			$product = new WC_Product_Simple();
			$product->set_name( 'Reviewed' );
			$product->save();
			$review = array( 'comment_post_ID' => $product->get_id(), 'user_id' => $this->user_id, 'comment_approved' => 0 );
			$id     = self::factory()->comment->create( $review );
			$this->assert_moved_once(
				function () use ( $id, $review, $how ) {
					if ( 'auto' === $how ) {
						( new Action_Product_Review() )->new_product_review( $id, 1, array_merge( $review, array( 'comment_approved' => 1 ) ) );
					} else {
						( new Action_Product_Review() )->woo_wallet_product_review_credit( 'approved', 'unapproved', get_comment( $id ) );
					}
				},
				$expected += 10
			);
		}
		$post            = self::factory()->post->create( array( 'post_author' => self::factory()->user->create() ) );
		$GLOBALS['post'] = get_post( $post );
		$sell            = new Woo_Wallet_Action_Sell_Content();
		$sell->update_option( 'enabled', 'yes' );
		$sell->update_option( 'profit_share', 50 );
		$sell->update_option( 'expiration', 0 );
		$sell->init_settings();
		$_POST['amount']               = '20';
		$_POST['tw_buy_content_nonce'] = wp_create_nonce( 'tw_buy_content_nonce_' . $post . '_' . $this->user_id . '_20' );
		$this->assert_moved_once( array( $sell, 'handle_purchase_content' ), 220.0 );
	}

	/**
	 * Dokan withdrawal paid to the wallet.
	 */
	public function test_dokan_withdrawal() {
		self::$active = 'KWD';
		require_once WOO_WALLET_ABSPATH . 'includes/marketplace/dokan/class-woo-wallet-dokan.php';
		$withdraw = new class( $this->user_id ) {
			private $user;
			public function __construct( $user ) {
				$this->user = $user;
			}
			public function get_method() {
				return 'woo_wallet';
			}
			public function get_id() {
				return 987654;
			}
			public function get_status() {
				return 1;
			}
			public function get_user_id() {
				return $this->user;
			}
			public function get_amount() {
				return 50;
			}
		};
		$dokan    = ( new ReflectionClass( 'Woo_Wallet_Dokan' ) )->newInstanceWithoutConstructor();
		$this->assert_moved_once(
			function () use ( $dokan, $withdraw ) {
				$dokan->dokan_withdraw_updated_callback( $withdraw );
			},
			250.0
		);
	}

	/**
	 * What is saved with the row makes another plugin move wallet money: the rest of the write
	 * stays with its own customer, and the cached balances are right.
	 */
	public function test_wallet_money_moved_while_saving() {
		$other = self::factory()->user->create();
		$told  = array();
		$hear  = function ( $id, $user_id ) use ( &$told ) {
			$told[ $id ] = (int) $user_id;
		};
		add_action( 'woo_wallet_transaction_recorded', $hear, 10, 2 );
		$id = woo_wallet()->wallet->credit(
			$this->user_id,
			50,
			'x',
			array(
				'currency' => 'USD',
				'on_saved' => function () use ( $other ) {
					woo_wallet()->wallet->credit( $this->user_id, 5, 'same', array( 'currency' => 'USD' ) );
					woo_wallet()->wallet->credit( $other, 7, 'other', array( 'currency' => 'USD' ) );
				},
			)
		);
		remove_action( 'woo_wallet_transaction_recorded', $hear, 10 );
		$this->assertSame( $this->user_id, $told[ $id ] );
		$this->assertEqualsWithDelta( 255.0, (float) get_user_meta( $this->user_id, '_current_woo_wallet_balance', true ), 0.001 );
		$this->assertEqualsWithDelta( 7.0, (float) get_user_meta( $other, '_current_woo_wallet_balance', true ), 0.001 );
	}

	/**
	 * Only code can say what to save: a function name from a request is not called.
	 */
	public function test_on_saved_takes_a_closure_only() {
		$id = woo_wallet()->wallet->credit( $this->user_id, 5, 'x', array( 'currency' => 'USD', 'on_saved' => 'wp_delete_user' ) );
		$this->assertNotEmpty( $id );
		$this->assertNotFalse( get_userdata( $this->user_id ) );
		$seen = 0;
		$id   = woo_wallet()->wallet->credit(
			$this->user_id,
			5,
			'x',
			array(
				'currency' => 'USD',
				'on_saved' => function ( $transaction_id ) use ( &$seen ) {
					$seen = $transaction_id;
					throw new Error( 'a listener failed' );
				},
			)
		);
		$this->assertNotEmpty( $id );
		$this->assertSame( (int) $id, (int) $seen );
	}
}
