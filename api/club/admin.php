<?php
/** Admin page data: members, approvals, settings, statistics, advert links. Plus anonymous tracking. */

declare(strict_types=1);

const NDC_EDITABLE_SETTINGS = ['club_open', 'preview_code', 'money_enabled', 'paid_membership', 'free_until', 'membership_ngn', 'token_ngn',
	'rake_pct', 'cashout_fee_pct', 'starter_tokens', 'exec_points', 'points_win', 'points_draw', 'points_loss', 'clock_sec', 'bank_details', 'max_stake', 'free_games_day', 'max_live_games', 'order_days'];

function ndc_act_admin_overview(): void {
	ndc_require_admin();
	$db = ndc_club_db();
	$one = fn($sql, $p = []) => (function () use ($db, $sql, $p) { $q = $db->prepare($sql); $q->execute($p); return (int) $q->fetchColumn(); })();
	$settings = [];
	foreach (NDC_EDITABLE_SETTINGS as $k) $settings[$k] = ndc_setting($k);
	ndc_json(200, [
		'counts' => [
			'members' => $one('SELECT COUNT(*) FROM users'), 'online' => $one('SELECT COUNT(*) FROM users WHERE last_seen > ?', [time() - 60]),
			'liveGames' => $one("SELECT COUNT(*) FROM games WHERE status = 'active'"), 'gamesToday' => $one('SELECT COUNT(*) FROM games WHERE created_at > ?', [strtotime('today UTC')]),
			'pendingPayments' => $one("SELECT COUNT(*) FROM purchases WHERE status = 'pending'"), 'pendingCashouts' => $one("SELECT COUNT(*) FROM cashouts WHERE status = 'pending'"),
			'clubTokens' => ndc_balance(0), 'waitlist' => $one('SELECT COUNT(*) FROM waitlist'),
		],
		'settings' => $settings,
	]);
}

function ndc_act_admin_members(): void {
	ndc_require_admin();
	$rows = ndc_club_db()->query('SELECT id, email, name, phone, city, role, status, member_until, points, wins, losses, draws, src, heard, last_seen, created_at FROM users ORDER BY id DESC LIMIT 1000')->fetchAll();
	foreach ($rows as &$r) $r['tokens'] = ndc_balance((int) $r['id']);
	ndc_json(200, ['members' => $rows]);
}

function ndc_act_admin_member(array $in): void {
	$admin = ndc_require_admin();
	$id = (int) ($in['id'] ?? 0);
	$db = ndc_club_db();
	if (isset($in['role']) && in_array($in['role'], ['member', 'umpire', 'admin'], true) && $id !== (int) $admin['id']) {
		$db->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$in['role'], $id]);
	}
	if (isset($in['status']) && in_array($in['status'], ['active', 'banned'], true) && $id !== (int) $admin['id']) {
		$db->prepare('UPDATE users SET status = ? WHERE id = ?')->execute([$in['status'], $id]);
		if ($in['status'] === 'banned') $db->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$id]);
	}
	if (isset($in['memberUntil']) && preg_match('/^(\d{4}-\d{2}-\d{2})?$/', (string) $in['memberUntil'])) {
		$db->prepare('UPDATE users SET member_until = ? WHERE id = ?')->execute([$in['memberUntil'], $id]);
	}
	if (!empty($in['tokens'])) {
		// Manual correction, always with a reason, visible in the member's history.
		ndc_ledger($id, (int) $in['tokens'], 'adjust', 'admin:' . $admin['id'], ndc_text($in['reason'] ?? 'Adjustment by the club', 255));
	}
	ndc_json(200, ['ok' => true]);
}

