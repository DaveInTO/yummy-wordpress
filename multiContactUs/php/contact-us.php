<?php
/*
Plugin Name: Yummy Contact With Push Notifications
Description: Handles dynamic contact and form submissions via email, web push and AWS SNS SMS, with optional file uploads.
Version: 1.3
Author: Dave Minogue
 */

defined('ABSPATH') || exit;

use Aws\Sns\SnsClient;

define('YUMMY_CONTACT_DB_VERSION', '3');

// Submission limits (public endpoint)
define('YUMMY_CONTACT_RATE_LIMIT', 10);          // attempts per IP per window
define('YUMMY_CONTACT_RATE_WINDOW', 10 * MINUTE_IN_SECONDS);
define('YUMMY_CONTACT_MAX_FILES', 5);
define('YUMMY_CONTACT_MAX_BYTES', 10 * 1024 * 1024); // total attachment size

require_once __DIR__ . '/includes/message-log.php';

/* ------------------------------------------------------------------
 * Dependencies (composer vendor/ may be absent on a broken deploy:
 * never let that take the site down)
 * ------------------------------------------------------------------ */
// vendor-prefixed/ holds web-push, Guzzle and psr7 under the Yummy\Vendor\ namespace (built in CI), so
// another plugin's older copy of the same library can never be picked up instead of ours. It is
// optional: when it is absent the plain vendor/ classes are used.
$yummy_prefixed = __DIR__ . '/vendor-prefixed/autoload.php';
if (file_exists($yummy_prefixed)) {
	require_once $yummy_prefixed;
}
$yummy_autoload = __DIR__ . '/vendor/autoload.php';
if (!class_exists('Aws\Sns\SnsClient') && file_exists($yummy_autoload)) {
	require_once $yummy_autoload;
}

/**
 * Resolve a vendored class name: the Yummy\Vendor\ copy when the prefixed build is installed,
 * otherwise the original name.
 */
function yummy_vc($class) {
	static $cache = [];
	if (!isset($cache[$class])) {
		$prefixed = 'Yummy\\Vendor\\' . $class;
		$cache[$class] = (class_exists($prefixed) || interface_exists($prefixed)) ? $prefixed : $class;
	}
	return $cache[$class];
}

function yummy_contact_sns_available() {
	return class_exists('Aws\Sns\SnsClient');
}

function yummy_contact_push_available() {
	return class_exists(yummy_vc('Minishlink\\WebPush\\WebPush'));
}

/* ------------------------------------------------------------------
 * Database
 * ------------------------------------------------------------------ */
register_activation_hook(__FILE__, 'yummy_contact_install');
add_action('plugins_loaded', 'yummy_contact_maybe_upgrade');

function yummy_contact_maybe_upgrade() {
	if (get_option('yummy_contact_db_version') === YUMMY_CONTACT_DB_VERSION) return;

	// The schema upgrade must never take a page down (it runs on whichever request comes first after a
	// deploy): one request at a time, and any failure is logged instead of fatal. add_option() is atomic,
	// so only one concurrent request gets the lock; a lock older than two minutes is treated as stale.
	if (!add_option('yummy_contact_upgrade_lock', time(), '', 'no')) {
		if ((int) get_option('yummy_contact_upgrade_lock') > time() - 120) return;
		update_option('yummy_contact_upgrade_lock', time());
	}

	try {
		yummy_contact_install();
	} catch (\Throwable $e) {
		error_log('Yummy contact: schema upgrade failed, will retry: ' . $e->getMessage());
	}
	delete_option('yummy_contact_upgrade_lock');
}

function yummy_contact_install() {
	global $wpdb;

	$table = $wpdb->prefix . 'yummy_push_subscriptions';
	$charset = $wpdb->get_charset_collate();

	// dbDelta: one column per line, two spaces after PRIMARY KEY
	$sql = "CREATE TABLE $table (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		endpoint TEXT NOT NULL,
		p256dh VARCHAR(255) NOT NULL,
		auth VARCHAR(255) NOT NULL,
		user_id BIGINT UNSIGNED NULL,
		created TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		UNIQUE KEY endpoint (endpoint(191))
	) $charset;";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta($sql);
	dbDelta(yummy_contact_log_schema());
	yummy_contact_log_schedule();
	update_option('yummy_contact_db_version', YUMMY_CONTACT_DB_VERSION);
}

/* ------------------------------------------------------------------
 * Push subscription (admin only, nonce protected)
 * ------------------------------------------------------------------ */
add_action('wp_ajax_save_push_subscription', 'yummy_save_push_subscription');

