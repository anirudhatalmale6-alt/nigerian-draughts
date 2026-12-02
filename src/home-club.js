/* Naija Draft Club — the club on the home page: the tournament card for everyone and, for members,
   "Play a member" (challenges, players waiting, who is online). The board and the game against the
   computer stay exactly as they are; this only adds cards under the side panel. */
(function () {
	'use strict';
	const box = document.getElementById('clubCards');
	if (!box) return;
	const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
	async function api(a, body) {
		const res = await fetch('api/club.php?a=' + a, { method: body ? 'POST' : 'GET', credentials: 'same-origin',
			headers: { 'X-NDC': '1', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
		const data = await res.json().catch(() => ({}));
		if (!res.ok) { const e = new Error(data.error || 'Something went wrong. Please try again.'); e.status = res.status; throw e; }
		return data;
	}
	const toast = (m) => { const t = document.createElement('div'); t.className = 'hc-toast'; t.textContent = m; document.body.appendChild(t); setTimeout(() => t.remove(), 3500); };

	// "Sat 12 Dec, 8:00pm" -> "Sat 12 Dec" / "8pm"
	const dPart = (l) => l.split(', ')[0], tPart = (l) => (l.split(', ')[1] || '').replace(':00', '');
	function tournamentCard(t, me) {
		const prizes = [0, 1, 2].map((i) => [t.items && t.items[i], t.prizes[i] ? '₦' + Number(t.prizes[i]).toLocaleString('en-NG') : ''].filter(Boolean).join(' + '))
			.map((p, i) => p && `${['🥇', '🥈', '🥉'][i]} ${esc(p)}`).filter(Boolean).join(' · ');
		const s = t.schedule || [];
		const when = s.length > 1 ? `${esc(dPart(s[0].label))} to ${esc(dPart(s[s.length - 1].label))}, ${esc(tPart(s[0].label))} each evening` : s.length ? esc(s[0].label) : esc(t.startsAt || '');
		const reg = t.status === 'registration' ? `open now${t.regClose ? ` until ${esc(dPart(t.regClose.label))}, ${esc(tPart(t.regClose.label))}` : ''}` : 'closed';
		const action = t.joined ? `<p class="hc-good"><b>✔ You are registered.</b> We will email you your first match.</p><a href="club.html#t=${t.id}">See the tournament</a>`
			: t.status !== 'registration' ? `<a href="club.html#t=${t.id}">See the tournament</a>`
			: me ? `<button class="primary hc-full" data-tjoin="${t.id}">Register free</button>`
			: `<a class="join-btn hc-full hc-btn" href="club.html#signup" data-after="#t=${t.id}">Join the club free to register</a>`;
		return `<div class="hc-card"><h3>🏆 ${esc(t.name)}</h3>${prizes ? `<p class="hc-prizes">${prizes}</p>` : ''}
			<p class="hc-lines"><span>📝 <b>Registration:</b> ${reg}</span>${when ? `<span>🏆 <b>Tournament:</b> ${when}</span>` : ''}<span>${t.entryTokens ? `Entry ${t.entryTokens} tokens` : 'Free entry'} · ${t.players}/${t.maxPlayers} players</span></p>${action}</div>`;
	}

	function memberCard(cfg) {
		const stake = cfg.money ? `<label>Play for tokens? <small>(both players put in the same number of tokens. ${cfg.rake > 0 ? `The winner gets ${100 - cfg.rake}% of them, the club keeps ${cfg.rake}%` : 'The winner takes all'}.)</small>
			<select id="hcStake">${[0, 1, 2, 5, 10, 20, 50].filter((n) => n <= cfg.maxStake).map((n) => `<option value="${n}">${n ? n + ' token' + (n > 1 ? 's' : '') + ' each' : 'No, just for points'}</option>`).join('')}</select></label>` : '';
		return `<div class="hc-card" id="members"><h3>⚔️ Play a member</h3>${stake}
			<label>Room<select id="hcRoom"><option value="open">Open room</option><option value="executive">Executive room (${cfg.execPoints}+ points)</option></select></label>
			<div class="btns"><button class="primary" id="hcPost">Post a challenge</button></div>
			<a class="share wide" id="hcWa" href="#">🔗 Challenge a friend on WhatsApp</a>
			<div id="hcMine"></div><p class="hc-err" id="hcErr"></p><p class="hc-muted" id="hcFree"></p>
			<div id="hcOthersWrap" hidden><h4>Players waiting for an opponent</h4><div class="hc-list" id="hcOthers"></div></div>
			<h4>Online now</h4><div class="hc-list" id="hcOnline"><p class="hc-muted">Loading…</p></div></div>`;
	}

	(async () => {
		let cfg;
		try { cfg = await api('me'); } catch (e) { return; }
		const me = cfg.user;
		// Extra links in the top menu.
		const how = document.querySelector('.topnav a[href="how-to-play.html"]');
		if (how && (cfg.open || cfg.preview || me)) {
			how.insertAdjacentHTML('beforebegin', '<a href="club.html#tournaments">Tournaments</a><a href="club.html#leaderboard">Leaders</a>' +
				(me ? '<a href="club.html#wallet">Wallet</a>' : '') + (me && me.role === 'admin' ? '<a href="admin.html">Admin</a>' : ''));
		}
		let tour = '';
		try {
			const list = (await api('tournaments')).tournaments || [];
			const t = list.find((x) => x.status === 'registration') || list.find((x) => x.status === 'running');
			if (t) tour = tournamentCard(t, me);
		} catch (e) { /* no tournament card */ }
		const canPlay = me && (cfg.open || cfg.preview || me.role === 'admin' || me.role === 'umpire');
		box.innerHTML = tour + (canPlay ? memberCard(cfg) : '');

		box.addEventListener('click', async (e) => {
			const a = e.target.closest('[data-after]'); if (a) { try { sessionStorage.setItem('ndc-after', a.dataset.after); } catch (er) { /* ignore */ } }
			const b = e.target.closest('button[data-tjoin], button[data-ch], button[data-cancel], button[data-accept]');
			if (!b) return;
			try {
				if (b.dataset.tjoin) { await api('t_join', { id: +b.dataset.tjoin }); location.href = 'club.html#t=' + b.dataset.tjoin; return; }
				if (b.dataset.ch) { await api('challenge', { ...opts(), to: +b.dataset.ch }); toast('Challenge sent!'); }
				if (b.dataset.cancel) await api('cancel_challenge', { code: b.dataset.cancel });
				if (b.dataset.accept) { const r = await api('accept', { code: b.dataset.accept }); location.href = 'club.html#game=' + r.game; return; }
				poll();
			} catch (er) { toast(er.message); }
		});
		if (!canPlay) return;

		const opts = () => ({ stake: +(document.getElementById('hcStake')?.value || 0), room: document.getElementById('hcRoom').value });
		const err = (m) => { document.getElementById('hcErr').textContent = m; };
		document.getElementById('hcPost').onclick = async () => { err(''); try { await api('challenge', opts()); toast('Challenge posted. Waiting for a player…'); poll(); } catch (e) { err(e.message); } };
		document.getElementById('hcWa').onclick = async (e) => {
			e.preventDefault(); err('');
			try {
				const r = await api('challenge', opts());
				const text = `I challenge you to a game of Nigerian draughts on Naija Draft Club! ${opts().stake ? `Stake: ${opts().stake} tokens. ` : ''}Tap to play 👉 ${r.link}`;
				window.open('https://wa.me/?text=' + encodeURIComponent(text), '_blank', 'noopener');
				poll();
			} catch (er) { err(er.message); }
		};
		const seen = new Set();
		let timer = null;
		async function poll() {
			clearTimeout(timer);
			try {
				const r = await api('lobby');
				if (r.myGame) { location.href = 'club.html#game=' + r.myGame; return; } // someone accepted: go to the live game
				document.getElementById('hcFree').innerHTML = r.freeLeft === null || r.freeLeft === undefined ? '' : `Free games left today: <b>${r.freeLeft} of ${r.freeDay}</b>${cfg.money ? '. Games for tokens: no limit.' : ''}`;
				document.getElementById('hcMine').innerHTML = r.challenges.filter((c) => c.mine).map((c) => `<div class="hc-mine">⏳ Your challenge is posted${c.stake ? ` (${c.stake} token${c.stake > 1 ? 's' : ''} each)` : ''}. Waiting for an opponent… <button data-cancel="${c.code}">Cancel</button></div>`).join('');
				const others = r.challenges.filter((c) => !c.mine);
				document.getElementById('hcOthersWrap').hidden = !others.length;
				document.getElementById('hcOthers').innerHTML = others.map((c) => `<div class="hc-item"><span><b>${esc(c.from.name)}</b>${c.toMe ? ' <em>to you</em>' : ''}<small>${c.stake ? c.stake + ' tokens each' : 'For points'} · ${c.room === 'executive' ? 'Executive room' : 'Open room'}</small></span><button class="hc-go" data-accept="${c.code}">Play</button></div>`).join('');
				document.getElementById('hcOnline').innerHTML = r.players.length ? r.players.slice(0, 15).map((p) => `<div class="hc-item"><span><b>${esc(p.name)}</b><small>${esc(p.city || '')} · ${p.points} pts${p.playing ? ' · playing' : ''}</small></span>${p.playing ? '' : `<button data-ch="${p.id}">Challenge</button>`}</div>`).join('')
					: '<p class="hc-muted">No one else is online right now. Post a challenge or invite a friend on WhatsApp.</p>';
				others.filter((c) => c.toMe && !seen.has(c.code)).forEach((c) => { seen.add(c.code); toast(`${c.from.name} challenges you!`); });
			} catch (e) { /* try again on the next round */ }
			timer = setTimeout(poll, 3000);
		}
		poll();
	})();
})();
