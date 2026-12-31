<?php
/**
 * Wallet Admin file.
 *
 * @package StandaleneTech
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}
if ( ! class_exists( 'Woo_Wallet_Frontend' ) ) {
	/**
	 * Wallet Frontend class.
	 */
	class Woo_Wallet_Frontend {

		/**
		 * The single instance of the class.
		 *
		 * @var Woo_Wallet_Frontend
		 * @since 1.1.10
		 */
		protected static $_instance = null;

		/**
		 * Order id being paid through the Store API order-pay route, 0 otherwise.
		 *
		 * @var int
		 */
		private $store_api_pay_order_id = 0;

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
			add_filter( 'wp_nav_menu_items', array( $this, 'add_wallet_nav_menu' ), 100, 2 );
			add_filter( 'woocommerce_endpoint_woo-wallet_title', array( $this, 'woocommerce_endpoint_title' ), 10, 2 );
			add_filter( 'woocommerce_account_menu_items', array( $this, 'woo_wallet_menu_items' ), 10, 1 );
			add_action( 'woocommerce_account_woo-wallet_endpoint', array( $this, 'woo_wallet_endpoint_content' ) );

			add_filter( 'woocommerce_is_purchasable', array( $this, 'make_woo_wallet_recharge_product_purchasable' ), 10, 2 );
			add_action( 'wp_loaded', array( $this, 'woo_wallet_frontend_loaded' ), 20 );
			add_action( 'woocommerce_before_calculate_totals', array( $this, 'woo_wallet_set_recharge_product_price' ) );
			add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'mark_topup_order_line_item' ), 10, 3 );
			add_filter( 'woocommerce_coupon_is_valid', array( $this, 'restrict_coupon_on_topup' ), 10, 3 );
			add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'restrict_other_from_add_to_cart' ), 20 );
			add_action( 'wp_enqueue_scripts', array( &$this, 'woo_wallet_styles' ), 20 );
			add_filter( 'woocommerce_available_payment_gateways', array( $this, 'woocommerce_available_payment_gateways' ), 30 );
			add_filter( 'rest_request_before_callbacks', array( $this, 'remember_store_api_pay_order' ), 10, 3 );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'refuse_topup_store_api_gateway' ), 1 );
			if ( 'on' === woo_wallet()->settings_api->get_option( 'is_enable_cashback_reward_program', '_wallet_settings_credit', 'off' ) ) {
				add_action( 'woocommerce_before_cart_table', array( $this, 'display_cashback_on_cart_checkout' ) );
				add_action( 'woocommerce_before_checkout_form', array( $this, 'display_cashback_on_cart_checkout' ) );

				add_action( 'woocommerce_blocks_enqueue_cart_block_scripts_after', array( $this, 'display_cashback_on_cart_checkout' ) );
				add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_before', array( $this, 'display_cashback_on_cart_checkout' ) );

				add_action( 'woocommerce_shop_loop_item_title', array( $this, 'display_cashback' ), 15 );
				add_action( 'woocommerce_single_product_summary', array( $this, 'display_cashback' ), 15 );
				add_filter( 'woocommerce_available_variation', array( $this, 'woocommerce_available_variation' ), 10, 3 );
			}

			add_action( 'woocommerce_before_checkout_form', array( $this, 'display_guest_coupon_notice' ) ); // The cart shows the coupon message; the blocks: src/partial-payment.

			add_action( 'woocommerce_checkout_order_processed', array( $this, 'checkout_order_processed' ), 30 );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'checkout_order_processed' ), 30 );
			add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'keep_coupon_cashback_charge' ), 30 );

			add_action( 'woocommerce_review_order_after_order_total', array( $this, 'woocommerce_review_order_after_order_total' ) );

			add_filter( 'woocommerce_coupon_message', array( $this, 'update_woocommerce_coupon_message_as_cashback' ), 10, 3 );
			add_filter( 'woocommerce_cart_totals_coupon_label', array( $this, 'change_coupon_label' ), 10, 2 );
			add_filter( 'woocommerce_cart_get_total', array( $this, 'woocommerce_cart_get_total' ) );

			add_shortcode( 'woo-wallet', __CLASS__ . '::woo_wallet_shortcode_callback' );
			add_shortcode( 'mini-wallet', __CLASS__ . '::mini_wallet_shortcode_callback' );
			add_action( 'woocommerce_cart_calculate_fees', array( $this, 'woo_wallet_add_partial_payment_fee' ) );
			add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', array( $this, 'woocommerce_cart_totals_get_fees_from_cart_taxes' ), 999, 2 );
			add_action( 'woocommerce_thankyou', array( $this, 'restore_woocommerce_cart_items' ) );
			add_filter( 'woo_wallet_is_enable_transfer', array( $this, 'woo_wallet_is_enable_transfer' ) );
			add_filter( 'woo_wallet_is_enable_add', array( $this, 'woo_wallet_is_enable_top_up' ) );

			add_action( 'woocommerce_order_details_after_order_table', array( $this, 'remove_woocommerce_order_again_button_for_wallet_rechargeable_order' ), 5 );

			add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'woocommerce_cart_loaded_from_session' ) );

			add_action( 'woo_wallet_dashboard_content', array( $this, 'woo_wallet_dashboard_content' ) );
			add_action( 'woo_wallet_add_content', array( $this, 'woo_wallet_add_content' ) );
			add_action( 'woo_wallet_transfer_content', array( $this, 'woo_wallet_transfer_content' ) );
			add_action( 'woo_wallet_statement_content', array( $this, 'woo_wallet_statement_content' ) );
			add_filter( 'woo_wallet_nav_menu_items', array( $this, 'woo_wallet_statement_menu_item' ), 10, 2 );
			add_action( 'template_redirect', array( $this, 'maybe_export_statement_csv' ) );
		}
		/**
		 * Remove wallet rechargeable product from the cart
		 * if another product is added to the cart before.
		 *
		 * @param WC_Cart $cart cart.
		 */
		public function woocommerce_cart_loaded_from_session( $cart ) {
			if ( count( $cart->get_cart() ) > 1 ) {
				foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
					$product_id = $cart_item['variation_id'] ? $cart_item['variation_id'] : $cart_item['product_id'];
					if ( get_wallet_rechargeable_product()->get_id() === $product_id ) {
						WC()->cart->remove_cart_item( $cart_item_key );
					}
				}
			}
		}


		/**
		 * Remove order again button for wallet rechargeable order.
		 *
		 * @param WC_Order $order order.
		 */
		public function remove_woocommerce_order_again_button_for_wallet_rechargeable_order( $order ) {
			if ( is_wallet_rechargeable_order( $order ) ) {
				remove_action( 'woocommerce_order_details_after_order_table', 'woocommerce_order_again_button' );
			}
		}

		/**
		 * Add a new item to a menu
		 *
		 * @param string $menu menu.
		 * @param object $args args.
		 * @return string
		 */
		public function add_wallet_nav_menu( $menu, $args ) {
			// Check if add a new item to a menu assigned to Primary Navigation Menu location.
			if ( apply_filters( 'woo_wallet_hide_nav_menu', false, $menu, $args ) || in_array( $args->theme_location, apply_filters( 'woo_wallet_exclude_nav_menu_location', array(), $menu, $args ), true ) ) {
				return $menu;
			}

			if ( ! in_array( $args->theme_location, woo_wallet()->settings_api->get_option( 'mini_wallet_display_location', '_wallet_settings_general', array() ), true ) || ! is_user_logged_in() ) {
				return $menu;
			}

			ob_start();
			woo_wallet()->get_template( 'mini-wallet.php' );
			$mini_wallet = ob_get_clean();
			return $menu . $mini_wallet;
		}

		/**
		 * Change WooCommerce endpoint title for wallet pages.
		 *
		 * @param string $title title.
		 * @param string $endpoint endpoint.
		 */
		public function woocommerce_endpoint_title( $title, $endpoint ) {
			if ( 'woo-wallet' === $endpoint ) {
				return apply_filters( 'woo_wallet_account_menu_title', __( 'My Wallet', 'woo-wallet' ) );
			}
			return $title;
		}

		/**
		 * Register and enqueue frontend styles and scripts
		 */
		public function woo_wallet_styles() {
			wp_register_style( 'woo-wallet-style', woo_wallet()->plugin_url() . '/build/frontend/main.css', array(), WOO_WALLET_PLUGIN_VERSION );
			// Add RTL support.
			wp_style_add_data( 'woo-wallet-style', 'rtl', 'replace' );
			$frontend_asset = include WOO_WALLET_ABSPATH . 'build/frontend/main.asset.php';
			wp_register_script( 'wc-endpoint-wallet', woo_wallet()->plugin_url() . '/build/frontend/main.js', array_merge( $frontend_asset['dependencies'], array( 'jquery' ) ), $frontend_asset['version'], true );
			$wallet_localize_param = array(
				'ajax_url'             => admin_url( 'admin-ajax.php' ),
				'search_user_nonce'    => wp_create_nonce( 'search-user' ),
				'search_by_user_email' => apply_filters( 'woo_wallet_user_search_exact_match', true ),
				'current_user_email'   => is_user_logged_in() ? wp_get_current_user()->user_email : '',
				'i18n'                 => array(
					'non_valid_email_text' => __( 'Please enter a valid email address', 'woo-wallet' ),
					'no_result'            => __( 'No results found', 'woo-wallet' ),
					// Misspelt key kept for scripts that still read it.
					'no_resualt'           => __( 'No results found', 'woo-wallet' ),
					'no_customer_email'    => __( 'No customer found with this email.', 'woo-wallet' ),
					'self_transfer'        => __( "You can't send money to yourself.", 'woo-wallet' ),
					'inputTooShort'        => __( 'Please enter 3 or more characters', 'woo-wallet' ),
					'searching'            => __( 'Searching…', 'woo-wallet' ),
				),
			);
			wp_localize_script( 'wc-endpoint-wallet', 'wallet_param', $wallet_localize_param );
			if ( is_account_page() ) {
				wp_enqueue_style( 'dashicons' );
				wp_enqueue_style( 'select2' );
				wp_enqueue_style( 'woo-wallet-style' );
				wp_enqueue_script( 'selectWoo' );
				wp_enqueue_script( 'wc-endpoint-wallet' );
			}
			// Update only the cashback text of the product this variation form
			// belongs to (not related/upsell products), and restore the
			// product-level text when the selection is cleared.
			$add_to_cart_variation = <<<'JS'
jQuery(function ($) {
	function cashbackFor(form) {
		var $box = $(form).closest('.summary');
		if (!$box.length) { $box = $(form).closest('.product'); }
		return $box.find('.on-woo-wallet-cashback').not($box.find('.products .on-woo-wallet-cashback'));
	}
	$(document).on('show_variation', '.variations_form', function (event, variation) {
		cashbackFor(this).each(function () {
			var $el = $(this);
			if (!$el.data('wwOriginal')) { $el.data('wwOriginal', { html: $el.html(), hidden: 'none' === $el.css('display') }); }
			if (variation.cashback_amount) { $el.html(variation.cashback_html).show(); } else { $el.hide(); }
		});
	});
	$(document).on('reset_data hide_variation', '.variations_form', function () {
		cashbackFor(this).each(function () {
			var original = $(this).data('wwOriginal');
			if (original) { $(this).html(original.html).toggle(!original.hidden); }
		});
	});
});
JS;
			wp_add_inline_script( 'wc-add-to-cart-variation', $add_to_cart_variation );
		}

		/**
		 * WooCommerce wallet menu
		 *
		 * @param array $items items.
		 * @return array
		 */
		public function woo_wallet_menu_items( $items ) {
			if ( is_wallet_account_locked() ) {
				return $items;
			}
			unset( $items['edit-account'] );
			unset( $items['customer-logout'] );
			$items['woo-wallet']      = apply_filters( 'woo_wallet_account_menu_title', __( 'My Wallet', 'woo-wallet' ) );
			$items['edit-account']    = __( 'Account details', 'woo-wallet' );
			$items['customer-logout'] = __( 'Logout', 'woo-wallet' );
			return $items;
		}

		/**
		 * WooCommerce endpoint contents for wallet.
		 */
		public function woo_wallet_endpoint_content() {
			if ( is_wallet_account_locked() ) {
				woo_wallet()->get_template( 'no-access.php' );
			} else {
				woo_wallet()->get_template( 'wc-endpoint-wallet.php' );
			}
		}
		/**
		 * Wallet dashboard main content.
		 */
		public function woo_wallet_dashboard_content() {
			woo_wallet()->get_template( 'dashboard.php' );
		}

		/**
		 * Wallet dashboard top-up endpoint contents.
		 */
		public function woo_wallet_add_content() {
			woo_wallet()->get_template( 'topup.php' );
		}

		/**
		 * Wallet dashboard transfer endpoint contents.
		 */
		public function woo_wallet_transfer_content() {
			woo_wallet()->get_template( 'transfer.php' );
		}

		/**
		 * Wallet dashboard statement endpoint contents.
		 */
		public function woo_wallet_statement_content() {
			woo_wallet()->get_template( 'statement.php' );
		}

		/**
		 * Add the statement tab to the wallet dashboard navigation.
		 *
		 * Registering through `woo_wallet_nav_menu_items` rather than adding a
		 * WooCommerce account endpoint means no new rewrite rule and no flush on
		 * upgrade: `wc-endpoint-wallet.php` already sub-routes on the endpoint
		 * value, and its `woo_wallet_allowed_dashboard_actions` guard allow-lists
		 * `array_keys( $menu_items )`, so `statement` is accepted the moment it
		 * appears here and crafted `wallet_action` values still are not.
		 *
		 * @since 1.6.15
		 * @param array $items                     Nav items.
		 * @param bool  $is_rendred_from_myaccount Whether the wallet is rendering inside My Account.
		 * @return array
		 */
		public function woo_wallet_statement_menu_item( $items, $is_rendred_from_myaccount = true ) {
			$items['statement'] = array(
				'title' => apply_filters( 'woo_wallet_account_statement_menu_title', __( 'Statement', 'woo-wallet' ) ),
				'url'   => $is_rendred_from_myaccount ? esc_url( wc_get_endpoint_url( get_option( 'woocommerce_woo_wallet_endpoint', 'my-wallet' ), 'statement', wc_get_page_permalink( 'myaccount' ) ) ) : add_query_arg( 'wallet_action', 'statement' ),
				'icon'  => 'dashicons dashicons-media-spreadsheet',
			);

			return $items;
		}

		/**
		 * Stream the current user's statement as CSV.
		 *
		 * Deliberately not the admin exporter's path. That one batches into a
		 * file under the uploads directory and is gated on `manage_woocommerce`;
		 * this streams straight to the browser, so no statement is ever written
		 * to disk and the export-directory filename exposure cannot apply here.
		 * Only the escaping helpers are reused, because CSV formula-injection
		 * defence should have exactly one implementation.
		 *
		 * The exported user is always `get_current_user_id()`. No user id is
		 * read from the request under any name.
		 *
		 * @since 1.6.15
		 */
		public function maybe_export_statement_csv() {
			if ( ! isset( $_GET['woo_wallet_statement_csv'] ) ) {
				return;
			}

			$user_id = get_current_user_id();
			if ( ! $user_id ) {
				return;
			}

			$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'woo_wallet_statement_csv' ) ) {
				wp_die( esc_html__( 'This download link has expired. Please reload the statement and try again.', 'woo-wallet' ), '', array( 'response' => 403 ) );
			}

			if ( is_wallet_account_locked( $user_id ) ) {
				wp_die( esc_html__( 'Your wallet is currently locked.', 'woo-wallet' ), '', array( 'response' => 403 ) );
			}

			$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
			$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
			// The statement page pins its resolved currency into the download
			// link so the export cannot land in a different ledger than the one
			// the customer was reading. Ignored outside per-currency mode.
			$currency = isset( $_GET['currency'] ) ? sanitize_text_field( wp_unslash( $_GET['currency'] ) ) : '';

			if ( ! class_exists( 'WooWallet_Statement_Service' ) ) {
				include_once WOO_WALLET_ABSPATH . 'includes/services/class-woo-wallet-statement-service.php';
			}
			if ( ! class_exists( 'TeraWallet_CSV_Exporter' ) ) {
				include_once WOO_WALLET_ABSPATH . 'includes/export/class-terawallet-csv-exporter.php';
			}

			// Converted the same way the on-screen statement is, so the download the
			// customer gets is the statement they were just looking at.
			$statement = WooWallet_Statement_Service::to_display_currency(
				WooWallet_Statement_Service::get_statement( $user_id, $from, $to, $currency )
			);
			$escaper   = new TeraWallet_CSV_Exporter();

			$filename = sprintf( 'wallet-statement-%s-to-%s.csv', $statement['from'], $statement['to'] );

			wc_nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename=' . $filename );

			$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen

			fputcsv(
				$out,
				array(
					__( 'Date', 'woo-wallet' ),
					__( 'Type', 'woo-wallet' ),
					__( 'Details', 'woo-wallet' ),
					__( 'Currency', 'woo-wallet' ),
					__( 'Credit', 'woo-wallet' ),
					__( 'Debit', 'woo-wallet' ),
					__( 'Balance', 'woo-wallet' ),
				)
			);

			fputcsv(
				$out,
				array(
					$statement['from'],
					'',
					$escaper->format_data( __( 'Opening balance', 'woo-wallet' ) ),
					$escaper->format_data( $statement['currency'] ),
					'',
					'',
					$statement['opening'],
				)
			);

			// The on-screen page size does not apply to the CSV: page through the
			// full period so a range too wide to render on one page still
			// exports whole.
			$range = WooWallet_Statement_Service::resolve_range( $from, $to );
			$scope  = array(
				'scoped'   => 'per_currency' === woo_wallet()->wallet->get_currency_mode(),
				'currency' => $statement['currency'],
			);
			$chunk   = 500;
			$offset  = 0;
			$balance = (float) $statement['opening'];

			do {
				$rows = WooWallet_Statement_Service::get_rows( $user_id, $range, $scope, $chunk, $offset );
				foreach ( $rows as $row ) {
					$amount   = $scope['scoped']
						? (float) $row->amount
						: WooWallet_Statement_Service::convert_row_amount( $row, $user_id );
					$balance += 'credit' === $row->type ? $amount : -$amount;
					fputcsv(
						$out,
						array(
							$row->date,
							$escaper->format_data( woo_wallet_get_transaction_type_label( $row->category ) ),
							$escaper->format_data( wp_strip_all_tags( (string) $row->details ) ),
							$escaper->format_data( $scope['scoped'] ? strtoupper( (string) $row->currency ) : $statement['currency'] ),
							'credit' === $row->type ? $amount : '',
							'debit' === $row->type ? $amount : '',
							$balance,
						)
					);
				}
				$offset += $chunk;
			} while ( count( $rows ) === $chunk );

			fputcsv(
				$out,
				array(
					$statement['to'],
					'',
					$escaper->format_data( __( 'Closing balance', 'woo-wallet' ) ),
					$escaper->format_data( $statement['currency'] ),
					$statement['totals']['credited'],
					$statement['totals']['debited'],
					$statement['closing'],
				)
			);

			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			exit;
		}

		/**
		 * Do wallet frontend load functions.
		 */
		public function woo_wallet_frontend_loaded() {
			/**
			 * Process wallet recharge.
			 */
			if ( isset( $_POST['woo_wallet_balance_to_add'] ) && ! empty( $_POST['woo_wallet_balance_to_add'] ) ) { // phpcs:disable WordPress.Security.NonceVerification.Missing
				$is_valid = $this->is_valid_wallet_recharge_amount( wp_unslash( $_POST['woo_wallet_balance_to_add'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				// Refuse before the customer pays: a top-up in a currency with no rate to the
				// store currency is never credited (1.7.5).
				$manager = Woo_Wallet_Currency_Manager::instance();
				if ( $is_valid['is_valid'] && 'per_currency' !== woo_wallet()->wallet->get_currency_mode() && ! $manager->can_convert( $manager->get_active_currency(), $manager->get_base_currency() ) ) {
					$is_valid = array(
						'is_valid' => false,
						'message'  => __( 'Wallet top-up is not available in this currency. Please switch to the store currency.', 'woo-wallet' ),
					);
				}
				if ( $is_valid['is_valid'] ) {
					$product = get_wallet_rechargeable_product();
					if ( $product ) {
						if ( ! is_wallet_rechargeable_cart() ) {
							woo_wallet_persistent_cart_update();
						}
						wc()->cart->empty_cart();
						wc()->cart->add_to_cart( $product->get_id(), 1, 0, array(), array( 'recharge_amount' => apply_filters( 'woo_wallet_rechargeable_amount', round( sanitize_text_field( wp_unslash( $_POST['woo_wallet_balance_to_add'] ) ), 2 ) ) ) );
						$redirect_url = apply_filters( 'woo_wallet_redirect_to_checkout_after_added_amount', true ) ? wc_get_checkout_url() : wc_get_cart_url();
						wp_safe_redirect( $redirect_url );
						exit();
					}
				} else {
					wc_add_notice( $is_valid['message'], 'error' );
				}
			}
			/**
			 * Process wallet transfer.
			 */
			if ( isset( $_POST['woo_wallet_transfer_fund'] ) && apply_filters( 'woo_wallet_is_enable_transfer', 'on' === woo_wallet()->settings_api->get_option( 'is_enable_wallet_transfer', '_wallet_settings_general', 'on' ) ) ) {
				$response = $this->do_wallet_transfer();
				if ( ! $response['is_valid'] ) {
					wc_add_notice( $response['message'], 'error' );
				} else {
					wc_add_notice( $response['message'] );
					$location = wp_get_raw_referer() ? wp_get_raw_referer() : esc_url( wc_get_account_endpoint_url( get_option( 'woocommerce_woo_wallet_endpoint', 'my-wallet' ) ) );
					wp_safe_redirect( $location );
					exit();
				}
			}
		}

		/**
		 * Check wallet recharge amount.
		 *
		 * @param float $amount amount.
		 * @return array
		 */
		public function is_valid_wallet_recharge_amount( $amount = 0 ) {
			$response         = array( 'is_valid' => true );
			$min_topup_amount = woo_wallet()->settings_api->get_option( 'min_topup_amount', '_wallet_settings_general', 0 );
			$max_topup_amount = woo_wallet()->settings_api->get_option( 'max_topup_amount', '_wallet_settings_general', 0 );
			if ( isset( $_POST['woo_wallet_topup'] ) && wp_verify_nonce( wp_unslash( $_POST['woo_wallet_topup'] ), 'woo_wallet_topup' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				if ( $min_topup_amount && $amount < $min_topup_amount ) {
					$response = array(
						'is_valid' => false,
						/* translators: Minimum topup amount */
						'message'  => sprintf( __( 'The minimum amount needed for wallet top up is %s', 'woo-wallet' ), wc_price( $min_topup_amount, woo_wallet_wc_price_args() ) ),
					);
				}
				if ( $max_topup_amount && $amount > $max_topup_amount ) {
					$response = array(
						'is_valid' => false,
						/* translators: Maximum topup amount */
						'message'  => sprintf( __( 'Wallet top up amount should be less than %s', 'woo-wallet' ), wc_price( $max_topup_amount, woo_wallet_wc_price_args() ) ),
					);
				}
				if ( $min_topup_amount && $max_topup_amount && ( $amount < $min_topup_amount || $amount > $max_topup_amount ) ) {
					$response = array(
						'is_valid' => false,
						/* translators: 1. Minimum topup amount 2.Minimum topup amount */
						'message'  => sprintf( __( 'Wallet top up amount should be between %1$s and %2$s', 'woo-wallet' ), wc_price( $min_topup_amount, woo_wallet_wc_price_args() ), wc_price( $max_topup_amount, woo_wallet_wc_price_args() ) ),
					);
				}
			} else {
				$response = array(
					'is_valid' => false,
					'message'  => __( 'Cheatin&#8217; huh?', 'woo-wallet' ),
				);
			}
			return apply_filters( 'woo_wallet_is_valid_wallet_recharge_amount', $response, $amount );
		}

		/**
		 * Do transfer wallet amount.
		 *
		 * Form-side wrapper: validates nonce + form-render idempotency claim, parses
		 * `$_POST`, then delegates to `WooWallet_Transfer_Service::execute()` which
		 * runs the same logic as the REST `POST /me/transfer` handler.
		 *
		 * @return array
		 */
		public function do_wallet_transfer() {
			if ( ! isset( $_POST['woo_wallet_transfer'] ) || ! wp_verify_nonce( wp_unslash( $_POST['woo_wallet_transfer'] ), 'woo_wallet_transfer' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				return array(
					'is_valid' => false,
					'message'  => __( 'Cheatin&#8217; huh?', 'woo-wallet' ),
				);
			}

			$current_user_id = get_current_user_id();
			if ( ! $current_user_id ) {
				return array(
					'is_valid' => false,
					'message'  => __( 'You must be logged in to transfer funds.', 'woo-wallet' ),
				);
			}

			// Single-use idempotency claim — defeats parallel-burst replay of the same form.
			// Nonces alone are not consumed on use, so an attacker can fire N concurrent POSTs
			// with one captured nonce. The transient is created per-form-render and must be
			// claimed atomically here; a second concurrent submission with the same key fails.
			// (REST `POST /me/transfer` uses a different mechanism — `Idempotency-Key` header
			// stored by `WooWallet_Idempotency` — so the two surfaces don't collide.)
			$idem_key = isset( $_POST['woo_wallet_idempotency_key'] ) ? sanitize_key( wp_unslash( $_POST['woo_wallet_idempotency_key'] ) ) : '';
			if ( $idem_key && ! $this->claim_transfer_idempotency_key( $current_user_id, $idem_key ) ) {
				return array(
					'is_valid' => false,
					'message'  => __( 'This transfer was already submitted. Please refresh the form and try again.', 'woo-wallet' ),
				);
			}

			$whom_id = isset( $_POST['woo_wallet_transfer_user_id'] ) ? absint( sanitize_text_field( wp_unslash( $_POST['woo_wallet_transfer_user_id'] ) ) ) : 0;
			$amount  = isset( $_POST['woo_wallet_transfer_amount'] ) ? floatval( sanitize_text_field( wp_unslash( $_POST['woo_wallet_transfer_amount'] ) ) ) : 0;
			$note    = isset( $_POST['woo_wallet_transfer_note'] ) && ! empty( $_POST['woo_wallet_transfer_note'] ) ? sanitize_text_field( wp_unslash( $_POST['woo_wallet_transfer_note'] ) ) : '';

			if ( ! class_exists( 'WooWallet_Transfer_Service' ) ) {
				include_once WOO_WALLET_ABSPATH . 'includes/services/class-woo-wallet-transfer-service.php';
			}
			$result = WooWallet_Transfer_Service::execute( $current_user_id, $whom_id, $amount, $note );

			// Form callers only inspect is_valid + message; service returns extra fields safely.
			return array(
				'is_valid' => (bool) $result['is_valid'],
				'message'  => isset( $result['message'] ) ? $result['message'] : '',
			);
		}

		/**
		 * Atomically claim a per-form idempotency token. Returns true the first time the
		 * token is seen, false on every subsequent (concurrent or replayed) submission.
		 *
		 * Implementation: the token is stored in a transient at form-render time. We
		 * acquire it via delete_transient(), which compiles to a single DELETE on the
		 * options table — atomic at the DB level. Two concurrent requests cannot both
		 * succeed in deleting the same row.
		 *
		 * @param int    $user_id Owning user.
		 * @param string $key     Token from the form.
		 * @return bool True if claim succeeded (token was valid and is now consumed).
		 */
		private function claim_transfer_idempotency_key( $user_id, $key ) {
			$transient_key = 'wwxfer_' . $user_id . '_' . $key;
			if ( false === get_transient( $transient_key ) ) {
				return false;
			}
			return (bool) delete_transient( $transient_key );
		}

		/**
		 * Issue a fresh idempotency token for a transfer form render. Stored as a
		 * transient under the user's id so only that user can later claim it.
		 *
		 * @param int $user_id User the form will be submitted by.
		 * @return string Token to embed in a hidden form field.
		 */
		public function issue_transfer_idempotency_key( $user_id ) {
			$user_id = absint( $user_id );
			if ( ! $user_id ) {
				return '';
			}
			$key = wp_generate_password( 24, false, false );
			set_transient( 'wwxfer_' . $user_id . '_' . $key, 1, 10 * MINUTE_IN_SECONDS );
			return $key;
		}

		/**
		 * Make rechargeable product purchasable
		 *
		 * @param boolean           $is_purchasable is_purchasable.
		 * @param WC_Product object $product product.
		 * @return boolean
		 */
		public function make_woo_wallet_recharge_product_purchasable( $is_purchasable, $product ) {
			$wallet_product = get_wallet_rechargeable_product();
			if ( $wallet_product ) {
				if ( $wallet_product->get_id() === $product->get_id() ) {
					$is_purchasable = true;
				}
			}
			return $is_purchasable;
		}

		/**
		 * Set topup product price at run time
		 *
		 * @param WC_Cart $cart cart.
		 */
		public function woo_wallet_set_recharge_product_price( $cart ) {
			$product = get_wallet_rechargeable_product();
			if ( ! $product || empty( $cart->cart_contents ) ) {
				return;
			}
			foreach ( $cart->cart_contents as $key => $value ) {
				if ( isset( $value['recharge_amount'] ) && $value['recharge_amount'] && $product->get_id() == $value['product_id'] ) {
					$price = (float) $value['recharge_amount'];
					if ( ! wc_prices_include_tax() ) {
						// The typed amount is tax-inclusive. Prices here are entered
						// excluding tax, so back the tax out — the customer then pays
						// exactly the typed amount.
						$price = WOO_Wallet_Helper::get_topup_net_price( $price, $value['data'], WC_Tax::get_rates( $value['data']->get_tax_class(), WC()->customer ) );
					}
					$value['data']->set_price( $price );
				}
			}
		}

		/**
		 * Mark a checkout top-up line so it credits the typed amount. Fires for
		 * classic and block (Store API) checkout alike.
		 *
		 * @param WC_Order_Item_Product $item          Order line item.
		 * @param string                $cart_item_key Cart item key.
		 * @param array                 $values        Cart item data.
		 */
		public function mark_topup_order_line_item( $item, $cart_item_key, $values ) {
			if ( ! empty( $values['recharge_amount'] ) ) {
				$item->add_meta_data( WOO_Wallet_Helper::TOPUP_GROSS_META, 'yes', true );
			}
		}

		/**
		 * Refuse coupons on a wallet top-up unless the store allows them.
		 *
		 * @param bool         $valid     Whether the coupon is valid so far.
		 * @param WC_Coupon    $coupon    Coupon.
		 * @param WC_Discounts $discounts Discounts object holding the cart/order items.
		 * @return bool
		 * @throws Exception Shown to the customer as the coupon error.
		 */
		public function restrict_coupon_on_topup( $valid, $coupon, $discounts ) {
			if ( ! $valid || 'on' === woo_wallet()->settings_api->get_option( 'allow_coupons_on_topup', '_wallet_settings_general', 'off' ) ) {
				return $valid;
			}
			$product = get_wallet_rechargeable_product();
			if ( ! $product ) {
				return $valid;
			}
			foreach ( $discounts->get_items() as $item ) {
				if ( isset( $item->product ) && $item->product instanceof WC_Product && $product->get_id() === $item->product->get_id() ) {
					throw new Exception( esc_html__( 'Coupons cannot be used on a wallet top-up.', 'woo-wallet' ) );
				}
			}
			return $valid;
		}

		/**
		 * Restrict customer to order other product along with rechargeable product
		 *
		 * @param boolean $valid is valid.
		 * @return boolean
		 */
		public function restrict_other_from_add_to_cart( $valid ) {
			if ( is_wallet_rechargeable_cart() ) {
				wc()->cart->empty_cart();
			}
			return $valid;
		}

		/**
		 * Filter WooCommerce available payment gateway
		 * for add balance to wallet
		 *
		 * @param array $_available_gateways _available_gateways.
		 * @return boolean
		 */
		public function woocommerce_available_payment_gateways( $_available_gateways ) {
			// A top-up cart, or an existing top-up order being paid (order-pay page
			// or Store API order-pay route). Either one restricts the list.
			$order_id = absint( get_query_var( 'order-pay' ) );
			$order_id = $order_id ? $order_id : $this->store_api_pay_order_id;
			$is_topup = is_wallet_rechargeable_cart() || ( $order_id && is_wallet_rechargeable_order( wc_get_order( $order_id ) ) );
			if ( $is_topup && is_array( $_available_gateways ) ) {
				$_available_gateways = array_intersect_key( $_available_gateways, array_flip( WOO_Wallet_Helper::get_topup_allowed_gateways() ) );
			}
			return $_available_gateways;
		}

		/**
		 * Remember the order paid through the Store API order-pay route
		 * (`/wc/store/v1/checkout/<id>`), which has no `order-pay` query var.
		 * Decided by the matched route handler, not by the URL text.
		 *
		 * @param mixed           $response Response so far.
		 * @param array           $handler  Route handler.
		 * @param WP_REST_Request $request  Request.
		 * @return mixed
		 */
		public function remember_store_api_pay_order( $response, $handler, $request ) {
			$callback                     = $handler['callback'] ?? null;
			$route_class                  = 'Automattic\WooCommerce\StoreApi\Routes\V1\CheckoutOrder';
			$this->store_api_pay_order_id = ( is_array( $callback ) && $callback[0] instanceof $route_class ) ? absint( $request['id'] ) : 0;
			return $response;
		}

		/**
		 * Store API checkout (cart and order-pay): refuse to take payment for a
		 * top-up order with a gateway outside "Allowed Payment Gateways". Runs
		 * just before WooCommerce processes the payment.
		 *
		 * @param WC_Order $order Order about to be paid.
		 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the gateway is not allowed.
		 */
		public function refuse_topup_store_api_gateway( $order ) {
			if ( ! $order instanceof WC_Order || ! $order->needs_payment() || ! is_wallet_rechargeable_order( $order ) ) {
				return;
			}
			if ( in_array( $order->get_payment_method(), WOO_Wallet_Helper::get_topup_allowed_gateways(), true ) ) {
				return;
			}
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'woo_wallet_topup_payment_method_not_allowed', esc_html__( 'This payment method cannot be used for a wallet top-up.', 'woo-wallet' ), 400 );
		}

		/**
		 * Cashback notice
		 */
		public function display_cashback_on_cart_checkout() {
			$cashback_amount = woo_wallet()->cashback->calculate_cashback();
			if ( $cashback_amount && ! is_wallet_rechargeable_cart() && apply_filters( 'display_cashback_notice_at_woocommerce_page', ! is_wallet_account_locked() ) ) :
				$cashback_notice_text = '';
				if ( is_user_logged_in() ) {
					/* translators: 1:cashback amount */
					$cashback_notice_text = apply_filters( 'woo_wallet_cashback_notice_text', sprintf( __( 'Upon placing this order a cashback of %s will be credited to your wallet.', 'woo-wallet' ), wc_price( $cashback_amount, woo_wallet_wc_price_args() ) ), $cashback_amount ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				} else {
					/* translators: 1: Login URL, 2:wallet amount */
					$cashback_notice_text = apply_filters( 'woo_wallet_cashback_notice_text', sprintf( __( 'Please <a href="%1$s">log in</a> to avail %2$s cashback from this order.', 'woo-wallet' ), esc_url( get_permalink( get_option( 'woocommerce_myaccount_page_id' ) ) ), wc_price( $cashback_amount, woo_wallet_wc_price_args() ) ), $cashback_amount ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				wc_print_notice( $cashback_notice_text, 'notice' );
			endif;
		}

		/**
		 * Handel cashback calculation on order processed hook
		 *
		 * @param int     @param WC_Order|int $order order.
		 */
		public function checkout_order_processed( $order ) {
			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( $order );
			}
			if ( ! $order ) {
				return;
			}
			// The snapshot below is computed from the session cart, so it may only be taken for the
			// order that cart just created. The Store API order-pay route fires this hook for an
			// EXISTING order while an unrelated cart is loaded: no snapshot, no fee item; credit time
			// recomputes the cashback from the order itself (1.7.6). Both signals: the route is
			// recorded by remember_store_api_pay_order(), the query var is set by newer WooCommerce
			// and only believed inside the Store API hook (on classic checkout it is customer input).
			// ponytail: no has_cart_hash() check — the Store API hashes the cart total before
			// payment-method fees settle, so it would also skip legitimate block checkouts.
			$is_order_pay = $this->store_api_pay_order_id || ( doing_action( 'woocommerce_store_api_checkout_order_processed' ) && absint( get_query_var( 'order-pay' ) ) );
			if ( $is_order_pay || ! WC()->cart ) {
				return;
			}
			$cashback_amount = woo_wallet()->cashback->calculate_cashback();
			if ( $cashback_amount && ! is_wallet_rechargeable_order( wc_get_order( $order->get_id() ) ) && is_user_logged_in() ) {
				WOO_Wallet_Helper::update_order_meta_data( $order->get_id(), '_wallet_cashback', $cashback_amount );
				// The currency it was computed in: credited as is only if that is the order's (1.7.6).
				WOO_Wallet_Helper::update_order_meta_data( $order->get_id(), '_wallet_cashback_currency', Woo_Wallet_Cashback::get_cart_cashback_currency() );
			}
			$this->charge_coupon_cashback( $order );
		}

		/**
		 * Put the coupon cashback charge back on an unpaid order the block checkout has rebuilt.
		 *
		 * After a declined card every reload or change of the block checkout page rebuilds the
		 * order from the cart, without the charge. Paid from My Account, the customer then got the
		 * coupon as a discount and as cashback.
		 *
		 * @param WC_Order $order Order, its totals just calculated from its lines.
		 * @return void
		 * @since 1.7.7
		 */
		public function keep_coupon_cashback_charge( $order ) {
			// Only an order that was charged before: a new one gets its charge when it is placed.
			if ( $order instanceof WC_Order && WC()->cart && $order->get_meta( '_coupon_cashback_amount' ) ) {
				$this->charge_coupon_cashback( $order );
			}
		}

		/**
		 * Charge the cart's cashback coupons back on its order: the customer pays the full price
		 * and gets the discount as cashback. A guest gets it once the order is linked to an account.
		 *
		 * @param WC_Order $order Order of the session cart.
		 * @return void
		 * @since 1.7.7 Split from checkout_order_processed().
		 */
		private function charge_coupon_cashback( $order ) {
			$_coupon_cashback_amount = 0;
			$codes                   = array();
			foreach ( WC()->cart->get_coupons() as $code => $coupon ) {
				$coupon_id           = $coupon->get_id();
				$_is_coupon_cashback = get_post_meta( $coupon_id, '_is_coupon_cashback', true );
				if ( 'yes' === $_is_coupon_cashback ) { // Guests too (1.7.7): the order may be linked to an account later.
					$_coupon_cashback_amount += WC()->cart->get_coupon_discount_amount( $code, WC()->cart->display_cart_ex_tax );
					$codes[]                  = $coupon->get_code();
				}
			}
			// A retried checkout reuses the order and keeps what the last attempt wrote (our fee line
			// is not a cart fee, so WooCommerce sees no fee change). Drop it first: the line is
			// replaced, never doubled, and goes away if the cashback coupon was swapped out.
			$stale_fee = false;
			$order->delete_meta_data( '_coupon_cashback_parked_codes' ); // The cart decides: see sync_coupon_cashback_charge().
			foreach ( $order->get_fees() as $item_id => $item ) {
				if ( $item->get_meta( '_wc_wallet_cashback_fee' ) ) {
					$order->remove_item( $item_id );
					$stale_fee = true;
				}
			}
			if ( ! $_coupon_cashback_amount && ( $stale_fee || $order->get_meta( '_coupon_cashback_amount' ) ) ) {
				$order->delete_meta_data( '_coupon_cashback_amount' );
				$order->delete_meta_data( '_coupon_cashback_with_tax' );
				$stale_fee ? $order->calculate_totals( false ) : $order->save(); // calculate_totals() saves.
			}
			if ( $_coupon_cashback_amount ) {
				// Charged with tax: the credit must include it too (1.7.7). Kept on the order, because
				// the shop's tax display can change before the credit.
				if ( WC()->cart->display_cart_ex_tax ) {
					$order->delete_meta_data( '_coupon_cashback_with_tax' );
				} else {
					$order->update_meta_data( '_coupon_cashback_with_tax', '1' );
				}
				// Always snapshot the coupon cashback amount for the credit-time recompute fallback.
				WOO_Wallet_Helper::update_order_meta_data( $order, '_coupon_cashback_amount', $_coupon_cashback_amount );

				// A fee line on every store (1.7.7), not a discount: it survives a recalculation of
				// the order. Stores upgraded through 1.6.1 had the order total raised instead, and
				// lost the charge whenever WooCommerce rebuilt the total from the lines.
				$codes = array_values( array_intersect( $codes, $order->get_coupon_codes() ) );
				WOO_Wallet_Helper::add_coupon_cashback_charge( $order, (float) $_coupon_cashback_amount, $codes );
				// Classic checkout already took the cart total, which holds the charge. Rebuilding it from
				// the lines would drop what another plugin changed on that total only (a gift card).
				// Block checkout always totals the lines, so it is rebuilt there.
				if ( doing_action( 'woocommerce_checkout_order_processed' ) && abs( (float) $order->get_total( 'edit' ) - (float) WC()->cart->get_total( 'edit' ) ) < 0.5 * 10 ** -wc_get_price_decimals() ) {
					$order->save();
				} else {
					$order->calculate_totals( false ); // Saves.
				}
			}
		}

		/**
		 * Sets partial payment amount to cart as negative fee
		 *
		 * @since 1.2.1
		 */
		public function woo_wallet_add_partial_payment_fee() {
			// Declined card, second try: the share this cart's unpaid order already holds, to the cent.
			$cart_share = woo_wallet()->wallet->get_applied_cart_share();
			if ( ! $cart_share && ! is_null( wc()->session ) && wc()->session->get( 'woo_wallet_cart_share' ) && ! woo_wallet()->wallet->get_cart_share() ) {
				// Another cart now, or that order was paid or cancelled: the customer chooses again.
				woo_wallet()->wallet->clear_partial_payment_session();
			}
			$balance        = woo_wallet()->wallet->get_wallet_balance( get_current_user_id(), 'edit' );
			$session_amount = ( ! is_null( wc()->session ) ) ? (float) wc()->session->get( 'partial_payment_amount', 0 ) : 0;
			$desired        = ( $session_amount && $balance >= $session_amount ) ? $session_amount : $balance;
			$desired        = (float) apply_filters( 'woo_wallet_partial_payment_amount', $desired );

			// Cap to what the cart/mode actually allows so the applied "Via wallet" line
			// and the wallet debit can never disagree (closes the silent over-cap).
			$max_amount = woo_wallet_get_partial_payment_max_amount();
			if ( $desired > $max_amount ) {
				$desired = $max_amount;
			}

			if ( ( $desired > 0 || $cart_share ) && is_enable_wallet_partial_payment() ) {
				$mode = woo_wallet_get_partial_payment_tax_mode();
				if ( 'tax_inclusive_wallet' === $mode ) {
					// Taxable negative fee: WooCommerce adds its own negative tax on top
					// of the (clamped) base, so the wallet covers the full gross. The
					// desired amount is the GROSS to deduct, so the fee base is grossed
					// down by the effective rate; base + fee-tax reconstructs the gross.
					$ex_tax   = woo_wallet_get_cart_ex_tax_clampable_total();
					$rate     = woo_wallet_get_cart_effective_tax_rate();
					$fee_base = $rate > 0 ? $desired / ( 1 + $rate ) : $desired;
					$fee_base = min( $fee_base, $ex_tax );
					$fee      = array(
						'id'        => '_via_wallet_partial_payment',
						'name'      => __( 'Via wallet', 'woo-wallet' ),
						'amount'    => (float) -1 * $fee_base,
						'taxable'   => true,
						'tax_class' => apply_filters( 'woo_wallet_partial_payment_fee_tax_class', '' ),
					);
				} else {
					$fee = array(
						'id'        => '_via_wallet_partial_payment',
						'name'      => __( 'Via wallet', 'woo-wallet' ),
						'amount'    => (float) -1 * $desired,
						'taxable'   => false,
						'tax_class' => 'non-taxable',
					);
				}
				if ( $cart_share ) {
					$fee['amount'] = -1 * $cart_share['fee'];
				}
				wc()->cart->fees_api()->add_fee( $fee );
			} else {
				$all_fees = wc()->cart->fees_api()->get_fees();
				if ( isset( $all_fees['_via_wallet_partial_payment'] ) ) {
					unset( $all_fees['_via_wallet_partial_payment'] );
					wc()->cart->fees_api()->set_fees( $all_fees );
				}
			}
		}

		/**
		 * Unset Fee tax for partial amount
		 *
		 * @param array  $fee_taxes fee_taxes.
		 * @param object $fee fee.
		 * @return array
		 */
		public function woocommerce_cart_totals_get_fees_from_cart_taxes( $fee_taxes, $fee ) {
			// In `tax_inclusive_wallet` mode the fee is intentionally taxable so the
			// wallet covers the tax line — only strip the tax in `payment` mode.
			if ( '_via_wallet_partial_payment' === $fee->object->id && 'tax_inclusive_wallet' !== woo_wallet_get_partial_payment_tax_mode() ) {
				$fee_taxes = array();
			}
			return $fee_taxes;
		}

		/**
		 * Function that display partial payment option
		 *
		 * @return NULL
		 */
		public function woocommerce_review_order_after_order_total() {
			if ( apply_filters( 'woo_wallet_disable_partial_payment', ( 'on' !== woo_wallet()->settings_api->get_option( 'is_enable_partial_payment', '_wallet_settings_general', 'on' ) || is_full_payment_through_wallet() || is_wallet_rechargeable_cart() || is_wallet_account_locked() ) ) ) {
				return;
			}
			wp_enqueue_style( 'dashicons' );
			woo_wallet()->get_template( 'woo-wallet-partial-payment.php' );
		}

		/**
		 * Add cashback amount and cashback HTML to variation data.
		 *
		 * @param array                $args args.
		 * @param string               $product_class product_class.
		 * @param WC_Product_Variation $variation variation.
		 * @return array
		 */
		public function woocommerce_available_variation( $args, $product_class, $variation ) {
			$cashback_amount = 0;
			if ( 'product' === woo_wallet()->settings_api->get_option( 'cashback_rule', '_wallet_settings_credit', 'cart' ) ) {
				$cashback_amount = woo_wallet()->cashback->get_product_cashback_amount( $variation );
			} elseif ( 'product_cat' === woo_wallet()->settings_api->get_option( 'cashback_rule', '_wallet_settings_credit', 'cart' ) ) {
				$cashback_amount = woo_wallet()->cashback->get_product_category_wise_cashback_amount( $variation );
			}
			$cashback_amount         = apply_filters( 'woo_wallet_variation_cashback_amount', $cashback_amount, $variation );
			$args['cashback_amount'] = $cashback_amount;
			$args['cashback_html']   = wc_price( $cashback_amount, woo_wallet_wc_price_args() ) . __( ' Cashback', 'woo-wallet' );
			return $args;
		}

		/**
		 * Display cashback amount in product
		 *
		 * @return void
		 */
		public function display_cashback() {
			$user_id = get_current_user_id();
			if ( $user_id ) {
				$user         = new WP_User( $user_id );
				$exclude_role = woo_wallet()->settings_api->get_option( 'exclude_role', '_wallet_settings_credit', array() );
				if ( ! array_diff( $user->roles, $exclude_role ) ) {
					return;
				}
			}
			$product = wc_get_product( get_the_ID() );
			if ( ! $product || is_wallet_account_locked() ) {
				return;
			}
			if ( $product->has_child() ) {
				$product = wc_get_product( current( $product->get_children() ) );
			}
			$cashback_amount = 0;
			if ( 'product' === woo_wallet()->settings_api->get_option( 'cashback_rule', '_wallet_settings_credit', 'cart' ) ) {
				$cashback_amount = woo_wallet()->cashback->get_product_cashback_amount( $product );
			} elseif ( 'product_cat' === woo_wallet()->settings_api->get_option( 'cashback_rule', '_wallet_settings_credit', 'cart' ) ) {
				$cashback_amount = woo_wallet()->cashback->get_product_category_wise_cashback_amount( $product );
			}
			$cashback_amount = apply_filters( 'woo_wallet_product_cashback_amount', $cashback_amount, get_the_ID() );
			if ( $cashback_amount ) {
				$cashback_html = '<span class="on-woo-wallet-cashback">' . wc_price( $cashback_amount, woo_wallet_wc_price_args() ) . __( ' Cashback', 'woo-wallet' ) . '</span>';
			} else {
				$cashback_html = '<span class="on-woo-wallet-cashback" style="display:none;"></span>';
			}
			echo apply_filters( 'woo_wallet_product_cashback_html', $cashback_html, get_the_ID() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		/**
		 * What a guest with a cashback coupon must know: the full price is due now.
		 *
		 * @since 1.7.7
		 * @return string
		 */
		private function get_guest_coupon_message(): string {
			/* translators: %s: login URL */
			return sprintf( __( 'You pay the full price now and get the coupon discount as wallet cashback. <a href="%s">Log in</a> or create an account to receive it.', 'woo-wallet' ), esc_url( get_permalink( get_option( 'woocommerce_myaccount_page_id' ) ) ) );
		}

		/**
		 * Tell a guest with a cashback coupon in the cart that an account is needed.
		 *
		 * @since 1.7.7
		 * @return void
		 */
		public function display_guest_coupon_notice(): void {
			if ( ! is_user_logged_in() && WC()->cart && get_woowallet_coupon_cashback_amount() > 0 ) {
				wc_print_notice( $this->get_guest_coupon_message(), 'notice' );
			}
		}

		/**
		 * Update woocommerce coupon message.
		 *
		 * @param string $msg msg.
		 * @param int    $msg_code msg_code.
		 * @param Object $coupon coupon.
		 * @return string
		 */
		public function update_woocommerce_coupon_message_as_cashback( $msg, $msg_code, $coupon ) {
			$coupon_id           = $coupon->get_id();
			$_is_coupon_cashback = get_post_meta( $coupon_id, '_is_coupon_cashback', true );
			if ( 'yes' === $_is_coupon_cashback && 200 === $msg_code ) {
				$msg = is_user_logged_in() ? __( 'Coupon code applied successfully as cashback.', 'woo-wallet' ) : $this->get_guest_coupon_message();
			}
			return $msg;
		}

		/**
		 * Change coupon label in cart and checkout page
		 *
		 * @param string $label label.
		 * @param Object $coupon coupon.
		 * @return string
		 */
		public function change_coupon_label( $label, $coupon ) {
			$coupon_id           = $coupon->get_id();
			$_is_coupon_cashback = get_post_meta( $coupon_id, '_is_coupon_cashback', true );
			if ( 'yes' === $_is_coupon_cashback ) {
				/* translators: coupon code */
				$label = sprintf( esc_html__( 'Cashback: %s', 'woo-wallet' ), $coupon->get_code() );
			}
			return $label;
		}

		/**
		 * Update WC Cart get_total if cashback coupon applied.
		 *
		 * @param mixed $total total.
		 * @return float
		 */
		public function woocommerce_cart_get_total( $total ) {
			if ( ! is_numeric( $total ) ) {
				$total = (float) $total;
			}
			$total += get_woowallet_coupon_cashback_amount();
			return (string) $total;
		}

		/**
		 * Shortcode Wrapper.
		 *
		 * @param string[] $callback Callback function.
		 * @param array    $atts     Attributes. Default to empty array.
		 *
		 * @return string
		 */
		public static function shortcode_wrapper( $callback, $atts = array() ) {
			ob_start();
			call_user_func( $callback, $atts );
			return ob_get_clean();
		}

		/**
		 * Wallet shortcode callback
		 *
		 * @param array $atts atts.
		 * @return string
		 */
		public static function woo_wallet_shortcode_callback( $atts ) {
			return self::shortcode_wrapper( array( 'Woo_Wallet_Frontend', 'woo_wallet_shortcode_output' ), $atts );
		}
		/**
		 * Mini Wallet shortcode
		 *
		 * @param array $atts atts.
		 * @return string Shortcode output
		 */
		public static function mini_wallet_shortcode_callback( $atts ) {
			return self::shortcode_wrapper( array( 'Woo_Wallet_Frontend', 'mini_wallet_shortcode_output' ), $atts );
		}

		/**
		 * Wallet shortcode output
		 *
		 * @param array $atts atts.
		 */
		public static function woo_wallet_shortcode_output( $atts ) {
			if ( ! is_user_logged_in() ) {
				echo '<div class="woocommerce">';
				wc_get_template( 'myaccount/form-login.php' );
				echo '</div>';
			} elseif ( is_wallet_account_locked() ) {
				woo_wallet()->get_template( 'no-access.php' );
			} else {
				wp_enqueue_style( 'dashicons' );
				wp_enqueue_style( 'select2' );
				wp_enqueue_style( 'woo-wallet-style' );
				wp_enqueue_script( 'selectWoo' );
				wp_enqueue_script( 'wc-endpoint-wallet' );
				woo_wallet()->get_template( 'wc-endpoint-wallet.php' );
			}
		}
		/**
		 * Mini wallet shortcode output.
		 *
		 * @param array $atts atts.
		 */
		public static function mini_wallet_shortcode_output( $atts ) {
			?>
			<a href="<?php echo esc_url( wc_get_account_endpoint_url( get_option( 'woocommerce_woo_wallet_endpoint', 'my-wallet' ) ) ); ?>" class="woo-wallet-menu-contents" title="<?php esc_html_e( 'Current wallet balance', 'woo-wallet' ); ?>">
				<span dir="rtl" class="woo-wallet-icon-wallet"></span>
				&nbsp;
				<?php echo woo_wallet()->wallet->get_wallet_balance( get_current_user_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</a>
			<?php
		}

		/**
		 * Restore cart items after wallet top-up.
		 */
		public function restore_woocommerce_cart_items() {
			$saved_cart = woo_wallet_get_saved_cart();
			if ( $saved_cart ) {
				foreach ( $saved_cart as $cart_item_key => $restore_item ) {
					$product = wc_get_product( $restore_item['variation_id'] ? $restore_item['variation_id'] : $restore_item['product_id'] );
					if ( $product ) {
						wc()->cart->cart_contents[ $cart_item_key ]         = $restore_item;
						wc()->cart->cart_contents[ $cart_item_key ]['data'] = wc_get_product( $restore_item['variation_id'] ? $restore_item['variation_id'] : $restore_item['product_id'] );
						do_action( 'woocommerce_restore_cart_item', $cart_item_key, wc()->cart );

						do_action( 'woocommerce_cart_item_restored', $cart_item_key, wc()->cart );
					}
				}

				woo_wallet_persistent_cart_destroy();
			}
		}
		/**
		 * Check if wallet transfer enabled
		 *
		 * @param bool $is_enable is_enable.
		 */
		public function woo_wallet_is_enable_transfer( $is_enable ) {
			if ( 'on' !== woo_wallet()->settings_api->get_option( 'is_enable_wallet_transfer', '_wallet_settings_general', 'on' ) ) {
				$is_enable = false;
			}
			return $is_enable;
		}
		/**
		 * Check if wallet top-up enabled
		 *
		 * @param bool $is_enable is_enable.
		 */
		public function woo_wallet_is_enable_top_up( $is_enable ) {
			if ( 'on' !== woo_wallet()->settings_api->get_option( 'is_enable_wallet_topup', '_wallet_settings_general', 'on' ) ) {
				$is_enable = false;
			}
			return $is_enable;
		}
	}

}
Woo_Wallet_Frontend::instance();
