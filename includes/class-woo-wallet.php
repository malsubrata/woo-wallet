<?php
/**
 * Main wallet calss
 *
 * @package StandaloneTech
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}
/**
 * Main wallet calss
 */
final class Woo_Wallet {

	/**
	 * The single instance of the class.
	 *
	 * @var Woo_Wallet
	 * @since 1.0.0
	 */
	protected static $_instance = null;

	/**
	 * Setting API instance
	 *
	 * @var Woo_Wallet_Settings_API
	 */
	public $settings_api = null;

	/**
	 * Wallet instance.
	 *
	 * @var Woo_Wallet_Wallet
	 */
	public $wallet = null;
	/**
	 * Cashback instance.
	 *
	 * @var Woo_Wallet_Cashback
	 */
	public $cashback = null;
	/**
	 * Wallet REST API
	 *
	 * @var WooWallet_API
	 */
	public $rest_api = null;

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
		// Self-assign before doing anything else so a re-entrant
		// `woo_wallet()` call (e.g. `Woo_Wallet_Frontend::instance()`
		// auto-instantiating during `includes()` and dereferencing
		// `woo_wallet()->settings_api` from its constructor) returns this
		// same instance instead of triggering a second `new self()` that
		// double-registers every hook in `init_hooks()`.
		self::$_instance = $this;

