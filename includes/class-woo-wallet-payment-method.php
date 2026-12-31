<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}
if ( class_exists( 'WC_Payment_Gateway' ) ) {

	class Woo_Gateway_Wallet_payment extends WC_Payment_Gateway {

		/**
		 * Class constructor
		 */
		public function __construct() {
			$this->setup_properties();
			$this->supports = array(
				'products',
				'refunds',
				'subscriptions',
				'multiple_subscriptions',
				'subscription_cancellation',
				'subscription_suspension',
				'subscription_reactivation',
				'subscription_amount_changes',
				'subscription_date_changes',
				'subscription_payment_method_change',
				'subscription_payment_method_change_customer',
				'subscription_payment_method_change_admin',
			);
			// Load the settings.
			$this->init_form_fields();
			$this->init_settings();
			// Get settings.
			$this->title       = $this->get_option( 'title' );
			$this->description = $this->get_option( 'description' );

			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
			/* support for woocommerce subscription plugin */
			add_action( 'woocommerce_scheduled_subscription_payment_' . $this->id, array( $this, 'scheduled_subscription_payment' ), 10, 2 );

			add_action( 'woocommerce_pre_payment_complete', array( $this, 'woocommerce_pre_payment_complete' ) );
		}

		/**
		 * Setup general properties for the gateway.
		 */
		protected function setup_properties() {
			$this->id                 = 'wallet';
			$this->method_title       = __( 'Wallet', 'woo-wallet' );
			$this->method_description = __( 'Have your customers pay with wallet.', 'woo-wallet' );
			$this->has_fields         = false;
		}

		/**
		 * Initialise Gateway Settings Form Fields.
		 */
		public function init_form_fields() {
			$this->form_fields = array(
				'enabled'      => array(
					'title'       => __( 'Enable/Disable', 'woo-wallet' ),
					'label'       => __( 'Enable wallet payments', 'woo-wallet' ),
					'type'        => 'checkbox',
					'description' => '',
					'default'     => 'yes',
				),
				'title'        => array(
					'title'       => __( 'Title', 'woo-wallet' ),
					'type'        => 'text',
					'description' => __( 'This controls the title which the user sees during checkout.', 'woo-wallet' ),
					'default'     => __( 'Wallet payment', 'woo-wallet' ),
					'desc_tip'    => true,
				),
				'description'  => array(
					'title'       => __( 'Description', 'woo-wallet' ),
					'type'        => 'textarea',
					'description' => __( 'Payment method description that the customer will see on your checkout.', 'woo-wallet' ),
					'default'     => __( 'Pay with wallet.', 'woo-wallet' ),
					'desc_tip'    => true,
				),
				'instructions' => array(
					'title'       => __( 'Instructions', 'woo-wallet' ),
					'type'        => 'textarea',
					'description' => __( 'Instructions that will be added to the thank you page.', 'woo-wallet' ),
					'default'     => __( 'Pay with wallet.', 'woo-wallet' ),
					'desc_tip'    => true,
				),
			);
		}

		/**
		 * Is gateway available
		 *
		 * @return boolean
		 */
		public function is_available() {
			if ( is_checkout() ) {
				// The cart's wallet share says nothing about an existing order being paid.
				$is_partial = ! is_wc_endpoint_url( 'order-pay' ) && is_enable_wallet_partial_payment();
				return apply_filters( 'woo_wallet_payment_is_available', ( parent::is_available() && is_full_payment_through_wallet() && is_user_logged_in() && ! $is_partial && ! is_wallet_account_locked() ) );
			}
			return parent::is_available();
		}
		/**
		 * Display wallet balance as Icon.
		 *
		 * @return string
		 */
		public function get_icon() {
			$current_balance = woo_wallet()->wallet->get_wallet_balance( get_current_user_id() );
			/* translators: 1: wallet amount */
			return apply_filters( 'woocommerce_gateway_icon', sprintf( __( ' | Current Balance: <strong>%s</strong>', 'woo-wallet' ), $current_balance ), $this->id );
		}

		/**
		 * Is $order_id a subscription?
		 *
		 * @param  int $order_id order_id.
		 * @return boolean
		 */
		protected function is_subscription( $order_id ) {
			return ( function_exists( 'wcs_order_contains_subscription' ) && ( wcs_order_contains_subscription( $order_id ) || wcs_is_subscription( $order_id ) || wcs_order_contains_renewal( $order_id ) ) );
		}

		/**
		 * Process wallet payment
		 *
		 * @param int $order_id order_id.
		 * @return array
		 */
		public function process_payment( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				wc_add_notice( __( 'Payment error: ', 'woo-wallet' ) . __( 'Invalid order.', 'woo-wallet' ), 'error' );
				return array( 'result' => 'failure' );
			}
			// Ask the ledger's question in the ledger's unit (1.7.5): the display balance
			// is converted and floored, so comparing the total against it refused orders
			// the debit itself would accept.
			if ( ! woo_wallet()->wallet->accepts_currency( $order->get_currency( 'edit' ) ) ) {
				wc_add_notice( __( 'Payment error: ', 'woo-wallet' ) . __( 'Wallet payment is not available in this currency. Please choose another currency or payment method.', 'woo-wallet' ), 'error' );
				return array( 'result' => 'failure' );
			}
			if ( ! woo_wallet()->wallet->can_cover( get_current_user_id(), $order->get_total( 'edit' ), $order->get_currency( 'edit' ) ) ) {
				$shortfall = max( 0.0, (float) $order->get_total( 'edit' ) - (float) woo_wallet()->wallet->get_wallet_balance( get_current_user_id(), 'edit' ) );
				/* translators: 1: wallet amount */
				wc_add_notice( __( 'Payment error: ', 'woo-wallet' ) . sprintf( __( 'Your wallet balance is low. Please add %s to proceed with this transaction.', 'woo-wallet' ), wc_price( $shortfall, woo_wallet_wc_price_args( $order->get_customer_id() ) ) ), 'error' );
				return array( 'result' => 'failure' );
			}

			// Reduce stock levels.
			wc_reduce_stock_levels( $order_id );

			// Remove cart.
			WC()->cart->empty_cart();

			// Complete order payment.
			$order->payment_complete();

			// Return thankyou redirect.
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}
		/**
		 * Debit user wallet on WooCommerce payment complete.
		 *
		 * Serialized per order: WooCommerce does not lock the order-pay page, so a double
		 * submit runs this twice at once. The second call waits, re-reads the order, sees
		 * the debit the first one saved and takes nothing (1.7.6).
		 *
		 * @param int $order_id order_id.
		 * @throws Exception WooCommerce expeptions.
		 */
		public function woocommerce_pre_payment_complete( $order_id ) {
			global $wpdb;
			$order = wc_get_order( $order_id );
			if ( ! $order || 'wallet' !== $order->get_payment_method( 'edit' ) ) {
				return;
			}
			// Lock order: order first, then the user lock inside debit().
			$lock_name    = 'woo_wallet_order_payment_' . $order->get_id();
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order->get_customer_id() );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== (string) $got_lock ) {
				throw new Exception( esc_html__( 'Something went wrong with processing payment please try again.', 'woo-wallet' ) );
			}
			$refund_lock = '';
			try {
				$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				// Paid before: no refund of that payment may run while this one is decided and saved
				// (1.7.7). Order payment lock, then refund lock, then user lock.
				$earlier_lock = $order ? woo_wallet()->wallet->get_earlier_payment_refund_lock( $order ) : '';
				if ( $earlier_lock ) {
					if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $earlier_lock, $lock_timeout ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
						throw new Exception( esc_html__( 'Something went wrong with processing payment please try again.', 'woo-wallet' ) );
					}
					$refund_lock = $earlier_lock;
					$order       = WOO_Wallet_Helper::get_order_for_update( $order_id );
				}
				if ( ! $order || 'wallet' !== $order->get_payment_method( 'edit' ) || woo_wallet()->wallet->is_order_debited( $order ) || ! $order->has_status( apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', array( 'on-hold', 'pending', 'failed', 'cancelled' ), $order ) ) ) {
					return;
				}
				$paid_again = woo_wallet()->wallet->close_earlier_wallet_payments( $order );
				// Named, never 0: debit( 0 ) falls back to the last user the wallet object handled.
				$payer_id        = woo_wallet()->wallet->get_order_payer_id( $order );
				$wallet_response = ! $payer_id ? false : woo_wallet()->wallet->debit(
					$payer_id,
					$order->get_total( 'edit' ),
					apply_filters( 'woo_wallet_order_payment_description', __( 'For order payment #', 'woo-wallet' ) . $order->get_order_number(), $order ),
					array(
						'category' => 'purchase',
						'currency' => $order->get_currency(),
						'order_id' => $order->get_order_number(),
						// The proof of payment: without it the next try charges the customer again.
						'on_saved' => function ( $transaction_id ) use ( $order, $payer_id ) {
							update_wallet_transaction_meta( $transaction_id, '_order_payment_order_id', $order->get_id(), $payer_id );
							$order->set_transaction_id( $transaction_id );
							WOO_Wallet_Helper::save_order_money_state( $order );
						},
					)
				);
				if ( $wallet_response ) {
					if ( $paid_again ) {
						woo_wallet()->wallet->note_paid_again( $order );
					}
				} elseif ( ! woo_wallet()->wallet->accepts_currency( $order->get_currency( 'edit' ) ) ) {
					$order->add_order_note( Woo_Wallet_Wallet::unpriceable_currency_message( $order->get_currency( 'edit' ) ) );
					throw new Exception( esc_html__( 'Wallet payment is not available in this currency. Please choose another currency or payment method.', 'woo-wallet' ) );
				} else {
					throw new Exception( esc_html__( 'Something went wrong with processing payment please try again.', 'woo-wallet' ) );
				}
			} finally {
				if ( $refund_lock ) {
					$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $refund_lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				}
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
			do_action( 'woo_wallet_payment_processed', $order_id, $wallet_response );
		}

		/**
		 * Process a refund if supported.
		 *
		 * @param  int    $order_id Order ID.
		 * @param  float  $amount Refund amount.
		 * @param  string $reason Refund reason.
		 * @return bool|WP_Error
		 * @throws Exception WP_Error Exceptions.
		 */
		public function process_refund( $order_id, $amount = null, $reason = '' ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return new WP_Error( 'woo_wallet_invalid_order', __( 'Invalid order', 'woo-wallet' ) );
			}
			$refund_reason  = $reason ? $reason : __( 'Wallet refund #', 'woo-wallet' ) . $order->get_order_number();
			// WooCommerce has saved the refund but not yet restocked or changed the status:
			// throwing here makes it delete the refund cleanly.
			$refusal = woo_wallet()->wallet->refund_refusal_reason( $order, (float) $amount );
			if ( '' !== $refusal ) {
				throw new Exception( esc_html( $refusal ) );
			}
			$transaction_id = woo_wallet()->wallet->refund_order_to_wallet( $order, (float) $amount, $refund_reason );
			if ( ! $transaction_id ) {
				throw new Exception( esc_html__( 'Refund not credited to customer', 'woo-wallet' ) );
			}
			do_action( 'woo_wallet_order_refunded', $order, $amount, $transaction_id );
			return true;
		}

		/**
		 * Process renewal payment for subscription order
		 *
		 * @param int      $amount_to_charge amount_to_charge.
		 * @param WC_Order $order order.
		 * @return void
		 */
		public function scheduled_subscription_payment( $amount_to_charge, $order ) {
			if ( $order->get_meta( '_wallet_scheduled_subscription_payment_processed' ) ) {
				return;
			}
			$order->payment_complete();
			WOO_Wallet_Helper::update_order_meta_data( $order, '_wallet_scheduled_subscription_payment_processed', true );
		}
	}
}
