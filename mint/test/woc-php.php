<?php
// © 2026 sun-dive — Apache License 2.0.
// woc.php · the chain-call path, graded offline.
//
//   php mint/test/woc-php.php        and   php -n mint/test/woc-php.php   (no extension is needed)
//
// Every call goes through jetmora's queue (bsv-http.php): BananaBlocks first, WhatsOnChain when it gives no
// answer, script history from WhatsOnChain alone, null for "we do not know". A fake transport stands in for both
// services, and the queue's lock files go to a folder of this test's own, never the server's.

$dir = sys_get_temp_dir() . '/woc-php-test-' . getmypid();
@mkdir($dir);
define('WOC_QUEUE', $dir);
define('WOC_GAP_MS', 0);

$ASKED  = [];     // every URL the fake was asked, in order
$ANSWER = null;   // fn(string $url): array{status, body, headers}, or throws for no reply
$WOC_TRANSPORT = function ($method, $url, $body, $headers) {
  global $ASKED, $ANSWER;
  $ASKED[] = $url;
  return ($ANSWER)($url);
};
require __DIR__ . '/../../woc.php';

$pass = 0; $fail = 0;
function check($name, $got, $want) {
  global $pass, $fail;
  $ok = $got === $want;
  echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : "\n      got:  " . json_encode($got) . "\n      want: " . json_encode($want)) . "\n";
  $ok ? $pass++ : $fail++;
}
function fresh() { global $ASKED, $WOC_REQ, $WOC_QUIET; $ASKED = []; $WOC_REQ = 0; $WOC_QUIET = false; }
function hosts() { global $ASKED; return array_map(fn($u) => $u === null ? null : parse_url($u, PHP_URL_HOST), $ASKED); }
function ok($body) { return ['status' => 200, 'body' => $body, 'headers' => []]; }
function code($c)  { return ['status' => $c, 'body' => '', 'headers' => ['retry-after' => '0']]; }
const BB = 'bananablocks.com', WOC = 'api.whatsonchain.com';
$SH = str_repeat('ab', 32);

echo "woc.php: every chain call through the server's one queue\n\n";

fresh(); $ANSWER = fn($u) => ok('{"txid":"aa"}');
check('a transaction: BananaBlocks answers, and is the only one asked', [woc_json('/tx/hash/aa'), hosts()], [['txid' => 'aa'], [BB]]);

fresh(); $ANSWER = fn($u) => str_contains($u, BB) ? code(429) : ok('{"txid":"aa"}');
check('BananaBlocks keeps refusing (asked again three times): WhatsOnChain answers', [woc_json('/tx/hash/aa'), hosts()], [['txid' => 'aa'], [BB, BB, BB, BB, WOC]]);

fresh(); $ANSWER = fn($u) => str_contains($u, BB) ? code(503) : ok('{"txid":"aa"}');
check('a server error at BananaBlocks: WhatsOnChain answers', [woc_json('/tx/hash/aa'), hosts()], [['txid' => 'aa'], [BB, WOC]]);

fresh(); $ANSWER = function ($u) { if (str_contains($u, BB)) throw new HttpError('no reply'); return ok('{"txid":"aa"}'); };
check('no reply from BananaBlocks: WhatsOnChain answers', [woc_json('/tx/hash/aa'), hosts()], [['txid' => 'aa'], [BB, WOC]]);

fresh(); $ANSWER = fn($u) => str_contains($u, BB) ? ok('<html>busy</html>') : ok('{"txid":"aa"}');
check('a page that is not JSON from BananaBlocks: WhatsOnChain answers', [woc_json('/tx/hash/aa'), hosts()], [['txid' => 'aa'], [BB, WOC]]);

fresh(); $ANSWER = fn($u) => str_contains($u, BB) ? code(404) : ok('{"txid":"aa"}');
check('a 404 from BananaBlocks is asked of WhatsOnChain, which has it', [woc_json('/tx/hash/aa'), hosts()], [['txid' => 'aa'], [BB, WOC]]);

fresh(); $ANSWER = fn($u) => code(404);
check('a spent check that both answer 404: unspent (404)', [woc_status('/tx/aa/0/spent'), hosts()], [404, [BB, WOC]]);

fresh(); $ANSWER = fn($u) => ok('{"txid":"bb","vin":0,"status":"confirmed"}');
check('a spent check BananaBlocks answers 200: spent (200), WhatsOnChain not asked', [woc_status('/tx/aa/0/spent'), hosts()], [200, [BB]]);

foreach (["/script/$SH/history", "/script/$SH/confirmed/history", "/script/$SH/unconfirmed/history"] as $p) {
  fresh(); $ANSWER = fn($u) => ok('[{"tx_hash":"aa","height":1}]');
  check('script history from WhatsOnChain alone: ' . str_replace($SH, '<sh>', $p), [woc_json($p), hosts()], [[['tx_hash' => 'aa', 'height' => 1]], [WOC]]);
}

fresh(); $ANSWER = function ($u) { throw new HttpError('no reply'); };
$t0 = microtime(true);
check('no answer from either, in every round: null, and woc_blocked()', [woc_json('/tx/hash/aa'), count(hosts()), woc_blocked()], [null, 8, true]);
check('  its four rounds wait 0.5, 1 and 1.5 s between them', round(microtime(true) - $t0) >= 3, true);

fresh(); $ANSWER = fn($u) => code(404);
for ($i = 0; $i < WOC_REQ_BUDGET / 2; $i++) woc_status("/tx/$i/0/spent");
check('the ceiling: after ' . WOC_REQ_BUDGET . ' calls nothing more is asked', [woc_status('/tx/x/0/spent'), count(hosts()), woc_blocked()], [null, WOC_REQ_BUDGET, true]);

$locks = array_map('basename', glob("$dir/.ratelimit-*"));
sort($locks);
check('the queue: one lock file per service, in the queue folder given',
  $locks, ['.ratelimit-' . substr(hash('sha256', WOC), 0, 16), '.ratelimit-' . substr(hash('sha256', BB), 0, 16)]);

$jetmora = __DIR__ . '/../../../jetmora/server/wallet/bsv/http.php';
if (is_file($jetmora)) check("bsv-http.php is jetmora's http.php, byte for byte", file_get_contents(__DIR__ . '/../../bsv-http.php'), file_get_contents($jetmora));
else echo "SKIP  bsv-http.php against jetmora's http.php (no jetmora checkout beside this one)\n";

foreach (glob("$dir/.ratelimit-*") as $f) @unlink($f);
@rmdir($dir);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
