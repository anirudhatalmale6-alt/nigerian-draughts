<?php
/** Knockout tournaments, umpires, prizes with state and federal tax withheld. */

declare(strict_types=1);

require_once __DIR__ . '/game.php';

function ndc_tournament(int $id): ?array {
	$q = ndc_club_db()->prepare('SELECT * FROM tournaments WHERE id = ?');
	$q->execute([$id]);
	return $q->fetch() ?: null;
}

function ndc_t_public(array $t): array {
	return ['id' => (int) $t['id'], 'name' => $t['name'], 'startsAt' => $t['starts_at'], 'status' => $t['status'], 'round' => (int) $t['round'],
		'prizes' => [(int) $t['prize_1'], (int) $t['prize_2'], (int) $t['prize_3']], 'items' => [$t['prize_1_item'], $t['prize_2_item'], $t['prize_3_item']], 'entryTokens' => (int) $t['entry_tokens'],
		'maxPlayers' => (int) $t['max_players'], 'room' => $t['room'], 'taxState' => (float) $t['tax_state'], 'taxFederal' => (float) $t['tax_federal'],
		'regClose' => ($c = ndc_t_time($t['reg_close'])) ? ['at' => $c, 'label' => ndc_t_label($c)] : null,
		'schedule' => ($rt = ndc_t_round_times($t)),
		'scheduleText' => $t['schedule'], 'regCloseText' => $t['reg_close'],
		'postponeTo' => $t['postpone_to']]
		// The minimum of club members and the member count are management information: admins only.
		+ (ndc_is_admin(ndc_user()) ? ['minMembers' => (int) $t['min_members'], 'members' => (int) $t['min_members'] > 0 ? ndc_t_members() : null] : []);
}

function ndc_act_tournaments(): void {
	ndc_t_tick();
	$db = ndc_club_db();
	$rows = $db->query('SELECT * FROM tournaments ORDER BY id DESC LIMIT 30')->fetchAll();
	$u = ndc_user();
	$out = [];
	foreach ($rows as $t) {
		$n = $db->prepare('SELECT COUNT(*) FROM t_players WHERE tournament_id = ?');
		$n->execute([$t['id']]);
		$in = false;
		if ($u) { $q = $db->prepare('SELECT 1 FROM t_players WHERE tournament_id = ? AND user_id = ?'); $q->execute([$t['id'], $u['id']]); $in = (bool) $q->fetchColumn(); }
		$out[] = ndc_t_public($t) + ['players' => (int) $n->fetchColumn(), 'joined' => $in];
	}
	ndc_json(200, ['tournaments' => $out]);
}

/** Full bracket, players and winners (public). */
function ndc_act_tournament(array $in): void {
	ndc_t_tick();
	$t = ndc_tournament((int) ($in['id'] ?? $_GET['id'] ?? 0));
	if (!$t) ndc_json(404, ['error' => 'Tournament not found.']);
	$db = ndc_club_db();
	$p = $db->prepare('SELECT user_id FROM t_players WHERE tournament_id = ? ORDER BY seed, id');
	$p->execute([$t['id']]);
	$pids = array_map('intval', $p->fetchAll(PDO::FETCH_COLUMN));
	$m = $db->prepare('SELECT * FROM t_matches WHERE tournament_id = ? ORDER BY round, slot');
	$m->execute([$t['id']]);
	$matches = $m->fetchAll();
	$ids = $pids;
	foreach ($matches as $x) { $ids[] = $x['p1']; $ids[] = $x['p2']; $ids[] = $x['umpire_id']; }
	$names = ndc_names($ids);
	$w = $db->prepare('SELECT user_id, place, gross, tax_state, tax_federal, net, item, paid FROM t_payouts WHERE tournament_id = ? ORDER BY place');
	$w->execute([$t['id']]);
	$u = ndc_user();
	$winners = array_map(function ($r) use ($names, $u) {
		$row = ['place' => (int) $r['place'], 'player' => $names[(int) $r['user_id']] ?? null, 'prize' => (int) $r['gross'], 'item' => $r['item']];
		if (ndc_is_admin($u) || ($u && (int) $u['id'] === (int) $r['user_id'])) $row += ['taxState' => (int) $r['tax_state'], 'taxFederal' => (int) $r['tax_federal'], 'net' => (int) $r['net'], 'paid' => (bool) $r['paid']];
		return $row;
	}, $w->fetchAll());
	ndc_json(200, ['tournament' => ndc_t_public($t), 'players' => array_values(array_filter(array_map(fn($i) => $names[$i] ?? null, $pids))),
		'matches' => array_map(fn($x) => ['id' => (int) $x['id'], 'round' => (int) $x['round'], 'slot' => (int) $x['slot'],
			'p1' => $names[(int) $x['p1']] ?? null, 'p2' => $names[(int) $x['p2']] ?? null, 'winner' => (int) $x['winner'], 'game' => (int) $x['game_id'],
			'status' => $x['status'], 'umpire' => $names[(int) $x['umpire_id']]['name'] ?? null], $matches),
		'winners' => $winners]);
}

