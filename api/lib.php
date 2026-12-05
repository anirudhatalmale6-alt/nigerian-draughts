<?php
/**
 * Shared helpers for the Naija Draft Club API (waiting list, feedback, stats).
 *
 * Settings live OUTSIDE the website folder (/home/<user>/ndc-private/config.php), so the database
 * password can never be downloaded. Locally, NDC_CONFIG points to a test config.
 */

declare(strict_types=1);

$ndcConfig = getenv('NDC_CONFIG') ?: dirname(__DIR__, 2) . '/ndc-private/config.php';
if (!is_file($ndcConfig)) {
	http_response_code(500);
	exit('Not configured');
}
require $ndcConfig; // defines NDC_DSN, NDC_DB_USER, NDC_DB_PASS, NDC_OWNER_EMAIL (comma-separated), NDC_MAIL_FROM, NDC_SALT

function ndc_db(): PDO {
	static $pdo = null;
	if ($pdo) {
		return $pdo;
	}
	$pdo = new PDO(NDC_DSN, NDC_DB_USER, NDC_DB_PASS, [
		PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
	]);
	$sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
	$id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
	$opts = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
	$pdo->exec("CREATE TABLE IF NOT EXISTS waitlist (
		id $id,
		name VARCHAR(80) NOT NULL,
		email VARCHAR(190) NOT NULL UNIQUE,
		whatsapp VARCHAR(24) NOT NULL DEFAULT '',
		city VARCHAR(60) NOT NULL DEFAULT '',
		created_at VARCHAR(20) NOT NULL,
		ip_hash CHAR(64) NOT NULL
	)$opts");
	$pdo->exec("CREATE TABLE IF NOT EXISTS feedback (
		id $id,
		name VARCHAR(80) NOT NULL DEFAULT '',
		email VARCHAR(190) NOT NULL DEFAULT '',
		message TEXT NOT NULL,
		context VARCHAR(255) NOT NULL DEFAULT '',
		created_at VARCHAR(20) NOT NULL,
		ip_hash CHAR(64) NOT NULL
	)$opts");
	$pdo->exec("CREATE TABLE IF NOT EXISTS hits (
		id $id,
		ip_hash CHAR(64) NOT NULL,
		action VARCHAR(20) NOT NULL,
		at INT NOT NULL
	)$opts");
	return $pdo;
}

function ndc_json(int $status, array $data, int $cacheSeconds = 0): void {
	http_response_code($status);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: ' . ($cacheSeconds > 0 ? "public, max-age=$cacheSeconds" : 'no-store'));
	echo json_encode($data, JSON_UNESCAPED_UNICODE);
	exit;
}

/** POSTed JSON body; anything else is refused. */
function ndc_input(): array {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		ndc_json(405, ['error' => 'POST only']);
	}
	$data = json_decode((string) file_get_contents('php://input'), true);
	if (!is_array($data)) {
		ndc_json(400, ['error' => 'Invalid request']);
	}
	// Honeypot: a hidden field real visitors never fill.
	if (!empty($data['website'])) {
		ndc_json(200, ['ok' => true]);
	}
	return $data;
}

/** One-line text: trimmed, control characters removed, length capped. */
function ndc_text($value, int $max): string {
	$value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value) ?? '';
	return mb_substr(trim($value), 0, $max);
}

