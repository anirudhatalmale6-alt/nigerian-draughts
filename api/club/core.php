<?php
/** Shared club helpers: settings, sessions, the current member, token balances. */

declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../schema.php';

const NDC_SCHEMA = '6';

const NDC_DEFAULT_SETTINGS = [
	'club_open' => '0',            // 0 = private test (only admins and people with the preview code)
	'preview_code' => '',
	'money_enabled' => '0',        // token sales, stakes and cash-out
	'paid_membership' => '0',      // 5,000 Naira yearly membership switched on
	'free_until' => '2027-06-30',
	'membership_ngn' => '5000',
	'token_ngn' => '500',
	'rake_pct' => '0',             // club fee on stakes (0 = the winner takes both stakes)
	'cashout_fee_pct' => '15',     // service charge when tokens are refunded (cash-out)
	'starter_tokens' => '3',
	'exec_points' => '1000',
	'points_win' => '3', 'points_draw' => '1', 'points_loss' => '0',
	'clock_sec' => '600',
	'bank_details' => '',
	'max_stake' => '50',
	'free_games_day' => '5',       // free live games (no stake) per player per day; 0 = unlimited. Games for tokens are always unlimited.
	'order_days' => '3',           // unpaid token/membership orders cancel themselves after this many days (0 = never)
	'mail_per_min' => '10',        // queued emails sent per cron run (the host runs the job every 5 minutes: ~120 emails/hour)
	'max_live_games' => '40',      // safety cap on live games at the same moment (free games wait when full; 0 = no cap)
];

function ndc_club_db(): PDO {
	static $ready = false;
	$pdo = ndc_db();
	if (!$ready) {
		try {
			$v = $pdo->query("SELECT v FROM settings WHERE k = 'schema'")->fetchColumn();
		} catch (PDOException $e) { $v = false; }
		if ($v !== NDC_SCHEMA) {
			ndc_migrate($pdo);
			ndc_set_setting('schema', NDC_SCHEMA);
		}
		$ready = true;
	}
	return $pdo;
}

$GLOBALS['ndc_settings'] = null;

function ndc_setting(string $k): string {
	if ($GLOBALS['ndc_settings'] === null) {
		$GLOBALS['ndc_settings'] = [];
		foreach (ndc_db()->query('SELECT k, v FROM settings') as $row) $GLOBALS['ndc_settings'][$row['k']] = $row['v'];
	}
	return $GLOBALS['ndc_settings'][$k] ?? (NDC_DEFAULT_SETTINGS[$k] ?? '');
}

function ndc_set_setting(string $k, string $v): void {
	$pdo = ndc_db();
	$pdo->prepare('DELETE FROM settings WHERE k = ?')->execute([$k]);
	$pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$k, $v]);
	if (is_array($GLOBALS['ndc_settings'])) $GLOBALS['ndc_settings'][$k] = $v;
}

function ndc_now_ms(): int { return (int) floor(microtime(true) * 1000); }

/** POST with the club header (a plain cross-site form cannot add it), JSON body. */
function ndc_club_post(): array {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_NDC'] ?? '') !== '1') {
		ndc_json(405, ['error' => 'Not allowed']);
	}
	$data = json_decode((string) file_get_contents('php://input'), true);
	return is_array($data) ? $data : [];
}