function ndc_act_admin_payments(): void {
	ndc_require_admin();
	$p = ndc_club_db()->query("SELECT p.*, u.name, u.email FROM purchases p JOIN users u ON u.id = p.user_id ORDER BY p.status = 'pending' DESC, p.id DESC LIMIT 300")->fetchAll();
	$c = ndc_club_db()->query("SELECT c.*, u.name, u.email FROM cashouts c JOIN users u ON u.id = c.user_id ORDER BY c.status = 'pending' DESC, c.id DESC LIMIT 300")->fetchAll();
	$t = ndc_club_db()->query('SELECT p.id, p.place, p.gross, p.tax_state, p.tax_federal, p.net, p.item, p.paid, t.name AS tournament, u.name, u.email, u.phone, u.city FROM t_payouts p JOIN tournaments t ON t.id = p.tournament_id JOIN users u ON u.id = p.user_id ORDER BY p.paid, p.id DESC LIMIT 200')->fetchAll();
	ndc_json(200, ['purchases' => $p, 'cashouts' => $c, 'prizes' => $t]);
}

/** Approve or reject a bank transfer (tokens or membership). Approving credits it once. */
function ndc_act_admin_purchase(array $in): void {
	$admin = ndc_require_admin();
	$db = ndc_club_db();
	$q = $db->prepare('SELECT p.*, u.email, u.name, u.member_until FROM purchases p JOIN users u ON u.id = p.user_id WHERE p.id = ?');
	$q->execute([(int) ($in['id'] ?? 0)]);
	$p = $q->fetch();
	if (!$p) ndc_json(404, ['error' => 'Not found.']);
	$approve = ($in['decision'] ?? '') === 'approve';
	$db->beginTransaction();
	$upd = $db->prepare("UPDATE purchases SET status = ?, decided_at = ?, decided_by = ?, note = ? WHERE id = ? AND status IN ('pending', 'expired')"); // expired: the money came late
	$upd->execute([$approve ? 'approved' : 'rejected', time(), $admin['id'], ndc_text($in['note'] ?? '', 255), $p['id']]);
	if ($upd->rowCount() !== 1) { $db->rollBack(); ndc_json(409, ['error' => 'Already decided.']); }
	if ($approve && $p['kind'] === 'tokens') {
		ndc_ledger((int) $p['user_id'], (int) $p['tokens'], 'purchase', $p['ref_code'], 'Bought ' . $p['tokens'] . ' tokens (' . $p['ref_code'] . ')');
	}
	if ($approve && $p['kind'] === 'membership') {
		$from = $p['member_until'] !== '' && $p['member_until'] > gmdate('Y-m-d') ? $p['member_until'] : gmdate('Y-m-d');
		$db->prepare('UPDATE users SET member_until = ? WHERE id = ?')->execute([gmdate('Y-m-d', strtotime("$from +1 year")), $p['user_id']]);
	}
	$db->commit();
	ndc_mail_user($p['email'], $approve ? 'Payment received - Naija Draft Club' : 'About your payment - Naija Draft Club',
		$approve ? "Hello {$p['name']},\n\nWe received your payment ({$p['ref_code']}). " . ($p['kind'] === 'tokens' ? "{$p['tokens']} tokens are now in your wallet." : 'Your membership is renewed for one year.') . "\n\nEnjoy your games!\nNaija Draft Club\n"
			: "Hello {$p['name']},\n\nWe could not match a bank transfer to your order {$p['ref_code']}." . (!empty($in['note']) ? "\nNote from the club: " . $in['note'] : '') . "\n\nPlease contact the club if you paid.\nNaija Draft Club\n");
	ndc_json(200, ['ok' => true]);
}