function yummy_save_push_subscription() {
	if (!current_user_can('manage_options')) {
		wp_send_json_error('Unauthorized', 403);
	}
	check_ajax_referer('yummy_push', 'nonce');

	$sub = json_decode(file_get_contents('php://input'), true);
	if (
		!is_array($sub)
		|| empty($sub['endpoint']) || !is_string($sub['endpoint']) || strpos($sub['endpoint'], 'https://') !== 0
		|| empty($sub['keys']['p256dh']) || empty($sub['keys']['auth'])
	) {
		wp_send_json_error('Invalid subscription', 400);
	}

	global $wpdb;
	$table = $wpdb->prefix . 'yummy_push_subscriptions';

	$wpdb->replace($table, [
		'endpoint' => $sub['endpoint'],
		'p256dh'   => (string) $sub['keys']['p256dh'],
		'auth'     => (string) $sub['keys']['auth'],
		'user_id'  => get_current_user_id(),
	], ['%s', '%s', '%s', '%d']);

	wp_send_json_success();
}

/** The private VAPID key can live in wp-config.php (preferred) or in the options table. */
function yummy_contact_vapid_private() {
	return defined('YUMMY_VAPID_PRIVATE') ? YUMMY_VAPID_PRIVATE : get_option('yummy_vapid_private');
}

function yummy_contact_notification_email() {
	return get_option('yummy_contact_email', get_bloginfo('admin_email'));
}

// Keep the reason of the last wp_mail failure so the message log can show it.
add_action('wp_mail_failed', function ($error) {
	$GLOBALS['yummy_last_mail_error'] = (is_object($error) && method_exists($error, 'get_error_message')) ? $error->get_error_message() : 'wp_mail failed';
});

/* ------------------------------------------------------------------
 * REST endpoint
 * ------------------------------------------------------------------ */
add_action('rest_api_init', function() {
	register_rest_route('contact/v1', '/send', [
		'methods' => 'POST',
		'callback' => 'yummy_contact_handle_form',
		// Public form. Abuse is limited in the handler: honeypot, rate limit, validation, upload limits.
		'permission_callback' => '__return_true',
	]);
});

/**
 * Guzzle handler stack for web push. web-push only understands Guzzle request exceptions; any other
 * Throwable (a PHP Error inside the HTTP layer) makes it die with a confusing TypeError that hides the
 * real cause. Wrap those as ConnectException so the true message reaches the log and the alert email.
 */
function yummy_contact_push_handler() {
	$handlerStack = yummy_vc('GuzzleHttp\\HandlerStack');
	$create       = yummy_vc('GuzzleHttp\\Promise\\Create');
	$requestEx    = yummy_vc('GuzzleHttp\\Exception\\RequestException');
	$stack = $handlerStack::create();
	$stack->push(function (callable $handler) use ($create, $requestEx) {
		return function ($request, array $options) use ($handler, $create, $requestEx) {
			try {
				$promise = $handler($request, $options);
			} catch (\Throwable $e) {
				return $create::rejectionFor(yummy_contact_wrap_push_error($e, $request));
			}
			return $promise->then(null, function ($reason) use ($request, $create, $requestEx) {
				if ($reason instanceof \Throwable && !($reason instanceof $requestEx)) {
					$reason = yummy_contact_wrap_push_error($reason, $request);
				}
				return $create::rejectionFor($reason);
			});
		};
	}, 'yummy_wrap_errors');
	return $stack;
}

function yummy_contact_wrap_push_error(\Throwable $e, $request) {
	$requestEx = yummy_vc('GuzzleHttp\\Exception\\RequestException');
	if ($e instanceof $requestEx) return $e;
	$connectEx = yummy_vc('GuzzleHttp\\Exception\\ConnectException');
	return new $connectEx(
		get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')',
		$request,
		$e
	);
}

/**
 * web-push's createRejectedReport() only accepts Guzzle request exceptions. If anything else is thrown
 * while a notification is sent or its response is processed, it dies with a TypeError that hides the
 * real error. This subclass accepts any Throwable and turns it into a failed report that carries the
 * real class, message and location, so the alert email says what actually went wrong. The parameter is
 * left untyped so it is compatible with every web-push 10.x signature.
 */
