/**
 * Board drawing and move entry for live games, watching and streaming (club pages).
 * Same look and tap-by-tap capture entry as the game against the computer.
 *
 *   const view = BoardView(el, { onMove(move) {...} });
 *   view.set(state, { lastMove, flipped, myColor });   // myColor null = watch only
 *   view.animate(move, done)                           // shows a received move jump by jump
 */
(function (root) {
	'use strict';
	const D = root.Draughts;

	function BoardView(el, opts = {}) {
		let state = null, lastMove = null, flipped = false, myColor = null, locked = false;
		let selected = null, partial = [], anim = null, slide = null;

		const prefixMatches = (m) => partial.every((sq, i) => D.sameSq(m.path[i], sq));
		const myTurn = () => !!state && !locked && myColor && state.turn === myColor;
		const candidates = () => (selected ? D.legalMoves(state).filter((m) => D.sameSq(m.from, selected) && prefixMatches(m)) : []);

		function render() {
			if (!state) return;
			el.innerHTML = '';
			const moves = D.legalMoves(state);
			const movable = new Set(myTurn() ? moves.map((m) => m.from.join(',')) : []);
			const cands = candidates();
			const hints = new Set(cands.map((m) => (m.path[partial.length] || []).join(',')));
			let showFrom = null, showPath = [];
			const taken = new Set();
			if (anim) {
				showFrom = anim.move.from; showPath = anim.move.path.slice(0, anim.step);
				anim.move.captures.slice(0, anim.step).forEach((c) => taken.add(c.join(',')));
			} else if (selected && partial.length) {
				showFrom = selected; showPath = partial;
				cands.forEach((m) => m.captures.slice(0, partial.length).forEach((c) => taken.add(c.join(','))));
			}
			const lastSq = new Set(lastMove && !anim ? [lastMove.from, ...lastMove.path].map((s) => s.join(',')) : []);
			const cur = showPath.length ? showPath[showPath.length - 1] : selected;
			for (let i = 0; i < 10; i++) {
				for (let j = 0; j < 10; j++) {
					const r = flipped ? 9 - i : i, c = flipped ? 9 - j : j, k = r + ',' + c;
					const sq = document.createElement('div');
					sq.className = 'sq ' + (D.isDark(r, c) ? 'dark' : 'light');
					if (lastSq.has(k)) sq.classList.add('last');
					if (cur && cur[0] === r && cur[1] === c && (selected || anim)) sq.classList.add('sel');
					if (hints.has(k)) sq.classList.add('hint');
					if (!selected && movable.has(k)) sq.classList.add('movable');
					let p = state.board[r][c];
					if (showFrom && showPath.length) {
						if (D.sameSq(showFrom, [r, c])) p = 0;
						if (D.sameSq(cur, [r, c])) p = state.board[showFrom[0]][showFrom[1]];
					}
					if (p) {
						const s = document.createElement('div');
						s.className = 'seed ' + D.colorOf(p) + (D.isKing(p) ? ' king' : '') + (taken.has(k) ? ' taken' : '');
						if (slide && D.sameSq(slide.to, [r, c])) {
							const col = (q) => (flipped ? 9 - q[1] : q[1]), row = (q) => (flipped ? 9 - q[0] : q[0]);
							s.style.setProperty('--dx', col(slide.from) - col(slide.to));
							s.style.setProperty('--dy', row(slide.from) - row(slide.to));
							s.classList.add('slide');
						}
						sq.appendChild(s);
					}
					if (D.isDark(r, c)) sq.addEventListener('click', () => onSquare(r, c));
					el.appendChild(sq);
				}
			}
			if (slide) { const s = slide; setTimeout(() => { if (slide === s) slide = null; }, 0); }
			if (opts.onRender) opts.onRender({ selecting: !!(selected && partial.length), mustCapture: !!(moves.length && moves[0].captures.length) });
		}

		function onSquare(r, c) {
			if (!myTurn() || anim) return;
			const p = state.board[r][c];
			if (!partial.length && p && D.colorOf(p) === state.turn) {
				const own = D.legalMoves(state).filter((m) => D.sameSq(m.from, [r, c]));
				selected = own.length ? [r, c] : null; partial = []; render(); return;
			}
			if (!selected) return;
			const cands = candidates().filter((m) => m.path[partial.length] && D.sameSq(m.path[partial.length], [r, c]));
			if (!cands.length) { if (!partial.length) { selected = null; render(); } return; }
			partial.push([r, c]);
			slide = { from: partial.length > 1 ? partial[partial.length - 2] : selected, to: [r, c] };
			const done = cands.find((m) => m.path.length === partial.length);
			const more = cands.some((m) => m.path.length > partial.length);
			if (opts.onStep) opts.onStep(cands[0]);
			if (done && !more) {
				const move = done;
				const before = state;
				// Shown at once on this phone; the server confirms (or the view is refreshed if it refuses).
				state = D.applyMove(state, move); lastMove = move; selected = null; partial = []; locked = true;
				render();
				if (opts.onMove) opts.onMove(move, before);
			} else render();
		}

		return {
			set(s, o = {}) {
				// The server sends board, turn and quiet-move count only; the rules engine also keeps a history list.
				state = Object.assign({ history: [] }, s, { history: s.history || [] }); lastMove = o.lastMove !== undefined ? o.lastMove : lastMove;
				if (o.flipped !== undefined) flipped = o.flipped;
				if (o.myColor !== undefined) myColor = o.myColor;
				locked = false; selected = null; partial = []; anim = null;
				render();
			},
			/** Plays a move received from the server, jump by jump. */
			animate(move, done) {
				const before = state;
				anim = { move, step: 0 }; selected = null; partial = [];
				const step = () => {
					if (!anim) return;
					if (anim.step < move.path.length) {
						anim.step++;
						slide = { from: anim.step > 1 ? move.path[anim.step - 2] : move.from, to: move.path[anim.step - 1] };
						if (opts.onStep) opts.onStep(move);
						render();
						setTimeout(step, move.captures.length ? 380 : 220);
						return;
					}
					anim = null; state = D.applyMove(before, move); lastMove = move; locked = false;
					render(); if (done) done(state);
				};
				step();
			},
			get state() { return state; },
			get busy() { return !!anim; },
			unlock() { locked = false; render(); },
		};
	}
	root.BoardView = BoardView;
})(typeof self !== 'undefined' ? self : this);