function ndc_act_t_join(array $in): void {
	$u = ndc_require_user();
	if (!ndc_member_active($u)) ndc_json(403, ['error' => 'Tournaments are for members. Please renew your membership first.']);
	$t = ndc_tournament((int) ($in['id'] ?? 0));
	if (!$t || $t['status'] !== 'registration') ndc_json(409, ['error' => 'Registration for this tournament is closed.']);
	if (!ndc_room_ok($u, $t['room'])) ndc_json(403, ['error' => 'This is an Executive tournament (' . ndc_setting('exec_points') . ' points and up).']);
	$db = ndc_club_db();
	$n = $db->prepare('SELECT COUNT(*) FROM t_players WHERE tournament_id = ?');
	$n->execute([$t['id']]);
	if ((int) $n->fetchColumn() >= (int) $t['max_players']) ndc_json(409, ['error' => 'This tournament is full.']);
	$q = $db->prepare('SELECT 1 FROM t_players WHERE tournament_id = ? AND user_id = ?');
	$q->execute([$t['id'], $u['id']]);
	if ($q->fetchColumn()) ndc_json(200, ['ok' => true]);
	$fee = (int) $t['entry_tokens'];
	$db->beginTransaction();
	if ($fee > 0) {
		if (ndc_setting('money_enabled') !== '1') { $db->rollBack(); ndc_json(422, ['error' => 'Token entries are not switched on yet.']); }
		if (ndc_balance((int) $u['id']) < $fee) { $db->rollBack(); ndc_json(422, ['error' => "You need $fee tokens to enter."]); }
		ndc_take((int) $u['id'], $fee, 'entry', "t:{$t['id']}:u{$u['id']}", 'Entry: ' . $t['name']);
		ndc_ledger(0, $fee, 'entry', "t:{$t['id']}", 'Entry from ' . $u['name']);
	}
	$db->prepare('INSERT INTO t_players (tournament_id, user_id, created_at) VALUES (?, ?, ?)')->execute([$t['id'], $u['id'], time()]);
	$db->commit();
	ndc_json(200, ['ok' => true]);
}

function ndc_act_t_leave(array $in): void {
	$u = ndc_require_user();
	$t = ndc_tournament((int) ($in['id'] ?? 0));
	if (!$t || !in_array($t['status'], ['registration', 'postponed'], true)) ndc_json(409, ['error' => 'The tournament has started.']);
	$db = ndc_club_db();
	$del = $db->prepare('DELETE FROM t_players WHERE tournament_id = ? AND user_id = ?');
	$del->execute([$t['id'], $u['id']]);
	if ($del->rowCount() && (int) $t['entry_tokens'] > 0) {
		$held = ndc_held("t:{$t['id']}:u{$u['id']}", 'entry')[(int) $u['id']] ?? [0, (int) $t['entry_tokens']];
		ndc_give((int) $u['id'], (int) $t['entry_tokens'], $held[0], 'entry_back', "t:{$t['id']}:u{$u['id']}", 'Entry refunded: ' . $t['name']);
		ndc_ledger(0, -(int) $t['entry_tokens'], 'entry_back', "t:{$t['id']}", 'Entry refunded to ' . $u['name']);
	}
	ndc_json(200, ['ok' => true]);
}

/* ---------- Admin: create, start, umpires, results, payouts ---------- */

