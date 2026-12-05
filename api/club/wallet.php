<?php
/** Token wallet: buying tokens and membership by bank transfer, cash-out requests. All approved by the office. */

declare(strict_types=1);

function ndc_ref_code(): string {
	return 'DRAFT-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
}

function ndc_act_wallet(): void {
	$u = ndc_require_user();
	$db = ndc_club_db();
	$q = $db->prepare('SELECT delta, kind, note, created_at FROM ledger WHERE user_id = ? ORDER BY id DESC LIMIT 50');
	$q->execute([$u['id']]);
	$p = $db->prepare('SELECT id, kind, tokens, amount_ngn, ref_code, status, created_at FROM purchases WHERE user_id = ? ORDER BY id DESC LIMIT 20');
	$p->execute([$u['id']]);
	$c = $db->prepare('SELECT id, tokens, amount_ngn, status, note, created_at FROM cashouts WHERE user_id = ? ORDER BY id DESC LIMIT 20');
	$c->execute([$u['id']]);
	ndc_json(200, [
		'tokens' => ndc_balance((int) $u['id']), 'tokenNgn' => (int) ndc_setting('token_ngn'), 'money' => ndc_setting('money_enabled') === '1',
		'bank' => ndc_setting('bank_details'), 'cashoutFee' => (int) ndc_setting('cashout_fee_pct'), 'refundable' => ndc_refundable((int) $u['id']), 'starter' => (int) ndc_setting('starter_tokens'), 'history' => $q->fetchAll(), 'purchases' => $p->fetchAll(), 'cashouts' => $c->fetchAll(),
		'memberUntil' => $u['member_until'], 'member' => ndc_member_active($u), 'paidMembership' => ndc_setting('paid_membership') === '1',
		'membershipNgn' => (int) ndc_setting('membership_ngn'),
	]);
}

/** A member says how many tokens they want; they get a reference to put on their bank transfer. */
function ndc_act_buy(array $in): void {
	$u = ndc_require_user();
	if (ndc_setting('money_enabled') !== '1') ndc_json(422, ['error' => 'Token sales are not switched on yet.']);
	$tokens = (int) ($in['tokens'] ?? 0);
	if ($tokens < 1) ndc_json(422, ['error' => 'Please enter how many tokens you want.']);
	if ($tokens > 1000000) ndc_json(422, ['error' => 'That is a very large order. Please split it into smaller orders.']); // only a guard against typos
	$pending = ndc_club_db()->prepare("SELECT COUNT(*) FROM purchases WHERE user_id = ? AND status = 'pending'");
	$pending->execute([$u['id']]);
	if ((int) $pending->fetchColumn() >= 3) ndc_json(429, ['error' => 'You already have 3 payments waiting for approval.']);
	$amount = $tokens * (int) ndc_setting('token_ngn');
	$ref = ndc_ref_code();
	ndc_club_db()->prepare('INSERT INTO purchases (user_id, kind, tokens, amount_ngn, ref_code, created_at) VALUES (?, ?, ?, ?, ?, ?)')
		->execute([$u['id'], 'tokens', $tokens, $amount, $ref, time()]);
	ndc_notify("Token order $ref: {$u['name']} - $tokens tokens", "{$u['name']} ({$u['email']}) ordered $tokens tokens for " . number_format($amount) . " Naira.\nReference on the transfer: $ref\n\nApprove it in the admin page once the money has arrived: " . ndc_site() . "/admin.html\n");
	ndc_json(200, ['ref' => $ref, 'amount' => $amount, 'bank' => ndc_setting('bank_details')]);
}

function ndc_act_pay_membership(): void {
	$u = ndc_user();
	if (!$u) ndc_json(401, ['error' => 'Please log in.', 'login' => true]);
	if (ndc_setting('paid_membership') !== '1') ndc_json(422, ['error' => 'Membership is free at the moment.']);
	$amount = (int) ndc_setting('membership_ngn');
	$ref = ndc_ref_code();
	ndc_club_db()->prepare('INSERT INTO purchases (user_id, kind, tokens, amount_ngn, ref_code, created_at) VALUES (?, ?, ?, ?, ?, ?)')
		->execute([$u['id'], 'membership', 0, $amount, $ref, time()]);
	ndc_notify("Membership payment $ref: {$u['name']}", "{$u['name']} ({$u['email']}) is paying the yearly membership (" . number_format($amount) . " Naira).\nReference: $ref\n\nApprove it in the admin page once the money has arrived: " . ndc_site() . "/admin.html\n");
	ndc_json(200, ['ref' => $ref, 'amount' => $amount, 'bank' => ndc_setting('bank_details')]);
}

