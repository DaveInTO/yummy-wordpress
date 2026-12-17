<?php
/**
 * Standalone tests for the contact endpoint. WordPress is stubbed; the real plugin file runs.
 *
 *   php multiContactUs/tests/handler-test.php
 *
 * Exits non-zero if any assertion fails.
 */

namespace Aws\Sns {
	class SnsClient {
		public static $fail = false;
		public static $published = [];
		function __construct($args) {}
		function publish($args) {
			if (self::$fail) throw new \Exception('AuthorizationError: not authorized to perform sns:Publish');
			self::$published[] = $args;
			return true;
		}
		function __call($name, $args) {
			throw new \Exception("unexpected SNS call $name");
		}
	}
}

namespace {

define('ABSPATH', '/tmp/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('UPLOAD_ERR_OK_', 0);

class WP_Error {
	public $code, $message, $status;
	function __construct($code = '', $message = '', $data = []) {
		$this->code = $code; $this->message = $message; $this->status = $data['status'] ?? 500;
	}
}
function is_wp_error($v) { return $v instanceof WP_Error; }

$GLOBALS['t'] = ['options' => [], 'transients' => [], 'mail' => [], 'actions' => [], 'ip' => '203.0.113.5', 'mail_ok' => true];

function register_activation_hook(...$a) {}
function add_shortcode(...$a) {}
function add_filter(...$a) {}
function apply_filters($tag, $value) { return $value; }
function add_action($tag, $cb, $prio = 10) { $GLOBALS['t']['actions'][$tag][] = $cb; }
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['t']['options']) ? $GLOBALS['t']['options'][$k] : $d; }
function update_option($k, $v) { $GLOBALS['t']['options'][$k] = $v; return true; }
function get_bloginfo($k) { return 'admin@yummycatering.ca'; }
function get_transient($k) { return $GLOBALS['t']['transients'][$k] ?? false; }
function set_transient($k, $v, $e) { $GLOBALS['t']['transients'][$k] = $v; return true; }
function add_option($k, $v, $d = '', $a = 'yes') { if (array_key_exists($k, $GLOBALS['t']['options'])) return false; $GLOBALS['t']['options'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['t']['options'][$k]); return true; }
function delete_transient($k) { unset($GLOBALS['t']['transients'][$k]); return true; }
function sanitize_text_field($s) { return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $s))); }
function sanitize_file_name($s) { return preg_replace('/[^A-Za-z0-9._-]/', '-', (string) $s); }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function is_email($e) { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : false; }
function wp_json_encode($v) { return json_encode($v); }
function get_temp_dir() { return sys_get_temp_dir() . '/'; }
function trailingslashit($s) { return rtrim($s, '/') . '/'; }
function wp_generate_password($n = 12, $special = true) { return substr(bin2hex(random_bytes($n)), 0, $n); }
function admin_url($p = '') { return '/wp-admin/' . $p; }
function rest_ensure_response($d) { return $d; }
function yummy_contact_is_uploaded($p) { return true; } // CLI has no real uploads
function wp_mail($to, $subject, $body, $headers = [], $att = []) {
	$GLOBALS['t']['mail'][] = compact('to', 'subject', 'body', 'headers') + ['att' => array_map('basename', $att), 'att_exist' => array_map('file_exists', $att)];
	return $GLOBALS['t']['mail_ok'] || $to === 'daveminogue@yahoo.com';
}

class Req {
	function __construct(public array $json = [], public array $body = []) {}
	function get_json_params() { return $this->json ?: null; }
	function get_body_params() { return $this->body; }
}

