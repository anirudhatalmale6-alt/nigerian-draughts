<?php
/**
 * Server copy of the Nigerian draughts rules (src/engine.js), used to check every move of a live game.
 * Kept line-for-line with the browser engine; test/engine-parity.php proves both produce the same
 * legal moves, results and draw decisions on thousands of random positions.
 *
 * A move is ['from' => [r, c], 'path' => [[r, c], ...], 'captures' => [[r, c], ...]].
 * A state is ['board' => int[10][10], 'turn' => 'w'|'b', 'quietPlies' => int].
 */

declare(strict_types=1);

const NDC_SIZE = 10;
const NDC_EMPTY = 0, NDC_WM = 1, NDC_WK = 2, NDC_BM = 3, NDC_BK = 4;
const NDC_DIRS = [[-1, -1], [-1, 1], [1, -1], [1, 1]];
const NDC_DRAW_QUIET_PLIES = 50;
const NDC_FEW_SEEDS = 2;
const NDC_FEW_SEEDS_QUIET_PLIES = 8;

function ndc_is_dark(int $r, int $c): bool { return ($r + $c) % 2 === 0; }
function ndc_inside(int $r, int $c): bool { return $r >= 0 && $r < NDC_SIZE && $c >= 0 && $c < NDC_SIZE; }
function ndc_color_of(int $p): ?string { return $p === NDC_WM || $p === NDC_WK ? 'w' : ($p === NDC_BM || $p === NDC_BK ? 'b' : null); }
function ndc_is_king(int $p): bool { return $p === NDC_WK || $p === NDC_BK; }
function ndc_forward(string $color): int { return $color === 'w' ? -1 : 1; }
function ndc_promo_row(string $color): int { return $color === 'w' ? 0 : NDC_SIZE - 1; }

function ndc_initial_board(): array {
	$b = array_fill(0, NDC_SIZE, array_fill(0, NDC_SIZE, NDC_EMPTY));
	for ($r = 0; $r < NDC_SIZE; $r++) {
		for ($c = 0; $c < NDC_SIZE; $c++) {
			if (!ndc_is_dark($r, $c)) continue;
			if ($r <= 3) $b[$r][$c] = NDC_BM;
			elseif ($r >= 6) $b[$r][$c] = NDC_WM;
		}
	}
	return $b;
}

function ndc_new_game(): array {
	return ['board' => ndc_initial_board(), 'turn' => 'w', 'quietPlies' => 0];
}

/** All complete capture sequences for the piece at (r, c). */
function ndc_capture_sequences(array $board, int $r, int $c): array {
	$piece = $board[$r][$c];
	$color = ndc_color_of($piece);
	$king = ndc_is_king($piece);
	$results = [];
	$board[$r][$c] = NDC_EMPTY; // the moving piece's origin counts as empty while it travels

	$jumpsFrom = function (int $pr, int $pc, array $taken) use (&$board, $king, $color): array {
		$out = [];
		foreach (NDC_DIRS as [$dr, $dc]) {
			if ($king) {
				$rr = $pr + $dr; $cc = $pc + $dc;
				while (ndc_inside($rr, $cc) && $board[$rr][$cc] === NDC_EMPTY) { $rr += $dr; $cc += $dc; }
				if (!ndc_inside($rr, $cc)) continue;
				$target = $board[$rr][$cc];
				if (ndc_color_of($target) === $color || ndc_color_of($target) === null) continue;
				if (isset($taken[$rr * NDC_SIZE + $cc])) continue;
				$landings = [];
				$lr = $rr + $dr; $lc = $cc + $dc;
				while (ndc_inside($lr, $lc) && $board[$lr][$lc] === NDC_EMPTY) { $landings[] = [$lr, $lc]; $lr += $dr; $lc += $dc; }
				if ($landings) $out[] = ['cap' => [$rr, $cc], 'landings' => $landings];
			} else {
				$rr = $pr + $dr; $cc = $pc + $dc; $lr = $pr + 2 * $dr; $lc = $pc + 2 * $dc;
				if (!ndc_inside($lr, $lc)) continue;
				$target = $board[$rr][$cc];
				if (ndc_color_of($target) === null || ndc_color_of($target) === $color) continue;
				if (isset($taken[$rr * NDC_SIZE + $cc])) continue;
				if ($board[$lr][$lc] !== NDC_EMPTY) continue;
				$out[] = ['cap' => [$rr, $cc], 'landings' => [[$lr, $lc]]];
			}
		}
		return $out;
	};

	$extend = function (int $pr, int $pc, array $path, array $caps, array $taken) use (&$extend, $jumpsFrom, &$results, $king, $r, $c): void {
		$jumps = $jumpsFrom($pr, $pc, $taken);
		if (!$jumps) {
			if ($caps) $results[] = ['from' => [$r, $c], 'path' => $path, 'captures' => $caps];
			return;
		}
		foreach ($jumps as $j) {
			$nextTaken = $taken;
			$nextTaken[$j['cap'][0] * NDC_SIZE + $j['cap'][1]] = true;
			$landings = $j['landings'];
			if ($king && count($landings) > 1) {
				$continuing = array_values(array_filter($landings, fn($l) => (bool) $jumpsFrom($l[0], $l[1], $nextTaken)));
				if ($continuing) $landings = $continuing;
			}
			foreach ($landings as [$lr, $lc]) {
				$extend($lr, $lc, array_merge($path, [[$lr, $lc]]), array_merge($caps, [$j['cap']]), $nextTaken);
			}
		}
	};

	$extend($r, $c, [], [], []);
	return $results;
}

