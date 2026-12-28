<?php
/**
 * Plugin ajax file
 *
 * @package StandaleneTech
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}
if ( ! class_exists( 'Woo_Wallet_Ajax' ) ) {
	/**
	 * Plugin Ajax class
	 */
	class Woo_Wallet_Ajax {

		/**
		 * The single instance of the class.
		 *
		 * @var Woo_Wallet_Ajax
		 * @since 1.1.10
		 */
		protected static $_instance = null;

		/**
		 * Main instance
		 *
		 * @return class object
		 */
		public static function instance() {
			if ( is_null( self::$_instance ) ) {
				self::$_instance = new self();
			}
			return self::$_instance;
		}

		/**
		 * Class constructor
		 */
		public function __construct() {
			add_action( 'wp_ajax_woo_wallet_order_refund', array( $this, 'woo_wallet_order_refund' ) );
			add_action( 'wp_ajax_woocommerce_wallet_rated', array( $this, 'woocommerce_wallet_rated' ) );
			add_action( 'wp_ajax_woo-wallet-user-search', array( $this, 'woo_wallet_user_search' ) );
			add_action( 'wp_ajax_woo_wallet_partial_payment_update_session', array( $this, 'woo_wallet_partial_payment_update_session' ) );
			add_action( 'wp_ajax_woo_wallet_refund_partial_payment', array( $this, 'woo_wallet_refund_partial_payment' ) );

			// NOTE: woocommerce_order_after_calculate_totals was removed in 1.6.1 (R4).
			// It fired on every cart calculation in admin, rewrote the cashback row amount
			// directly via update_wallet_transaction(), bypassed the lock, and desynchronised
			// the _current_woo_wallet_balance cache. The explicit "Recalculate cashback" order
			// action (woocommerce_order_action_recalculate_order_cashback) now performs the
			// same recalculation via a compensating ledger row through adjust_cashback().

			add_action( 'wp_ajax_terawallet_export_user_search', array( $this, 'terawallet_export_user_search' ) );

			add_action( 'wp_ajax_terawallet_do_ajax_transaction_export', array( $this, 'terawallet_do_ajax_transaction_export' ) );

			add_action( 'wp_ajax_lock_unlock_terawallet', array( $this, 'lock_unlock_terawallet' ) );

			add_action( 'wp_ajax_get_edit_wallet_balance_template_data', array( $this, 'edit_wallet_balance_template_data' ) );
		}
		/**
		 * Lock / Unlock user wallet
		 *
		 * @return void
		 */
		public function lock_unlock_terawallet() {
			check_ajax_referer( 'lock-unlock-nonce', 'security' );
			$user_id = isset( $_POST['user_id'] ) ? sanitize_text_field( wp_unslash( $_POST['user_id'] ) ) : 0;
			$type    = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';
			if ( ! current_user_can( 'edit_user', $user_id ) ) {
				wp_die( -1 );
			}
			if ( 'lock' === $type ) {
				update_user_meta( $user_id, '_is_wallet_locked', true );
				wp_send_json_success(
					array(
						'type' => 'unlock',
						'text' => __(
							'Unlock',
							'woo-wallet'
						),
					)
				);
			} else {
				delete_user_meta( $user_id, '_is_wallet_locked' );
				wp_send_json_success(
					array(
						'type' => 'lock',
						'text' => __(
							'Lock',
							'woo-wallet'
						),
					)
				);
			}
		}
		/**
		 * Generate export CSV file.
		 */
		public function terawallet_do_ajax_transaction_export() {
			check_ajax_referer( 'terawallet-exporter-script', 'security' );
			// A nonce proves the request came from this user's session, not that the
			// user may read other people's ledgers — this handler dumps every
			// transaction or every balance, so it needs the capability too.
			if ( ! current_user_can( get_wallet_user_capability() ) ) {
				wp_die( -1 );
			}
			include_once WOO_WALLET_ABSPATH . 'includes/export/class-terawallet-csv-exporter.php';
			$step = isset( $_POST['step'] ) ? absint( $_POST['step'] ) : 1;

			$exporter = new TeraWallet_CSV_Exporter();

			$exporter->set_step( $step );

			if ( ! empty( $_POST['export_type'] ) ) {
				$exporter->set_export_type( wp_unslash( $_POST['export_type'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}

			if ( ! empty( $_POST['selected_columns'] ) ) {
				$exporter->set_columns_to_export( wp_unslash( $_POST['selected_columns'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}

			if ( ! empty( $_POST['selected_users'] ) ) {
				$exporter->set_users_to_export( array_map( 'intval', (array) $_POST['selected_users'] ) );
			}

			if ( ! empty( $_POST['start_date'] ) ) {
				$exporter->set_start_date( sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) );
			}

			if ( ! empty( $_POST['end_date'] ) ) {
				$exporter->set_end_date( sanitize_text_field( wp_unslash( $_POST['end_date'] ) ) );
			}

			// The first step mints the filename server-side with a random token instead
			// of trusting the client-supplied name (previously a JS Date.now() timestamp,
			// guessable within the export window on hosts where .htaccess is ignored).
			// Later steps reuse the name the server handed back in the step-1 response.
			if ( 1 === $step ) {
				$exporter->set_filename( 'terawallet-export-' . wp_generate_password( 20, false ) );
			} elseif ( ! empty( $_POST['filename'] ) ) {
				$exporter->set_filename( sanitize_text_field( wp_unslash( $_POST['filename'] ) ) );
			}
			$exporter->write_to_csv();
			$query_args = array(
				'nonce'    => wp_create_nonce( 'terawallet-transaction-csv' ),
				'action'   => 'download_export_csv',
				'filename' => $exporter->get_filename(),
			);
			if ( $exporter->get_percent_complete() >= 100 ) {
				wp_send_json_success(
					array(
						'step'       => 'done',
						'percentage' => 100,
						'url'        => add_query_arg( $query_args, admin_url( 'admin.php?page=terawallet-exporter' ) ),
						'filename'   => $exporter->get_filename(),
					)
				);
			} else {
				wp_send_json_success(
					array(
						'step'       => ++$step,
						'percentage' => $exporter->get_percent_complete(),
						'columns'    => '',
						'filename'   => $exporter->get_filename(),
					)
				);
			}
		}

		/**
		 * Search users for export transactions.
		 */
		public function terawallet_export_user_search() {
			// Dedicated admin-exporter nonce — never localized on the front-end My Account
			// page, so a Subscriber-obtainable nonce cannot reach this handler.
			check_ajax_referer( 'terawallet-export-search-user', 'security' );
			// Admin-only exporter search: verify the user actually holds the wallet capability.
			// NOTE: get_wallet_user_capability() returns a capability *string* (truthy), so the
			// previous `! get_wallet_user_capability()` guard never fired — it must be wrapped
			// in current_user_can(). This fixes the Subscriber+ user/email enumeration flaw.
			if ( ! current_user_can( get_wallet_user_capability() ) ) {
				wp_die( -1 );
			}
			$term    = isset( $_POST['term'] ) ? sanitize_text_field( wp_unslash( $_POST['term'] ) ) : '';
			$return  = array();
			$blog_id = isset( $_POST['site_id'] ) ? sanitize_text_field( wp_unslash( $_POST['site_id'] ) ) : get_current_blog_id();

			$users = get_users(
				array(
					'blog_id'        => $blog_id,
					'search'         => '*' . $term . '*',
					'search_columns' => array( 'user_login', 'user_nicename', 'user_email' ),
				)
			);

			foreach ( $users as $user ) {
				$return[] = array(
					/* translators: 1: user_login, 2: user_email */
					'label' => sprintf( _x( '%1$s (%2$s)', 'user autocomplete result', 'woo-wallet' ), $user->user_login, $user->user_email ),
					'value' => $user->ID,
				);
			}
			wp_send_json( $return );
		}

		/**
		 * Recalculate and send order cashback.
		 *
		 * @deprecated 1.6.1 Hook was removed in 1.6.1 (R4). This method stub is
		 *   kept so any code that references it by name doesn't fatal. The real
		 *   recompute path is now the explicit "Recalculate cashback" order action
		 *   in Woo_Wallet_Admin::recalculate_order_cashback() which writes a
		 *   compensating ledger row via Woo_Wallet_Wallet::adjust_cashback().
		 *
		 * @param bool     $and_taxes Description.
		 * @param WC_Order $order     order.
		 */
		public function recalculate_order_cashback_after_calculate_totals( $and_taxes, $order ) {
			// No-op since 1.6.1 — hook was removed to stop silent in-place amount mutations.
		}

		/**
		 * Wallet partial payment refund.
		 *
		 * Shares the per-order `woo_wallet_refund_partial_<id>` lock with
		 * cancel / WC refund handlers and claims the refunded marker before
		 * crediting so double-clicks cannot return the wallet debit twice.
		 */
		public function woo_wallet_refund_partial_payment() {
			global $wpdb;

			check_ajax_referer( 'order-item', 'security' );
			// Money-moving: manage_woocommerce, not edit_shop_orders (Dokan vendors hold that for every order).
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( -1 );
			}
			$response = array( 'success' => false );
			$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
			if ( ! $order_id ) {
				wp_send_json( $response );
			}

			$lock_name    = 'woo_wallet_refund_partial_' . $order_id;
			$lock_timeout = (int) apply_filters( 'woo_wallet_db_lock_timeout', 5, $order_id );
			$got_lock     = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $lock_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '1' !== (string) $got_lock ) {
				wp_send_json( $response );
			}

			try {
				$order = WOO_Wallet_Helper::get_order_for_update( $order_id );
				if ( ! $order || ! $order->get_meta( '_partial_pay_through_wallet_compleate' ) || $order->get_meta( '_woo_wallet_partial_payment_refunded' ) ) {
					wp_send_json( $response );
				}

				// What the wallet actually paid, not the current fee line (1.7.6), and not 0 once the
				// order currency changed and the fee line went away (1.7.7).
				$owed             = woo_wallet()->wallet->get_partial_payment_unrefunded( $order );
				$already_refunded = (float) $order->get_meta( '_woo_wallet_partial_refunded_total' );
				$refund_gross     = $owed['gross'];
				if ( $refund_gross <= 0 ) {
					woo_wallet()->wallet->note_unmatched_partial_payment( $order );
					woo_wallet()->wallet->mark_partial_payment_refunded( $order );
					$order->delete_meta_data( '_partial_pay_through_wallet_compleate' );
					WOO_Wallet_Helper::save_order_money_state( $order );
					wp_send_json( $response );
				}

				$reversal = woo_wallet()->wallet->prepare_partial_payment_reversal( $order, $refund_gross, $owed['paid'], true );
				if ( ! woo_wallet()->wallet->accepts_currency( $reversal['currency'] ) ) {
					// Pre-1.6.4 order (no base meta) in a currency we cannot price: do not claim.
					$order->add_order_note( Woo_Wallet_Wallet::unpriceable_currency_message( $reversal['currency'] ) );
					wp_send_json( $response );
				}

				// Claim before credit — first click wins.
				woo_wallet()->wallet->mark_partial_payment_refunded( $order );
				$order->update_meta_data( '_woo_wallet_partial_refunded_total', $already_refunded + $refund_gross );
				$order->delete_meta_data( '_partial_pay_through_wallet_compleate' );
				if ( ! WOO_Wallet_Helper::save_order_claim( $order ) ) {
					wp_send_json( $response );
				}

				$transaction_id = woo_wallet()->wallet->credit(
					$order->get_customer_id(),
					$reversal['amount'],
					__( 'Wallet refund #', 'woo-wallet' ) . $order->get_order_number(),
					array(
						'for'      => 'partial_payment_refund',
						'currency' => $reversal['currency'],
						'order_id' => $order->get_order_number(),
					)
				);
				if ( $transaction_id ) {
					$response['success'] = true;
					/* translators: wallet amount */
					$order->add_order_note( sprintf( __( '%s refunded to customer wallet', 'woo-wallet' ), WOO_Wallet_Helper::order_note_price( $refund_gross, $order, $owed['currency'] ) ) );
					WOO_Wallet_Helper::update_order_meta_data( $order, '_partial_payment_refund_id', $transaction_id, false );
					WOO_Wallet_Helper::save_order_money_state( $order );
					do_action( 'woo_wallet_partial_order_refunded', $order_id, $transaction_id );
				} else {
					$order->add_order_note( __( 'Wallet partial refund was claimed but the credit failed. Manual review required.', 'woo-wallet' ) );
					$order->save();
				}
			} finally {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
			wp_send_json( $response );
		}

		/**
		 * Process refund through wallet
		 *
		 * @throws Exception To return errors.
		 */
		public function woo_wallet_order_refund() {
			check_ajax_referer( 'order-item', 'security' );
			// Money-moving: manage_woocommerce, not edit_shop_orders (Dokan vendors hold that for every order).
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( -1 );
			}
			ob_start();
			$order_id               = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
			$refund_amount          = isset( $_POST['refund_amount'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['refund_amount'] ) ), wc_get_price_decimals() ) : 0;
			$refunded_amount        = isset( $_POST['refunded_amount'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['refunded_amount'] ) ), wc_get_price_decimals() ) : 0;
			$refund_reason          = isset( $_POST['refund_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['refund_reason'] ) ) : '';
			$line_item_qtys         = isset( $_POST['line_item_qtys'] ) ? json_decode( sanitize_text_field( wp_unslash( $_POST['line_item_qtys'] ) ), true ) : array();
			$line_item_totals       = isset( $_POST['line_item_totals'] ) ? json_decode( sanitize_text_field( wp_unslash( $_POST['line_item_totals'] ) ), true ) : array();
			$line_item_tax_totals   = isset( $_POST['line_item_tax_totals'] ) ? json_decode( sanitize_text_field( wp_unslash( $_POST['line_item_tax_totals'] ) ), true ) : array();
			// This button credits the wallet; also refunding through the order's gateway
			// (`api_refund`, never sent by the UI's .do-wallet-refund) paid twice (1.7.5).
			$api_refund             = false;
			$restock_refunded_items = isset( $_POST['restock_refunded_items'] ) && 'true' === $_POST['restock_refunded_items'];
			$refund                 = false;
			$response               = array();
			try {
				$order = wc_get_order( $order_id );
				if ( ! $order ) {
					throw new Exception( __( 'Invalid order', 'woo-wallet' ) );
				}
				$max_refund = wc_format_decimal( $order->get_total() - $order->get_total_refunded(), wc_get_price_decimals() );

				if ( ( ! $refund_amount && ( wc_format_decimal( 0, wc_get_price_decimals() ) !== $refund_amount ) ) || $max_refund < $refund_amount || 0 > $refund_amount ) {
					throw new Exception( __( 'Invalid refund amount', 'woo-wallet' ) );
				}

				if ( wc_format_decimal( $order->get_total_refunded(), wc_get_price_decimals() ) !== $refunded_amount ) {
					throw new Exception( __( 'Error processing refund. Please try again.', 'woo-wallet' ) );
				}

				// Prepare line items which we are refunding.
				$line_items = array();
				$item_ids   = array_unique( array_merge( array_keys( $line_item_qtys ), array_keys( $line_item_totals ) ) );

				foreach ( $item_ids as $item_id ) {
					$line_items[ $item_id ] = array(
						'qty'          => 0,
						'refund_total' => 0,
						'refund_tax'   => array(),
					);
				}
				foreach ( $line_item_qtys as $item_id => $qty ) {
					$line_items[ $item_id ]['qty'] = max( $qty, 0 );
				}
				foreach ( $line_item_totals as $item_id => $total ) {
					$line_items[ $item_id ]['refund_total'] = wc_format_decimal( $total );
				}
				foreach ( $line_item_tax_totals as $item_id => $tax_totals ) {
					$line_items[ $item_id ]['refund_tax'] = array_filter( array_map( 'wc_format_decimal', $tax_totals ) );
				}
				$refund_reason = $refund_reason ? $refund_reason : __( 'Wallet refund #', 'woo-wallet' ) . $order->get_order_number();
				// Refuse before wc_create_refund(): it restocks, changes the status and sends
				// emails before we could credit, and none of that is undone by deleting it.
				$refusal = woo_wallet()->wallet->refund_refusal_reason( $order, (float) $refund_amount );
				if ( '' !== $refusal ) {
					throw new Exception( $refusal );
				}
				// Credit inside wc_create_refund(), before the refund is saved: a refused credit
				// throws into WooCommerce's own catch, so nothing is restocked, the status does
				// not change and woocommerce_order_refunded (partial-payment refund, cashback
				// clawback, top-up reversal) never runs for a refund that is then deleted. A
				// retry after a delete used to run those reversals twice (1.7.5).
				$transaction_id = 0;
				$credit         = function ( $refund ) use ( $order, $refund_amount, $refund_reason, &$transaction_id ) {
					$transaction_id = woo_wallet()->wallet->refund_order_to_wallet( $order, (float) $refund_amount, $refund_reason );
					if ( ! $transaction_id ) {
						throw new Exception( esc_html__( 'Refund not credited to customer', 'woo-wallet' ) );
					}
				};
				add_action( 'woocommerce_create_refund', $credit, 20 );
				try {
					$refund = wc_create_refund(
						array(
							'amount'         => $refund_amount,
							'reason'         => $refund_reason,
							'order_id'       => $order_id,
							'line_items'     => $line_items,
							'refund_payment' => $api_refund,
							'restock_items'  => $restock_refunded_items,
						)
					);
				} finally {
					remove_action( 'woocommerce_create_refund', $credit, 20 );
				}

				if ( is_wp_error( $refund ) ) {
					if ( $transaction_id ) {
						// Credited, then something later in WooCommerce failed and it removed the
						// refund. Say so on the order rather than leave a silent credit.
						/* translators: 1: wallet transaction id, 2: error */
						$order->add_order_note( sprintf( __( 'Wallet credited (transaction #%1$d) but WooCommerce could not save the refund: %2$s. Review before refunding again.', 'woo-wallet' ), $transaction_id, $refund->get_error_message() ) );
					}
					throw new Exception( $refund->get_error_message() );
				}
				do_action( 'woo_wallet_order_refunded', $order, $refund, $transaction_id );

				if ( did_action( 'woocommerce_order_fully_refunded' ) ) {
					$response['status'] = 'fully_refunded';
				}
			} catch ( Exception $e ) {
				ob_end_clean(); // Discard any stray output so the JSON response is clean.
				wp_send_json_error( array( 'error' => $e->getMessage() ) );
			}
			ob_end_clean(); // Discard any stray output so the JSON response is clean.
			// wp_send_json_success must be outside the try block not to break phpunit tests.
			wp_send_json_success( $response );
		}

		/**
		 * Mark wallet rated.
		 */
		public function woocommerce_wallet_rated() {
			if ( current_user_can( 'manage_options' ) ) {
				update_option( 'woocommerce_wallet_admin_footer_text_rated', true );
			}
			die;
		}

		/**
		 * Search users
		 */
		public function woo_wallet_user_search() {
			check_ajax_referer( 'search-user', 'security' );
			$return = array();
			$term   = isset( $_POST['term'] ) ? sanitize_text_field( wp_unslash( $_POST['term'] ) ) : '';
			// Labels never carry another user's login or stored email.
			if ( apply_filters( 'woo_wallet_user_search_exact_match', true ) ) {
				$search_by = apply_filters( 'woo_wallet_user_search_by', 'email' );
				$user      = get_user_by( $search_by, $term );
				if ( $user && wp_get_current_user()->user_email !== $user->user_email ) {
					$name     = WOO_Wallet_Helper::get_transfer_party_name( $user );
					$return[] = array(
						// The sender typed the email, so echoing it back reveals nothing new.
						/* translators: 1: recipient name, 2: email address the sender searched for */
						'label' => 'email' === $search_by ? sprintf( _x( '%1$s (%2$s)', 'user autocomplete result', 'woo-wallet' ), $name, $term ) : $name,
						'value' => $user->ID,
					);
				}
			} elseif ( mb_strlen( trim( $term, '*' ) ) >= 3 ) {
				// Leading/trailing `*` are wildcards to WP_User_Query; they do not count toward the minimum.
				$users = get_users(
					array(
						'search'         => '*' . trim( $term, '*' ) . '*',
						'exclude'        => array( get_current_user_id() ),
						'search_columns' => array( 'user_login', 'user_nicename', 'user_email' ),
						'number'         => 10,
					)
				);

				foreach ( $users as $user ) {
					$return[] = array(
						'label' => WOO_Wallet_Helper::get_transfer_party_name( $user ),
						'value' => $user->ID,
					);
				}
			}
			wp_send_json( $return );
		}
		/**
		 * Update partial payment session.
		 *
		 * @return void
		 */
		public function woo_wallet_partial_payment_update_session() {
			if ( is_wallet_account_locked() ) {
				update_wallet_partial_payment_session();
				wp_die();
			}
			if ( isset( $_POST['checked'] ) && 'true' === $_POST['checked'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				// Switched back on after a declined card: the share this cart's order already holds.
				$cart_share = woo_wallet()->wallet->get_cart_share();
				update_wallet_partial_payment_session( $cart_share ? $cart_share['chosen'] : woo_wallet()->wallet->get_wallet_balance( get_current_user_id(), 'edit' ) );
			} else {
				update_wallet_partial_payment_session();
			}
			wp_die();
		}
		/**
		 * Return edit wallet template data for WCBackboneModal.
		 *
		 * @return void
		 */
		public function edit_wallet_balance_template_data() {
			check_ajax_referer( 'woo-wallet-edit-balance-template-data', 'security' );
			$user_id = isset( $_REQUEST['user_id'] ) ? absint( $_REQUEST['user_id'] ) : 0;
			if ( $user_id ) {
				if ( ! current_user_can( 'edit_user', $user_id ) ) {
					wp_die( -1 );
				}
				wp_send_json_success(
					array(
						'user_id'         => $user_id,
						// Base currency, like the Users list column: the modal's amount field is base too.
						'current_balance' => woo_wallet()->wallet->get_wallet_balance( $user_id, 'view', Woo_Wallet_Currency_Manager::instance()->get_base_currency() ),
					)
				);
			}
			wp_send_json_error( array( 'error' => __( 'User not found', 'woo-wallet' ) ) );
		}
	}

}
Woo_Wallet_Ajax::instance();
