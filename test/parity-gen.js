// Generates positions with the browser engine (random playouts + random boards) and its answers,
// for test/engine-parity.php to compare against the PHP server engine.
const D = require('../src/engine.js');
const key = (m) => `${m.from[0]},${m.from[1]}>` + m.path.map((s) => s.join(',')).join('>') + 'x' + m.captures.map((s) => s.join(',')).join(';');
let seed = 12345; const rnd = () => (seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648;
const out = [];
for (let g = 0; g < 400; g++) {
	let s = D.newGame();
	for (let ply = 0; ply < 160; ply++) {
		const moves = D.legalMoves(s);
		out.push({ board: s.board, turn: s.turn, quietPlies: s.quietPlies, keys: moves.map(key).sort(), result: D.result(s), draw: D.drawReason(s) });
		if (!moves.length || D.result(s)) break;
		s = D.applyMove(s, moves[Math.floor(rnd() * moves.length)]);
	}
}
// random sparse boards with kings (stress flying-king captures)
for (let i = 0; i < 3000; i++) {
	const b = Array.from({ length: 10 }, () => Array(10).fill(0));
	const n = 3 + Math.floor(rnd() * 14);
	for (let k = 0; k < n; k++) { const r = Math.floor(rnd() * 10), c = Math.floor(rnd() * 10); if (D.isDark(r, c)) b[r][c] = 1 + Math.floor(rnd() * 4); }
	for (const turn of ['w', 'b']) {
		const s = { board: b, turn, quietPlies: Math.floor(rnd() * 60), history: [] };
		out.push({ board: b, turn, quietPlies: s.quietPlies, keys: D.legalMoves(s).map(key).sort(), result: D.result(s), draw: D.drawReason(s) });
	}
}
process.stdout.write(JSON.stringify(out));