// In-memory stand-in for $wpdb: only what the message log uses.
class FakeWpdb {
	public $prefix = 'wp_', $insert_id = 0, $rows = [];
	function get_charset_collate() { return 'DEFAULT CHARSET=utf8mb4'; }
	function insert($table, $row) { $this->insert_id = count($this->rows) + 1; $this->rows[$this->insert_id] = ['id' => $this->insert_id] + $row; return 1; }
	function update($table, $row, $where) { $id = $where['id']; if (!isset($this->rows[$id])) return false; $this->rows[$id] = $row + $this->rows[$id]; return 1; }
	function prepare($sql, ...$args) { foreach ($args as $a) { $sql = preg_replace('/%[sd]/', is_int($a) ? (string) $a : "'" . $a . "'", $sql, 1); } return $sql; }
	function query($sql) {
		if (!preg_match("/created < '([^']+)'/", $sql, $m)) return 0;
		$n = 0; foreach ($this->rows as $id => $r) { if ($r['created'] < $m[1]) { unset($this->rows[$id]); $n++; } }
		return $n;
	}
}
$GLOBALS['wpdb'] = new FakeWpdb();

require dirname(__DIR__) . '/php/contact-us.php';

function reset_state() {
	$GLOBALS['t']['transients'] = []; $GLOBALS['t']['mail'] = []; $GLOBALS['t']['actions']['shutdown'] = [];
	$GLOBALS['t']['mail_ok'] = true; $GLOBALS['t']['options'] = []; \Aws\Sns\SnsClient::$fail = false; \Aws\Sns\SnsClient::$published = [];
	$_FILES = [];
}
function run_shutdown() { foreach ($GLOBALS['t']['actions']['shutdown'] ?? [] as $cb) $cb(); $GLOBALS['t']['actions']['shutdown'] = []; }
function payload($over = []) {
	return $over + [
		'organization' => 'Test Centre', 'contactName' => 'Dave', 'email' => 'dave@example.com',
		'centreAddress' => '1 Test St', 'city' => 'Toronto', 'formType' => 'Childcare & Schools',
		'tourTasting' => 'Yes, please contact me to arrange a tour and tasting.',
		'_labels' => json_encode(['centreAddress' => 'Centre Street Address', 'tourTasting' => 'Tour and Tasting', 'organization' => 'Organization / Centre Name', 'contactName' => 'Contact Name']),
	];
}

$pass = 0; $fail = 0;
function check($name, $cond) {
	global $pass, $fail;
	if ($cond) { $pass++; echo "  ok   $name\n"; } else { $fail++; echo "  FAIL $name\n"; }
}
function body() { return $GLOBALS['t']['mail'][0]['body'] ?? ''; }

echo "success path\n";
reset_state();
$r = yummy_contact_handle_form(new Req(payload()));
check('returns success', is_array($r) && $r['success'] === true);
check('one email to admin plus one copy', count($GLOBALS['t']['mail']) === 2 && $GLOBALS['t']['mail'][0]['to'] === 'admin@yummycatering.ca');
check('tour banner present for Yes', strpos(body(), 'Tour and tasting requested') !== false);
check('address row uses its label', strpos(body(), 'Centre Street Address') !== false && strpos(body(), '1 Test St') !== false);
check('camelCase labels resolve (not raw keys)', strpos(body(), 'Organization / Centre Name') !== false && strpos(body(), '>contactName<') === false);
check('Reply-To is the visitor', in_array('Reply-To: dave@example.com', $GLOBALS['t']['mail'][0]['headers'], true));
check('formType/_labels not shown as rows', strpos(body(), '_labels') === false);

echo "tour = No / blank\n";
reset_state();
yummy_contact_handle_form(new Req(payload(['tourTasting' => 'Not at this time.'])));
check('no banner for No', strpos(body(), 'Tour and tasting requested') === false);
reset_state();
yummy_contact_handle_form(new Req(payload(['tourTasting' => '', 'additionalInfo' => ''])));
check('blank rows skipped, markup still balanced', substr_count(body(), '<tr') === substr_count(body(), '</tr>'));