function ndc_quiet_moves(array $board, int $r, int $c): array {
	$piece = $board[$r][$c];
	$color = ndc_color_of($piece);
	$out = [];
	foreach (NDC_DIRS as [$dr, $dc]) {
		if (ndc_is_king($piece)) {
			$rr = $r + $dr; $cc = $c + $dc;
			while (ndc_inside($rr, $cc) && $board[$rr][$cc] === NDC_EMPTY) {
				$out[] = ['from' => [$r, $c], 'path' => [[$rr, $cc]], 'captures' => []];
				$rr += $dr; $cc += $dc;
			}
		} elseif ($dr === ndc_forward($color)) {
			$rr = $r + $dr; $cc = $c + $dc;
			if (ndc_inside($rr, $cc) && $board[$rr][$cc] === NDC_EMPTY) $out[] = ['from' => [$r, $c], 'path' => [[$rr, $cc]], 'captures' => []];
		}
	}
	return $out;
}

/** Every legal move for the side to play. Captures are compulsory. */
function ndc_legal_moves(array $state): array {
	$board = $state['board']; $turn = $state['turn'];
	$caps = [];
	for ($r = 0; $r < NDC_SIZE; $r++) for ($c = 0; $c < NDC_SIZE; $c++) {
		if (ndc_color_of($board[$r][$c]) === $turn) array_push($caps, ...ndc_capture_sequences($board, $r, $c));
	}
	if ($caps) return $caps;
	$quiet = [];
	for ($r = 0; $r < NDC_SIZE; $r++) for ($c = 0; $c < NDC_SIZE; $c++) {
		if (ndc_color_of($board[$r][$c]) === $turn) array_push($quiet, ...ndc_quiet_moves($board, $r, $c));
	}
	return $quiet;
}

/** Applies a legal move and returns the new state. */
function ndc_apply_move(array $state, array $move): array {
	$board = $state['board'];
	[$fr, $fc] = $move['from'];
	$piece = $board[$fr][$fc];
	$board[$fr][$fc] = NDC_EMPTY;
	foreach ($move['captures'] as [$cr, $cc]) $board[$cr][$cc] = NDC_EMPTY;
	[$tr, $tc] = $move['path'][count($move['path']) - 1];
	$placed = $piece;
	if (!ndc_is_king($piece) && $tr === ndc_promo_row(ndc_color_of($piece))) $placed = $piece === NDC_WM ? NDC_WK : NDC_BK;
	$board[$tr][$tc] = $placed;
	$resets = count($move['captures']) > 0 || !ndc_is_king($piece);
	return [
		'board' => $board,
		'turn' => $state['turn'] === 'w' ? 'b' : 'w',
		'quietPlies' => $resets ? 0 : $state['quietPlies'] + 1,
	];
}

function ndc_count(array $board): array {
	$n = ['w' => 0, 'b' => 0, 'wk' => 0, 'bk' => 0];
	foreach ($board as $row) foreach ($row as $p) {
		if ($p === NDC_WM) $n['w']++;
		elseif ($p === NDC_WK) { $n['w']++; $n['wk']++; }
		elseif ($p === NDC_BM) $n['b']++;
		elseif ($p === NDC_BK) { $n['b']++; $n['bk']++; }
	}
	return $n;
}

/** 'quiet', 'few' or null. */
function ndc_draw_reason(array $state): ?string {
	if ($state['quietPlies'] >= NDC_DRAW_QUIET_PLIES) return 'quiet';
	if ($state['quietPlies'] >= NDC_FEW_SEEDS_QUIET_PLIES) {
		$n = ndc_count($state['board']);
		if ($n['w'] <= NDC_FEW_SEEDS && $n['b'] <= NDC_FEW_SEEDS) return 'few';
	}
	return null;
}

/** 'w' or 'b' if someone has won, 'draw', or null while the game continues. */
function ndc_result(array $state): ?string {
	if (!ndc_legal_moves($state)) return $state['turn'] === 'w' ? 'b' : 'w';
	if (ndc_draw_reason($state)) return 'draw';
	return null;
}

/** Canonical text of a move, used to compare a submitted move with the legal ones. */
function ndc_move_key(array $m): string {
	$sq = fn($s) => ((int) $s[0]) . ',' . ((int) $s[1]);
	return $sq($m['from']) . '>' . implode('>', array_map($sq, $m['path'])) . 'x' . implode(';', array_map($sq, $m['captures']));
}

/** The legal move matching what the player sent, or null. The player's version is never trusted. */
function ndc_find_legal(array $state, $sent): ?array {
	if (!is_array($sent) || !isset($sent['from'], $sent['path']) || !is_array($sent['path'])) return null;
	$sent['captures'] = isset($sent['captures']) && is_array($sent['captures']) ? $sent['captures'] : [];
	try { $k = ndc_move_key($sent); } catch (Throwable $e) { return null; }
	foreach (ndc_legal_moves($state) as $m) if (ndc_move_key($m) === $k) return $m;
	return null;
}
