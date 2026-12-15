<?php

declare(strict_types=1);

namespace GuzzleHttp\Handler;

/**
 * Reads the error line that OpenSSL, LibreSSL, BoringSSL and AWS-LC write for a
 * failed TLS handshake, as libcurl and PHP quote it.
 *
 * @internal
 */
final class OpenSslError
{
    /**
     * Fatal alerts with which a peer refuses the handshake it was offered: no
     * common version, cipher, group or application protocol, a client
     * certificate it demands or rejects, a name it does not serve.
     */
    private const REFUSAL_ALERTS = [
        40 => true,  // handshake_failure
        42 => true,  // bad_certificate
        43 => true,  // unsupported_certificate
        44 => true,  // certificate_revoked
        45 => true,  // certificate_expired
        46 => true,  // certificate_unknown
        47 => true,  // illegal_parameter
        48 => true,  // unknown_ca
        49 => true,  // access_denied
        70 => true,  // protocol_version
        71 => true,  // insufficient_security
        86 => true,  // inappropriate_fallback
        109 => true, // missing_extension
        110 => true, // unsupported_extension
        112 => true, // unrecognized_name
        116 => true, // certificate_required
        120 => true, // no_application_protocol
    ];

    /**
     * Reasons for which OpenSSL and LibreSSL end a handshake themselves.
     */
    private const LOCAL_REASONS = [
        134 => true, // certificate verify failed
        191 => true, // no protocols available
        258 => true, // unsupported protocol
        267 => true, // wrong version number
        338 => true, // unsafe legacy renegotiation disabled
    ];

    private function __construct()
    {
    }

    /**
     * Whether the line reports a handshake that fails again until the TLS
     * configuration of the client or the server changes.
     */
    public static function isRepeating(string $line): bool
    {
        if (\preg_match('/^error:([0-9A-Fa-f]{8}):SSL routines:/', $line, $matches) !== 1) {
            return false;
        }

        // The last three digits are the reason in every library. The first two
        // tell OpenSSL 3 and newer (0A), OpenSSL 1.1.1 and LibreSSL (14) and
        // BoringSSL and AWS-LC (10) apart.
        $library = \substr($matches[1], 0, 2);
        $reason = (int) \hexdec(\substr($matches[1], 5));

        // OpenSSL 3 and newer flag the reasons that all its libraries share,
        // such as "internal error", in the digits between.
        if ($library === '0A' && \substr($matches[1], 2, 3) !== '000') {
            return false;
        }

        // From 1000 on, the reason is the fatal alert the peer sent.
        if (isset(self::REFUSAL_ALERTS[$reason - 1000])) {
            return true;
        }

        // BoringSSL and AWS-LC number their own reasons differently.
        return ($library === '0A' || $library === '14') && isset(self::LOCAL_REASONS[$reason]);
    }
}