echo "notifications never break the visitor\n";
reset_state(); \Aws\Sns\SnsClient::$fail = true;
$r = yummy_contact_handle_form(new Req(payload()));
check('success even though SNS will fail', is_array($r) && $r['success'] === true);
$mailsBefore = count($GLOBALS['t']['mail']);
run_shutdown();
check('SNS failure raises one admin alert email', count($GLOBALS['t']['mail']) === $mailsBefore + 1 && strpos(end($GLOBALS['t']['mail'])['subject'], 'SMS') !== false);
$r = yummy_contact_handle_form(new Req(payload(['email' => 'second@example.com']))); run_shutdown();
$alerts = array_filter($GLOBALS['t']['mail'], fn($m) => strpos($m['subject'], 'notifications are failing') !== false);
check('alert is throttled (still only one)', count($alerts) === 1);
reset_state();
yummy_contact_handle_form(new Req(payload())); run_shutdown();
check('SMS published with per-message attributes', count(\Aws\Sns\SnsClient::$published) === 1 && isset(\Aws\Sns\SnsClient::$published[0]['MessageAttributes']['AWS.SNS.SMS.SMSType']));

echo "email failure is reported and retryable\n";
reset_state(); $GLOBALS['t']['mail_ok'] = false;
$r = yummy_contact_handle_form(new Req(payload()));
check('WP_Error 500 when admin email fails', is_wp_error($r) && $r->status === 500);
$GLOBALS['t']['mail_ok'] = true;
$r = yummy_contact_handle_form(new Req(payload()));
check('retry is not treated as duplicate', is_array($r) && empty($r['duplicate']));

echo "duplicate guard\n";
reset_state();
yummy_contact_handle_form(new Req(payload()));
$n = count($GLOBALS['t']['mail']);
$r = yummy_contact_handle_form(new Req(payload()));
check('identical resubmit acknowledged', $r['success'] === true && !empty($r['duplicate']));
check('and not emailed again', count($GLOBALS['t']['mail']) === $n);

echo "validation / abuse\n";
reset_state();
check('invalid email -> 400', ($r = yummy_contact_handle_form(new Req(payload(['email' => 'nope'])))) && is_wp_error($r) && $r->status === 400);
check('missing email -> 400', ($r = yummy_contact_handle_form(new Req(['organization' => 'x']))) && is_wp_error($r) && $r->status === 400);
check('nothing was emailed for invalid input', count($GLOBALS['t']['mail']) === 0);
reset_state();
$r = yummy_contact_handle_form(new Req(payload(['contact_hp' => 'http://spam'])));
check('honeypot: fake success, no email', $r['success'] === true && count($GLOBALS['t']['mail']) === 0);
reset_state();
for ($i = 0; $i < YUMMY_CONTACT_RATE_LIMIT; $i++) yummy_contact_handle_form(new Req(payload(['city' => "c$i"])));
$r = yummy_contact_handle_form(new Req(payload(['city' => 'over'])));
check('rate limit -> 429 after the limit', is_wp_error($r) && $r->status === 429);
reset_state();
yummy_contact_handle_form(new Req(payload(['organization' => '<script>alert(1)</script>Evil'])));
check('HTML in fields is escaped in the email', strpos(body(), '<script>') === false);

echo "uploads\n";
function fake_upload($name, $size = 10) {
	$f = tempnam(sys_get_temp_dir(), 'up'); file_put_contents($f, str_repeat('a', $size));
	return ['tmp_name' => $f, 'name' => $name, 'error' => 0, 'size' => $size];
}
reset_state();
$_FILES = ['deckFiles' => ['tmp_name' => [fake_upload('deck.pdf')['tmp_name']], 'name' => ['deck.pdf'], 'error' => [0], 'size' => [10]]];
$r = yummy_contact_handle_form(new Req([], payload()));
check('allowed file attached and listed', $r['success'] === true && strpos(body(), 'deck.pdf') !== false);
check('attachment keeps its real filename and existed when mailed', $GLOBALS['t']['mail'][0]['att'] === ['deck.pdf'] && $GLOBALS['t']['mail'][0]['att_exist'] === [true]);
check('temp file and folder removed after sending', glob(sys_get_temp_dir() . '/yummy-contact-*') === []);
reset_state();
$_FILES = ['deckFiles' => fake_upload('evil.php')];
$r = yummy_contact_handle_form(new Req([], payload()));
check('.php upload rejected (400, nothing sent)', is_wp_error($r) && $r->status === 400 && count($GLOBALS['t']['mail']) === 0);
reset_state();
$_FILES = ['deckFiles' => fake_upload('big.pdf', YUMMY_CONTACT_MAX_BYTES + 1)];
$r = yummy_contact_handle_form(new Req([], payload()));
check('oversize upload rejected', is_wp_error($r) && $r->status === 400);
reset_state();
$many = ['tmp_name' => [], 'name' => [], 'error' => [], 'size' => []];
for ($i = 0; $i < YUMMY_CONTACT_MAX_FILES + 1; $i++) { $f = fake_upload("f$i.pdf"); $many['tmp_name'][] = $f['tmp_name']; $many['name'][] = $f['name']; $many['error'][] = 0; $many['size'][] = 10; }
$_FILES = ['deckFiles' => $many];
$r = yummy_contact_handle_form(new Req([], payload()));
check('too many files rejected', is_wp_error($r) && $r->status === 400);

