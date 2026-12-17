<?php
/**
 * Message log: every contact-form submission is stored with the outcome of each notification channel
 * (main email, extra copy, SMS, web push) and shown on a WP-Admin page. Rows older than the retention
 * setting are deleted daily. Everything here is best-effort: a logging problem must never stop an inquiry
 * from being sent, so every entry point swallows its own errors.
 */
defined('ABSPATH') || exit;

define('YUMMY_CONTACT_LOG_PER_PAGE', 20);
defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);

function yummy_contact_log_table() {
	global $wpdb;
	return $wpdb->prefix . 'yummy_contact_log';
}

/** dbDelta schema (one column per line, two spaces after PRIMARY KEY). */
function yummy_contact_log_schema() {
	global $wpdb;
	$table = yummy_contact_log_table();
	$charset = $wpdb->get_charset_collate();

	return "CREATE TABLE $table (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		created DATETIME NOT NULL,
		form_type VARCHAR(100) NOT NULL DEFAULT '',
		sender_name VARCHAR(190) NOT NULL DEFAULT '',
		sender_email VARCHAR(190) NOT NULL DEFAULT '',
		is_test TINYINT(1) NOT NULL DEFAULT 0,
		email_status VARCHAR(10) NOT NULL DEFAULT 'pending',
		email_error TEXT NULL,
		copy_status VARCHAR(10) NOT NULL DEFAULT 'skipped',
		sms_status VARCHAR(10) NOT NULL DEFAULT 'pending',
		sms_detail TEXT NULL,
		push_status VARCHAR(10) NOT NULL DEFAULT 'pending',
		push_detail TEXT NULL,
		fields LONGTEXT NULL,
		PRIMARY KEY  (id),
		KEY created (created)
	) $charset;";
}

/** Retention in days (0 = keep forever). */
function yummy_contact_log_days() {
	return max(0, (int) get_option('yummy_contact_log_days', 90));
}

/** Store a new row; returns its id, or 0 if logging is unavailable. */
function yummy_contact_log_create(array $data) {
	global $wpdb;
	if (!is_object($wpdb)) return 0;

	try {
		$row = [
			'created'      => gmdate('Y-m-d H:i:s'),
			'form_type'    => substr((string) ($data['form_type'] ?? ''), 0, 100),
			'sender_name'  => substr((string) ($data['sender_name'] ?? ''), 0, 190),
			'sender_email' => substr((string) ($data['sender_email'] ?? ''), 0, 190),
			'is_test'      => !empty($data['is_test']) ? 1 : 0,
			'email_status' => (string) ($data['email_status'] ?? 'pending'),
			'copy_status'  => (string) ($data['copy_status'] ?? 'skipped'),
			'fields'       => wp_json_encode($data['fields'] ?? []),
		];
		$ok = $wpdb->insert(yummy_contact_log_table(), $row);
		return $ok ? (int) $wpdb->insert_id : 0;
	} catch (\Throwable $e) {
		error_log('Yummy contact: could not write the message log: ' . $e->getMessage());
		return 0;
	}
}

/** Update the channel results of a row. Unknown keys are ignored. */
function yummy_contact_log_update($id, array $data) {
	global $wpdb;
	if (!$id || !is_object($wpdb)) return;

	$allowed = ['email_status', 'email_error', 'copy_status', 'sms_status', 'sms_detail', 'push_status', 'push_detail'];
	$row = [];
	foreach ($allowed as $key) {
		if (array_key_exists($key, $data)) $row[$key] = (string) $data[$key];
	}
	if (!$row) return;

	try {
		$wpdb->update(yummy_contact_log_table(), $row, ['id' => (int) $id]);
	} catch (\Throwable $e) {
		error_log('Yummy contact: could not update the message log: ' . $e->getMessage());
	}
}

