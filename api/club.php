<?php
/**
 * Club API: one address, ?a=<action>. Reads are GET; anything that changes data is POST with the
 * X-NDC header (which a form on another website cannot send).
 */

declare(strict_types=1);

require __DIR__ . '/club/core.php';
require __DIR__ . '/club/auth.php';
require __DIR__ . '/club/game.php';
require __DIR__ . '/club/wallet.php';
require __DIR__ . '/club/tournament.php';
require __DIR__ . '/club/admin.php';

$a = (string) ($_GET['a'] ?? '');

$get = [
	'me' => 'ndc_act_me', 'lobby' => 'ndc_act_lobby', 'game' => 'ndc_act_game', 'live' => 'ndc_act_live',
	'leaderboard' => 'ndc_act_leaderboard', 'history' => 'ndc_act_history', 'wallet' => 'ndc_act_wallet',
	'challenge_info' => 'ndc_act_challenge_info', 'tournaments' => 'ndc_act_tournaments', 'tournament' => 'ndc_act_tournament',
	'my_umpire' => 'ndc_act_my_umpire', 'tax_report' => 'ndc_act_tax_report',
	'admin_overview' => 'ndc_act_admin_overview', 'admin_mail' => 'ndc_act_admin_mail', 'admin_members' => 'ndc_act_admin_members', 'admin_payments' => 'ndc_act_admin_payments', 'admin_review' => 'ndc_act_admin_review',
	'admin_stats' => 'ndc_act_admin_stats', 'admin_games' => 'ndc_act_admin_games',
];
$post = [
	'signup' => 'ndc_act_signup', 'login' => 'ndc_act_login', 'logout' => 'ndc_act_logout', 'reset_request' => 'ndc_act_reset_request',
	'reset_do' => 'ndc_act_reset_do', 'profile' => 'ndc_act_profile', 'preview' => 'ndc_act_preview',
	'challenge' => 'ndc_act_challenge', 'cancel_challenge' => 'ndc_act_cancel_challenge', 'accept' => 'ndc_act_accept',
	'move' => 'ndc_act_move', 'resign' => 'ndc_act_resign', 'draw' => 'ndc_act_draw', 'banter' => 'ndc_act_banter',
	'buy' => 'ndc_act_buy', 'pay_membership' => 'ndc_act_pay_membership', 'cashout' => 'ndc_act_cashout',
	't_join' => 'ndc_act_t_join', 't_leave' => 'ndc_act_t_leave', 't_confirm' => 'ndc_act_t_confirm',
	't_save' => 'ndc_act_t_save', 't_start' => 'ndc_act_t_start', 't_umpire' => 'ndc_act_t_umpire', 't_paid' => 'ndc_act_t_paid',
	'admin_member' => 'ndc_act_admin_member', 't_schedule' => 'ndc_act_t_schedule', 'admin_purchase' => 'ndc_act_admin_purchase', 'admin_cashout' => 'ndc_act_admin_cashout',
	'admin_settings' => 'ndc_act_admin_settings', 'admin_mail_save' => 'ndc_act_admin_mail_save', 'admin_campaign' => 'ndc_act_admin_campaign', 'admin_launch_mail' => 'ndc_act_admin_launch_mail',
	'track' => 'ndc_act_track', 'visit' => 'ndc_act_visit',
];

try {
	ndc_club_db();
	if (isset($get[$a])) {
		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') ndc_json(405, ['error' => 'GET only']);
		$get[$a]($_GET);
	} elseif (isset($post[$a])) {
		$in = ndc_club_post();
		if (!empty($in['website'])) ndc_json(200, ['ok' => true]); // honeypot
		$post[$a]($in);
	}
	ndc_json(404, ['error' => 'Unknown action']);
} catch (Throwable $e) {
	error_log('NDC club error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
	if (ndc_club_db()->inTransaction()) ndc_club_db()->rollBack();
	ndc_json(500, ['error' => 'Something went wrong on our side. Please try again.']);
}
