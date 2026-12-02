<?php
/** Sign-up, login, logout, password reset, profile. */

declare(strict_types=1);

function ndc_act_signup(array $in): void {
	ndc_rate_limit('signup', 10);
	$name = ndc_text($in['name'] ?? '', 60);
	$email = strtolower(ndc_text($in['email'] ?? '', 190));
	$pass = (string) ($in['password'] ?? '');
	$phone = preg_replace('/[^\d+]/', '', ndc_text($in['phone'] ?? '', 24)) ?? '';
	$city = ndc_text($in['city'] ?? '', 60);
	$heard = ndc_text($in['heard'] ?? '', 60);
	$src = preg_replace('/[^a-z0-9_-]/', '', strtolower(ndc_text($in['src'] ?? '', 40))) ?? '';
	if (mb_strlen($name) < 2) ndc_json(422, ['error' => 'Please enter your name (as other players will see it).']);
	if (!filter_var($email, FILTER_VALIDATE_EMAIL)) ndc_json(422, ['error' => 'Please check your email address.']);
	if (strlen($pass) < 8) ndc_json(422, ['error' => 'Choose a password of at least 8 characters.']);
	if (ndc_setting('club_open') !== '1' && !ndc_has_preview() && !in_array($email, ndc_admin_emails(), true)) {
		ndc_json(403, ['error' => 'The club is not open yet. Join the waiting list and we will email you on opening day.', 'closed' => true]);
	}
	$db = ndc_club_db();
	$q = $db->prepare('SELECT id FROM users WHERE email = ?');
	$q->execute([$email]);
	if ($q->fetchColumn()) ndc_json(409, ['error' => 'An account with this email already exists. Log in instead, or reset your password.']);
	$q = $db->prepare('SELECT id FROM users WHERE LOWER(name) = LOWER(?)');
	$q->execute([$name]);
	if ($q->fetchColumn()) ndc_json(409, ['error' => 'That player name is taken. Please add something (for example your city).']);

	$role = in_array($email, ndc_admin_emails(), true) ? 'admin' : 'member';
	// Free membership until the free period ends; afterwards new members join unpaid until they pay.
	$freeUntil = ndc_setting('free_until');
	$until = (ndc_setting('paid_membership') !== '1' || gmdate('Y-m-d') <= $freeUntil) ? $freeUntil : '';
	$db->beginTransaction();
	$db->prepare('INSERT INTO users (email, pass_hash, name, phone, city, role, member_until, src, heard, last_seen, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
		->execute([$email, password_hash($pass, PASSWORD_DEFAULT), $name, $phone, $city, $role, $until, $src, $heard, time(), time()]);
	$uid = (int) $db->lastInsertId();
	$starter = (int) ndc_setting('starter_tokens');
	if ($starter > 0) ndc_ledger($uid, $starter, 'starter', '', 'Free welcome tokens', 1);
	$db->commit();
	ndc_record_hit('signup');
	ndc_start_session($uid);
	ndc_mail_user($email, 'Welcome to Naija Draft Club!', "Hello $name,\n\nWelcome to Naija Draft Club! Your account is ready" . ($starter > 0 ? " and you have $starter free welcome tokens" : '') . ".\n\nPlay members across Nigeria: " . ndc_site() . "/club.html\n\nGood luck,\nNaija Draft Club\n");
	ndc_notify("New club member: $name" . ($city !== '' ? " ($city)" : ''), "A new member joined the club.\n\nName: $name\nEmail: $email\nCity: " . ($city ?: '-') . "\nHeard about us: " . ($heard ?: '-') . "\nAdvert link: " . ($src ?: '-') . "\n", $email);
	ndc_act_me();
}

function ndc_act_login(array $in): void {
	ndc_rate_limit('login', 20);
	$email = strtolower(ndc_text($in['email'] ?? '', 190));
	$pass = (string) ($in['password'] ?? '');
	$q = ndc_club_db()->prepare('SELECT * FROM users WHERE email = ?');
	$q->execute([$email]);
	$u = $q->fetch();
	if (!$u || !password_verify($pass, $u['pass_hash'])) {
		ndc_record_hit('login'); // only failed logins count towards the limit
		ndc_json(401, ['error' => 'Email or password is not correct.']);
	}
	if ($u['status'] !== 'active') ndc_json(403, ['error' => 'This account is suspended. Please contact the club.']);
	if (in_array($email, ndc_admin_emails(), true) && $u['role'] !== 'admin') {
		ndc_club_db()->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$u['id']]);
	}
	ndc_start_session((int) $u['id']);
	ndc_act_me();
}

function ndc_act_logout(): void {
	ndc_end_session();
	ndc_json(200, ['ok' => true]);
}