/** Mark a cash-out paid (after the bank transfer), or reject it (the tokens go back to the member). */
function ndc_act_admin_cashout(array $in): void {
	$admin = ndc_require_admin();
	$db = ndc_club_db();
	$q = $db->prepare('SELECT c.*, u.email, u.name FROM cashouts c JOIN users u ON u.id = c.user_id WHERE c.id = ?');
	$q->execute([(int) ($in['id'] ?? 0)]);
	$c = $q->fetch();
	if (!$c) ndc_json(404, ['error' => 'Not found.']);
	$paid = ($in['decision'] ?? '') === 'paid';
	$db->beginTransaction();
	$upd = $db->prepare("UPDATE cashouts SET status = ?, decided_at = ?, decided_by = ?, note = ? WHERE id = ? AND status = 'pending'");
	$upd->execute([$paid ? 'paid' : 'rejected', time(), $admin['id'], ndc_text($in['note'] ?? '', 255), $c['id']]);
	if ($upd->rowCount() !== 1) { $db->rollBack(); ndc_json(409, ['error' => 'Already decided.']); }
	if (!$paid) ndc_ledger((int) $c['user_id'], (int) $c['tokens'], 'cashout_back', "cashout:{$c['id']}", 'Cash-out #' . $c['id'] . ' not paid: tokens returned');
	$db->commit();
	ndc_mail_user($c['email'], $paid ? 'Your cash-out is paid - Naija Draft Club' : 'About your cash-out - Naija Draft Club',
		$paid ? "Hello {$c['name']},\n\nWe have paid " . number_format((int) $c['amount_ngn']) . " Naira to your account {$c['account_no']} ({$c['bank_name']}).\n\nNaija Draft Club\n"
			: "Hello {$c['name']},\n\nYour cash-out request #{$c['id']} was not paid and the {$c['tokens']} tokens are back in your wallet." . (!empty($in['note']) ? "\nNote from the club: " . $in['note'] : '') . "\n\nNaija Draft Club\n");
	ndc_json(200, ['ok' => true]);
}

/**
 * Fraud check for a member (or the member behind a cash-out request): where their tokens came from, who they
 * won them from, and warning signs of players working together (same phone/computer, same network, quick
 * resignations, new opponents who never bought tokens). It only informs the admin; nothing is blocked.
 */