function yummy_contact_new_web_push(array $auth, array $options = [], $timeout = 30, array $client = []) {
	if (!class_exists('Yummy_WebPush', false)) {
		// Aliases so the subclass can extend whichever copy (prefixed or plain) is in use.
		class_alias(yummy_vc('Minishlink\\WebPush\\WebPush'), 'Yummy_WebPush_Base');
		class_alias(yummy_vc('Minishlink\\WebPush\\MessageSentReport'), 'Yummy_WebPush_Report');
		class Yummy_WebPush extends Yummy_WebPush_Base {
			protected function createRejectedReport($reason): Yummy_WebPush_Report {
				$response = null;
				$request = null;
				$requestEx = yummy_vc('GuzzleHttp\\Exception\\RequestException');
				if ($reason instanceof $requestEx) {
					$response = $reason->getResponse();
				}
				if (is_object($reason) && method_exists($reason, 'getRequest')) {
					$request = $reason->getRequest();
				}
				if (!$request) {
					$requestCls = yummy_vc('GuzzleHttp\\Psr7\\Request');
					$request = new $requestCls('POST', 'https://web-push.invalid/');
				}
				$detail = $reason instanceof \Throwable
					? get_class($reason) . ': ' . $reason->getMessage() . ' (' . basename($reason->getFile()) . ':' . $reason->getLine() . ')'
					: 'Unknown web push error: ' . (is_scalar($reason) ? $reason : gettype($reason));
				return new Yummy_WebPush_Report($request, $response, false, $detail);
			}
		}
	}
	return new Yummy_WebPush($auth, $options, $timeout, $client);
}

function yummy_send_web_push($title, $body, $url = '') {
	global $wpdb;

	if (!yummy_contact_push_available()) return ['status' => 'skipped', 'detail' => 'web push is not installed'];

	$table = $wpdb->prefix . 'yummy_push_subscriptions';
	$subs = $wpdb->get_results("SELECT * FROM $table");
	if (!$subs) return ['status' => 'skipped', 'detail' => 'no devices subscribed'];

	$public  = get_option('yummy_vapid_public');
	$private = yummy_contact_vapid_private();
	if (!$public || !$private) return ['status' => 'skipped', 'detail' => 'VAPID keys are not set'];

	// Another plugin may have loaded an older guzzlehttp/psr7 first (PHP keeps
	// the first copy of a class). Guzzle then crashes while building any HTTP
	// error, so skip push and say exactly which copy is in the way.
	$psr7Utils = yummy_vc('GuzzleHttp\\Psr7\\Utils');
	if (!method_exists($psr7Utils, 'redactUserInfo')) {
		$file = '';
		try {
			$file = (new ReflectionClass($psr7Utils))->getFileName();
		} catch (Throwable $e) {
		}
		$msg = 'Skipped: an older guzzlehttp/psr7 loaded by another plugin lacks redactUserInfo(): ' . $file;
		yummy_contact_alert_failure('Web push', $msg);
		return ['status' => 'failed', 'detail' => $msg];
	}

	$webPush = yummy_contact_new_web_push([
		'VAPID' => [
			'subject' => 'mailto:' . yummy_contact_notification_email(),
			'publicKey' => $public,
			'privateKey' => $private,
		]
	], [], 30, ['handler' => yummy_contact_push_handler()]);

	$subscriptionCls = yummy_vc('Minishlink\\WebPush\\Subscription');
	foreach ($subs as $sub) {
		$webPush->queueNotification(
			$subscriptionCls::create([
				'endpoint' => $sub->endpoint,
				'publicKey' => $sub->p256dh,
				'authToken' => $sub->auth,
			]),
			wp_json_encode(['title' => $title, 'body' => $body, 'url' => $url])
		);
	}

	$delivered = 0;
	$failed = 0;
	$expired = 0;
	$first_error = '';
	foreach ($webPush->flush() as $report) {
		if ($report->isSuccess()) {
			$delivered++;
			continue;
		}

		if ($report->isSubscriptionExpired()) {
			// Gone (404/410): stop retrying dead devices on every submission
			$wpdb->delete($table, ['endpoint' => $report->getEndpoint()], ['%s']);
			$expired++;
		} else {
			$failed++;
			$reason = (string) $report->getReason();
			if ($first_error === '') $first_error = $reason;
			yummy_contact_alert_failure('Web push', $reason);
		}
	}

	if ($failed) return ['status' => 'failed', 'detail' => $first_error];
	return ['status' => 'sent', 'detail' => $delivered . ' device(s)' . ($expired ? ", $expired expired removed" : '')];
}

/**
 * Developer test mode: a submission with this text in any field is emailed only to the developer
 * (yummy_contact_alert_email) with "[TEST]" in the subject. The extra copy and web push are skipped and the
 * SMS goes to yummy_contact_test_phone, so the client's inbox and phone are not disturbed. Override with the YUMMY_TEST_TOKEN constant or the
 * yummy_contact_test_token option; an empty value turns test mode off.
 */
function yummy_contact_test_token() {
	if (defined('YUMMY_TEST_TOKEN')) return (string) YUMMY_TEST_TOKEN;
	return (string) get_option('yummy_contact_test_token', '#dave-test');
}

/** Phone that gets the SMS in test mode (digits; a bare 10-digit number is treated as North American). */
function yummy_contact_test_phone() {
	$digits = preg_replace('/\D/', '', (string) get_option('yummy_contact_test_phone', '6474007782'));
	return strlen($digits) === 10 ? '1' . $digits : $digits;
}

