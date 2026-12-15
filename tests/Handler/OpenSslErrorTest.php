<?php

declare(strict_types=1);

namespace GuzzleHttp\Tests\Handler;

use GuzzleHttp\Handler\OpenSslError;
use PHPUnit\Framework\TestCase;

/**
 * @covers \GuzzleHttp\Handler\OpenSslError
 */
class OpenSslErrorTest extends TestCase
{
    /**
     * @dataProvider errorLineProvider
     */
    public function testTellsWhetherTheHandshakeFailsAgain(string $line, bool $expected): void
    {
        self::assertSame($expected, OpenSslError::isRepeating($line));
    }

    public static function errorLineProvider(): iterable
    {
        // The peer refused the handshake with a fatal alert. OpenSSL 3.5 wrote
        // these lines unless the set names another version.
        yield 'alert 40' => ['error:0A000410:SSL routines::ssl/tls alert handshake failure', true];
        yield 'alert 42' => ['error:0A000412:SSL routines::ssl/tls alert bad certificate', true];
        yield 'alert 43' => ['error:0A000413:SSL routines::ssl/tls alert unsupported certificate', true];
        yield 'alert 44' => ['error:0A000414:SSL routines::ssl/tls alert certificate revoked', true];
        yield 'alert 45' => ['error:0A000415:SSL routines::ssl/tls alert certificate expired', true];
        yield 'alert 46' => ['error:0A000416:SSL routines::ssl/tls alert certificate unknown', true];
        yield 'alert 47' => ['error:0A000417:SSL routines::ssl/tls alert illegal parameter', true];
        yield 'alert 48' => ['error:0A000418:SSL routines::tlsv1 alert unknown ca', true];
        yield 'alert 49' => ['error:0A000419:SSL routines::tlsv1 alert access denied', true];
        yield 'alert 70' => ['error:0A00042E:SSL routines::tlsv1 alert protocol version', true];
        yield 'alert 71' => ['error:0A00042F:SSL routines::tlsv1 alert insufficient security', true];
        yield 'alert 86' => ['error:0A00043E:SSL routines::tlsv1 alert inappropriate fallback', true];
        yield 'alert 109' => ['error:0A000455:SSL routines::tlsv13 alert missing extension', true];
        yield 'alert 110' => ['error:0A000456:SSL routines::tlsv1 unsupported extension', true];
        yield 'alert 112' => ['error:0A000458:SSL routines::tlsv1 unrecognized name', true];
        yield 'alert 116' => ['error:0A00045C:SSL routines::tlsv13 alert certificate required', true];
        yield 'alert 120' => ['error:0A000460:SSL routines::tlsv1 alert no application protocol', true];

        // The library ended the handshake itself.
        yield 'certificate verify failed, OpenSSL 1.1.1' => ['error:1416F086:SSL routines:tls_process_server_certificate:certificate verify failed', true];
        yield 'no protocols available' => ['error:0A0000BF:SSL routines::no protocols available', true];
        yield 'unsupported protocol, OpenSSL 1.1.1' => ['error:1425F102:SSL routines:ssl_choose_client_version:unsupported protocol', true];
        yield 'wrong version number' => ['error:0A00010B:SSL routines::wrong version number', true];
        yield 'unsafe legacy renegotiation disabled' => ['error:0A000152:SSL routines::unsafe legacy renegotiation disabled', true];

        // An alert that does not say the offer was refused.
        yield 'alert 0' => ['error:0A0003E8:SSL routines::reason(1000)', false];
        yield 'alert 10' => ['error:0A0003F2:SSL routines::ssl/tls alert unexpected message', false];
        yield 'alert 20' => ['error:0A0003FC:SSL routines::ssl/tls alert bad record mac', false];
        yield 'alert 21' => ['error:0A0003FD:SSL routines::tlsv1 alert decryption failed', false];
        yield 'alert 22' => ['error:0A0003FE:SSL routines::tlsv1 alert record overflow', false];
        yield 'alert 30' => ['error:0A000406:SSL routines::ssl/tls alert decompression failure', false];
        yield 'alert 41' => ['error:0A000411:SSL routines::ssl/tls alert no certificate', false];
        yield 'alert 50, which a message corrupted on the way causes' => ['error:0A00041A:SSL routines::tlsv1 alert decode error', false];
        yield 'alert 51' => ['error:0A00041B:SSL routines::tlsv1 alert decrypt error', false];
        yield 'alert 60' => ['error:0A000424:SSL routines::tlsv1 alert export restriction', false];
        yield 'alert 80' => ['error:0A000438:SSL routines::tlsv1 alert internal error', false];
        yield 'alert 90' => ['error:0A000442:SSL routines::tlsv1 alert user cancelled', false];
        yield 'alert 100' => ['error:0A00044C:SSL routines::tlsv1 alert no renegotiation', false];
        yield 'alert 111' => ['error:0A000457:SSL routines::tlsv1 certificate unobtainable', false];
        yield 'alert 113, which OpenSSL 3.6 also raises itself' => ['error:0A000459:SSL routines::tlsv1 bad certificate status response', false];
        yield 'alert 114' => ['error:0A00045A:SSL routines::tlsv1 bad certificate hash value', false];
        yield 'alert 115' => ['error:0A00045B:SSL routines::tlsv1 alert unknown psk identity', false];
        yield 'unassigned alert 119' => ['error:0A00045F:SSL routines::reason(1119)', false];
        yield 'unassigned alert 121' => ['error:0A000461:SSL routines::reason(1121)', false];
        yield 'unassigned alert 255' => ['error:0A0004E7:SSL routines::reason(1255)', false];

        // The handshake was cut, or the reason has more than one cause.
        yield 'unexpected eof' => ['error:0A000126:SSL routines::unexpected eof while reading', false];
        yield 'no ciphers available, which is also a failed HelloRetryRequest in LibreSSL' => ['error:0A0000B5:SSL routines::no ciphers available', false];
        yield 'no suitable groups, OpenSSL 3 and newer only' => ['error:0A000127:SSL routines::no suitable groups', false];
        yield 'flagged reason of every OpenSSL 3 library' => ['error:0A0C0102:SSL routines::passed a null parameter', false];

        // BoringSSL and AWS-LC: the layout and the reason names as their source
        // has them. Their reasons below 1000 have other meanings.
        yield 'alert 70, BoringSSL' => ['error:1000042e:SSL routines:OPENSSL_internal:TLSV1_ALERT_PROTOCOL_VERSION', true];
        yield 'reason 258 of BoringSSL' => ['error:10000102:SSL routines:OPENSSL_internal:MISSING_KEY_SHARE', false];

        // Another library.
        yield 'OpenSSL 1.1.1 code read by OpenSSL 3' => ['error:14094410:UI routines::reason(82960)', false];

        // Made up, to pin the pattern.
        yield 'reason beyond the last three digits' => ['error:0A001410:SSL routines::reason(5136)', false];
        yield 'nine digits' => ['error:00A000410:SSL routines::ssl/tls alert handshake failure', false];
        yield 'not at the start' => ['/tmp/error:0A000410:SSL routines::x', false];
    }
}