		$this->includes();
		$this->init_hooks();
		do_action( 'woo_wallet_loaded' );
	}

	/**
	 * Check request
	 *
	 * @param string $type Type.
	 * @return bool
	 */
	private function is_request( $type ) {
		switch ( $type ) {
			case 'admin':
				return is_admin();
			case 'ajax':
				return defined( 'DOING_AJAX' );
			case 'cron':
				return defined( 'DOING_CRON' );
			case 'frontend':
				return ( ! is_admin() || defined( 'DOING_AJAX' ) ) && ! defined( 'DOING_CRON' );
		}
	}

	/**
	 * Load plugin files
	 */
	public function includes() {
		include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-helper.php';
		include_once WOO_WALLET_ABSPATH . 'includes/helper/woo-wallet-util.php';
		include_once WOO_WALLET_ABSPATH . 'includes/helper/woo-wallet-transaction-types.php';
		include_once WOO_WALLET_ABSPATH . 'includes/helper/woo-wallet-update-functions.php';
		include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-install.php';

		include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-settings-api.php';
		$this->settings_api = new Woo_Wallet_Settings_API();

		include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-wallet.php';
		$this->wallet = new Woo_Wallet_Wallet();

		include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-cashback.php';
		$this->cashback = new Woo_Wallet_Cashback();

		include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-widgets.php';

		// Loaded unconditionally and early: captures `user_register` before
		// `woocommerce_init` so SSO / programmatic signups still get credited.
		include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-signup-handler.php';
		new Woo_Wallet_Signup_Handler();

		if ( $this->is_request( 'admin' ) ) {
			include_once WOO_WALLET_ABSPATH . 'includes/export/class-terawallet-csv-exporter.php';
			include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-settings.php';
			include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-go-pro-page.php';
			include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-admin.php';
			include_once WOO_WALLET_ABSPATH . 'includes/admin/class-woo-wallet-pro-gates.php';
			include_once WOO_WALLET_ABSPATH . 'includes/admin/class-woo-wallet-optin-notice.php';
		}
		if ( $this->is_request( 'frontend' ) ) {
			include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-frontend.php';
		}
		if ( $this->is_request( 'ajax' ) ) {
			include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-ajax.php';
		}
	}

	/**
	 * Plugin url
	 *
	 * @return string path
	 */
	public function plugin_url() {
		return untrailingslashit( plugins_url( '/', WOO_WALLET_PLUGIN_FILE ) );
	}

	/**
	 * Plugin init
	 */
	private function init_hooks() {
		register_activation_hook( WOO_WALLET_PLUGIN_FILE, array( 'Woo_Wallet_Install', 'install' ) );
		// Pending DB migrations run here, not at include time — see the docblock
		// on Woo_Wallet_Install::update() for why.
		add_action( 'plugins_loaded', array( 'Woo_Wallet_Install', 'update' ), 20 );
		// Post saves a migration flagged for later — unsafe during plugins_loaded.
		add_action( 'admin_init', 'woo_wallet_maybe_clear_topup_product_description' );
		register_deactivation_hook( WOO_WALLET_PLUGIN_FILE, array( $this, 'deactivate_plugin' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WOO_WALLET_PLUGIN_FILE ), array( $this, 'plugin_action_links' ) );
		add_action( 'init', array( $this, 'init' ), 5 );
		add_action( 'widgets_init', array( $this, 'woo_wallet_widget_init' ) );
		add_action( 'woocommerce_init', array( $this, 'woocommerce_loaded_callback' ) );
		// Registers WooCommerce Blocks integration.
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'add_woocommerce_block_support' ) );
		// Register Gutenberg blocks.
		add_action( 'init', array( $this, 'register_wallet_balance_block' ) );
		do_action( 'woo_wallet_init' );
	}

	/**
	 * Plugin init
	 */
	public function init() {
		$this->load_plugin_textdomain();
		include_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-payment-method.php';
		$this->add_marketplace_support();
		$this->add_multicurrency_support();
		// Currency providers are now registered (above), so a pending one-shot
		// normalization of legacy non-base ledger rows can run. Cheap no-op when
		// the marker is unset.
		woo_wallet_maybe_normalize_legacy_currency_rows();
		add_filter( 'woocommerce_email_classes', array( $this, 'woocommerce_email_classes' ), 999 );
		add_filter( 'woocommerce_template_directory', array( $this, 'woocommerce_template_directory' ), 10, 2 );
		add_filter( 'woocommerce_payment_gateways', array( $this, 'load_gateway' ) );

		$credit_statuses = (array) apply_filters( 'wallet_credit_purchase_order_status', array( 'processing', 'completed' ) );
		foreach ( $credit_statuses as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this->wallet, 'wallet_credit_purchase' ) );
		}
		// Top-ups held until Completed must still be credited when the filter leaves Completed out.
		if ( ! in_array( 'completed', $credit_statuses, true ) ) {
			add_action( 'woocommerce_order_status_completed', array( $this->wallet, 'credit_held_topup' ) );
		}

		add_action( 'woocommerce_checkout_order_processed', array( $this->wallet, 'woocommerce_order_processed' ), 99 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this->wallet, 'woocommerce_order_processed' ), 99 );

		add_action( 'woocommerce_cart_emptied', array( $this->wallet, 'clear_partial_payment_session' ) );
		// Last: other plugins may still change the total in this hook.
		add_action( 'woocommerce_after_calculate_totals', array( $this->wallet, 'drop_stale_cart_share' ), PHP_INT_MAX );
		add_action( 'woocommerce_after_calculate_totals', array( $this->wallet, 'stop_risen_block_checkout' ), PHP_INT_MAX );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this->wallet, 'resume_cart_share_order' ), 10, 2 );

		// Order-pay page: the two hooks above do not run there, and WooCommerce can have added
		// the wallet fee to the order since they last did.
		add_action( 'woocommerce_before_pay_action', array( $this->wallet, 'debit_partial_payment_before_order_pay' ) );

		// Optional: debit partial payment only once the order reaches a paid status
		// (when the `partial_payment_debit_on` setting is `payment_complete`).
		foreach ( apply_filters( 'wallet_debit_partial_payment_status', array( 'processing', 'completed' ) ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this->wallet, 'maybe_debit_partial_payment_on_status' ) );
		}
		// Hold a paid order whose wallet fee was not debited in full. The status filters keep it
		// out of processing for payment_complete() and COD; the status hook is the fallback for
		// other gateways, after the debit above (10) and before cashback (12).
		add_filter( 'woocommerce_payment_complete_order_status', array( $this->wallet, 'hold_underpaid_partial_payment_status' ), 20, 3 );
		add_filter( 'woocommerce_cod_process_payment_order_status', array( $this->wallet, 'hold_underpaid_partial_payment_status' ), 20, 2 );
		foreach ( array( 'processing', 'completed' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this->wallet, 'verify_partial_payment_on_paid_status' ), 11, 3 );
		}
		add_action( 'woocommerce_order_status_on-hold', array( $this->wallet, 'note_undebited_partial_payment_on_hold' ) );

		foreach ( WOO_Wallet_Helper::get_cashback_order_statuses() as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this->wallet, 'wallet_cashback' ), 12 );
		}

		add_action( 'woocommerce_before_order_object_save', array( $this->wallet, 'credit_linked_guest_order' ) );
		add_action( 'woocommerce_order_before_calculate_totals', array( $this->wallet, 'sync_coupon_cashback_charge' ), 10, 2 );

		add_action( 'woocommerce_order_status_cancelled', array( $this->wallet, 'process_cancelled_order' ) );
		add_action( 'woocommerce_before_delete_order', array( $this->wallet, 'keep_partial_payment_return' ) );
		add_action( 'before_delete_post', array( $this->wallet, 'keep_partial_payment_return' ) );
		Woo_Wallet_Wallet::refund_ledger_since(); // Start the 1.7.5 refund counters' clock on upgrade.
		add_action( 'woocommerce_order_refunded', array( $this->wallet, 'process_refunded_order' ), 10, 2 );
		add_action( 'woocommerce_order_refunded', array( $this->wallet, 'process_partial_payment_refund' ), 10, 2 );
		add_action( 'woocommerce_order_refunded', array( $this->wallet, 'reverse_topup_on_refund' ), 10, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( $this->wallet, 'reverse_topup_on_status' ) );
		add_action( 'woocommerce_order_status_refunded', array( $this->wallet, 'reverse_topup_on_status' ) );

		add_filter( 'woocommerce_reports_get_order_report_query', array( $this, 'woocommerce_reports_get_order_report_query' ) );
		add_filter( 'woocommerce_analytics_revenue_query_args', array( $this, 'remove_wallet_rechargable_order_from_analytics' ) );
		add_filter( 'woocommerce_analytics_orders_stats_query_args', array( $this, 'remove_wallet_rechargable_order_from_analytics' ) );

		add_filter( 'woocommerce_analytics_orders_select_query', array( $this, 'woocommerce_analytics_orders_select_query_callback' ) );

		add_action( 'woocommerce_new_order_item', array( $this, 'woocommerce_new_order_item' ), 10, 2 );

		add_action( 'deleted_user', array( $this, 'delete_user_transaction_records' ) );

		// Invalidate the Reports dashboard summary cache on any ledger write.
		add_action( 'woo_wallet_transaction_recorded', array( $this, 'flush_reports_cache' ) );

		add_action( 'woocommerce_order_data_store_cpt_get_orders_query', array( $this, 'filter_wallet_topup_orders' ), 10, 2 );

		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_woocommerce_query_vars' ) );

		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', array( $this, 'woocommerce_order_item_fee_after_calculate_taxes_callback' ), 10 );
	}

	/**
	 * Add WooCommerce query vars.
	 *
	 * @param type $query_vars query_vars.
	 * @return type
	 */
	public function add_woocommerce_query_vars( $query_vars ) {
		$query_vars['woo-wallet'] = get_option( 'woocommerce_woo_wallet_endpoint', 'my-wallet' );
		return $query_vars;
	}

	/**
	 * Runs the required processes when the plugin is deactivated.
	 *
	 * @since 1.5.0
	 */
	public function deactivate_plugin() {
		delete_option( 'woo_wallet_is_active' );
		flush_rewrite_rules();
		do_action( 'woo_wallet_deactivated' );
	}
	/**
	 * WooWallet init widget
	 */
	public function woo_wallet_widget_init() {
		register_widget( 'Woo_Wallet_Topup' );
	}

	/**
	 * Register the Wallet Balance Gutenberg block.
	 *
	 * Uses the block.json metadata in the build directory. WordPress auto-discovers
	 * scripts, styles, and the render callback from the metadata file.
	 *
	 * @since 1.7.0
	 */
	public function register_wallet_balance_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		$block_dir = WOO_WALLET_ABSPATH . 'build/blocks/mini-wallet';
		if ( file_exists( $block_dir . '/block.json' ) ) {
			register_block_type( $block_dir );
		}
	}
	/**
	 * Override WooCommerce email template directory.
	 *
	 * @param string $template_dir template dir.
	 * @param string $template Template.
	 */
	public function woocommerce_template_directory( $template_dir, $template ) {
		if ( in_array( $template, array( 'emails/low-wallet-balance.php', 'emails/user-new-transaction.php' ), true ) ) {
			$template_dir = 'woo-wallet';
		}
		return $template_dir;
	}

	/**
	 * Load WooCommerce-dependent class files.
	 *
	 * Hooked on `woocommerce_init`, which fires inside the core `init` action
	 * only after WooCommerce is fully loaded — so WC_Settings_API and
	 * WC_REST_Controller are guaranteed defined, and text-domain just-in-time
	 * loading works (no `_doing_it_wrong` notice). The hook never fires when
	 * WooCommerce is inactive, so no class-existence guard is required.
	 */
	public function woocommerce_loaded_callback() {
		include_once WOO_WALLET_ABSPATH . 'includes/abstracts/abstract-woo-wallet-actions.php';
		require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-actions.php';
		include_once WOO_WALLET_ABSPATH . 'includes/api/class-woo-wallet-api.php';
		$this->rest_api = new WooWallet_API();
	}

	/**
	 * Add settings link to plugin list.
	 *
	 * @param array $links links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		$action_links = array(
			'settings' => '<a href="' . admin_url( 'admin.php?page=woo-wallet-settings' ) . '" aria-label="' . esc_attr__( 'View Wallet settings', 'woo-wallet' ) . '">' . esc_html__( 'Settings', 'woo-wallet' ) . '</a>',
		);

		return array_merge( $action_links, $links );
	}

	/**
	 * Text Domain loader
	 */
	public function load_plugin_textdomain() {
		$locale = determine_locale();
		$locale = apply_filters( 'plugin_locale', $locale, 'woo-wallet' );

		unload_textdomain( 'woo-wallet', true );
		load_textdomain( 'woo-wallet', WP_LANG_DIR . '/woo-wallet/woo-wallet-' . $locale . '.mo' );
		load_plugin_textdomain( 'woo-wallet', false, plugin_basename( dirname( WOO_WALLET_PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * WooCommerce wallet payment gateway loader
	 *
	 * @param array $load_gateways load_gateways.
	 * @return array
	 */
	public function load_gateway( $load_gateways ) {
		$load_gateways[] = 'Woo_Gateway_Wallet_payment';
		return $load_gateways;
	}

	/**
	 * WooCommerce email loader
	 *
	 * @param array $emails emails.
	 * @return array
	 */
	public function woocommerce_email_classes( $emails ) {
		$emails['Woo_Wallet_Email_New_Transaction']    = include WOO_WALLET_ABSPATH . 'includes/emails/class-woo-wallet-email-new-transaction.php';
		$emails['Woo_Wallet_Email_Low_Wallet_Balance'] = include WOO_WALLET_ABSPATH . 'includes/emails/class-woo-wallet-email-low-wallet-balance.php';
		return $emails;
	}

	/**
	 * Exclude rechargable orders from admin report
	 *
	 * @param array $query query.
	 * @return array
	 */
	public function woocommerce_reports_get_order_report_query( $query ) {
		$rechargable_orders = get_wallet_rechargeable_orders();
		if ( ! empty( $rechargable_orders ) && apply_filters( 'woo_wallet_exclude_wallet_rechargeable_orders_from_report', true ) ) {
			$exclude_orders  = implode( ', ', $rechargable_orders );
			$query['where'] .= " AND posts.ID NOT IN ({$exclude_orders})";
		}
		return $query;
	}
	/**
	 * Exclude rechargable orders from admin analytics
	 *
	 * @param array $query_vars query_vars.
	 * @return array
	 */
	public function remove_wallet_rechargable_order_from_analytics( $query_vars ) {
		if ( get_wallet_rechargeable_product() && apply_filters( 'woo_wallet_exclude_wallet_rechargeable_orders_from_report', true ) ) {
			$query_vars['product_excludes'][] = get_wallet_rechargeable_product()->get_id();
		}

		return $query_vars;
	}
	/**
	 * Remove wallet rechargeable product from analytics.
	 *
	 * @param object $results results.
	 * @return object
	 */
	public function woocommerce_analytics_orders_select_query_callback( $results ) {
		if ( $results && isset( $results->data ) && ! empty( $results->data ) ) {
			foreach ( $results->data as $key => $result ) {
				$order = wc_get_order( $result['order_id'] );
				if ( is_wallet_rechargeable_order( $order ) ) {
					unset( $results->data[ $key ] );
				}
			}
		}
		return $results;
	}
	/**
	 * Load marketplace supported file.
	 */
	public function add_marketplace_support() {
		if ( class_exists( 'WCMp' ) ) {
			include_once WOO_WALLET_ABSPATH . 'includes/marketplace/wc-merketplace/class-woo-wallet-wcmp-gateway.php';
			include_once WOO_WALLET_ABSPATH . 'includes/marketplace/wc-merketplace/class-woo-wallet-wcmp.php';
		}
		if ( class_exists( 'WeDevs_Dokan' ) ) {
			include_once WOO_WALLET_ABSPATH . 'includes/marketplace/dokan/class-woo-wallet-dokan.php';
		}
		if ( class_exists( 'WCFMmp' ) ) {
			include_once WOO_WALLET_ABSPATH . 'includes/marketplace/wcfmmp/class-woo-wallet-wcfmmp.php';
		}
	}
	/**
	 * Load multicurrency supported file.
	 *
	 * Boots the provider abstraction (interface + manager + first-class
	 * providers + generic fallback), fires the public registration hook
	 * for third-party adapters, then constructs the unified integration
	 * that owns every wallet-side currency hook.
	 */
	public function add_multicurrency_support() {
		include_once WOO_WALLET_ABSPATH . 'includes/multicurrency/interface-woo-wallet-currency-provider.php';
		include_once WOO_WALLET_ABSPATH . 'includes/multicurrency/class-woo-wallet-abstract-currency-provider.php';
		include_once WOO_WALLET_ABSPATH . 'includes/multicurrency/class-woo-wallet-currency-manager.php';
		include_once WOO_WALLET_ABSPATH . 'includes/multicurrency/providers/class-woo-wallet-currency-provider-generic.php';
		include_once WOO_WALLET_ABSPATH . 'includes/multicurrency/providers/class-woo-wallet-currency-provider-woocs.php';
		include_once WOO_WALLET_ABSPATH . 'includes/multicurrency/providers/class-woo-wallet-currency-provider-wcml.php';
		include_once WOO_WALLET_ABSPATH . 'includes/multicurrency/providers/class-woo-wallet-currency-provider-curcy.php';
		include_once WOO_WALLET_ABSPATH . 'includes/multicurrency/providers/class-woo-wallet-currency-provider-aelia.php';
		include_once WOO_WALLET_ABSPATH . 'includes/multicurrency/providers/class-woo-wallet-currency-provider-yaycurrency.php';

		$manager = Woo_Wallet_Currency_Manager::instance();
		$manager->register_provider( new Woo_Wallet_Currency_Provider_WOOCS(), 10 );
		$manager->register_provider( new Woo_Wallet_Currency_Provider_WCML(), 10 );
		$manager->register_provider( new Woo_Wallet_Currency_Provider_CURCY(), 10 );
		$manager->register_provider( new Woo_Wallet_Currency_Provider_Aelia(), 10 );
		$manager->register_provider( new Woo_Wallet_Currency_Provider_YayCurrency(), 10 );
		$manager->register_provider( new Woo_Wallet_Currency_Provider_Generic(), 100 );

		do_action( 'woo_wallet_register_currency_providers', $manager );

		include_once WOO_WALLET_ABSPATH . 'includes/multicurrency/class-woo-wallet-multicurrency-integration.php';
		new Woo_Wallet_Multicurrency_Integration();
	}
	/**
	 * Store fee key to order item meta.
	 *
	 * @param Int               $item_id ItemId.
	 * @param WC_Order_Item_Fee $item Item.
	 */
	public function woocommerce_new_order_item( $item_id, $item ) {
		if ( 'fee' === $item->get_type() && property_exists( $item, 'legacy_fee_key' ) ) {
			update_metadata( 'order_item', $item_id, '_legacy_fee_key', $item->legacy_fee_key );
		}
	}
	/**
	 * Soft-delete a deleted user's wallet transaction records.
	 *
	 * Fires on the `deleted_user` hook. Marks the user's ledger rows as deleted
	 * (recoverable) rather than physically removing them, preserving an audit trail.
	 *
	 * @param int $id Deleted user ID.
	 */
	public function delete_user_transaction_records( $id ) {
		if ( apply_filters( 'woo_wallet_delete_transaction_records', true, $id ) ) {
			delete_user_wallet_transactions( absint( $id ), false );
		}
	}

	/**
	 * Bump the Reports dashboard cache version so the next read recomputes.
	 *
	 * Hooked to `woo_wallet_transaction_recorded`; the version is part of the
	 * summary transient key (see Woo_Wallet_Reports_Data::get_summary), so a
	 * single incremented option invalidates every cached summary at once.
	 */
	public function flush_reports_cache() {
		update_option( 'woo_wallet_reports_cache_version', (int) get_option( 'woo_wallet_reports_cache_version', 0 ) + 1, false );
	}

	/**
	 * Filter wallet topup orders.
	 *
	 * @param array $query query.
	 * @param array $query_vars query_vars.
	 * @return array
	 */
	public function filter_wallet_topup_orders( $query, $query_vars ) {
		if ( ! empty( $query_vars['topuporders'] ) && $query_vars['topuporders'] ) {
			$query['meta_query'][] = array(
				'key'   => '_wc_wallet_purchase_credited',
				'value' => true,
			);
		}

		return $query;
	}

	/**
	 * Registers WooCommerce Blocks integration.
	 */
	public static function add_woocommerce_block_support() {
		if ( class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-payments-blocks.php';
			add_action(
				'woocommerce_blocks_payment_method_type_registration',
				function ( Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry ) {
					$payment_method_registry->register( new WOO_Wallet_Payments_Blocks() );
				}
			);
		}

		require_once WOO_WALLET_ABSPATH . 'includes/class-woo-wallet-partial-payment-blocks.php';
		add_action(
			'woocommerce_blocks_cart_block_registration',
			function ( $integration_registry ) {
				$integration_registry->register( new WOO_Wallet_Partial_Payment_Blocks() );
			}
		);
		add_action(
			'woocommerce_blocks_checkout_block_registration',
			function ( $integration_registry ) {
				$integration_registry->register( new WOO_Wallet_Partial_Payment_Blocks() );
			}
		);

		// A guest with a cashback coupon in the cart is told that it needs an account (1.7.7).
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => 'woo-wallet',
				'schema_type'     => ARRAY_A,
				'data_callback'   => function () {
					return array( 'guest_cashback_coupon' => ! is_user_logged_in() && WC()->cart && get_woowallet_coupon_cashback_amount() > 0 );
				},
				'schema_callback' => function () {
					return array(
						'guest_cashback_coupon' => array(
							'description' => __( 'A guest has a cashback coupon in the cart.', 'woo-wallet' ),
							'type'        => 'boolean',
							'context'     => array( 'view', 'edit' ),
							'readonly'    => true,
						),
					);
				},
			)
		);

		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'apply-partial-payment',
				'callback'  => function ( $data ) {
					if ( is_null( wc()->session ) ) {
						return;
					}
					// Locked wallets cannot be spent — clear any prior opt-in amount.
					if ( is_wallet_account_locked() ) {
						wc()->session->set( 'partial_payment_amount', 0 );
						return;
					}
					$amount = isset( $data['amount'] ) ? (float) $data['amount'] : 0;
					$max    = woo_wallet_get_partial_payment_max_amount();
					if ( $max > 0 && $amount > $max ) {
						$amount = $max;
					}
					wc()->session->set( 'partial_payment_amount', $amount );
				},
			)
		);
	}

	/**
	 * Set wallet partial amount tax.
	 *
	 * @param WC_Order_Item_Fee $item item.
	 * @return void
	 */
	public function woocommerce_order_item_fee_after_calculate_taxes_callback( $item ) {
		if ( ! is_a( $item, 'WC_Order_Item_Fee' ) ) {
			return;
		}
		// `_legacy_fee_key` meta is only written once the item is saved (see
		// woocommerce_new_order_item), but the Store API recalculates taxes on the
		// unsaved item — there the key exists solely as the public property set by
		// WC_Checkout::create_order_fee_lines(). Without this fallback WooCommerce's
		// negative-fee tax apportionment survives and the wallet debit is inflated
		// by the fee tax.
		$fee_key = $item->get_meta( '_legacy_fee_key' );
		if ( ! $fee_key && property_exists( $item, 'legacy_fee_key' ) ) {
			$fee_key = $item->legacy_fee_key;
		}
		// Keep the fee tax in `tax_inclusive_wallet` mode (the wallet pays the tax);
		// only zero it in `payment` mode.
		if ( '_via_wallet_partial_payment' === $fee_key && 'tax_inclusive_wallet' !== woo_wallet_get_partial_payment_tax_mode() ) {
			$item->set_taxes( false );
		}
	}

	/**
	 * Load template
	 *
	 * @param string $template_name Tempate Name.
	 * @param array  $args args.
	 * @param string $template_path Template Path.
	 * @param string $default_path Default path.
	 */
	public function get_template( $template_name, $args = array(), $template_path = '', $default_path = '' ) {
		if ( $args && is_array( $args ) ) {
			extract( $args ); // phpcs:ignore
		}
		$located = $this->locate_template( $template_name, $template_path, $default_path );
		include $located;
	}

	/**
	 * Locate template file
	 *
	 * @param string $template_name template_name.
	 * @param string $template_path template_path.
	 * @param string $default_path default_path.
	 * @return string
	 */
	public function locate_template( $template_name, $template_path = '', $default_path = '' ) {
		$default_path = apply_filters( 'woo_wallet_template_path', $default_path );
		if ( ! $template_path ) {
			$template_path = 'woo-wallet';
		}
		if ( ! $default_path ) {
			$default_path = WOO_WALLET_ABSPATH . 'templates/';
		}
		// Look within passed path within the theme - this is priority.
		$template = locate_template( array( trailingslashit( $template_path ) . $template_name, $template_name ) );
		// Add support of third perty plugin.
		$template = apply_filters( 'woo_wallet_locate_template', $template, $template_name, $template_path, $default_path );
		// Get default template.
		if ( ! $template ) {
			$template = $default_path . $template_name;
		}
		return $template;
	}
}