function ndc_act_cashout(array $in): void {
	$u = ndc_require_user();
	if (ndc_setting('money_enabled') !== '1') ndc_json(422, ['error' => 'Cash-out is not switched on yet.']);
	$tokens = (int) ($in['tokens'] ?? 0);
	$bank = ndc_text($in['bank'] ?? '', 60);
	$acct = preg_replace('/\D/', '', (string) ($in['account'] ?? '')) ?? '';
	$name = ndc_text($in['accountName'] ?? '', 80);
	if ($tokens < 1) ndc_json(422, ['error' => 'Choose how many tokens to cash out.']);
	if ($bank === '' || strlen($acct) !== 10 || mb_strlen($name) < 3) ndc_json(422, ['error' => 'Please enter your bank, 10-digit account number and account name.']);
	$db = ndc_club_db();
	$db->beginTransaction();
	if (ndc_balance((int) $u['id']) < $tokens) { $db->rollBack(); ndc_json(422, ['error' => 'You don\'t have that many tokens.']); }
	$refundable = ndc_refundable((int) $u['id']);
	if ($tokens > $refundable) { $db->rollBack(); ndc_json(422, ['error' => "You can refund up to $refundable tokens." . (ndc_balance((int) $u['id']) > $refundable ? " Free welcome tokens, and anything won with them, can't be refunded." : '')]); }
	// Refund value of the tokens, less the service charge (15% by default, set in the admin page).
	$gross = $tokens * (int) ndc_setting('token_ngn');
	$amount = $gross - (int) round($gross * min(100, (int) ndc_setting('cashout_fee_pct')) / 100);
	$db->prepare('INSERT INTO cashouts (user_id, tokens, amount_ngn, bank_name, account_no, account_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
		->execute([$u['id'], $tokens, $amount, $bank, $acct, $name, time()]);
	$cid = (int) $db->lastInsertId();
	// The tokens are set aside at once, so they can't be staked while the request waits.
	ndc_ledger((int) $u['id'], -$tokens, 'cashout', "cashout:$cid", 'Cash-out request #' . $cid);
	$db->commit();
	ndc_notify("Cash-out request #$cid: {$u['name']} - " . number_format($amount) . ' Naira', "{$u['name']} ({$u['email']}) asks to cash out $tokens tokens: pay " . number_format($amount) . " Naira (after the " . ndc_setting('cashout_fee_pct') . "% service charge).\nBank: $bank\nAccount: $acct ($name)\n\nPay it, then mark it paid in the admin page: " . ndc_site() . "/admin.html\n");
	ndc_json(200, ['ok' => true, 'id' => $cid, 'amount' => $amount]);
}

/** Orders nobody paid for cancel themselves after a few days (setting order_days); the member gets a short email. */
function ndc_expire_orders(): int {
	$days = (int) ndc_setting('order_days');
	if ($days <= 0) return 0;
	$db = ndc_club_db();
	$q = $db->prepare("SELECT p.*, u.name, u.email FROM purchases p JOIN users u ON u.id = p.user_id WHERE p.status = 'pending' AND p.created_at < ?");
	$q->execute([time() - $days * 86400]);
	$n = 0;
	foreach ($q->fetchAll() as $p) {
		$up = $db->prepare("UPDATE purchases SET status = 'expired', decided_at = ?, note = ? WHERE id = ? AND status = 'pending'");
		$up->execute([time(), 'No payment received within ' . $days . ' days', $p['id']]);
		if ($up->rowCount() !== 1) continue;
		$n++;
		ndc_mail_queue($p['email'], "Your order {$p['ref_code']} has expired", "Hello {$p['name']},\n\nWe did not receive a bank transfer for your order {$p['ref_code']} (" . number_format((int) $p['amount_ngn']) . " Naira) within $days days, so it has been cancelled.\n\nIf you have paid, please contact the club with your transfer details.\nYou can place a new order any time in your Wallet:\n" . ndc_site() . "/club.html#wallet\n\nNaija Draft Club\n");
	}
	return $n;
}