function ndc_act_t_save(array $in): void {
	ndc_require_admin();
	$name = ndc_text($in['name'] ?? '', 80);
	if (mb_strlen($name) < 3) ndc_json(422, ['error' => 'Give the tournament a name.']);
	$f = [
		$name, ndc_text($in['startsAt'] ?? '', 20), max(0, (int) ($in['prize1'] ?? 0)), max(0, (int) ($in['prize2'] ?? 0)), max(0, (int) ($in['prize3'] ?? 0)),
		min(100, max(0, (float) ($in['taxState'] ?? 0))), min(100, max(0, (float) ($in['taxFederal'] ?? 0))), max(0, (int) ($in['entryTokens'] ?? 0)),
		min(256, max(2, (int) ($in['maxPlayers'] ?? 32))), max(60, (int) ($in['clockSec'] ?? 600)), ($in['room'] ?? '') === 'executive' ? 'executive' : 'open',
		ndc_text($in['prize1Item'] ?? '', 80), ndc_text($in['prize2Item'] ?? '', 80), ndc_text($in['prize3Item'] ?? '', 80),
		ndc_t_time(trim((string) ($in['regClose'] ?? ''))) ? trim((string) $in['regClose']) : '',
		max(0, (int) ($in['minMembers'] ?? 0)), ndc_text($in['postponeTo'] ?? '', 40),
		implode("\n", array_map(fn($ts) => (new DateTime('@' . $ts))->setTimezone(new DateTimeZone('Africa/Lagos'))->format('Y-m-d H:i'), ndc_t_schedule(['schedule' => (string) ($in['schedule'] ?? '')]))),
	];
	if (trim((string) ($in['schedule'] ?? '')) !== '' && $f[17] === '') ndc_json(422, ['error' => 'Round times must look like 2026-12-12 20:00 (one per line).']);
	$db = ndc_club_db();
	if (!empty($in['id'])) {
		$t = ndc_tournament((int) $in['id']);
		if (!$t) ndc_json(404, ['error' => 'Not found.']);
		$db->prepare('UPDATE tournaments SET name = ?, starts_at = ?, prize_1 = ?, prize_2 = ?, prize_3 = ?, tax_state = ?, tax_federal = ?, entry_tokens = ?, max_players = ?, clock_sec = ?, room = ?, prize_1_item = ?, prize_2_item = ?, prize_3_item = ?, reg_close = ?, min_members = ?, postpone_to = ?, schedule = ? WHERE id = ?')
			->execute(array_merge($f, [$t['id']]));
		ndc_json(200, ['id' => (int) $t['id']]);
	}
	$db->prepare('INSERT INTO tournaments (name, starts_at, prize_1, prize_2, prize_3, tax_state, tax_federal, entry_tokens, max_players, clock_sec, room, prize_1_item, prize_2_item, prize_3_item, reg_close, min_members, postpone_to, schedule, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
		->execute(array_merge($f, [time()]));
	ndc_json(200, ['id' => (int) $db->lastInsertId()]);
}

/** Changes only the registration close and the round times (Nigerian time). */
function ndc_act_t_schedule(array $in): void {
	ndc_require_admin();
	$t = ndc_tournament((int) ($in['id'] ?? 0));
	if (!$t) ndc_json(404, ['error' => 'Not found.']);
	$close = trim((string) ($in['regClose'] ?? ''));
	if ($close !== '' && !ndc_t_time($close)) ndc_json(422, ['error' => 'Registration close must look like 2026-12-11 20:00.']);
	$lines = array_filter(array_map('trim', preg_split('/[\r\n]+/', (string) ($in['schedule'] ?? ''))));
	foreach ($lines as $l) if (!ndc_t_time($l)) ndc_json(422, ['error' => "\"$l\" is not a time like 2026-12-12 20:00."]);
	$db = ndc_club_db();
	$db->prepare('UPDATE tournaments SET reg_close = ?, schedule = ? WHERE id = ?')->execute([$close, implode("\n", $lines), $t['id']]);
	if (array_key_exists('minMembers', $in)) $db->prepare('UPDATE tournaments SET min_members = ?, postpone_to = ? WHERE id = ?')->execute([max(0, (int) $in['minMembers']), ndc_text($in['postponeTo'] ?? '', 40), $t['id']]);
	// A postponed tournament with a new (future) close date takes registrations again; the players already in stay in.
	if ($t['status'] === 'postponed' && $close !== '' && ndc_t_time($close) > time()) $db->prepare("UPDATE tournaments SET status = 'registration' WHERE id = ?")->execute([$t['id']]);
	ndc_t_tick();
	ndc_json(200, ['ok' => true]);
}

/** Starts the tournament: seeds by points (best players get the byes) and opens round 1. */
function ndc_act_t_start(array $in): void {
	ndc_require_admin();
	$t = ndc_tournament((int) ($in['id'] ?? 0));
	if (!$t || $t['status'] !== 'registration') ndc_json(409, ['error' => 'This tournament has already started.']);
	$err = ndc_t_start_now($t);
	if ($err) ndc_json(422, ['error' => $err]);
	ndc_json(200, ['ok' => true]);
}

/** Closes registration and draws the bracket. Round 1 starts now, or at its scheduled time. Returns an error message or null. */
function ndc_t_start_now(array $t): ?string {
	$db = ndc_club_db();
	$q = $db->prepare('SELECT p.id, p.user_id FROM t_players p JOIN users u ON u.id = p.user_id WHERE p.tournament_id = ? ORDER BY u.points DESC, p.id');
	$q->execute([$t['id']]);
	$players = $q->fetchAll();
	if (count($players) < 2) return 'At least 2 players are needed.';
	$size = 1;
	while ($size < count($players)) $size *= 2;
	// Standard seeding order (1 v 8, 4 v 5, 2 v 7, 3 v 6 ...): top seeds meet byes first.
	$order = [1];
	while (count($order) < $size) {
		$n = count($order) * 2 + 1;
		$next = [];
		foreach ($order as $s) { $next[] = $s; $next[] = $n - $s; }
		$order = $next;
	}
	$bySeed = [];
	foreach ($players as $i => $p) $bySeed[$i + 1] = (int) $p['user_id'];
	$db->beginTransaction();
	// Claim the start, so a second request (or the cron job) can never draw the bracket twice.
	$claim = $db->prepare("UPDATE tournaments SET status = 'running', round = 1 WHERE id = ? AND status = 'registration'");
	$claim->execute([$t['id']]);
	if ($claim->rowCount() !== 1) { $db->rollBack(); return 'This tournament has already started.'; }
	foreach ($players as $i => $p) $db->prepare('UPDATE t_players SET seed = ? WHERE id = ?')->execute([$i + 1, $p['id']]);
	for ($slot = 0; $slot < $size / 2; $slot++) {
		$a = $bySeed[$order[2 * $slot]] ?? 0;
		$b = $bySeed[$order[2 * $slot + 1]] ?? 0;
		$db->prepare('INSERT INTO t_matches (tournament_id, round, slot, p1, p2) VALUES (?, 1, ?, ?, ?)')->execute([$t['id'], $slot, $a, $b]);
	}
	$db->commit();
	ndc_t_open_round((int) $t['id'], 1);
	return null;
}

/** The time of each round to show players: the planned list before the draw, the real rounds after it. */
function ndc_t_round_times(array $t): array {
	$s = ndc_t_schedule($t);
	if (!$s) return [];
	$rounds = ndc_t_rounds($t) ?? count($s);
	$out = [];
	for ($r = 1; $r <= $rounds; $r++) { $at = ndc_t_round_time($t, $r); if ($at) $out[] = ['round' => $r, 'at' => $at, 'label' => ndc_t_label($at)]; }
	return $out;
}

/* ---------- Schedule (multi-day tournaments): times are Nigerian time, "YYYY-MM-DD HH:MM" ---------- */

function ndc_t_time(string $s): ?int {
	if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $s)) return null;
	$d = DateTime::createFromFormat('Y-m-d H:i', $s, new DateTimeZone('Africa/Lagos'));
	return $d ? $d->getTimestamp() : null;
}

