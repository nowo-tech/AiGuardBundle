<?php

declare(strict_types=1);

/*
 * A tiny DNS test server for the socket transport tests: listens on 127.0.0.1 (UDP and TCP, same random port), prints
 * the port, and answers every query with the query itself flagged as an answer. Modes (first argument): `echo`,
 * `silent` (never answers) or `close` (TCP connections are closed without an answer). Exits after 20 idle seconds.
 */

$mode = $argv[1] ?? 'echo';
$udp  = stream_socket_server('udp://127.0.0.1:0', $errno, $error, \STREAM_SERVER_BIND);
if ($udp === false) {
    fwrite(\STDERR, $error . "\n");
    exit(1);
}
$name = (string) stream_socket_get_name($udp, false);
$port = (int) substr($name, strrpos($name, ':') + 1);
$tcp  = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error);
if ($tcp === false) {
    fwrite(\STDERR, $error . "\n");
    exit(1);
}
echo $port . "\n";
flush();

$answer = static fn (string $query): string => strlen($query) < 3 ? $query : substr($query, 0, 2) . chr(ord($query[2]) | 0x80) . substr($query, 3);
while (true) {
    $read   = [$udp, $tcp];
    $write  = null;
    $except = null;
    if (stream_select($read, $write, $except, 20) < 1) {
        exit(0);
    }
    foreach ($read as $socket) {
        if ($socket === $udp) {
            $query = stream_socket_recvfrom($udp, 65535, 0, $peer);
            if ($mode !== 'silent' && is_string($query)) {
                stream_socket_sendto($udp, $answer($query), 0, $peer);
            }
            continue;
        }
        $client = @stream_socket_accept($tcp, 1);
        if ($client === false) {
            continue;
        }
        $length = unpack('n', (string) fread($client, 2))[1] ?? 0;
        $query  = $length > 0 ? (string) fread($client, $length) : '';
        if ($mode === 'echo') {
            $reply = $answer($query);
            fwrite($client, pack('n', strlen($reply)) . $reply);
        }
        fclose($client);
    }
}
