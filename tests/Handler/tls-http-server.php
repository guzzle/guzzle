<?php

/*
 * Minimal HTTPS server fixture for the stream handler TLS tests. Serves a fixed
 * body to each connection until it is terminated. Usage: php
 * tls-http-server.php <certificate-pem-path> [tls1.2]. The bound address is
 * printed on stdout once the server is listening.
 */

$certificate = $argv[1] ?? '';
if ($certificate === '' || !\is_file($certificate)) {
    \fwrite(\STDERR, "A certificate PEM path is required.\n");
    exit(1);
}

$mode = $argv[2] ?? null;
if ($mode !== null && $mode !== 'tls1.2') {
    \fwrite(\STDERR, "The optional mode must be tls1.2.\n");
    exit(1);
}

$context = \stream_context_create(['ssl' => ['local_cert' => $certificate]]);
$transport = $mode === 'tls1.2' ? 'tlsv1.2' : 'ssl';
$server = \stream_socket_server("$transport://127.0.0.1:0", $errno, $errstr, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    \fwrite(\STDERR, "Unable to start the TLS server: $errstr\n");
    exit(1);
}

\fwrite(\STDOUT, \stream_socket_get_name($server, false)."\n");

while (($connection = @\stream_socket_accept($server, 30)) !== false) {
    @\fread($connection, 8192);
    @\fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
    @\fclose($connection);
}
