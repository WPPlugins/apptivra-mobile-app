<?php
/**
 * Plugin Name:       AppTivra – Mobile App Builder
 * Plugin URI:        https://apptivra.com/wordpress-plugin
 * Description:       Turns your WordPress website or WooCommerce store into an Android and iPhone app: shopper accounts, in-app checkout, order updates and automatic new post notifications. The app is designed and built on apptivra.com.
 * Version:           0.13.1
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            AppTivra
 * Author URI:        https://apptivra.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       apptivra-mobile-app
 * WC requires at least: 8.3
 * WC tested up to: 11.3
 *
 * Two kinds of sites:
 * - WooCommerce stores get a native shopping app (everything below).
 * - Other WordPress sites get a website app: the site inside an app with its menu as tabs, push notifications
 *   (also automatically for new posts). Pages opened in the app
 *   (user agent contains "AppTivraApp") get the body class "apptivra-in-app" and no admin bar.
 *
 * How the pieces fit (WooCommerce):
 * - The phone app reads products and keeps its cart through WooCommerce's own Store API (/wp-json/wc/store/v1),
 *   identified by a Cart-Token. Nothing here is needed for that.
 * - Checkout: the app opens  /?apptivra_checkout=<one-time code>  (or ?apptivra_cart=<Cart-Token> for guests).
 *   The link itself changes nothing: it shows a "Continue to checkout" form (the app presses it for the shopper).
 *   The form is protected with a nonce tied to this browser. Then we copy the app's cart into this browser's
 *   WooCommerce session, sign the shopper in if the code says so, and send them to the normal checkout page.
 *   When the order is placed, the app's cart is emptied.
 * - Accounts: /wp-json/apptivra/v1/login|register|lost-password|logout|me|delete-account with app tokens (only their SHA-256 is stored).
 * - Notifications: the phones register with apptivra.com. Order status changes are sent to apptivra.com, signed
 *   with the store's connect key (AppTivra → Home).
 * - Setup (includes/class-apptivra-setup.php): the admin goes to apptivra.com, signs up or logs in, and comes back
 *   with a one-use code that this plugin swaps for the connect key (no copying). Then guided steps: name, icon and
 *   colour, design, a test app, publishing. The app is designed and built on apptivra.com; the plugin links there.
 */

if (!defined('ABSPATH')) {
	exit;
}

define('APPTIVRA_WC_VERSION', '0.13.1');
define('APPTIVRA_WC_FILE', __FILE__);
if (!defined('APPTIVRA_URL')) {
	// The AppTivra platform. Can be changed in wp-config.php for testing.
	define('APPTIVRA_URL', 'https://apptivra.com');
}

final class Apptivra_Mobile_App {
	const OPT = 'apptivra_mobile_app';
	const TOKENS_META = '_apptivra_app_tokens';
	const TOKEN_DAYS = 90;
	const NS = 'apptivra/v1';

	public static function init() {
		add_action('before_woocommerce_init', array(__CLASS__, 'woo_features'));
		add_action('rest_api_init', array(__CLASS__, 'routes'));
		add_filter('rest_post_dispatch', array(__CLASS__, 'no_store'), 10, 3);
		add_action('template_redirect', array(__CLASS__, 'checkout_continue'), 1);
		add_action('template_redirect', array(__CLASS__, 'checkout_confirm_page'), 2);
		add_action('wp_enqueue_scripts', array(__CLASS__, 'app_view_style'), 99);
		add_filter('body_class', array(__CLASS__, 'app_view_body_class'));
		add_filter('show_admin_bar', array(__CLASS__, 'app_view_admin_bar'), 99);
		add_action('woocommerce_checkout_order_processed', array(__CLASS__, 'order_placed'), 10, 1);
		add_action('woocommerce_store_api_checkout_order_processed', array(__CLASS__, 'order_placed'), 10, 1);
		add_action('woocommerce_order_status_changed', array(__CLASS__, 'order_status_changed'), 10, 4);
		add_filter('woocommerce_checkout_registration_enabled', array(__CLASS__, 'app_registration_enabled'), 99);
		add_filter('woocommerce_checkout_registration_required', array(__CLASS__, 'app_registration_required'), 99);
		add_filter('woocommerce_create_account_default_checked', array(__CLASS__, 'app_create_account_checked'), 99);
		add_filter('pre_option_woocommerce_registration_generate_password', array(__CLASS__, 'app_no_generated_password'), 99);
		add_filter('pre_option_woocommerce_enable_signup_and_login_from_checkout', array(__CLASS__, 'app_signup_option'), 99);
		add_filter('pre_option_woocommerce_enable_guest_checkout', array(__CLASS__, 'app_guest_option'), 99);
		add_action('admin_menu', array(__CLASS__, 'admin_menu'));
		add_action('admin_post_apptivra_save', array(__CLASS__, 'admin_save'));
		add_action('admin_post_apptivra_start', array(__CLASS__, 'admin_start'));
		add_action('admin_post_apptivra_finish', array(__CLASS__, 'admin_finish'));
		add_action('admin_enqueue_scripts', array(__CLASS__, 'admin_style'));
		add_filter('plugin_action_links_' . plugin_basename(__FILE__), array(__CLASS__, 'action_links'));
		add_action('init', array(__CLASS__, 'link_files'), 1);
		add_action('init', array(__CLASS__, 'schedule_refresh'));
		add_action('apptivra_refresh', array(__CLASS__, 'refresh'));
		add_action('wp_head', array(__CLASS__, 'banner_meta'), 1);
		add_action('wp_enqueue_scripts', array(__CLASS__, 'banner'));
		add_action('transition_post_status', array(__CLASS__, 'post_published'), 10, 3);
		add_action('apptivra_post_push', array(__CLASS__, 'post_push'));
	}