function ndc_act_me(): void {
	$u = ndc_user();
	$open = ndc_setting('club_open') === '1';
	$base = ['open' => $open, 'preview' => ndc_has_preview(), 'money' => ndc_setting('money_enabled') === '1',
		'tokenNgn' => (int) ndc_setting('token_ngn'), 'rake' => (int) ndc_setting('rake_pct'), 'execPoints' => (int) ndc_setting('exec_points'),
		'maxStake' => (int) ndc_setting('max_stake'), 'starter' => (int) ndc_setting('starter_tokens'), 'cashoutFee' => (int) ndc_setting('cashout_fee_pct'), 'paidMembership' => ndc_setting('paid_membership') === '1',
		'membershipNgn' => (int) ndc_setting('membership_ngn'), 'freeUntil' => ndc_setting('free_until')];
	if (!$u) ndc_json(200, $base + ['user' => null]);
	ndc_json(200, $base + ['user' => ndc_public_user($u) + [
		'email' => $u['email'], 'phone' => $u['phone'], 'role' => $u['role'], 'memberUntil' => $u['member_until'],
		'member' => ndc_member_active($u), 'tokens' => ndc_balance((int) $u['id']),
	]]);
}

function ndc_act_reset_request(array $in): void {
	ndc_rate_limit('reset', 5);
	$email = strtolower(ndc_text($in['email'] ?? '', 190));
	$q = ndc_club_db()->prepare('SELECT id, name FROM users WHERE email = ?');
	$q->execute([$email]);
	if ($u = $q->fetch()) {
		$token = bin2hex(random_bytes(24));
		ndc_club_db()->prepare('INSERT INTO resets (user_id, token_hash, expires) VALUES (?, ?, ?)')->execute([$u['id'], hash('sha256', $token), time() + 3600]);
		ndc_mail_user($email, 'Reset your Naija Draft Club password', "Hello {$u['name']},\n\nTo choose a new password, open this link within 1 hour:\n" . ndc_site() . "/club.html#reset=$token\n\nIf you didn't ask for this, you can ignore this email.\n\nNaija Draft Club\n");
		ndc_record_hit('reset');
	}
	// Same answer either way: the form never reveals who has an account.
	ndc_json(200, ['ok' => true]);
}

function ndc_act_reset_do(array $in): void {
	$token = (string) ($in['token'] ?? '');
	$pass = (string) ($in['password'] ?? '');
	if (strlen($pass) < 8) ndc_json(422, ['error' => 'Choose a password of at least 8 characters.']);
	$db = ndc_club_db();
	$q = $db->prepare('SELECT * FROM resets WHERE token_hash = ? AND used = 0 AND expires > ?');
	$q->execute([hash('sha256', $token), time()]);
	$r = $q->fetch();
	if (!$r) ndc_json(400, ['error' => 'This reset link has expired. Please ask for a new one.']);
	$db->prepare('UPDATE resets SET used = 1 WHERE id = ?')->execute([$r['id']]);
	$db->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $r['user_id']]);
	$db->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$r['user_id']]); // log out everywhere
	ndc_start_session((int) $r['user_id']);
	ndc_act_me();
}

function ndc_act_profile(array $in): void {
	$u = ndc_require_user();
	$phone = preg_replace('/[^\d+]/', '', ndc_text($in['phone'] ?? $u['phone'], 24)) ?? '';
	$city = ndc_text($in['city'] ?? $u['city'], 60);
	ndc_club_db()->prepare('UPDATE users SET phone = ?, city = ? WHERE id = ?')->execute([$phone, $city, $u['id']]);
	if (!empty($in['newPassword'])) {
		if (!password_verify((string) ($in['password'] ?? ''), $u['pass_hash'])) ndc_json(401, ['error' => 'Your current password is not correct.']);
		if (strlen((string) $in['newPassword']) < 8) ndc_json(422, ['error' => 'Choose a password of at least 8 characters.']);
		ndc_club_db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash((string) $in['newPassword'], PASSWORD_DEFAULT), $u['id']]);
	}
	ndc_json(200, ['ok' => true]);
}

/** The tester opens club.html?preview=CODE once; the code is kept in a cookie. */
function ndc_act_preview(array $in): void {
	$code = ndc_setting('preview_code');
	if ($code === '' || !hash_equals($code, (string) ($in['code'] ?? ''))) ndc_json(403, ['error' => 'This preview link is not valid.']);
	setcookie('ndc_preview', $code, ['expires' => time() + 90 * 86400, 'path' => '/', 'secure' => !getenv('NDC_TEST'), 'httponly' => true, 'samesite' => 'Lax']);
	ndc_json(200, ['ok' => true]);
}