function ndc_t_label(int $ts): string {
	return (new DateTime('@' . $ts))->setTimezone(new DateTimeZone('Africa/Lagos'))->format('D j M, g:ia');
}

/** Round start times: one line per round. Rounds without a time start as soon as the previous round ends. */
function ndc_t_schedule(array $t): array {
	$out = [];
	foreach (preg_split('/[\r\n,]+/', (string) $t['schedule']) as $line) { $ts = ndc_t_time(trim($line)); if ($ts) $out[] = $ts; }
	return $out;
}

/** Number of rounds once the draw is made (null before). */
function ndc_t_rounds(array $t): ?int {
	if (in_array($t['status'], ['registration', 'postponed'], true)) return null;
	$q = ndc_club_db()->prepare('SELECT COUNT(*) FROM t_matches WHERE tournament_id = ? AND round = 1 AND slot < 1000');
	$q->execute([$t['id']]);
	$n = (int) $q->fetchColumn();
	return $n > 0 ? (int) round(log($n * 2, 2)) : null;
}

/**
 * Start time of a round. Round 1 always uses the first time and the final always the last one; with
 * fewer players (fewer rounds) the unused dates in the middle are skipped. With more rounds than
 * times, the extra early rounds follow each other on the first day.
 */
function ndc_t_round_time(array $t, int $round): ?int {
	$s = ndc_t_schedule($t);
	$n = count($s);
	if (!$n) return null;
	$rounds = ndc_t_rounds($t);
	if ($rounds === null) return $s[$round - 1] ?? null;
	if ($rounds <= $n) return $round === 1 ? $s[0] : ($s[$n - $rounds + $round - 1] ?? null);
	return $s[max(0, $round - 1 - ($rounds - $n))];
}

