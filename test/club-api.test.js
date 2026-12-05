// End-to-end test of the club API against a local PHP server with a fresh SQLite database.
// Run: test/run-club-tests.sh
const assert = require('assert');
const fs = require('fs');
const os = require('os');
const D = require('../src/engine.js');

const BASE = process.env.NDC_BASE || 'http://127.0.0.1:8097';
let checks = 0;
const ok = (cond, msg) => { assert.ok(cond, msg); checks++; };

function client(name) {
	let cookie = '';
	const call = async (action, body, method) => {
		const isGet = method === 'GET' || (!body && method !== 'POST');
		const url = `${BASE}/api/club.php?a=${action}` + (isGet && body ? '&' + new URLSearchParams(body) : '');
		const res = await fetch(url, {
			method: isGet ? 'GET' : 'POST',
			headers: { 'X-NDC': '1', 'Content-Type': 'application/json', Cookie: cookie },
			body: isGet ? undefined : JSON.stringify(body || {}),
		});
		const set = res.headers.getSetCookie ? res.headers.getSetCookie() : [];
		for (const c of set) {
			const [kv] = c.split(';'); const [k, v] = kv.split('=');
			const jar = Object.fromEntries(cookie.split('; ').filter(Boolean).map((x) => x.split('=')));
			if (v === '' || v === 'deleted') delete jar[k]; else jar[k] = v;
			cookie = Object.entries(jar).map(([a, b]) => `${a}=${b}`).join('; ');
		}
		const text = await res.text();
		let data; try { data = JSON.parse(text); } catch (e) { data = { raw: text }; }
		return { status: res.status, data };
	};
	// peek/adopt read and copy a cookie, to play two accounts from the "same phone".
	const peek = (k) => Object.fromEntries(cookie.split('; ').filter(Boolean).map((x) => x.split('=')))[k];
	const adopt = (k, v) => { cookie = (cookie ? cookie + '; ' : '') + `${k}=${v}`; };
	return { name, call, peek, adopt, get: (a, q) => call(a, q, 'GET'), post: (a, b) => call(a, b || {}, 'POST') };
}

async function signup(c, email, name) {
	const r = await c.post('signup', { name, email, password: 'secret123', city: 'Lagos', heard: 'Facebook', src: 'fb1' });
	return r;
}

async function playGame(gid, players, opts = {}) {
	// players: { w: client, b: client }. Plays random legal moves until the game ends.
	let rnd = 7;
	const rand = (n) => { rnd = (rnd * 16807) % 2147483647; return rnd % n; };
	for (let i = 0; i < 400; i++) {
		const g = (await players.w.get('game', { id: gid })).data;
		if (g.status !== 'active') return g;
		const s = { board: g.state.board, turn: g.state.turn, quietPlies: g.state.quietPlies, history: [] };
		const moves = D.legalMoves(s);
		const mover = players[s.turn];
		const other = players[s.turn === 'w' ? 'b' : 'w'];
		if (i === 0 && opts.checkRules) {
			let r = await other.post('move', { id: gid, ply: g.ply, move: moves[0] });
			ok(r.status === 409, 'wrong player cannot move');
			r = await mover.post('move', { id: gid, ply: g.ply, move: { from: [0, 1], path: [[5, 5]], captures: [] } });
			ok(r.status === 422, 'illegal move refused');
			r = await mover.post('move', { id: gid, ply: g.ply + 3, move: moves[0] });
			ok(r.status === 409 && r.data.stale, 'stale move refused');
		}
		const r = await mover.post('move', { id: gid, ply: g.ply, move: moves[rand(moves.length)] });
		ok(r.status === 200, 'legal move accepted: ' + JSON.stringify(r.data));
	}
	throw new Error('game did not finish');
}