/** Delete rows older than the retention setting. Runs daily from WP-Cron. */
function yummy_contact_log_purge() {
	global $wpdb;
	$days = yummy_contact_log_days();
	if ($days < 1 || !is_object($wpdb)) return 0;

	try {
		$cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
		return (int) $wpdb->query($wpdb->prepare('DELETE FROM ' . yummy_contact_log_table() . ' WHERE created < %s', $cutoff));
	} catch (\Throwable $e) {
		error_log('Yummy contact: log purge failed: ' . $e->getMessage());
		return 0;
	}
}
add_action('yummy_contact_log_purge', 'yummy_contact_log_purge');

function yummy_contact_log_schedule() {
	if (function_exists('wp_next_scheduled') && !wp_next_scheduled('yummy_contact_log_purge')) {
		wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'yummy_contact_log_purge');
	}
}

/** True when any channel of the row failed (or the main email did not go out). */
function yummy_contact_log_has_problem($row) {
	return $row->email_status === 'failed'
		|| $row->copy_status === 'failed'
		|| $row->sms_status === 'failed'
		|| $row->push_status === 'failed';
}

/* ------------------------------------------------------------------
 * Admin page
 * ------------------------------------------------------------------ */
add_action('admin_menu', function () {
	add_menu_page(
		'Contact Messages',
		'Contact Messages',
		'manage_options',
		'yummy-contact-log',
		'yummy_contact_log_page',
		'dashicons-email-alt',
		58
	);
});

function yummy_contact_log_badge($status, $detail = '') {
	$colors = ['sent' => '#1a7f37', 'failed' => '#b32d2e', 'pending' => '#996800', 'skipped' => '#6b7280'];
	$color = $colors[$status] ?? '#6b7280';
	$title = $detail !== '' ? ' title="' . esc_attr($detail) . '"' : '';
	return '<span' . $title . ' style="color:' . $color . ';font-weight:600;">' . esc_html(ucfirst($status)) . '</span>';
}

function yummy_contact_log_page() {
	if (!current_user_can('manage_options')) return;

	$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
	echo '<div class="wrap"><h1>Contact Messages</h1>';
	if ($id > 0) {
		yummy_contact_log_detail($id);
	} else {
		yummy_contact_log_list();
	}
	echo '</div>';
}