echo "extra copy is configurable\n";
reset_state(); $GLOBALS['t']['options']['yummy_contact_copy_email'] = '';
yummy_contact_handle_form(new Req(payload()));
check('empty copy setting -> only the admin email', count($GLOBALS['t']['mail']) === 1);

echo "developer test mode\n";
reset_state();
$GLOBALS['t']['options']['yummy_contact_phone'] = '15550001111'; // client's phone
$r = yummy_contact_handle_form(new Req(payload(['message' => 'hello #Dave-Test please ignore'])));
run_shutdown();
$m = $GLOBALS['t']['mail'];
check('test token -> success', is_array($r) && $r['success'] === true);
check('test token -> exactly one email, to the developer only', count($m) === 1 && $m[0]['to'] === 'daveminogue@yahoo.com');
check('test email subject is marked [TEST]', strpos($m[0]['subject'], '[TEST]') === 0);
check('test token -> SMS goes only to the developer phone', count(\Aws\Sns\SnsClient::$published) === 1 && strpos(json_encode(\Aws\Sns\SnsClient::$published[0]), '+16474007782') !== false && strpos(json_encode(\Aws\Sns\SnsClient::$published[0]), '5550001111') === false);
reset_state();
yummy_contact_handle_form(new Req(payload(['message' => 'normal inquiry'])));
check('no token -> goes to the normal admin address', $GLOBALS['t']['mail'][0]['to'] === 'admin@yummycatering.ca');
reset_state(); $GLOBALS['t']['options']['yummy_contact_test_token'] = '';
yummy_contact_handle_form(new Req(payload(['message' => '#dave-test'])));
check('empty token setting disables test mode', $GLOBALS['t']['mail'][0]['to'] === 'admin@yummycatering.ca');

echo "message log\n";
function last_log() { $r = $GLOBALS['wpdb']->rows; return $r ? end($r) : null; }
reset_state(); $GLOBALS['wpdb']->rows = [];
yummy_contact_handle_form(new Req(payload()));
run_shutdown();
$row = last_log();
check('submission is logged', $row !== null && $row['form_type'] === 'Childcare & Schools' && $row['sender_email'] === 'dave@example.com' && $row['sender_name'] === 'Dave');
check('log: email and copy marked sent', $row['email_status'] === 'sent' && $row['copy_status'] === 'sent');
check('log: SMS marked sent with a masked number', $row['sms_status'] === 'sent' && strpos($row['sms_detail'], '6474007782') === false && substr($row['sms_detail'], -4) === '7782');
check('log: web push recorded as skipped (not installed here)', $row['push_status'] === 'skipped');
check('log: fields keep their labels', strpos($row['fields'], 'Centre Street Address') !== false && strpos($row['fields'], '1 Test St') !== false);
check('log: formType/_labels not stored as fields', strpos($row['fields'], '_labels') === false);
check('log: not flagged as a test', (int) $row['is_test'] === 0);