function ndc_act_admin_review(array $in): void {
	ndc_require_admin();
	$db = ndc_club_db();
	$uid = (int) ($in['user'] ?? 0);
	if (!empty($in['cashout'])) {
		$q = $db->prepare('SELECT user_id FROM cashouts WHERE id = ?'); $q->execute([(int) $in['cashout']]);
		$uid = (int) $q->fetchColumn();
	}
	$q = $db->prepare('SELECT id, name, email, city, created_at FROM users WHERE id = ?'); $q->execute([$uid]);
	$u = $q->fetch();
	if (!$u) ndc_json(404, ['error' => 'Member not found.']);

	// Where the tokens came from.
	$q = $db->prepare('SELECT kind, bonus, COALESCE(SUM(delta), 0) AS n FROM ledger WHERE user_id = ? GROUP BY kind, bonus');
	$q->execute([$uid]);
	$t = ['bought' => 0, 'free' => 0, 'won' => 0, 'wonFree' => 0, 'cashedOut' => 0, 'adjust' => 0];
	foreach ($q->fetchAll() as $r) {
		$n = (int) $r['n'];
		if ($r['kind'] === 'purchase') $t['bought'] += $n;
		elseif ($r['kind'] === 'starter') $t['free'] += $n;
		elseif ($r['kind'] === 'win') $t[(int) $r['bonus'] ? 'wonFree' : 'won'] += $n;
		elseif ($r['kind'] === 'cashout' || $r['kind'] === 'cashout_back') $t['cashedOut'] -= $n;
		elseif ($r['kind'] === 'adjust') $t['adjust'] += $n;
	}
	$t['balance'] = ndc_balance($uid);
	$t['refundable'] = ndc_refundable($uid);

	// Accounts that used the same phone/computer or the same internet connection.
	$q = $db->prepare('SELECT m2.user_id, m2.kind, u.name FROM user_marks m1 JOIN user_marks m2 ON m2.kind = m1.kind AND m2.val = m1.val AND m2.user_id <> m1.user_id
		JOIN users u ON u.id = m2.user_id WHERE m1.user_id = ?');
	$q->execute([$uid]);
	$links = [];
	foreach ($q->fetchAll() as $r) {
		$id = (int) $r['user_id'];
		$links[$id] ??= ['id' => $id, 'name' => $r['name'], 'dev' => false, 'net' => false];
		$links[$id][$r['kind']] = true;
	}

	// Games, grouped by opponent.
	$q = $db->prepare("SELECT id, white, black, result, reason, ply, stake, created_at, finished_at, match_id FROM games
		WHERE status = 'finished' AND (white = ? OR black = ?) ORDER BY id DESC LIMIT 500");
	$q->execute([$uid, $uid]);
	$games = []; $opp = [];
	foreach ($q->fetchAll() as $g) {
		$mine = (int) $g['white'] === $uid ? 'w' : 'b';
		$oid = (int) ($mine === 'w' ? $g['black'] : $g['white']);
		$out = $g['result'] === 'draw' ? 'draw' : ($g['result'] === $mine ? 'win' : 'loss');
		// Quick = the loser gave up (resigned or let the clock run out) within the first 8 moves each.
		$quick = $out === 'win' && in_array($g['reason'], ['resign', 'time'], true) && (int) $g['ply'] < 16;
		$games[] = ['id' => (int) $g['id'], 'opp' => $oid, 'outcome' => $out, 'reason' => $g['reason'], 'moves' => (int) $g['ply'], 'stake' => (int) $g['stake'],
			'minutes' => round(max(0, (int) $g['finished_at'] - (int) $g['created_at']) / 60, 1), 'at' => (int) $g['finished_at'], 'quick' => $quick,
			'tournament' => (int) $g['match_id'] > 0];
		$opp[$oid] ??= ['id' => $oid, 'games' => 0, 'wins' => 0, 'losses' => 0, 'quickWins' => 0, 'tokensWon' => 0];
		$opp[$oid]['games']++;
		if ($out === 'win') { $opp[$oid]['wins']++; $opp[$oid]['tokensWon'] += (int) $g['stake']; if ($quick) $opp[$oid]['quickWins']++; }
		if ($out === 'loss') { $opp[$oid]['losses']++; $opp[$oid]['tokensWon'] -= (int) $g['stake']; }
	}
	$info = $db->prepare('SELECT name, created_at FROM users WHERE id = ?');
	$bought = $db->prepare("SELECT COALESCE(SUM(delta), 0) FROM ledger WHERE user_id = ? AND kind = 'purchase'");
	foreach ($opp as $oid => $o) {
		$info->execute([$oid]); $r = $info->fetch() ?: ['name' => '?', 'created_at' => 0];
		$bought->execute([$oid]);
		$opp[$oid] += ['name' => $r['name'], 'joined' => (int) $r['created_at'], 'bought' => (int) $bought->fetchColumn(),
			'sameDevice' => !empty($links[$oid]['dev']), 'sameNetwork' => !empty($links[$oid]['net'])];
	}
	foreach ($games as $i => $g) $games[$i]['oppName'] = $opp[$g['opp']]['name'];
	$opp = array_values($opp);
	usort($opp, fn($a, $b) => $b['tokensWon'] <=> $a['tokensWon']);

	// Warning signs.
	$flags = [];
	foreach ($opp as $o) {
		if ($o['sameDevice']) $flags[] = ['high', "Played {$o['name']} {$o['games']} time(s), and both accounts were used on the SAME phone or computer."];
		elseif ($o['sameNetwork'] && $o['tokensWon'] > 0) $flags[] = ['medium', "Won {$o['tokensWon']} tokens from {$o['name']}, who used the same internet connection (can be normal on mobile data or in the same house)."];
		if ($o['quickWins'] >= 2) $flags[] = ['high', "{$o['quickWins']} quick wins against {$o['name']}: the opponent resigned or let the clock run out within the first 8 moves."];
		if ($o['tokensWon'] > 0 && $o['bought'] === 0 && $o['games'] >= 2 && $o['losses'] === 0) $flags[] = ['medium', "Won every game against {$o['name']}, who never bought tokens."];
	}
	$played = array_flip(array_column($opp, 'id'));
	$otherDev = array_filter($links, fn($l) => $l['dev'] && !isset($played[$l['id']]));
	if ($otherDev) $flags[] = ['medium', 'Other accounts used on the same phone or computer: ' . implode(', ', array_column($otherDev, 'name')) . '.'];
	$fresh = array_filter($opp, fn($o) => $o['tokensWon'] > 0 && $o['bought'] === 0 && $o['joined'] > (int) $u['created_at']);
	if (count($fresh) >= 3) $flags[] = ['medium', 'Won tokens from ' . count($fresh) . ' players who joined after this member and never bought tokens.'];
	if ($t['won'] > 0 && $t['bought'] === 0) $flags[] = ['low', 'Never bought tokens: everything refundable was won from other players.'];
	$levels = array_column($flags, 0);
	$level = in_array('high', $levels, true) ? 'high' : (in_array('medium', $levels, true) ? 'medium' : ($levels ? 'low' : 'none'));

	ndc_json(200, ['member' => ['id' => (int) $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'city' => $u['city'], 'joined' => (int) $u['created_at']],
		'tokens' => $t, 'opponents' => array_slice($opp, 0, 50), 'games' => array_slice($games, 0, 100), 'flags' => $flags, 'level' => $level,
		'linked' => array_values($links)]);
}

/** The Private Email mailbox used to send the club's emails (the password is never sent back). */
function ndc_act_admin_mail(): void {
	ndc_require_admin();
	$c = ndc_smtp_config();
	ndc_json(200, ['user' => ndc_setting('smtp_user'), 'hasPass' => ndc_setting('smtp_pass') !== '', 'active' => $c !== null,
		'host' => ndc_setting('smtp_host') ?: 'mail.privateemail.com', 'port' => (int) (ndc_setting('smtp_port') ?: 465)]);
}

/** Saves the sending mailbox (password only if typed) and sends a test email to it; or clears it. */
function ndc_act_admin_mail_save(array $in): void {
	$admin = ndc_require_admin();
	if (!empty($in['clear'])) {
		foreach (['smtp_user', 'smtp_pass'] as $k) ndc_set_setting($k, '');
		ndc_json(200, ['ok' => true, 'message' => 'Removed. Emails go out the old way again.']);
	}
	$user = strtolower(trim((string) ($in['user'] ?? '')));
	if (!filter_var($user, FILTER_VALIDATE_EMAIL)) ndc_json(422, ['error' => 'Please type the full mailbox address, for example members@naijadraftclub.com.']);
	$pass = rtrim((string) ($in['pass'] ?? ''), "\r\n"); // a pasted password sometimes carries a line break
	if ($pass === '' && ndc_setting('smtp_pass') === '') ndc_json(422, ['error' => 'Please type the mailbox password.']);
	$host = trim((string) ($in['host'] ?? '')) ?: 'mail.privateemail.com';
	$port = (int) ($in['port'] ?? 0) ?: 465;
	$test = ['user' => $user, 'pass' => $pass !== '' ? $pass : ndc_setting('smtp_pass'), 'host' => $host, 'port' => $port, 'secure' => $port === 587 ? 'tls' : 'ssl'];
	// Test before saving: a wrong password never replaces a working one.
	[$ok, $info] = ndc_smtp_send($test, $user, 'Naija Draft Club: email sending works', "Hello,\n\nThis test was sent by Naija Draft Club through the mailbox $user.\nThe club's emails to players (welcome, password reset, payments, tournament) now go out through it.\n\nNaija Draft Club\n", '');
	if (!$ok) {
		// Only the length of what was received is shown (to the admin who typed it), never the password: it shows
		// when the browser filled in another saved password instead.
		$len = mb_strlen($test['pass']);
		ndc_json(422, ['error' => 'The mail server refused: ' . $info . ". We received a password of $len characters for $user" . ($pass === '' ? ' (the one saved before)' : '') . '. Please check the mailbox address and password (the same ones you use to log in to Private Email).']);
	}
	foreach (['smtp_user' => $user, 'smtp_pass' => $test['pass'], 'smtp_host' => $host, 'smtp_port' => (string) $port, 'smtp_secure' => $test['secure']] as $k => $v) ndc_set_setting($k, $v);
	ndc_json(200, ['ok' => true, 'message' => "Saved ✔ A test email was sent to $user. All club emails now go out through this mailbox."]);
}

function ndc_act_admin_settings(array $in): void {
	ndc_require_admin();
	foreach (NDC_EDITABLE_SETTINGS as $k) {
		if (!array_key_exists($k, $in)) continue;
		$v = trim((string) $in[$k]);
		if (in_array($k, ['club_open', 'money_enabled', 'paid_membership'], true)) $v = $v === '1' ? '1' : '0';
		elseif ($k === 'free_until') { if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) continue; }
		elseif (!in_array($k, ['bank_details', 'preview_code'], true)) $v = (string) max(0, (int) $v);
		ndc_set_setting($k, mb_substr($v, 0, 2000));
	}
	ndc_act_admin_overview();
}

/* ---------- Statistics and advert tracking ---------- */

/** Anonymous counts from the free game against the computer (no personal data). */
function ndc_act_track(array $in): void {
	$level = max(1, min(4, (int) ($in['level'] ?? 0)));
	$ev = (string) ($in['ev'] ?? '');
	$col = ['start' => 'started', 'win' => 'wins', 'loss' => 'losses', 'draw' => 'draws'][$ev] ?? null;
	if (!$col) ndc_json(200, ['ok' => true]);
	ndc_rate_limit('track', 300);
	ndc_record_hit('track');
	$db = ndc_club_db();
	$day = gmdate('Y-m-d');
	// First count of the day for this level creates the row (a second, simultaneous insert just fails on the key).
	try { $db->prepare('INSERT INTO cpu_stats (day, level) VALUES (?, ?)')->execute([$day, $level]); } catch (PDOException $e) { /* row exists */ }
	$extra = $col === 'started' ? '' : ', finished = finished + 1';
	$db->prepare("UPDATE cpu_stats SET $col = $col + 1$extra WHERE day = ? AND level = ?")->execute([$day, $level]);
	ndc_json(200, ['ok' => true]);
}

/** Counts a visit from an advert link (?src=code), once per browser per day. */
function ndc_act_visit(array $in): void {
	$src = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($in['src'] ?? ''))) ?? '';
	if ($src === '') ndc_json(200, ['ok' => true]);
	ndc_rate_limit('visit', 200);
	ndc_record_hit('visit');
	$db = ndc_club_db();
	$day = gmdate('Y-m-d');
	try { $db->prepare('INSERT INTO visits (day, src) VALUES (?, ?)')->execute([$day, $src]); } catch (PDOException $e) { /* row exists */ }
	$db->prepare('UPDATE visits SET n = n + 1 WHERE day = ? AND src = ?')->execute([$day, $src]);
	ndc_json(200, ['ok' => true]);
}