	/** Orders are only read and saved with WooCommerce's own functions, so both kinds of order storage and the block checkout work. */
	public static function woo_features() {
		if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
		}
	}

	/* ------------------------------------------------------------------ website → app */

	/** Asks apptivra.com twice a day for the app's name, type, banner and link details (only while connected). */
	public static function schedule_refresh() {
		$next = wp_next_scheduled('apptivra_refresh');
		if (self::connect_key()) {
			if (!$next) {
				wp_schedule_event(time() + HOUR_IN_SECONDS, 'twicedaily', 'apptivra_refresh');
			}
		} elseif ($next) {
			wp_clear_scheduled_hook('apptivra_refresh');
		}
	}

	/** Returns an error text, or '' when the details were updated. */
	public static function refresh() {
		if (!self::connect_key()) {
			return __('Not connected to AppTivra yet.', 'apptivra-mobile-app');
		}
		list($code, $res) = self::platform_post('/api/woo/connect', self::connect_info());
		if (200 !== $code || empty($res['app'])) {
			return isset($res['error']) ? sanitize_text_field((string) $res['error']) : __('AppTivra did not answer.', 'apptivra-mobile-app');
		}
		$o = self::options();
		$o['app_name']   = sanitize_text_field((string) $res['app']);
		$o['app_type']   = self::type_from($res);
		$o['site_links'] = self::site_links_from($res);
		update_option(self::OPT, $o, false);
		return '';
	}

	/** apptivra.com's answer → the banner and link details we keep, every value checked. */
	private static function site_links_from($res) {
		$in  = isset($res['siteLinks']) && is_array($res['siteLinks']) ? $res['siteLinks'] : array();
		$out = array();
		$pkg = '/^[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z][a-zA-Z0-9_]*)+$/';
		if (!empty($in['banner']) && is_array($in['banner'])) {
			$b    = wp_parse_args($in['banner'], array('title' => '', 'text' => '', 'package' => '', 'scheme' => '', 'playUrl' => '', 'appStoreUrl' => ''));
			$play = (string) $b['playUrl'];
			$ios  = (string) $b['appStoreUrl'];
			$out['banner'] = array(
				'title'       => sanitize_text_field((string) $b['title']),
				'text'        => sanitize_text_field((string) $b['text']),
				'package'     => preg_match($pkg, (string) $b['package']) ? (string) $b['package'] : '',
				'scheme'      => preg_match('/^[a-z][a-z0-9]*$/', (string) $b['scheme']) ? (string) $b['scheme'] : '',
				'playUrl'     => 0 === strpos($play, 'https://play.google.com/') ? esc_url_raw($play) : '',
				'appStoreUrl' => 0 === strpos($ios, 'https://apps.apple.com/') ? esc_url_raw($ios) : '',
			);
		}
		if (!empty($in['android']['package']) && !empty($in['android']['fingerprints']) && is_array($in['android']['fingerprints']) && preg_match($pkg, (string) $in['android']['package'])) {
			$prints = array_values(array_filter(array_map('strval', $in['android']['fingerprints']), function ($f) {
				return (bool) preg_match('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', $f);
			}));
			if ($prints) {
				$out['android'] = array('package' => (string) $in['android']['package'], 'fingerprints' => $prints);
			}
		}
		if (!empty($in['apple']) && preg_match('/^[A-Z0-9]{10}\.[A-Za-z0-9.-]+$/', (string) $in['apple'])) {
			$out['apple'] = (string) $in['apple'];
		}
		return $out;
	}

	/**
	 * The two public files Google and Apple read to let product and category links open the app:
	 * /.well-known/assetlinks.json and /.well-known/apple-app-site-association. A real file at that address wins.
	 */
	public static function link_files() {
		$path = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH) : '';
		if (0 !== strpos($path, '/.well-known/')) {
			return;
		}
		$links = self::options()['site_links'];
		$out   = null;
		if ('/.well-known/assetlinks.json' === $path && !empty($links['android'])) {
			$out = array(array(
				'relation' => array('delegate_permission/common.handle_all_urls'),
				'target'   => array(
					'namespace'                => 'android_app',
					'package_name'             => $links['android']['package'],
					'sha256_cert_fingerprints' => $links['android']['fingerprints'],
				),
			));
		} elseif ('/.well-known/apple-app-site-association' === $path && !empty($links['apple'])) {
			$out = array('applinks' => array('details' => array(array(
				'appIDs'     => array($links['apple']),
				'components' => array(array('/' => '/product/*'), array('/' => '/product-category/*')),
			))));
		}
		if (null === $out) {
			return;
		}
		header('Cache-Control: public, max-age=3600');
		wp_send_json($out, 200, JSON_UNESCAPED_SLASHES);
	}

	/** The "Get our app" banner's details when it is on, and this page isn't already inside the app. */
	private static function banner_config() {
		$links = self::options()['site_links'];
		return empty($links['banner']) || self::in_app() || self::app_view() ? null : $links['banner'];
	}

	/** iPhone Safari shows Apple's own app banner for this tag. */
	public static function banner_meta() {
		$b = self::banner_config();
		if ($b && preg_match('/id(\d+)$/', $b['appStoreUrl'], $m)) {
			$url = is_singular() ? get_permalink() : home_url('/');
			echo '<meta name="apple-itunes-app" content="' . esc_attr('app-id=' . $m[1] . ', app-argument=' . $url) . '">' . "\n";
		}
	}

	public static function banner() {
		$b = self::banner_config();
		if ($b) {
			wp_enqueue_script('apptivra-app-banner', plugins_url('assets/app-banner.js', __FILE__), array(), APPTIVRA_WC_VERSION, true);
			wp_add_inline_script('apptivra-app-banner', 'window.apptivraBanner=' . wp_json_encode($b, JSON_HEX_TAG | JSON_HEX_AMP) . ';', 'before');
		}
	}

	/** WooCommerce is active: the site gets the shopping app. Without it, a website app. */
	public static function is_store() {
		return class_exists('WooCommerce');
	}

	/** Who may use the AppTivra pages: shop managers on stores, administrators on other sites. */
	public static function cap() {
		return self::is_store() ? 'manage_woocommerce' : 'manage_options';
	}

	/** The connected app is a website app (or, before connecting, this site would get one). */
	public static function website_app() {
		$t = (string) self::options()['app_type'];
		return '' !== $t ? in_array($t, array('website', 'blog'), true) : !self::is_store();
	}

	/** The connected app is a native news / blog app (posts, topics, search; made on apptivra.com). */
	public static function blog_app() {
		return 'blog' === (string) self::options()['app_type'];
	}

	/** apptivra.com's answer → our app_type option. */
	private static function type_from($res) {
		$t = isset($res['type']) ? (string) $res['type'] : '';
		return in_array($t, array('website', 'blog'), true) ? $t : 'woocommerce';
	}

	/** This page is being shown inside one of our website apps (they add "AppTivraApp" to the user agent). */
	public static function in_app() {
		$ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
		return false !== stripos($ua, 'AppTivraApp');
	}

	/* ------------------------------------------------------------------ settings */

	public static function options() {
		$o = get_option(self::OPT, array());
		return wp_parse_args(is_array($o) ? $o : array(), array(
			'key'          => '',  // apk.<appId>.<secret> from the app's page on apptivra.com
			'connected_at' => '',
			'order_alerts' => '1',
			'app_accounts' => 'offer',
			'app_name'     => '',
			'app_type'     => '', // 'website', 'blog' or 'woocommerce', as apptivra.com said when connecting ('' = not known yet)
			'post_alerts'  => '0', // send a notification when a new post is published
			'last_post'    => '', // what happened to the last new-post notification (shown on Home)
			'texts'        => array(),
			'setup'        => '', // the guided setup: 'open' once connected through it, 'done' when finished ('' = connected another way)
			'setup_next'   => 2, // the step it is at (1-5, 6 = all done), as last seen
			'setup_design' => '', // '1' = the owner kept the ready-made design
			'site_links'   => array(), // banner and link details from apptivra.com (see site_links_from)
		));
	}

	/** [appId, secret] from the connect key, or null. */
	public static function connect_key() {
		$o = self::options();
		if (!preg_match('/^apk\.([a-z0-9]{10,40})\.([A-Za-z0-9_-]{32,80})$/', (string) $o['key'], $m)) {
			return null;
		}
		return array($m[1], $m[2]);
	}

	/** Signed POST to apptivra.com. Returns [http code, decoded body]. */
	public static function platform_post($path, $body, $timeout = 15) {
		$key = self::connect_key();
		if (!$key) {
			return array(0, array('error' => 'Not connected to AppTivra yet.'));
		}
		list($app_id, $secret) = $key;
		$json = wp_json_encode($body);
		$time = (string) time();
		$sig  = hash_hmac('sha256', $time . "\n" . $path . "\n" . $json, $secret);
		$res  = wp_remote_post(rtrim(APPTIVRA_URL, '/') . $path, array(
			'timeout' => $timeout,
			'headers' => array(
				'Content-Type'    => 'application/json',
				'X-AP-App'        => $app_id,
				'X-AP-Time'       => $time,
				'X-AP-Signature'  => $sig,
			),
			'body'    => $json,
		));
		if (is_wp_error($res)) {
			return array(0, array('error' => $res->get_error_message()));
		}
		$data = json_decode(wp_remote_retrieve_body($res), true);
		return array((int) wp_remote_retrieve_response_code($res), is_array($data) ? $data : array());
	}

	/* ------------------------------------------------------------------ REST routes */

	/**
	 * Our answers hold a shopper's own details (account, orders), but the address is the same for everyone. Some hosts'
	 * CDNs keep a copy of any answer without cache rules and give it to the next shopper, so every answer of ours says:
	 * never store this (WooCommerce's own cart answers do the same).
	 */
	public static function no_store($response, $server, $request) {
		if ($response instanceof WP_REST_Response && 0 === strpos((string) $request->get_route(), '/' . self::NS . '/')) {
			$response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
			$response->header('Pragma', 'no-cache');
			$response->header('Expires', 'Wed, 11 Jan 1984 05:00:00 GMT');
			$response->header('Vary', 'Authorization');
		}
		return $response;
	}

	public static function routes() {
		// Routes about one shopper's account need that shopper's app token ("Authorization: Bearer …"). The phone app has no
		// WordPress login cookie, so there is no cookie for another website to misuse (what REST nonces protect against).
		$shopper = array(__CLASS__, 'can_use_account');
		// New accounts only when the store allows customers to make one (see can_register).
		// Open to everyone: signing in, and routes that check their own secret (order key, install id, cart token).
		$public = '__return_true';
		register_rest_route(self::NS, '/status', array('methods' => 'GET', 'callback' => array(__CLASS__, 'rest_status'), 'permission_callback' => $public));
		if (!self::is_store()) {
			return; // Accounts, orders, checkout and reviews are for WooCommerce stores.
		}
		register_rest_route(self::NS, '/login', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_login'), 'permission_callback' => $public));
		register_rest_route(self::NS, '/register', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_register'), 'permission_callback' => array(__CLASS__, 'can_register')));
		register_rest_route(self::NS, '/lost-password', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_lost_password'), 'permission_callback' => $public));
		register_rest_route(self::NS, '/logout', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_logout'), 'permission_callback' => $shopper));
		register_rest_route(self::NS, '/delete-account', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_delete_account'), 'permission_callback' => $shopper));
		register_rest_route(self::NS, '/me', array('methods' => 'GET', 'callback' => array(__CLASS__, 'rest_me'), 'permission_callback' => $shopper));
		register_rest_route(self::NS, '/device-orders', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_device_orders'), 'permission_callback' => $public));
		register_rest_route(self::NS, '/checkout-link', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_checkout_link'), 'permission_callback' => $public));
		register_rest_route(self::NS, '/order-signin', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_order_signin'), 'permission_callback' => $public));
		register_rest_route(self::NS, '/review', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_review'), 'permission_callback' => $shopper));
	}

	/** Permission check of the account routes: a valid app token, for a user who still exists. */
	public static function can_use_account($request) {
		if (self::token_user($request)) {
			return true;
		}
		return new WP_Error('apptivra_sign_in', __('Please sign in again.', 'apptivra-mobile-app'), array('status' => 401));
	}

	/** Permission check of sign-up: the store's own WooCommerce settings must allow customers to create an account. */
	public static function can_register() {
		// The setting as the store saved it: without our own checkout filter, which changes it for checkouts from the app.
		$filter = array(__CLASS__, 'app_signup_option');
		remove_filter('pre_option_woocommerce_enable_signup_and_login_from_checkout', $filter, 99);
		$checkout = get_option('woocommerce_enable_signup_and_login_from_checkout', 'no');
		add_filter('pre_option_woocommerce_enable_signup_and_login_from_checkout', $filter, 99);
		if ('yes' === $checkout || 'yes' === get_option('woocommerce_enable_myaccount_registration', 'no')) {
			return true;
		}
		return new WP_Error('apptivra_no_registration', __('This store does not allow new accounts in the app.', 'apptivra-mobile-app'), array('status' => 403));
	}

	/** Accounts that manage the site: the app never signs these in to the website. */
	private static function is_staff($user_id) {
		return user_can($user_id, 'edit_posts') || user_can($user_id, 'manage_woocommerce') || is_super_admin($user_id);
	}

	/**
	 * Signs the app in with the account made (or used) at checkout. The app proves it placed the order with the
	 * order key from the order-received page plus its install id saved on the order; once per order, within
	 * 2 hours, and only for customer accounts (never staff or admins).
	 */
	public static function rest_order_signin($request) {
		if (!self::allow('order-signin', 10, 15)) {
			return self::err('Too many tries. Please wait a while.', 429);
		}
		$order  = function_exists('wc_get_order') ? wc_get_order(absint($request->get_param('order'))) : null;
		$key    = (string) $request->get_param('key');
		$device = (string) $request->get_param('device');
		if (!$order || '' === $key || !hash_equals((string) $order->get_order_key(), $key)
			|| !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $device) || (string) $order->get_meta('_apptivra_device') !== $device) {
			return self::err('No account to sign in.', 404);
		}
		$user_id = (int) $order->get_customer_id();
		$created = $order->get_date_created();
		if (!$user_id || $order->get_meta('_apptivra_signin') || !$created || $created->getTimestamp() < time() - 2 * HOUR_IN_SECONDS) {
			return self::err('No account to sign in.', 404);
		}
		if (self::is_staff($user_id)) {
			return self::err('Please sign in with your password.', 403);
		}
		$order->update_meta_data('_apptivra_signin', gmdate('c'));
		$order->save();
		return self::new_token($user_id);
	}

	/**
	 * A product review from a signed-in app shopper. Follows the store's own review settings (reviews on, rating
	 * required, "verified owners only") and WordPress's comment rules (moderation, spam checks, duplicates).
	 */
	public static function rest_review($request) {
		if (!self::allow('review', 5, 60)) {
			return self::err('Too many reviews in a short time. Please try again later.', 429);
		}
		$user_id = self::token_user($request);
		if (!$user_id) {
			return self::err('Please sign in to write a review.', 401);
		}
		$product = function_exists('wc_get_product') ? wc_get_product(absint($request->get_param('product'))) : null;
		if (!$product || 'publish' !== $product->get_status()) {
			return self::err('This product could not be found.', 404);
		}
		if ('yes' !== get_option('woocommerce_enable_reviews', 'yes') || !comments_open($product->get_id())) {
			return self::err('This store does not take reviews for this product.', 403);
		}
		$user = get_userdata($user_id);
		if ('yes' === get_option('woocommerce_review_rating_verification_required') && !wc_customer_bought_product($user->user_email, $user_id, $product->get_id())) {
			return self::err('Only customers who bought this product can review it.', 403);
		}
		$rating = absint($request->get_param('rating'));
		$text   = trim(sanitize_textarea_field((string) $request->get_param('review')));
		if ($rating < 1 || $rating > 5) {
			if ('yes' === get_option('woocommerce_review_rating_required', 'yes')) {
				return self::err('Choose a star rating.');
			}
			$rating = 0;
		}
		if ('' === $text) {
			return self::err('Write a few words about the product.');
		}
		$id = wp_new_comment(
			array(
				'comment_post_ID'      => $product->get_id(),
				'comment_author'       => $user->display_name,
				'comment_author_email' => $user->user_email,
				'comment_author_url'   => '',
				'comment_content'      => mb_substr($text, 0, 5000),
				'comment_type'         => 'review',
				'comment_parent'       => 0,
				'user_id'              => $user_id,
			),
			true
		);
		if (is_wp_error($id)) {
			return self::err(wp_strip_all_tags($id->get_error_message()));
		}
		if ($rating) {
			update_comment_meta($id, 'rating', $rating);
		}
		if (class_exists('WC_Comments')) {
			WC_Comments::clear_transients($product->get_id());
		}
		$comment = get_comment($id);
		return array('ok' => true, 'approved' => $comment && '1' === (string) $comment->comment_approved);
	}

	public static function rest_status() {
		$key = self::connect_key();
		return array(
			'plugin'      => APPTIVRA_WC_VERSION,
			'woocommerce' => defined('WC_VERSION') ? WC_VERSION : null,
			'appId'       => $key ? $key[0] : null,
			'currency'    => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : null,
		);
	}

	private static function err($message, $status = 400) {
		return new WP_REST_Response(array('error' => $message), $status);
	}

	/** Max $max tries per $minutes for this visitor and $what; false when over. */
	private static function allow($what, $max = 10, $minutes = 15) {
		$ip  = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
		$key = 'apptivra_rl_' . md5($what . '|' . $ip);
		$n   = (int) get_transient($key);
		if ($n >= $max) {
			return false;
		}
		set_transient($key, $n + 1, $minutes * MINUTE_IN_SECONDS);
		return true;
	}

	private static function new_token($user_id) {
		$token  = bin2hex(random_bytes(32));
		$list   = get_user_meta($user_id, self::TOKENS_META, true);
		$list   = is_array($list) ? $list : array();
		$now    = time();
		$list   = array_filter($list, function ($exp) use ($now) { return $exp > $now; });
		$list[hash('sha256', $token)] = $now + self::TOKEN_DAYS * DAY_IN_SECONDS;
		if (count($list) > 10) {
			asort($list);
			$list = array_slice($list, -10, null, true);
		}
		update_user_meta($user_id, self::TOKENS_META, $list);
		return array(
			'accessToken' => $token,
			'expiresAt'   => gmdate('c', $now + self::TOKEN_DAYS * DAY_IN_SECONDS),
		);
	}

	/** The signed-in shopper from "Authorization: Bearer <app token>", or 0. */
	private static function token_user($request) {
		$h = (string) $request->get_header('authorization');
		if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $h, $m)) {
			return 0;
		}
		$hash  = hash('sha256', strtolower($m[1]));
		// Only rows with our meta key (indexed) are searched, i.e. shoppers who signed in with the app.
		$users = get_users(array(
			'meta_key'     => self::TOKENS_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_compare' => 'LIKE',
			'meta_value'   => $hash, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'number'       => 1,
			'fields'       => 'ID',
		));
		if (!$users) {
			return 0;
		}
		$list = get_user_meta((int) $users[0], self::TOKENS_META, true);
		return (is_array($list) && isset($list[$hash]) && $list[$hash] > time()) ? (int) $users[0] : 0;
	}

	public static function rest_login($request) {
		if (!self::allow('login')) {
			return self::err('Too many tries. Please wait a few minutes.', 429);
		}
		$login = sanitize_text_field((string) $request->get_param('email'));
		$pass  = (string) $request->get_param('password');
		if ($login === '' || $pass === '') {
			return self::err('Enter your email and password.');
		}
		if (is_email($login)) {
			$u = get_user_by('email', $login);
			if ($u) {
				$login = $u->user_login;
			}
		}
		$user = wp_authenticate($login, $pass);
		if (is_wp_error($user)) {
			return self::err('Wrong email or password.', 401);
		}
		return self::new_token($user->ID);
	}

	public static function rest_register($request) {
		if (!self::allow('register', 5, 60)) {
			return self::err('Too many tries. Please wait a while.', 429);
		}
		$email = sanitize_email((string) $request->get_param('email'));
		$pass  = (string) $request->get_param('password');
		if (!is_email($email)) {
			return self::err('Enter a valid email address.');
		}
		if (strlen($pass) < 8) {
			return self::err('Use a password of at least 8 characters.');
		}
		if (email_exists($email)) {
			return self::err('An account with this email already exists. Sign in instead.', 409);
		}
		$id = wc_create_new_customer($email, '', $pass, array(
			'first_name' => sanitize_text_field((string) $request->get_param('firstName')),
			'last_name'  => sanitize_text_field((string) $request->get_param('lastName')),
		));
		if (is_wp_error($id)) {
			return self::err(wp_strip_all_tags($id->get_error_message()));
		}
		self::fill_customer_details($id);
		return self::new_token($id);
	}

	public static function rest_lost_password($request) {
		if (!self::allow('lost', 5, 60)) {
			return self::err('Too many tries. Please wait a while.', 429);
		}
		$email = sanitize_email((string) $request->get_param('email'));
		$user  = $email ? get_user_by('email', $email) : false;
		if ($user) {
			retrieve_password($user->user_login);
		}
		// Same answer whether or not the email has an account.
		return array('ok' => true);
	}

	public static function rest_logout($request) {
		$h = (string) $request->get_header('authorization');
		$id = self::token_user($request);
		if ($id && preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $h, $m)) {
			$list = get_user_meta($id, self::TOKENS_META, true);
			unset($list[hash('sha256', strtolower($m[1]))]);
			update_user_meta($id, self::TOKENS_META, is_array($list) ? $list : array());
		}
		return array('ok' => true);
	}

	/**
	 * "Delete my account" in the app (Apple and Google require it when people can sign up in an app). The shopper
	 * confirms with their password. Personal data goes through WordPress's own erasers (Tools → Erase Personal Data),
	 * so WooCommerce's privacy settings decide whether order details are erased or kept, then the user is deleted.
	 * Only customer accounts: never staff, shop managers or admins.
	 */
	public static function rest_delete_account($request) {
		if (!self::allow('delete-account', 5, 15)) {
			return self::err('Too many tries. Please wait a few minutes.', 429);
		}
		$id   = self::token_user($request);
		$user = $id ? get_userdata($id) : false;
		if (!$user) {
			return self::err('Please sign in again.', 401);
		}
		if (!wp_check_password((string) $request->get_param('password'), $user->user_pass, $id)) {
			return self::err('That password is not right.', 403);
		}
		if (self::is_staff($id)) {
			return self::err('This account manages the store, so it can only be deleted on the website.', 403);
		}
		// WooCommerce Subscriptions: deleting the account would leave a paid subscription nobody can manage.
		if (function_exists('wcs_user_has_subscription')) {
			foreach (array('active', 'pending-cancel', 'on-hold') as $status) {
				if (wcs_user_has_subscription($id, '', $status)) {
					return self::err('You have a subscription with this store. Please cancel it on the website first, then delete your account.', 409);
				}
			}
		}

		// Orders no longer point to this phone, or they would show up again as guest orders in the app.
		for ($page = 1; $page <= 50; $page++) {
			$orders = wc_get_orders(array('customer_id' => $id, 'limit' => 100, 'page' => $page, 'orderby' => 'ID', 'order' => 'ASC'));
			foreach ($orders as $o) {
				if ($o->get_meta('_apptivra_device')) {
					$o->delete_meta_data('_apptivra_device');
					$o->save();
				}
			}
			if (count($orders) < 100) {
				break;
			}
		}

		self::erase_personal_data($user->user_email);

		require_once ABSPATH . 'wp-admin/includes/user.php';
		if (is_multisite()) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
			// A person can belong to other sites of the network: then only this site's membership goes.
			$others  = array_diff(array_keys(get_blogs_of_user($id)), array(get_current_blog_id()));
			$deleted = $others ? (remove_user_from_blog($id, get_current_blog_id()) === true) : wpmu_delete_user($id);
			delete_user_meta($id, self::TOKENS_META);
		} else {
			$deleted = wp_delete_user($id);
		}
		if (!$deleted) {
			return self::err('Your account could not be deleted. Please contact the store.', 500);
		}
		return array('ok' => true);
	}

	/** Runs every personal data eraser on the site (WordPress, WooCommerce, other plugins) for this email. */
	private static function erase_personal_data($email) {
		// The filter belongs to WordPress core.
		$erasers = apply_filters('wp_privacy_personal_data_erasers', array()); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		foreach ((array) $erasers as $eraser) {
			if (empty($eraser['callback']) || !is_callable($eraser['callback'])) {
				continue;
			}
			for ($page = 1; $page <= 100; $page++) {
				try {
					$res = call_user_func($eraser['callback'], $email, $page);
				} catch (Throwable $e) {
					break; // One plugin's eraser failing must not keep the account.
				}
				if (!is_array($res) || !empty($res['done'])) {
					break;
				}
			}
		}
	}

	private static function money($amount, $currency) {
		return array('amount' => wc_format_decimal($amount, wc_get_price_decimals()), 'currencyCode' => $currency);
	}

	public static function rest_me($request) {
		$id = self::token_user($request);
		if (!$id) {
			return self::err('Please sign in again.', 401);
		}
		$c      = new WC_Customer($id);
		$orders = wc_get_orders(array('customer_id' => $id, 'limit' => 20, 'orderby' => 'date', 'order' => 'DESC'));
		$nodes  = array();
		foreach ($orders as $o) {
			$nodes[] = self::order_node($o, true);
		}
		return array(
			'id'        => (string) $id,
			'firstName' => $c->get_first_name() ?: null,
			'lastName'  => $c->get_last_name() ?: null,
			'email'     => $c->get_email() ?: null,
			'phone'     => $c->get_billing_phone() ?: null,
			'orders'    => array('nodes' => $nodes),
		);
	}

	/**
	 * Paid / Pay on delivery / Pending, as the app shows it. WooCommerce's is_paid() is true for every "Processing"
	 * order, including cash on delivery ones that nobody has paid yet, so we look at the paid date instead.
	 */
	private static function payment_state($o) {
		if (in_array($o->get_status(), array('refunded', 'cancelled', 'failed'), true)) {
			return null;
		}
		if ($o->get_date_paid()) {
			return 'PAID';
		}
		return 'cod' === $o->get_payment_method() ? 'PAY_ON_DELIVERY' : 'PENDING';
	}

	/** One order as the app shows it. */
	private static function order_node($o, $with_url) {
		$items = array();
		foreach ($o->get_items() as $item) {
			$items[] = array('title' => $item->get_name(), 'quantity' => (int) $item->get_quantity());
		}
		$status = $o->get_status();
		$node   = array(
			'id'                => (string) $o->get_id(),
			'name'              => '#' . $o->get_order_number(),
			'processedAt'       => $o->get_date_created() ? $o->get_date_created()->format('c') : null,
			'financialStatus'   => self::payment_state($o),
			'fulfillmentStatus' => strtoupper(str_replace('-', '_', $status)),
			'statusLabel'       => wc_get_order_status_name($status),
			'currentTotalPrice' => self::money($o->get_total(), $o->get_currency()),
			'lineItems'         => array('nodes' => $items),
		);
		if ($with_url) {
			$node['url'] = $o->get_view_order_url();
		}
		return $node;
	}

	/**
	 * Guest orders placed from this phone (signed-out shoppers). The app's random install id is only known to that
	 * phone and the store, so it works like an order key. Orders of accounts are never shown here (sign in for those).
	 */
	public static function rest_device_orders($request) {
		if (!self::allow('device-orders', 30, 15)) {
			return self::err('Too many tries. Please wait a while.', 429);
		}
		$device = (string) $request->get_param('device');
		if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $device)) {
			return self::err('Unknown phone.');
		}
		$orders = wc_get_orders(array(
			'customer_id' => 0,
			'limit'       => 20,
			'orderby'     => 'date',
			'order'       => 'DESC',
			'meta_query'  => array(array('key' => '_apptivra_device', 'value' => $device)), // phpcs:ignore WordPress.DB.SlowDBQuery
		));
		$nodes = array();
		foreach ($orders as $o) {
			if ((string) $o->get_meta('_apptivra_device') === $device && !$o->get_customer_id()) {
				$nodes[] = self::order_node($o, false);
			}
		}
		return array('orders' => array('nodes' => $nodes));
	}

	/** One-time link (5 minutes) that opens checkout with the app's cart, signed in when a token is sent. */
	public static function rest_checkout_link($request) {
		if (!self::allow('checkout', 30, 10)) {
			return self::err('Too many tries. Please wait a few minutes.', 429);
		}
		$cart = (string) $request->get_param('cart');
		if (!self::cart_session_key($cart)) {
			return self::err('Your cart could not be found. Please add the items again.', 404);
		}
		$user = 0;
		if ($request->get_header('authorization')) {
			$user = self::token_user($request);
			if (!$user) {
				return self::err('Please sign in again.', 401);
			}
		}
		$code = bin2hex(random_bytes(24));
		set_transient('apptivra_co_' . hash('sha256', $code), array('cart' => $cart, 'user' => $user), 5 * MINUTE_IN_SECONDS);
		return array('url' => add_query_arg('apptivra_checkout', $code, home_url('/')));
	}

	/* ------------------------------------------------------------------ checkout hand-off */

	/** WooCommerce session key inside a Store API Cart-Token, or '' when the token is not valid. */
	public static function cart_session_key($token) {
		if (!is_string($token) || strlen($token) > 2000 || !preg_match('/^[A-Za-z0-9_\-\.]+$/', $token)) {
			return '';
		}
		$utils = 'Automattic\\WooCommerce\\StoreApi\\Utilities\\CartTokenUtils';
		$jwt   = 'Automattic\\WooCommerce\\StoreApi\\Utilities\\JsonWebToken';
		if (class_exists($utils)) {
			if (!$utils::validate_cart_token($token)) {
				return '';
			}
			$payload = $utils::get_cart_token_payload($token);
		} elseif (class_exists($jwt)) {
			if (!$jwt::validate($token, '@' . wp_salt())) {
				return '';
			}
			$payload = (array) $jwt::get_parts($token)->payload;
		} else {
			return '';
		}
		$key = is_array($payload) && isset($payload['user_id']) ? (string) $payload['user_id'] : '';
		return preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $key) ? $key : '';
	}

	/** Copies the account's name and email into its checkout (billing/shipping) details where those are empty. */
	public static function fill_customer_details($user_id) {
		$user = get_userdata($user_id);
		if (!$user || !class_exists('WC_Customer')) {
			return;
		}
		try {
			$c = new WC_Customer($user_id);
		} catch (Exception $e) {
			return;
		}
		$changed = false;
		$pairs   = array(
			'billing_first_name'  => $user->first_name,
			'billing_last_name'   => $user->last_name,
			'billing_email'       => $user->user_email,
			'shipping_first_name' => $user->first_name,
			'shipping_last_name'  => $user->last_name,
		);
		foreach ($pairs as $field => $value) {
			if ('' !== (string) $value && '' === (string) $c->{"get_$field"}()) {
				$c->{"set_$field"}($value);
				$changed = true;
			}
		}
		if ($changed) {
			$c->save();
		}
	}

	const CONFIRM_COOKIE = 'apptivra_confirm';

	/** The nonce action of the "Continue to checkout" form: tied to a random cookie only this browser has. '' = no cookie. */
	private static function confirm_action() {
		$id = isset($_COOKIE[self::CONFIRM_COOKIE]) ? sanitize_key(wp_unslash($_COOKIE[self::CONFIRM_COOKIE])) : '';
		return preg_match('/^[a-f0-9]{64}$/', $id) ? 'apptivra_checkout_' . $id : '';
	}

	/** What a checkout link stands for: [cart token, session key, user id, transient of a one-time code]. */
	private static function checkout_link($code, $cart) {
		$user = 0;
		$tkey = '';
		if ('' !== $code) {
			$tkey = 'apptivra_co_' . hash('sha256', $code);
			$data = get_transient($tkey);
			$cart = is_array($data) ? (string) $data['cart'] : '';
			$user = is_array($data) ? (int) $data['user'] : 0;
		}
		if ($user && get_current_user_id() !== $user && (!get_userdata($user) || self::is_staff($user))) {
			$user = 0; // Staff sign in on the website themselves (with its two-factor and other login rules).
		}
		return array(self::cart_session_key($cart), $user, $tkey);
	}

	/**
	 * Step 1, the link the app opens. It changes nothing: it only shows what will happen and a form to continue.
	 * The app presses the button for the shopper; anyone who got the link another way sees whose account and cart it is.
	 */
	public static function checkout_confirm_page() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only shows a form; checkout_continue() checks its nonce.
		if (!isset($_GET['apptivra_checkout']) && !isset($_GET['apptivra_cart'])) {
			return;
		}
		$code  = isset($_GET['apptivra_checkout']) ? sanitize_text_field(wp_unslash($_GET['apptivra_checkout'])) : '';
		$cart  = isset($_GET['apptivra_cart']) ? sanitize_text_field(wp_unslash($_GET['apptivra_cart'])) : '';
		$color = isset($_GET['apptivra_color']) ? sanitize_text_field(wp_unslash($_GET['apptivra_color'])) : '';
		// phpcs:enable
		if (!function_exists('WC') || !WC()->session) {
			return;
		}
		list($key, $user) = self::checkout_link($code, $cart);
		if (!$key) {
			wp_safe_redirect(wc_get_cart_url());
			exit;
		}
		$id = bin2hex(random_bytes(32));
		setcookie(self::CONFIRM_COOKIE, $id, array('expires' => 0, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Strict'));
		$_COOKIE[self::CONFIRM_COOKIE] = $id;

		$text = $user
			/* translators: %s: name of the account */
			? sprintf(__('You will check out with the cart from the app, signed in as %s.', 'apptivra-mobile-app'), get_userdata($user)->display_name)
			: __('You will check out as a guest with the cart from the app.', 'apptivra-mobile-app');
		if (is_user_logged_in() && get_current_user_id() !== $user) {
			/* translators: %s: name of the account signed in on the website */
			$text .= ' ' . sprintf(__('You will be signed out of the account %s on this website.', 'apptivra-mobile-app'), wp_get_current_user()->display_name);
		}
		$html  = '<h1>' . esc_html__('Continue to checkout?', 'apptivra-mobile-app') . '</h1><p>' . esc_html($text) . '</p>';
		$html .= '<p>' . esc_html__('Only continue if you came here from the store\'s app.', 'apptivra-mobile-app') . '</p>';
		$html .= '<form id="apptivra-checkout-form" method="post" action="' . esc_url(home_url('/')) . '">';
		$html .= wp_nonce_field(self::confirm_action(), 'apptivra_nonce', false, false);
		$html .= '<input type="hidden" name="apptivra_code" value="' . esc_attr($code) . '">';
		$html .= '<input type="hidden" name="apptivra_token" value="' . esc_attr($cart) . '">';
		$html .= '<input type="hidden" name="apptivra_color" value="' . esc_attr($color) . '">';
		// Filled in by the app itself (its random install id), never from the link.
		$html .= '<input type="hidden" name="apptivra_device" value="">';
		$html .= '<p><button type="submit" class="button">' . esc_html__('Continue to checkout', 'apptivra-mobile-app') . '</button> ';
		$html .= '<a class="button" href="' . esc_url(wc_get_cart_url()) . '">' . esc_html__('Cancel', 'apptivra-mobile-app') . '</a></p></form>';
		nocache_headers();
		wp_die($html, esc_html__('Checkout', 'apptivra-mobile-app'), array('response' => 200)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped above.
	}

	/** Step 2, the form of step 1: nothing happens without its nonce, whoever is or isn't signed in. */
	public static function checkout_continue() {
		if (!isset($_POST['apptivra_nonce'])) {
			return; // Not our form.
		}
		$action = self::confirm_action();
		if ('' === $action || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['apptivra_nonce'])), $action)) {
			wp_die(esc_html__('This page is too old. Please go back to the app and open checkout again.', 'apptivra-mobile-app'), esc_html__('Checkout', 'apptivra-mobile-app'), array('response' => 403));
		}
		if (!function_exists('WC') || !WC()->session) {
			return;
		}
		$code   = isset($_POST['apptivra_code']) ? sanitize_text_field(wp_unslash($_POST['apptivra_code'])) : '';
		$cart   = isset($_POST['apptivra_token']) ? sanitize_text_field(wp_unslash($_POST['apptivra_token'])) : '';
		$color  = isset($_POST['apptivra_color']) ? sanitize_text_field(wp_unslash($_POST['apptivra_color'])) : '';
		$device = isset($_POST['apptivra_device']) ? sanitize_text_field(wp_unslash($_POST['apptivra_device'])) : '';
		$device = preg_match('/^[A-Za-z0-9_-]{16,64}$/', $device) ? $device : '';
		setcookie(self::CONFIRM_COOKIE, '', array('expires' => time() - 3600, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Strict'));

		list($key, $user, $tkey) = self::checkout_link($code, $cart);
		if (!$key) {
			wp_safe_redirect(wc_get_cart_url());
			exit;
		}
		if ($tkey) {
			delete_transient($tkey); // Works once.
		}
		$session = WC()->session;
		$data    = $session->get_session($key, array()); // Before any sign-out below: that may end this very session.
		if ($user && get_current_user_id() !== $user) {
			wp_clear_auth_cookie();
			wp_set_current_user($user);
			wp_set_auth_cookie($user, true);
		} elseif (!$user && is_user_logged_in()) {
			// The app is signed out: check out as a guest, as the page said.
			// The app's cart can belong to that account, so keep the saved cart (WooCommerce deletes it on sign-out) and only leave it.
			remove_action('wp_logout', array($session, 'destroy_session'));
			wp_logout();
			wp_set_current_user(0);
			$session->forget_session();
		}
		if ($user) {
			self::fill_customer_details($user);
		}
		if (is_array($data)) {
			foreach (array('cart', 'cart_totals', 'applied_coupons', 'coupon_discount_totals', 'coupon_discount_tax_totals', 'customer', 'chosen_shipping_methods', 'shipping_for_package_0') as $part) {
				if (isset($data[$part])) {
					$session->set($part, maybe_unserialize($data[$part]));
				}
			}
		}
		$session->set('apptivra_app_cart', $key);
		$session->set('apptivra_device', $device ?: null);
		self::set_order_cookie($key, $device);
		self::set_view_cookie($color);
		$session->set_customer_session_cookie(true);
		$session->save_data();
		WC()->cart->get_cart_from_session();
		nocache_headers();
		wp_safe_redirect(wc_get_checkout_url());
		exit;
	}

	/* ------------------------------------------------------------------ app look on checkout pages */

	const VIEW_COOKIE = 'apptivra_app_view';

	/** Remembers, until the browser closes, that this checkout came from the app, with the app's colour. Signed, so it can't be made up. */
	private static function set_view_cookie($color) {
		$value = '1' . (preg_match('/^#?([0-9a-fA-F]{6})$/', $color, $m) ? strtolower($m[1]) : '');
		$value = $value . '-' . hash_hmac('sha256', 'view|' . $value, wp_salt('auth'));
		setcookie(self::VIEW_COOKIE, $value, array('expires' => 0, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'));
		$_COOKIE[self::VIEW_COOKIE] = $value;
	}

	/** The app's colour ('' = none) from that cookie, or false when this checkout did not come from the app. */
	private static function view_cookie() {
		$v = isset($_COOKIE[self::VIEW_COOKIE]) ? sanitize_key(wp_unslash($_COOKIE[self::VIEW_COOKIE])) : '';
		if (!preg_match('/^(1([0-9a-f]{6})?)-([0-9a-f]{64})$/', $v, $m) || !hash_equals(hash_hmac('sha256', 'view|' . $m[1], wp_salt('auth')), $m[3])) {
			return false;
		}
		return '' !== $m[2] ? '#' . $m[2] : '';
	}

	/** Accounts at app checkout ('offer' / 'require'), or '' when this isn't the app or the store's own setting is used. */
	private static function app_accounts() {
		if (is_admin() && !wp_doing_ajax()) {
			return '';
		}
		if (false === self::view_cookie()) {
			return '';
		}
		$mode = (string) self::options()['app_accounts'];
		return in_array($mode, array('offer', 'require'), true) ? $mode : '';
	}

	/** App checkout offers "Create an account?" (with a password, so the shopper can sign in to the app later). */
	public static function app_registration_enabled($enabled) {
		return self::app_accounts() ? true : $enabled;
	}

	public static function app_registration_required($required) {
		return 'require' === self::app_accounts() ? true : $required;
	}

	public static function app_no_generated_password($value) {
		return self::app_accounts() ? 'no' : $value;
	}

	public static function app_signup_option($value) {
		return self::app_accounts() ? 'yes' : $value;
	}

	public static function app_guest_option($value) {
		return 'require' === self::app_accounts() ? 'no' : $value;
	}

	/** The app's colour ('' = keep the store's) when this page is shown inside the app, else false. */
	private static function app_view() {
		$color = self::view_cookie();
		if (false === $color) {
			return false;
		}
		if (!function_exists('is_checkout') || !(is_checkout() || is_cart() || is_wc_endpoint_url('order-received') || is_wc_endpoint_url('order-pay'))) {
			return false;
		}
		return $color;
	}

	public static function app_view_body_class($classes) {
		if (false !== self::app_view()) {
			$classes[] = 'apptivra-app-view';
		}
		if (self::in_app()) {
			$classes[] = 'apptivra-in-app'; // for the site's own CSS, e.g. .apptivra-in-app .site-footer{display:none}
		}
		return $classes;
	}

	public static function app_view_admin_bar($show) {
		return false !== self::app_view() || self::in_app() ? false : $show;
	}

	/** Inside the app: only the checkout form. The website's header, menu, footer, title and breadcrumbs are hidden. */
	public static function app_view_style() {
		$color = self::app_view();
		if (false === $color) {
			return;
		}
		$hide = implode(',', array_map(function ($sel) {
			return 'body.apptivra-app-view ' . $sel;
		}, array(
			'header.wp-block-template-part', 'footer.wp-block-template-part', '.wp-block-template-part:has(nav)',
			'#masthead', '.site-header', '#site-header', '.site-footer', '#colophon', '#footer', '.footer-widgets',
			'.storefront-handheld-footer-bar', '.storefront-breadcrumb', '.woocommerce-breadcrumb', '.wp-block-woocommerce-breadcrumbs',
			'.wp-block-post-title', '.entry-header', '.page-header', 'h1.entry-title', '.page-title',
			'.wc-block-components-checkout-return-to-cart-button', '.skip-link', '#wpadminbar',
		)));
		$css  = $hide . '{display:none!important}';
		$css .= 'html{margin-top:0!important}body.apptivra-app-view{padding-top:0!important}';
		$css .= 'body.apptivra-app-view .wp-site-blocks,body.apptivra-app-view main,body.apptivra-app-view #content,body.apptivra-app-view .site-content{margin-top:0!important;padding-top:12px!important}';
		$css .= 'body.apptivra-app-view .wp-site-blocks>main{margin-block-start:0!important}';
		$css .= 'body.apptivra-app-view .wp-site-blocks,body.apptivra-app-view #page{padding-bottom:48px!important}';
		if ($color) {
			$css .= 'body.apptivra-app-view .wc-block-components-checkout-place-order-button,body.apptivra-app-view .wc-block-cart__submit-button,body.apptivra-app-view #place_order,body.apptivra-app-view .button.alt,body.apptivra-app-view .checkout-button{background:' . $color . '!important;border-color:' . $color . '!important;color:#fff!important}';
			$css .= 'body.apptivra-app-view a{color:' . $color . '}body.apptivra-app-view input:focus,body.apptivra-app-view select:focus,body.apptivra-app-view .wc-block-components-text-input input:focus{border-color:' . $color . '!important;box-shadow:0 0 0 1px ' . $color . '!important}';
			$css .= 'body.apptivra-app-view .wc-block-components-radio-control__input:checked{border-color:' . $color . '!important}body.apptivra-app-view .wc-block-components-radio-control__input:checked:before{background:' . $color . '!important}';
		}
		wp_register_style('apptivra-app-view', false, array(), APPTIVRA_WC_VERSION);
		wp_enqueue_style('apptivra-app-view');
		wp_add_inline_style('apptivra-app-view', $css); // Built from fixed selectors and a checked hex colour.
		if ('offer' === self::app_accounts() && !is_user_logged_in() && function_exists('is_checkout') && is_checkout()) {
			// Block checkout: tick "Create an account" once when it appears (the shopper can still untick it).
			wp_register_script('apptivra-app-view', false, array(), APPTIVRA_WC_VERSION, true);
			wp_enqueue_script('apptivra-app-view');
			wp_add_inline_script('apptivra-app-view', '(function(){var done=false;function tick(){if(done)return;var b=document.querySelector(".wc-block-checkout__create-account input[type=checkbox]");if(b){done=true;if(!b.checked)b.click();}}var o=new MutationObserver(tick);o.observe(document.documentElement,{childList:true,subtree:true});tick();setTimeout(function(){o.disconnect();},20000);})();');
		}
	}

	/** Classic checkout: "Create an account?" starts ticked in the app (offer mode). */
	public static function app_create_account_checked($checked) {
		return 'offer' === self::app_accounts() ? true : $checked;
	}

	/*
	 * The app's cart and phone id are also kept in a signed browser cookie: when the shopper creates an account at
	 * checkout, WooCommerce starts a new session for the new customer and the session values are gone.
	 */
	const ORDER_COOKIE = 'apptivra_app_order';

	private static function set_order_cookie($key, $device) {
		$value = $key . '|' . ($device ? $device : '');
		$value = $value . '|' . hash_hmac('sha256', $value, wp_salt('auth'));
		setcookie(self::ORDER_COOKIE, $value, array('expires' => 0, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'));
		$_COOKIE[self::ORDER_COOKIE] = $value;
	}

	/** [cart session key, device id] from the cookie, or null. */
	private static function order_cookie() {
		$raw   = isset($_COOKIE[self::ORDER_COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[self::ORDER_COOKIE])) : '';
		$parts = explode('|', $raw);
		if (3 !== count($parts) || !hash_equals(hash_hmac('sha256', $parts[0] . '|' . $parts[1], wp_salt('auth')), $parts[2])) {
			return null;
		}
		return array($parts[0], $parts[1]);
	}

	/** Once the order is placed, empty the app's cart too and remember the order came from the app. */
	public static function order_placed($order) {
		$order = is_numeric($order) ? wc_get_order($order) : $order;
		if (!$order || !function_exists('WC') || !WC()->session) {
			return;
		}
		$key    = WC()->session->get('apptivra_app_cart');
		$device = WC()->session->get('apptivra_device');
		$cookie = self::order_cookie();
		if (!$key && $cookie) {
			list($key, $device) = $cookie;
		}
		if (!$key) {
			return;
		}
		if ($cookie) {
			setcookie(self::ORDER_COOKIE, '', array('expires' => time() - 3600, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'));
		}
		WC()->session->delete_session($key);
		WC()->session->set('apptivra_app_cart', null);
		WC()->session->set('apptivra_device', null);
		$order->update_meta_data('_apptivra_app', '1');
		if (is_string($device) && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $device)) {
			$order->update_meta_data('_apptivra_device', $device);
		}
		$order->save();
	}

	/* ------------------------------------------------------------------ order notifications */

	public static function default_texts() {
		return array(
			'processing' => array(__('Order confirmed', 'apptivra-mobile-app'), __('Thanks! We got your order {order} and are getting it ready.', 'apptivra-mobile-app')),
			'completed'  => array(__('Order complete', 'apptivra-mobile-app'), __('Your order {order} is complete. Enjoy!', 'apptivra-mobile-app')),
			'on-hold'    => array(__('Order on hold', 'apptivra-mobile-app'), __('Your order {order} is on hold. We will be in touch.', 'apptivra-mobile-app')),
			'cancelled'  => array(__('Order cancelled', 'apptivra-mobile-app'), __('Your order {order} was cancelled.', 'apptivra-mobile-app')),
			'refunded'   => array(__('Order refunded', 'apptivra-mobile-app'), __('Your order {order} was refunded.', 'apptivra-mobile-app')),
		);
	}

	public static function order_status_changed($order_id, $from, $to, $order) {
		$o = self::options();
		if ('1' !== $o['order_alerts'] || !self::connect_key()) {
			return;
		}
		$texts = self::default_texts();
		$device = $order ? (string) $order->get_meta('_apptivra_device') : '';
		if (!isset($texts[$to]) || !$order || (!$order->get_customer_id() && '' === $device)) {
			return; // Signed-in shoppers are found by their account, guests by the phone they ordered from.
		}
		$custom = isset($o['texts'][$to]) && is_array($o['texts'][$to]) ? $o['texts'][$to] : array();
		$title  = !empty($custom[0]) ? $custom[0] : $texts[$to][0];
		$body   = !empty($custom[1]) ? $custom[1] : $texts[$to][1];
		$number = '#' . $order->get_order_number();
		list($code, $res) = self::platform_post('/api/woo/order-event', array(
			'customerId' => $order->get_customer_id() ? (string) $order->get_customer_id() : null,
			'deviceId'   => '' !== $device ? $device : null,
			'status'     => $to,
			'title'      => str_replace('{order}', $number, $title),
			'body'       => str_replace('{order}', $number, $body),
			'url'        => 'orders',
		));
		// A private note on the order, so the store can see whether the shopper's phone was told.
		if (200 === $code) {
			$phones = isset($res['phones']) ? (int) $res['phones'] : 0;
			/* translators: %d: number of phones */
			$note = $phones ? sprintf(_n('AppTivra app: notification sent to %d phone.', 'AppTivra app: notification sent to %d phones.', $phones, 'apptivra-mobile-app'), $phones)
				: __('AppTivra app: no notification sent (the shopper has not signed in to the app with notifications on).', 'apptivra-mobile-app');
		} else {
			$note = __('AppTivra app: notification not sent: ', 'apptivra-mobile-app') . (isset($res['error']) ? (string) $res['error'] : 'HTTP ' . $code);
		}
		$order->add_order_note($note);
	}

	/* ------------------------------------------------------------------ admin page */

	public static function action_links($links) {
		array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=apptivra-mobile-app')) . '">' . esc_html__('Settings', 'apptivra-mobile-app') . '</a>');
		return $links;
	}

	/** Pages of this app on apptivra.com that Home links to: [title, icon, what it is, address]. */
	public static function platform_pages($app_id) {
		$web    = self::website_app();
		$blog   = self::blog_app();
		$base   = rtrim(APPTIVRA_URL, '/') . '/dashboard/apps/' . rawurlencode($app_id);
		$design = $blog ? '/blog-design' : ($web ? '/web-design' : '/design');
		$pages  = array(
			'design' => array(__('Design', 'apptivra-mobile-app'), 'dashicons-art', $blog ? __('Home layout, topics, colours and links', 'apptivra-mobile-app') : ($web ? __('Layout, menu, colours and start-up screen', 'apptivra-mobile-app') : __('Home screen blocks, colours and layouts', 'apptivra-mobile-app')), $base . $design),
		);
		if (!$web) { // Shopping features are for store apps.
			$pages['features'] = array(__('Features', 'apptivra-mobile-app'), 'dashicons-star-filled', __('Wishlist, pop-ups, reviews, integrations', 'apptivra-mobile-app'), $base . '/design?open=features');
		}
		$pages['push']     = array(__('Notifications', 'apptivra-mobile-app'), 'dashicons-megaphone', __('Send now or later, automatic messages', 'apptivra-mobile-app'), $base . '/push');
		$pages['builds']   = array(__('Builds', 'apptivra-mobile-app'), 'dashicons-download', __('Android and iPhone app files', 'apptivra-mobile-app'), $base . '/builds');
		$pages['settings'] = array(__('App settings', 'apptivra-mobile-app'), 'dashicons-admin-generic', $web ? __('Icon, name, website and signing keys', 'apptivra-mobile-app') : __('Icon, name, store and signing keys', 'apptivra-mobile-app'), $base . '/settings');
		return $pages;
	}

	public static function admin_menu() {
		$icon = 'dashicons-smartphone';
		add_menu_page('AppTivra', 'AppTivra', self::cap(), 'apptivra-mobile-app', array(__CLASS__, 'admin_page'), $icon, 56);
	}

	/** Styles for AppTivra's page in WordPress admin. */
	public static function admin_style($hook) {
		if (false === strpos((string) $hook, 'apptivra')) {
			return;
		}
		wp_register_style('apptivra-admin', false, array(), APPTIVRA_WC_VERSION);
		wp_enqueue_style('apptivra-admin');
		wp_add_inline_style('apptivra-admin', '.apptivra-home{max-width:1080px;color:#1c1917}.apptivra-home h2,.apptivra-home h3{color:#1c1917}.ap-top{display:flex;align-items:center;gap:12px;margin:18px 0 18px}.ap-top img{border-radius:10px}.ap-top b{display:block;font-size:17px;line-height:1.2}.ap-top div span{color:#78716c;font-size:12px}.ap-pill{margin-left:auto;display:inline-flex;align-items:center;gap:7px;padding:5px 12px;border-radius:999px;background:#f5f5f4;color:#57534e;font-weight:600;font-size:12px}.ap-pill i{width:8px;height:8px;border-radius:50%;background:#a8a29e}.ap-pill.ap-on{background:#ecfdf5;color:#047857}.ap-pill.ap-on i{background:#10b981;box-shadow:0 0 0 3px #d1fae5}.ap-btn{display:inline-flex;align-items:center;gap:6px;border:0;cursor:pointer;padding:11px 20px;border-radius:10px;background:linear-gradient(135deg,#c2410c,#f97316);color:#fff!important;font-size:14px;font-weight:600;text-decoration:none;box-shadow:0 6px 16px -6px rgba(234,88,12,.6)}.ap-btn:hover{filter:brightness(1.05)}.ap-btn:focus{box-shadow:0 0 0 2px #fff,0 0 0 4px #ea580c;outline:0}.ap-hero{display:grid;grid-template-columns:1fr 230px;gap:32px;align-items:center;padding:32px 36px;border-radius:18px;background:radial-gradient(circle at 90% 10%,rgba(249,115,22,.18),transparent 55%),#1c1917;color:#e7e5e4}.ap-hero h2{color:#fff;font-size:26px;line-height:1.2;margin:0 0 10px}.ap-hero p{font-size:14px;color:#d6d3d1;margin:0 0 14px;max-width:520px}.ap-hero .ap-small{font-size:12px;color:#a8a29e;margin:12px 0 0}.ap-ticks{margin:0 0 20px;padding:0;list-style:none}.ap-ticks li{position:relative;padding-left:26px;margin:0 0 8px;font-size:13px;color:#e7e5e4}.ap-ticks li:before{content:\'\';position:absolute;left:0;top:2px;width:16px;height:16px;border-radius:50%;background:#ea580c}.ap-ticks li:after{content:\'\';position:absolute;left:5px;top:5px;width:5px;height:8px;border:solid #fff;border-width:0 2px 2px 0;transform:rotate(45deg)}.ap-phone{justify-self:center;width:190px;height:360px;border-radius:32px;background:#0c0a09;padding:9px;box-shadow:0 24px 50px -20px rgba(0,0,0,.7),inset 0 0 0 2px #44403c}.ap-screen{height:100%;border-radius:24px;background:#fafaf9;overflow:hidden;display:flex;flex-direction:column}.ap-bar{padding:20px 12px 8px;font-weight:700;font-size:11px;color:#1c1917;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.ap-banner{margin:0 10px;height:86px;border-radius:12px;background:linear-gradient(135deg,#c2410c,#fdba74);display:flex;align-items:flex-end;padding:8px}.ap-banner span{color:#fff;font-weight:700;font-size:11px}.ap-dots{display:flex;gap:8px;padding:10px}.ap-dots i{width:28px;height:28px;border-radius:50%;background:#fed7aa}.ap-grid{display:grid;grid-template-columns:1fr 1fr;gap:7px;padding:0 10px;flex:1}.ap-grid i{border-radius:9px;background:#e7e5e4}.ap-posts{flex:1;padding:4px 10px 0}.ap-posts i{display:flex;height:40px;margin-top:8px;border-radius:9px;background:linear-gradient(90deg,#fed7aa 0 40px,#e7e5e4 40px)}.ap-tabs{display:flex;justify-content:space-around;padding:9px 0 12px;border-top:1px solid #e7e5e4;margin-top:8px}.ap-tabs i{width:14px;height:14px;border-radius:4px;background:#d6d3d1}.ap-tabs i:first-child{background:#ea580c}.ap-welcome{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:24px 28px;border-radius:18px;background:radial-gradient(circle at 95% 0,rgba(249,115,22,.22),transparent 50%),#1c1917}.ap-welcome h2{color:#fff;font-size:22px;margin:0 0 6px}.ap-welcome p{color:#d6d3d1;margin:0;font-size:13px}.ap-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:14px 0 4px}.ap-cards a{display:flex;flex-direction:column;gap:4px;padding:16px;background:#fff;border:1px solid #e7e5e4;border-radius:14px;text-decoration:none;color:#1c1917;transition:border-color .15s,box-shadow .15s,transform .15s}.ap-cards a:hover{border-color:#fb923c;box-shadow:0 8px 20px -12px rgba(234,88,12,.5);transform:translateY(-1px)}.ap-cards .dashicons{width:34px;height:34px;font-size:18px;line-height:34px;text-align:center;border-radius:10px;background:#fff7ed;color:#ea580c;margin-bottom:6px}.ap-cards b{font-size:14px}.ap-cards small{color:#78716c;font-size:12px;line-height:1.4}.ap-cols{display:grid;grid-template-columns:1.3fr 1fr;gap:14px;margin-top:14px}.ap-box{background:#fff;border:1px solid #e7e5e4;border-radius:14px;padding:20px 22px}.ap-box h3{margin:0 0 14px;font-size:15px}.ap-check{display:flex;gap:10px;align-items:flex-start;padding:12px;border:1px solid #f5f5f4;border-radius:10px;background:#fafaf9;margin-bottom:14px;cursor:pointer}.ap-check input{margin-top:2px}.ap-check b,.ap-field b{display:block;font-size:13px;margin-bottom:3px}.ap-check small,.ap-field small{display:block;color:#78716c;font-size:12px;line-height:1.45}.ap-field{display:block;margin-bottom:14px}.ap-field select,.ap-field input{width:100%;max-width:none;margin:4px 0 6px}.ap-link-danger{color:#b91c1c!important;border-color:#fecaca!important;margin-left:6px!important}.ap-foot{color:#a8a29e;font-size:12px;margin-top:18px}.ap-foot a{color:#78716c}@media (max-width:782px){.ap-hero{grid-template-columns:1fr;padding:24px}.ap-phone{display:none}.ap-cards,.ap-cols{grid-template-columns:1fr 1fr}.ap-welcome{flex-direction:column;align-items:flex-start}}');
	}

	/** "Start setup": off to apptivra.com to sign up or log in, then back here already connected. */
	public static function admin_start() {
		if (!current_user_can(self::cap())) {
			wp_die(esc_html__('Not allowed.', 'apptivra-mobile-app'));
		}
		check_admin_referer('apptivra_start');
		$state = wp_generate_password(40, false, false);
		$back  = add_query_arg(array('action' => 'apptivra_finish', '_wpnonce' => wp_create_nonce('apptivra_finish')), admin_url('admin-post.php'));
		set_transient('apptivra_state_' . get_current_user_id(), hash('sha256', $state), 30 * MINUTE_IN_SECONDS);
		$url = add_query_arg(
			array(
				'site'  => rawurlencode(home_url('/')),
				'back'  => rawurlencode($back),
				'state' => $state,
				'name'  => rawurlencode(wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)),
				'kind'  => self::is_store() ? 'woocommerce' : 'website',
			),
			rtrim(APPTIVRA_URL, '/') . '/connect-wordpress'
		);
		add_filter('allowed_redirect_hosts', array(__CLASS__, 'allow_platform_host'));
		wp_safe_redirect($url);
		exit;
	}

	public static function allow_platform_host($hosts) {
		$hosts[] = wp_parse_url(APPTIVRA_URL, PHP_URL_HOST);
		return $hosts;
	}

	/** Back from apptivra.com with a one-use code: swap it for the connect key. The nonce and the state were both made in admin_start. */
	public static function admin_finish() {
		if (!current_user_can(self::cap())) {
			wp_die(esc_html__('Not allowed.', 'apptivra-mobile-app'));
		}
		if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'apptivra_finish')) {
			self::back(__('That link has expired. Press Start setup again.', 'apptivra-mobile-app'), false, Apptivra_Setup::PAGE);
		}
		$code  = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
		$state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
		$want = get_transient('apptivra_state_' . get_current_user_id());
		delete_transient('apptivra_state_' . get_current_user_id());
		if (!$want || '' === $state || !hash_equals((string) $want, hash('sha256', $state))) {
			self::back(__('That link has expired. Press Start setup again.', 'apptivra-mobile-app'), false, Apptivra_Setup::PAGE);
		}
		$res = wp_remote_post(rtrim(APPTIVRA_URL, '/') . '/api/woo/claim', array(
			'timeout' => 15,
			'headers' => array('Content-Type' => 'application/json'),
			'body'    => wp_json_encode(array('code' => $code, 'state' => $state, 'site' => home_url('/'))),
		));
		$data = is_wp_error($res) ? array('error' => $res->get_error_message()) : json_decode(wp_remote_retrieve_body($res), true);
		if (!is_array($data) || empty($data['key'])) {
			$why = is_array($data) && isset($data['error']) ? (string) $data['error'] : __('AppTivra did not answer.', 'apptivra-mobile-app');
			self::back(__('Could not connect: ', 'apptivra-mobile-app') . $why, false, Apptivra_Setup::PAGE);
		}
		$err = self::use_key((string) $data['key']);
		if ($err) {
			self::back(__('Could not connect: ', 'apptivra-mobile-app') . $err, false, Apptivra_Setup::PAGE);
		}
		$o                 = self::options();
		$o['setup']        = 'open';
		$o['setup_next']   = 2;
		$o['setup_design'] = '';
		update_option(self::OPT, $o, false);
		self::back(__('Connected!', 'apptivra-mobile-app'), true, Apptivra_Setup::PAGE);
	}

	/** Saves a connect key and tells apptivra.com this store's address. Returns an error message, or '' when it worked. */
	private static function use_key($key) {
		$o   = self::options();
		$old = $o['key'];
		$o['key'] = $key;
		update_option(self::OPT, $o, false);
		if (!self::connect_key()) {
			$o['key'] = $old;
			update_option(self::OPT, $o, false);
			return __('That is not a connect key. Copy it again from your app\'s page on apptivra.com.', 'apptivra-mobile-app');
		}
		list($code, $res) = self::platform_post('/api/woo/connect', self::connect_info());
		if (200 !== $code) {
			$o['key'] = $old;
			update_option(self::OPT, $o, false);
			return isset($res['error']) ? (string) $res['error'] : __('AppTivra did not answer.', 'apptivra-mobile-app');
		}
		$o['connected_at'] = gmdate('c');
		$o['app_name']     = isset($res['app']) ? sanitize_text_field((string) $res['app']) : '';
		$o['app_type']     = self::type_from($res);
		$o['site_links']   = self::site_links_from($res);
		update_option(self::OPT, $o, false);
		return '';
	}

	/**
	 * What apptivra.com is told when connecting: the site's address and versions, and (for website apps, used once to
	 * fill in the app) the main menu's top links and the site icon's address.
	 */
	private static function connect_info() {
		$icon_id = (int) get_option('site_icon');
		$icon    = $icon_id ? wp_get_attachment_image_url($icon_id, 'full') : '';
		return array(
			'siteUrl'     => home_url('/'),
			'plugin'      => APPTIVRA_WC_VERSION,
			'woocommerce' => defined('WC_VERSION') ? WC_VERSION : null,
			'menu'        => self::site_menu(),
			'siteIcon'    => $icon ? (string) $icon : null,
		);
	}

	/** Top links of the site's main menu (or, without one, its top pages): [{label, url}], at most 10. */
	private static function site_menu() {
		$items = array();
		$menu  = null;
		foreach (get_nav_menu_locations() as $menu_id) {
			if ($menu_id) {
				$menu = $menu_id;
				break;
			}
		}
		if ($menu) {
			foreach ((array) wp_get_nav_menu_items($menu) as $item) {
				if (is_object($item) && empty($item->menu_item_parent) && !empty($item->url)) {
					$items[] = array('label' => wp_strip_all_tags((string) $item->title), 'url' => (string) $item->url);
				}
			}
		}
		if (!$items) {
			$front = (int) get_option('page_on_front');
			foreach (get_pages(array('parent' => 0, 'sort_column' => 'menu_order,post_title', 'number' => 6)) as $page) {
				if ((int) $page->ID !== $front) {
					$items[] = array('label' => wp_strip_all_tags(get_the_title($page)), 'url' => (string) get_permalink($page));
				}
			}
		}
		return array_slice($items, 0, 10);
	}

	/* ------------------------------------------------------------------ new post notifications */

	/** A post was published for the first time: notify the app's users a few seconds later (in the background). */
	public static function post_published($new_status, $old_status, $post) {
		if ('publish' !== $new_status || 'publish' === $old_status || !($post instanceof WP_Post) || 'post' !== $post->post_type) {
			return;
		}
		$o = self::options();
		if ('1' !== $o['post_alerts'] || !self::connect_key() || '' !== $post->post_password) {
			return;
		}
		// Imports and old posts made public again are not news.
		if (strtotime($post->post_date_gmt . ' UTC') < time() - 2 * DAY_IN_SECONDS || get_post_meta($post->ID, '_apptivra_pushed', true)) {
			return;
		}
		update_post_meta($post->ID, '_apptivra_pushed', 'queued');
		wp_schedule_single_event(time() + 5, 'apptivra_post_push', array($post->ID));
	}

	public static function post_push($post_id) {
		$post = get_post($post_id);
		if (!$post || 'publish' !== $post->post_status || 'queued' !== get_post_meta($post->ID, '_apptivra_pushed', true)) {
			return;
		}
		$title   = wp_strip_all_tags(get_the_title($post));
		$excerpt = has_excerpt($post) ? $post->post_excerpt : wp_trim_words(strip_shortcodes($post->post_content), 30, '…');
		$body    = trim(html_entity_decode(wp_strip_all_tags($excerpt), ENT_QUOTES, 'UTF-8'));
		$image   = get_the_post_thumbnail_url($post, 'large');
		list($code, $res) = self::platform_post('/api/woo/push', array(
			'title' => mb_substr(html_entity_decode($title, ENT_QUOTES, 'UTF-8'), 0, 65),
			'body'  => mb_substr('' !== $body ? $body : __('New post: tap to read it.', 'apptivra-mobile-app'), 0, 240),
			'url'   => get_permalink($post),
			'image' => $image ? (string) $image : null,
		));
		if (200 === $code) {
			$phones = isset($res['phones']) ? (int) $res['phones'] : 0;
			/* translators: 1: post title, 2: number of phones */
			$note = sprintf(_n('"%1$s": sent to %2$d phone.', '"%1$s": sent to %2$d phones.', $phones, 'apptivra-mobile-app'), $title, $phones);
			update_post_meta($post->ID, '_apptivra_pushed', 'sent');
		} else {
			/* translators: 1: post title, 2: the reason */
			$note = sprintf(__('"%1$s": not sent: %2$s', 'apptivra-mobile-app'), $title, isset($res['error']) ? (string) $res['error'] : 'HTTP ' . $code);
			update_post_meta($post->ID, '_apptivra_pushed', 'failed');
		}
		$o              = self::options();
		$o['last_post'] = wp_date('j M, H:i') . ' · ' . $note;
		update_option(self::OPT, $o, false);
	}

	/** Back to AppTivra → Home (or Setup) with a message for this user (kept on the server, so a link can't make one up). */
	private static function back($msg, $ok = true, $page = 'apptivra-mobile-app') {
		set_transient('apptivra_msg_' . get_current_user_id(), array('text' => (string) $msg, 'ok' => (bool) $ok), 5 * MINUTE_IN_SECONDS);
		wp_safe_redirect(admin_url('admin.php?page=' . $page));
		exit;
	}

	/** Shows (once) the message back() left for this user. */
	public static function show_message() {
		$note = get_transient('apptivra_msg_' . get_current_user_id());
		if (!is_array($note) || empty($note['text'])) {
			return;
		}
		delete_transient('apptivra_msg_' . get_current_user_id());
		echo '<div class="notice ' . (empty($note['ok']) ? 'notice-error' : 'notice-success') . ' is-dismissible"><p>' . esc_html((string) $note['text']) . '</p></div>';
	}

	public static function admin_save() {
		if (!current_user_can(self::cap())) {
			wp_die(esc_html__('Not allowed.', 'apptivra-mobile-app'));
		}
		check_admin_referer('apptivra_save');
		$o   = self::options();
		$key = isset($_POST['key']) ? trim(sanitize_text_field(wp_unslash($_POST['key']))) : '';
		if (isset($_POST['section']) && 'settings' === $_POST['section']) {
			$o['post_alerts'] = empty($_POST['post_alerts']) ? '0' : '1';
			if (self::is_store()) {
				$o['order_alerts'] = empty($_POST['order_alerts']) ? '0' : '1';
				$accounts          = isset($_POST['app_accounts']) ? sanitize_key(wp_unslash($_POST['app_accounts'])) : 'offer';
				$o['app_accounts'] = in_array($accounts, array('offer', 'require', 'store'), true) ? $accounts : 'offer';
			}
		}
		if (isset($_POST['refresh'])) {
			$err = self::refresh();
			self::back($err ? $err : __('Up to date with apptivra.com.', 'apptivra-mobile-app'), '' === $err);
		}
		if (isset($_POST['disconnect'])) {
			$o['key'] = '';
			$o['connected_at'] = '';
			$o['app_name'] = '';
			$o['app_type'] = '';
			$o['site_links'] = array();
			$o['setup'] = '';
			$o['setup_design'] = '';
			update_option(self::OPT, $o, false);
			self::back(__('Disconnected from AppTivra.', 'apptivra-mobile-app'));
		}
		update_option(self::OPT, $o, false);
		if ($key !== '' && $key !== $o['key']) {
			$err = self::use_key($key);
			if ($err) {
				self::back(__('Could not connect: ', 'apptivra-mobile-app') . $err, false);
			}
			self::back(__('Connected.', 'apptivra-mobile-app'));
		}
		update_option(self::OPT, $o, false);
		self::back(__('Saved.', 'apptivra-mobile-app'));
	}

	/** A small drawing of the app, with this site's name (Home and Setup, before connecting). */
	public static function phone() {
		$web   = self::website_app();
		$store = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
		?>
		<div class="ap-phone" aria-hidden="true">
			<div class="ap-screen">
				<div class="ap-bar"><?php echo esc_html($store); ?></div>
				<div class="ap-banner"><span><?php echo $web ? esc_html__('Latest posts', 'apptivra-mobile-app') : esc_html__('New arrivals', 'apptivra-mobile-app'); ?></span></div>
				<?php if ($web) : ?>
					<div class="ap-posts"><i></i><i></i><i></i><i></i></div>
				<?php else : ?>
					<div class="ap-dots"><i></i><i></i><i></i><i></i></div>
					<div class="ap-grid"><i></i><i></i><i></i><i></i></div>
				<?php endif; ?>
				<div class="ap-tabs"><i></i><i></i><i></i><i></i></div>
			</div>
		</div>
		<?php
	}

	public static function admin_page() {
		if (!current_user_can(self::cap())) {
			return;
		}
		$o   = self::options();
		$key = self::connect_key();
		if ($key && ('' === $o['app_name'] || '' === $o['app_type'] || false === get_transient('apptivra_info_checked'))) {
			// Ask apptivra.com for the app's name and type: once for sites connected before 0.8.0, then every 12 hours,
			// since the owner can rename the app or change its type there (this also reports the plugin version).
			set_transient('apptivra_info_checked', 1, 12 * HOUR_IN_SECONDS);
			self::refresh();
			$o = self::options();
		}
		$icon  = plugins_url('assets/icon.svg', __FILE__);
		$host  = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
		$post  = admin_url('admin-post.php');
		$web   = self::website_app();
		?>
		<div class="wrap apptivra-home">
			<h1 class="screen-reader-text">AppTivra</h1>
			<div class="ap-top">
				<img src="<?php echo esc_url($icon); ?>" alt="" width="36" height="36" />
				<div>
					<b>AppTivra</b>
					<span><?php esc_html_e('Mobile app for WordPress & WooCommerce', 'apptivra-mobile-app'); ?></span>
				</div>
				<?php if ($key) : ?>
					<span class="ap-pill ap-on"><i></i><?php esc_html_e('Connected', 'apptivra-mobile-app'); ?></span>
				<?php else : ?>
					<span class="ap-pill"><i></i><?php esc_html_e('Not connected', 'apptivra-mobile-app'); ?></span>
				<?php endif; ?>
			</div>

			<?php self::show_message(); ?>

			<?php if (!$key) : ?>
				<div class="ap-hero">
					<div class="ap-hero-text">
						<?php if ($web) : ?>
							<h2><?php esc_html_e('Your website, as a mobile app', 'apptivra-mobile-app'); ?></h2>
							<p><?php esc_html_e('An Android and iPhone app for your website, with your pages, your menu and your colours. New posts and pages are in the app straight away.', 'apptivra-mobile-app'); ?></p>
							<ul class="ap-ticks">
								<li><?php esc_html_e('Your whole website in the app, always up to date, with your menu as tabs', 'apptivra-mobile-app'); ?></li>
								<li><?php esc_html_e('Push notifications, also automatically when you publish a new post', 'apptivra-mobile-app'); ?></li>
								<li><?php esc_html_e('Your icon, colours and start-up screen, on Google Play and the App Store', 'apptivra-mobile-app'); ?></li>
								<li><?php esc_html_e('News or blog site? Choose a native news app instead: your posts with six home layouts, topics, search and saved posts', 'apptivra-mobile-app'); ?></li>
							</ul>
						<?php else : ?>
							<h2><?php esc_html_e('Your store, as a mobile app', 'apptivra-mobile-app'); ?></h2>
							<p><?php esc_html_e('An Android and iPhone app for your WooCommerce store, with your products, your checkout and your colours. Changes in your store are in the app straight away.', 'apptivra-mobile-app'); ?></p>
							<ul class="ap-ticks">
								<li><?php esc_html_e('Your products, categories and cart, always up to date', 'apptivra-mobile-app'); ?></li>
								<li><?php esc_html_e('Checkout on your own checkout page: every payment method keeps working', 'apptivra-mobile-app'); ?></li>
								<li><?php esc_html_e('Order updates and offers as push notifications', 'apptivra-mobile-app'); ?></li>
							</ul>
						<?php endif; ?>
						<?php Apptivra_Setup::start_button(__('Start setup', 'apptivra-mobile-app')); ?>
						<p class="ap-small"><?php esc_html_e('Free trial. You log in or make your AppTivra account, then come back here for the guided steps.', 'apptivra-mobile-app'); ?></p>
					</div>
					<?php self::phone(); ?>
				</div>
				<?php Apptivra_Setup::overview(); ?>
			<?php else : ?>
				<?php $pages = self::platform_pages($key[0]); ?>
				<?php if ('open' === $o['setup']) : ?>
					<?php Apptivra_Setup::home_card(); ?>
				<?php else : ?>
				<div class="ap-welcome">
					<div>
						<h2><?php echo esc_html($o['app_name'] ? $o['app_name'] : __('Your app', 'apptivra-mobile-app')); ?></h2>
						<p>
							<?php
							/* translators: %s: this website's address */
							echo esc_html(sprintf(self::blog_app() ? __('Connected to %s. Your posts, topics and search work in the app.', 'apptivra-mobile-app') : ($web ? __('Connected to %s. Your website opens in the app, with your menu as tabs.', 'apptivra-mobile-app') : __('Connected to %s. Your products, cart, accounts and checkout work in the app.', 'apptivra-mobile-app')), $host));
							?>
						</p>
					</div>
					<a class="ap-btn" href="<?php echo esc_url($pages['design'][3]); ?>" target="_blank" rel="noopener"><?php esc_html_e('Design the app', 'apptivra-mobile-app'); ?> &rarr;</a>
				</div>
				<?php endif; ?>
				<div class="ap-cards">
					<?php foreach ($pages as $page) : ?>
						<a href="<?php echo esc_url($page[3]); ?>" target="_blank" rel="noopener">
							<span class="dashicons <?php echo esc_attr($page[1]); ?>"></span>
							<b><?php echo esc_html($page[0]); ?></b>
							<small><?php echo esc_html($page[2]); ?></small>
						</a>
					<?php endforeach; ?>
				</div>
				<p class="ap-foot"><?php esc_html_e('These links open apptivra.com in a new tab, where you log in with your AppTivra account.', 'apptivra-mobile-app'); ?></p>
			<?php endif; ?>

			<div class="ap-cols">
				<form class="ap-box" method="post" action="<?php echo esc_url($post); ?>">
					<?php wp_nonce_field('apptivra_save'); ?>
					<input type="hidden" name="action" value="apptivra_save" />
					<input type="hidden" name="section" value="settings" />
					<h3><?php echo $web ? esc_html__('Site settings for the app', 'apptivra-mobile-app') : esc_html__('Store settings for the app', 'apptivra-mobile-app'); ?></h3>
					<label class="ap-check">
						<input type="checkbox" name="post_alerts" value="1" <?php checked('1', $o['post_alerts']); ?> />
						<span><b><?php esc_html_e('New post notifications', 'apptivra-mobile-app'); ?></b><small>
							<?php esc_html_e('When you publish a new post, everyone with the app gets its title, the first lines and its picture. Tapping it opens the post in the app.', 'apptivra-mobile-app'); ?>
							<?php if ('' !== $o['last_post']) : ?>
								<br /><?php /* translators: %s: date and result of the last new-post notification */ echo esc_html(sprintf(__('Last one: %s', 'apptivra-mobile-app'), $o['last_post'])); ?>
							<?php endif; ?>
						</small></span>
					</label>
					<?php if (self::is_store()) : ?>
					<label class="ap-check">
						<input type="checkbox" name="order_alerts" value="1" <?php checked('1', $o['order_alerts']); ?> />
						<span><b><?php esc_html_e('Order notifications', 'apptivra-mobile-app'); ?></b><small><?php esc_html_e('Tell shoppers who ordered in the app (signed in or as guests) when their order is confirmed, completed, on hold, cancelled or refunded.', 'apptivra-mobile-app'); ?></small></span>
					</label>
					<label class="ap-field" for="apptivra-accounts">
						<b><?php esc_html_e('Accounts at app checkout', 'apptivra-mobile-app'); ?></b>
						<select id="apptivra-accounts" name="app_accounts">
							<option value="offer" <?php selected('offer', $o['app_accounts']); ?>><?php esc_html_e('Offer "Create an account" (ticked, guests can still order)', 'apptivra-mobile-app'); ?></option>
							<option value="require" <?php selected('require', $o['app_accounts']); ?>><?php esc_html_e('Require an account with a password', 'apptivra-mobile-app'); ?></option>
							<option value="store" <?php selected('store', $o['app_accounts']); ?>><?php esc_html_e('Use my WooCommerce settings', 'apptivra-mobile-app'); ?></option>
						</select>
						<small><?php esc_html_e('Only for checkouts from the app. A shopper who makes an account there is signed in to the app right after the order. Your website checkout does not change.', 'apptivra-mobile-app'); ?></small>
					</label>
					<?php endif; ?>
					<button type="submit" class="button button-primary"><?php esc_html_e('Save settings', 'apptivra-mobile-app'); ?></button>
				</form>

				<form class="ap-box" method="post" action="<?php echo esc_url($post); ?>">
					<?php wp_nonce_field('apptivra_save'); ?>
					<input type="hidden" name="action" value="apptivra_save" />
					<input type="hidden" name="section" value="connection" />
					<h3><?php esc_html_e('Connection', 'apptivra-mobile-app'); ?></h3>
					<?php if ($web) : ?>
						<p class="description"><?php echo $key ? esc_html__('This site is connected to its AppTivra app. To use another app, disconnect and press "Start setup" again.', 'apptivra-mobile-app') : esc_html__('Press "Start setup" above: you make your AppTivra account (or log in) and choose or make the app for this site.', 'apptivra-mobile-app'); ?></p>
					<?php else : ?>
					<label class="ap-field" for="apptivra-key">
						<b><?php echo $key ? esc_html__('Use another connect key', 'apptivra-mobile-app') : esc_html__('Already have an app? Paste its connect key', 'apptivra-mobile-app'); ?></b>
						<input id="apptivra-key" name="key" type="password" autocomplete="off" placeholder="apk.…" />
						<small><?php /* translators: %s: link to the apptivra.com dashboard */ echo wp_kses_post(sprintf(__('On <a href="%s" target="_blank" rel="noopener">apptivra.com</a>: your app → Settings → "Connect your WooCommerce store" → Make key.', 'apptivra-mobile-app'), esc_url(APPTIVRA_URL . '/dashboard'))); ?></small>
					</label>
					<button type="submit" class="button"><?php esc_html_e('Connect', 'apptivra-mobile-app'); ?></button>
					<?php endif; ?>
					<?php if ($key) : ?>
						<button type="submit" name="refresh" value="1" class="button"><?php esc_html_e('Get latest settings', 'apptivra-mobile-app'); ?></button>
						<button type="submit" name="disconnect" value="1" class="button ap-link-danger"><?php esc_html_e('Disconnect', 'apptivra-mobile-app'); ?></button>
					<?php endif; ?>
				</form>
			</div>

			<p class="ap-foot">
				<?php /* translators: %s: plugin version */ echo esc_html(sprintf(__('Plugin version %s', 'apptivra-mobile-app'), APPTIVRA_WC_VERSION)); ?>
				· <a href="<?php echo esc_url(APPTIVRA_URL . '/wordpress-plugin'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Help', 'apptivra-mobile-app'); ?></a>
				· <a href="<?php echo esc_url(APPTIVRA_URL . '/contact'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Contact us', 'apptivra-mobile-app'); ?></a>
				· <a href="<?php echo esc_url(APPTIVRA_URL . '/privacy'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Privacy', 'apptivra-mobile-app'); ?></a>
			</p>
		</div>
		<?php
	}
}

require_once __DIR__ . '/includes/class-apptivra-setup.php';

register_activation_hook(__FILE__, array('Apptivra_Setup', 'activated'));
Apptivra_Mobile_App::init();
Apptivra_Setup::init();
