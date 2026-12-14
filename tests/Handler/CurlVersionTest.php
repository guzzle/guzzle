<?php

declare(strict_types=1);

namespace GuzzleHttp\Tests\Handler;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlVersion;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;

/**
 * @covers \GuzzleHttp\Handler\CurlVersion
 */
class CurlVersionTest extends TestCase
{
    /**
     * @var array{version: string, features: int, ssl_version?: string}|false|null
     */
    private $versionInfo;

    protected function setUp(): void
    {
        $this->versionInfo = self::getVersionInfo();
    }

    protected function tearDown(): void
    {
        self::setVersionInfo($this->versionInfo);
    }

    public function testSupportsCurlHandlerRequiresTls12Contract(): void
    {
        self::requiresCurlSslConstants();
        self::requiresConnectionCapConstants();

        self::setVersionInfo([
            'version' => '7.33.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertFalse(CurlVersion::supportsCurlHandler());

        self::setVersionInfo([
            'version' => '7.34.0',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsCurlHandler());

        self::setVersionInfo([
            'version' => '7.34.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertTrue(CurlVersion::supportsCurlHandler());
    }

    public function testSupportsTls13UsesRuntimeVersion(): void
    {
        if (!\defined('CURL_SSLVERSION_TLSv1_3')) {
            self::markTestSkipped('CURL_SSLVERSION_TLSv1_3 is not available.');
        }

        self::setVersionInfo([
            'version' => '7.51.0',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsTls13());

        self::setVersionInfo([
            'version' => '7.52.0',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsTls13());
    }

    public function testSupportsTlsGroupsUsesRuntimeVersionAndTlsBackend(): void
    {
        if (!\defined('CURLOPT_SSL_EC_CURVES')) {
            self::markTestSkipped('CURLOPT_SSL_EC_CURVES is not available.');
        }

        self::setVersionInfo([
            'version' => '7.72.0',
            'features' => 0,
            'ssl_version' => 'OpenSSL/1.1.1g',
        ]);
        self::assertFalse(CurlVersion::supportsTlsGroups());

        self::setVersionInfo([
            'version' => '7.73.0',
            'features' => 0,
            'ssl_version' => 'OpenSSL/1.1.1g',
        ]);
        self::assertTrue(CurlVersion::supportsTlsGroups());

        self::setVersionInfo([
            'version' => '8.3.0',
            'features' => 0,
            'ssl_version' => 'OpenSSL/1.1.0l',
        ]);
        self::assertFalse(CurlVersion::supportsTlsGroups());

        self::setVersionInfo([
            'version' => '8.14.1',
            'features' => 0,
            'ssl_version' => 'LibreSSL/4.1.0',
        ]);
        self::assertFalse(CurlVersion::supportsTlsGroups());

        self::setVersionInfo([
            'version' => '8.14.1',
            'features' => 0,
            'ssl_version' => '(OpenSSL/3.5.0) Schannel',
        ]);
        self::assertFalse(CurlVersion::supportsTlsGroups());

        self::setVersionInfo([
            'version' => '8.14.1',
            'features' => 0,
            'ssl_version' => '(wolfSSL/5.8.0) (GnuTLS/3.8.9) OpenSSL/3.5.0 (Schannel)',
        ]);
        self::assertTrue(CurlVersion::supportsTlsGroups());

        self::setVersionInfo([
            'version' => '8.14.1',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsTlsGroups());
    }

    public function testSupportsHttp3TlsGroupsUsesRuntimeVersion(): void
    {
        if (!\defined('CURLOPT_SSL_EC_CURVES')) {
            self::markTestSkipped('CURLOPT_SSL_EC_CURVES is not available.');
        }

        self::setVersionInfo([
            'version' => '8.15.0',
            'features' => 0,
            'ssl_version' => 'OpenSSL/3.5.0',
        ]);
        self::assertFalse(CurlVersion::supportsHttp3TlsGroups());

        self::setVersionInfo([
            'version' => '8.16.0',
            'features' => 0,
            'ssl_version' => 'OpenSSL/3.5.0',
        ]);
        self::assertTrue(CurlVersion::supportsHttp3TlsGroups());
    }

    public function testSupportsMultiplexUsesRuntimeVersion(): void
    {
        if (!\defined('CURLOPT_PIPEWAIT')) {
            self::markTestSkipped('CURLOPT_PIPEWAIT is not available.');
        }

        self::setVersionInfo([
            'version' => '7.65.1',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsMultiplex());

        self::setVersionInfo([
            'version' => '7.65.2',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsMultiplex());
    }

    public function testSupportsHttpVersionReuseMatchingUsesRegressionWindow(): void
    {
        self::setVersionInfo([
            'version' => '7.76.0',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsHttpVersionReuseMatching());

        self::setVersionInfo([
            'version' => '7.77.0',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsHttpVersionReuseMatching());

        self::setVersionInfo([
            'version' => '8.10.1',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsHttpVersionReuseMatching());

        self::setVersionInfo([
            'version' => '8.11.0',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsHttpVersionReuseMatching());

        self::setVersionInfo([
            'version' => '8.12.1',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsHttpVersionReuseMatching());

        self::setVersionInfo([
            'version' => '8.13.0',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsHttpVersionReuseMatching());

        self::setVersionInfo(false);
        self::assertFalse(CurlVersion::supportsHttpVersionReuseMatching());
    }

    public function testSupportsHandleReuseAfterPendingRewindUsesRegressionWindow(): void
    {
        self::setVersionInfo([
            'version' => '8.13.0',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsHandleReuseAfterPendingRewind());

        self::setVersionInfo([
            'version' => '8.14.0',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsHandleReuseAfterPendingRewind());

        self::setVersionInfo([
            'version' => '8.15.0',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsHandleReuseAfterPendingRewind());

        self::setVersionInfo([
            'version' => '8.16.0',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsHandleReuseAfterPendingRewind());

        self::setVersionInfo(false);
        self::assertFalse(CurlVersion::supportsHandleReuseAfterPendingRewind());
    }

    public function testSupportsConnectionReuseAfterSuccessBeforeRequestBodyUsesSafeVersion(): void
    {
        self::setVersionInfo([
            'version' => '8.17.0',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsConnectionReuseAfterSuccessBeforeRequestBody());

        self::setVersionInfo([
            'version' => '8.18.0',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsConnectionReuseAfterSuccessBeforeRequestBody());

        self::setVersionInfo(false);
        self::assertFalse(CurlVersion::supportsConnectionReuseAfterSuccessBeforeRequestBody());
    }

    public function testSupportsRequiredHttp2MultiplexUsesRuntimeVersion(): void
    {
        if (!\defined('CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE') || !\defined('CURL_VERSION_HTTP2')) {
            self::markTestSkipped('Required HTTP/2 cURL constants are not available.');
        }

        self::setVersionInfo([
            'version' => '8.13.0',
            'features' => self::curlSslFeature() | \CURL_VERSION_HTTP2,
        ]);
        self::assertFalse(CurlVersion::supportsRequiredHttp2Multiplex());

        self::setVersionInfo([
            'version' => '8.14.0',
            'features' => self::curlSslFeature() | \CURL_VERSION_HTTP2,
        ]);
        self::assertTrue(CurlVersion::supportsRequiredHttp2Multiplex());
    }

    public function testSupportsHttp2UsesRuntimeVersionAndFeature(): void
    {
        if (!\defined('CURL_VERSION_HTTP2')) {
            self::markTestSkipped('CURL_VERSION_HTTP2 is not available.');
        }

        self::setVersionInfo([
            'version' => '7.65.1',
            'features' => \CURL_VERSION_HTTP2,
        ]);
        self::assertFalse(CurlVersion::supportsHttp2());

        self::setVersionInfo([
            'version' => '7.65.2',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsHttp2());

        self::setVersionInfo([
            'version' => '7.65.2',
            'features' => \CURL_VERSION_HTTP2,
        ]);
        self::assertTrue(CurlVersion::supportsHttp2());
    }

    public function testSupportsHttp3ReturnsFalseWhenVersionInfoIsUnavailable(): void
    {
        self::setVersionInfo(false);

        self::assertFalse(CurlVersion::supportsHttp3());
    }

    public function testSupportsHttp3RequiresHttp3Feature(): void
    {
        self::requiresHttp3Constants();

        self::setVersionInfo([
            'version' => '7.88.0',
            'features' => 0,
        ]);

        self::assertFalse(CurlVersion::supportsHttp3());
    }

    public function testSupportsHttp3RequiresHttp3RuntimeVersion(): void
    {
        self::requiresHttp3Constants();

        self::setVersionInfo([
            'version' => '7.87.0',
            'features' => self::http3Feature(),
        ]);

        self::assertFalse(CurlVersion::supportsHttp3());
    }

    public function testSupportsHttp3WhenVersionAndFeatureAreAvailable(): void
    {
        self::requiresHttp3Constants();

        self::setVersionInfo([
            'version' => '7.88.0',
            'features' => self::http3Feature(),
        ]);

        self::assertTrue(CurlVersion::supportsHttp3());
    }

    public function testSupportsRequiredHttp3MultiplexUsesRuntimeVersion(): void
    {
        self::requiresHttp3Constants();

        self::setVersionInfo([
            'version' => '8.12.0',
            'features' => self::http3Feature(),
        ]);
        self::assertFalse(CurlVersion::supportsRequiredHttp3Multiplex());

        self::setVersionInfo([
            'version' => '8.13.0',
            'features' => self::http3Feature(),
        ]);
        self::assertTrue(CurlVersion::supportsRequiredHttp3Multiplex());
    }

    public function testSupportsHttpsProxyUsesMinimumVersionAndFeature(): void
    {
        if (!\defined('CURL_VERSION_HTTPS_PROXY')) {
            self::markTestSkipped('CURL_VERSION_HTTPS_PROXY is not available.');
        }

        self::setVersionInfo([
            'version' => '7.53.1',
            'features' => \CURL_VERSION_HTTPS_PROXY,
        ]);
        self::assertFalse(CurlVersion::supportsHttpsProxy());

        self::setVersionInfo([
            'version' => '7.54.0',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsHttpsProxy());

        self::setVersionInfo([
            'version' => '7.54.0',
            'features' => \CURL_VERSION_HTTPS_PROXY,
        ]);
        self::assertTrue(CurlVersion::supportsHttpsProxy());

        self::setVersionInfo(false);
        self::assertFalse(CurlVersion::supportsHttpsProxy());
    }

    public function testSupportsShareConnectionCachesUsesMinimumVersion(): void
    {
        self::setVersionInfo([
            'version' => '7.56.1',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsShareConnectionCaches());

        self::setVersionInfo([
            'version' => '7.57.0',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsShareConnectionCaches());

        self::setVersionInfo(false);
        self::assertTrue(CurlVersion::supportsShareConnectionCaches());
    }

    public function testSupportsTransportSharingUsesSharingFloors(): void
    {
        self::requiresCurlSslFeature();

        self::setVersionInfo([
            'version' => '7.34.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertFalse(CurlVersion::supportsHandlerSharing());
        self::assertFalse(CurlVersion::supportsSslSessionSharing());
        self::assertFalse(CurlVersion::supportsConnectionSharing());

        self::setVersionInfo([
            'version' => '7.35.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertTrue(CurlVersion::supportsHandlerSharing());
        self::assertFalse(CurlVersion::supportsSslSessionSharing());
        self::assertFalse(CurlVersion::supportsConnectionSharing());

        self::setVersionInfo([
            'version' => '8.6.0',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsHandlerSharing());
        self::assertFalse(CurlVersion::supportsSslSessionSharing());
        self::assertFalse(CurlVersion::supportsConnectionSharing());

        self::setVersionInfo([
            'version' => '8.6.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertTrue(CurlVersion::supportsHandlerSharing());
        self::assertTrue(CurlVersion::supportsSslSessionSharing());
        self::assertFalse(CurlVersion::supportsConnectionSharing());

        self::setVersionInfo([
            'version' => '8.11.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertTrue(CurlVersion::supportsHandlerSharing());
        self::assertTrue(CurlVersion::supportsSslSessionSharing());
        self::assertFalse(CurlVersion::supportsConnectionSharing());

        self::setVersionInfo([
            'version' => '8.12.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertTrue(CurlVersion::supportsHandlerSharing());
        self::assertTrue(CurlVersion::supportsSslSessionSharing());
        self::assertTrue(CurlVersion::supportsConnectionSharing());

        self::setVersionInfo([
            'version' => '8.20.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertTrue(CurlVersion::supportsHandlerSharing());
        self::assertTrue(CurlVersion::supportsSslSessionSharing());
        self::assertTrue(CurlVersion::supportsConnectionSharing());
    }

    public function testSupportsPathAsIsReplayUsesMinimumVersion(): void
    {
        self::setVersionInfo([
            'version' => '7.83.1',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsPathAsIsReplay());

        self::setVersionInfo([
            'version' => '7.84.0',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsPathAsIsReplay());

        self::setVersionInfo(false);
        self::assertFalse(CurlVersion::supportsPathAsIsReplay());
    }

    public function testSupportsSslOptionsReuseMatchingUsesMinimumVersion(): void
    {
        self::setVersionInfo([
            'version' => '7.83.0',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsSslOptionsReuseMatching());

        self::setVersionInfo([
            'version' => '7.83.1',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsSslOptionsReuseMatching());

        self::setVersionInfo(false);
        self::assertFalse(CurlVersion::supportsSslOptionsReuseMatching());
    }

    public function testSupportsProxyTlsReuseMatchingUsesMinimumVersion(): void
    {
        self::setVersionInfo([
            'version' => '8.4.0',
            'features' => 0,
        ]);
        self::assertFalse(CurlVersion::supportsProxyTlsReuseMatching());

        self::setVersionInfo([
            'version' => '8.5.0',
            'features' => 0,
        ]);
        self::assertTrue(CurlVersion::supportsProxyTlsReuseMatching());

        self::setVersionInfo(false);
        self::assertFalse(CurlVersion::supportsProxyTlsReuseMatching());
    }

    public function testSupportsProxyCredentialAwareConnectionReuseUsesSafeVersion(): void
    {
        self::requiresCurlSslFeature();

        self::setVersionInfo([
            'version' => '8.19.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertFalse(CurlVersion::supportsProxyCredentialAwareConnectionReuse());

        self::setVersionInfo([
            'version' => '8.20.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertTrue(CurlVersion::supportsProxyCredentialAwareConnectionReuse());
    }

    public function testSupportsSharedPoolConnectionCapsUsesFixedVersion(): void
    {
        self::requiresCurlSslFeature();

        self::setVersionInfo([
            'version' => '8.21.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertFalse(CurlVersion::supportsSharedPoolConnectionCaps());

        self::setVersionInfo([
            'version' => '8.21.1',
            'features' => self::curlSslFeature(),
        ]);
        self::assertFalse(CurlVersion::supportsSharedPoolConnectionCaps());

        self::setVersionInfo([
            'version' => '8.22.0',
            'features' => self::curlSslFeature(),
        ]);
        self::assertTrue(CurlVersion::supportsSharedPoolConnectionCaps());

        self::setVersionInfo(false);
        self::assertFalse(CurlVersion::supportsSharedPoolConnectionCaps());
    }

    public function testSupportsProxyHeaderSeparationIsFalseBelowMinimumVersion(): void
    {
        self::setVersionInfo([
            'version' => '7.36.0',
            'features' => 0,
        ]);

        self::assertFalse(CurlVersion::supportsProxyHeaderSeparation());
    }

    public function testSupportsProxyHeaderSeparationIsTrueAtMinimumVersion(): void
    {
        self::requiresProxyHeaderSeparationConstants();

        self::setVersionInfo([
            'version' => '7.37.0',
            'features' => 0,
        ]);

        self::assertTrue(CurlVersion::supportsProxyHeaderSeparation());
    }

    public function testSupportsProxyHeaderSeparationIsTrueAboveMinimumVersion(): void
    {
        self::requiresProxyHeaderSeparationConstants();

        self::setVersionInfo([
            'version' => '7.42.0',
            'features' => 0,
        ]);

        self::assertTrue(CurlVersion::supportsProxyHeaderSeparation());
    }

    public function testSupportsProxyHeaderSeparationIsTrueAtPatchVersion(): void
    {
        self::requiresProxyHeaderSeparationConstants();

        self::setVersionInfo([
            'version' => '7.42.1',
            'features' => 0,
        ]);

        self::assertTrue(CurlVersion::supportsProxyHeaderSeparation());
    }

    public function testSupportsProxyHeaderSeparationIsFalseWhenVersionInfoIsUnavailable(): void
    {
        self::setVersionInfo(false);

        self::assertFalse(CurlVersion::supportsProxyHeaderSeparation());
    }

    public function testEnsureSupportedRejectsCurlWithoutSslSupport(): void
    {
        if (!\defined('CURL_SSLVERSION_TLSv1_2')) {
            self::markTestSkipped('CURL_SSLVERSION_TLSv1_2 is not available.');
        }

        self::setVersionInfo([
            'version' => '7.34.0',
            'features' => 0,
        ]);

        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('SSL support');

        CurlVersion::ensureSupported(new Request('GET', 'http://example.com'));
    }

    public function testSupportsProtocolsStrReturnsFalseWhenVersionInfoIsUnavailable(): void
    {
        self::setVersionInfo(false);

        self::assertFalse(CurlVersion::supportsProtocolsStr());
    }

    public function testSupportsProtocolsStrRequiresRuntimeVersion(): void
    {
        self::requiresProtocolsStrConstant();

        self::setVersionInfo([
            'version' => '7.84.0',
            'features' => 0,
        ]);

        self::assertFalse(CurlVersion::supportsProtocolsStr());
    }

    public function testSupportsProtocolsStrWhenRuntimeAndConstantAreAvailable(): void
    {
        self::requiresProtocolsStrConstant();

        self::setVersionInfo([
            'version' => '7.85.0',
            'features' => 0,
        ]);

        self::assertTrue(CurlVersion::supportsProtocolsStr());
    }

    private static function requiresHttp3Constants(): void
    {
        if (!\defined('CURL_VERSION_HTTP3') || !\defined('CURL_HTTP_VERSION_3') || !\defined('CURL_HTTP_VERSION_3ONLY')) {
            self::markTestSkipped('HTTP/3 cURL constants are not available.');
        }
    }

    private static function requiresCurlSslConstants(): void
    {
        if (!\defined('CURL_SSLVERSION_TLSv1_2')) {
            self::markTestSkipped('CURL_SSLVERSION_TLSv1_2 is not available.');
        }

        self::requiresCurlSslFeature();
    }

    private static function requiresConnectionCapConstants(): void
    {
        foreach (['CURLMOPT_MAX_HOST_CONNECTIONS', 'CURLMOPT_MAX_TOTAL_CONNECTIONS'] as $constant) {
            if (!\defined($constant)) {
                self::markTestSkipped($constant.' is not available.');
            }
        }
    }

    private static function requiresCurlSslFeature(): void
    {
        if (!\defined('CURL_VERSION_SSL')) {
            self::markTestSkipped('CURL_VERSION_SSL is not available.');
        }
    }

    private static function requiresProtocolsStrConstant(): void
    {
        if (!\defined('CURLOPT_PROTOCOLS_STR')) {
            self::markTestSkipped('CURLOPT_PROTOCOLS_STR is not available.');
        }
    }

    private static function requiresProxyHeaderSeparationConstants(): void
    {
        foreach (['CURLOPT_PROXYHEADER', 'CURLOPT_HEADEROPT', 'CURLHEADER_SEPARATE'] as $constant) {
            if (!\defined($constant)) {
                self::markTestSkipped($constant.' is not available.');
            }
        }
    }

    private static function http3Feature(): int
    {
        return (int) \constant('CURL_VERSION_HTTP3');
    }

    private static function curlSslFeature(): int
    {
        self::requiresCurlSslFeature();

        return \CURL_VERSION_SSL;
    }

    /**
     * @return array{version: string, features: int, ssl_version?: string}|false|null
     */
    private static function getVersionInfo()
    {
        $property = new \ReflectionProperty(CurlVersion::class, 'versionInfo');
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        return $property->getValue();
    }

    /**
     * @param array{version: string, features: int, ssl_version?: string}|false|null $versionInfo
     */
    private static function setVersionInfo($versionInfo): void
    {
        $property = new \ReflectionProperty(CurlVersion::class, 'versionInfo');
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        $property->setValue(null, $versionInfo);
    }
}
