/* Naija Draft Club — members' pages: sign-up/login, lobby, live games, watching, tournaments, wallet. */
(function () {
	'use strict';
	const D = window.Draughts;
	const view = document.getElementById('view');
	const nav = document.getElementById('nav');
	const API = 'api/club.php';

	// Banter buttons: the server stores only the number, so these texts can be changed here any time.
	const BANTER = ['Na me get this game! 😎', 'You don enter trap! 😂', 'Oya play now!', 'Wahala dey o!', 'Take am easy 😅',
		'This one na big man move!', 'Na wa for you o!', 'No vex, I go chop am 🍽️', 'Good move! 👏', 'Well played!',
		'Hurry up, clock dey run! ⏰', 'I dey come for your king 👑', 'Thank you for the game 🙏', 'Rematch? 🔁', 'You sabi play!', 'Small small, I go win!'];
	const EMOJI = ['😂', '🔥', '👑', '👏', '😮', '😎', '🙏', '💪'];

	let me = null, cfg = {}, timer = null, gameCtl = null, cpuWorker = null;

	/* ---------- helpers ---------- */
	const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
	const ngn = (n) => '₦' + Number(n || 0).toLocaleString('en-NG');
	const fmtDate = (t) => new Date(t * 1000).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
	function toast(msg) {
		const t = document.createElement('div'); t.className = 'toast'; t.textContent = msg; document.body.appendChild(t);
		setTimeout(() => t.remove(), 3200);
	}
	async function api(action, body, method) {
		const isGet = method === 'GET' || (body === undefined && method !== 'POST');
		const url = `${API}?a=${action}` + (isGet && body ? '&' + new URLSearchParams(body) : '');
		let res;
		try {
			res = await fetch(url, { method: isGet ? 'GET' : 'POST', credentials: 'same-origin', headers: { 'X-NDC': '1', 'Content-Type': 'application/json' }, body: isGet ? undefined : JSON.stringify(body || {}) });
		} catch (e) { throw Object.assign(new Error('No connection. Check your internet and try again.'), { offline: true }); }
		let data = {};
		try { data = await res.json(); } catch (e) { /* empty */ }
		if (!res.ok) {
			if (data.login) { me = null; drawNav(); if (!location.hash.startsWith('#login') && !location.hash.startsWith('#signup')) { sessionStorage.setItem('ndc-after', location.hash); location.hash = '#login'; } }
			throw Object.assign(new Error(data.error || 'Something went wrong.'), { status: res.status, data });
		}
		return data;
	}
	const get = (a, q) => api(a, q || null, 'GET');
	const post = (a, b) => api(a, b || {}, 'POST');
	function stop() { clearTimeout(timer); timer = null; if (gameCtl) { gameCtl.stop(); gameCtl = null; } }

	/* Small synthesised sounds, same as the computer game. */
	const Sound = (() => {
		let ctx = null, on = true;
		try { on = localStorage.getItem('ndc-sound') !== 'off'; } catch (e) { /* private mode */ }
		const tone = (f, at, dur, type = 'sine', vol = 0.18) => {
			const o = ctx.createOscillator(), g = ctx.createGain();
			o.type = type; o.frequency.setValueAtTime(f, ctx.currentTime + at);
			g.gain.setValueAtTime(0.0001, ctx.currentTime + at); g.gain.exponentialRampToValueAtTime(vol, ctx.currentTime + at + 0.01);
			g.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + at + dur);
			o.connect(g).connect(ctx.destination); o.start(ctx.currentTime + at); o.stop(ctx.currentTime + at + dur + 0.02);
		};
		const s = {
			move: () => tone(320, 0, 0.07, 'triangle', 0.22),
			capture: () => { tone(180, 0, 0.09, 'square', 0.12); tone(120, 0.05, 0.12, 'triangle', 0.2); },
			win: () => [523, 659, 784, 1047].forEach((f, i) => tone(f, i * 0.12, 0.25, 'triangle', 0.16)),
			lose: () => [392, 330, 262].forEach((f, i) => tone(f, i * 0.16, 0.3, 'sine', 0.16)),
			ping: () => tone(880, 0, 0.12, 'sine', 0.12),
		};
		return { play(n) { if (!on) return; try { ctx = ctx || new (window.AudioContext || window.webkitAudioContext)(); if (ctx.state === 'suspended') ctx.resume(); s[n](); } catch (e) { /* no audio */ } } };
	})();

	/* ---------- navigation ---------- */
	function drawNav() {
		const h = location.hash.split('=')[0] || '#lobby';
		const link = (href, label) => `<a href="${href}" class="${h === href ? 'on' : ''}">${label}</a>`;
		nav.innerHTML = (me
			? '<a href="./">Home</a>' + link('#play', 'Lobby') + link('#live', 'Live now') + link('#tournaments', 'Tournaments') + link('#leaderboard', 'Leaders') + link('#wallet', 'Wallet') +
				(me.role === 'umpire' || me.role === 'admin' ? link('#umpire', 'Umpire') : '') + (me.role === 'admin' ? '<a href="admin.html">Admin</a>' : '') +
				link('#profile', `<span class="chip">${esc(me.name)} · <span class="tk">${me.tokens} 🪙</span></span>`)
			: '<a href="./">Home</a>' + link('#play', 'Lobby') + link('#live', 'Live now') + link('#tournaments', 'Tournaments') + link('#leaderboard', 'Leaders') + '<a href="how-to-play.html">How to play</a>' + link('#login', 'Log in') + '<a href="#signup" class="btn-primary" style="border-radius:9px">Join free</a>');
	}
	async function refreshMe() {
		const r = await get('me');
		cfg = r; me = r.user;
		drawNav();
		return r;
	}

	/* ---------- router ---------- */
	async function route() {
		stop();
		view.onclick = null;
		const [key, arg] = location.hash.slice(1).split('=');
		drawNav();
		window.scrollTo(0, 0);
		try {
			if (key === 'reset' && arg) return resetView(arg);
			if (key === 'c' && arg) return challengeLink(arg);
			if (key === 'watch' && arg) return gameView(+arg, true);
			if (key === 'live') return liveView();
			if (key === 'leaderboard') return leaderboardView();
			if (key === 't' && arg) return tournamentView(+arg);
			if (key === 'tournaments') return tournamentsView();
			if (key === 'signup') return authView('signup');
			if (key === 'forgot') return forgotView();
			// The lobby is the home page (board + club cards): one lobby for everyone.
			if (key === '' || key === 'lobby') { location.replace('./'); return; }
			// A visitor opening the Lobby link (adverts): join free first, then straight to the Lobby.
			if (!me && key === 'play') return playView(); // visitors see the Lobby (board, live games) with "Join free" to challenge
			if (!me || key === 'login') return authView('login');
			if (!cfg.open && !cfg.preview && me.role !== 'admin' && me.role !== 'umpire') return closedView();
			if (key === 'game' && arg) return gameView(+arg, false);
			if (key === 'play') return playView();
			if (key === 'wallet') return walletView();
			if (key === 'profile') return profileView();
			if (key === 'umpire') return umpireView();
			location.replace('./');
		} catch (e) {
			view.innerHTML = `<div class="card"><p class="bad">${esc(e.message)}</p><button onclick="location.reload()">Try again</button></div>`;
		}
	}
	window.addEventListener('hashchange', route);

	/* ---------- account ---------- */
	function authView(mode) {
		const signup = mode === 'signup';
		const src = (() => { try { return localStorage.getItem('ndc-src') || ''; } catch (e) { return ''; } })();
		view.innerHTML = `<div class="card" style="max-width:460px;margin:20px auto">
			<div class="tabs"><button class="${signup ? '' : 'on'}" data-go="#login">Log in</button><button class="${signup ? 'on' : ''}" data-go="#signup">Join the club</button></div>
			${signup ? `<p class="muted" style="margin-top:0">Membership is <b class="good">free until ${esc(fmtLongDate(cfg.freeUntil))}</b>. ${cfg.starter > 0 ? `You get ${cfg.starter} free welcome tokens to begin (free tokens, and anything won with them, can't be refunded).` : `Play for free (points and leaderboard). Buy tokens to play for tokens, and refund all your tokens at any time (minus ${cfg.cashoutFee}% service charge).`}</p>` : ''}
			${!cfg.open && !cfg.preview ? '<p class="notice">The club opens very soon. Players on the waiting list will get an email on opening day.</p>' : ''}
			<form class="stack" id="authForm" novalidate>
				${signup ? '<label>Player name <small>(other players see this)</small><input name="name" required maxlength="60" autocomplete="nickname"></label>' : ''}
				<label>Email<input name="email" type="email" required autocomplete="email" inputmode="email"></label>
				<label>Password ${signup ? '<small>(at least 8 characters)</small>' : ''}<input name="password" type="password" required minlength="8" autocomplete="${signup ? 'new-password' : 'current-password'}"></label>
				${signup ? `<label>WhatsApp number <small>(optional)</small><input name="phone" type="tel" maxlength="24" autocomplete="tel"></label>
				<label>City or state<input name="city" maxlength="60" autocomplete="address-level1"></label>
				<label>How did you hear about us?<select name="heard"><option value="">Choose…</option><option>Facebook</option><option>TikTok</option><option>YouTube</option><option>Instagram</option><option>WhatsApp</option><option>A friend</option><option>Newspaper</option><option>TV</option><option>Radio</option><option>Google</option><option>Other</option></select></label>` : ''}
				<input name="website" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true">
				<p class="err" id="authErr"></p>
				<button class="primary" type="submit">${signup ? 'Create my account' : 'Log in'}</button>
				${signup ? '<small class="muted">We send you a welcome email. If you don\'t see it, look in your Junk or Spam folder and mark it "Not spam".</small>' : ''}
				${signup ? '' : '<a href="#forgot" class="muted" style="font-size:.88rem">Forgot your password?</a>'}
			</form></div>`;
		view.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => { location.hash = b.dataset.go; }));
		document.getElementById('authForm').addEventListener('submit', async (e) => {
			e.preventDefault();
			const f = Object.fromEntries(new FormData(e.target));
			if (signup) f.src = src;
			const btn = e.target.querySelector('button[type=submit]'); btn.disabled = true;
			try {
				await post(signup ? 'signup' : 'login', f);
				await refreshMe();
				const after = sessionStorage.getItem('ndc-after'); sessionStorage.removeItem('ndc-after');
				const target = after && !after.startsWith('#login') && !after.startsWith('#signup') ? after : '#lobby';
				if (location.hash === target) route(); else location.hash = target; // same address (e.g. the Lobby link): show it now
				if (signup) toast('Welcome to the club! 🎉');
			} catch (err) { document.getElementById('authErr').textContent = err.message; btn.disabled = false; }
		});
	}
	function fmtLongDate(d) { try { return new Date(d + 'T12:00:00Z').toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' }); } catch (e) { return d; } }

	function forgotView() {
		view.innerHTML = `<div class="card" style="max-width:460px;margin:20px auto"><h2>Forgot your password?</h2>
			<p class="muted">Enter your email and we'll send you a link to choose a new password.</p>
			<form class="stack" id="fForm"><label>Email<input name="email" type="email" required autocomplete="email"></label>
			<p class="err" id="fErr"></p><button class="primary">Send the link</button></form></div>`;
		document.getElementById('fForm').addEventListener('submit', async (e) => {
			e.preventDefault();
			try { await post('reset_request', Object.fromEntries(new FormData(e.target))); view.querySelector('.card').innerHTML = '<h2>Check your email 📧</h2><p class="muted">If an account exists for that address, a reset link is on its way (check spam too). The link works for 1 hour.</p>'; }
			catch (err) { document.getElementById('fErr').textContent = err.message; }
		});
	}
	function resetView(token) {
		view.innerHTML = `<div class="card" style="max-width:460px;margin:20px auto"><h2>Choose a new password</h2>
			<form class="stack" id="rForm"><label>New password <small>(at least 8 characters)</small><input name="password" type="password" minlength="8" required autocomplete="new-password"></label>
			<p class="err" id="rErr"></p><button class="primary">Save and log in</button></form></div>`;
		document.getElementById('rForm').addEventListener('submit', async (e) => {
			e.preventDefault();
			try { await post('reset_do', { token, password: e.target.password.value }); await refreshMe(); toast('Password changed ✔'); location.hash = '#lobby'; }
			catch (err) { document.getElementById('rErr').textContent = err.message; }
		});
	}
	function closedView() {
		view.innerHTML = `<div class="card" style="max-width:560px;margin:20px auto"><h2>Almost there! ⏳</h2><p>Hello ${esc(me.name)}, the club opens very soon. We'll email you on opening day.</p>
			<p class="muted">Meanwhile, sharpen your skills against the computer.</p><a class="btn-primary" style="display:inline-block;padding:.6rem .9rem;border-radius:10px;text-decoration:none" href="./">Play the computer</a></div>`;
	}

	/* ---------- lobby ---------- */
	/* ---------- Lobby (Play members live): looks like the home page, the board on the left;
	   on the right, two tabs: challenge a member, or invite a friend on WhatsApp; the two rooms; live games to watch ---------- */
	async function playView() {
		let liveT = null, tab = 'members', room = 'open';
		const challengeCard = () => `
				<div class="card">
					<div class="tabs2" role="tablist"><button role="tab" data-tab="members" class="on">⚔️ Challenge a member</button><button role="tab" data-tab="whatsapp">📲 Invite a friend</button></div>
					<div class="rooms"><span class="muted">Room:</span><button data-room="open" class="on">Open room</button><button data-room="executive">Executive room <small>${cfg.execPoints}+ pts</small></button></div>
					${cfg.money ? `<label>Play for tokens? <small>(both players put in the same number of tokens. ${cfg.rake > 0 ? `The winner gets ${100 - cfg.rake}% of them, the club keeps ${cfg.rake}%` : 'The winner takes all'}.)</small><select id="stake">${[0, 1, 2, 5, 10, 20, 50].filter((n) => n <= cfg.maxStake).map((n) => `<option value="${n}">${n ? n + ' token' + (n > 1 ? 's' : '') + ' each' : 'No, just for points'}</option>`).join('')}</select></label>` : ''}
					<div id="tabMembers">
						<button class="primary full" id="openCh">Post a challenge to all members</button>
						<div id="othersWrap" hidden><h4>Players waiting for an opponent</h4><div class="list" id="challenges"></div></div>
						<h4>Members online</h4><div class="list online-list short" id="players"><p class="muted">Loading…</p></div>
					</div>
					<div id="tabWa" hidden>
						<p class="muted" style="margin:.2rem 0 .6rem">Send a link on WhatsApp. Your friend taps it, joins free and plays you straight away.</p>
						<button class="primary full wa" id="linkCh">📲 Send a WhatsApp invite</button>
					</div>
					<div id="myCh"></div><p class="err" id="chErr"></p><p class="muted" id="freeLeft" style="margin:0"></p>
				</div>`;
		const joinCard = `<div class="card"><h3 style="margin-top:0">⚔️ Play members live</h3>
					<p style="margin:.2rem 0 .9rem">Join the club free to challenge members, invite your friends on WhatsApp, play in the Open and Executive rooms and enter tournaments.</p>
					<a class="btn-primary" href="#signup" data-after="#play" style="display:block;text-align:center;padding:.7rem 1rem;border-radius:10px;text-decoration:none">Join the club free</a>
					<p style="margin:.7rem 0 0;text-align:center">Already a member? <a href="#login" data-after="#play">Log in</a></p>
				</div>`;
		view.innerHTML = `<div class="game lobby">
			<div class="board-col">
				<div class="pbar" id="cpuTop"></div><div id="board" class="board"></div><div class="pbar" id="cpuBot"></div>
				<div class="card practice"><div class="gstatus" id="cpuStat"></div>
					<div class="row" style="margin-top:8px"><span class="muted">🤖 Practise against the computer while you wait:</span>
					<select id="lvl" aria-label="Level"><option value="1">Easy</option><option value="2" selected>Medium</option><option value="3">Hard</option><option value="4">Master 🏆</option></select>
					<select id="sideSel" aria-label="Colour"><option value="w">White</option><option value="b">Black</option></select>
					<button class="small" id="cpuNew">New game</button></div></div>
			</div>
			<aside class="side">
				${me ? challengeCard() : joinCard}
				<div class="card"><h3 style="margin-top:0">👀 Watch live games</h3><div class="list" id="liveMini"><p class="muted">Loading…</p></div><a href="#live" style="display:inline-block;margin-top:8px">See all live games ▶</a></div>
			</aside></div>`;

		/* --- game against the computer (runs in the browser, no server) --- */
		const LV = { 1: 'Easy', 2: 'Medium', 3: 'Hard', 4: 'Master' };
		const cpu = { state: null, side: 'w', level: 2, lastMove: null, ended: null, req: 0, thinking: false, tracked: false, you: 0, them: 0, count: 0, timer: null };
		const stopCount = () => { clearInterval(cpu.timer); cpu.timer = null; };
		if (!cpuWorker) { try { cpuWorker = new Worker('src/ai-worker.js?v=4'); } catch (e) { cpuWorker = null; } }
		const lvlEl = document.getElementById('lvl'), sideEl = document.getElementById('sideSel');
		try { lvlEl.value = localStorage.getItem('ndc-lvl') || '2'; } catch (e) { /* private mode */ }
		const trackCpu = (ev) => post('track', { ev, level: cpu.level }).catch(() => {});
		const bv = window.BoardView(document.getElementById('board'), {
			onStep: (m) => Sound.play(m.captures.length ? 'capture' : 'move'),
			onRender: (info) => { if (!cpu.ended && !cpu.thinking && info.selecting) setStat('Keep jumping! Tap the next glowing square.'); },
			onMove: (move) => {
				if (!cpu.tracked) { cpu.tracked = true; trackCpu('start'); }
				Sound.play(move.captures.length ? 'capture' : 'move');
				cpu.state = D.applyMove(cpu.state, move); cpu.lastMove = move; afterMove();
			},
		});
		const setStat = (t, small) => {
			const score = `<small>Match: <b>You ${cpu.you} – ${cpu.them} Computer</b></small>`;
			document.getElementById('cpuStat').innerHTML = t + (small ? `<small>${small}</small>` : '') + score;
		};
		function draw() {
			bv.set(cpu.state, { lastMove: cpu.lastMove, flipped: cpu.side === 'b', myColor: cpu.ended || cpu.thinking ? null : cpu.side });
			const opp = cpu.side === 'w' ? 'b' : 'w';
			const cnt = D.count(cpu.state.board), n = (c) => cnt[c];
			document.getElementById('cpuTop').innerHTML = `<span class="nm"><span class="seed-ico ${opp}"></span>Computer <small>${LV[cpu.level]}</small></span><span>${n(opp)} seeds</span>`;
			document.getElementById('cpuBot').innerHTML = `<span class="nm"><span class="seed-ico ${cpu.side}"></span>${esc(me ? me.name : 'You')}</span><span>${n(cpu.side)} seeds</span>`;
			if (cpu.ended) {
				const nextWhite = cpu.side === 'w' ? 'the computer takes White and starts' : 'you take White and start';
				setStat(cpu.ended === 'draw' ? 'Draw!' : cpu.ended === cpu.side ? 'You win! 🎉' : 'The computer wins.',
					`Next game: you switch sides, so ${nextWhite}.<span class="row" style="margin-top:8px">${cpu.timer ? `<button class="small primary" data-cpu="next">Start now (${cpu.count})</button><button class="small" data-cpu="stay">Stay on this board</button>` : '<button class="small primary" data-cpu="next">Next game</button>'}</span>`);
			}
			else if (cpu.thinking) setStat('The computer is thinking…');
			else setStat(cpu.state.turn === cpu.side ? 'Your turn' : '…', cpu.state.turn === cpu.side ? 'Tap a seed, then the square to move to.' : '');
		}
		function afterMove() {
			const res = D.result(cpu.state);
			if (res) {
				cpu.ended = res;
				if (cpu.tracked) trackCpu(res === 'draw' ? 'draw' : res === cpu.side ? 'win' : 'loss');
				if (res !== 'draw') { if (res === cpu.side) cpu.you++; else cpu.them++; }
				// Like the home page: the next game starts by itself after 8 seconds, with sides swapped.
				stopCount(); cpu.count = 8;
				cpu.timer = setInterval(() => { cpu.count--; if (cpu.count <= 0) nextCpuGame(); else draw(); }, 1000);
				Sound.play(res === cpu.side ? 'win' : res === 'draw' ? 'move' : 'lose');
				draw(); return;
			}
			draw(); cpuTurn();
		}
		function cpuTurn() {
			if (cpu.ended || cpu.state.turn === cpu.side) return;
			cpu.thinking = true; draw();
			const id = ++cpu.req, snap = cpu.state;
			const finish = (move) => {
				if (id !== cpu.req || cpu.state !== snap) return; // reply for an older position
				bv.animate(move, () => { if (id !== cpu.req) return; cpu.thinking = false; cpu.state = D.applyMove(cpu.state, move); cpu.lastMove = move; afterMove(); });
			};
			if (cpuWorker) { cpuWorker.onmessage = (e) => { if (e.data && e.data.id === id) finish(e.data.move); }; cpuWorker.postMessage({ state: snap, level: cpu.level, id }); }
			else if (window.DraughtsAI) setTimeout(() => finish(window.DraughtsAI.chooseMove(snap, cpu.level)), 30);
		}
		function nextCpuGame() { stopCount(); sideEl.value = cpu.side === 'w' ? 'b' : 'w'; newCpuGame(true); }
		function newCpuGame(keepMatch) {
			stopCount(); if (keepMatch !== true) { cpu.you = 0; cpu.them = 0; }
			cpu.req++; cpu.level = +lvlEl.value; cpu.side = sideEl.value; cpu.state = D.newGame(); cpu.lastMove = null; cpu.ended = null; cpu.thinking = false; cpu.tracked = false;
			if (cpu.side === 'b') { cpu.tracked = true; trackCpu('start'); }
			draw(); cpuTurn();
		}
		document.getElementById('cpuNew').onclick = () => newCpuGame();
		document.getElementById('cpuStat').onclick = (e) => {
			const b = e.target.closest('[data-cpu]'); if (!b) return;
			if (b.dataset.cpu === 'next') nextCpuGame();
			if (b.dataset.cpu === 'stay') { stopCount(); draw(); }
		};
		lvlEl.onchange = () => { try { localStorage.setItem('ndc-lvl', lvlEl.value); } catch (e) { /* private mode */ } newCpuGame(); };
		sideEl.onchange = () => newCpuGame();
		gameCtl = { stop() { cpu.req++; stopCount(); clearTimeout(liveT); } }; // leaving the lobby: ignore a late computer reply, stop the timers
		newCpuGame();

		/* --- live games to watch --- */
		async function loadLive() {
			try {
				const r = await get('live');
				document.getElementById('liveMini').innerHTML = r.games.length ? r.games.slice(0, 4).map((g) => `<a class="item" style="text-decoration:none;color:inherit" href="#watch=${g.id}"><div class="who"><b>${esc(g.white?.name || '?')} vs ${esc(g.black?.name || '?')}</b><small>${g.moves} moves${g.tournament ? ' · Tournament' : ''}${g.room === 'executive' ? ' · Executive' : ''}</small></div><span class="badge">Watch ▶</span></a>`).join('')
					: '<p class="muted" style="margin:0">No games being played right now.</p>';
			} catch (e) { /* next time */ }
			liveT = setTimeout(loadLive, 8000);
		}
		loadLive();

		if (!me) { // visitors: board, practice and live games; "Join free" for the rest
			view.onclick = (e) => { const a = e.target.closest('[data-after]'); if (a) { try { sessionStorage.setItem('ndc-after', a.dataset.after); } catch (er) { /* ignore */ } } };
			return;
		}

		/* --- tabs and rooms --- */
		const setTab = (t) => { tab = t; view.querySelectorAll('[data-tab]').forEach((b) => b.classList.toggle('on', b.dataset.tab === t)); document.getElementById('tabMembers').hidden = t !== 'members'; document.getElementById('tabWa').hidden = t !== 'whatsapp'; };
		const setRoom = (r) => { room = r; view.querySelectorAll('[data-room]').forEach((b) => b.classList.toggle('on', b.dataset.room === r)); };
		const opts = () => ({ stake: +(document.getElementById('stake')?.value || 0), room });
		const err = (m) => { document.getElementById('chErr').textContent = m; };
		document.getElementById('openCh').onclick = async () => { err(''); try { await post('challenge', opts()); toast('Challenge posted. Waiting for a player…'); poll(); } catch (e) { err(e.message); } };
		document.getElementById('linkCh').onclick = async () => {
			err('');
			try {
				const r = await post('challenge', opts());
				const text = `I challenge you to a game of Nigerian draughts on Naija Draft Club! ${opts().stake ? `Stake: ${opts().stake} tokens. ` : ''}Tap to play 👉 ${r.link}`;
				window.open('https://wa.me/?text=' + encodeURIComponent(text), '_blank', 'noopener');
				poll();
			} catch (e) { err(e.message); }
		};


		/* --- challenges and members online --- */
		const seen = new Set();
		async function poll() {
			clearTimeout(timer);
			try {
				const r = await get('lobby');
				if (me) { me.tokens = r.tokens; drawNav(); }
				if (r.myGame && location.hash === '#play') { location.hash = '#game=' + r.myGame; return; }
				document.getElementById('freeLeft').innerHTML = r.freeLeft === null || r.freeLeft === undefined ? '' : `Free games left today: <b class="${r.freeLeft ? 'good' : 'bad'}">${r.freeLeft} of ${r.freeDay}</b>${cfg.money ? '. Games for tokens: no limit.' : ''}`;
				document.getElementById('myCh').innerHTML = r.challenges.filter((c) => c.mine).map((c) => `<div class="notice row" style="justify-content:space-between">⏳ Your challenge is posted${c.stake ? ` (${c.stake} token${c.stake > 1 ? 's' : ''} each)` : ''}${c.room === 'executive' ? ' in the Executive room' : ''}. Waiting for an opponent… <button class="small danger" data-cancel="${c.code}">Cancel</button></div>`).join('');
				const others = r.challenges.filter((c) => !c.mine);
				document.getElementById('othersWrap').hidden = !others.length;
				document.getElementById('challenges').innerHTML = others.map((c) => `<div class="item"><div class="who"><b>${esc(c.from.name)}${c.toMe ? ' <span class="badge">to you</span>' : ''}</b>
					<small>${c.stake ? c.stake + ' tokens each' : 'For points'} · ${c.room === 'executive' ? 'Executive room' : 'Open room'}</small></div>
					<button class="small primary" data-accept="${c.code}">Play</button></div>`).join('');
				document.getElementById('players').innerHTML = r.players.length ? r.players.map((p) => `<div class="item"><div class="who"><b><span class="dot ${p.playing ? 'busy' : ''}"></span>${esc(p.name)}</b><small>${esc(p.city || '')} · ${p.points} pts${p.playing ? ' · playing' : ''}</small></div>
					${p.playing ? '' : `<button class="small" data-ch="${p.id}">Challenge</button>`}</div>`).join('') : '<p class="muted" style="margin:0">No other member is online right now. Post a challenge, or invite a friend on WhatsApp.</p>';
				others.filter((c) => c.toMe && !seen.has(c.code)).forEach((c) => { seen.add(c.code); Sound.play('ping'); toast(`${c.from.name} challenges you!`); });
			} catch (e) { if (e.status === 403 && e.data && e.data.closed) return closedView(); }
			timer = setTimeout(poll, 3000);
		}
		view.onclick = async (e) => {
			const t = e.target.closest('button'); if (!t) return;
			if (t.dataset.tab) { setTab(t.dataset.tab); return; }
			if (t.dataset.room) { setRoom(t.dataset.room); return; }
			if (!t.dataset.ch && !t.dataset.cancel && !t.dataset.accept) return;
			try {
				if (t.dataset.ch) { await post('challenge', { ...opts(), to: +t.dataset.ch }); toast('Challenge sent!'); }
				if (t.dataset.cancel) await post('cancel_challenge', { code: t.dataset.cancel });
				if (t.dataset.accept) { const r = await post('accept', { code: t.dataset.accept }); location.hash = '#game=' + r.game; return; }
				poll();
			} catch (er) { toast(er.message); }
		};
		poll();
	}

	async function challengeLink(code) {
		const c = await get('challenge_info', { code });
		if (c.game) { location.hash = '#watch=' + c.game; return; }
		view.innerHTML = `<div class="card" style="max-width:480px;margin:20px auto;text-align:center"><h2>⚔️ ${esc(c.from)} challenges you!</h2>
			<p class="muted">${c.stake ? c.stake + ' tokens each' : 'A game for points'} · ${c.room === 'executive' ? 'Executive room' : 'Open room'}</p>
			${c.status !== 'open' ? '<p class="bad">This challenge is no longer open.</p><a href="#play">Play members live</a>' : me
				? '<button class="primary" id="acc">Accept and play</button><p class="err" id="aErr"></p>'
				: '<p>Log in or join the club (free) to accept.</p><div class="row" style="justify-content:center"><a href="#signup" class="btn-primary" style="padding:.6rem .9rem;border-radius:10px;text-decoration:none">Join free</a><a href="#login">Log in</a></div>'}</div>`;
		if (!me) sessionStorage.setItem('ndc-after', '#c=' + code);
		const b = document.getElementById('acc');
		if (b) b.onclick = async () => { try { const r = await post('accept', { code }); location.hash = '#game=' + r.game; } catch (e) { document.getElementById('aErr').textContent = e.message; } };
	}

	/* ---------- live game (playing or watching) ---------- */
	async function gameView(id, watching) {
		view.innerHTML = `<div class="game"><div class="board-col">
				<div class="pbar" id="topBar"></div><div id="board" class="board"></div><div class="pbar" id="botBar"></div>
			</div><aside class="side">
				<div class="card"><div class="gstatus" id="gstat">Loading…</div><div class="row" id="gbtns" style="margin-top:10px"></div></div>
				<div class="card" id="banterCard" hidden><h3>Banter</h3><div class="banter" id="banter"></div><div class="banter emojis" id="emojis" style="margin-top:8px"></div></div>
				<div class="card"><h3>Share</h3><div class="row"><button id="shareW">📣 Invite people to watch</button><a href="stream.html?id=${id}" target="_blank" rel="noopener">🎥 Stream mode</a></div></div>
			</aside></div>`;
		let g = null, ply = -1, ev = 0, myColor = '', ended = false, pollT = null, clockT = null, sending = false, stopped = false;
		const bv = window.BoardView(document.getElementById('board'), {
			onStep: (m) => Sound.play(m.captures.length ? 'capture' : 'move'),
			onRender: (info) => { if (g && !ended) status(info); },
			onMove: async (move) => {
				sending = true;
				try { const r = await post('move', { id, ply, move }); ply = r.ply; }
				catch (e) { toast(e.message); ply = -1; }
				sending = false; tick(true);
			},
		});
		const banterEl = document.getElementById('banter');
		const emojiEl = document.getElementById('emojis');
		banterEl.innerHTML = BANTER.map((t, i) => `<button data-b="${i}">${esc(t)}</button>`).join('');
		emojiEl.innerHTML = EMOJI.map((t, i) => `<button data-e="${i}" aria-label="emoji">${t}</button>`).join('');
		document.getElementById('banterCard').addEventListener('click', async (e) => {
			const b = e.target.closest('button'); if (!b) return;
			try { await post('banter', { id, kind: b.dataset.e !== undefined ? 'emoji' : 'banter', n: +(b.dataset.e ?? b.dataset.b) }); tick(true); } catch (er) { toast(er.message); }
		});
		document.getElementById('shareW').onclick = () => {
			const text = g ? `Watch ${g.white.name} vs ${g.black.name} live on Naija Draft Club 👉 ${location.origin}${location.pathname}#watch=${id}` : '';
			window.open('https://wa.me/?text=' + encodeURIComponent(text), '_blank', 'noopener');
		};
		const fmt = (ms) => { const s = Math.ceil(ms / 1000); return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`; };
		let clockBase = null;
		function drawBars() {
			const bottom = myColor || 'w', top = bottom === 'w' ? 'b' : 'w';
			const bar = (c) => { const p = c === 'w' ? g.white : g.black; return `<span class="nm"><span class="seed-ico ${c}"></span>${esc(p ? p.name : '?')} <small>${p ? p.points + ' pts' : ''}</small></span><span class="clock" id="clk-${c}"></span>`; };
			document.getElementById('topBar').innerHTML = bar(top);
			document.getElementById('botBar').innerHTML = bar(bottom);
			drawClocks();
		}
		function drawClocks() {
			if (!g || !clockBase) return;
			const run = g.status === 'active' && !bv.busy ? bv.state.turn : null;
			for (const c of ['w', 'b']) {
				const el = document.getElementById('clk-' + c); if (!el) continue;
				let ms = clockBase.clock[c];
				if (run === c && c === clockBase.turn) ms -= Date.now() - clockBase.at;
				ms = Math.max(0, ms);
				el.textContent = fmt(ms);
				el.className = 'clock' + (run === c ? ' run' : '') + (ms < 30000 && g.status === 'active' ? ' low' : '');
			}
		}
		function bubble(color, html, emoji) {
			const bar = document.getElementById((myColor || 'w') === color ? 'botBar' : 'topBar');
			if (!bar) return;
			bar.querySelectorAll('.bubble').forEach((b) => b.remove());
			const b = document.createElement('div'); b.className = 'bubble' + (emoji ? ' emoji' : ''); b.innerHTML = html; bar.appendChild(b);
			setTimeout(() => b.remove(), 4000);
		}
		function status(info) {
			const st = document.getElementById('gstat'), btns = document.getElementById('gbtns');
			if (!st || !g) return;
			if (g.status !== 'active') {
				const res = g.result === 'draw' ? 'Draw' : `${g.result === 'w' ? g.white.name : g.black.name} wins!`;
				const why = { win: 'No moves left for the other side.', time: 'Time ran out.', resign: 'The other player resigned.', agreed: 'Draw agreed.', few: 'Only 1 or 2 seeds each, 4 moves without a capture.', quiet: '25 moves each without a capture.' }[g.reason] || '';
				const mine = myColor && g.result !== 'draw' ? (g.result === myColor ? ' 🎉' : '') : '';
				st.innerHTML = `${esc(res)}${mine}<small>${why}${g.stake ? ` · Stake: ${g.stake} tokens each` : ''}</small>`;
				btns.innerHTML = watching ? '<a href="#live">More live games</a>' : '<a href="#play" class="btn-primary" style="padding:.6rem .9rem;border-radius:10px;text-decoration:none">Play another member</a> <a href="./">Home</a>';
				return;
			}
			const turnName = bv.state.turn === 'w' ? g.white.name : g.black.name;
			const yours = myColor && bv.state.turn === myColor;
			st.innerHTML = (yours ? 'Your move' : `${esc(turnName)} to play`) + (info && info.selecting ? '<small>Keep jumping! Tap the next glowing square.</small>' : info && info.mustCapture ? '<small>A capture is compulsory.</small>' : '') +
				(g.stake ? `<small>Stake: ${g.stake} tokens each</small>` : '') + (g.drawOffer && g.drawOffer !== myColor && myColor ? '<small class="good">Your opponent offers a draw.</small>' : '');
			if (watching || !myColor) { btns.innerHTML = '<span class="muted">You are watching.</span>'; return; }
			btns.innerHTML = (g.drawOffer && g.drawOffer !== myColor ? '<button class="small primary" data-d="accept">Accept draw</button><button class="small" data-d="decline">Decline</button>'
				: g.drawOffer === myColor ? '<span class="muted">Draw offered…</span>' : '<button class="small" data-d="offer">Offer a draw</button>') + '<button class="small danger" id="resign">Resign</button>';
		}
		document.getElementById('gbtns').addEventListener('click', async (e) => {
			const b = e.target.closest('button'); if (!b) return;
			try {
				if (b.id === 'resign') { if (!confirm('Resign this game?')) return; await post('resign', { id }); }
				if (b.dataset.d) await post('draw', { id, do: b.dataset.d });
				tick(true);
			} catch (er) { toast(er.message); }
		});
		async function tick(now) {
			clearTimeout(pollT);
			if (stopped) return;
			try {
				const r = await get('game', { id, since: ply, ev });
				const first = !g;
				g = r;
				if (first) {
					myColor = watching ? '' : r.me;
					document.getElementById('banterCard').hidden = !myColor;
					bv.set(r.state, { lastMove: r.last || null, flipped: myColor === 'b', myColor: myColor || null });
					ply = r.ply; drawBars();
				} else if (!sending) {
					if (r.moves.length && r.ply === ply + r.moves.length && !bv.busy) {
						// Show each new move jump by jump.
						const queue = r.moves.slice();
						const next = () => { const m = queue.shift(); if (!m) { bv.set(r.state, { myColor: myColor || null }); status(); return; } bv.animate(m.move, next); };
						ply = r.ply; next();
					} else if (r.ply !== ply && !bv.busy) {
						bv.set(r.state, { lastMove: null, myColor: myColor || null }); ply = r.ply;
					}
				}
				clockBase = { clock: r.clock, turn: r.state.turn, at: Date.now() - (Date.now() % 1) };
				for (const e of r.events) {
					ev = Math.max(ev, e.id);
					const color = g.white && e.user === g.white.id ? 'w' : 'b';
					if (e.kind === 'banter' && BANTER[+e.p]) bubble(color, esc(BANTER[+e.p]));
					if (e.kind === 'emoji' && EMOJI[+e.p]) bubble(color, EMOJI[+e.p], true);
					if (e.kind === 'draw' && !first) bubble(color, '🤝 Draw?');
				}
				if (r.status !== 'active' && !ended) {
					ended = true;
					if (!first && myColor) Sound.play(r.result === myColor ? 'win' : r.result === 'draw' ? 'move' : 'lose');
					bv.set(r.state, { myColor: null });
					refreshMe().catch(() => {});
				}
				status();
				drawClocks();
			} catch (e) { if (e.status === 404) { view.innerHTML = '<div class="card"><p>Game not found.</p><a href="#play">Play members live</a></div>'; return; } }
			if (!ended) pollT = setTimeout(tick, document.hidden ? 5000 : 2000);
		}
		clockT = setInterval(drawClocks, 250);
		gameCtl = { stop() { stopped = true; clearTimeout(pollT); clearInterval(clockT); } };
		tick(true);
	}

	/* ---------- live now, leaderboard ---------- */
	async function liveView() {
		view.innerHTML = '<div class="card"><h2>🔴 Live now</h2><p class="muted" style="margin-top:0">Watch members play right now. Tap a game to watch it move by move.</p><div class="list" id="liveList">Loading…</div></div>';
		const load = async () => {
			const r = await get('live');
			document.getElementById('liveList').innerHTML = r.games.length ? r.games.map((g) => `<a class="item" style="text-decoration:none;color:inherit" href="#watch=${g.id}"><div class="who"><b>${esc(g.white?.name)} vs ${esc(g.black?.name)}</b>
				<small>${g.moves} moves${g.stake ? ` · ${g.stake} tokens` : ''}${g.room === 'executive' ? ' · Executive' : ''}${g.tournament ? ' · Tournament' : ''}</small></div><span class="badge">Watch ▶</span></a>`).join('')
				: '<p class="muted">No games right now. Check back soon, or <a href="#play">start one</a>!</p>';
			timer = setTimeout(load, 8000);
		};
		load();
	}
	async function leaderboardView() {
		const r = await get('leaderboard');
		view.innerHTML = `<div class="card"><h2>🏆 Leaderboard</h2><p class="muted" style="margin-top:0">Points: win ${r.points.win}, draw ${r.points.draw}, loss ${r.points.loss}. ${r.execPoints} points opens the Executive room.</p>
			<div class="table-wrap"><table><tr><th>#</th><th>Player</th><th>City</th><th>Points</th><th>W</th><th>L</th><th>D</th></tr>
			${r.players.map((p, i) => `<tr><td>${i + 1}</td><td><b>${esc(p.name)}</b>${p.points >= r.execPoints ? ' <span class="badge">Executive</span>' : ''}</td><td>${esc(p.city)}</td><td><b>${p.points}</b></td><td>${p.wins}</td><td>${p.losses}</td><td>${p.draws}</td></tr>`).join('') || '<tr><td colspan="7" class="muted">No games played yet.</td></tr>'}
			</table></div></div>`;
	}

	/* ---------- tournaments ---------- */
	// A prize can be a gift ("Brand new laptop"), Naira, or both.
	const prizeText = (t, i) => [t.items && t.items[i] ? t.items[i] : '', t.prizes[i] ? ngn(t.prizes[i]) : ''].filter(Boolean).join(' + ');
	// "Sat 12 Dec, 8:00pm" -> date "Sat 12 Dec" and time "8pm"
	const dPart = (l) => l.split(', ')[0], tPart = (l) => (l.split(', ')[1] || '').replace(':00', '');
	// One clear line: when the games are played.
	const whenText = (t) => {
		if (!t.schedule.length) return t.startsAt ? esc(t.startsAt) : '';
		const a = t.schedule[0].label, b = t.schedule[t.schedule.length - 1].label;
		const same = t.schedule.every((s) => tPart(s.label) === tPart(a));
		if (t.schedule.length === 1) return esc(a);
		if (dPart(a) === dPart(b)) return `${esc(dPart(a))}, from ${esc(tPart(a))}`;
		return `${esc(dPart(a))} to ${esc(dPart(b))}${same ? `, ${esc(tPart(a))} each evening` : ''}`;
	};
	// Two clearly separate lines: registration (from - to) and the tournament itself (from - to).
	const regLine = (t) => t.status === 'registration' ? `📝 <b>Registration:</b> open now${t.regClose ? ` until ${esc(dPart(t.regClose.label))}, ${esc(tPart(t.regClose.label))}` : ''}`
		: t.status === 'postponed' ? `📝 <b>Moved to ${esc(t.postponeTo || 'a later date')}:</b> registrations are kept. We will email the new dates.` : '📝 <b>Registration:</b> closed';
	// "Goes ahead with at least 300 club members: 120 so far" (only for a tournament with a minimum, before it starts).
	const membersLine = () => ''; // the minimum of club members is private (management only, in Admin)
	const playLine = (t) => whenText(t) && t.status !== 'postponed' ? `🏆 <b>Tournament:</b> ${whenText(t)}` : '';
	const statusText = (t) => t.status === 'registration' ? (t.regClose ? `Registration open until ${esc(dPart(t.regClose.label))}, ${esc(tPart(t.regClose.label))}` : 'Registration open') : t.status === 'running' ? 'Playing round ' + t.round : t.status === 'postponed' ? `Moved to ${esc(t.postponeTo || 'a later date')}` : 'Finished';
	const prizeList = (t) => [0, 1, 2].map((i) => prizeText(t, i) && `${['🥇', '🥈', '🥉'][i]} ${esc(prizeText(t, i))}`).filter(Boolean).join(' · ');
	async function tournamentsView() {
		const r = await get('tournaments');
		view.innerHTML = `<div class="card"><h2>🏅 Tournaments</h2><div class="list">${r.tournaments.map((t) => `<div class="item"><div class="who"><b><a href="#t=${t.id}">${esc(t.name)}</a></b>
			<small class="tlines"><span>${regLine(t)}</span>${playLine(t) ? `<span>${playLine(t)}</span>` : ''}${membersLine(t)}<span>${t.status === 'registration' ? '' : statusText(t) + ' · '}${t.players}/${t.maxPlayers} players · ${t.entryTokens ? `Entry ${t.entryTokens} tokens` : 'Free entry'}${t.room === 'executive' ? ' · Executive' : ''}</span>${prizeList(t) ? `<span>${prizeList(t)}</span>` : ''}</small></div>
			${t.status === 'registration' && me ? (t.joined ? `<button class="small" data-leave="${t.id}">Leave</button>` : `<button class="small primary" data-join="${t.id}">Join</button>`) : `<a href="#t=${t.id}">View</a>`}</div>`).join('') || '<p class="muted">No tournaments yet. Watch this space!</p>'}</div></div>`;
		view.onclick = async (e) => {
			const b = e.target.closest('button'); if (!b) return;
			try { if (b.dataset.join) await post('t_join', { id: +b.dataset.join }); if (b.dataset.leave) await post('t_leave', { id: +b.dataset.leave }); tournamentsView(); refreshMe(); }
			catch (er) { toast(er.message); }
		};
	}
	async function tournamentView(id) {
		const r = await get('tournament', { id });
		const t = r.tournament;
		const rounds = {};
		r.matches.forEach((m) => { (rounds[m.round] = rounds[m.round] || []).push(m); });
		const nRounds = Object.keys(rounds).length;
		// My next match: who and when (scheduled rounds), or "playing now".
		let myNext = '';
		if (me && t.status === 'running') {
			const mine = r.matches.find((m) => m.status !== 'done' && ((m.p1 && m.p1.id === me.id) || (m.p2 && m.p2.id === me.id)));
			if (mine) {
				const opp = mine.p1 && mine.p1.id === me.id ? mine.p2 : mine.p1;
				const at = t.schedule.find((s) => s.round === mine.round);
				myNext = mine.status === 'playing' ? `Your match against <b>${esc(opp ? opp.name : '?')}</b> is on now! <a href="#game=${mine.game}">Play</a>`
					: `Your next match: <b>${esc(opp ? opp.name : 'bye')}</b>${at ? ` on <b>${esc(at.label)}</b> (Nigerian time). Be online a few minutes before; your game opens by itself` : ''}.`;
			}
		}
		const rname = (n) => { const left = Math.max(...Object.keys(rounds).map(Number)) - n; return left === 0 && t.status === 'finished' ? 'Final' : `Round ${n}`; };
		view.innerHTML = `<div class="card"><h2>${esc(t.name)}</h2><p class="muted tlines" style="margin-top:0"><span>${regLine(t)}</span>${playLine(t) ? `<span>${playLine(t)}</span>` : ''}${membersLine(t)}<span>${t.status === 'registration' ? '' : statusText(t) + ' · '}${t.entryTokens ? `Entry ${t.entryTokens} tokens` : 'Free entry'} · Knockout</span></p>${prizeList(t) ? `<p class="prizes">${prizeList(t)}</p>` : ''}
			${myNext ? `<div class="notice">${myNext}</div>` : ''}
			${t.status === 'postponed' && me && r.players.some((p) => p.id === me.id) ? '<p class="good" style="margin:.2rem 0 .8rem"><b>✔ You are registered.</b> Your place is kept for the new dates.</p>' : ''}
			${t.status === 'registration' ? (me
				? (r.players.some((p) => p.id === me.id)
					? `<p class="good" style="margin:.2rem 0 .8rem"><b>✔ You are registered.</b> We will email you your first match when registration closes (check your Junk folder too). Your match also shows here on this page. <button class="small" data-tleave="${t.id}">Leave</button></p>`
					: `<p style="margin:.2rem 0 .8rem"><button class="primary" data-tjoin="${t.id}">Register free</button></p>`)
				: `<p style="margin:.2rem 0 .8rem"><a class="btn-primary" href="#signup" data-after="#t=${t.id}" style="display:inline-block;padding:.6rem 1rem;border-radius:10px;text-decoration:none">Join the club free to register</a> <a href="#login" data-after="#t=${t.id}">Log in</a></p>`) : ''}
			${t.schedule.length ? `<details class="sched" ${t.status !== 'finished' ? 'open' : ''}><summary>Schedule (Nigerian time)</summary><ol class="plain">${t.schedule.map((s, i) => `<li class="${t.status === 'running' && t.round === s.round ? 'now' : ''}">${i + 1 === t.schedule.length ? 'Final and 3rd place' : i + 2 === t.schedule.length ? 'Semi-finals' : 'Round ' + s.round}: <b>${esc(s.label)}</b></li>`).join('')}</ol>${t.regClose && t.status === 'registration' ? `<small class="muted">When registration closes, the draw is made and every player gets an email with their opponent and time.</small>` : ''}</details>` : ''}
			${r.winners.length ? `<h3>🏆 Winners</h3><div class="list">${r.winners.map((w) => `<div class="item"><b>${['🥇', '🥈', '🥉'][w.place - 1]} ${esc(w.player?.name)}</b><span>${w.item ? '🎁 ' + esc(w.item) + (w.prize ? ' + ' : '') : ''}${w.prize ? ngn(w.prize) : ''}${w.net !== undefined && w.prize ? ` <small class="muted">(after tax ${ngn(w.net)}${w.paid ? ', paid' : ''})</small>` : ''}${w.net !== undefined && !w.prize && w.paid ? ' <small class="muted">(given)</small>' : ''}</span></div>`).join('')}</div>` : ''}
			${nRounds ? `<h3 style="margin-top:14px">Bracket</h3><div class="bracket">${Object.keys(rounds).map((n) => `<div class="round"><b class="muted">${rname(+n)}</b>${rounds[n].map((m) => `<div class="m">${m.slot >= 1000 ? '<small class="muted">3rd place</small>' : ''}
				<div class="${m.winner && m.p1 && m.winner === m.p1.id ? 'win' : ''}"><span>${m.p1 ? esc(m.p1.name) : '<i class="muted">bye</i>'}</span></div>
				<div class="${m.winner && m.p2 && m.winner === m.p2.id ? 'win' : ''}"><span>${m.p2 ? esc(m.p2.name) : '<i class="muted">bye</i>'}</span></div>
				${m.status === 'playing' ? `<a href="#watch=${m.game}">▶ Watch live</a>` : m.status === 'awaiting' ? '<small class="muted">Umpire confirming…</small>' : ''}${m.umpire ? `<small class="muted">Umpire: ${esc(m.umpire)}</small>` : ''}</div>`).join('')}</div>`).join('')}</div>`
				: `<h3>Players (${r.players.length})</h3><p>${r.players.map((p) => esc(p.name)).join(', ') || '<span class="muted">No one yet.</span>'}</p>`}
		</div>`;
		view.onclick = async (e) => {
			const a = e.target.closest('[data-after]'); if (a) sessionStorage.setItem('ndc-after', a.dataset.after);
			const b = e.target.closest('[data-tjoin],[data-tleave]'); if (!b) return;
			try {
				if (b.dataset.tjoin) { await post('t_join', { id: +b.dataset.tjoin }); toast('You are registered! ✔'); }
				else { if (!confirm('Leave this tournament?')) return; await post('t_leave', { id: +b.dataset.tleave }); }
				tournamentView(id);
			} catch (er) { toast(er.message); }
		};
		if (t.status === 'running') timer = setTimeout(() => tournamentView(id), 10000);
	}

	/* ---------- wallet ---------- */
	async function walletView() {
		const w = await get('wallet');
		me.tokens = w.tokens; drawNav();
		const kinds = { starter: 'Welcome tokens', purchase: 'Bought', stake: 'Stake held', stake_back: 'Stake returned', win: 'Game won', cashout: 'Cash-out', cashout_back: 'Cash-out returned', adjust: 'Adjustment', entry: 'Tournament entry', entry_back: 'Entry refunded' };
		view.innerHTML = `<div class="grid2"><div class="card"><h2>🪙 ${w.tokens} tokens</h2><p class="muted" style="margin-top:0">1 token = ${ngn(w.tokenNgn)}.</p>
				<p>Membership: ${w.member ? `<b class="good">active</b> until ${esc(fmtLongDate(w.memberUntil))}` : '<b class="bad">expired</b>'}</p>
				${w.paidMembership && (!w.member || w.memberUntil < new Date(Date.now() + 30 * 864e5).toISOString().slice(0, 10)) ? `<button id="payMem">${w.member ? 'Renew' : 'Pay'} membership (${ngn(w.membershipNgn)} / year)</button>` : ''}
				${w.money ? `<h3 style="margin-top:14px">Buy tokens</h3><p class="muted" style="margin:0 0 6px">Buy as many tokens as you want. 1 token = ${ngn(w.tokenNgn)}.</p><form class="row" id="buyF"><label style="display:flex;align-items:center;gap:8px">How many?<input name="tokens" type="number" min="1" value="1" style="max-width:120px"></label><b id="buyTotal">= ${ngn(w.tokenNgn)}</b><button class="primary">Buy</button></form><div id="buyOut"></div>
				<h3 style="margin-top:18px">Cash out</h3><p class="muted" style="margin:0">Refund all your tokens to your bank account at any time (minus ${w.cashoutFee}% service charge). You can refund <b>${w.refundable}</b> token${w.refundable === 1 ? '' : 's'} now.${w.tokens > w.refundable ? " Free welcome tokens, and tokens won with them, can't be refunded (they still play like normal tokens)." : ''}</p><form class="stack" id="coF"><label>How many tokens? <small id="coAmt"></small><input name="tokens" type="number" min="1" max="${w.refundable}" required></label>
				<label>Your bank<input name="bank" required maxlength="60" placeholder="e.g. GTBank"></label><label>Your account number (10 digits)<input name="account" required inputmode="numeric" maxlength="10" pattern="\\d{10}"></label>
				<label>Name on the account<input name="accountName" required maxlength="80"></label><p class="err" id="coErr"></p><button>Cash out</button></form>`
				: '<p class="notice">Buying tokens and cash-out will open soon. For now, games are for points.</p>'}
			</div><div class="card"><h3>Payments</h3><div class="list">${w.purchases.map((p) => `<div class="item"><span>${p.kind === 'membership' ? 'Membership' : p.tokens + ' tokens'} · ${ngn(p.amount_ngn)}<br><small class="muted">Ref ${esc(p.ref_code)} · ${fmtDate(p.created_at)}</small></span><span class="${p.status === 'approved' ? 'good' : p.status === 'rejected' ? 'bad' : 'muted'}">${p.status === 'pending' ? 'waiting for the bank transfer' : p.status === 'expired' ? 'cancelled (no payment received)' : p.status}</span></div>`).join('') || '<p class="muted">None yet.</p>'}</div>
			<h3 style="margin-top:14px">Cash-outs</h3><div class="list">${w.cashouts.map((c) => `<div class="item"><span>${c.tokens} tokens · ${ngn(c.amount_ngn)}<br><small class="muted">${fmtDate(c.created_at)}${c.note ? ' · ' + esc(c.note) : ''}</small></span><span class="${c.status === 'paid' ? 'good' : c.status === 'rejected' ? 'bad' : 'muted'}">${c.status}</span></div>`).join('') || '<p class="muted">None yet.</p>'}</div>
			<h3 style="margin-top:14px">History</h3><div class="list">${w.history.map((h) => `<div class="item"><span>${esc(kinds[h.kind] || h.kind)}<br><small class="muted">${esc(h.note)} · ${fmtDate(h.created_at)}</small></span><b class="${h.delta > 0 ? 'good' : 'bad'}">${h.delta > 0 ? '+' : ''}${h.delta}</b></div>`).join('')}</div></div></div>`;
		const payBox = (r) => `<div class="notice" style="margin-top:10px">Transfer <b>${ngn(r.amount)}</b> and write this reference on the transfer: <b>${esc(r.ref)}</b><br>${esc(r.bank || 'The club will send you the bank details.').replace(/\n/g, '<br>')}<br><small>Your tokens are added as soon as the club confirms the payment.</small></div>`;
		const bf = document.getElementById('buyF');
		if (bf) bf.tokens.addEventListener('input', () => { const n = Math.max(0, +bf.tokens.value || 0); document.getElementById('buyTotal').textContent = '= ' + ngn(n * w.tokenNgn); });
		if (bf) bf.addEventListener('submit', async (e) => { e.preventDefault(); try { const r = await post('buy', { tokens: +e.target.tokens.value }); document.getElementById('buyOut').innerHTML = payBox(r); } catch (er) { toast(er.message); } });
		const cf = document.getElementById('coF');
		if (cf) cf.tokens.addEventListener('input', () => { const n = +cf.tokens.value || 0, g = n * w.tokenNgn; document.getElementById('coAmt').textContent = n ? `(you receive ${ngn(g - Math.round(g * w.cashoutFee / 100))} after the ${w.cashoutFee}% service charge)` : ''; });
		if (cf) cf.addEventListener('submit', async (e) => { e.preventDefault(); try { await post('cashout', Object.fromEntries(new FormData(e.target))); toast('Cash-out requested ✔'); walletView(); } catch (er) { document.getElementById('coErr').textContent = er.message; } });
		const pm = document.getElementById('payMem');
		if (pm) pm.onclick = async () => { try { const r = await post('pay_membership'); pm.insertAdjacentHTML('afterend', payBox(r)); pm.remove(); } catch (er) { toast(er.message); } };
	}

	/* ---------- profile, umpire ---------- */
	async function profileView() {
		const h = await get('history');
		view.innerHTML = `<div class="grid2"><div class="card"><h2>${esc(me.name)}</h2><p class="muted" style="margin-top:0">${me.points} points · ${me.wins} wins · ${me.losses} losses · ${me.draws} draws</p>
			<form class="stack" id="pF"><label>Email<input value="${esc(me.email)}" disabled></label><label>WhatsApp number<input name="phone" value="${esc(me.phone)}"></label><label>City<input name="city" value="${esc(me.city)}"></label>
			<details><summary>Change password</summary><div class="stack" style="margin-top:8px"><label>Current password<input name="password" type="password" autocomplete="current-password"></label><label>New password<input name="newPassword" type="password" minlength="8" autocomplete="new-password"></label></div></details>
			<p class="err" id="pErr"></p><div class="row"><button class="primary">Save</button><button type="button" id="logout">Log out</button></div></form></div>
			<div class="card"><h3>Your recent games</h3><div class="list">${h.games.map((g) => `<a class="item" style="text-decoration:none;color:inherit" href="#watch=${g.id}"><span>vs ${esc(g.opponent)}<br><small class="muted">${fmtDate(g.at)}${g.stake ? ' · ' + g.stake + ' tokens' : ''}</small></span><b class="${g.outcome === 'win' ? 'good' : g.outcome === 'loss' ? 'bad' : ''}">${g.outcome}</b></a>`).join('') || '<p class="muted">No games yet.</p>'}</div></div></div>`;
		document.getElementById('pF').addEventListener('submit', async (e) => { e.preventDefault(); try { await post('profile', Object.fromEntries(new FormData(e.target))); toast('Saved ✔'); await refreshMe(); } catch (er) { document.getElementById('pErr').textContent = er.message; } });
		document.getElementById('logout').onclick = async () => { await post('logout'); me = null; location.hash = '#login'; drawNav(); };
	}
	async function umpireView() {
		const r = await get('my_umpire');
		view.innerHTML = `<div class="card"><h2>⚖️ Your umpire matches</h2><p class="muted" style="margin-top:0">Watch the game live. When it ends, confirm the result so the winner goes through.</p><div class="list">${r.matches.map((m) => `<div class="item"><div class="who"><b>${esc(m.p1?.name)} vs ${esc(m.p2?.name)}</b><small>${esc(m.tournament)} · round ${m.round} · ${m.status === 'awaiting' ? 'game over, waiting for your confirmation' : 'playing'}</small></div>
			<div class="row">${m.game ? `<a href="#watch=${m.game}">Watch</a>` : ''}${m.status === 'awaiting' ? `<button class="small primary" data-ok="${m.id}">Confirm: ${esc((m.winner === m.p1?.id ? m.p1 : m.p2)?.name)} wins</button>` : ''}</div></div>`).join('') || '<p class="muted">No matches assigned to you right now.</p>'}</div></div>`;
		view.onclick = async (e) => { const b = e.target.closest('[data-ok]'); if (!b) return; try { await post('t_confirm', { match: +b.dataset.ok }); toast('Result confirmed ✔'); umpireView(); } catch (er) { toast(er.message); } };
		timer = setTimeout(umpireView, 10000);
	}

	/* ---------- start ---------- */
	(async () => {
		const qs = new URLSearchParams(location.search);
		try {
			if (qs.get('preview')) { await post('preview', { code: qs.get('preview') }).catch(() => {}); history.replaceState(null, '', location.pathname + location.hash); }
			// Advert links (?src=code): remembered for sign-up and counted once per day on the statistics page.
			const src = qs.get('src');
			if (src && /^[a-z0-9_-]{1,40}$/i.test(src)) {
				try {
					localStorage.setItem('ndc-src', src.toLowerCase());
					const k = 'ndc-visit-' + src + '-' + new Date().toISOString().slice(0, 10);
					if (!localStorage.getItem(k)) { localStorage.setItem(k, '1'); post('visit', { src }).catch(() => {}); }
				} catch (e) { /* private mode */ }
			}
			await refreshMe();
		} catch (e) { view.innerHTML = `<div class="card"><p class="bad">${esc(e.message)}</p><button onclick="location.reload()">Try again</button></div>`; return; }
		if (!location.hash) location.hash = '#lobby'; else route();
	})();
})();
