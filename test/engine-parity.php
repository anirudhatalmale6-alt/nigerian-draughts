<?php
// Proves the PHP server engine agrees with the browser engine: node test/parity-gen.js | php test/engine-parity.php
require __DIR__ . '/../api/engine.php';
$cases = json_decode(stream_get_contents(STDIN), true);
$bad = 0; $moves = 0;
foreach ($cases as $i => $t) {
	$s = ['board' => $t['board'], 'turn' => $t['turn'], 'quietPlies' => $t['quietPlies']];
	$keys = array_map('ndc_move_key', ndc_legal_moves($s)); sort($keys);
	$moves += count($keys);
	if ($keys !== $t['keys'] || ndc_result($s) !== $t['result'] || ndc_draw_reason($s) !== $t['draw']) {
		if (++$bad <= 3) fwrite(STDERR, "MISMATCH #$i\nphp: " . json_encode($keys) . ' ' . json_encode(ndc_result($s)) . "\njs:  " . json_encode($t['keys']) . ' ' . json_encode($t['result']) . "\n");
	}
	// a legal move is accepted, a tampered one is refused
	if ($keys) {
		$all = ndc_legal_moves($s);
		if (!ndc_find_legal($s, $all[0])) { $bad++; fwrite(STDERR, "find_legal rejected a legal move #$i\n"); }
		$fake = $all[0]; $fake['path'][count($fake['path']) - 1] = [0, 0];
		$found = ndc_find_legal($s, $fake);
		if ($found !== null && !in_array(ndc_move_key($fake), $keys, true)) { $bad++; fwrite(STDERR, "accepted an illegal move #$i\n"); }
		if ($found === null && in_array(ndc_move_key($fake), $keys, true)) { $bad++; fwrite(STDERR, "rejected a legal move #$i\n"); }
		$fake2 = $all[0]; $fake2['captures'] = []; // claiming a capture-free version of a capture
		if ($all[0]['captures'] && ndc_find_legal($s, $fake2) !== null) { $bad++; fwrite(STDERR, "accepted capture-less move #$i\n"); }
	}
}
printf("%d positions, %d legal moves compared, %d mismatches\n", count($cases), $moves, $bad);
exit($bad ? 1 : 0);
