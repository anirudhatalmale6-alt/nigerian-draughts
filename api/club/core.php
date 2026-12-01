<?php
/** Shared club helpers: settings, sessions, the current member, token balances. */

declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../schema.php';

const NDC_SCHEMA = '1';

const NDC_DEFAULT_SETTINGS = [
	'club_open' => '0',            // 0 = private test (only admins and people with the preview code)
	'preview_code' => '',
	'money_enabled' => '0',        // token sales, stakes and cash-out
	'paid_membership' => '0',      // 5,000 Naira yearly membership switched on
	'free_until' => '2027-06-30',
	'membership_ngn' => '5000',
	'token_ngn' => '500',
	'rake_pct' => '15',
	'cashout_fee_pct' => '15',     // processing charge when tokens are refunded (cash-out)
	'starter_tokens' => '3',
	'exec_points' => '1000',
	'points_win' => '3', 'points_draw' => '1', 'points_loss' => '1',
	'clock_sec' => '600',
	'bank_details' => '',
	'max_stake' => '50',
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

function ndc_start_session(int $userId): void {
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

/**
 * Tokens a member may refund. The free welcome tokens can't be refunded: they are used first in games,
 * so free tokens still unused are held back. Tokens won or bought are refundable.
 */
function ndc_refundable(int $userId): int {
	$q = ndc_club_db()->prepare("SELECT kind, COALESCE(SUM(delta), 0) AS n FROM ledger WHERE user_id = ? GROUP BY kind");
	$q->execute([$userId]);
	$by = [];
	foreach ($q->fetchAll() as $r) $by[$r['kind']] = (int) $r['n'];
	$balance = array_sum($by);
	$spent = -(($by['stake'] ?? 0) + ($by['entry'] ?? 0)) - (($by['stake_back'] ?? 0) + ($by['entry_back'] ?? 0));
	$freeLeft = max(0, min($balance, ($by['starter'] ?? 0) - $spent));
	return max(0, $balance - $freeLeft);
}

function ndc_ledger(int $userId, int $delta, string $kind, string $ref = '', string $note = ''): void {
	ndc_club_db()->prepare('INSERT INTO ledger (user_id, delta, kind, ref, note, created_at) VALUES (?, ?, ?, ?, ?, ?)')
		->execute([$userId, $delta, $kind, $ref, mb_substr($note, 0, 255), time()]);
}

function ndc_member_active(array $u): bool {
	return $u['member_until'] !== '' && $u['member_until'] >= gmdate('Y-m-d');
}

function ndc_public_user(array $u): array {
	return ['id' => (int) $u['id'], 'name' => $u['name'], 'city' => $u['city'], 'points' => (int) $u['points'],
		'wins' => (int) $u['wins'], 'losses' => (int) $u['losses'], 'draws' => (int) $u['draws']];
}

function ndc_admin_emails(): array {
	$list = defined('NDC_ADMIN_EMAILS') ? NDC_ADMIN_EMAILS : '';
	return array_filter(array_map(fn($e) => strtolower(trim($e)), explode(',', $list)));
}

/** Plain-text email to one member (the host's mailer sends one recipient at a time). */
function ndc_mail_user(string $to, string $subject, string $body): bool {
	$headers = ['From: Naija Draft Club <' . NDC_MAIL_FROM . '>', 'Content-Type: text/plain; charset=UTF-8'];
	if (getenv('NDC_TEST')) { file_put_contents(sys_get_temp_dir() . '/ndc-mail.log', "TO: $to\nSUBJECT: $subject\n$body\n---\n", FILE_APPEND); return true; }
	return @mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $body, implode("\r\n", $headers), '-f' . NDC_MAIL_FROM);
}

function ndc_site(): string { return defined('NDC_SITE') ? NDC_SITE : 'https://naijadraftclub.com'; }
