<?php
// © 2026 sun-dive — Apache License 2.0 (see LICENSE).
//
// ══ EVERY CHAIN CALL THIS SITE'S PHP MAKES GOES THROUGH HERE, INTO THE SERVER'S ONE QUEUE ═════════
//
// A server's address has one allowance at each chain service, whichever site on it is asking, so every site
// on the server shares one queue: jetmora's (bsv-http.php, a copy held to jetmora's byte for byte), its lock
// files in WOC_QUEUE, one per service. Each call starts 350 ms after the last one to that service ended, from
// whichever site; a refusal is asked again after the wait the service names. A queue rather than a limiter: a
// surge of visitors becomes a line, instead of everyone firing at once and the address being refused for all.
//
// A lookup asks BananaBlocks first, and WhatsOnChain when BananaBlocks gives no answer (no reply, a refusal it
// kept giving, a server error, or a body that is not the JSON asked for), in up to four rounds, as Phar Lap 2's
// provider does. A 404 is asked of the next service too, and given back only when none has the thing.
// ⚠ Script history is the exception, asked of WhatsOnChain alone: for these covenants' scripts BananaBlocks
// answers every form of it with an empty list, which a walk would read as "nothing spent the tip".
//
// Each request has a ceiling of calls, so one cold walk cannot hold a visitor's request for ever.
// ⚠ null always means WE DO NOT KNOW, never an answer: a throttled spent check is not "unspent", and a
// throttled history is not "the chain ends here".

require_once __DIR__ . '/bsv-http.php';

// The server's queue folder and the gap between calls; a test defines its own before including this.
defined('WOC_QUEUE')  || define('WOC_QUEUE', '/srv/data/chain-queue');
defined('WOC_GAP_MS') || define('WOC_GAP_MS', RateLimiter::DEFAULT_GAP_MS);
const WOC_REQ_BUDGET = 90;    // calls one request may make
const WOC_ROUNDS     = 4;     // rounds of asking the services in turn, half a second more apart each time
const WOC_BANANA     = 'https://bananablocks.com/api/v1/bsv/main';
const WOC_WOC        = 'https://api.whatsonchain.com/v1/bsv/main';

$WOC_REQ   = 0;        // calls made by this request
$WOC_QUIET = false;    // a lookup in this request got no answer from any service
$WOC_HTTP  = null;

/** This request's BsvHttp, its lock files in the server's queue folder. */
function woc_http() {
  global $WOC_HTTP;
  return $WOC_HTTP ??= new BsvHttp($GLOBALS['WOC_TRANSPORT'] ?? null, 3, WOC_GAP_MS, WOC_QUEUE);
}

/** The services a path is asked of, in turn: script history from WhatsOnChain alone (see the top). */
function woc_services($path) {
  return preg_match('#^/script/[^/]+/((un)?confirmed/)?history$#', $path) ? [WOC_WOC] : [WOC_BANANA, WOC_WOC];
}

/**
 * GET a path from the chain services. Returns [$code, $body], or [null, null] when no service answered or this
 * request has made all its calls. ⚠ CALLERS MUST TREAT null AS "WE DO NOT KNOW", never as an answer.
 */
function woc_raw($path, $ua = 'grafverse/1', $json = true) {
  global $WOC_REQ, $WOC_QUIET;
  $headers = ['User-Agent' => $ua] + ($json ? ['Accept' => 'application/json'] : []);
  for ($round = 0; $round < WOC_ROUNDS; $round++) {
    if ($round > 0) usleep(500000 * $round);
    $missing = null;
    foreach (woc_services($path) as $base) {
      if ($WOC_REQ >= WOC_REQ_BUDGET) return [null, null];
      $WOC_REQ++;
      try { $r = woc_http()->get($base . $path, $headers); }
      catch (Throwable $e) { continue; }                                          // no reply
      $code = $r['status'];
      if ($code === 429 || $code >= 500) continue;                                // no answer
      if ($code === 404) { $missing = [404, $r['body']]; continue; }              // the next may have it
      if ($json && $code === 200 && json_decode($r['body']) === null) continue;   // not the JSON asked for
      return [$code, $r['body']];
    }
    if ($missing !== null) return $missing;
  }
  $WOC_QUIET = true;
  return [null, null];
}

/** the common case: decoded JSON, or null for anything that is not a clean 200 */
function woc_json($path, $ua = 'grafverse/1') {
  [$code, $out] = woc_raw($path, $ua, true);
  if ($code !== 200 || $out === null) return null;
  $j = json_decode($out, true);
  return is_array($j) ? $j : null;
}

/** the status-code case (a /spent check is answered by 404 vs 200). null = we do not know. */
function woc_status($path, $ua = 'grafverse/1') {
  [$code, ] = woc_raw($path, $ua, false);
  return $code === null ? null : (int)$code;
}

/** True once this request can learn no more (a lookup got no answer, or its calls ran out): callers stop walking. */
function woc_blocked() {
  global $WOC_QUIET, $WOC_REQ;
  return $WOC_QUIET || $WOC_REQ >= WOC_REQ_BUDGET;
}