function yummy_contact_contains_token($value, $token) {
	if (is_array($value)) {
		foreach ($value as $v) {
			if (yummy_contact_contains_token($v, $token)) return true;
		}
		return false;
	}
	return is_string($value) && stripos($value, $token) !== false;
}

/** Failure alerts go to the developer, not the client's inbox. Empty = no alert email (log only). */
function yummy_contact_alert_email() {
	return get_option('yummy_contact_alert_email', 'daveminogue@yahoo.com');
}

/** Log a notification failure and email the developer about it at most once per 6 hours. */
function yummy_contact_alert_failure($what, $detail) {
	error_log("Yummy contact: $what failed: $detail");

	$key = 'yummy_alert_' . md5($what);
	if (get_transient($key)) return;
	set_transient($key, 1, 6 * HOUR_IN_SECONDS);

	$to = yummy_contact_alert_email();
	if (!$to) return;

	wp_mail(
		$to,
		"Yummy contact: $what notifications are failing",
		"The contact form is still emailing inquiries, but $what notifications failed:\n\n$detail\n\n"
		. "You will not be alerted again about this for 6 hours."
	);
}

/** Best-effort extras (web push + SMS). Runs after the visitor already has their response. */
function yummy_contact_notify($formType, $email, $admin_phone, $push = true, $log_id = 0) {
	$headline = "{$formType} Form Submission from {$email}";

	$push_result = ['status' => 'skipped', 'detail' => $push ? '' : 'test mode'];
	try {
		if ($push) {
			$push_result = yummy_send_web_push($headline, 'A new contact form submission was received', admin_url('admin.php'));
		}
	} catch (\Throwable $e) {
		yummy_contact_alert_failure('Web push', $e->getMessage());
		$push_result = ['status' => 'failed', 'detail' => $e->getMessage()];
	}

	$sms_result = ['status' => 'skipped', 'detail' => !$admin_phone ? 'no phone number set' : 'SMS is not installed'];
	if (yummy_contact_sns_available() && $admin_phone) {
		try {
			$sns = new SnsClient([
				'version' => 'latest',
				'region'  => 'ca-central-1',
				'credentials' => [
					'key'    => defined('AWS_ACCESS_KEY_ID') ? AWS_ACCESS_KEY_ID : '',
					'secret' => defined('AWS_SECRET_ACCESS_KEY') ? AWS_SECRET_ACCESS_KEY : '',
				],
			]);
			// SMS type/sender are sent per message: the account-level SetSMSAttributes call needed an
			// extra IAM permission (sns:SetSMSAttributes) and ran on every submission.
			$sns->publish([
				'PhoneNumber' => '+' . preg_replace('/\D/', '', $admin_phone),
				'Message'  => $headline,
				'MessageAttributes' => [
					'AWS.SNS.SMS.SMSType'  => ['DataType' => 'String', 'StringValue' => 'Transactional'],
					'AWS.SNS.SMS.SenderID' => ['DataType' => 'String', 'StringValue' => 'YCatering'],
				],
			]);
			$sms_result = ['status' => 'sent', 'detail' => 'to ' . preg_replace('/\d(?=\d{4})/', '*', preg_replace('/\D/', '', $admin_phone))];
		} catch (\Throwable $e) {
			yummy_contact_alert_failure('SMS', $e->getMessage());
			$sms_result = ['status' => 'failed', 'detail' => $e->getMessage()];
		}
	}

	yummy_contact_log_update($log_id, [
		'push_status' => $push_result['status'],
		'push_detail' => $push_result['detail'],
		'sms_status'  => $sms_result['status'],
		'sms_detail'  => $sms_result['detail'],
	]);
}

function yummy_contact_client_ip() {
	$ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
	// Behind a proxy/CDN, hook this filter to return the real client address.
	return apply_filters('yummy_contact_client_ip', $ip);
}

/** Count this attempt and report whether the client is over the limit. */
function yummy_contact_rate_limited() {
	$key = 'yummy_rl_' . md5(yummy_contact_client_ip());
	$count = (int) get_transient($key);
	if ($count >= YUMMY_CONTACT_RATE_LIMIT) return true;
	set_transient($key, $count + 1, YUMMY_CONTACT_RATE_WINDOW);
	return false;
}

if (!function_exists('yummy_contact_is_uploaded')) {
	function yummy_contact_is_uploaded($path) {
		return is_uploaded_file($path);
	}
}

/**
 * Validate and copy uploaded files to named temp files.
 * @return array|WP_Error ['paths' => string[], 'names' => string[]]
 */