function ndc_session_cookie(string $token, int $expires): void {
	setcookie('ndc_s', $token, ['expires' => $expires, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']) || getenv('NDC_TEST'), 'httponly' => true, 'samesite' => 'Lax']);
}

/** Remembers the device and network an account uses, for the fraud check before cash-outs. Never blocks anything. */
function ndc_mark_user(int $userId): void {
	$dev = (string) ($_COOKIE['ndc_d'] ?? '');
	if (!preg_match('/^[a-f0-9]{32}$/', $dev)) {
		$dev = bin2hex(random_bytes(16));
		setcookie('ndc_d', $dev, ['expires' => time() + 5 * 365 * 86400, 'path' => '/', 'secure' => !getenv('NDC_TEST'), 'httponly' => true, 'samesite' => 'Lax']);
		$_COOKIE['ndc_d'] = $dev;
	}
	$db = ndc_club_db();
	foreach (['dev' => hash('sha256', NDC_SALT . '|d|' . $dev), 'net' => ndc_ip_hash()] as $kind => $val) {
		$up = $db->prepare('UPDATE user_marks SET last_at = ? WHERE user_id = ? AND kind = ? AND val = ?');
		$up->execute([time(), $userId, $kind, $val]);
		if ($up->rowCount() === 0) {
			try { $db->prepare('INSERT INTO user_marks (user_id, kind, val, first_at, last_at) VALUES (?, ?, ?, ?, ?)')->execute([$userId, $kind, $val, time(), time()]); } catch (PDOException $e) { /* same second */ }
		}
	}
}

function ndc_start_session(int $userId): void {
	ndc_mark_user($userId);
	$token = bin2hex(random_bytes(32));
	$exp = time() + 60 * 86400;
	ndc_club_db()->prepare('INSERT INTO sessions (user_id, token_hash, expires, created_at) VALUES (?, ?, ?, ?)')
		->execute([$userId, hash('sha256', $token), $exp, time()]);
	ndc_session_cookie($token, $exp);
	$_COOKIE['ndc_s'] = $token;
}

function ndc_end_session(): void {
	if (!empty($_COOKIE['ndc_s'])) {
		ndc_club_db()->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([hash('sha256', (string) $_COOKIE['ndc_s'])]);
	}
	ndc_session_cookie('', time() - 3600);
}

/** The signed-in member, or null. Also marks them as online. */
function ndc_user(): ?array {
	static $user = false;
	if ($user !== false) return $user;
	$user = null;
	$t = (string) ($_COOKIE['ndc_s'] ?? '');
	if (strlen($t) !== 64) return null;
	$q = ndc_club_db()->prepare('SELECT u.* FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ? AND s.expires > ?');
	$q->execute([hash('sha256', $t), time()]);
	$row = $q->fetch();
	if (!$row || $row['status'] !== 'active') return null;
	if ((int) $row['last_seen'] < time() - 1800) ndc_mark_user((int) $row['id']); // back after a break: note the device and network again
	if ((int) $row['last_seen'] < time() - 20) {
		ndc_db()->prepare('UPDATE users SET last_seen = ? WHERE id = ?')->execute([time(), $row['id']]);
		$row['last_seen'] = time();
	}
	return $user = $row;
}

function ndc_require_user(): array {
	$u = ndc_user();
	if (!$u) ndc_json(401, ['error' => 'Please log in.', 'login' => true]);
	if (ndc_setting('club_open') !== '1' && !ndc_is_staff($u) && !ndc_has_preview()) {
		ndc_json(403, ['error' => 'The club is not open yet. It opens very soon!', 'closed' => true]);
	}
	return $u;
}

function ndc_is_admin(?array $u): bool { return $u !== null && $u['role'] === 'admin'; }
function ndc_is_staff(?array $u): bool { return $u !== null && in_array($u['role'], ['admin', 'umpire'], true); }

function ndc_require_admin(): array {
	$u = ndc_user();
	if (!ndc_is_admin($u)) ndc_json(403, ['error' => 'Admins only.']);
	return $u;
}

/** During the private test, the preview code (sent by the admin) lets testers in. */
function ndc_has_preview(): bool {
	$code = ndc_setting('preview_code');
	return $code !== '' && hash_equals($code, (string) ($_COOKIE['ndc_preview'] ?? ''));
}

function ndc_balance(int $userId): int {
	$q = ndc_club_db()->prepare('SELECT COALESCE(SUM(delta), 0) FROM ledger WHERE user_id = ?');
	$q->execute([$userId]);
	return (int) $q->fetchColumn();
}

/** Free (bonus) tokens a member holds: welcome tokens and everything won with them. */
function ndc_bonus_balance(int $userId): int {
	$q = ndc_club_db()->prepare('SELECT COALESCE(SUM(delta), 0) FROM ledger WHERE user_id = ? AND bonus = 1');
	$q->execute([$userId]);
	return max(0, (int) $q->fetchColumn());
}

/**
 * Tokens a member may refund: only bought tokens and what they won with bought tokens. Free tokens keep
 * their "free" mark when they change hands in a game, so losing them on purpose to a friend gains nothing.
 */
function ndc_refundable(int $userId): int {
	return max(0, ndc_balance($userId) - ndc_bonus_balance($userId));
}

/** Takes tokens for a stake or an entry: free tokens are used first. Returns [free part, bought part]. */
function ndc_take(int $userId, int $amount, string $kind, string $ref, string $note): array {
	$free = min($amount, ndc_bonus_balance($userId));
	$paid = $amount - $free;
	if ($free > 0) ndc_ledger($userId, -$free, $kind, $ref, $note, 1);
	if ($paid > 0) ndc_ledger($userId, -$paid, $kind, $ref, $note, 0);
	return [$free, $paid];
}

/** Gives tokens with the given free part (the rest are refundable). */
function ndc_give(int $userId, int $amount, int $free, string $kind, string $ref, string $note): void {
	$free = max(0, min($amount, $free));
	if ($free > 0) ndc_ledger($userId, $free, $kind, $ref, $note, 1);
	if ($amount - $free > 0) ndc_ledger($userId, $amount - $free, $kind, $ref, $note, 0);
}

/** What each player put in for a game or tournament: [userId => [free, bought]]. */
function ndc_held(string $ref, string $kind): array {
	$q = ndc_club_db()->prepare('SELECT user_id, bonus, -SUM(delta) AS n FROM ledger WHERE ref = ? AND kind = ? AND user_id <> 0 GROUP BY user_id, bonus');
	$q->execute([$ref, $kind]);
	$out = [];
	foreach ($q->fetchAll() as $r) { $out[(int) $r['user_id']] = $out[(int) $r['user_id']] ?? [0, 0]; $out[(int) $r['user_id']][(int) $r['bonus'] ? 0 : 1] += (int) $r['n']; }
	return $out;
}

function ndc_ledger(int $userId, int $delta, string $kind, string $ref = '', string $note = '', int $bonus = 0): void {
	ndc_club_db()->prepare('INSERT INTO ledger (user_id, delta, bonus, kind, ref, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
		->execute([$userId, $delta, $bonus, $kind, $ref, mb_substr($note, 0, 255), time()]);
}

function ndc_member_active(array $u): bool {
	return $u['member_until'] !== '' && $u['member_until'] >= gmdate('Y-m-d');
}

function ndc_public_user(array $u): array {
	return ['id' => (int) $u['id'], 'name' => $u['name'], 'city' => $u['city'], 'points' => (int) $u['points'],
		'wins' => (int) $u['wins'], 'losses' => (int) $u['losses'], 'draws' => (int) $u['draws']];
}

/** Puts an email in the queue; the cron job sends a few per minute. */
function ndc_mail_queue(string $to, string $subject, string $body): void {
	ndc_club_db()->prepare('INSERT INTO mail_queue (to_email, subject, body, created_at) VALUES (?, ?, ?, ?)')->execute([$to, mb_substr($subject, 0, 200), $body, time()]);
}

/** Sends up to $max queued emails (oldest first). */
function ndc_mail_queue_send(int $max): int {
	$db = ndc_club_db();
	$q = $db->prepare('SELECT * FROM mail_queue WHERE sent_at = 0 ORDER BY id LIMIT ' . max(0, $max));
	$q->execute();
	$n = 0;
	foreach ($q->fetchAll() as $m) {
		// Claim first, so two cron runs never send the same email twice.
		$c = $db->prepare('UPDATE mail_queue SET sent_at = ? WHERE id = ? AND sent_at = 0');
		$c->execute([time(), $m['id']]);
		if ($c->rowCount() === 1 && ndc_mail_user($m['to_email'], $m['subject'], $m['body'])) $n++;
	}
	return $n;
}

function ndc_admin_emails(): array {
	$list = defined('NDC_ADMIN_EMAILS') ? NDC_ADMIN_EMAILS : '';
	return array_filter(array_map(fn($e) => strtolower(trim($e)), explode(',', $list)));
}

/** Plain-text email to one member (the host's mailer sends one recipient at a time). */
/** Replies to the club's emails go to a real mailbox (the sender address only sends). */
function ndc_reply_to(): string {
	if (defined('NDC_REPLY_TO') && NDC_REPLY_TO !== '') return NDC_REPLY_TO;
	return trim(explode(',', NDC_OWNER_EMAIL)[0]);
}

function ndc_mail_user(string $to, string $subject, string $body): bool {
	$headers = ['From: Naija Draft Club <' . NDC_MAIL_FROM . '>', 'Reply-To: ' . ndc_reply_to(), 'Content-Type: text/plain; charset=UTF-8'];
	if (getenv('NDC_TEST')) { file_put_contents(sys_get_temp_dir() . '/ndc-mail.log', "TO: $to\nSUBJECT: $subject\n$body\n---\n", FILE_APPEND); return true; }
	return @mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $body, implode("\r\n", $headers), '-f' . NDC_MAIL_FROM);
}

function ndc_site(): string { return defined('NDC_SITE') ? NDC_SITE : 'https://naijadraftclub.com'; }
