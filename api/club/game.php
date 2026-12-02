<?php
/** Lobby, challenges and live games. Every move is checked here with the server rules engine. */

declare(strict_types=1);

require_once __DIR__ . '/../engine.php';

const NDC_BANTER = 16;       // number of banter lines (texts live in the page; the server only stores the number)
const NDC_EMOJI = 8;
const NDC_ONLINE_SEC = 60;

function ndc_room_ok(array $u, string $room): bool {
	return $room === 'open' || ($room === 'executive' && (int) $u['points'] >= (int) ndc_setting('exec_points'));
}

/** Free live games (no stake, not a tournament) a member has left today, Nigerian time; null = unlimited. */
function ndc_free_left(array $u): ?int {
	$max = (int) ndc_setting('free_games_day');
	if ($max <= 0 || $u['role'] === 'admin') return null;
	$today = (new DateTime('today', new DateTimeZone('Africa/Lagos')))->getTimestamp();
	$q = ndc_club_db()->prepare('SELECT COUNT(*) FROM games WHERE (white = ? OR black = ?) AND stake = 0 AND match_id = 0 AND created_at >= ?');
	$q->execute([$u['id'], $u['id'], $today]);
	return max(0, $max - (int) $q->fetchColumn());
}

function ndc_free_limit_msg(string $who = 'You have'): string {
	$n = (int) ndc_setting('free_games_day');
	return "$who played the $n free games for today." . (ndc_setting('money_enabled') === '1' ? ' Games for tokens are unlimited, or come back tomorrow for more free games.' : ' Come back tomorrow for more free games!');
}