function yummy_contact_collect_files() {
	$allowed = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'png', 'jpg', 'jpeg', 'gif', 'txt', 'csv'];
	$items = [];

	foreach ($_FILES as $file) {
		if (is_array($file['tmp_name'])) {
			foreach ($file['tmp_name'] as $i => $tmp) {
				$items[] = ['tmp' => $tmp, 'name' => $file['name'][$i] ?? '', 'error' => $file['error'][$i] ?? UPLOAD_ERR_NO_FILE, 'size' => (int) ($file['size'][$i] ?? 0)];
			}
		} else {
			$items[] = ['tmp' => $file['tmp_name'], 'name' => $file['name'] ?? '', 'error' => $file['error'] ?? UPLOAD_ERR_NO_FILE, 'size' => (int) ($file['size'] ?? 0)];
		}
	}

	$items = array_values(array_filter($items, function ($f) {
		return !empty($f['tmp']) && $f['error'] === UPLOAD_ERR_OK && yummy_contact_is_uploaded($f['tmp']);
	}));

	if (count($items) > YUMMY_CONTACT_MAX_FILES) {
		return new WP_Error('too_many_files', 'Please attach no more than ' . YUMMY_CONTACT_MAX_FILES . ' files.', ['status' => 400]);
	}
	if (array_sum(array_column($items, 'size')) > YUMMY_CONTACT_MAX_BYTES) {
		return new WP_Error('files_too_large', 'Attachments are too large. Please keep them under 10 MB in total.', ['status' => 400]);
	}

	$paths = [];
	$names = [];
	foreach ($items as $f) {
		$name = sanitize_file_name($f['name']);
		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		if (!in_array($ext, $allowed, true)) {
			yummy_contact_cleanup_files($paths);
			return new WP_Error('bad_file_type', 'That file type is not accepted. Please attach a PDF, Office document, image, or text file.', ['status' => 400]);
		}
		// wp_tempnam() would rename deck.pdf to deck.tmp, so use a private temp folder and keep the real name
		$dir = trailingslashit(get_temp_dir()) . 'yummy-contact-' . wp_generate_password(12, false);
		if (!mkdir($dir, 0700) && !is_dir($dir)) {
			yummy_contact_cleanup_files($paths);
			return new WP_Error('upload_failed', 'We could not process your attachment. Please try again.', ['status' => 500]);
		}
		$dest = $dir . '/' . ($name !== '' ? $name : 'attachment.' . $ext);
		copy($f['tmp'], $dest);
		$paths[] = $dest;
		$names[] = basename($dest);
	}

	return ['paths' => $paths, 'names' => $names];
}

/** Delete temp attachments and the private folder each one lives in. */
function yummy_contact_cleanup_files($paths) {
	foreach ($paths as $p) {
		if (!is_string($p)) continue;
		if (file_exists($p)) @unlink($p);
		$dir = dirname($p);
		if (strpos(basename($dir), 'yummy-contact-') === 0) @rmdir($dir);
	}
}

/**
 * Handle incoming form (JSON or multipart)
 */
