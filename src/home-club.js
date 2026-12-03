/* Naija Draft Club — home page links to the club. The page itself (board + side panel) stays as it is;
   this only points "Play members live" to the right place and adds the member links to the menu. */
(function () {
	'use strict';
	const play = document.getElementById('playMembers');
	const extra = document.getElementById('navExtra');
	fetch('api/club.php?a=me', { credentials: 'same-origin' }).then((r) => r.json()).then((c) => {
		const me = c && c.user;
		if (play) {
						play.href = 'club.html#play'; // the Lobby: members play; visitors see it too, with "Join the club free"
		}
		if (extra) { if (me) extra.outerHTML = '<a href="club.html#wallet">Wallet</a>' + (me.role === 'admin' ? '<a href="admin.html">Admin</a>' : ''); else extra.remove(); }
	}).catch(() => {});
})();
