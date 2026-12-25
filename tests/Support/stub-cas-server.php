<?php

/*
 * Stands in for One System in the tests. Started by StubCasServer with
 * PHP's built-in web server. Like the real server it answers a token once.
 *
 * Every token is a file in $dir/tokens that holds the reply. The file is
 * renamed when the token is used, so of two requests only one can win.
 */

$dir = getenv('CAS_STUB_DIR');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = file_get_contents('php://input');
$input = json_decode($body, true) ?: [];

file_put_contents($dir . '/requests.log', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'headers' => array_change_key_case(getallheaders(), CASE_LOWER),
    'body' => $input,
]) . "\n", FILE_APPEND | LOCK_EX);

header('Content-Type: application/json');

if ($path === '/ready') {
    exit('{}');
}

if ($path === '/api/logout') {
    exit('{"success":true}');
}

// Says yes to everybody, like the server of an attacker.
if ($path === '/elsewhere') {
    exit('{"valid":true,"user":{"id":1,"username":"evil","email":"evil@example.com"}}');
}

$clientIsKnown = isset($input['client_id'], $input['client_secret'])
    && $input['client_id'] === getenv('CAS_STUB_CLIENT_ID')
    && $input['client_secret'] === getenv('CAS_STUB_CLIENT_SECRET');

if (! $clientIsKnown) {
    http_response_code(401);
    exit('{"error":"Invalid client credentials"}');
}

if ($path === '/api/sso/token') {
    exit(json_encode(['token' => 'header.issued.signature', 'redirect_url' => 'http://app.test/cas/callback?token=header.issued.signature']));
}

if ($path === '/api/validate-token' || $path === '/api/sso/validate') {
    $file = $dir . '/tokens/' . hash('sha256', (string) ($input['token'] ?? ''));

    if (! @rename($file, $file . '.used')) {
        http_response_code(401);
        exit('{"error":"Token has already been used"}');
    }

    $reply = json_decode(file_get_contents($file . '.used'), true);
    array_map('header', $reply['headers']);
    http_response_code($reply['status']);
    exit($reply['body']);
}

http_response_code(404);
echo '{"error":"Not found"}';