function yummy_contact_handle_form($request) {
	$params = $request->get_json_params();

	// If multipart/form-data (file uploads)
	if (empty($params)) {
		$params = $request->get_body_params();
	}
	if (!is_array($params)) {
		$params = [];
	}

	// Honeypot: real visitors never fill this hidden field. Pretend success, send nothing.
	if (!empty($params['contact_hp'])) {
		return rest_ensure_response(['success' => true]);
	}
	unset($params['contact_hp']);

	if (yummy_contact_rate_limited()) {
		return new WP_Error('rate_limited', 'Too many submissions. Please wait a few minutes and try again, or call us at 416-532-5250.', ['status' => 429]);
	}

	// Field labels sent by the front end so the notification email reads like the form
	// rather than exposing internal field keys. Decoded before sanitizing so the JSON
	// payload survives intact.
	$labels = [];
	if (!empty($params['_labels'])) {
		$decoded = json_decode(is_string($params['_labels']) ? $params['_labels'] : '', true);
		if (is_array($decoded)) {
			foreach ($decoded as $k => $v) {
				// not sanitize_key(): it lowercases, and field names are camelCase
				$labels[preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $k)] = sanitize_text_field((string) $v);
			}
		}
	}
	unset($params['_labels']);

	// Sanitize all incoming fields dynamically, including nested array values
	$sanitize_deep = function ($value) use (&$sanitize_deep) {
		if (is_array($value)) {
			return array_map($sanitize_deep, $value);
		}
		return is_scalar($value) ? sanitize_text_field((string) $value) : '';
	};

	$clean = [];
	foreach ($params as $k => $v) {
		$clean[$k] = $sanitize_deep($v);
	}

	// Every form collects an email address; without a valid one the lead can't be answered.
	$email = isset($clean['email']) && is_string($clean['email']) ? $clean['email'] : '';
	if (!is_email($email)) {
		return new WP_Error('invalid_email', 'Please enter a valid email address.', ['status' => 400]);
	}
	$formType = isset($clean['formType']) && is_string($clean['formType']) ? $clean['formType'] : '';

	$files = yummy_contact_collect_files();
	if (is_wp_error($files)) {
		return $files;
	}
	$attachments = $files['paths'];
	if ($files['names']) {
		$clean['attachment'] = $files['names'];
	}

	// Duplicate guard: the same submission arriving again within a couple of minutes
	// (double click, retry after a slow response) is acknowledged but not re-sent.
	// Claimed before sending so a concurrent twin sees it; released if the email fails.
	$dedupe_key = 'yummy_contact_' . md5(wp_json_encode($clean));
	if (get_transient($dedupe_key)) {
		yummy_contact_cleanup_files($attachments);
		return rest_ensure_response(['success' => true, 'duplicate' => true]);
	}
	set_transient($dedupe_key, 1, 2 * MINUTE_IN_SECONDS);

	// Load admin-configured email & phone
	$admin_email = yummy_contact_notification_email();
	$admin_phone = get_option('yummy_contact_phone', '16474007782');

	$subject = !empty($clean['subject']) && is_string($clean['subject']) ? $clean['subject'] : 'New Contact Form Submission';

	$test_token = yummy_contact_test_token();
	$test_to = yummy_contact_alert_email();
	$is_test = $test_token !== '' && $test_to && is_email($test_to) && yummy_contact_contains_token($clean, $test_token);
	if ($is_test) {
		$admin_email = $test_to;
		// SMS goes to the developer's phone only; the client's phone stays quiet
		$admin_phone = yummy_contact_test_phone();
		$subject = '[TEST] ' . $subject;
	}

	// Build pretty HTML email
	$body = '
<table style="width:100%; max-width:600px; margin:0 auto; border-collapse: collapse; font-family: Arial, sans-serif; border:1px solid #ddd; border-radius:8px; overflow:hidden;">
    <tr style="background:#fff;">
	<td style="text-align:center; padding:20px; background:#f8f8f8;">
	    <img src="https://www.yummycatering.ca/wp-content/uploads/2018/03/Text-Only-Transparent-300x44.png" alt="Yummy Catering" style="max-width:200px; height:auto;">
	</td>
    </tr>
    <tr>
	<td style="padding:20px;">
	    <h2 style="color:#333; font-size:20px; margin-bottom:15px;">' . esc_html($subject) . '</h2>
	    <table style="width:100%; border-collapse: collapse;">
';

	// Flag tour requests so the team knows to follow up with available dates.
	// Depends on the "Yes, please contact me..." option label in js/src/data/index.ts.
	if (isset($clean['tourTasting']) && is_string($clean['tourTasting']) && stripos($clean['tourTasting'], 'Yes') === 0) {
		$body .= '<tr><td colspan="2" style="padding:14px; background:#fff3b0; border:2px solid #f5b800; text-align:center; color:#7a4b00;">'
			. '<div style="font-size:18px; font-weight:bold;">&#9733; Tour and tasting requested</div>'
			. '<div style="font-size:13px; margin-top:4px;">Please follow up with available dates.</div>'
			. '</td></tr>';
	}

	$fields = [];
	foreach ($clean as $key => $value) {
		if ($key === 'subject' || $key === 'formType') continue; // subject is the email subject
		if ($value === '' || $value === []) continue; // skip fields the user left blank
		$fields[] = [(string) ($labels[$key] ?? $key), is_array($value) ? implode(', ', $value) : (string) $value];
		$body .= '<tr>';
		$body .= '<td style="padding:8px; font-weight:bold; border:1px solid #eee; background:#f9f9f9;">' . esc_html($labels[$key] ?? $key) . '</td>';
		$body .= '<td style="padding:8px; border:1px solid #eee;">' . esc_html(is_array($value) ? implode(', ', $value) : $value) . '</td>';
		$body .= '</tr>';
	}

	$body .= '
	    </table>
	</td>
    </tr>
    <tr style="background:#f8f8f8;">
	<td style="text-align:center; padding:10px; color:#999; font-size:12px;">
	    &copy; ' . date('Y') . ' Yummy Catering. All rights reserved.
	</td>
    </tr>
