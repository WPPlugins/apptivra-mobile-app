<?php
/**
 * The guided setup (AppTivra → Setup): opens once after activating the plugin, connects the site to apptivra.com and
 * then walks through name / icon / colour, design, a test app on the phone and publishing.
 *
 * What is done comes from apptivra.com (/api/woo/setup, signed like every other call), so the steps tick themselves
 * and the owner can stop and come back at any time. The page itself is drawn here; assets/setup.js shows and hides parts.
 *
 * @package AppTivra_Mobile_App
 */

if (!defined('ABSPATH')) {
	exit;
}

final class Apptivra_Setup {
	const PAGE  = 'apptivra-setup';
	const STEPS = 5;

	public static function init() {
		add_action('admin_menu', array(__CLASS__, 'menu'), 11);
		add_action('admin_init', array(__CLASS__, 'open_after_activation'), 1);
		add_action('admin_notices', array(__CLASS__, 'notice'));
		add_action('admin_post_apptivra_later', array(__CLASS__, 'later'));
		add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
		add_action('wp_ajax_apptivra_setup', array(__CLASS__, 'ajax'));
	}

	public static function url() {
		return admin_url('admin.php?page=' . self::PAGE);
	}

	/** Activation hook: the next admin page opens the setup, once. Not for WP-CLI, whole networks or connected sites. */
	public static function activated($network_wide) {
		delete_option('apptivra_setup_seen');
		if ($network_wide || (defined('WP_CLI') && WP_CLI) || Apptivra_Mobile_App::connect_key()) {
			return;
		}
		// An option, not a transient: on sites with an object cache a transient can disappear before the next page.
		update_option('apptivra_open_setup', array('user' => get_current_user_id(), 'time' => time()), false);
	}

	public static function open_after_activation() {
		$open = get_option('apptivra_open_setup');
		if (!is_array($open) || empty($open['user']) || get_current_user_id() !== (int) $open['user']) {
			return;
		}
		// Only a page the owner is really looking at: background requests must not use up the one time it opens.
		$method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
		$dest   = isset($_SERVER['HTTP_SEC_FETCH_DEST']) ? sanitize_key(wp_unslash($_SERVER['HTTP_SEC_FETCH_DEST'])) : 'document';
		$page   = isset($GLOBALS['pagenow']) ? (string) $GLOBALS['pagenow'] : '';
		if (wp_doing_ajax() || 'get' !== $method || 'document' !== $dest || !empty($_SERVER['HTTP_SEC_PURPOSE']) || in_array($page, array('admin-post.php', 'async-upload.php', 'update.php'), true)) {
			return;
		}
		delete_option('apptivra_open_setup');
		// Several plugins activated at once, or long ago: stay on this page. (Only read to decide whether to redirect.)
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if (isset($_GET['activate-multi']) || time() - (int) $open['time'] > 10 * MINUTE_IN_SECONDS || is_network_admin() || !current_user_can(Apptivra_Mobile_App::cap()) || Apptivra_Mobile_App::connect_key()) {
			return;
		}
		wp_safe_redirect(self::url());
		exit;
	}

	/**
	 * Plugins page and Dashboard, until the setup was opened once: covers what the redirect can't, such as uploading
	 * the plugin over an older version (WordPress runs no activation then) or activating several plugins together.
	 */
	public static function notice() {
		$screen = get_current_screen();
		if (!$screen || !in_array($screen->id, array('plugins', 'dashboard'), true) || !current_user_can(Apptivra_Mobile_App::cap()) || Apptivra_Mobile_App::connect_key() || get_option('apptivra_setup_seen')) {
			return;
		}
		$later = wp_nonce_url(admin_url('admin-post.php?action=apptivra_later'), 'apptivra_later');
		?>
		<div class="notice notice-info">
			<p><b><?php esc_html_e('AppTivra is installed.', 'apptivra-mobile-app'); ?></b> <?php esc_html_e('Connect your site and make your mobile app in five steps.', 'apptivra-mobile-app'); ?></p>
			<p><a class="button button-primary" href="<?php echo esc_url(self::url()); ?>"><?php esc_html_e('Start setup', 'apptivra-mobile-app'); ?></a> &nbsp; <a href="<?php echo esc_url($later); ?>"><?php esc_html_e('Not now', 'apptivra-mobile-app'); ?></a></p>
		</div>
		<?php
	}

