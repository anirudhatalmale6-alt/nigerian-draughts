<?php
/**
 * Club tables (members, tokens, live games, tournaments...). Created on first use, the same way as the
 * waiting-list tables, and written so the same SQL runs on MySQL (live) and SQLite (local tests).
 */

declare(strict_types=1);

function ndc_migrate(PDO $pdo): void {
	$sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
	$id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
	$opts = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
	$big = $sqlite ? 'INTEGER' : 'BIGINT';
	$tables = [
		'users' => "id $id, email VARCHAR(190) NOT NULL UNIQUE, pass_hash VARCHAR(255) NOT NULL, name VARCHAR(60) NOT NULL,
			phone VARCHAR(24) NOT NULL DEFAULT '', city VARCHAR(60) NOT NULL DEFAULT '', role VARCHAR(10) NOT NULL DEFAULT 'member',
			status VARCHAR(10) NOT NULL DEFAULT 'active', member_until VARCHAR(10) NOT NULL DEFAULT '', points INT NOT NULL DEFAULT 0,
			wins INT NOT NULL DEFAULT 0, losses INT NOT NULL DEFAULT 0, draws INT NOT NULL DEFAULT 0, src VARCHAR(40) NOT NULL DEFAULT '',
			heard VARCHAR(60) NOT NULL DEFAULT '', last_seen $big NOT NULL DEFAULT 0, created_at $big NOT NULL",
		'sessions' => "id $id, user_id $big NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, expires $big NOT NULL, created_at $big NOT NULL",
		'resets' => "id $id, user_id $big NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, expires $big NOT NULL, used INT NOT NULL DEFAULT 0",
		// Every token movement is one row; a balance is the sum. User 0 is the club itself (its 15% and holdings).
		// bonus = 1: free (welcome) tokens and anything won with them. They play like normal tokens but can't be refunded.
		'ledger' => "id $id, user_id $big NOT NULL, delta INT NOT NULL, bonus INT NOT NULL DEFAULT 0, kind VARCHAR(20) NOT NULL, ref VARCHAR(64) NOT NULL DEFAULT '',
			note VARCHAR(255) NOT NULL DEFAULT '', created_at $big NOT NULL",
		'purchases' => "id $id, user_id $big NOT NULL, kind VARCHAR(12) NOT NULL DEFAULT 'tokens', tokens INT NOT NULL DEFAULT 0,
			amount_ngn INT NOT NULL, ref_code VARCHAR(20) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'pending', note VARCHAR(255) NOT NULL DEFAULT '',
			created_at $big NOT NULL, decided_at $big NOT NULL DEFAULT 0, decided_by $big NOT NULL DEFAULT 0",
		'cashouts' => "id $id, user_id $big NOT NULL, tokens INT NOT NULL, amount_ngn INT NOT NULL, bank_name VARCHAR(60) NOT NULL,
			account_no VARCHAR(20) NOT NULL, account_name VARCHAR(80) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'pending',
			note VARCHAR(255) NOT NULL DEFAULT '', created_at $big NOT NULL, decided_at $big NOT NULL DEFAULT 0, decided_by $big NOT NULL DEFAULT 0",
		'settings' => "k VARCHAR(40) NOT NULL PRIMARY KEY, v TEXT NOT NULL",
		'challenges' => "id $id, code VARCHAR(16) NOT NULL UNIQUE, from_user $big NOT NULL, to_user $big NOT NULL DEFAULT 0, stake INT NOT NULL DEFAULT 0,
			clock_sec INT NOT NULL DEFAULT 600, room VARCHAR(12) NOT NULL DEFAULT 'open', status VARCHAR(10) NOT NULL DEFAULT 'open',
			game_id $big NOT NULL DEFAULT 0, created_at $big NOT NULL",
		'games' => "id $id, white $big NOT NULL, black $big NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'active', state TEXT NOT NULL,
			ply INT NOT NULL DEFAULT 0, w_ms INT NOT NULL, b_ms INT NOT NULL, turn_started $big NOT NULL, stake INT NOT NULL DEFAULT 0,
			result VARCHAR(5) NOT NULL DEFAULT '', reason VARCHAR(20) NOT NULL DEFAULT '', draw_offer VARCHAR(1) NOT NULL DEFAULT '',
			room VARCHAR(12) NOT NULL DEFAULT 'open', match_id $big NOT NULL DEFAULT 0, settled INT NOT NULL DEFAULT 0,
			created_at $big NOT NULL, finished_at $big NOT NULL DEFAULT 0",
		'moves' => "id $id, game_id $big NOT NULL, ply INT NOT NULL, mv TEXT NOT NULL, at $big NOT NULL",
		'events' => "id $id, game_id $big NOT NULL, user_id $big NOT NULL, kind VARCHAR(10) NOT NULL, payload VARCHAR(40) NOT NULL, at $big NOT NULL",
		'tournaments' => "id $id, name VARCHAR(80) NOT NULL, starts_at VARCHAR(20) NOT NULL DEFAULT '', status VARCHAR(12) NOT NULL DEFAULT 'registration',
			prize_1 INT NOT NULL DEFAULT 0, prize_2 INT NOT NULL DEFAULT 0, prize_3 INT NOT NULL DEFAULT 0,
				prize_1_item VARCHAR(80) NOT NULL DEFAULT '', prize_2_item VARCHAR(80) NOT NULL DEFAULT '', prize_3_item VARCHAR(80) NOT NULL DEFAULT '',
				reg_close VARCHAR(16) NOT NULL DEFAULT '', schedule VARCHAR(600) NOT NULL DEFAULT '', min_members INT NOT NULL DEFAULT 0, postpone_to VARCHAR(40) NOT NULL DEFAULT '', tax_state REAL NOT NULL DEFAULT 0,
			tax_federal REAL NOT NULL DEFAULT 0, entry_tokens INT NOT NULL DEFAULT 0, max_players INT NOT NULL DEFAULT 32,
			clock_sec INT NOT NULL DEFAULT 600, room VARCHAR(12) NOT NULL DEFAULT 'open', round INT NOT NULL DEFAULT 0, created_at $big NOT NULL",
		't_players' => "id $id, tournament_id $big NOT NULL, user_id $big NOT NULL, seed INT NOT NULL DEFAULT 0, out_round INT NOT NULL DEFAULT 0, created_at $big NOT NULL",
		't_matches' => "id $id, tournament_id $big NOT NULL, round INT NOT NULL, slot INT NOT NULL, p1 $big NOT NULL DEFAULT 0, p2 $big NOT NULL DEFAULT 0,
			game_id $big NOT NULL DEFAULT 0, winner $big NOT NULL DEFAULT 0, umpire_id $big NOT NULL DEFAULT 0, confirmed INT NOT NULL DEFAULT 0,
			status VARCHAR(10) NOT NULL DEFAULT 'pending', notified INT NOT NULL DEFAULT 0",
		't_payouts' => "id $id, tournament_id $big NOT NULL, user_id $big NOT NULL, place INT NOT NULL, gross INT NOT NULL, tax_state INT NOT NULL,
			tax_federal INT NOT NULL, net INT NOT NULL, item VARCHAR(80) NOT NULL DEFAULT '', paid INT NOT NULL DEFAULT 0, paid_at $big NOT NULL DEFAULT 0, note VARCHAR(255) NOT NULL DEFAULT ''",
		'campaigns' => "id $id, code VARCHAR(30) NOT NULL UNIQUE, name VARCHAR(80) NOT NULL, created_at $big NOT NULL",
		'visits' => "day VARCHAR(10) NOT NULL, src VARCHAR(40) NOT NULL, n INT NOT NULL DEFAULT 0, PRIMARY KEY (day, src)",
		'cpu_stats' => "day VARCHAR(10) NOT NULL, level INT NOT NULL, started INT NOT NULL DEFAULT 0, finished INT NOT NULL DEFAULT 0,
			wins INT NOT NULL DEFAULT 0, losses INT NOT NULL DEFAULT 0, draws INT NOT NULL DEFAULT 0, PRIMARY KEY (day, level)",
		// Fraud checks: which device (long-lived random cookie) and which network (hashed address) each account used.
		'user_marks' => "user_id $big NOT NULL, kind VARCHAR(4) NOT NULL, val CHAR(64) NOT NULL, first_at $big NOT NULL, last_at $big NOT NULL, PRIMARY KEY (user_id, kind, val)",
		// Emails sent a few per minute by the cron job, so a whole tournament round never trips the host's mail limit.
		'mail_queue' => "id $id, to_email VARCHAR(190) NOT NULL, subject VARCHAR(200) NOT NULL, body TEXT NOT NULL, created_at $big NOT NULL, sent_at $big NOT NULL DEFAULT 0",
		'mails' => "id $id, to_email VARCHAR(190) NOT NULL, kind VARCHAR(20) NOT NULL, sent_at $big NOT NULL",
	];
	foreach ($tables as $name => $cols) {
		$pdo->exec("CREATE TABLE IF NOT EXISTS $name ($cols)$opts");
	}
	// Version 2: databases created before the bonus flag get the column.
	try { $pdo->exec('ALTER TABLE ledger ADD COLUMN bonus INT NOT NULL DEFAULT 0'); } catch (PDOException $e) { /* already there */ }
	// Version 4: prizes can be items (e.g. "Brand new laptop") as well as, or instead of, Naira.
	// Version 5: scheduled rounds (multi-day tournaments).
	// Version 6: a tournament can require a minimum number of club members, or it is postponed (e.g. to Easter).
	foreach (["tournaments ADD COLUMN min_members INT NOT NULL DEFAULT 0", "tournaments ADD COLUMN postpone_to VARCHAR(40) NOT NULL DEFAULT ''"] as $alter) {
		try { $pdo->exec("ALTER TABLE $alter"); } catch (PDOException $e) { /* already there */ }
	}
	foreach (["tournaments ADD COLUMN reg_close VARCHAR(16) NOT NULL DEFAULT ''", "tournaments ADD COLUMN schedule VARCHAR(600) NOT NULL DEFAULT ''", 't_matches ADD COLUMN notified INT NOT NULL DEFAULT 0'] as $alter) {
		try { $pdo->exec("ALTER TABLE $alter"); } catch (PDOException $e) { /* already there */ }
	}
	foreach (['tournaments' => ['prize_1_item', 'prize_2_item', 'prize_3_item'], 't_payouts' => ['item']] as $tbl => $cols) {
		foreach ($cols as $c) { try { $pdo->exec("ALTER TABLE $tbl ADD COLUMN $c VARCHAR(80) NOT NULL DEFAULT ''"); } catch (PDOException $e) { /* already there */ } }
	}
	$idx = [
		'ledger_user' => 'ledger (user_id)', 'sessions_user' => 'sessions (user_id)', 'moves_game' => 'moves (game_id, ply)',
		'events_game' => 'events (game_id, id)', 'games_status' => 'games (status)', 'users_seen' => 'users (last_seen)',
		'chal_status' => 'challenges (status)', 'marks_val' => 'user_marks (kind, val)', 'tm_t' => 't_matches (tournament_id, round)', 'tp_t' => 't_players (tournament_id)', 'mq_sent' => 'mail_queue (sent_at, id)',
	];
	foreach ($idx as $n => $on) {
		try { $pdo->exec($sqlite ? "CREATE INDEX IF NOT EXISTS $n ON $on" : "CREATE INDEX $n ON $on"); } catch (PDOException $e) { /* exists */ }
	}
}