function ndc_act_lobby(): void {
	$u = ndc_require_user();
	$db = ndc_club_db();
	ndc_expire_games();
	ndc_t_tick();
	$online = $db->prepare('SELECT id, name, city, points, wins, losses, draws FROM users WHERE last_seen > ? AND status = ? AND id <> ? ORDER BY points DESC LIMIT 100');
	$online->execute([time() - NDC_ONLINE_SEC, 'active', $u['id']]);
	$busy = [];
	foreach ($db->query("SELECT white, black FROM games WHERE status = 'active'") as $g) { $busy[$g['white']] = 1; $busy[$g['black']] = 1; }
	$players = array_map(fn($p) => ndc_public_user($p) + ['playing' => isset($busy[$p['id']])], $online->fetchAll());
	$ch = $db->prepare("SELECT c.*, u.name AS from_name, u.points AS from_points FROM challenges c JOIN users u ON u.id = c.from_user
		WHERE c.status = 'open' AND c.created_at > ? AND (c.to_user = ? OR c.from_user = ? OR (c.to_user = 0 AND c.room IN ('open', ?))) ORDER BY c.id DESC LIMIT 50");
	$ch->execute([time() - 1800, $u['id'], $u['id'], ndc_room_ok($u, 'executive') ? 'executive' : 'open']);
	$challenges = array_map(fn($c) => ['code' => $c['code'], 'from' => ['id' => (int) $c['from_user'], 'name' => $c['from_name'], 'points' => (int) $c['from_points']],
		'toMe' => (int) $c['to_user'] === (int) $u['id'], 'mine' => (int) $c['from_user'] === (int) $u['id'], 'stake' => (int) $c['stake'],
		'room' => $c['room'], 'clock' => (int) $c['clock_sec']], $ch->fetchAll());
	$g = $db->prepare("SELECT id FROM games WHERE status = 'active' AND (white = ? OR black = ?) ORDER BY id DESC LIMIT 1");
	$g->execute([$u['id'], $u['id']]);
	ndc_json(200, ['players' => $players, 'challenges' => $challenges, 'myGame' => (int) ($g->fetchColumn() ?: 0), 'tokens' => ndc_balance((int) $u['id']),
		'freeLeft' => ndc_free_left($u), 'freeDay' => (int) ndc_setting('free_games_day')]);
}

function ndc_act_challenge(array $in): void {
	$u = ndc_require_user();
	if (!ndc_member_active($u)) ndc_json(403, ['error' => 'Live games are for members. Please renew your membership first.', 'renew' => true]);
	$stake = max(0, (int) ($in['stake'] ?? 0));
	$room = ($in['room'] ?? 'open') === 'executive' ? 'executive' : 'open';
	$to = (int) ($in['to'] ?? 0);
	if ($stake > 0 && ndc_setting('money_enabled') !== '1') ndc_json(422, ['error' => 'Games for tokens are not switched on yet. Play for points for now!']);
	if ($stake > (int) ndc_setting('max_stake')) ndc_json(422, ['error' => 'The highest stake is ' . ndc_setting('max_stake') . ' tokens.']);
	if ($stake > ndc_balance((int) $u['id'])) ndc_json(422, ['error' => 'You don\'t have enough tokens for this stake.']);
	if (!ndc_room_ok($u, $room)) ndc_json(403, ['error' => 'The Executive room opens at ' . ndc_setting('exec_points') . ' points.']);
	if ($to === (int) $u['id']) ndc_json(422, ['error' => 'You can\'t challenge yourself.']);
	if ($stake === 0 && ndc_free_left($u) === 0) ndc_json(429, ['error' => ndc_free_limit_msg(), 'limit' => true]);
	$db = ndc_club_db();
	$n = $db->prepare("SELECT COUNT(*) FROM challenges WHERE from_user = ? AND status = 'open' AND created_at > ?");
	$n->execute([$u['id'], time() - 1800]);
	if ((int) $n->fetchColumn() >= 5) ndc_json(429, ['error' => 'You already have 5 open challenges. Cancel one first.']);
	$code = substr(strtr(base64_encode(random_bytes(9)), '+/', 'xy'), 0, 10);
	$db->prepare('INSERT INTO challenges (code, from_user, to_user, stake, clock_sec, room, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
		->execute([$code, $u['id'], $to, $stake, (int) ndc_setting('clock_sec'), $room, time()]);
	ndc_json(200, ['code' => $code, 'link' => ndc_site() . '/club.html#c=' . $code]);
}

function ndc_act_challenge_info(array $in): void {
	$code = (string) ($in['code'] ?? $_GET['code'] ?? '');
	$q = ndc_club_db()->prepare('SELECT c.*, u.name FROM challenges c JOIN users u ON u.id = c.from_user WHERE c.code = ?');
	$q->execute([$code]);
	$c = $q->fetch();
	if (!$c) ndc_json(404, ['error' => 'This challenge link is not valid.']);
	ndc_json(200, ['from' => $c['name'], 'stake' => (int) $c['stake'], 'room' => $c['room'], 'status' => $c['status'], 'game' => (int) $c['game_id']]);
}

function ndc_act_cancel_challenge(array $in): void {
	$u = ndc_require_user();
	ndc_club_db()->prepare("UPDATE challenges SET status = 'cancelled' WHERE code = ? AND from_user = ? AND status = 'open'")
		->execute([(string) ($in['code'] ?? ''), $u['id']]);
	ndc_json(200, ['ok' => true]);
}

function ndc_act_accept(array $in): void {
	$u = ndc_require_user();
	if (!ndc_member_active($u)) ndc_json(403, ['error' => 'Live games are for members. Please renew your membership first.', 'renew' => true]);
	$db = ndc_club_db();
	$q = $db->prepare("SELECT * FROM challenges WHERE code = ?");
	$q->execute([(string) ($in['code'] ?? '')]);
	$c = $q->fetch();
	if (!$c || $c['status'] !== 'open' || (int) $c['created_at'] < time() - 1800) ndc_json(410, ['error' => 'This challenge is no longer open.']);
	if ((int) $c['from_user'] === (int) $u['id']) ndc_json(422, ['error' => 'This is your own challenge. Share the link with a friend!']);
	if ((int) $c['to_user'] && (int) $c['to_user'] !== (int) $u['id']) ndc_json(403, ['error' => 'This challenge was sent to another player.']);
	if (!ndc_room_ok($u, $c['room'])) ndc_json(403, ['error' => 'The Executive room opens at ' . ndc_setting('exec_points') . ' points.']);
	$stake = (int) $c['stake'];
	$from = (int) $c['from_user'];
	if ($stake === 0) {
		if (ndc_free_left($u) === 0) ndc_json(429, ['error' => ndc_free_limit_msg(), 'limit' => true]);
		$q = $db->prepare('SELECT * FROM users WHERE id = ?'); $q->execute([$from]);
		$fu = $q->fetch();
		if ($fu && ndc_free_left($fu) === 0) ndc_json(429, ['error' => ndc_free_limit_msg($fu['name'] . ' has') , 'limit' => true]);
		// Safety cap: when the club is full, free games wait; games for tokens can always start.
		$cap = (int) ndc_setting('max_live_games');
		if ($cap > 0) ndc_expire_games(); // finished-by-clock games don't count
		if ($cap > 0 && (int) $db->query("SELECT COUNT(*) FROM games WHERE status = 'active'")->fetchColumn() >= $cap) {
			ndc_json(503, ['error' => 'The club is very busy right now. Please try again in a few minutes' . (ndc_setting('money_enabled') === '1' ? ', or play for tokens (always open).' : '.'), 'busy' => true]);
		}
	}
	$db->beginTransaction();
	// Claim the challenge first, so two people can never accept the same one.
	$claim = $db->prepare("UPDATE challenges SET status = 'accepted' WHERE id = ? AND status = 'open'");
	$claim->execute([$c['id']]);
	if ($claim->rowCount() !== 1) { $db->rollBack(); ndc_json(410, ['error' => 'Someone else just accepted this challenge.']); }
	if ($stake > 0) {
		if (ndc_setting('money_enabled') !== '1') { $db->rollBack(); ndc_json(422, ['error' => 'Games for tokens are not switched on yet.']); }
		if (ndc_balance((int) $u['id']) < $stake) { $db->rollBack(); ndc_json(422, ['error' => 'You don\'t have enough tokens for this stake.']); }
		if (ndc_balance($from) < $stake) { $db->rollBack(); ndc_json(422, ['error' => 'The other player no longer has enough tokens for this stake.']); }
	}
	$white = random_int(0, 1) ? $from : (int) $u['id'];
	$black = $white === $from ? (int) $u['id'] : $from;
	$gid = ndc_create_game($white, $black, (int) $c['clock_sec'], $stake, $c['room'], 0);
	$db->prepare('UPDATE challenges SET game_id = ? WHERE id = ?')->execute([$gid, $c['id']]);
	// Both players' other open challenges are withdrawn while they play.
	$db->prepare("UPDATE challenges SET status = 'cancelled' WHERE status = 'open' AND from_user IN (?, ?)")->execute([$from, $u['id']]);
	$db->commit();
	ndc_json(200, ['game' => $gid]);
}

/** Creates a game and holds both stakes (the club keeps them until the result). */
function ndc_create_game(int $white, int $black, int $clockSec, int $stake, string $room, int $matchId): int {
	$db = ndc_club_db();
	$ms = $clockSec * 1000;
	$db->prepare('INSERT INTO games (white, black, state, w_ms, b_ms, turn_started, stake, room, match_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
		->execute([$white, $black, json_encode(ndc_new_game()), $ms, $ms, ndc_now_ms(), $stake, $room, $matchId, time()]);
	$gid = (int) $db->lastInsertId();
	if ($stake > 0) {
		ndc_take($white, $stake, 'stake', "game:$gid", 'Stake held for game #' . $gid);
		ndc_take($black, $stake, 'stake', "game:$gid", 'Stake held for game #' . $gid);
	}
	return $gid;
}

function ndc_game_row(int $id): ?array {
	$q = ndc_club_db()->prepare('SELECT * FROM games WHERE id = ?');
	$q->execute([$id]);
	return $q->fetch() ?: null;
}

/** Remaining clock of each side right now. */
function ndc_clocks(array $g): array {
	$w = (int) $g['w_ms']; $b = (int) $g['b_ms'];
	if ($g['status'] === 'active') {
		$st = json_decode($g['state'], true);
		$used = ndc_now_ms() - (int) $g['turn_started'];
		if ($st['turn'] === 'w') $w -= $used; else $b -= $used;
	}
	return ['w' => max(0, $w), 'b' => max(0, $b)];
}

/** Ends any game whose player to move has run out of time (checked on every poll and in the lobby). */
function ndc_expire_games(): void {
	$db = ndc_club_db();
	foreach ($db->query("SELECT * FROM games WHERE status = 'active'")->fetchAll() as $g) {
		$clk = ndc_clocks($g);
		$turn = json_decode($g['state'], true)['turn'];
		if ($clk[$turn] <= 0) ndc_finish_game($g, $turn === 'w' ? 'b' : 'w', 'time');
	}
}

/** Closes a game once: result, points, win/loss counts, stakes (winner gets both stakes, less the club fee if one is set; draw = stakes back). */
function ndc_finish_game(array $g, string $result, string $reason): void {
	$db = ndc_club_db();
	$clk = ndc_clocks($g);
	$done = $db->prepare("UPDATE games SET status = 'finished', result = ?, reason = ?, w_ms = ?, b_ms = ?, finished_at = ?, settled = 1 WHERE id = ? AND settled = 0");
	$done->execute([$result, $reason, $clk['w'], $clk['b'], time(), $g['id']]);
	if ($done->rowCount() !== 1) return; // someone else already closed it
	$w = (int) $g['white']; $b = (int) $g['black']; $gid = (int) $g['id']; $stake = (int) $g['stake'];
	$pw = (int) ndc_setting('points_win'); $pd = (int) ndc_setting('points_draw'); $pl = (int) ndc_setting('points_loss');
	$upd = $db->prepare('UPDATE users SET points = points + ?, wins = wins + ?, losses = losses + ?, draws = draws + ? WHERE id = ?');
	if ($result === 'draw') {
		$upd->execute([$pd, 0, 0, 1, $w]); $upd->execute([$pd, 0, 0, 1, $b]);
		if ($stake > 0) {
			// Each player gets back exactly what they put in (free tokens stay free).
			foreach (ndc_held("game:$gid", 'stake') as $uid => [$free, $paid]) ndc_give($uid, $free + $paid, $free, 'stake_back', "game:$gid", 'Draw: stake returned');
		}
	} else {
		$winner = $result === 'w' ? $w : $b; $loser = $result === 'w' ? $b : $w;
		$upd->execute([$pw, 1, 0, 0, $winner]); $upd->execute([$pl, 0, 1, 0, $loser]);
		if ($stake > 0) {
			$pot = 2 * $stake;
			$club = (int) round($pot * (int) ndc_setting('rake_pct') / 100);
			// Winnings keep the same share of free tokens as the pot, so free tokens never become refundable by losing on purpose.
			$freePot = array_sum(array_map(fn($x) => $x[0], ndc_held("game:$gid", 'stake')));
			$won = $pot - $club;
			ndc_give($winner, $won, (int) ceil($won * $freePot / $pot), 'win', "game:$gid", "Won game #$gid");
			if ($club > 0) ndc_ledger(0, $club, 'club_fee', "game:$gid", "Club fee, game #$gid");
		}
	}
	if ((int) $g['match_id']) {
		require_once __DIR__ . '/tournament.php';
		ndc_match_game_over((int) $g['match_id'], $result === 'draw' ? 0 : ($result === 'w' ? $w : $b), $result);
	}
}

function ndc_names(array $ids): array {
	$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
	if (!$ids) return [];
	$q = ndc_club_db()->prepare('SELECT id, name, city, points FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
	$q->execute($ids);
	$out = [];
	foreach ($q->fetchAll() as $r) $out[(int) $r['id']] = ['id' => (int) $r['id'], 'name' => $r['name'], 'city' => $r['city'], 'points' => (int) $r['points']];
	return $out;
}

/** Game state for players and watchers (public: the "Live now" page uses it too). */
function ndc_act_game(array $in): void {
	$id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
	$since = (int) ($in['since'] ?? $_GET['since'] ?? -1);
	$ev = (int) ($in['ev'] ?? $_GET['ev'] ?? 0);
	$g = ndc_game_row($id);
	if (!$g) ndc_json(404, ['error' => 'Game not found.']);
	if ($g['status'] === 'active') {
		$clk = ndc_clocks($g);
		$turn = json_decode($g['state'], true)['turn'];
		if ($clk[$turn] <= 0) { ndc_finish_game($g, $turn === 'w' ? 'b' : 'w', 'time'); $g = ndc_game_row($id); }
	}
	$u = ndc_user();
	$me = $u ? (int) $u['id'] : 0;
	$color = $me === (int) $g['white'] ? 'w' : ($me === (int) $g['black'] ? 'b' : '');
	$moves = [];
	if ($since >= 0 && $since < (int) $g['ply']) {
		$q = ndc_club_db()->prepare('SELECT ply, mv FROM moves WHERE game_id = ? AND ply > ? ORDER BY ply');
		$q->execute([$id, $since]);
		foreach ($q->fetchAll() as $m) $moves[] = ['ply' => (int) $m['ply'], 'move' => json_decode($m['mv'], true)];
	}
	$q = ndc_club_db()->prepare('SELECT id, user_id, kind, payload FROM events WHERE game_id = ? AND id > ? ORDER BY id LIMIT 30');
	$q->execute([$id, $ev]);
	$events = array_map(fn($e) => ['id' => (int) $e['id'], 'user' => (int) $e['user_id'], 'kind' => $e['kind'], 'p' => $e['payload']], $q->fetchAll());
	$names = ndc_names([$g['white'], $g['black']]);
	$out = [
		'id' => (int) $g['id'], 'status' => $g['status'], 'result' => $g['result'], 'reason' => $g['reason'], 'ply' => (int) $g['ply'],
		'state' => json_decode($g['state'], true), 'clock' => ndc_clocks($g), 'serverMs' => ndc_now_ms(), 'stake' => (int) $g['stake'],
		'white' => $names[(int) $g['white']] ?? null, 'black' => $names[(int) $g['black']] ?? null, 'room' => $g['room'],
		'drawOffer' => $g['draw_offer'], 'me' => $color, 'moves' => $moves, 'events' => $events, 'match' => (int) $g['match_id'],
	];
	if ($since < 0) {
		$q = ndc_club_db()->prepare('SELECT mv FROM moves WHERE game_id = ? ORDER BY ply DESC LIMIT 1');
		$q->execute([$id]);
		$last = $q->fetchColumn();
		$out['last'] = $last ? json_decode($last, true) : null;
	}
	ndc_json(200, $out);
}

function ndc_my_color(array $g, array $u): string {
	if ((int) $u['id'] === (int) $g['white']) return 'w';
	if ((int) $u['id'] === (int) $g['black']) return 'b';
	ndc_json(403, ['error' => 'You are not playing in this game.']);
}

function ndc_act_move(array $in): void {
	$u = ndc_require_user();
	$g = ndc_game_row((int) ($in['id'] ?? 0));
	if (!$g) ndc_json(404, ['error' => 'Game not found.']);
	$color = ndc_my_color($g, $u);
	if ($g['status'] !== 'active') ndc_json(409, ['error' => 'This game is over.']);
	$state = json_decode($g['state'], true);
	if ($state['turn'] !== $color) ndc_json(409, ['error' => 'It is not your turn.']);
	if ((int) ($in['ply'] ?? -1) !== (int) $g['ply']) ndc_json(409, ['error' => 'The board changed. Refreshing.', 'stale' => true]);
	$now = ndc_now_ms();
	$left = (int) $g[$color . '_ms'] - ($now - (int) $g['turn_started']);
	if ($left <= 0) { ndc_finish_game($g, $color === 'w' ? 'b' : 'w', 'time'); ndc_json(409, ['error' => 'Your time ran out.']); }
	$move = ndc_find_legal($state, $in['move'] ?? null);
	if (!$move) ndc_json(422, ['error' => 'That move is not allowed.']);
	$next = ndc_apply_move($state, $move);
	$db = ndc_club_db();
	$db->beginTransaction();
	// Only one move per ply can win this race (a double tap or two tabs).
	$upd = $db->prepare("UPDATE games SET state = ?, ply = ply + 1, {$color}_ms = ?, turn_started = ?, draw_offer = '' WHERE id = ? AND ply = ? AND status = 'active'");
	$upd->execute([json_encode($next), $left, $now, $g['id'], $g['ply']]);
	if ($upd->rowCount() !== 1) { $db->rollBack(); ndc_json(409, ['error' => 'The board changed. Refreshing.', 'stale' => true]); }
	$db->prepare('INSERT INTO moves (game_id, ply, mv, at) VALUES (?, ?, ?, ?)')->execute([$g['id'], (int) $g['ply'] + 1, json_encode($move), time()]);
	$db->commit();
	$res = ndc_result($next);
	if ($res) ndc_finish_game(ndc_game_row((int) $g['id']), $res, $res === 'draw' ? (ndc_draw_reason($next) ?? 'draw') : 'win');
	ndc_json(200, ['ok' => true, 'ply' => (int) $g['ply'] + 1]);
}

function ndc_act_resign(array $in): void {
	$u = ndc_require_user();
	$g = ndc_game_row((int) ($in['id'] ?? 0));
	if (!$g) ndc_json(404, ['error' => 'Game not found.']);
	$color = ndc_my_color($g, $u);
	if ($g['status'] === 'active') ndc_finish_game($g, $color === 'w' ? 'b' : 'w', 'resign');
	ndc_json(200, ['ok' => true]);
}

function ndc_act_draw(array $in): void {
	$u = ndc_require_user();
	$g = ndc_game_row((int) ($in['id'] ?? 0));
	if (!$g) ndc_json(404, ['error' => 'Game not found.']);
	$color = ndc_my_color($g, $u);
	if ($g['status'] !== 'active') ndc_json(409, ['error' => 'This game is over.']);
	$what = (string) ($in['do'] ?? 'offer');
	$other = $color === 'w' ? 'b' : 'w';
	if ($what === 'accept' && $g['draw_offer'] === $other) {
		ndc_finish_game($g, 'draw', 'agreed');
	} elseif ($what === 'decline' && $g['draw_offer'] === $other) {
		ndc_club_db()->prepare("UPDATE games SET draw_offer = '' WHERE id = ?")->execute([$g['id']]);
	} elseif ($what === 'offer' && $g['draw_offer'] === '') {
		ndc_club_db()->prepare('UPDATE games SET draw_offer = ? WHERE id = ?')->execute([$color, $g['id']]);
		ndc_club_db()->prepare('INSERT INTO events (game_id, user_id, kind, payload, at) VALUES (?, ?, ?, ?, ?)')->execute([$g['id'], $u['id'], 'draw', 'offer', time()]);
	}
	ndc_json(200, ['ok' => true]);
}

/** Banter buttons and emoji: only the number of a preset line is stored, so nobody can send insults. */
function ndc_act_banter(array $in): void {
	$u = ndc_require_user();
	$g = ndc_game_row((int) ($in['id'] ?? 0));
	if (!$g) ndc_json(404, ['error' => 'Game not found.']);
	ndc_my_color($g, $u);
	$kind = ($in['kind'] ?? '') === 'emoji' ? 'emoji' : 'banter';
	$n = (int) ($in['n'] ?? -1);
	if ($n < 0 || $n >= ($kind === 'emoji' ? NDC_EMOJI : NDC_BANTER)) ndc_json(422, ['error' => 'Unknown message.']);
	$q = ndc_club_db()->prepare('SELECT COUNT(*) FROM events WHERE game_id = ? AND user_id = ? AND at > ?');
	$q->execute([$g['id'], $u['id'], time() - 10]);
	if ((int) $q->fetchColumn() >= 3) ndc_json(429, ['error' => 'Easy now! Wait a few seconds.']);
	ndc_club_db()->prepare('INSERT INTO events (game_id, user_id, kind, payload, at) VALUES (?, ?, ?, ?, ?)')->execute([$g['id'], $u['id'], $kind, (string) $n, time()]);
	ndc_json(200, ['ok' => true]);
}

/** Public list of games being played now (for the "Live now" page). */
function ndc_act_live(): void {
	ndc_expire_games();
	$rows = ndc_club_db()->query("SELECT id, white, black, ply, stake, room, match_id, created_at FROM games WHERE status = 'active' ORDER BY id DESC LIMIT 60")->fetchAll();
	$ids = [];
	foreach ($rows as $r) { $ids[] = $r['white']; $ids[] = $r['black']; }
	$names = ndc_names($ids);
	ndc_json(200, ['games' => array_map(fn($r) => ['id' => (int) $r['id'], 'white' => $names[(int) $r['white']] ?? null, 'black' => $names[(int) $r['black']] ?? null,
		'moves' => (int) $r['ply'], 'stake' => (int) $r['stake'], 'room' => $r['room'], 'tournament' => (int) $r['match_id'] > 0], $rows)], 5);
}

function ndc_act_leaderboard(): void {
	$rows = ndc_club_db()->query("SELECT id, name, city, points, wins, losses, draws FROM users WHERE status = 'active' AND (wins + losses + draws) > 0 ORDER BY points DESC, wins DESC LIMIT 100")->fetchAll();
	ndc_json(200, ['players' => array_map('ndc_public_user', $rows), 'execPoints' => (int) ndc_setting('exec_points'),
		'points' => ['win' => (int) ndc_setting('points_win'), 'draw' => (int) ndc_setting('points_draw'), 'loss' => (int) ndc_setting('points_loss')]], 30);
}

function ndc_act_history(): void {
	$u = ndc_require_user();
	$q = ndc_club_db()->prepare("SELECT id, white, black, result, reason, stake, finished_at FROM games WHERE status = 'finished' AND (white = ? OR black = ?) ORDER BY id DESC LIMIT 30");
	$q->execute([$u['id'], $u['id']]);
	$rows = $q->fetchAll();
	$ids = [];
	foreach ($rows as $r) { $ids[] = $r['white']; $ids[] = $r['black']; }
	$names = ndc_names($ids);
	ndc_json(200, ['games' => array_map(function ($r) use ($u, $names) {
		$mine = (int) $r['white'] === (int) $u['id'] ? 'w' : 'b';
		$opp = $names[(int) ($mine === 'w' ? $r['black'] : $r['white'])] ?? null;
		return ['id' => (int) $r['id'], 'opponent' => $opp['name'] ?? '?', 'outcome' => $r['result'] === 'draw' ? 'draw' : ($r['result'] === $mine ? 'win' : 'loss'),
			'reason' => $r['reason'], 'stake' => (int) $r['stake'], 'at' => (int) $r['finished_at']];
	}, $rows)]);
}
