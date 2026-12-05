/* Naija Draft Club — admin page: switches and settings, payments, members, tournaments, statistics, adverts, launch. */
(function () {
	'use strict';
	const view = document.getElementById('view');
	const tabsEl = document.getElementById('tabs');
	const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
	const ngn = (n) => '₦' + Number(n || 0).toLocaleString('en-NG');
	const dt = (t) => (t ? new Date(t * 1000).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '');
	const toast = (m) => { const t = document.createElement('div'); t.className = 'toast'; t.textContent = m; document.body.appendChild(t); setTimeout(() => t.remove(), 3000); };
	async function api(a, body, method) {
		const isGet = method === 'GET' || (body === undefined && method !== 'POST');
		const res = await fetch(`api/club.php?a=${a}` + (isGet && body ? '&' + new URLSearchParams(body) : ''), { method: isGet ? 'GET' : 'POST', credentials: 'same-origin', headers: { 'X-NDC': '1', 'Content-Type': 'application/json' }, body: isGet ? undefined : JSON.stringify(body || {}) });
		const data = await res.json().catch(() => ({}));
		if (!res.ok) throw new Error(data.error || 'Error');
		return data;
	}
	const get = (a, q) => api(a, q || null, 'GET');
	const post = (a, b) => api(a, b || {}, 'POST');

	const TABS = { overview: 'Switches & settings', payments: 'Payments', members: 'Members', tournaments: 'Tournaments', games: 'Games', stats: 'Statistics', adverts: 'Adverts', launch: 'Launch' };
	let tab = location.hash.slice(1) || 'overview';
	function drawTabs() { tabsEl.innerHTML = Object.entries(TABS).map(([k, v]) => `<button class="${k === tab ? 'on' : ''}" data-t="${k}">${v}</button>`).join(''); }
	tabsEl.onclick = (e) => { const b = e.target.closest('button'); if (b) { tab = b.dataset.t; location.hash = tab; drawTabs(); show(); } };

	async function show() {
		view.onclick = null; view.onsubmit = null; view.onchange = null;
		try { await ({ overview, payments, members, tournaments, games, stats, adverts, launch })[tab](); }
		catch (e) { view.innerHTML = `<div class="card"><p class="bad">${esc(e.message)}</p>${/Admins only/.test(e.message) ? '<a href="club.html#login">Log in with your admin account</a>' : ''}</div>`; }
	}

	/* ---------- switches and settings ---------- */
	async function overview() {
		const r = await get('admin_overview');
		const s = r.settings, c = r.counts;
		const sw = (k, label, help) => `<label class="item" style="cursor:pointer"><span><b>${label}</b><br><small class="muted">${help}</small></span><input type="checkbox" data-sw="${k}" ${s[k] === '1' ? 'checked' : ''} style="width:auto;transform:scale(1.4)"></label>`;
		view.innerHTML = `<div class="card"><div class="row" style="gap:18px">
				<span>👥 <b>${c.members}</b> members</span><span>🟢 <b>${c.online}</b> online</span><span>♟️ <b>${c.liveGames}</b> live games</span><span>📅 <b>${c.gamesToday}</b> games today</span>
				<span>💳 <b class="${c.pendingPayments ? 'bad' : ''}">${c.pendingPayments}</b> payments to approve</span><span>🏦 <b class="${c.pendingCashouts ? 'bad' : ''}">${c.pendingCashouts}</b> cash-outs to pay</span>
				<span>🪙 Club tokens (15% and entries): <b>${c.clubTokens}</b></span><span>📝 Waiting list: <b>${c.waitlist}</b></span></div></div>
			<div class="grid2"><div class="card"><h2>Switches</h2><div class="list">
				${sw('club_open', 'Club open to everyone', 'Off = private test: only admins and people with the preview link can sign up and play.')}
				${sw('money_enabled', 'Tokens, stakes and cash-out', 'Token sales by bank transfer, games for tokens (the winner takes the stakes, less the club fee below if set) and cash-out requests.')}
				${sw('paid_membership', 'Paid yearly membership', `Members pay ${ngn(s.membership_ngn)} a year once the free period ends (${esc(s.free_until)}).`)}
			</div></div>
			<div class="card"><h2>Settings</h2><form class="stack" id="setF">
				<div class="grid2"><label>Free membership until<input name="free_until" type="date" value="${esc(s.free_until)}"></label><label>Membership price (₦/year)<input name="membership_ngn" type="number" value="${esc(s.membership_ngn)}"></label>
				<label>Token price (₦)<input name="token_ngn" type="number" value="${esc(s.token_ngn)}"></label><label>Club fee on stakes (%, 0 = none)<input name="rake_pct" type="number" value="${esc(s.rake_pct)}"></label>
				<label>Cash-out service charge (%)<input name="cashout_fee_pct" type="number" value="${esc(s.cashout_fee_pct)}"></label>
				<label>Starter tokens for new members<input name="starter_tokens" type="number" value="${esc(s.starter_tokens)}"></label><label>Highest stake (tokens)<input name="max_stake" type="number" value="${esc(s.max_stake)}"></label>
				<label>Free games per player per day (0 = unlimited)<input name="free_games_day" type="number" value="${esc(s.free_games_day)}"></label><label>Unpaid orders cancel after (days, 0 = never)<input name="order_days" type="number" min="0" value="${esc(s.order_days)}"></label><label>Most live games at the same time (0 = no limit)<input name="max_live_games" type="number" value="${esc(s.max_live_games)}"></label>
				<label>Executive room from (points)<input name="exec_points" type="number" value="${esc(s.exec_points)}"></label><label>Clock per player (seconds)<input name="clock_sec" type="number" value="${esc(s.clock_sec)}"></label>
				<label>Points for a win<input name="points_win" type="number" value="${esc(s.points_win)}"></label><label>Points for a draw<input name="points_draw" type="number" value="${esc(s.points_draw)}"></label>
				<label>Points for a loss<input name="points_loss" type="number" value="${esc(s.points_loss)}"></label></div>
				<label>Bank details shown to members when they pay<textarea name="bank_details" rows="3">${esc(s.bank_details)}</textarea></label>
				<button class="primary">Save settings</button></form></div></div>
			<div class="card" id="mailCard"><h2>📧 Email sending</h2><p class="muted" style="margin-top:0">The club's emails (welcome, password reset, payments, tournament) are sent through one of your Namecheap Private Email mailboxes. Type its address and password (the same as to log in to Private Email). The password is kept on the server and never shown again.</p>
				<p id="mailState" class="muted">Loading…</p>
				<form class="stack" id="mailF" autocomplete="off"><div class="grid2"><label>Mailbox<input name="user" type="email" autocapitalize="off" autocorrect="off" spellcheck="false" placeholder="e.g. members@naijadraftclub.com" required></label><label>Password<input name="pass" type="password" autocomplete="new-password" autocapitalize="off" autocorrect="off" spellcheck="false" placeholder=""><small><label style="display:inline-flex;gap:6px;align-items:center;margin-top:4px"><input type="checkbox" id="showPw" style="width:auto"> Show password</label></small></label></div>
				<div class="row"><button class="primary">Save and send a test email</button><button type="button" class="small" id="mailClear">Remove</button></div><p class="err" id="mailErr"></p></form></div>`;
		view.querySelectorAll('[data-sw]').forEach((cb) => cb.addEventListener('change', async () => {
			if (cb.dataset.sw === 'club_open' && cb.checked && !confirm('Open the club to everyone now?')) { cb.checked = false; return; }
			await post('admin_settings', { [cb.dataset.sw]: cb.checked ? '1' : '0' }); toast('Saved ✔');
		}));
		document.getElementById('setF').addEventListener('submit', async (e) => { e.preventDefault(); await post('admin_settings', Object.fromEntries(new FormData(e.target))); toast('Settings saved ✔'); });
		const mailF = document.getElementById('mailF'), mailErr = document.getElementById('mailErr');
		const loadMail = async () => {
			const m = await get('admin_mail');
			mailF.user.value = m.user || '';
			mailF.pass.placeholder = m.hasPass ? 'saved ✔ (type only to change)' : 'mailbox password';
			document.getElementById('mailState').innerHTML = m.active ? `<b class="good">✔ Emails go out through ${esc(m.user)}</b>` : '<b class="bad">Not set yet: emails to players may not be delivered.</b>';
		};
		loadMail().catch(() => {});
		document.getElementById('showPw').onchange = (e) => { mailF.pass.type = e.target.checked ? 'text' : 'password'; };
		mailF.addEventListener('submit', async (e) => {
			e.preventDefault(); mailErr.textContent = '';
			const btn = mailF.querySelector('button.primary'); btn.disabled = true; btn.textContent = 'Testing…';
			try { const r = await post('admin_mail_save', { user: mailF.user.value, pass: mailF.pass.value }); mailF.pass.value = ''; toast(r.message); await loadMail(); }
			catch (er) { mailErr.textContent = er.message; }
			btn.disabled = false; btn.textContent = 'Save and send a test email';
		});
		document.getElementById('mailClear').onclick = async () => { if (!confirm('Remove this mailbox? Emails will go out the old way.')) return; await post('admin_mail_save', { clear: 1 }); toast('Removed'); loadMail(); };
	}

	/* ---------- fraud check (before paying a cash-out) ---------- */
	const LEVEL = { none: ['good', 'No warning signs'], low: ['', 'Low risk'], medium: ['warn', 'Check carefully'], high: ['bad', 'HIGH RISK: likely players working together'] };
	async function review(q) {
		const ov = document.createElement('div'); ov.className = 'ov'; ov.innerHTML = '<div class="ov-box card"><p class="muted">Checking…</p></div>';
		document.body.appendChild(ov);
		ov.onclick = (e) => { if (e.target === ov || e.target.closest('[data-close]')) ov.remove(); };
		try {
			const r = await get('admin_review', q), t = r.tokens, m = r.member, [cls, label] = LEVEL[r.level];
			const yes = (b) => (b ? '<b class="bad">YES</b>' : '—');
			ov.firstChild.innerHTML = `<div class="row" style="justify-content:space-between"><h2 style="margin:0">Check: ${esc(m.name)}</h2><button class="small" data-close>Close</button></div>
				<p class="muted" style="margin:.3rem 0">${esc(m.email)}${m.city ? ' · ' + esc(m.city) : ''} · joined ${dt(m.joined)}</p>
				<p class="risk ${cls}"><b>${label}</b></p>
				${r.flags.length ? `<ul class="flags">${r.flags.map(([lv, txt]) => `<li class="${lv === 'high' ? 'bad' : lv === 'medium' ? 'warn' : 'muted'}">${esc(txt)}</li>`).join('')}</ul>` : ''}
				<h3>Where the tokens came from</h3><div class="stats">
					<span>Bought <b>${t.bought}</b></span><span>Free welcome <b>${t.free}</b></span><span>Won with bought tokens <b>${t.won}</b></span><span>Won with free tokens <b>${t.wonFree}</b></span>
					<span>Cashed out <b>${t.cashedOut}</b></span><span>Club adjustments <b>${t.adjust}</b></span><span>Balance now <b>${t.balance}</b></span><span>Refundable now <b>${t.refundable}</b></span></div>
				<h3>Opponents (most tokens won from first)</h3><div class="table-wrap"><table><tr><th>Opponent</th><th>Games</th><th>Won / lost</th><th>Quick wins</th><th>Tokens won</th><th>Opponent joined</th><th>Opponent bought</th><th>Same phone/computer</th><th>Same connection</th></tr>
				${r.opponents.map((o) => `<tr><td>${esc(o.name)}</td><td>${o.games}</td><td>${o.wins} / ${o.losses}</td><td>${o.quickWins ? '<b class="bad">' + o.quickWins + '</b>' : 0}</td><td>${o.tokensWon}</td><td>${dt(o.joined)}</td><td>${o.bought}</td><td>${yes(o.sameDevice)}</td><td>${o.sameNetwork ? '<b class="warn">yes</b>' : '—'}</td></tr>`).join('') || '<tr><td colspan="9" class="muted">No games played yet.</td></tr>'}</table></div>
				${r.linked.length ? `<h3>Other accounts on the same phone/computer or connection</h3><p>${r.linked.map((l) => esc(l.name) + (l.dev ? ' <b class="bad">(same phone/computer)</b>' : ' <span class="muted">(same connection)</span>')).join(', ')}</p>` : ''}
				<h3>Last games</h3><div class="table-wrap"><table><tr><th>Date</th><th>Opponent</th><th>Result</th><th>How it ended</th><th>Moves</th><th>Minutes</th><th>Stake</th></tr>
				${r.games.map((g) => `<tr><td>${dt(g.at)}</td><td>${esc(g.oppName)}${g.tournament ? ' <span class="badge">tournament</span>' : ''}</td><td>${g.outcome}</td><td>${g.quick ? '<b class="bad">' + esc(g.reason) + ' (quick)</b>' : esc(g.reason)}</td><td>${g.moves}</td><td>${g.minutes}</td><td>${g.stake}</td></tr>`).join('') || '<tr><td colspan="7" class="muted">None.</td></tr>'}</table></div>
				<p class="muted" style="font-size:.85rem">"Same connection" alone can be normal (family, office, mobile data). "Same phone/computer" and repeated quick wins are the strongest signs. If in doubt, press Reject and tell the member why.</p>`;
		} catch (er) { ov.firstChild.innerHTML = `<p class="bad">${esc(er.message)}</p><button class="small" data-close>Close</button>`; }
	}

	/* ---------- payments, cash-outs, prizes ---------- */
	async function payments() {
		const r = await get('admin_payments');
		view.innerHTML = `<div class="card"><h2>Bank transfers to confirm</h2><p class="muted" style="margin-top:0">Approve only when the money is in your account with the matching reference.</p><div class="table-wrap"><table>
			<tr><th>Date</th><th>Member</th><th>For</th><th>Amount</th><th>Reference</th><th>Status</th><th></th></tr>
			${r.purchases.map((p) => `<tr><td>${dt(p.created_at)}</td><td>${esc(p.name)}<br><small class="muted">${esc(p.email)}</small></td><td>${p.kind === 'membership' ? 'Membership (1 year)' : p.tokens + ' tokens'}</td><td>${ngn(p.amount_ngn)}</td><td><b>${esc(p.ref_code)}</b></td><td>${p.status}</td>
				<td>${p.status === 'pending' ? `<div class="row"><button class="small primary" data-p="${p.id}" data-d="approve">Approve</button><button class="small danger" data-p="${p.id}" data-d="reject">Reject</button></div>` : p.status === 'expired' ? `<button class="small" data-p="${p.id}" data-d="approve" title="The money arrived after all">Approve (paid late)</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="7" class="muted">None.</td></tr>'}</table></div></div>
			<div class="card"><h2>Cash-out requests</h2><p class="muted" style="margin-top:0">First press "Check player" to see their game history and warning signs. Then pay by bank transfer and press "Paid". "Reject" gives the tokens back to the member.</p><div class="table-wrap"><table>
			<tr><th>Date</th><th>Member</th><th>Tokens</th><th>Amount to pay</th><th>Bank details</th><th>Status</th><th></th></tr>
			${r.cashouts.map((c) => `<tr><td>${dt(c.created_at)}</td><td>${esc(c.name)}<br><small class="muted">${esc(c.email)}</small></td><td>${c.tokens}</td><td><b>${ngn(c.amount_ngn)}</b></td><td>${esc(c.bank_name)}<br>${esc(c.account_no)}<br>${esc(c.account_name)}</td><td>${c.status}${c.note ? '<br><small>' + esc(c.note) + '</small>' : ''}</td>
				<td><div class="row"><button class="small" data-rev="${c.id}">Check player</button>${c.status === 'pending' ? `<button class="small primary" data-c="${c.id}" data-d="paid">Paid</button><button class="small danger" data-c="${c.id}" data-d="reject">Reject</button>` : ''}</div></td></tr>`).join('') || '<tr><td colspan="7" class="muted">None.</td></tr>'}</table></div></div>
			<div class="card"><h2>Tournament prizes</h2><p class="muted" style="margin-top:0">Tax withheld from each prize. Download the report for your accountant: <a href="api/club.php?a=tax_report&month=${new Date().toISOString().slice(0, 7)}">this month (CSV)</a>.</p><div class="table-wrap"><table>
			<tr><th>Tournament</th><th>Place</th><th>Winner</th><th>Prize</th><th>State tax</th><th>Federal tax</th><th>To pay</th><th></th></tr>
			${r.prizes.map((p) => `<tr><td>${esc(p.tournament)}</td><td>${p.place}</td><td>${esc(p.name)}<br><small class="muted">${esc(p.email)}${p.phone ? ' · ' + esc(p.phone) : ''}${p.city ? ' · ' + esc(p.city) : ''}</small></td><td>${p.item ? '🎁 <b>' + esc(p.item) + '</b>' + (+p.gross ? '<br>' : '') : ''}${+p.gross || !p.item ? ngn(p.gross) : ''}</td><td>${ngn(p.tax_state)}</td><td>${ngn(p.tax_federal)}</td><td><b>${ngn(p.net)}</b></td>
				<td>${+p.paid ? '<span class="good">' + (p.item && !+p.gross ? 'given' : 'paid') + '</span>' : `<button class="small primary" data-prize="${p.id}">${p.item && !+p.gross ? 'Mark given' : 'Mark paid'}</button>`}</td></tr>`).join('') || '<tr><td colspan="8" class="muted">None yet.</td></tr>'}</table></div></div>`;
		view.onclick = async (e) => {
			const b = e.target.closest('button'); if (!b) return;
			if (b.dataset.rev) { review({ cashout: b.dataset.rev }); return; }
			try {
				if (b.dataset.p) { const note = b.dataset.d === 'reject' ? prompt('Reason (sent to the member):') ?? '' : ''; await post('admin_purchase', { id: +b.dataset.p, decision: b.dataset.d, note }); }
				if (b.dataset.c) { const note = b.dataset.d === 'reject' ? prompt('Reason (sent to the member):') ?? '' : ''; await post('admin_cashout', { id: +b.dataset.c, decision: b.dataset.d, note }); }
				if (b.dataset.prize) { await post('t_paid', { payout: +b.dataset.prize, note: prompt('Note (e.g. bank transfer ref, or how the gift was delivered):') ?? '' }); }
				toast('Done ✔'); payments();
			} catch (er) { toast(er.message); }
		};
	}

	/* ---------- members ---------- */
	async function members() {
		const r = await get('admin_members');
		view.innerHTML = `<div class="card"><div class="row" style="justify-content:space-between"><h2>Members (${r.members.length})</h2><input id="q" placeholder="Search name, email, city…" style="max-width:280px"></div><div class="table-wrap"><table id="mt">
			<tr><th>Member</th><th>City</th><th>Joined</th><th>Membership</th><th>Points</th><th>Tokens</th><th>Heard / advert</th><th>Role</th><th>Actions</th></tr>
			${r.members.map((m) => `<tr data-s="${esc((m.name + ' ' + m.email + ' ' + m.city).toLowerCase())}"><td><b>${esc(m.name)}</b><br><small class="muted">${esc(m.email)}${m.phone ? ' · ' + esc(m.phone) : ''}</small>${m.status === 'banned' ? ' <span class="badge">suspended</span>' : ''}</td>
				<td>${esc(m.city)}</td><td>${dt(m.created_at)}</td><td><input type="date" value="${esc(m.member_until)}" data-mu="${m.id}" style="width:150px"></td><td>${m.points}<br><small class="muted">${m.wins}W ${m.losses}L ${m.draws}D</small></td><td>${m.tokens}</td>
				<td>${esc(m.heard)}${m.src ? '<br><small class="muted">' + esc(m.src) + '</small>' : ''}</td>
				<td><select data-role="${m.id}" style="width:110px">${['member', 'umpire', 'admin'].map((x) => `<option ${m.role === x ? 'selected' : ''}>${x}</option>`).join('')}</select></td>
				<td><div class="row"><button class="small" data-chk="${m.id}">Check</button><button class="small" data-tok="${m.id}">± tokens</button><button class="small ${m.status === 'banned' ? '' : 'danger'}" data-ban="${m.id}" data-st="${m.status === 'banned' ? 'active' : 'banned'}">${m.status === 'banned' ? 'Restore' : 'Suspend'}</button></div></td></tr>`).join('')}
			</table></div></div>`;
		document.getElementById('q').addEventListener('input', (e) => { const q = e.target.value.toLowerCase(); document.querySelectorAll('#mt tr[data-s]').forEach((tr) => { tr.hidden = !tr.dataset.s.includes(q); }); });
		view.onchange = async (e) => {
			const t = e.target;
			try {
				if (t.dataset.role) await post('admin_member', { id: +t.dataset.role, role: t.value });
				if (t.dataset.mu) await post('admin_member', { id: +t.dataset.mu, memberUntil: t.value });
				toast('Saved ✔');
			} catch (er) { toast(er.message); }
		};
		view.onclick = async (e) => {
			const b = e.target.closest('button'); if (!b) return;
			if (b.dataset.chk) { review({ user: b.dataset.chk }); return; }
			try {
				if (b.dataset.tok) { const n = parseInt(prompt('Tokens to add (use a minus sign to remove, e.g. -5):'), 10); if (!n) return; const reason = prompt('Reason (shown in the member\'s history):') || 'Adjustment by the club'; await post('admin_member', { id: +b.dataset.tok, tokens: n, reason }); }
				if (b.dataset.ban) { if (!confirm(b.dataset.st === 'banned' ? 'Suspend this member? They will be logged out.' : 'Restore this member?')) return; await post('admin_member', { id: +b.dataset.ban, status: b.dataset.st }); }
				toast('Done ✔'); members();
			} catch (er) { toast(er.message); }
		};
	}

	/* ---------- tournaments ---------- */
	async function tournaments() {
		const [list, mem] = await Promise.all([get('tournaments'), get('admin_members')]);
		const umps = mem.members.filter((m) => m.role === 'umpire' || m.role === 'admin');
		view.innerHTML = `<div class="grid2"><div class="card"><h2>New tournament</h2><form class="stack" id="tF">
				<label>Name<input name="name" required placeholder="e.g. Christmas Cup 2026"></label><label>Date and time<input name="startsAt" placeholder="e.g. 20 Dec 2026, 4pm"></label>
				<p class="muted" style="margin:0">Prizes: a gift (e.g. "Brand new laptop"), an amount in Naira, or both.</p>
				<div class="grid2"><label>1st prize gift<input name="prize1Item" maxlength="80" placeholder="e.g. Brand new laptop"></label><label>2nd prize gift<input name="prize2Item" maxlength="80" placeholder="e.g. Brand new tablet"></label>
				<label>3rd prize gift<input name="prize3Item" maxlength="80" placeholder="e.g. Android phone"></label><span></span></div>
				<div class="grid2"><label>1st prize (₦)<input name="prize1" type="number" min="0" value="0"></label><label>2nd prize (₦)<input name="prize2" type="number" min="0" value="0"></label>
				<label>3rd prize (₦)<input name="prize3" type="number" min="0" value="0"></label><label>Max players<input name="maxPlayers" type="number" min="2" max="256" value="32"></label>
				<label>State tax on prizes (%)<input name="taxState" type="number" min="0" max="100" step="0.1" value="0"></label><label>Federal tax on prizes (%)<input name="taxFederal" type="number" min="0" max="100" step="0.1" value="0"></label>
				<label>Entry (tokens, 0 = free)<input name="entryTokens" type="number" min="0" value="0"></label><label>Clock per player (seconds)<input name="clockSec" type="number" min="60" value="600"></label></div>
				<label>Room<select name="room"><option value="open">Open (everyone)</option><option value="executive">Executive only</option></select></label>
				<p class="muted" style="margin:0">Several days? Give the round times (Nigerian time). Leave empty to play all rounds in one go.</p>
				<label>Registration closes (the draw is made then)<input name="regClose" placeholder="e.g. 2026-12-11 20:00"></label>
				<div class="grid2"><label>Minimum club members to go ahead (0 = none)<input name="minMembers" type="number" min="0" value="0"></label><label>If not reached, move to<input name="postponeTo" maxlength="40" placeholder="e.g. Easter"></label></div>
				<label>Round times, one per line<textarea name="schedule" rows="4" placeholder="2026-12-12 20:00&#10;2026-12-13 20:00&#10;..."></textarea></label>
				<button class="primary">Create tournament</button></form></div>
			<div class="card"><h2>Tournaments</h2><div class="list">${list.tournaments.map((t) => `<div class="item"><div class="who"><b>${esc(t.name)}</b><small>${t.players} players · ${t.status}${t.status === 'running' ? ' (round ' + t.round + ')' : ''}</small></div>
				<div class="row"><button class="small" data-open="${t.id}">Manage</button>${t.status === 'registration' ? `<button class="small primary" data-start="${t.id}">Start</button>` : ''}<a href="api/club.php?a=tax_report&tournament=${t.id}">Tax CSV</a></div></div>`).join('') || '<p class="muted">None yet.</p>'}</div></div></div>
			<div id="tDetail"></div>`;
		document.getElementById('tF').addEventListener('submit', async (e) => { e.preventDefault(); try { await post('t_save', Object.fromEntries(new FormData(e.target))); toast('Tournament created ✔'); tournaments(); } catch (er) { toast(er.message); } });
		async function detail(id) {
			const r = await get('tournament', { id });
			const T = r.tournament;
			document.getElementById('tDetail').innerHTML = `<div class="card"><h2>${esc(T.name)}: schedule</h2><form class="stack" id="schF">
				<label>Registration closes (Nigerian time; the draw is made then)<input name="regClose" value="${esc(T.regCloseText)}" placeholder="2026-12-11 20:00"></label>
				<label>Round times, one per line (Nigerian time)<textarea name="schedule" rows="5">${esc(T.scheduleText)}</textarea></label>
				<div class="grid2"><label>Minimum club members to go ahead (0 = none)<input name="minMembers" type="number" min="0" value="${T.minMembers || 0}"></label><label>If not reached, move to<input name="postponeTo" maxlength="40" value="${esc(T.postponeTo || '')}" placeholder="e.g. Easter"></label></div>
				${T.minMembers ? `<small class="muted">Club members now: <b>${T.members ?? '?'}</b> of ${T.minMembers}.</small>` : ''}
				${T.status === 'postponed' ? '<p class="notice" style="margin:0">This tournament is postponed. Set a new "Registration closes" date in the future and the round times, then Save: registration opens again and the players already registered stay in.</p>' : ''}
				<small class="muted">${T.schedule.map((s, i) => `Round ${i + 1}: ${esc(s.label)}`).join(' · ') || 'No times: rounds follow each other straight away.'}</small>
				<button class="primary">Save schedule</button></form>
				<p style="margin:14px 0 0"><b>🎥 Stream links</b> <small class="muted">(add to OBS or TikTok LIVE Studio as a Browser source)</small><br>
				<a href="stream.html?t=${id}" target="_blank">YouTube: follows the games</a> · <a href="stream.html?t=${id}&grid=4" target="_blank">YouTube: 4 games at once</a><br>
				<a href="stream.html?t=${id}&layout=tall" target="_blank">TikTok: follows the games</a> · <a href="stream.html?t=${id}&grid=4&layout=tall" target="_blank">TikTok: 4 games at once</a></p></div>
			<div class="card"><h2>${esc(r.tournament.name)}: matches</h2><p class="muted" style="margin-top:0">Assign an umpire to a match: the winner then goes through only after the umpire confirms. You can also confirm or correct a result here.</p><div class="table-wrap"><table>
				<tr><th>Round</th><th>Players</th><th>Status</th><th>Umpire</th><th>Result</th></tr>
				${r.matches.map((m) => `<tr><td>${m.slot >= 1000 ? '3rd place' : m.round}</td><td>${esc(m.p1?.name || 'bye')} vs ${esc(m.p2?.name || 'bye')}${m.game ? ` <a href="club.html#watch=${m.game}" target="_blank">watch</a>` : ''}</td><td>${m.status}</td>
					<td>${m.status === 'done' ? esc(m.umpire || '') : `<select data-ump="${m.id}"><option value="0">none</option>${umps.map((u) => `<option value="${u.id}" ${m.umpire === u.name ? 'selected' : ''}>${esc(u.name)}</option>`).join('')}</select>`}</td>
					<td>${m.status === 'done' ? `<b>${esc((m.winner === m.p1?.id ? m.p1 : m.p2)?.name || '')}</b>` : m.p1 && m.p2 ? `<div class="row"><button class="small" data-win="${m.id}" data-u="${m.p1.id}">${esc(m.p1.name)} wins</button><button class="small" data-win="${m.id}" data-u="${m.p2.id}">${esc(m.p2.name)} wins</button></div>` : ''}</td></tr>`).join('') || '<tr><td colspan="5" class="muted">Starts when you press Start.</td></tr>'}
				</table></div><p class="muted">Players: ${r.players.map((p) => esc(p.name)).join(', ') || 'none yet'}</p></div>`;
			document.getElementById('schF').onsubmit = async (e) => { e.preventDefault(); try { await post('t_schedule', { id, ...Object.fromEntries(new FormData(e.target)) }); toast('Schedule saved ✔'); detail(id); } catch (er) { toast(er.message); } };
			document.getElementById('tDetail').onchange = async (e) => { const s = e.target.closest('[data-ump]'); if (!s) return; try { await post('t_umpire', { match: +s.dataset.ump, umpire: +s.value }); toast('Umpire assigned ✔'); } catch (er) { toast(er.message); } };
			document.getElementById('tDetail').onclick = async (e) => { const b = e.target.closest('[data-win]'); if (!b) return; if (!confirm('Confirm this result?')) return; try { await post('t_confirm', { match: +b.dataset.win, winner: +b.dataset.u }); toast('Result confirmed ✔'); detail(id); } catch (er) { toast(er.message); } };
		}
		view.onclick = async (e) => {
			const b = e.target.closest('button'); if (!b) return;
			try {
				if (b.dataset.open) detail(+b.dataset.open);
				if (b.dataset.start) { if (!confirm('Start the tournament now? Registration closes and round 1 games begin.')) return; await post('t_start', { id: +b.dataset.start }); toast('Started ✔'); tournaments(); }
			} catch (er) { toast(er.message); }
		};
	}

	/* ---------- games ---------- */
	async function games() {
		const r = await get('admin_games');
		view.innerHTML = `<div class="card"><h2>Recent games</h2><div class="table-wrap"><table><tr><th>#</th><th>White</th><th>Black</th><th>Status</th><th>Result</th><th>Stake</th><th>Started</th></tr>
			${r.games.map((g) => `<tr><td><a href="club.html#watch=${g.id}" target="_blank">${g.id}</a></td><td>${esc(g.whiteName)}</td><td>${esc(g.blackName)}</td><td>${g.status}${+g.match_id ? ' · tournament' : ''}</td><td>${g.result ? (g.result === 'draw' ? 'draw' : (g.result === 'w' ? esc(g.whiteName) : esc(g.blackName)) + ' won') + ' (' + esc(g.reason) + ')' : ''}</td><td>${g.stake || ''}</td><td>${dt(g.created_at)}</td></tr>`).join('') || '<tr><td colspan="7" class="muted">No games yet.</td></tr>'}</table></div></div>`;
	}

	/* ---------- statistics ---------- */
	async function stats() {
		const r = await get('admin_stats');
		const days = [];
		for (let i = 29; i >= 0; i--) days.push(new Date(Date.now() - i * 864e5).toISOString().slice(0, 10));
		const LV = { 1: 'Easy', 2: 'Medium', 3: 'Hard', 4: 'Master' };
		const cpuDay = {}, cpuLevel = {};
		r.cpu.forEach((x) => { cpuDay[x.day] = (cpuDay[x.day] || 0) + +x.started; const l = cpuLevel[x.level] = cpuLevel[x.level] || { s: 0, f: 0, w: 0, l: 0, d: 0 }; l.s += +x.started; l.f += +x.finished; l.w += +x.wins; l.l += +x.losses; l.d += +x.draws; });
		const max = Math.max(1, ...days.map((d) => Math.max(cpuDay[d] || 0, r.liveGames[d] || 0, r.signups[d] || 0)));
		const bar = (v, color) => `<div title="${v}" style="height:${Math.round((v || 0) / max * 70)}px;background:${color};border-radius:3px 3px 0 0;min-height:${v ? 2 : 0}px"></div>`;
		const visitsBy = {};
		r.visits.forEach((v) => { visitsBy[v.src] = (visitsBy[v.src] || 0) + +v.n; });
		view.innerHTML = `<div class="card"><h2>Last 30 days</h2><p class="muted" style="margin-top:0"><span style="color:#f2b33d">■</span> games vs computer · <span style="color:#7fd3a0">■</span> live games · <span style="color:#9ab7ff">■</span> new members</p>
			<div style="display:grid;grid-template-columns:repeat(30,1fr);gap:3px;align-items:end;height:80px">${days.map((d) => `<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:1px;align-items:end">${bar(cpuDay[d], '#f2b33d')}${bar(r.liveGames[d], '#7fd3a0')}${bar(r.signups[d], '#9ab7ff')}</div>`).join('')}</div>
			<div class="row muted" style="justify-content:space-between;font-size:.75rem"><span>${days[0]}</span><span>today</span></div></div>
			<div class="grid2"><div class="card"><h3>Games against the computer (30 days)</h3><table><tr><th>Level</th><th>Started</th><th>Finished</th><th>Players won</th><th>Computer won</th><th>Draws</th></tr>
				${[1, 2, 3, 4].map((l) => { const x = cpuLevel[l] || { s: 0, f: 0, w: 0, l: 0, d: 0 }; return `<tr><td>${LV[l]}</td><td>${x.s}</td><td>${x.f}</td><td>${x.w}</td><td>${x.l}</td><td>${x.d}</td></tr>`; }).join('')}</table></div>
			<div class="card"><h3>Where members came from</h3><table><tr><th>Answer to "How did you hear about us?"</th><th>Members</th></tr>${r.membersByHeard.map((x) => `<tr><td>${esc(x.heard || '(not answered)')}</td><td>${x.n}</td></tr>`).join('')}</table>
				<h3 style="margin-top:14px">By advert link</h3><table><tr><th>Advert</th><th>Visits (30 days)</th><th>Members</th></tr>${[...new Set([...Object.keys(visitsBy), ...r.membersBySource.map((x) => x.src).filter(Boolean)])].map((s) => `<tr><td>${esc((r.campaigns.find((c) => c.code === s) || {}).name || s)}</td><td>${visitsBy[s] || 0}</td><td>${(r.membersBySource.find((x) => x.src === s) || {}).n || 0}</td></tr>`).join('') || '<tr><td colspan="3" class="muted">No advert links used yet.</td></tr>'}</table></div></div>`;
	}

	/* ---------- adverts ---------- */
	async function adverts() {
		const r = await get('admin_stats');
		const site = location.origin;
		view.innerHTML = `<div class="grid2"><div class="card"><h2>New advert link</h2><p class="muted" style="margin-top:0">Make one link (and QR code) per advert: Facebook video, TikTok, newspaper, TV... The Statistics tab then shows how many visits and members each one brought.</p>
				<form class="stack" id="aF"><label>Advert name<input name="name" required placeholder="e.g. Vanguard newspaper, December"></label><label>Short code <small>(letters and numbers, no spaces)</small><input name="code" required pattern="[a-zA-Z0-9_-]+" placeholder="e.g. vanguard-dec"></label><button class="primary">Create link</button></form></div>
			<div class="card"><h2>Your advert links</h2><div class="list">${r.campaigns.map((c) => `<div class="item" style="align-items:flex-start"><div class="who"><b>${esc(c.name)}</b><small><a href="${site}/?src=${esc(c.code)}" target="_blank">${site}/?src=${esc(c.code)}</a></small></div><div><div class="qr" data-url="${site}/?src=${esc(c.code)}" style="background:#fff;padding:6px;border-radius:8px"></div><button class="small" data-dl="${esc(c.code)}" style="margin-top:6px">Download QR</button></div></div>`).join('') || '<p class="muted">None yet.</p>'}</div></div></div>`;
		document.querySelectorAll('.qr').forEach((el) => { try { new window.QRCode(el, { text: el.dataset.url, width: 120, height: 120, correctLevel: window.QRCode.CorrectLevel.M }); } catch (e) { el.textContent = 'QR unavailable'; } });
		document.getElementById('aF').addEventListener('submit', async (e) => { e.preventDefault(); try { await post('admin_campaign', Object.fromEntries(new FormData(e.target))); toast('Link created ✔'); adverts(); } catch (er) { toast(er.message); } });
		view.onclick = (e) => {
			const b = e.target.closest('[data-dl]'); if (!b) return;
			const holder = document.createElement('div');
			new window.QRCode(holder, { text: `${site}/?src=${b.dataset.dl}`, width: 1000, height: 1000, correctLevel: window.QRCode.CorrectLevel.M });
			setTimeout(() => { const c = holder.querySelector('canvas'); const a = document.createElement('a'); a.download = `naijadraftclub-qr-${b.dataset.dl}.png`; a.href = c.toDataURL('image/png'); a.click(); }, 100);
		};
	}

	/* ---------- launch ---------- */
	async function launch() {
		const r = await get('admin_overview');
		const s = r.settings;
		const link = s.preview_code ? `${location.origin}/club.html?preview=${encodeURIComponent(s.preview_code)}` : '';
		view.innerHTML = `<div class="grid2"><div class="card"><h2>1. Private test</h2><p class="muted" style="margin-top:0">While the club is closed, only people with this preview link can join and play. Send it to your testers.</p>
				${link ? `<p><b>Preview link:</b><br><a href="${link}">${esc(link)}</a></p>` : '<p class="muted">No preview link yet.</p>'}
				<button id="newCode">${link ? 'Make a new preview link (old one stops working)' : 'Create a preview link'}</button></div>
			<div class="card"><h2>2. Open day</h2><p>Club status: ${s.club_open === '1' ? '<b class="good">OPEN to everyone</b>' : '<b class="bad">closed (private test)</b>'}</p>
				<div class="row"><button class="primary" id="openNow" ${s.club_open === '1' ? 'disabled' : ''}>Open the club to everyone</button></div>
				<p class="muted" style="margin-top:14px">Then tell your waiting list (${r.counts.waitlist} people). Each person gets the email once, even if you press twice.</p>
				<button id="mailNow">Send "The club is open" email to the waiting list</button><p id="mailOut" class="muted"></p></div></div>`;
		document.getElementById('newCode').onclick = async () => {
			const code = Array.from(crypto.getRandomValues(new Uint8Array(9)), (b) => 'abcdefghjkmnpqrstuvwxyz23456789'[b % 31]).join('');
			await post('admin_settings', { preview_code: code }); toast('New preview link ✔'); launch();
		};
		document.getElementById('openNow').onclick = async () => { if (!confirm('Open the club to everyone now?')) return; await post('admin_settings', { club_open: '1' }); toast('The club is open! 🎉'); launch(); };
		document.getElementById('mailNow').onclick = async (e) => {
			if (!confirm('Send the opening email to everyone on the waiting list?')) return;
			e.target.disabled = true; document.getElementById('mailOut').textContent = 'Sending…';
			try { const m = await post('admin_launch_mail'); document.getElementById('mailOut').textContent = `Sent to ${m.sent} people.`; } catch (er) { document.getElementById('mailOut').textContent = er.message; }
		};
	}

	drawTabs();
	show();
})();