</table>
';

	// Reply-To lets the team answer the inquiry straight from the notification
	$headers = ['Content-Type: text/html; charset=UTF-8', 'Reply-To: ' . $email];

	// The email is what matters: if it can't be sent, tell the visitor so they can retry.
	$sender_name = (string) ($clean['contactName'] ?? $clean['name'] ?? '');
	$log_id = yummy_contact_log_create([
		'form_type'    => $formType,
		'sender_name'  => $sender_name,
		'sender_email' => $email,
		'is_test'      => $is_test,
		'fields'       => $fields,
	]);

	$GLOBALS['yummy_last_mail_error'] = '';
	$sent = wp_mail($admin_email, $subject, $body, $headers, $attachments);

	// Optional extra copy. Unset = the original developer address; save it empty in settings to stop.
	$copy = $is_test ? '' : get_option('yummy_contact_copy_email', 'daveminogue@yahoo.com');
	$copy_status = 'skipped';
	if ($sent && $copy && is_email($copy)) {
		$copy_status = wp_mail($copy, $subject, $body, $headers, $attachments) ? 'sent' : 'failed';
	}

	yummy_contact_log_update($log_id, [
		'email_status' => $sent ? 'sent' : 'failed',
		'email_error'  => $sent ? '' : ($GLOBALS['yummy_last_mail_error'] ?: 'wp_mail returned false'),
		'copy_status'  => $copy_status,
	] + ($sent ? [] : ['sms_status' => 'skipped', 'sms_detail' => 'email failed', 'push_status' => 'skipped', 'push_detail' => 'email failed']));

	yummy_contact_cleanup_files($attachments);

	if (!$sent) {
		delete_transient($dedupe_key); // let the visitor retry
		error_log('Yummy contact: wp_mail failed for a ' . $formType . ' submission');
		return new WP_Error(
			'mail_error',
			'Sorry, we could not send your inquiry. Please try again or call us at 416-532-5250.',
			['status' => 500]
		);
	}

	// Push + SMS are best-effort extras: run them after the response has gone out so the
	// visitor never waits on (or sees errors from) third-party services.
	$push = !$is_test; // push reaches every subscribed device, so not in test mode
	add_action('shutdown', function () use ($formType, $email, $admin_phone, $push, $log_id) {
		if (function_exists('fastcgi_finish_request')) {
			fastcgi_finish_request();
		}
		yummy_contact_notify($formType, $email, $admin_phone, $push, $log_id);
	}, 100);

	return rest_ensure_response(['success' => true]);
}

/* ------------------------------------------------------------------
 * Admin settings
 * ------------------------------------------------------------------ */
add_action('admin_menu', function() {
	add_options_page(
		'Yummy Contact Settings',
		'Yummy Contact',
		'manage_options',
		'yummy-contact-settings',
		'yummy_contact_settings_page'
	);
});

function yummy_contact_settings_page() {
?>
    <div class="wrap">
	<h1>Yummy Contact Settings</h1>
	<form method="post" action="options.php">
<?php
	settings_fields('yummy_contact_settings_group');
	do_settings_sections('yummy_contact_settings');
	submit_button();
?>
<h2>Push Notifications</h2>

<p>
    Enable push notifications on <strong>this device/browser</strong>
    to receive admin alerts when a contact form is submitted.
</p>

<button type="button" class="button button-primary" id="enable-push-btn">
    Enable Push Notifications
</button>

<p id="push-status" style="margin-top:10px;"></p>
	</form>
    </div>
<?php
}