/** Club members counted for a tournament's minimum (active accounts). */
function ndc_t_members(): int {
	return (int) ndc_club_db()->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn();
}

/** Not enough club members at the close: postpone (registrations kept), tell the players and the admin. */
function ndc_t_postpone(array $t): void {
	$db = ndc_club_db();
	$claim = $db->prepare("UPDATE tournaments SET status = 'postponed' WHERE id = ? AND status = 'registration'");
	$claim->execute([$t['id']]);
	if ($claim->rowCount() !== 1) return;
	$to = $t['postpone_to'] !== '' ? $t['postpone_to'] : 'a later date';
	$q = $db->prepare('SELECT u.name, u.email FROM t_players p JOIN users u ON u.id = p.user_id WHERE p.tournament_id = ?');
	$q->execute([$t['id']]);
	foreach ($q->fetchAll() as $u) {
		ndc_mail_queue($u['email'], "{$t['name']} is moved to $to", "Hello {$u['name']},\n\nThe {$t['name']} is moved to $to, so that even more players can take part.\n\nYour registration is kept: you don't need to do anything. We will email you the new dates.\n\nMeanwhile, keep practising and playing members at:\n" . ndc_site() . "/club.html#play\n\nNaija Draft Club\n");
	}
	ndc_notify("Tournament postponed: {$t['name']}", "The tournament \"{$t['name']}\" needed " . $t['min_members'] . " club members by the close of registration and the club has " . ndc_t_members() . ".\nIt is now postponed to $to. The registered players were told by email and keep their place.\nSet the new dates in Admin > Tournaments > Manage: " . ndc_site() . "/admin.html\n");
}

/** Opens rounds whose time has come and starts tournaments whose registration has closed. Runs from the cron job and from page loads. */
function ndc_t_tick(): void {
	$db = ndc_club_db();
	$rows = $db->query("SELECT * FROM tournaments WHERE status = 'running' OR (status = 'registration' AND reg_close <> '')")->fetchAll();
	foreach ($rows as $t) {
		if ($t['status'] === 'registration') {
			$close = ndc_t_time($t['reg_close']);
			if ($close && time() >= $close) {
				if ((int) $t['min_members'] > 0 && ndc_t_members() < (int) $t['min_members']) ndc_t_postpone($t);
				else ndc_t_start_now($t);
			}
			continue;
		}
		$at = ndc_t_round_time($t, (int) $t['round']);
		if ($at && time() >= $at) {
			$q = $db->prepare("SELECT COUNT(*) FROM t_matches WHERE tournament_id = ? AND round = ? AND status = 'pending'");
			$q->execute([$t['id'], $t['round']]);
			if ((int) $q->fetchColumn() > 0) ndc_t_open_round((int) $t['id'], (int) $t['round']);
		}
	}
}