function yummy_contact_log_list() {
	global $wpdb;
	$table = yummy_contact_log_table();
	$base  = admin_url('admin.php?page=yummy-contact-log');

	$views = [
		'all'      => 'All',
		'problems' => 'Needs attention',
		'real'     => 'Real inquiries',
		'test'     => 'Test submissions',
	];
	$view = isset($_GET['view']) && isset($views[$_GET['view']]) ? $_GET['view'] : 'all';

	$where = '1=1';
	if ($view === 'problems') {
		$where = "(email_status IN ('failed','pending') OR copy_status = 'failed' OR sms_status = 'failed' OR push_status = 'failed')";
	} elseif ($view === 'real') {
		$where = 'is_test = 0';
	} elseif ($view === 'test') {
		$where = 'is_test = 1';
	}

	$paged  = max(1, isset($_GET['paged']) ? (int) $_GET['paged'] : 1);
	$per    = YUMMY_CONTACT_LOG_PER_PAGE;
	$total  = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where");
	$rows   = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", $per, ($paged - 1) * $per));

	$days = yummy_contact_log_days();
	echo '<p>' . ($days > 0
		? 'Messages are kept for ' . (int) $days . ' days, then deleted automatically.'
		: 'Messages are kept until you delete them.')
		. ' Change this under Settings &rarr; Yummy Contact.</p>';

	echo '<ul class="subsubsub">';
	$links = [];
	foreach ($views as $key => $label) {
		$url = $key === 'all' ? $base : add_query_arg('view', $key, $base);
		$links[] = '<li><a href="' . esc_url($url) . '"' . ($view === $key ? ' class="current"' : '') . '>' . esc_html($label) . '</a></li>';
	}
	echo implode(' | ', $links) . '</ul><br class="clear" />';

	echo '<table class="widefat striped"><thead><tr>'
		. '<th>Received</th><th>Type</th><th>From</th><th>Email</th><th>Copy</th><th>SMS</th><th>Web push</th><th></th>'
		. '</tr></thead><tbody>';

	if (!$rows) {
		echo '<tr><td colspan="8">No messages' . ($view === 'all' ? ' yet.' : ' in this view.') . '</td></tr>';
	}
	foreach ((array) $rows as $row) {
		$detail = add_query_arg('id', (int) $row->id, $base);
		$when = function_exists('get_date_from_gmt') ? get_date_from_gmt($row->created, 'M j, Y g:i a') : $row->created;
		echo '<tr>'
			. '<td>' . esc_html($when) . '</td>'
			. '<td>' . esc_html($row->form_type) . ($row->is_test ? ' <em>(test)</em>' : '') . '</td>'
			. '<td>' . esc_html($row->sender_name) . '<br /><small>' . esc_html($row->sender_email) . '</small></td>'
			. '<td>' . yummy_contact_log_badge($row->email_status, (string) $row->email_error) . '</td>'
			. '<td>' . yummy_contact_log_badge($row->copy_status) . '</td>'
			. '<td>' . yummy_contact_log_badge($row->sms_status, (string) $row->sms_detail) . '</td>'
			. '<td>' . yummy_contact_log_badge($row->push_status, (string) $row->push_detail) . '</td>'
			. '<td><a href="' . esc_url($detail) . '">View</a></td>'
			. '</tr>';
	}
	echo '</tbody></table>';

	$pages = (int) ceil($total / $per);
	if ($pages > 1) {
		echo '<div class="tablenav"><div class="tablenav-pages">' . paginate_links([
			'base'    => add_query_arg('paged', '%#%', $view === 'all' ? $base : add_query_arg('view', $view, $base)),
			'format'  => '',
			'current' => $paged,
			'total'   => $pages,
		]) . '</div></div>';
	}
}

function yummy_contact_log_detail($id) {
	global $wpdb;
	$table = yummy_contact_log_table();
	$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
	$back = admin_url('admin.php?page=yummy-contact-log');

	echo '<p><a href="' . esc_url($back) . '">&larr; All messages</a></p>';
	if (!$row) {
		echo '<p>That message no longer exists (it may have been deleted by the retention setting).</p>';
		return;
	}

	$when = function_exists('get_date_from_gmt') ? get_date_from_gmt($row->created, 'M j, Y g:i a') : $row->created;
	echo '<h2>' . esc_html($row->form_type) . ($row->is_test ? ' <em>(test)</em>' : '') . ' &mdash; ' . esc_html($when) . '</h2>';

	echo '<h3>Delivery</h3><table class="widefat striped" style="max-width:700px"><tbody>';
	$channels = [
		['Main email', $row->email_status, (string) $row->email_error],
		['Extra copy', $row->copy_status, ''],
		['SMS', $row->sms_status, (string) $row->sms_detail],
		['Web push', $row->push_status, (string) $row->push_detail],
	];
	foreach ($channels as $c) {
		echo '<tr><th style="width:140px">' . esc_html($c[0]) . '</th><td>' . yummy_contact_log_badge($c[1])
			. ($c[2] !== '' ? ' &mdash; ' . esc_html($c[2]) : '') . '</td></tr>';
	}
	echo '</tbody></table>';

	echo '<h3>Submission</h3><table class="widefat striped" style="max-width:700px"><tbody>';
	$fields = json_decode((string) $row->fields, true);
	if (!is_array($fields) || !$fields) {
		echo '<tr><td>No fields were recorded.</td></tr>';
	} else {
		foreach ($fields as $f) {
			if (!is_array($f) || count($f) < 2) continue;
			echo '<tr><th style="width:240px">' . esc_html($f[0]) . '</th><td>' . nl2br(esc_html($f[1])) . '</td></tr>';
		}
	}
	echo '</tbody></table>';
}
