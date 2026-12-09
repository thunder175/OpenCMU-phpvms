<?php

// For offline testing with an API response from a disposable phpVMS install.
$session = json_decode(stream_get_contents(STDIN), true);
$uuid = '[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
if (!is_array($session) || ($session['contract_version'] ?? null) !== 1
    || !is_string($session['session_id'] ?? null) || !preg_match('/\A'.$uuid.'\z/', $session['session_id'])
    || !is_string($session['signing_key'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $session['signing_key'])) {
    fwrite(STDERR, "Expected a version 1 session response on stdin.\n");
    exit(1);
}

$event = 'd79200d9-97b4-4fc2-b311-970574cedb69';
$signed = "OCMU1|{$session['session_id']}|{$event}|OUT|2025-02-15T14:05:09Z";
$tag = hash_hmac('sha256', $signed, hex2bin($session['signing_key']));
echo "ok {24680 DEMO123 telex {{$signed}|{$tag}}}\n";
