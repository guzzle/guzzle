<?php

namespace GuzzleHttp\Tests\Handler;

use GuzzleHttp\Handler\CurlVersion;
use PHPUnit\Framework\TestCase;

/**
 * @covers \GuzzleHttp\Handler\CurlVersion
 */
class CurlVersionTest extends TestCase
{
    public function testSupportsCurlHandlerUsesMinimumVersion(): void
    {
        $previous = self::setCurlVersionInfo(['version' => '7.21.1', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsCurlHandler());

            self::setCurlVersionInfo(['version' => '7.21.2', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsCurlHandler());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsTls12UsesMinimumVersion(): void
    {
        if (!\defined('CURL_SSLVERSION_TLSv1_2') || !\defined('CURL_VERSION_SSL')) {
            self::markTestSkipped('TLS 1.2 cURL constants are unavailable.');
        }

        $previous = self::setCurlVersionInfo(['version' => '7.33.0', 'features' => \CURL_VERSION_SSL]);

        try {
            self::assertFalse(CurlVersion::supportsTls12());

            self::setCurlVersionInfo(['version' => '7.34.0', 'features' => 0]);
            self::assertFalse(CurlVersion::supportsTls12());

            self::setCurlVersionInfo(['version' => '7.34.0', 'features' => \CURL_VERSION_SSL]);
            self::assertTrue(CurlVersion::supportsTls12());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsTls13UsesMinimumVersion(): void
    {
        if (!\defined('CURL_SSLVERSION_TLSv1_3') || !\defined('CURL_VERSION_SSL')) {
            self::markTestSkipped('TLS 1.3 cURL constants are unavailable.');
        }

        $previous = self::setCurlVersionInfo(['version' => '7.51.0', 'features' => \CURL_VERSION_SSL]);

        try {
            self::assertFalse(CurlVersion::supportsTls13());

            self::setCurlVersionInfo(['version' => '7.52.0', 'features' => 0]);
            self::assertFalse(CurlVersion::supportsTls13());

            self::setCurlVersionInfo(['version' => '7.52.0', 'features' => \CURL_VERSION_SSL]);
            self::assertTrue(CurlVersion::supportsTls13());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsHttp2RequiresTls12AndHttp2Feature(): void
    {
        if (!\defined('CURL_SSLVERSION_TLSv1_2') || !\defined('CURL_VERSION_HTTP2') || !\defined('CURL_VERSION_SSL')) {
            self::markTestSkipped('HTTP/2 cURL constants are unavailable.');
        }

        $previous = self::setCurlVersionInfo([
            'version' => '7.33.0',
            'features' => \CURL_VERSION_HTTP2,
        ]);

        try {
            self::assertFalse(CurlVersion::supportsHttp2());

            self::setCurlVersionInfo(['version' => '7.34.0', 'features' => 0]);
            self::assertFalse(CurlVersion::supportsHttp2());

            self::setCurlVersionInfo([
                'version' => '7.34.0',
                'features' => \CURL_VERSION_HTTP2,
            ]);
            self::assertFalse(CurlVersion::supportsHttp2());

            self::setCurlVersionInfo([
                'version' => '7.34.0',
                'features' => \CURL_VERSION_HTTP2 | \CURL_VERSION_SSL,
            ]);
            self::assertTrue(CurlVersion::supportsHttp2());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsMultiplexUsesMinimumVersion(): void
    {
        if (!\defined('CURLOPT_PIPEWAIT')) {
            self::markTestSkipped('CURLOPT_PIPEWAIT is unavailable.');
        }

        $previous = self::setCurlVersionInfo(['version' => '7.65.1', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsMultiplex());

            self::setCurlVersionInfo(['version' => '7.65.2', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsMultiplex());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsHttpVersionReuseMatchingUsesRegressionWindow(): void
    {
        $previous = self::setCurlVersionInfo(['version' => '7.76.0', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsHttpVersionReuseMatching());

            self::setCurlVersionInfo(['version' => '7.77.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsHttpVersionReuseMatching());

            self::setCurlVersionInfo(['version' => '8.10.1', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsHttpVersionReuseMatching());

            self::setCurlVersionInfo(['version' => '8.11.0', 'features' => 0]);
            self::assertFalse(CurlVersion::supportsHttpVersionReuseMatching());

            self::setCurlVersionInfo(['version' => '8.12.1', 'features' => 0]);
            self::assertFalse(CurlVersion::supportsHttpVersionReuseMatching());

            self::setCurlVersionInfo(['version' => '8.13.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsHttpVersionReuseMatching());

            self::setCurlVersionInfo(false);
            self::assertFalse(CurlVersion::supportsHttpVersionReuseMatching());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsHandleReuseAfterPendingRewindUsesRegressionWindow(): void
    {
        $previous = self::setCurlVersionInfo(['version' => '8.13.0', 'features' => 0]);

        try {
            self::assertTrue(CurlVersion::supportsHandleReuseAfterPendingRewind());

            self::setCurlVersionInfo(['version' => '8.14.0', 'features' => 0]);
            self::assertFalse(CurlVersion::supportsHandleReuseAfterPendingRewind());

            self::setCurlVersionInfo(['version' => '8.15.0', 'features' => 0]);
            self::assertFalse(CurlVersion::supportsHandleReuseAfterPendingRewind());

            self::setCurlVersionInfo(['version' => '8.16.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsHandleReuseAfterPendingRewind());

            self::setCurlVersionInfo(false);
            self::assertFalse(CurlVersion::supportsHandleReuseAfterPendingRewind());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsConnectionReuseAfterSuccessBeforeRequestBodyUsesSafeVersion(): void
    {
        $previous = self::setCurlVersionInfo(['version' => '8.17.0', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsConnectionReuseAfterSuccessBeforeRequestBody());

            self::setCurlVersionInfo(['version' => '8.18.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsConnectionReuseAfterSuccessBeforeRequestBody());

            self::setCurlVersionInfo(false);
            self::assertFalse(CurlVersion::supportsConnectionReuseAfterSuccessBeforeRequestBody());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsConnectionCapsUsesMinimumVersion(): void
    {
        if (!\defined('CURLMOPT_MAX_HOST_CONNECTIONS') || !\defined('CURLMOPT_MAX_TOTAL_CONNECTIONS')) {
            self::markTestSkipped('cURL multi connection cap options are unavailable.');
        }

        $previous = self::setCurlVersionInfo(['version' => '7.29.0', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsConnectionCaps());

            self::setCurlVersionInfo(['version' => '7.30.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsConnectionCaps());

            self::setCurlVersionInfo(false);
            self::assertFalse(CurlVersion::supportsConnectionCaps());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsRequiredMultiplexUsesMinimumVersionAndHttp2Feature(): void
    {
        if (!\defined('CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE') || !\defined('CURL_SSLVERSION_TLSv1_2') || !\defined('CURL_VERSION_HTTP2') || !\defined('CURL_VERSION_SSL')) {
            self::markTestSkipped('Required multiplexing cURL constants are unavailable.');
        }

        $previous = self::setCurlVersionInfo([
            'version' => '8.13.0',
            'features' => \CURL_VERSION_HTTP2 | \CURL_VERSION_SSL,
        ]);

        try {
            self::assertFalse(CurlVersion::supportsRequiredMultiplex());

            self::setCurlVersionInfo(['version' => '8.14.0', 'features' => 0]);
            self::assertFalse(CurlVersion::supportsRequiredMultiplex());

            self::setCurlVersionInfo([
                'version' => '8.14.0',
                'features' => \CURL_VERSION_HTTP2 | \CURL_VERSION_SSL,
            ]);
            self::assertTrue(CurlVersion::supportsRequiredMultiplex());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsHttpsProxyUsesMinimumVersionAndFeature(): void
    {
        $httpsProxyFeature = \defined('CURL_VERSION_HTTPS_PROXY') ? \CURL_VERSION_HTTPS_PROXY : (1 << 21);

        $previous = self::setCurlVersionInfo(['version' => '7.51.0', 'features' => $httpsProxyFeature]);

        try {
            self::assertFalse(CurlVersion::supportsHttpsProxy());

            self::setCurlVersionInfo(['version' => '7.52.0', 'features' => 0]);
            self::assertFalse(CurlVersion::supportsHttpsProxy());

            self::setCurlVersionInfo(['version' => '7.52.0', 'features' => $httpsProxyFeature]);
            self::assertTrue(CurlVersion::supportsHttpsProxy());

            self::setCurlVersionInfo(false);
            self::assertFalse(CurlVersion::supportsHttpsProxy());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsProxyEmptyUsernameUsesMinimumVersion(): void
    {
        $previous = self::setCurlVersionInfo(['version' => '7.30.0', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsProxyEmptyUsername());

            self::setCurlVersionInfo(['version' => '7.31.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsProxyEmptyUsername());

            self::setCurlVersionInfo(false);
            self::assertFalse(CurlVersion::supportsProxyEmptyUsername());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsTransportSharingUsesSharingFloors(): void
    {
        if (!\defined('CURL_VERSION_SSL')) {
            self::markTestSkipped('CURL_VERSION_SSL is unavailable.');
        }

        $previous = self::setCurlVersionInfo(['version' => '7.34.0', 'features' => \CURL_VERSION_SSL]);

        try {
            self::assertFalse(CurlVersion::supportsHandlerSharing());

            self::setCurlVersionInfo(['version' => '7.35.0', 'features' => \CURL_VERSION_SSL]);
            self::assertTrue(CurlVersion::supportsHandlerSharing());
            self::assertFalse(CurlVersion::supportsSslSessionSharing());

            self::setCurlVersionInfo(['version' => '8.6.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsHandlerSharing());
            self::assertFalse(CurlVersion::supportsSslSessionSharing());

            self::setCurlVersionInfo(['version' => '8.6.0', 'features' => \CURL_VERSION_SSL]);
            self::assertTrue(CurlVersion::supportsHandlerSharing());
            self::assertTrue(CurlVersion::supportsSslSessionSharing());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsShareConnectionCachesUsesMinimumVersion(): void
    {
        $previous = self::setCurlVersionInfo(['version' => '7.56.1', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsShareConnectionCaches());

            self::setCurlVersionInfo(['version' => '7.57.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsShareConnectionCaches());

            self::setCurlVersionInfo(false);
            self::assertTrue(CurlVersion::supportsShareConnectionCaches());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsPathAsIsReplayUsesMinimumVersion(): void
    {
        $previous = self::setCurlVersionInfo(['version' => '7.83.1', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsPathAsIsReplay());

            self::setCurlVersionInfo(['version' => '7.84.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsPathAsIsReplay());

            self::setCurlVersionInfo(false);
            self::assertFalse(CurlVersion::supportsPathAsIsReplay());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsSslOptionsReuseMatchingUsesMinimumVersion(): void
    {
        $previous = self::setCurlVersionInfo(['version' => '7.83.0', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsSslOptionsReuseMatching());

            self::setCurlVersionInfo(['version' => '7.83.1', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsSslOptionsReuseMatching());

            self::setCurlVersionInfo(false);
            self::assertFalse(CurlVersion::supportsSslOptionsReuseMatching());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsProxyCredentialAwareConnectionReuseUsesSafeVersion(): void
    {
        $previous = self::setCurlVersionInfo(['version' => '8.19.0', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsProxyCredentialAwareConnectionReuse());

            self::setCurlVersionInfo(['version' => '8.20.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsProxyCredentialAwareConnectionReuse());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testSupportsProxyHeaderSeparationUsesMinimumVersion(): void
    {
        if (!\defined('CURLOPT_PROXYHEADER') || !\defined('CURLOPT_HEADEROPT') || !\defined('CURLHEADER_SEPARATE')) {
            self::markTestSkipped('Proxy header separation cURL constants are unavailable.');
        }

        $previous = self::setCurlVersionInfo(['version' => '7.36.0', 'features' => 0]);

        try {
            self::assertFalse(CurlVersion::supportsProxyHeaderSeparation());

            self::setCurlVersionInfo(['version' => '7.37.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsProxyHeaderSeparation());

            self::setCurlVersionInfo(['version' => '7.42.0', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsProxyHeaderSeparation());

            self::setCurlVersionInfo(['version' => '7.42.1', 'features' => 0]);
            self::assertTrue(CurlVersion::supportsProxyHeaderSeparation());

            self::setCurlVersionInfo(false);
            self::assertFalse(CurlVersion::supportsProxyHeaderSeparation());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    public function testGetVersionReturnsNullWhenVersionIsUnavailable(): void
    {
        $previous = self::setCurlVersionInfo(false);

        try {
            self::assertNull(CurlVersion::getVersion());
        } finally {
            self::setCurlVersionInfo($previous);
        }
    }

    /**
     * @param array{version: string, features: int}|false|null $versionInfo
     *
     * @return array{version: string, features: int}|false|null
     */
    private static function setCurlVersionInfo($versionInfo)
    {
        $property = new \ReflectionProperty(CurlVersion::class, 'versionInfo');
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        $previousVersionInfo = $property->getValue();
        $property->setValue(null, $versionInfo);

        return $previousVersionInfo;
    }
}