	/** "Not now" on that notice. */
	public static function later() {
		check_admin_referer('apptivra_later');
		if (current_user_can(Apptivra_Mobile_App::cap())) {
			update_option('apptivra_setup_seen', '1', false);
		}
		wp_safe_redirect(admin_url('plugins.php'));
		exit;
	}

	public static function menu() {
		add_submenu_page('apptivra-mobile-app', 'AppTivra', __('Home', 'apptivra-mobile-app'), Apptivra_Mobile_App::cap(), 'apptivra-mobile-app', array('Apptivra_Mobile_App', 'admin_page'));
		add_submenu_page('apptivra-mobile-app', __('Set up your app', 'apptivra-mobile-app'), __('Setup', 'apptivra-mobile-app'), Apptivra_Mobile_App::cap(), self::PAGE, array(__CLASS__, 'page'));
	}

	public static function assets($hook) {
		if (false === strpos((string) $hook, 'apptivra')) {
			return;
		}
		wp_enqueue_style('apptivra-setup', plugins_url('assets/setup.css', APPTIVRA_WC_FILE), array(), APPTIVRA_WC_VERSION);
		if (false === strpos((string) $hook, self::PAGE) || !Apptivra_Mobile_App::connect_key()) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script('apptivra-setup', plugins_url('assets/setup.js', APPTIVRA_WC_FILE), array(), APPTIVRA_WC_VERSION, true);
		$icon_id = (int) get_option('site_icon');
		wp_localize_script('apptivra-setup', 'apptivraSetup', array(
			'ajax'     => admin_url('admin-ajax.php'),
			'nonce'    => wp_create_nonce('apptivra_setup'),
			'siteIcon' => $icon_id ? (string) wp_get_attachment_image_url($icon_id, 'full') : '',
			'color'    => self::site_color(),
			'text'     => array(
				'pick'       => __('Choose your app icon', 'apptivra-mobile-app'),
				'use'        => __('Use this picture', 'apptivra-mobile-app'),
				'noPicture'  => __('This picture can\'t be used. Choose a PNG or JPG from your Media Library.', 'apptivra-mobile-app'),
				/* translators: %s: width and height in pixels */
				'small'      => __('This picture is %s pixels. It works for the test app; add one of at least 1024 × 1024 before you publish.', 'apptivra-mobile-app'),
				'iconSaved'  => __('Your icon is saved.', 'apptivra-mobile-app'),
				'failed'     => __('That did not work. Check your internet connection and try again.', 'apptivra-mobile-app'),
				'sent'       => __('Sent. Check your inbox and spam folder.', 'apptivra-mobile-app'),
				/* translators: %d: minutes */
				'minutes'    => __('Started %d min ago', 'apptivra-mobile-app'),
				/* translators: 1: step number, 2: number of steps */
				'progress'   => __('Step %1$d of %2$d', 'apptivra-mobile-app'),
				'allDone'    => __('All steps done', 'apptivra-mobile-app'),
				/* translators: %s: date */
				'trial'      => __('Your free trial runs until %s.', 'apptivra-mobile-app'),
				/* translators: 1: plan name, 2: date */
				'paid'       => __('Your plan: %1$s, until %2$s.', 'apptivra-mobile-app'),
				'planOwn'    => __('Your app', 'apptivra-mobile-app'),
				'expired'    => __('Your trial or plan has ended. Choose a plan to keep the app running.', 'apptivra-mobile-app'),
				/* translators: %d: number of builds */
				'credits'    => __('Uses 1 build. You have %d.', 'apptivra-mobile-app'),
			),
		));
	}

	/** The theme's main colour (block themes), as a first suggestion. */
	private static function site_color() {
		$palette = wp_get_global_settings(array('color', 'palette', 'theme'));
		foreach (array('primary', 'accent', 'accent-1') as $slug) {
			foreach (is_array($palette) ? $palette : array() as $c) {
				if (isset($c['slug'], $c['color']) && $slug === $c['slug'] && preg_match('/^#[0-9a-f]{6}$/i', (string) $c['color'])) {
					return strtolower((string) $c['color']);
				}
			}
		}
		return '#ea580c';
	}

