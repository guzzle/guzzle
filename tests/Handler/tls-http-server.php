<?php

declare(strict_types=1);

/*
 * Minimal HTTPS server fixture for the stream handler TLS tests. Serves a fixed
 * body to each connection until it is terminated and reports whether the
 * handshake resumed a TLS session in the X-TLS-Session-Reused response header.
 * In tunnel mode, the server listens in plain text as an HTTP proxy, accepts
 * each CONNECT, then negotiates TLS as the origin and serves the CONNECT and
 * tunneled request heads it received as a JSON body. In chunked mode, each line
 * read from stdin releases the next piece of a chunked response instead, the
 * first carrying the headers and the first chunk, and the connection then stays
 * open until stdin delivers another line or closes. Usage: php
 * tls-http-server.php <certificate-pem-path> [tls1.2|tunnel|chunked]. The bound
 * address is printed on stdout once the server is listening.
 */

$certificate = $argv[1] ?? '';
if ($certificate === '' || !\is_file($certificate)) {
    \fwrite(\STDERR, "A certificate PEM path is required.\n");
    exit(1);
}

$mode = $argv[2] ?? null;
if ($mode !== null && $mode !== 'tls1.2' && $mode !== 'tunnel' && $mode !== 'chunked') {
    \fwrite(\STDERR, "The optional mode must be tls1.2, tunnel or chunked.\n");
    exit(1);
}

// Enabling the server-side session cache makes PHP 8.6 create the server
// SSL_CTX when the socket starts listening and share it across accepted
// connections. Without it every accept builds a fresh SSL_CTX, so TLS 1.2
// session IDs land in per-connection caches and TLS 1.3 tickets are sealed
// with per-connection ticket keys, and no handshake can ever resume. The
// session_id_context is required because the server context defaults to
// SSL_VERIFY_PEER. Older runtimes ignore both options.
$ssl = [
    'local_cert' => $certificate,
    'session_cache' => true,
    'session_id_context' => 'guzzle-test',
];
if ($mode === 'tls1.2') {
    $ssl['min_proto_version'] = \STREAM_CRYPTO_PROTO_TLSv1_2;
    $ssl['max_proto_version'] = \STREAM_CRYPTO_PROTO_TLSv1_2;
}
$context = \stream_context_create(['ssl' => $ssl]);
$transport = $mode === 'tunnel' ? 'tcp' : 'ssl';
$server = \stream_socket_server("$transport://127.0.0.1:0", $errno, $errstr, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    \fwrite(\STDERR, "Unable to start the TLS server: $errstr\n");
    exit(1);
}

\fwrite(\STDOUT, \stream_socket_get_name($server, false)."\n");

$readHead = static function ($connection): string {
    $head = '';
    while (\strpos($head, "\r\n\r\n") === false) {
        $chunk = @\fread($connection, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $head .= $chunk;
    }

    return $head;
};

while (($connection = @\stream_socket_accept($server, 30)) !== false) {
    if ($mode === 'tunnel') {
        $connect = $readHead($connection);
        @\fwrite($connection, "HTTP/1.1 200 Connection established\r\n\r\n");
        @\stream_socket_enable_crypto($connection, true, \STREAM_CRYPTO_METHOD_TLS_SERVER);
        $body = (string) \json_encode(['connect' => $connect, 'request' => $readHead($connection)]);
        @\fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: ".\strlen($body)."\r\nConnection: close\r\n\r\n$body");
        @\fclose($connection);
        continue;
    }
    @\fread($connection, 8192);
    if ($mode === 'chunked') {
        $pieces = [
            "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n1\r\na\r\n",
            "1\r\nb\r\n",
            "1\r\nc\r\n0\r\n\r\n",
        ];
        foreach ($pieces as $piece) {
            if (\fgets(\STDIN) === false) {
                break;
            }
            @\fwrite($connection, $piece);
        }
        \fgets(\STDIN);
        @\fclose($connection);
        continue;
    }
    // PHP 8.6 reports whether the accepted handshake resumed a TLS session;
    // older runtimes omit the flag and always report 0.
    $metadata = \stream_get_meta_data($connection);
    $reused = !empty($metadata['crypto']['session_reused']) ? '1' : '0';
    @\fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nX-TLS-Session-Reused: $reused\r\nConnection: close\r\n\r\nok");
    @\fclose($connection);
}