/** Tells each player of a scheduled round who they play and when (queued emails, once per match). */
function ndc_t_notify_round(array $t, int $round, int $at): void {
	$db = ndc_club_db();
	$q = $db->prepare('SELECT * FROM t_matches WHERE tournament_id = ? AND round = ? AND notified = 0');
	$q->execute([$t['id'], $round]);
	$matches = $q->fetchAll();
	if (!$matches) return;
	$ids = [];
	foreach ($matches as $m) { $ids[] = $m['p1']; $ids[] = $m['p2']; }
	$u = $db->query('SELECT id, name, email FROM users WHERE id IN (' . implode(',', array_map('intval', array_merge([0], $ids))) . ')')->fetchAll();
	$users = array_column($u, null, 'id');
	$when = ndc_t_label($at) . ' (Nigerian time)';
	$link = ndc_site() . '/club.html#t=' . $t['id'];
	foreach ($matches as $m) {
		$db->prepare('UPDATE t_matches SET notified = 1 WHERE id = ?')->execute([$m['id']]);
		$what = (int) $m['slot'] >= 1000 ? 'the match for 3rd place' : "round $round";
		foreach ([[(int) $m['p1'], (int) $m['p2']], [(int) $m['p2'], (int) $m['p1']]] as [$me, $opp]) {
			if (!$me || empty($users[$me])) continue;
			$name = $users[$me]['name'];
			$body = $opp && !empty($users[$opp])
				? "Hello $name,\n\n{$t['name']}: you play {$users[$opp]['name']} in $what on $when.\n\nBe online a few minutes before at:\n" . ndc_site() . "/club.html\nYour game opens by itself at that time. If you are not there, your clock runs and you lose the match.\n\nThe bracket: $link\n\nGood luck!\nNaija Draft Club\n"
				: "Hello $name,\n\n{$t['name']}: you have no opponent in $what, so you go straight through to the next round. We'll email you your next match.\n\nThe bracket: $link\n\nNaija Draft Club\n";
			ndc_mail_queue($users[$me]['email'], "{$t['name']}: your match on " . ndc_t_label($at), $body);
		}
	}
}

function ndc_t_open_round(int $tid, int $round): void {
	$t = ndc_tournament($tid);
	$db = ndc_club_db();
	$at = ndc_t_round_time($t, $round);
	if ($at && time() < $at) {
		// Scheduled round: tell the players now, start the games at the time (cron job / next page load).
		ndc_t_notify_round($t, $round, $at);
		return;
	}
	$q = $db->prepare("SELECT * FROM t_matches WHERE tournament_id = ? AND round = ? AND status = 'pending'");
	$q->execute([$tid, $round]);
	foreach ($q->fetchAll() as $m) {
		// Claim the match, so two requests opening the round at the same moment never create two games.
		$claim = $db->prepare("UPDATE t_matches SET status = 'opening' WHERE id = ? AND status = 'pending'");
		$claim->execute([$m['id']]);
		if ($claim->rowCount() !== 1) continue;
		if ($m['p1'] && $m['p2']) {
			[$w, $b] = random_int(0, 1) ? [(int) $m['p1'], (int) $m['p2']] : [(int) $m['p2'], (int) $m['p1']];
			$gid = ndc_create_game($w, $b, (int) $t['clock_sec'], 0, $t['room'], (int) $m['id']);
			$db->prepare("UPDATE t_matches SET game_id = ?, status = 'playing' WHERE id = ?")->execute([$gid, $m['id']]);
		} else {
			$winner = (int) ($m['p1'] ?: $m['p2']);
			$db->prepare("UPDATE t_matches SET winner = ?, status = 'done', confirmed = 1 WHERE id = ?")->execute([$winner, $m['id']]);
		}
	}
	ndc_t_advance($tid);
}

/** Called when a tournament game ends. A draw is replayed with colours swapped (a knockout needs a winner). */
function ndc_match_game_over(int $matchId, int $winnerId, string $result): void {
	$db = ndc_club_db();
	$q = $db->prepare('SELECT * FROM t_matches WHERE id = ?');
	$q->execute([$matchId]);
	$m = $q->fetch();
	if (!$m || $m['status'] === 'done') return;
	$t = ndc_tournament((int) $m['tournament_id']);
	if ($result === 'draw') {
		$g = ndc_game_row((int) $m['game_id']);
		$gid = ndc_create_game((int) $g['black'], (int) $g['white'], (int) $t['clock_sec'], 0, $t['room'], $matchId);
		$db->prepare('UPDATE t_matches SET game_id = ? WHERE id = ?')->execute([$gid, $matchId]);
		return;
	}
	if ((int) $m['umpire_id']) {
		// The umpire watches and confirms the result before the winner goes through.
		$db->prepare("UPDATE t_matches SET winner = ?, status = 'awaiting' WHERE id = ?")->execute([$winnerId, $matchId]);
		return;
	}
	$db->prepare("UPDATE t_matches SET winner = ?, status = 'done', confirmed = 1 WHERE id = ?")->execute([$winnerId, $matchId]);
	ndc_t_advance((int) $m['tournament_id']);
}

