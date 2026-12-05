<?php
/**
 * Runs every minute from the hosting's cron jobs (never from the web):
 * - starts tournaments whose registration has closed, opens rounds whose time has come,
 * - ends games whose clock ran out even if nobody is watching (absent players lose on time),
 * - sends a few queued emails (tournament pairings), so the host's mail limit is never hit.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/club/core.php';
require __DIR__ . '/club/auth.php';
require __DIR__ . '/club/game.php';
require __DIR__ . '/club/wallet.php';
require __DIR__ . '/club/tournament.php';

ndc_club_db();
ndc_expire_games();
ndc_t_tick();
ndc_expire_orders();
ndc_mail_queue_send((int) ndc_setting('mail_per_min'));
ndc_set_setting('cron_last', (string) time()); // heartbeat: proves the cron job runs