function ndc_ip_hash(): string {
	return hash('sha256', NDC_SALT . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
}

/**
 * At most $max successful actions of this kind per address per hour. Only successes are counted
 * (ndc_record_hit), so a player correcting a typo is never locked out. The limit is generous because
 * many mobile users in Nigeria share one network address.
 */
function ndc_rate_limit(string $action, int $max): void {
	$db = ndc_db();
	$now = time();
	$db->prepare('DELETE FROM hits WHERE at < ?')->execute([$now - 86400]);
	$q = $db->prepare('SELECT COUNT(*) FROM hits WHERE ip_hash = ? AND action = ? AND at > ?');
	$q->execute([ndc_ip_hash(), $action, $now - 3600]);
	if ((int) $q->fetchColumn() >= $max) {
		ndc_json(429, ['error' => 'Too many attempts. Please try again later.']);
	}
}

function ndc_record_hit(string $action): void {
	ndc_db()->prepare('INSERT INTO hits (ip_hash, action, at) VALUES (?, ?, ?)')->execute([ndc_ip_hash(), $action, time()]);
}

function ndc_waiting_count(): int {
	return (int) ndc_db()->query('SELECT COUNT(*) FROM waitlist')->fetchColumn();
}

/** Plain-text notification to the club owner. Failure to send never loses the saved entry. */
function ndc_notify(string $subject, string $body, string $replyTo = ''): bool {
	if (getenv('NDC_TEST')) { file_put_contents(sys_get_temp_dir() . '/ndc-mail.log', "NOTIFY: $subject\n$body\n---\n", FILE_APPEND); return true; }
	// One message per recipient: a bad address must never stop the others from getting the notification.
	$sent = false;
	foreach (array_filter(array_map('trim', explode(',', NDC_OWNER_EMAIL))) as $to) {
		$sent = ndc_send_mail($to, $subject, $body, $replyTo) || $sent;
	}
	return $sent;
}

/* ---------- Sending email ----------
 * The website hosting refuses to send mail for domains whose mailboxes live at Namecheap Private Email
 * ("Your domain ... is not allowed in header From"). So, once the admin has entered a Private Email mailbox
 * (Admin > Switches & settings > Email sending), every email goes out through Private Email's own server,
 * signed in with that mailbox. The password is typed by the admin and never shown again. */

/** The mailbox used to send, or null when none is set (then PHP mail() is used). */
function ndc_smtp_config(): ?array {
	try {
		$rows = ndc_db()->query("SELECT k, v FROM settings WHERE k IN ('smtp_user', 'smtp_pass', 'smtp_host', 'smtp_port', 'smtp_secure')")->fetchAll(PDO::FETCH_KEY_PAIR);
	} catch (Throwable $e) { return null; }
	if (empty($rows['smtp_user']) || empty($rows['smtp_pass'])) return null;
	return ['user' => $rows['smtp_user'], 'pass' => $rows['smtp_pass'], 'host' => $rows['smtp_host'] ?? 'mail.privateemail.com',
		'port' => (int) ($rows['smtp_port'] ?? 465), 'secure' => $rows['smtp_secure'] ?? 'ssl'];
}

/** Sends one plain-text email through an SMTP server. Returns [ok, server's last answer or error]. */
function ndc_smtp_send(array $c, string $to, string $subject, string $body, string $replyTo = ''): array {
	$host = $c['host'] ?: 'mail.privateemail.com';
	$port = (int) ($c['port'] ?: 465);
	$secure = $c['secure'] ?: 'ssl';
	$ctx = stream_context_create(['ssl' => ['verify_peer' => $secure !== 'none-test', 'verify_peer_name' => $secure !== 'none-test']]);
	$fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
	if (!$fp) return [false, "Could not connect to $host:$port ($errstr)"];
	stream_set_timeout($fp, 20);
	$read = function () use ($fp) { $o = ''; while (($l = fgets($fp, 515)) !== false) { $o .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $o; };
	$cmd = function (?string $line, array $ok) use ($fp, $read) {
		if ($line !== null) fwrite($fp, $line . "\r\n");
		$r = $read();
		if (!in_array((int) substr($r, 0, 3), $ok, true)) throw new RuntimeException(trim($r) ?: 'no answer from the mail server');
		return $r;
	};
	$helo = defined('NDC_SITE') ? (parse_url(NDC_SITE, PHP_URL_HOST) ?: 'localhost') : 'localhost';
	try {
		$cmd(null, [220]);
		$ehlo = $cmd("EHLO $helo", [250]);
		if ($secure === 'tls') { $cmd('STARTTLS', [220]); stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT); $ehlo = $cmd("EHLO $helo", [250]); }
		// AUTH PLAIN (what mail apps use) when the server offers it, else AUTH LOGIN.
		if (preg_match('/^250[ -]AUTH\b[^\r\n]*\bPLAIN\b/mi', $ehlo)) {
			$cmd('AUTH PLAIN ' . base64_encode("\0" . $c['user'] . "\0" . $c['pass']), [235]);
		} else {
			$cmd('AUTH LOGIN', [334]);
			$cmd(base64_encode($c['user']), [334]);
			$cmd(base64_encode($c['pass']), [235]);
		}
		$cmd('MAIL FROM:<' . $c['user'] . '>', [250]);
		$cmd('RCPT TO:<' . $to . '>', [250, 251]);
		$cmd('DATA', [354]);
		$domain = substr(strrchr($c['user'], '@'), 1) ?: 'localhost';
		$head = [
			'Date: ' . date('r'),
			'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
			'From: Naija Draft Club <' . $c['user'] . '>',
			'To: <' . $to . '>',
			'Subject: ' . mb_encode_mimeheader(str_replace(["\r", "\n"], ' ', $subject), 'UTF-8'),
			'MIME-Version: 1.0',
			'Content-Type: text/plain; charset=UTF-8',
			'Content-Transfer-Encoding: 8bit',
		];
		if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $head[] = 'Reply-To: ' . $replyTo;
		$text = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r", "\n"], "\r\n", $body)); // dot-stuffing
		fwrite($fp, implode("\r\n", $head) . "\r\n\r\n" . $text . "\r\n.\r\n");
		$last = $cmd(null, [250]);
		@fwrite($fp, "QUIT\r\n");
		fclose($fp);
		return [true, trim($last)];
	} catch (Throwable $e) {
		@fwrite($fp, "QUIT\r\n"); @fclose($fp);
		return [false, $e->getMessage()];
	}
}

/** One email: through the Private Email mailbox when set, else through the hosting (PHP mail). */
function ndc_send_mail(string $to, string $subject, string $body, string $replyTo = ''): bool {
	$c = ndc_smtp_config();
	if ($c) return ndc_smtp_send($c, $to, $subject, $body, $replyTo)[0];
	$headers = ['From: Naija Draft Club <' . NDC_MAIL_FROM . '>', 'Content-Type: text/plain; charset=UTF-8'];
	if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: ' . $replyTo;
	return @mail($to, mb_encode_mimeheader(str_replace(["\r", "\n"], ' ', $subject), 'UTF-8'), $body, implode("\r\n", $headers), '-f' . NDC_MAIL_FROM);
}