(async () => {
	const admin = client('admin'), A = client('A'), B = client('B'), C = client('C'), Dd = client('D'), anon = client('anon');

	// Closed club: only admins (and preview testers) can sign up.
	let r = await signup(A, 'a@example.test', 'Ade');
	ok(r.status === 403 && r.data.closed, 'club closed to the public before launch');
	r = await signup(admin, 'admin@example.test', 'Fidelis');
	ok(r.status === 200 && r.data.user.role === 'admin' && r.data.user.tokens === 3 && r.data.user.member, 'admin account with 3 starter tokens');

	// Preview code lets testers in during the private test.
	r = await admin.post('admin_settings', { preview_code: 'test-preview-1' });
	ok(r.data.settings.preview_code === 'test-preview-1', 'preview code saved');
	r = await A.post('preview', { code: 'wrong' });
	ok(r.status === 403, 'wrong preview code refused');
	r = await A.post('preview', { code: 'test-preview-1' });
	ok(r.status === 200, 'preview code accepted');
	r = await signup(A, 'a@example.test', 'Ade');
	ok(r.status === 200 && r.data.user.tokens === 3, 'tester signed up with preview code');
	r = await signup(B, 'a@example.test', 'Bola');
	ok(r.status === 403 || r.status === 409, 'second signup blocked');

	// Open the club and switch on money.
	r = await admin.post('admin_settings', { club_open: '1', money_enabled: '1', bank_details: 'Ehmar Bank 0123456789', rake_pct: '15', free_games_day: '0' });
	ok(r.data.settings.club_open === '1' && r.data.settings.money_enabled === '1', 'club opened, money on');
	r = await signup(B, 'a@example.test', 'Bola');
	ok(r.status === 409, 'duplicate email refused');
	r = await signup(B, 'b@example.test', 'ade');
	ok(r.status === 409, 'duplicate player name refused (case-insensitive)');
	r = await signup(B, 'b@example.test', 'Bola');
	ok(r.status === 200, 'B signed up');
	await signup(C, 'c@example.test', 'Chidi');
	await signup(Dd, 'd@example.test', 'Dayo');
	r = await anon.post('lobby', {});
	ok(r.status === 404 || r.status === 405, 'lobby is GET only');
	r = await anon.get('lobby');
	ok(r.status === 401, 'lobby needs login');

	// Buying tokens: pending until the office approves.
	r = await A.post('buy', { tokens: 10 });
	ok(r.status === 200 && r.data.amount === 5000 && /^DRAFT-[0-9A-F]{6}$/.test(r.data.ref) && r.data.bank.includes('0123456789'), 'token order with reference and bank details');
	r = await A.get('wallet');
	ok(r.data.tokens === 3 && r.data.purchases[0].status === 'pending', 'tokens not added before approval');
	const pay = (await admin.get('admin_payments')).data.purchases.find((p) => p.status === 'pending');
	r = await A.post('admin_purchase', { id: pay.id, decision: 'approve' });
	ok(r.status === 403, 'members cannot approve payments');
	r = await admin.post('admin_purchase', { id: pay.id, decision: 'approve' });
	ok(r.status === 200, 'admin approved');
	r = await admin.post('admin_purchase', { id: pay.id, decision: 'approve' });
	ok(r.status === 409, 'cannot approve twice');
	ok((await A.get('wallet')).data.tokens === 13, 'A has 13 tokens');

	// Staked game: 5 tokens each, B is short at first.
	r = await A.post('challenge', { stake: 5 });
	ok(r.status === 200 && r.data.code, 'A created a 5-token challenge');
	const code1 = r.data.code;
	r = await A.post('accept', { code: code1 });
	ok(r.status === 422, 'cannot accept own challenge');
	r = await B.post('accept', { code: code1 });
	ok(r.status === 422 && /enough tokens/.test(r.data.error), 'B short of tokens');
	ok((await B.get('lobby')).data.challenges.some((c) => c.code === code1), 'challenge stays open after a failed accept');
	await admin.post('admin_member', { id: (await B.get('me')).data.user.id, tokens: 10, reason: 'Test credit' });
	r = await B.post('accept', { code: code1 });
	ok(r.status === 200 && r.data.game, 'B accepted');
	const g1 = r.data.game;
	r = await C.post('accept', { code: code1 });
	ok(r.status === 410, 'a challenge can only be accepted once');
	ok((await A.get('wallet')).data.tokens === 8 && (await B.get('wallet')).data.tokens === 8, 'both stakes held');
	let game = (await anon.get('game', { id: g1 })).data;
	ok(game.status === 'active' && game.me === '' && game.stake === 5, 'watchers can see the game');
	const players = game.white.name === 'Ade' ? { w: A, b: B } : { w: B, b: A };
	r = await players.w.post('banter', { id: g1, kind: 'banter', n: 2 });
	ok(r.status === 200, 'banter sent');
	r = await players.w.post('banter', { id: g1, kind: 'banter', n: 99 });
	ok(r.status === 422, 'unknown banter refused');
	await players.w.post('banter', { id: g1, kind: 'emoji', n: 1 });
	await players.w.post('banter', { id: g1, kind: 'emoji', n: 3 });
	r = await players.w.post('banter', { id: g1, kind: 'emoji', n: 4 });
	ok(r.status === 429, 'banter is rate limited');
	r = await anon.post('banter', { id: g1, kind: 'emoji', n: 1 });
	ok(r.status === 401, 'watchers cannot banter');
	game = (await anon.get('game', { id: g1, ev: 0 })).data;
	ok(game.events.length === 3 && game.events[0].p === '2', 'banter visible to everyone');

	const end1 = await playGame(g1, players, { checkRules: true });
	ok(end1.status === 'finished' && ['w', 'b', 'draw'].includes(end1.result), 'game 1 finished: ' + end1.result + ' ' + end1.reason);
	const ta = (await A.get('wallet')).data.tokens, tb = (await B.get('wallet')).data.tokens;
	if (end1.result === 'draw') ok(ta === 13 && tb === 13, 'draw: stakes returned');
	else {
		const aWon = (end1.result === 'w') === (players.w === A);
		ok((aWon ? ta : tb) === 16 && (aWon ? tb : ta) === 8, `winner paid 85% of the pot (${ta}/${tb})`);
		ok((await admin.get('admin_overview')).data.counts.clubTokens === 2, 'club kept 15% (2 of 10)');
	}
	r = await players.w.post('move', { id: g1, ply: end1.ply, move: { from: [6, 0], path: [[5, 1]], captures: [] } });
	ok(r.status === 409, 'no moves after the end');

	// Resign and draw offers (no stake).
	r = await C.post('challenge', { to: (await Dd.get('me')).data.user.id });
	const code2 = r.data.code;
	r = await A.post('accept', { code: code2 });
	ok(r.status === 403, 'a direct challenge is only for the invited player');
	r = await Dd.post('accept', { code: code2 });
	const g2 = r.data.game;
	await C.post('draw', { id: g2, do: 'offer' });
	ok((await Dd.get('game', { id: g2 })).data.drawOffer !== '', 'draw offered');
	await Dd.post('draw', { id: g2, do: 'accept' });
	game = (await anon.get('game', { id: g2 })).data;
	ok(game.status === 'finished' && game.result === 'draw' && game.reason === 'agreed', 'draw agreed');
	r = await C.post('challenge', {});
	const g3 = (await Dd.post('accept', { code: r.data.code })).data.game;
	await C.post('resign', { id: g3 });
	game = (await anon.get('game', { id: g3 })).data;
	const cColor = game.white.name === 'Chidi' ? 'w' : 'b';
	ok(game.result === (cColor === 'w' ? 'b' : 'w') && game.reason === 'resign', 'resign gives the win to the opponent');

	// Clock: a 2-second game runs out of time.
	await admin.post('admin_settings', { clock_sec: '2' });
	r = await C.post('challenge', {});
	const g4 = (await Dd.post('accept', { code: r.data.code })).data.game;
	await new Promise((res) => setTimeout(res, 2600));
	game = (await anon.get('game', { id: g4 })).data;
	ok(game.status === 'finished' && game.reason === 'time', 'player out of time loses');
	await admin.post('admin_settings', { clock_sec: '600' });

	// Executive room needs points.
	r = await C.post('challenge', { room: 'executive' });
	ok(r.status === 403, 'Executive room locked under 1000 points');

	// Cash-out: tokens set aside at once, back if rejected.
	const before = (await A.get('wallet')).data.tokens;
	r = await A.post('cashout', { tokens: 2, bank: 'GTBank', account: '0123456789', accountName: 'Ade Test' });
	ok(r.status === 200 && (await A.get('wallet')).data.tokens === before - 2, 'cash-out sets tokens aside');
	ok(r.data.amount === 850, 'refund less 15% processing charge (2 tokens = 1,000 -> 850 Naira)');
	r = await A.post('cashout', { tokens: 999, bank: 'GTBank', account: '0123456789', accountName: 'Ade Test' });
	ok(r.status === 422, 'cannot cash out more than the balance');
	let co = (await admin.get('admin_payments')).data.cashouts.find((c) => c.status === 'pending');
	await admin.post('admin_cashout', { id: co.id, decision: 'reject', note: 'Wrong account' });
	ok((await A.get('wallet')).data.tokens === before, 'rejected cash-out: tokens returned');
	await A.post('cashout', { tokens: 2, bank: 'GTBank', account: '0123456789', accountName: 'Ade Test' });
	co = (await admin.get('admin_payments')).data.cashouts.find((c) => c.status === 'pending');
	await admin.post('admin_cashout', { id: co.id, decision: 'paid' });
	ok((await A.get('wallet')).data.tokens === before - 2, 'paid cash-out keeps tokens deducted');

	// Free welcome tokens can't be refunded (C has only the 3 free tokens, never staked).
	r = await C.get('wallet');
	ok(r.data.tokens === 3 && r.data.refundable === 0, 'free tokens are not refundable');
	r = await C.post('cashout', { tokens: 1, bank: 'GTBank', account: '0123456789', accountName: 'Chidi Test' });
	ok(r.status === 422 && /Free welcome tokens/.test(r.data.error), 'cash-out of free tokens refused');

	// Collusion: C and D (only free tokens) stake 3 each, D loses on purpose; C's winnings stay free (not refundable).
	r = await C.post('challenge', { stake: 3 });
	const gCol = (await Dd.post('accept', { code: r.data.code })).data.game;
	await Dd.post('resign', { id: gCol });
	r = await C.get('wallet');
	ok(r.data.tokens === 5 && r.data.refundable === 0, `winnings from free tokens stay free (${r.data.tokens} tokens, ${r.data.refundable} refundable)`);
	r = await C.post('cashout', { tokens: 1, bank: 'GTBank', account: '0123456789', accountName: 'Chidi Test' });
	ok(r.status === 422, 'colluders cannot refund free tokens they won');
	// The free tokens still play: C can stake them again.
	r = await C.post('challenge', { stake: 5 });
	ok(r.status === 200, 'free tokens can still be staked');
	await C.post('cancel_challenge', { code: r.data.code });

	// Fraud check: a second account on C's phone loses to C on purpose; the admin check must show it.
	const Fk = client('Fake');
	ok(/^[a-f0-9]{32}$/.test(C.peek('ndc_d') || ''), 'device cookie set at sign-up');
	Fk.adopt('ndc_d', C.peek('ndc_d'));
	await signup(Fk, 'fake@example.test', 'Kunle');
	for (let i = 0; i < 2; i++) {
		r = await C.post('challenge', { stake: 1 });
		const gq = (await Fk.post('accept', { code: r.data.code })).data.game;
		await Fk.post('resign', { id: gq });
	}
	r = await C.get('admin_review', { user: (await C.get('me')).data.user.id });
	ok(r.status === 403, 'fraud check is admin only');
	r = await admin.get('admin_review', { user: (await C.get('me')).data.user.id });
	const em = (r.data.opponents || []).find((o) => o.name === 'Kunle');
	ok(r.status === 200 && em && em.sameDevice && em.quickWins === 2 && em.tokensWon === 2, 'check shows the same-phone opponent and 2 quick wins');
	ok(r.data.level === 'high' && r.data.flags.some(([lv, t]) => lv === 'high' && /SAME phone/.test(t)) && r.data.flags.some(([lv, t]) => /quick wins against Kunle/.test(t)), `check rates it HIGH risk (${r.data.level})`);
	const dy = r.data.opponents.find((o) => o.name === 'Dayo');
	ok(dy && !dy.sameDevice && dy.sameNetwork, 'different phone, same connection is told apart');
	ok(r.data.tokens.free === 3 && r.data.tokens.wonFree > 0 && r.data.tokens.bought === 0, 'check shows where the tokens came from');
	r = await admin.get('admin_review', { cashout: co.id });
	ok(r.status === 200 && r.data.member.name === (await A.get('me')).data.user.name, 'check opens from a cash-out request');
	r = await admin.get('admin_review', { user: (await Dd.get('me')).data.user.id });
	ok(r.status === 200 && !r.data.opponents.some((o) => o.sameDevice), 'an honest player has no same-phone opponents');

	// Money switch off: no stakes, no sales.
	await admin.post('admin_settings', { money_enabled: '0' });
	ok((await A.post('challenge', { stake: 1 })).status === 422 && (await A.post('buy', { tokens: 1 })).status === 422, 'money switch off blocks stakes and sales');
	await admin.post('admin_settings', { money_enabled: '1' });

	// Tournament with an umpire: 5 players (byes), prizes with taxes.
	const E = client('E');
	await signup(E, 'e@example.test', 'Emeka');
	const umpId = (await E.get('me')).data.user.id;
	await admin.post('admin_member', { id: umpId, role: 'umpire' });
	r = await admin.post('t_save', { name: 'Christmas Cup', prize1: 500000, prize2: 300000, prize3: 200000, taxState: 5, taxFederal: 7.5, maxPlayers: 8, clockSec: 600 });
	const tid = r.data.id;
	for (const c of [admin, A, B, C, Dd]) ok((await c.post('t_join', { id: tid })).status === 200, c.name + ' joined');
	ok((await A.post('t_start', { id: tid })).status === 403, 'only admins start tournaments');
	r = await admin.post('t_start', { id: tid });
	ok(r.status === 200, 'tournament started');
	let t = (await anon.get('tournament', { id: tid })).data;
	ok(t.matches.filter((m) => m.round === 1).length === 4 && t.matches.filter((m) => m.status === 'done').length === 3, '8-slot bracket, 3 byes');
	const byName = { Fidelis: admin, Ade: A, Bola: B, Chidi: C, Dayo: Dd };
	let umpired = false;
	for (let round = 0; round < 6; round++) {
		t = (await anon.get('tournament', { id: tid })).data;
		if (t.tournament.status === 'finished') break;
		const playing = t.matches.filter((m) => m.status === 'playing');
		for (const m of playing) {
			if (!umpired) { await admin.post('t_umpire', { match: m.id, umpire: umpId }); umpired = m.id; }
			const loser = byName[m.p2.name];
			await loser.post('resign', { id: m.game });
		}
		if (umpired) {
			const mm = (await anon.get('tournament', { id: tid })).data.matches.find((m) => m.id === umpired);
			if (mm.status === 'awaiting') {
				ok((await A.post('t_confirm', { match: umpired })).status === 403, 'only the umpire confirms');
				const um = (await E.get('my_umpire')).data.matches;
				ok(um.length === 1 && um[0].id === umpired, 'umpire sees the match');
				ok((await E.post('t_confirm', { match: umpired })).status === 200, 'umpire confirmed the result');
			}
		}
	}
	t = (await anon.get('tournament', { id: tid })).data;
	ok(t.tournament.status === 'finished', 'tournament finished');
	ok(t.winners.length === 3 && t.winners[0].prize === 500000 && t.winners[0].net === undefined, 'winners public, tax details private');
	const prizes = (await admin.get('admin_payments')).data.prizes;
	const first = prizes.find((p) => p.place === 1);
	ok(first.tax_state === 25000 && first.tax_federal === 37500 && first.net === 437500, 'taxes withheld: 5% state, 7.5% federal');
	await admin.post('t_paid', { payout: first.id, note: 'Bank transfer' });
	const csv = await fetch(`${BASE}/api/club.php?a=tax_report&tournament=${tid}`, { headers: { Cookie: '' } });
	ok(csv.status === 403, 'tax report is admin only');

	// Password reset by email link.
	await anon.post('reset_request', { email: 'b@example.test' });
	const log = fs.readFileSync(os.tmpdir() + '/ndc-mail.log', 'utf8');
	const token = [...log.matchAll(/#reset=([a-f0-9]+)/g)].pop()[1];
	r = await anon.post('reset_do', { token, password: 'newpass123' });
	ok(r.status === 200 && r.data.user.name === 'Bola', 'password reset logs in');
	ok((await anon.post('reset_do', { token, password: 'again12345' })).status === 400, 'reset link works once');
	ok((await client('x').post('login', { email: 'b@example.test', password: 'secret123' })).status === 401, 'old password no longer works');
	ok((await client('x').post('login', { email: 'b@example.test', password: 'newpass123' })).status === 200, 'new password works');

	// Stats and advert tracking.
	await anon.post('track', { ev: 'start', level: 3 });
	await anon.post('track', { ev: 'win', level: 3 });
	await anon.post('visit', { src: 'fb1' });
	await admin.post('admin_campaign', { name: 'Facebook video', code: 'fb1' });
	const st = (await admin.get('admin_stats')).data;
	ok(st.cpu.some((x) => x.level == 3 && x.started == 1 && x.wins == 1 && x.finished == 1), 'computer-game stats counted');
	ok(st.visits.some((v) => v.src === 'fb1' && v.n == 1) && st.membersBySource.some((s) => s.src === 'fb1'), 'advert visits and members by advert');
	ok((await anon.get('admin_stats')).status === 403, 'stats admin only');

	// Token totals never change: every token taken from someone was given to someone.
	const members = (await admin.get('admin_members')).data.members;
	const total = members.reduce((s, m) => s + m.tokens, 0) + (await admin.get('admin_overview')).data.counts.clubTokens;
	const issued = 7 * 3 + 10 + 10 - 2; // starter (7 members), bought, admin credit, cashed out
	ok(total === issued, `tokens conserved: ${total} == ${issued}`);

	// No free tokens (starter tokens = 0): new members start at 0 and can still play for points.
	await admin.post('admin_settings', { starter_tokens: '0' });
	const N0 = client('N0');
	await signup(N0, 'n0@example.test', 'Ngozi');
	r = await N0.get('me');
	ok(r.data.user.tokens === 0 && r.data.starter === 0, 'no free tokens when starter tokens is 0');
	r = await N0.get('wallet');
	ok(r.data.tokens === 0 && r.data.refundable === 0, 'wallet starts empty');
	r = await N0.post('challenge', { stake: 0 });
	ok(r.status === 200, 'a member without tokens can still play for points');
	await N0.post('cancel_challenge', { code: r.data.code });
	r = await N0.post('challenge', { stake: 1 });
	ok(r.status === 422, 'but cannot stake tokens they do not have');
	await admin.post('admin_settings', { starter_tokens: '3' });

	// Daily limit on free games (2 here), unlimited games for tokens, and the cap on live games at the same time.
	await admin.post('admin_settings', { free_games_day: '2', money_enabled: '1', max_live_games: '0' });
	// The sign-up limit (10 per address per hour) is tested elsewhere; reset it so these extra test players can join.
	{ const { DatabaseSync } = require('node:sqlite'); const db = new DatabaseSync(require('path').join(os.tmpdir(), 'ndc-test.sqlite')); db.exec("DELETE FROM hits WHERE action = 'signup'"); db.close(); }
	const P1 = client('P1'), P2 = client('P2'), P3 = client('P3');
	await signup(P1, 'p1@example.test', 'Tunde'); await signup(P2, 'p2@example.test', 'Femi'); await signup(P3, 'p3@example.test', 'Uche');
	const ids = {};
	for (const [c, n] of [[P1, 'p1'], [P2, 'p2'], [P3, 'p3']]) ids[n] = (await c.get('me')).data.user.id;
	r = await P1.get('lobby');
	ok(r.data.freeLeft === 2 && r.data.freeDay === 2, 'lobby shows free games left (2 of 2)');
	for (let i = 0; i < 2; i++) {
		r = await P1.post('challenge', { stake: 0 });
		const gid = (await P2.post('accept', { code: r.data.code })).data.game;
		ok(gid > 0, `free game ${i + 1} of 2 starts`);
		await P2.post('resign', { id: gid });
	}
	r = await P1.get('lobby');
	ok(r.data.freeLeft === 0, 'no free games left after 2');
	r = await P1.post('challenge', { stake: 0 });
	ok(r.status === 429 && r.data.limit && /free games for today/.test(r.data.error) && /unlimited/.test(r.data.error), 'third free challenge refused, tokens suggested');
	r = await P3.post('challenge', { stake: 0 });
	const c3 = r.data.code;
	r = await P2.post('accept', { code: c3 });
	ok(r.status === 429, 'a player out of free games cannot accept a free game either');
	r = await P1.post('accept', { code: c3 });
	ok(r.status === 429, '...even someone else\'s challenge');
	await P3.post('cancel_challenge', { code: c3 });
	await admin.post('admin_member', { id: ids.p1, tokens: 5, reason: 'test' });
	await admin.post('admin_member', { id: ids.p2, tokens: 5, reason: 'test' });
	r = await P1.post('challenge', { stake: 1 });
	r = await P2.post('accept', { code: r.data.code });
	ok(r.status === 200 && r.data.game > 0, 'games for tokens stay unlimited');
	const gTok = r.data.game;
	r = await admin.get('lobby');
	ok(r.data.freeLeft === null, 'admins are not limited (for testing)');
	// Cap: 1 live game at a time. P1/P2 are playing; a free game between P3 and the admin must wait, a token game can start.
	await admin.post('admin_settings', { max_live_games: '1', free_games_day: '0' });
	r = await P3.post('challenge', { stake: 0 });
	r = await admin.post('accept', { code: r.data.code });
	ok(r.status === 503 && r.data.busy, 'free game waits when the club is full');
	await admin.post('admin_member', { id: ids.p3, tokens: 2, reason: 'test' });
	await admin.post('admin_member', { id: (await admin.get('me')).data.user.id, tokens: 2, reason: 'test' });
	r = await P3.post('challenge', { stake: 1 });
	r = await admin.post('accept', { code: r.data.code });
	ok(r.status === 200, 'token game starts even when the club is full');
	await admin.post('resign', { id: r.data.game });
	await P2.post('resign', { id: gTok });
	r = await P3.post('challenge', { stake: 0 });
	r = await admin.post('accept', { code: r.data.code });
	ok(r.status === 200, 'free games start again once there is room');
	await admin.post('resign', { id: r.data.game });
	await admin.post('admin_settings', { max_live_games: '40', free_games_day: '5' });

	// No club fee on stakes (rake 0): the winner takes both stakes, the club gets nothing, no zero fee row.
	await admin.post('admin_settings', { rake_pct: '0', money_enabled: '1' });
	const clubBefore = (await admin.get('admin_overview')).data.counts.clubTokens;
	const p1Before = (await P1.get('wallet')).data.tokens;
	r = await P1.post('challenge', { stake: 2 });
	r = await P2.post('accept', { code: r.data.code });
	await P2.post('resign', { id: r.data.game });
	ok((await P1.get('wallet')).data.tokens === p1Before + 2, 'no club fee: the winner takes both stakes (+2 net)');
	ok((await admin.get('admin_overview')).data.counts.clubTokens === clubBefore, 'no club fee: the club keeps nothing');
	ok((await P1.get('me')).data.rake === 0, 'players are told there is no club fee');
	await admin.post('admin_settings', { rake_pct: '15' });
	// The leaderboard shows the point values set in the admin page (not fixed text).
	// Any number of tokens can be bought (no 500 limit).
	r = await P3.post('buy', { tokens: 2000 });
	ok(r.status === 200 && r.data.amount === 2000 * 500, 'a player can buy any number of tokens (2,000)');
	ok((await P3.post('buy', { tokens: 0 })).status === 422, 'at least 1 token');
	await admin.post('admin_settings', { points_loss: '0' });
	r = await anon.get('leaderboard');
	ok(r.data.points && r.data.points.win === 3 && r.data.points.draw === 1 && r.data.points.loss === 0, 'leaderboard shows the current points (loss 0)');

	// Gift prizes only (laptop, tablet, phone): 3rd-place match still played, winners get the gifts, no tax.
	r = await admin.post('t_save', { name: 'Christmas Tournament', prize1Item: 'Brand new laptop', prize2Item: 'Brand new tablet', prize3Item: 'Android phone', maxPlayers: 4, clockSec: 600 });
	const gt = r.data.id;
	let gl = (await anon.get('tournaments')).data.tournaments.find((x) => x.id === gt);
	ok(gl && gl.items.join('|') === 'Brand new laptop|Brand new tablet|Android phone' && gl.prizes.every((n) => n === 0), 'gift prizes listed');
	const gByName = { Fidelis: admin, Tunde: P1, Femi: P2, Uche: P3 };
	for (const c of [admin, P1, P2, P3]) ok((await c.post('t_join', { id: gt })).status === 200, c.name + ' joined the gift tournament');
	ok((await admin.post('t_start', { id: gt })).status === 200, 'gift tournament started');
	let saw3rd = false;
	for (let round = 0; round < 5; round++) {
		const tt = (await anon.get('tournament', { id: gt })).data;
		if (tt.tournament.status === 'finished') break;
		if (tt.matches.some((m) => m.slot >= 1000)) saw3rd = true;
		for (const m of tt.matches.filter((m) => m.status === 'playing')) await gByName[m.p2.name].post('resign', { id: m.game });
	}
	const gtd = (await anon.get('tournament', { id: gt })).data;
	ok(gtd.tournament.status === 'finished' && saw3rd, 'gift tournament finished, 3rd-place match played');
	ok(gtd.winners.length === 3 && gtd.winners.map((w) => w.item).join('|') === 'Brand new laptop|Brand new tablet|Android phone' && gtd.winners.every((w) => w.prize === 0), 'winners get the gifts');
	const gp = (await admin.get('admin_payments')).data.prizes.filter((x) => x.tournament === 'Christmas Tournament');
	ok(gp.length === 3 && gp.every((x) => x.tax_state === 0 && x.tax_federal === 0 && x.item), 'gifts listed for the admin, no tax');
	ok((await admin.post('t_paid', { payout: gp[0].id, note: 'Delivered in Lagos' })).status === 200, 'gift marked as given');

	// Multi-day tournament: registration closes at a time, each round starts at its own time (Nigerian time),
	// players get their pairing by email (queued), the cron job opens rounds, ends abandoned games and sends the emails.
	{
		const { DatabaseSync } = require('node:sqlite');
		const { execFileSync } = require('child_process');
		const sql = new DatabaseSync(require('path').join(os.tmpdir(), 'ndc-test.sqlite'));
		const lagos = (minutes) => new Date(Date.now() + minutes * 60000 + 3600000).toISOString().slice(0, 16).replace('T', ' ');
		const cron = () => execFileSync('php', ['api/cron.php'], { env: { ...process.env, NDC_TEST: '1', NDC_CONFIG: require('path').resolve('test/config-test.php'), TMPDIR: os.tmpdir() } });
		r = await admin.post('t_save', { name: 'Xmas Daily', prize1Item: 'Laptop', maxPlayers: 200, clockSec: 600, regClose: lagos(60), schedule: [lagos(120), lagos(180)].join('\n') });
		const st = r.data.id;
		ok(r.status === 200, 'scheduled tournament created');
		for (const c of [admin, P1, P2, P3]) await c.post('t_join', { id: st });
		let sd = (await anon.get('tournament', { id: st })).data;
		ok(sd.tournament.status === 'registration' && sd.tournament.schedule.length === 2 && /,/.test(sd.tournament.schedule[0].label), 'still registering before the close time; schedule shown');
		ok((await admin.post('t_schedule', { id: st, regClose: 'next friday', schedule: '' })).status === 422, 'bad times refused');
		// Registration closes (time passed): draw made, round 1 waits for its time, pairings queued.
		await admin.post('t_schedule', { id: st, regClose: lagos(-1), schedule: [lagos(120), lagos(180)].join('\n') });
		sd = (await anon.get('tournament', { id: st })).data;
		const r1 = sd.matches.filter((m) => m.round === 1);
		ok(sd.tournament.status === 'running' && r1.length === 2 && r1.every((m) => m.status === 'pending' && !m.game), 'draw made at close time; round 1 waits for its time');
		const q1 = sql.prepare("SELECT to_email, subject, body FROM mail_queue WHERE body LIKE '%Xmas Daily%' AND sent_at = 0").all();
		ok(q1.length === 4 && q1.every((m) => /you play \w+ in round 1 on .*Nigerian time/.test(m.body)), `pairing emails queued (${q1.length})`);
		// Round 1 time comes: the cron job opens it (once, even if run twice), and sends some emails.
		await admin.post('t_schedule', { id: st, regClose: lagos(-1), schedule: [lagos(-1), lagos(180)].join('\n') });
		cron(); cron();
		sd = (await anon.get('tournament', { id: st })).data;
		const g1 = sd.matches.filter((m) => m.round === 1);
		ok(g1.every((m) => m.status === 'playing' && m.game), 'round 1 opened at its time');
		const dup = sql.prepare("SELECT match_id, COUNT(*) AS n FROM games WHERE match_id IN (" + g1.map((m) => m.id).join(',') + ") GROUP BY match_id").all();
		ok(dup.length === 2 && dup.every((d) => d.n === 1), 'never two games for one match');
		ok(sql.prepare("SELECT COUNT(*) AS n FROM mail_queue WHERE body LIKE '%Xmas Daily%' AND sent_at > 0").get().n >= 3, 'cron sends queued emails');
		// One player never turns up: their clock runs out with nobody watching; the cron job ends the game.
		const absent = g1[0];
		sql.prepare("UPDATE games SET w_ms = 1, b_ms = 1, turn_started = 0 WHERE id = ?").run(absent.game);
		await gByName[g1[1].p2.name].post('resign', { id: g1[1].game });
		cron();
		sd = (await anon.get('tournament', { id: st })).data;
		ok(sd.matches.find((m) => m.id === absent.id).status === 'done', 'absent player loses on time (cron)');
		const r2 = sd.matches.filter((m) => m.round === 2);
		ok(r2.length === 1 && r2[0].status === 'pending' && sd.tournament.round === 2, 'final waits for its own day');
		const mine = gByName[r2[0].p1.name];
		const myView = (await mine.get('tournament', { id: st })).data;
		ok(myView.matches.some((m) => m.round === 2), 'finalist sees the final');
		await admin.post('t_schedule', { id: st, regClose: lagos(-1), schedule: [lagos(-60), lagos(-1)].join('\n') });
		sd = (await anon.get('tournament', { id: st })).data;
		ok(sd.matches.find((m) => m.round === 2).status === 'playing', 'final opens at its time (page load)');
		// Fewer players than planned: round 1 keeps the first date and the final keeps the last date.
		const days = [1, 2, 3, 4, 5, 6, 8, 10].map((d) => lagos(d * 1440));
		r = await admin.post('t_save', { name: 'Short Cup', maxPlayers: 200, clockSec: 600, regClose: lagos(60), schedule: days.join('\n') });
		const sc = r.data.id;
		let sv = (await anon.get('tournament', { id: sc })).data.tournament;
		ok(sv.schedule.length === 8, 'before the draw: the 8 planned dates');
		for (const c of [admin, P1, P2, P3]) await c.post('t_join', { id: sc });
		await admin.post('t_schedule', { id: sc, regClose: lagos(-1), schedule: days.join('\n') });
		sv = (await anon.get('tournament', { id: sc })).data.tournament;
		ok(sv.schedule.length === 2 && sv.schedule[1].at - sv.schedule[0].at === 9 * 86400, `4 players: round 1 on the first date, final on the last (${sv.schedule.map((x) => x.label).join(' / ')})`);
		// Minimum number of club members: not reached at the close -> postponed (registrations kept, players emailed); reopened later.
		const members = (await admin.get('admin_overview')).data.counts.members;
		r = await admin.post('t_save', { name: 'Big Christmas Cup', prize1Item: 'Laptop', maxPlayers: 200, clockSec: 600, regClose: lagos(60), minMembers: members + 5, postponeTo: 'Easter', schedule: [lagos(120), lagos(180)].join('\n') });
		const pc = r.data.id;
		for (const c of [P1, P2]) await c.post('t_join', { id: pc });
		let pv = (await anon.get('tournament', { id: pc })).data.tournament;
		ok(pv.minMembers === undefined && pv.members === undefined, 'minimum and member count are hidden from the public');
		pv = (await admin.get('tournament', { id: pc })).data.tournament;
		ok(pv.minMembers === members + 5 && pv.members === members && pv.postponeTo === 'Easter', `admin sees the minimum (${pv.members} of ${pv.minMembers})`);
		await admin.post('t_schedule', { id: pc, regClose: lagos(-1), schedule: [lagos(120), lagos(180)].join('\n'), minMembers: members + 5, postponeTo: 'Easter' });
		pv = (await anon.get('tournament', { id: pc })).data;
		ok(pv.tournament.status === 'postponed' && pv.players.length === 2 && pv.matches.length === 0, 'not enough members: postponed, no draw, registrations kept');
		const mails = sql.prepare("SELECT subject FROM mail_queue WHERE subject LIKE 'Big Christmas Cup is moved to Easter%'").all();
		ok(mails.length === 2, `registered players emailed (${mails.length})`);
		ok((await P3.post('t_join', { id: pc })).status === 409, 'no new registrations while postponed');
		await admin.post('t_schedule', { id: pc, regClose: lagos(600), schedule: [lagos(700), lagos(800)].join('\n'), minMembers: members + 5, postponeTo: 'Easter' });
		pv = (await anon.get('tournament', { id: pc })).data;
		ok(pv.tournament.status === 'registration' && pv.players.length === 2, 'reopened with new dates; the 2 players are still in');
		// Minimum reached -> starts normally.
		r = await admin.post('t_save', { name: 'Small Cup', maxPlayers: 200, clockSec: 600, regClose: lagos(60), minMembers: 1, schedule: [lagos(120)].join('\n') });
		for (const c of [P1, P2]) await c.post('t_join', { id: r.data.id });
		await admin.post('t_schedule', { id: r.data.id, regClose: lagos(-1), schedule: lagos(120), minMembers: 1, postponeTo: '' });
		ok((await anon.get('tournament', { id: r.data.id })).data.tournament.status === 'running', 'minimum reached: the tournament starts');
		// Unpaid orders cancel themselves after 3 days (cron); a late payment can still be approved.
		await admin.post('admin_settings', { money_enabled: '1', order_days: '3' });
		const oldOrder = (await P3.post('buy', { tokens: 2 })).data.ref;
		const newOrder = (await P3.post('buy', { tokens: 1 })).data.ref;
		sql.prepare('UPDATE purchases SET created_at = created_at - 4 * 86400 WHERE ref_code = ?').run(oldOrder);
		cron();
		const ordSt = (ref) => sql.prepare('SELECT status FROM purchases WHERE ref_code = ?').get(ref).status;
		ok(ordSt(oldOrder) === 'expired' && ordSt(newOrder) === 'pending', 'order older than 3 days expired, the new one still waits');
		ok(sql.prepare("SELECT COUNT(*) AS n FROM mail_queue WHERE subject = ?").get(`Your order ${oldOrder} has expired`).n === 1, 'member emailed about the expired order');
		const before = (await P3.get('wallet')).data.tokens;
		const ord = (await admin.get('admin_payments')).data.purchases.find((x) => x.ref_code === oldOrder);
		ok((await admin.post('admin_purchase', { id: ord.id, decision: 'approve' })).status === 200 && (await P3.get('wallet')).data.tokens === before + 2, 'a late payment on an expired order can still be approved');
		// Email sending mailbox (Private Email): admin only, tested before saving, password never sent back.
		ok((await P1.get('admin_mail')).status === 403, 'email settings are admin only');
		ok((await admin.post('admin_mail_save', { user: 'not-an-email', pass: 'x' })).status === 422, 'mailbox must be an email address');
		r = await admin.post('admin_mail_save', { user: 'members@naijadraftclub.test', pass: 'secret', host: '127.0.0.1', port: 1 });
		ok(r.status === 422 && /refused|connect/i.test(r.data.error), 'an unreachable mail server is reported, nothing saved: ' + r.data.error);
		const am = (await admin.get('admin_mail')).data;
		ok(am.user === '' && am.hasPass === false && am.active === false && am.pass === undefined, 'a failed test saves nothing and the password is never returned');
		sql.close();
	}

	const lb = (await anon.get('leaderboard')).data.players;
	ok(lb.length >= 4 && lb[0].points >= lb[lb.length - 1].points, 'leaderboard ordered by points');
	console.log(`club API: ${checks} checks passed`);
})().catch((e) => { console.error('FAILED after', checks, 'checks:', e.message); process.exit(1); });