function ndc_act_admin_stats(): void {
	ndc_require_admin();
	$db = ndc_club_db();
	$since = gmdate('Y-m-d', strtotime('-30 days'));
	$q = $db->prepare('SELECT * FROM cpu_stats WHERE day >= ? ORDER BY day');
	$q->execute([$since]);
	$cpu = $q->fetchAll();
	$q = $db->prepare('SELECT * FROM visits WHERE day >= ? ORDER BY day');
	$q->execute([$since]);
	$visits = $q->fetchAll();
	$live = [];
	foreach ($db->query('SELECT created_at FROM games WHERE created_at > ' . strtotime('-30 days'))->fetchAll(PDO::FETCH_COLUMN) as $t) {
		$d = gmdate('Y-m-d', (int) $t); $live[$d] = ($live[$d] ?? 0) + 1;
	}
	$signups = [];
	foreach ($db->query('SELECT created_at FROM users WHERE created_at > ' . strtotime('-30 days'))->fetchAll(PDO::FETCH_COLUMN) as $t) {
		$d = gmdate('Y-m-d', (int) $t); $signups[$d] = ($signups[$d] ?? 0) + 1;
	}
	$bySrc = $db->query("SELECT src, COUNT(*) AS n FROM users GROUP BY src ORDER BY n DESC")->fetchAll();
	$byHeard = $db->query("SELECT heard, COUNT(*) AS n FROM users GROUP BY heard ORDER BY n DESC")->fetchAll();
	$campaigns = $db->query('SELECT * FROM campaigns ORDER BY id DESC')->fetchAll();
	ndc_json(200, ['cpu' => $cpu, 'visits' => $visits, 'liveGames' => $live, 'signups' => $signups, 'membersBySource' => $bySrc, 'membersByHeard' => $byHeard, 'campaigns' => $campaigns]);
}