reset_state(); $GLOBALS['wpdb']->rows = []; $GLOBALS['t']['mail_ok'] = false;
yummy_contact_handle_form(new Req(payload(['message' => 'mail down'])));
$row = last_log();
check('log: failed email is recorded with a reason', $row !== null && $row['email_status'] === 'failed' && $row['email_error'] !== '' && $row['copy_status'] === 'skipped');
check('log: failed email -> SMS and push marked skipped', $row['sms_status'] === 'skipped' && $row['push_status'] === 'skipped');

reset_state(); $GLOBALS['wpdb']->rows = []; \Aws\Sns\SnsClient::$fail = true;
yummy_contact_handle_form(new Req(payload(['message' => 'sms down'])));
run_shutdown();
$row = last_log();
check('log: SMS failure is recorded with the error', $row['sms_status'] === 'failed' && strpos($row['sms_detail'], 'AuthorizationError') !== false && $row['email_status'] === 'sent');

reset_state(); $GLOBALS['wpdb']->rows = [];
yummy_contact_handle_form(new Req(payload(['message' => 'x #dave-test'])));
run_shutdown();
$row = last_log();
check('log: test submissions are flagged, copy and push skipped', (int) $row['is_test'] === 1 && $row['copy_status'] === 'skipped' && $row['push_status'] === 'skipped' && $row['push_detail'] === 'test mode');

$GLOBALS['wpdb']->rows = [
	1 => ['id' => 1, 'created' => gmdate('Y-m-d H:i:s', time() - 100 * 86400)],
	2 => ['id' => 2, 'created' => gmdate('Y-m-d H:i:s', time() - 10 * 86400)],
];
reset_state();
check('retention defaults to 90 days', yummy_contact_log_days() === 90);
check('purge removes only rows older than the retention', yummy_contact_log_purge() === 1 && array_keys($GLOBALS['wpdb']->rows) === [2]);
$GLOBALS['t']['options']['yummy_contact_log_days'] = 0;
check('retention 0 keeps everything', yummy_contact_log_purge() === 0 && count($GLOBALS['wpdb']->rows) === 1);
check('a log id of 0 never errors', (function () { yummy_contact_log_update(0, ['sms_status' => 'sent']); return true; })());

echo "schema upgrade safety\n";
@mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
$upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
file_put_contents($upgrade, "<?php\nfunction dbDelta(\$sql) { if (!empty(\$GLOBALS['dbdelta_throw'])) throw new TypeError('mysqli_num_fields(): Argument #1 must be of type mysqli_result'); \$GLOBALS['dbdelta_calls'][] = \$sql; return []; }\n");
reset_state(); $GLOBALS['dbdelta_calls'] = []; $GLOBALS['dbdelta_throw'] = true;
$threw = false;
try { yummy_contact_maybe_upgrade(); } catch (\Throwable $e) { $threw = true; }
check('a failing schema upgrade does not throw', !$threw);
check('a failed upgrade is retried (version not saved) and releases its lock', get_option('yummy_contact_db_version') !== YUMMY_CONTACT_DB_VERSION && get_option('yummy_contact_upgrade_lock', null) === null);
$GLOBALS['dbdelta_throw'] = false;
yummy_contact_maybe_upgrade();
check('upgrade creates both tables and saves the version', count($GLOBALS['dbdelta_calls']) === 2 && get_option('yummy_contact_db_version') === YUMMY_CONTACT_DB_VERSION);
$GLOBALS['dbdelta_calls'] = [];
yummy_contact_maybe_upgrade();
check('nothing runs once the version is current', $GLOBALS['dbdelta_calls'] === []);
reset_state(); $GLOBALS['dbdelta_calls'] = [];
$GLOBALS['t']['options']['yummy_contact_upgrade_lock'] = time(); // another request is upgrading right now
yummy_contact_maybe_upgrade();
check('a concurrent upgrade is skipped while the lock is fresh', $GLOBALS['dbdelta_calls'] === []);
$GLOBALS['t']['options']['yummy_contact_upgrade_lock'] = time() - 600; // stale lock from a crashed request
yummy_contact_maybe_upgrade();
check('a stale lock is taken over', count($GLOBALS['dbdelta_calls']) === 2);
@unlink($upgrade);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);

}
