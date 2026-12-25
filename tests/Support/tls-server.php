<?php

/*
 * Says yes to every token, over TLS and with a certificate of its own making.
 * Started by TlsServer.
 */

$dir = $argv[1];

file_put_contents($dir . '/openssl.cnf', "[req]\ndistinguished_name=dn\n[dn]\n[v3]\nsubjectAltName=IP:127.0.0.1\n");
$options = ['config' => $dir . '/openssl.cnf', 'private_key_bits' => 2048, 'digest_alg' => 'sha256', 'x509_extensions' => 'v3'];
$key = openssl_pkey_new($options);
$certificate = openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options), null, $key, 1, $options);
openssl_x509_export($certificate, $pem);
openssl_pkey_export($key, $keyPem, null, $options);
file_put_contents($dir . '/server.pem', $pem . $keyPem);

$context = stream_context_create(['ssl' => ['local_cert' => $dir . '/server.pem']]);
$server = stream_socket_server('ssl://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
file_put_contents($dir . '/port.new', substr(strrchr(stream_socket_get_name($server, false), ':'), 1));
rename($dir . '/port.new', $dir . '/port');

while (true) {
    // Fails if the client does not like the certificate.
    if ($client = @stream_socket_accept($server, 60)) {
        fread($client, 8192);
        $body = '{"valid":true,"user":{"id":7,"username":"jane","email":"jane@example.com"}}';
        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
        fclose($client);
    }
}