/** When a round is complete: build the next round, or finish the tournament and record the prizes. */
function ndc_t_advance(int $tid): void {
	$t = ndc_tournament($tid);
	if (!$t || $t['status'] !== 'running') return;
	$db = ndc_club_db();
	$round = (int) $t['round'];
	$q = $db->prepare('SELECT * FROM t_matches WHERE tournament_id = ? AND round = ? ORDER BY slot');
	$q->execute([$tid, $round]);
	$matches = $q->fetchAll();
	$main = array_values(array_filter($matches, fn($m) => (int) $m['slot'] < 1000)); // slot 1000 = match for 3rd place
	foreach ($matches as $m) if ($m['status'] !== 'done') return;
	if (count($main) === 1) {
		// Final played: 1st and 2nd from the final, 3rd from the 3rd-place match (or the two semi-final losers if none).
		$final = $main[0];
		$first = (int) $final['winner'];
		$second = (int) ($final['p1'] == $first ? $final['p2'] : $final['p1']);
		$third = 0;
		foreach ($matches as $m) if ((int) $m['slot'] === 1000) $third = (int) $m['winner'];
		$db->prepare("UPDATE tournaments SET status = 'finished' WHERE id = ?")->execute([$tid]);
		foreach ([[1, $first, (int) $t['prize_1'], $t['prize_1_item']], [2, $second, (int) $t['prize_2'], $t['prize_2_item']], [3, $third, (int) $t['prize_3'], $t['prize_3_item']]] as [$place, $uid, $gross, $item]) {
			if (!$uid) continue;
			$ts = (int) round($gross * (float) $t['tax_state'] / 100);
			$tf = (int) round($gross * (float) $t['tax_federal'] / 100);
			$db->prepare('INSERT INTO t_payouts (tournament_id, user_id, place, gross, tax_state, tax_federal, net, item) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
				->execute([$tid, $uid, $place, $gross, $ts, $tf, $gross - $ts - $tf, $item]);
		}
		ndc_notify("Tournament finished: {$t['name']}", "The tournament \"{$t['name']}\" is finished. Winners, taxes withheld and amounts to pay are in the admin page: " . ndc_site() . "/admin.html\n");
		return;
	}
	$next = $round + 1;
	$db->beginTransaction();
	for ($i = 0; $i < count($main); $i += 2) {
		$db->prepare('INSERT INTO t_matches (tournament_id, round, slot, p1, p2) VALUES (?, ?, ?, ?, ?)')
			->execute([$tid, $next, intdiv($i, 2), (int) $main[$i]['winner'], (int) $main[$i + 1]['winner']]);
	}
	if (count($main) === 2 && ((int) $t['prize_3'] > 0 || $t['prize_3_item'] !== '')) {
		// Semi-finals done: the two losers play for 3rd place.
		$l = fn($m) => (int) ($m['p1'] == $m['winner'] ? $m['p2'] : $m['p1']);
		if ($l($main[0]) && $l($main[1])) {
			$db->prepare('INSERT INTO t_matches (tournament_id, round, slot, p1, p2) VALUES (?, ?, 1000, ?, ?)')->execute([$tid, $next, $l($main[0]), $l($main[1])]);
		}
	}
	$db->prepare('UPDATE tournaments SET round = ? WHERE id = ?')->execute([$next, $tid]);
	$db->commit();
	ndc_t_open_round($tid, $next);
}

function ndc_act_t_umpire(array $in): void {
	ndc_require_admin();
	$mid = (int) ($in['match'] ?? 0);
	$uid = (int) ($in['umpire'] ?? 0);
	if ($uid) {
		$q = ndc_club_db()->prepare("SELECT role FROM users WHERE id = ?");
		$q->execute([$uid]);
		if (!in_array($q->fetchColumn(), ['umpire', 'admin'], true)) ndc_json(422, ['error' => 'Make this member an umpire first (Members tab).']);
	}
	ndc_club_db()->prepare('UPDATE t_matches SET umpire_id = ? WHERE id = ?')->execute([$uid, $mid]);
	ndc_json(200, ['ok' => true]);
}

/** Umpire (or admin) confirms the result; admins can also correct the winner. */
function ndc_act_t_confirm(array $in): void {
	$u = ndc_require_user();
	$db = ndc_club_db();
	$q = $db->prepare('SELECT * FROM t_matches WHERE id = ?');
	$q->execute([(int) ($in['match'] ?? 0)]);
	$m = $q->fetch();
	if (!$m) ndc_json(404, ['error' => 'Match not found.']);
	$isAdmin = ndc_is_admin($u);
	if (!$isAdmin && (int) $m['umpire_id'] !== (int) $u['id']) ndc_json(403, ['error' => 'Only the umpire of this match can confirm it.']);
	$winner = $isAdmin && !empty($in['winner']) ? (int) $in['winner'] : (int) $m['winner'];
	if (!$winner || !in_array($winner, [(int) $m['p1'], (int) $m['p2']], true)) ndc_json(422, ['error' => 'The game has no winner yet.']);
	$db->prepare("UPDATE t_matches SET winner = ?, status = 'done', confirmed = 1 WHERE id = ?")->execute([$winner, $m['id']]);
	ndc_t_advance((int) $m['tournament_id']);
	ndc_json(200, ['ok' => true]);
}

function ndc_act_my_umpire(): void {
	$u = ndc_require_user();
	$q = ndc_club_db()->prepare("SELECT m.*, t.name AS tname FROM t_matches m JOIN tournaments t ON t.id = m.tournament_id WHERE m.umpire_id = ? AND m.status <> 'done' ORDER BY m.id");
	$q->execute([$u['id']]);
	$rows = $q->fetchAll();
	$ids = [];
	foreach ($rows as $r) { $ids[] = $r['p1']; $ids[] = $r['p2']; }
	$names = ndc_names($ids);
	ndc_json(200, ['matches' => array_map(fn($m) => ['id' => (int) $m['id'], 'tournament' => $m['tname'], 'round' => (int) $m['round'],
		'p1' => $names[(int) $m['p1']] ?? null, 'p2' => $names[(int) $m['p2']] ?? null, 'game' => (int) $m['game_id'],
		'status' => $m['status'], 'winner' => (int) $m['winner']], $rows)]);
}

function ndc_act_t_paid(array $in): void {
	ndc_require_admin();
	ndc_club_db()->prepare('UPDATE t_payouts SET paid = 1, paid_at = ?, note = ? WHERE id = ?')
		->execute([time(), ndc_text($in['note'] ?? '', 255), (int) ($in['payout'] ?? 0)]);
	ndc_json(200, ['ok' => true]);
}

/** Tax report (CSV) of prizes: per tournament, or every prize in a month (?month=2027-01). */
function ndc_act_tax_report(): void {
	ndc_require_admin();
	$db = ndc_club_db();
	$sql = 'SELECT t.name, t.starts_at, p.place, u.name AS player, u.email, p.gross, p.tax_state, p.tax_federal, p.net, p.paid, p.paid_at
		FROM t_payouts p JOIN tournaments t ON t.id = p.tournament_id JOIN users u ON u.id = p.user_id';
	if (!empty($_GET['tournament'])) {
		$q = $db->prepare("$sql WHERE p.tournament_id = ? ORDER BY p.place");
		$q->execute([(int) $_GET['tournament']]);
	} else {
		$month = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['month'] ?? '')) ? $_GET['month'] : gmdate('Y-m');
		$q = $db->prepare("$sql WHERE p.paid = 1 AND p.paid_at >= ? AND p.paid_at < ? ORDER BY p.paid_at");
		$from = strtotime("$month-01 00:00:00 UTC");
		$q->execute([$from, strtotime('+1 month', $from)]);
	}
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename="ndc-prize-tax-report.csv"');
	$out = fopen('php://output', 'w');
	fputcsv($out, ['Tournament', 'Date', 'Place', 'Player', 'Email', 'Prize (NGN)', 'State tax (NGN)', 'Federal tax (NGN)', 'Net paid (NGN)', 'Paid', 'Paid on']);
	foreach ($q->fetchAll() as $r) {
		fputcsv($out, [$r['name'], $r['starts_at'], $r['place'], $r['player'], $r['email'], $r['gross'], $r['tax_state'], $r['tax_federal'], $r['net'],
			$r['paid'] ? 'yes' : 'no', $r['paid_at'] ? gmdate('Y-m-d', (int) $r['paid_at']) : '']);
	}
	exit;
}