function ndc_act_admin_campaign(array $in): void {
	ndc_require_admin();
	$name = ndc_text($in['name'] ?? '', 80);
	$code = preg_replace('/[^a-z0-9_-]/', '', strtolower(ndc_text($in['code'] ?? '', 30))) ?? '';
	if ($name === '' || $code === '') ndc_json(422, ['error' => 'Give the advert a name and a short code (letters and numbers).']);
	try {
		ndc_club_db()->prepare('INSERT INTO campaigns (code, name, created_at) VALUES (?, ?, ?)')->execute([$code, $name, time()]);
	} catch (PDOException $e) { ndc_json(409, ['error' => 'That code is already used.']); }
	ndc_json(200, ['ok' => true, 'link' => ndc_site() . '/?src=' . $code]);
}

/** "The club is open" email to everyone on the waiting list (once per address). */
function ndc_act_admin_launch_mail(): void {
	ndc_require_admin();
	@set_time_limit(300);
	$db = ndc_club_db();
	$sent = 0;
	foreach ($db->query('SELECT name, email FROM waitlist')->fetchAll() as $w) {
		$q = $db->prepare("SELECT 1 FROM mails WHERE to_email = ? AND kind = 'launch'");
		$q->execute([$w['email']]);
		if ($q->fetchColumn()) continue;
		if (ndc_mail_user($w['email'], 'Naija Draft Club is open: come and play!', "Hello {$w['name']},\n\nThe wait is over: Naija Draft Club is open! Create your free account and play members across Nigeria, live.\n\n" . ndc_site() . "/club.html\n\nSee you on the board,\nNaija Draft Club\n")) {
			$db->prepare("INSERT INTO mails (to_email, kind, sent_at) VALUES (?, 'launch', ?)")->execute([$w['email'], time()]);
			$sent++;
		}
	}
	ndc_json(200, ['sent' => $sent]);
}

function ndc_act_admin_games(): void {
	ndc_require_admin();
	$rows = ndc_club_db()->query('SELECT id, white, black, status, result, reason, stake, room, match_id, created_at, finished_at FROM games ORDER BY id DESC LIMIT 200')->fetchAll();
	$ids = [];
	foreach ($rows as $r) { $ids[] = $r['white']; $ids[] = $r['black']; }
	$names = ndc_names($ids);
	foreach ($rows as &$r) { $r['whiteName'] = $names[(int) $r['white']]['name'] ?? '?'; $r['blackName'] = $names[(int) $r['black']]['name'] ?? '?'; }
	ndc_json(200, ['games' => $rows]);
}