add_action('admin_init', function() {
	register_setting('yummy_contact_settings_group', 'yummy_contact_email', ['sanitize_callback' => 'sanitize_email']);
	register_setting('yummy_contact_settings_group', 'yummy_contact_copy_email', ['sanitize_callback' => function ($v) {
		return $v === '' ? '' : sanitize_email($v);
	}]);
	register_setting('yummy_contact_settings_group', 'yummy_contact_phone', ['sanitize_callback' => function ($v) {
		return preg_replace('/\D/', '', (string) $v);
	}]);
	register_setting('yummy_contact_settings_group', 'yummy_contact_log_days', ['sanitize_callback' => 'absint']);
	register_setting('yummy_contact_settings_group', 'yummy_vapid_public', ['sanitize_callback' => 'sanitize_text_field']);
	// Blank = keep the stored key (the key is never printed back into the page)
	register_setting('yummy_contact_settings_group', 'yummy_vapid_private', ['sanitize_callback' => function ($v) {
		$v = trim((string) $v);
		return $v === '' ? get_option('yummy_vapid_private', '') : sanitize_text_field($v);
	}]);

	add_settings_section(
		'yummy_contact_main_section',
		'Notification Settings',
		function() {
			echo '<p>Configure the default email and phone number used for Yummy Contact notifications.</p>';
		},
		'yummy_contact_settings'
	);

	add_settings_field(
		'yummy_contact_email_field',
		'Notification Email',
		function() {
			$value = esc_attr(yummy_contact_notification_email());
			echo '<input type="email" name="yummy_contact_email" value="' . $value . '" class="regular-text" />';
		},
		'yummy_contact_settings',
		'yummy_contact_main_section'
	);

	add_settings_field(
		'yummy_contact_copy_email_field',
		'Extra Copy To (optional)',
		function() {
			$value = esc_attr(get_option('yummy_contact_copy_email', 'daveminogue@yahoo.com'));
			echo '<input type="email" name="yummy_contact_copy_email" value="' . $value . '" class="regular-text" />';
			echo '<p class="description">A second address that receives every inquiry. Leave empty for none.</p>';
		},
		'yummy_contact_settings',
		'yummy_contact_main_section'
	);

	add_settings_field(
		'yummy_contact_phone_field',
		'Notification Phone',
		function() {
			$value = esc_attr(get_option('yummy_contact_phone', ''));
			echo '<input type="text" name="yummy_contact_phone" value="' . $value . '" class="regular-text" />';
			echo '<p class="description">Digits only, with country code (for example 16474007782).</p>';
		},
		'yummy_contact_settings',
		'yummy_contact_main_section'
	);

	add_settings_field(
		'yummy_contact_log_days_field',
		'Keep Messages For (days)',
		function() {
			echo '<input type="number" min="0" name="yummy_contact_log_days" value="' . esc_attr(yummy_contact_log_days()) . '" class="small-text" />';
			echo '<p class="description">How long submissions stay on the Contact Messages page before they are deleted automatically. 0 = keep until deleted by hand.</p>';
		},
		'yummy_contact_settings',
		'yummy_contact_main_section'
	);

	add_settings_field(
		'yummy_contact_public_vapid_field',
		'Public VAPID',
		function() {
			$value = esc_attr(get_option('yummy_vapid_public', ''));
			echo '<input type="text" name="yummy_vapid_public" value="' . $value . '" class="regular-text" />';
		},
		'yummy_contact_settings',
		'yummy_contact_main_section'
	);
	add_settings_field(
		'yummy_contact_private_vapid_field',
		'Private VAPID',
		function() {
			if (defined('YUMMY_VAPID_PRIVATE')) {
				echo '<em>Set in wp-config.php (YUMMY_VAPID_PRIVATE).</em>';
				return;
			}
			$state = get_option('yummy_vapid_private') ? 'A key is saved. Enter a new one to replace it.' : 'No key saved.';
			echo '<input type="password" name="yummy_vapid_private" value="" autocomplete="new-password" class="regular-text" />';
			echo '<p class="description">' . esc_html($state) . ' Tip: define YUMMY_VAPID_PRIVATE in wp-config.php instead.</p>';
		},
		'yummy_contact_settings',
		'yummy_contact_main_section'
	);
});

/* ------------------------------------------------------------------
 * Front end + admin assets
 * ------------------------------------------------------------------ */
add_shortcode('contact_us_app', 'yummy_contact_shortcode');

/** Cache-bust with the file's mtime so a deploy is picked up immediately. */
function yummy_contact_asset_version($relative) {
	$path = __DIR__ . '/' . $relative;
	return file_exists($path) ? (string) filemtime($path) : '1.0';
}

add_action('admin_enqueue_scripts', function($hook) {
	if ($hook !== 'settings_page_yummy-contact-settings') {
		return;
	}

	wp_enqueue_script(
		'yummy-push-admin',
		plugin_dir_url(__FILE__) . 'assets/push-admin.js',
		[],
		yummy_contact_asset_version('assets/push-admin.js'),
		true
	);

	wp_localize_script(
		'yummy-push-admin',
		'YUMMY_PUSH',
		[
			'vapidPublic' => get_option('yummy_vapid_public'),
			'ajaxUrl'     => admin_url('admin-ajax.php'),
			'nonce'       => wp_create_nonce('yummy_push'),
		]
	);
});

function yummy_contact_shortcode($atts = [], $content = null) {
	ob_start();
?>
    <div id="contact-us-app"></div>
<?php
	return ob_get_clean();
}

add_action('wp_enqueue_scripts', function() {
	if (!is_page('contact-us')) return; // target page slug or ID directly

	$plugin_url = plugin_dir_url(__FILE__);
	wp_enqueue_style('contact-us-css', $plugin_url . 'assets/contact-us.css', [], yummy_contact_asset_version('assets/contact-us.css'));
	wp_enqueue_script('contact-us-js', $plugin_url . 'assets/index.js', [], yummy_contact_asset_version('assets/index.js'), true);

	// Only localize push for admins
	if (is_user_logged_in() && current_user_can('manage_options')) {
		wp_localize_script('contact-us-js', 'YUMMY_PUSH', [
			'vapidPublic' => get_option('yummy_vapid_public'),
			'ajaxUrl' => admin_url('admin-ajax.php'),
			'nonce' => wp_create_nonce('yummy_push'),
		]);
	}
}, 20);