	/** Which of the five steps are done. Also remembered, so Home can show the progress without asking apptivra.com. */
	private static function progress($status) {
		$o     = Apptivra_Mobile_App::options();
		$look  = !empty($status['look']['done']);
		$steps = array(
			true,
			$look,
			$look && (!empty($status['design']['done']) || '1' === $o['setup_design']),
			isset($status['build']['state']) && !empty($status['build']['url']),
			!empty($status['storeFile']) || 'done' === $o['setup'],
		);
		$todo = array_search(false, $steps, true);
		$next = false === $todo ? self::STEPS + 1 : $todo + 1;
		$new  = $o;
		$new['setup_next'] = $next;
		if ($next > self::STEPS) {
			$new['setup'] = 'done';
		}
		if ($new !== $o) {
			update_option(Apptivra_Mobile_App::OPT, $new, false);
		}
		return array('steps' => $steps, 'next' => $next);
	}

	/** The setup page's requests: nonce + rights here, then a signed call to apptivra.com. */
	public static function ajax() {
		check_ajax_referer('apptivra_setup', 'nonce');
		if (!current_user_can(Apptivra_Mobile_App::cap())) {
			wp_send_json(array('error' => __('Not allowed.', 'apptivra-mobile-app')), 403);
		}
		$do   = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : 'status';
		$body = array('action' => 'status');
		$o    = Apptivra_Mobile_App::options();
		if ('design_ok' === $do || 'finish' === $do) {
			$o['design_ok' === $do ? 'setup_design' : 'setup'] = 'design_ok' === $do ? '1' : 'done';
			update_option(Apptivra_Mobile_App::OPT, $o, false);
		} elseif ('open' === $do) {
			$body['icon'] = true; // the page just opened: also send the saved icon to show it
		} elseif ('build' === $do || 'resend' === $do) {
			$body['action'] = $do;
		} elseif ('save' === $do) {
			$body = array(
				'action' => 'save',
				'name'   => isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '',
				'color'  => isset($_POST['color']) ? (string) sanitize_hex_color(wp_unslash($_POST['color'])) : '',
			);
			// The icon: a 1024 × 1024 picture the browser made, as base64 text (apptivra.com checks it is a real PNG or JPG).
			$icon = isset($_POST['icon']) ? sanitize_text_field(wp_unslash($_POST['icon'])) : '';
			if ('' !== $icon) {
				if (strlen($icon) > 4200000 || !preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $icon)) {
					wp_send_json(array('error' => __('This picture can\'t be used. Choose a PNG or JPG from your Media Library.', 'apptivra-mobile-app')), 400);
				}
				$body['icon'] = array('data' => $icon, 'from' => isset($_POST['icon_from']) ? absint($_POST['icon_from']) : 0);
			}
		}
		list($code, $res) = Apptivra_Mobile_App::platform_post('/api/woo/setup', $body, 45);
		if (200 !== $code || empty($res['ok'])) {
			$why = isset($res['error']) ? sanitize_text_field((string) $res['error']) : __('AppTivra did not answer. Please try again in a minute.', 'apptivra-mobile-app');
			wp_send_json(array('error' => $why), 502);
		}
		if (!empty($res['app']['name'])) {
			$o             = Apptivra_Mobile_App::options();
			$o['app_name'] = sanitize_text_field((string) $res['app']['name']);
			update_option(Apptivra_Mobile_App::OPT, $o, false);
		}
		wp_send_json(array('status' => $res, 'progress' => self::progress($res)));
	}

	/** Home, while the setup isn't finished: how far it is, and the way back in. */
	public static function home_card() {
		$o    = Apptivra_Mobile_App::options();
		$next = min(self::STEPS, max(2, (int) $o['setup_next']));
		?>
		<div class="ap-welcome aps-resume">
			<div>
				<h2><?php echo esc_html($o['app_name'] ? $o['app_name'] : __('Your app', 'apptivra-mobile-app')); ?></h2>
				<p><?php /* translators: 1: step number, 2: number of steps */ echo esc_html(sprintf(__('Step %1$d of %2$d', 'apptivra-mobile-app'), $next, self::STEPS) . ': ' . self::titles()[$next - 1]); ?></p>
				<div class="aps-bar"><i style="width:<?php echo esc_attr((string) (($next - 1) * 100 / self::STEPS)); ?>%"></i></div>
			</div>
			<a class="ap-btn" href="<?php echo esc_url(self::url()); ?>"><?php esc_html_e('Continue setup', 'apptivra-mobile-app'); ?> &rarr;</a>
		</div>
		<?php
	}

	private static function titles() {
		return array(
			__('Connect to AppTivra', 'apptivra-mobile-app'),
			__('Name, icon and colour', 'apptivra-mobile-app'),
			__('Design', 'apptivra-mobile-app'),
			__('Try it on your phone', 'apptivra-mobile-app'),
			__('Publish', 'apptivra-mobile-app'),
		);
	}

	/** One line per step: what happens there. */
	private static function about() {
		return array(
			__('Log in or make your free account, then choose your app.', 'apptivra-mobile-app'),
			__('How your app looks on the phone\'s home screen.', 'apptivra-mobile-app'),
			__('Start with a ready-made design and change what you like.', 'apptivra-mobile-app'),
			__('We make an Android test app in about 20 minutes.', 'apptivra-mobile-app'),
			__('Google Play and the App Store, in your own name.', 'apptivra-mobile-app'),
		);
	}

	/** The five steps side by side, before the site is connected (Setup and Home). */
	public static function overview() {
		$icons = array('admin-links', 'art', 'layout', 'smartphone', 'cloud-upload');
		?>
		<h3 class="aps-how"><?php esc_html_e('How the setup works', 'apptivra-mobile-app'); ?></h3>
		<ol class="aps-over">
			<?php foreach (self::titles() as $i => $title) : ?>
				<li>
					<span class="dashicons dashicons-<?php echo esc_attr($icons[$i]); ?>" aria-hidden="true"></span>
					<b><?php echo esc_html(($i + 1) . '. ' . $title); ?></b>
					<small><?php echo esc_html(self::about()[$i]); ?></small>
				</li>
			<?php endforeach; ?>
		</ol>
		<?php
	}

	public static function start_button($label) {
		?>
		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
			<?php wp_nonce_field('apptivra_start'); ?>
			<input type="hidden" name="action" value="apptivra_start" />
			<button type="submit" class="ap-btn"><?php echo esc_html($label); ?> &rarr;</button>
		</form>
		<?php
	}

	public static function page() {
		if (!current_user_can(Apptivra_Mobile_App::cap())) {
			return;
		}
		$key = Apptivra_Mobile_App::connect_key();
		if (!get_option('apptivra_setup_seen')) {
			update_option('apptivra_setup_seen', '1', false);
		}
		?>
		<div class="wrap apptivra-home aps">
			<h1 class="screen-reader-text"><?php esc_html_e('Set up your app', 'apptivra-mobile-app'); ?></h1>
			<div class="ap-top">
				<img src="<?php echo esc_url(plugins_url('assets/icon.svg', APPTIVRA_WC_FILE)); ?>" alt="" width="36" height="36" />
				<div><b>AppTivra</b></div>
			</div>
			<?php
			Apptivra_Mobile_App::show_message();
			if ($key) {
				self::steps($key[0]);
			} else {
				self::welcome();
			}
			?>
		</div>
		<?php
	}

	private static function welcome() {
		$store = Apptivra_Mobile_App::is_store();
		$host  = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
		?>
		<div class="aps-hero">
			<div>
				<span class="aps-site"><?php echo esc_html($host); ?></span>
				<h2><?php echo $store ? esc_html__('Turn your store into a mobile app', 'apptivra-mobile-app') : esc_html__('Turn your website into a mobile app', 'apptivra-mobile-app'); ?></h2>
				<p><?php echo $store ? esc_html__('Your products, cart and checkout in an Android and iPhone app, with your own name and icon. You can message customers with push notifications.', 'apptivra-mobile-app') : esc_html__('Your posts and pages in an Android and iPhone app, with your own name and icon. You can message readers with push notifications.', 'apptivra-mobile-app'); ?></p>
				<?php self::start_button(__('Start setup', 'apptivra-mobile-app')); ?>
				<p class="aps-note"><?php esc_html_e('Opens apptivra.com to log in or make a free account, then brings you back here.', 'apptivra-mobile-app'); ?></p>
			</div>
			<?php Apptivra_Mobile_App::phone(); ?>
		</div>
		<?php self::overview(); ?>
		<ul class="aps-ticks">
			<li><?php esc_html_e('Free to try, no card needed', 'apptivra-mobile-app'); ?></li>
			<li><?php esc_html_e('Stop any time and continue later', 'apptivra-mobile-app'); ?></li>
			<li><?php esc_html_e('Your website keeps working as it does now', 'apptivra-mobile-app'); ?></li>
		</ul>
		<a class="aps-later" href="<?php echo esc_url(admin_url('admin.php?page=apptivra-mobile-app')); ?>"><?php esc_html_e('I\'ll do this later', 'apptivra-mobile-app'); ?></a>
		<?php
	}

	private static function step_open($n) {
		?>
		<details class="aps-step" data-step="<?php echo esc_attr((string) $n); ?>">
			<summary><span class="aps-num"><?php echo esc_html((string) $n); ?></span><span class="aps-title"><b><?php echo esc_html(self::titles()[$n - 1]); ?></b><small><?php echo esc_html(self::about()[$n - 1]); ?></small></span></summary>
			<div class="aps-body">
		<?php
	}

	/** Parts with data-show appear when assets/setup.js says so. */
	private static function steps($app_id) {
		$o     = Apptivra_Mobile_App::options();
		$pages = Apptivra_Mobile_App::platform_pages($app_id);
		$plans = rtrim(APPTIVRA_URL, '/') . '/dashboard/billing?app=' . rawurlencode($app_id);
		$host  = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
		?>
		<div class="aps-head">
			<h2><?php esc_html_e('Set up your app', 'apptivra-mobile-app'); ?></h2>
			<span data-text="progress"></span>
			<div class="aps-bar"><i></i></div>
		</div>
		<div class="notice notice-error inline aps-error" role="alert" hidden><p></p></div>
		<p class="aps-loading"><?php esc_html_e('Loading…', 'apptivra-mobile-app'); ?></p>
		<div class="aps-steps" hidden>
			<?php self::step_open(1); ?>
				<p><?php /* translators: 1: website address, 2: app name */ echo esc_html(sprintf(__('%1$s is connected to the app "%2$s".', 'apptivra-mobile-app'), $host, $o['app_name'])); ?></p>
			</div></details>

			<?php self::step_open(2); ?>
				<form class="aps-look">
					<div class="aps-fields">
						<label class="ap-field"><b><?php esc_html_e('App name', 'apptivra-mobile-app'); ?></b>
							<input name="name" type="text" maxlength="30" minlength="2" required />
						</label>
						<div class="ap-field"><b><?php esc_html_e('App icon', 'apptivra-mobile-app'); ?></b>
							<button type="button" class="button" data-do="icon"><?php esc_html_e('Choose a picture', 'apptivra-mobile-app'); ?></button>
							<small data-text="icon"><?php esc_html_e('Square, at least 1024 × 1024 pixels is best.', 'apptivra-mobile-app'); ?></small>
						</div>
						<label class="ap-field"><b><?php esc_html_e('Main colour', 'apptivra-mobile-app'); ?></b>
							<input name="color" type="color" />
						</label>
					</div>
					<div class="aps-phone" aria-hidden="true">
						<div class="aps-app"><img alt="" hidden /><i></i><span></span></div>
						<div class="aps-topbar"></div>
					</div>
					<button type="submit" class="ap-btn"><?php esc_html_e('Save and continue', 'apptivra-mobile-app'); ?></button>
				</form>
			</div></details>

			<?php self::step_open(3); ?>
				<p><?php esc_html_e('Your app already has a ready-made design in your colour. Change it now, or keep it: later changes reach phones without a new build.', 'apptivra-mobile-app'); ?></p>
				<div class="aps-row">
					<a class="ap-btn" href="<?php echo esc_url($pages['design'][3]); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open the designer', 'apptivra-mobile-app'); ?> &#8599;</a>
					<button type="button" class="button button-large" data-do="design_ok"><?php esc_html_e('Keep this design', 'apptivra-mobile-app'); ?></button>
				</div>
			</div></details>

			<?php self::step_open(4); ?>
				<div data-show="need-look"><p><?php esc_html_e('First save the name, icon and colour in step 2.', 'apptivra-mobile-app'); ?></p></div>
				<div data-show="confirm">
					<p><?php esc_html_e('Confirm your email to get your free test app. Open the message we sent to:', 'apptivra-mobile-app'); ?> <b data-text="email"></b></p>
					<div class="aps-row"><button type="button" class="button button-large" data-do="resend"><?php esc_html_e('Send the email again', 'apptivra-mobile-app'); ?></button><span data-text="resend"></span></div>
				</div>
				<div data-show="build-start">
					<p><?php esc_html_e('We make an Android test app for you. It takes about 20 minutes.', 'apptivra-mobile-app'); ?></p>
					<div class="aps-row"><button type="button" class="ap-btn" data-do="build"><?php esc_html_e('Make my test app', 'apptivra-mobile-app'); ?></button><span data-text="credits"></span></div>
				</div>
				<div data-show="build-failed"><p class="aps-bad"><?php esc_html_e('The last try did not work, and the build was given back to you. Please try again, or write to us if it happens twice.', 'apptivra-mobile-app'); ?></p></div>
				<div data-show="no-credits">
					<p><?php esc_html_e('You have no builds left. Plans include new builds every month or year.', 'apptivra-mobile-app'); ?></p>
					<a class="ap-btn" data-hide="managed" href="<?php echo esc_url($plans); ?>" target="_blank" rel="noopener"><?php esc_html_e('See the plans', 'apptivra-mobile-app'); ?> &#8599;</a>
				</div>
				<div data-show="build-running" role="status">
					<p><b><?php esc_html_e('Making your app…', 'apptivra-mobile-app'); ?></b> <span data-text="started"></span></p>
					<div class="aps-bar aps-moving"><i></i></div>
					<p class="aps-note"><?php esc_html_e('About 20 minutes. You can close this page and come back.', 'apptivra-mobile-app'); ?></p>
				</div>
				<div data-show="build-ready" class="aps-ready">
					<div class="aps-qr"></div>
					<div>
						<p><b><?php esc_html_e('Your test app is ready', 'apptivra-mobile-app'); ?></b></p>
						<ol>
							<li><?php esc_html_e('Scan the code with an Android phone.', 'apptivra-mobile-app'); ?></li>
							<li><?php esc_html_e('Download the file and open it.', 'apptivra-mobile-app'); ?></li>
							<li><?php esc_html_e('If the phone asks, allow installing from this source.', 'apptivra-mobile-app'); ?></li>
						</ol>
						<a data-href="download" target="_blank" rel="noopener"><?php esc_html_e('Download the file here', 'apptivra-mobile-app'); ?></a>
						· <a href="<?php echo esc_url($pages['builds'][3]); ?>" target="_blank" rel="noopener"><?php esc_html_e('Make a new version', 'apptivra-mobile-app'); ?></a>
					</div>
				</div>
			</div></details>

			<?php self::step_open(5); ?>
				<p data-text="plan"></p>
				<p class="aps-bad" data-show="small-icon"><?php esc_html_e('Your icon was enlarged from a small picture. Choose one of at least 1024 × 1024 pixels in step 2 before you publish.', 'apptivra-mobile-app'); ?></p>
				<ol class="aps-publish">
					<li data-show="need-plan" data-hide="managed"><b><?php esc_html_e('Choose a plan', 'apptivra-mobile-app'); ?></b> <a href="<?php echo esc_url($plans); ?>" target="_blank" rel="noopener"><?php esc_html_e('See the plans', 'apptivra-mobile-app'); ?> &#8599;</a></li>
					<li data-show="need-agency"><b><?php esc_html_e('Ask your agency for the store version', 'apptivra-mobile-app'); ?></b></li>
					<li><b><?php esc_html_e('Open your developer accounts', 'apptivra-mobile-app'); ?></b> <?php esc_html_e('in your own name: Google Play ($25 once), and Apple ($99 a year) if you want the iPhone app.', 'apptivra-mobile-app'); ?></li>
					<li><b><?php esc_html_e('Make the store version and send it', 'apptivra-mobile-app'); ?></b> <a href="<?php echo esc_url($pages['builds'][3]); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open Builds', 'apptivra-mobile-app'); ?> &#8599;</a></li>
				</ol>
				<div class="aps-row">
					<button type="button" class="button button-large" data-do="finish"><?php esc_html_e('Finish setup', 'apptivra-mobile-app'); ?></button>
					<a href="<?php echo esc_url(APPTIVRA_URL . '/contact'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Need help? Write to us', 'apptivra-mobile-app'); ?></a>
				</div>
			</div></details>
		</div>
		<a class="aps-later" href="<?php echo esc_url(admin_url('admin.php?page=apptivra-mobile-app')); ?>"><?php esc_html_e('Go to AppTivra Home', 'apptivra-mobile-app'); ?></a>
		<?php
	}
}
