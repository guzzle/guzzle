<?php

namespace GuzzleHttp\Tests\Cookie;

use DateInterval;
use DateTime;
use DateTimeImmutable;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * @covers \GuzzleHttp\Cookie\CookieJar
 */
class CookieJarTest extends TestCase
{
    /**
     * @var CookieJar
     */
    private $jar;

    public function setUp(): void
    {
        $this->jar = new CookieJar();
    }

    protected function getTestCookies()
    {
        return [
            new SetCookie(['Name' => 'foo',  'Value' => 'bar', 'Domain' => 'foo.com', 'Path' => '/',    'Discard' => true]),
            new SetCookie(['Name' => 'test', 'Value' => '123', 'Domain' => 'baz.com', 'Path' => '/foo', 'Expires' => 2139722880]),
            new SetCookie(['Name' => 'you',  'Value' => '123', 'Domain' => 'bar.com', 'Path' => '/boo', 'Expires' => \time() + 1000]),
        ];
    }

    public function testCreatesFromArray()
    {
        $jar = CookieJar::fromArray([
            'foo' => 'bar',
            'baz' => 'bam',
        ], 'example.com');
        self::assertCount(2, $jar);
    }

    public function testEmptyJarIsCountable()
    {
        self::assertCount(0, new CookieJar());
    }

    public function testGetsCookiesByName()
    {
        $cookies = $this->getTestCookies();
        foreach ($this->getTestCookies() as $cookie) {
            $this->jar->setCookie($cookie);
        }

        $testCookie = $cookies[0];
        self::assertEquals($testCookie, $this->jar->getCookieByName($testCookie->getName()));
        self::assertNull($this->jar->getCookieByName('doesnotexist'));
        self::assertNull($this->jar->getCookieByName(''));
    }

    public function testGetCookieByNameMatchesCaseInsensitively(): void
    {
        $this->jar->setCookie(new SetCookie([
            'Name' => 'SID',
            'Value' => 'upper',
            'Domain' => 'example.com',
        ]));
        $this->jar->setCookie(new SetCookie([
            'Name' => 'sid',
            'Value' => 'lower',
            'Domain' => 'example.com',
        ]));

        $cookie = $this->jar->getCookieByName('sId');

        self::assertInstanceOf(SetCookie::class, $cookie);
        self::assertSame('upper', $cookie->getValue());
    }

    /**
     * Provides test data for cookie cookieJar retrieval
     */
    public static function getCookiesDataProvider()
    {
        return [
            [['foo', 'baz', 'test', 'muppet', 'googoo'], '', '', '', false],
            [['foo', 'baz', 'muppet', 'googoo'], '', '', '', true],
            [['googoo'], 'www.example.com', '', '', false],
            [['muppet', 'googoo'], 'test.y.example.com', '', '', false],
            [['foo', 'baz'], 'example.com', '', '', false],
            [['muppet'], 'x.y.example.com', '/acme/', '', false],
            [['muppet'], 'x.y.example.com', '/acme/test/', '', false],
            [['googoo'], 'x.y.example.com', '/test/acme/test/', '', false],
            [['foo', 'baz'], 'example.com', '', '', false],
            [['baz'], 'example.com', '', 'baz', false],
        ];
    }

    public function testStoresAndRetrievesCookies()
    {
        $cookies = $this->getTestCookies();
        foreach ($cookies as $cookie) {
            self::assertTrue($this->jar->setCookie($cookie));
        }

        self::assertCount(3, $this->jar);
        self::assertCount(3, $this->jar->getIterator());
        self::assertEquals($cookies, $this->jar->getIterator()->getArrayCopy());
    }

    public function testRemovesTemporaryCookies()
    {
        $cookies = $this->getTestCookies();
        foreach ($this->getTestCookies() as $cookie) {
            $this->jar->setCookie($cookie);
        }
        $this->jar->clearSessionCookies();
        self::assertEquals(
            [$cookies[1], $cookies[2]],
            $this->jar->getIterator()->getArrayCopy()
        );
    }

    public function testRemovesSelectively()
    {
        foreach ($this->getTestCookies() as $cookie) {
            $this->jar->setCookie($cookie);
        }

        // Remove foo.com cookies
        $this->jar->clear('foo.com');
        self::assertCount(2, $this->jar);
        // Try again, removing no further cookies
        $this->jar->clear('foo.com');
        self::assertCount(2, $this->jar);

        // Remove bar.com cookies with path of /boo
        $this->jar->clear('bar.com', '/boo');
        self::assertCount(1, $this->jar);

        // Remove cookie by name
        $this->jar->clear(null, null, 'test');
        self::assertCount(0, $this->jar);
    }

    public function testClearsCookieNamedZero()
    {
        $jar = new CookieJar();
        $jar->setCookie(new SetCookie([
            'Name' => '0',
            'Value' => 'zero',
            'Domain' => 'bar.com',
            'Path' => '/boo',
            'Expires' => \time() + 1000,
        ]));
        $jar->setCookie(new SetCookie([
            'Name' => 'other',
            'Value' => 'other',
            'Domain' => 'bar.com',
            'Path' => '/boo',
            'Expires' => \time() + 1000,
        ]));

        $jar->clear('bar.com', '/boo', '0');

        self::assertCount(1, $jar);
        self::assertNull($jar->getCookieByName('0'));
        self::assertInstanceOf(SetCookie::class, $jar->getCookieByName('other'));
    }

    public function testClearsPathNamedZeroAsProvided()
    {
        $jar = new CookieJar();
        $jar->setCookie(new SetCookie([
            'Name' => 'zero-path',
            'Value' => 'zero',
            'Domain' => 'bar.com',
            'Path' => '0',
            'Expires' => \time() + 1000,
        ]));
        $jar->setCookie(new SetCookie([
            'Name' => 'other-path',
            'Value' => 'other',
            'Domain' => 'bar.com',
            'Path' => '/other',
            'Expires' => \time() + 1000,
        ]));

        $jar->clear('bar.com', '0');

        self::assertCount(1, $jar);
        self::assertNull($jar->getCookieByName('zero-path'));
        self::assertInstanceOf(SetCookie::class, $jar->getCookieByName('other-path'));
    }

    public function testClearWithNumericStringPathKeepsDistinctPathCookie(): void
    {
        $jar = new CookieJar();
        $jar->setCookie(new SetCookie([
            'Name' => 'zero-path',
            'Value' => 'zero',
            'Domain' => 'bar.com',
            'Path' => '0',
            'Expires' => \time() + 1000,
        ]));

        $jar->clear('bar.com', '00');

        self::assertCount(1, $jar);
        self::assertInstanceOf(SetCookie::class, $jar->getCookieByName('zero-path'));

        $jar->clear('bar.com', '0');

        self::assertCount(0, $jar);
    }

    public static function domainClearProvider(): array
    {
        return [
            ['example.com', null, null],
            ['example.com', '/', null],
            ['example.com', '/', 'domain-cookie'],
        ];
    }

    /**
     * @dataProvider domainClearProvider
     */
    public function testClearingDomainDoesNotRemoveCookieWithoutDomain(string $domain, ?string $path, ?string $name): void
    {
        $this->jar->setCookie(new SetCookie([
            'Name' => 'domainless-cookie',
            'Value' => 'value',
        ]));
        $this->jar->setCookie(new SetCookie([
            'Name' => 'domain-cookie',
            'Value' => 'value',
            'Domain' => 'example.com',
            'Path' => '/',
        ]));

        $this->jar->clear($domain, $path, $name);

        self::assertCount(1, $this->jar);
        $cookie = $this->jar->getCookieByName('domainless-cookie');
        self::assertInstanceOf(SetCookie::class, $cookie);
        self::assertNull($cookie->getDomain());
    }

    public function testInvalidCookieWithoutDomainDoesNotClearJar(): void
    {
        $this->jar->setCookie(new SetCookie([
            'Name' => 'session',
            'Value' => 'value',
            'Domain' => 'example.com',
        ]));

        self::assertFalse($this->jar->setCookie(new SetCookie(['Name' => 'session'])));
        self::assertCount(1, $this->jar);
    }

    public function testInvalidCookieWithEmptyDomainDoesNotClearJar(): void
    {
        $this->jar->setCookie(new SetCookie([
            'Name' => 'session',
            'Value' => 'value',
            'Domain' => 'example.com',
        ]));

        self::assertFalse($this->jar->setCookie(new SetCookie([
            'Name' => 'session',
            'Domain' => '',
        ])));
        self::assertCount(1, $this->jar);
    }

    public static function providesIncompleteCookies(): array
    {
        return [
            [
                [],
            ],
            [
                [
                    'Name' => 'foo',
                ],
            ],
            [
                [
                    'Name' => false,
                ],
            ],
            [
                [
                    'Name' => true,
                ],
            ],
            [
                [
                    'Name' => 'foo',
                    'Domain' => 'foo.com',
                ],
            ],
        ];
    }

    /**
     * @dataProvider providesIncompleteCookies
     */
    public function testDoesNotAddIncompleteCookies(array $cookie)
    {
        self::assertFalse($this->jar->setCookie(new SetCookie($cookie)));
    }

    public static function providesEmptyCookies(): array
    {
        return [
            [
                [
                    'Name' => '',
                    'Domain' => 'foo.com',
                    'Value' => 0,
                ],
            ],
            [
                [
                    'Name' => null,
                    'Domain' => 'foo.com',
                    'Value' => 0,
                ],
            ],
        ];
    }

    /**
     * @dataProvider providesEmptyCookies
     */
    public function testDoesNotAddEmptyCookies(array $cookie)
    {
        self::assertFalse($this->jar->setCookie(new SetCookie($cookie)));
    }

    public static function providesValidCookies(): array
    {
        return [
            [
                [
                    'Name' => '0',
                    'Domain' => 'foo.com',
                    'Value' => 0,
                ],
            ],
            [
                [
                    'Name' => 'foo',
                    'Domain' => 'foo.com',
                    'Value' => 0,
                ],
            ],
            [
                [
                    'Name' => 'foo',
                    'Domain' => 'foo.com',
                    'Value' => 0.0,
                ],
            ],
            [
                [
                    'Name' => 'foo',
                    'Domain' => 'foo.com',
                    'Value' => '0',
                ],
            ],
        ];
    }

    /**
     * @dataProvider providesValidCookies
     */
    public function testDoesAddValidCookies(array $cookie)
    {
        self::assertTrue($this->jar->setCookie(new SetCookie($cookie)));
    }

    public function testAcceptsCookieWithoutDomain(): void
    {
        $jar = new CookieJar(true);
        $cookie = new SetCookie([
            'Name' => 'test',
            'Value' => 'value',
        ]);

        self::assertTrue($jar->setCookie($cookie));
        self::assertCount(1, $jar);
        self::assertNull($jar->toArray()[0]['Domain']);
    }

    public function testDoesNotSendCookieWithoutDomainToRequests(): void
    {
        $this->jar->setCookie(new SetCookie([
            'Name' => 'test',
            'Value' => 'value',
        ]));

        $request = $this->jar->withCookieHeader(new Request('GET', 'https://example.com/'));

        self::assertFalse($request->hasHeader('Cookie'));
    }

    public function testOverwritesCookiesThatAreOlderOrDiscardable()
    {
        $t = \time() + 1000;
        $data = [
            'Name' => 'foo',
            'Value' => 'bar',
            'Domain' => '.example.com',
            'Path' => '/',
            'Max-Age' => '86400',
            'Secure' => true,
            'Discard' => true,
            'Expires' => $t,
        ];

        // Make sure that the discard cookie is overridden with the non-discard
        self::assertTrue($this->jar->setCookie(new SetCookie($data)));
        self::assertCount(1, $this->jar);

        $data['Discard'] = false;
        self::assertTrue($this->jar->setCookie(new SetCookie($data)));
        self::assertCount(1, $this->jar);

        $c = $this->jar->getIterator()->getArrayCopy();
        self::assertFalse($c[0]->getDiscard());

        // Make sure it doesn't duplicate the cookie
        $this->jar->setCookie(new SetCookie($data));
        self::assertCount(1, $this->jar);

        // Make sure the more future-ful expiration date supersede the other
        $data['Expires'] = \time() + 2000;
        self::assertTrue($this->jar->setCookie(new SetCookie($data)));
        self::assertCount(1, $this->jar);
        $c = $this->jar->getIterator()->getArrayCopy();
        self::assertNotEquals($t, $c[0]->getExpires());
    }

    public function testOverwritesCookiesThatHaveChanged()
    {
        $t = \time() + 1000;
        $data = [
            'Name' => 'foo',
            'Value' => 'bar',
            'Domain' => '.example.com',
            'Path' => '/',
            'Max-Age' => '86400',
            'Secure' => true,
            'Discard' => true,
            'Expires' => $t,
        ];

        // Make sure that the discard cookie is overridden with the non-discard
        self::assertTrue($this->jar->setCookie(new SetCookie($data)));

        $data['Value'] = 'boo';
        self::assertTrue($this->jar->setCookie(new SetCookie($data)));
        self::assertCount(1, $this->jar);

        // Changing the value plus a parameter also must overwrite the existing one
        $data['Value'] = 'zoo';
        $data['Secure'] = false;
        self::assertTrue($this->jar->setCookie(new SetCookie($data)));
        self::assertCount(1, $this->jar);

        $c = $this->jar->getIterator()->getArrayCopy();
        self::assertSame('zoo', $c[0]->getValue());
    }

    /**
     * @dataProvider changedAttributeProvider
     *
     * @param int|bool|null $expected
     */
    public function testReplacesCookieWhenAttributeChanges(string $header, string $attribute, $expected): void
    {
        $request = new Request('GET', 'https://example.com/');
        $this->jar->extractCookies($request, new Response(200, ['Set-Cookie' => 'sid=abc; Expires=Wed, 21 Oct 2037 07:28:00 GMT; Path=/']));

        $this->jar->extractCookies($request, new Response(200, ['Set-Cookie' => $header]));

        self::assertCount(1, $this->jar);
        self::assertSame($expected, $this->jar->toArray()[0][$attribute]);
    }

    public static function changedAttributeProvider(): array
    {
        return [
            'earlier expiry' => ['sid=abc; Expires=Tue, 21 Oct 2036 07:28:00 GMT; Path=/', 'Expires', 2108186880],
            'session cookie' => ['sid=abc; Path=/', 'Expires', null],
            'discard' => ['sid=abc; Expires=Wed, 21 Oct 2037 07:28:00 GMT; Path=/; Discard', 'Discard', true],
            'secure' => ['sid=abc; Expires=Wed, 21 Oct 2037 07:28:00 GMT; Path=/; Secure', 'Secure', true],
            'http only' => ['sid=abc; Expires=Wed, 21 Oct 2037 07:28:00 GMT; Path=/; HttpOnly', 'HttpOnly', true],
        ];
    }

    public function testStoresDistinctNumericStringCookieNames(): void
    {
        $this->jar->setCookie(new SetCookie([
            'Name' => '0',
            'Value' => 'zero',
            'Domain' => 'example.com',
            'Path' => '/',
        ]));
        $this->jar->setCookie(new SetCookie([
            'Name' => '00',
            'Value' => 'double-zero',
            'Domain' => 'example.com',
            'Path' => '/',
        ]));

        self::assertCount(2, $this->jar);
        self::assertSame('zero', $this->jar->getCookieByName('0')->getValue());
        self::assertSame('double-zero', $this->jar->getCookieByName('00')->getValue());
    }

    public function testAddsCookiesFromResponseWithRequest()
    {
        $response = new Response(200, [
            'Set-Cookie' => 'fpc=d=.Hm.yh4.1XmJWjJfs4orLQzKzPImxklQoxXSHOZATHUSEFciRueW_7704iYUtsXNEXq0M92Px2glMdWypmJ7HIQl6XIUvrZimWjQ3vIdeuRbI.FNQMAfcxu_XN1zSx7l.AcPdKL6guHc2V7hIQFhnjRW0rxm2oHY1P4bGQxFNz7f.tHm12ZD3DbdMDiDy7TBXsuP4DM-&v=2; expires=Wed, 21-Oct-2037 07:28:00 GMT;',
        ]);
        $request = new Request('GET', 'http://www.example.com');
        $this->jar->extractCookies($request, $response);
        self::assertCount(1, $this->jar);
    }

    public function testLimitsResponseCookieAdmissionsToFiftyAcceptedFields(): void
    {
        $this->jar->setCookie(new SetCookie([
            'Name' => 'existing',
            'Value' => 'value',
            'Domain' => 'example.com',
            'Path' => '/',
            'HostOnly' => true,
        ]));
        $headers = [
            'invalid',
            'unrelated=value; Domain=other.example; Path=/',
            'deleted=value; Max-Age=0; Path=/',
            'oversized='.\str_repeat('x', 8190),
            'existing=value; Path=/',
        ];
        for ($i = 0; $i < 50; ++$i) {
            $headers[] = "c{$i}=value; Path=/";
        }
        $headers[] = 'ignored=value; Path=/';

        $this->jar->extractCookies(new Request('GET', 'https://example.com/'), new Response(200, ['Set-Cookie' => $headers]));

        self::assertCount(51, $this->jar);
        self::assertInstanceOf(SetCookie::class, $this->jar->getCookieByName('c49'));
        self::assertNull($this->jar->getCookieByName('ignored'));
    }

    public function testLimitsSetCookieFieldLength(): void
    {
        $this->jar->extractCookies(new Request('GET', 'https://example.com/'), new Response(200, ['Set-Cookie' => [
            'a='.\str_repeat('x', 8188),
            'b='.\str_repeat('x', 8189),
        ]]));

        self::assertCount(1, $this->jar);
        $cookie = $this->jar->getCookieByName('a');
        self::assertInstanceOf(SetCookie::class, $cookie);
        $value = $cookie->getValue();
        self::assertIsString($value);
        self::assertSame(8188, \strlen($value));
        self::assertNull($this->jar->getCookieByName('b'));
    }

    public function testLimitsGeneratedCookieHeaderToOneHundredAndFiftyCookies(): void
    {
        for ($i = 0; $i <= 150; ++$i) {
            $this->jar->setCookie(new SetCookie(['Name' => "c{$i}", 'Value' => 'value', 'Domain' => 'example.com']));
        }

        $values = \explode('; ', $this->jar->withCookieHeader(new Request('GET', 'https://example.com/'))->getHeaderLine('Cookie'));

        self::assertCount(150, $values);
        self::assertSame('c0=value', $values[0]);
        self::assertSame('c149=value', $values[149]);
        self::assertNotContains('c150=value', $values);
    }

    public function testLimitsGeneratedCookieHeaderLengthAndStopsAtFirstOverflow(): void
    {
        $exact = new CookieJar();
        $exact->setCookie(new SetCookie(['Name' => 'a', 'Value' => \str_repeat('x', 8180), 'Domain' => 'example.com']));
        self::assertSame(8190, 8 + \strlen($exact->withCookieHeader(new Request('GET', 'https://example.com/'))->getHeaderLine('Cookie')));

        $this->jar->setCookie(new SetCookie(['Name' => 'a', 'Value' => 'x', 'Domain' => 'example.com']));
        $this->jar->setCookie(new SetCookie(['Name' => 'b', 'Value' => \str_repeat('x', 8180), 'Domain' => 'example.com']));
        $this->jar->setCookie(new SetCookie(['Name' => 'later', 'Value' => 'value', 'Domain' => 'example.com']));

        self::assertSame('a=x', $this->jar->withCookieHeader(new Request('GET', 'https://example.com/'))->getHeaderLine('Cookie'));
    }

    public function testFiltersCookiesBeforeApplyingOutputLimits(): void
    {
        for ($i = 0; $i < 147; ++$i) {
            $this->jar->setCookie(new SetCookie(['Name' => "other{$i}", 'Value' => 'value', 'Domain' => 'other.example']));
        }
        $this->jar->setCookie(new SetCookie(['Name' => 'path', 'Value' => 'value', 'Domain' => 'example.com', 'Path' => '/other']));
        $this->jar->setCookie(new SetCookie(['Name' => 'secure', 'Value' => 'value', 'Domain' => 'example.com', 'Secure' => true]));
        $this->jar->setCookie(new SetCookie(['Name' => 'expired', 'Value' => 'value', 'Domain' => 'example.com', 'Expires' => \time() - 1]));
        $this->jar->setCookie(new SetCookie(['Name' => 'matching', 'Value' => 'value', 'Domain' => 'example.com']));

        self::assertSame('matching=value', $this->jar->withCookieHeader(new Request('GET', 'http://example.com/path'))->getHeaderLine('Cookie'));
    }

    public function testDoesNotRewriteDomainZeroFromResponse()
    {
        $this->jar->extractCookies(
            new Request('GET', 'http://example.com/path'),
            new Response(200, ['Set-Cookie' => 'token=value; Domain=0; Path=/'])
        );

        self::assertCount(0, $this->jar);
    }

    public function testIpDomainCookieIsNotLeakedToLookAlikeHost()
    {
        $this->jar->extractCookies(
            new Request('GET', 'http://192.168.0.1/'),
            new Response(200, ['Set-Cookie' => 'sid=secret; Domain=192.168.0.1; Path=/'])
        );

        self::assertCount(1, $this->jar);
        self::assertFalse($this->jar->withCookieHeader(
            new Request('GET', 'http://evil.192.168.0.1/')
        )->hasHeader('Cookie'));
        self::assertSame('sid=secret', $this->jar->withCookieHeader(
            new Request('GET', 'http://192.168.0.1/')
        )->getHeaderLine('Cookie'));
    }

    public function testBareNumericDomainCookieIsNotLeakedToLookAlikeHost()
    {
        $this->jar->extractCookies(
            new Request('GET', 'http://1/'),
            new Response(200, ['Set-Cookie' => 'sid=x; Domain=1; Path=/'])
        );

        self::assertCount(1, $this->jar);
        self::assertFalse($this->jar->withCookieHeader(
            new Request('GET', 'http://evil.1/')
        )->hasHeader('Cookie'));
    }

    public function testNumericDomainCookieInAnyBaseIsNotLeakedToLookAlikeHost()
    {
        $this->jar->extractCookies(
            new Request('GET', 'http://0x7f000001/'),
            new Response(200, ['Set-Cookie' => 'sid=secret; Domain=0x7f000001; Path=/'])
        );

        self::assertCount(1, $this->jar);
        self::assertFalse($this->jar->withCookieHeader(
            new Request('GET', 'http://evil.0x7f000001/')
        )->hasHeader('Cookie'));
        self::assertSame('sid=secret', $this->jar->withCookieHeader(
            new Request('GET', 'http://0x7f000001/')
        )->getHeaderLine('Cookie'));
    }

    public function testPercentEscapedDomainCookieIsNotLeakedToLookAlikeHost()
    {
        $this->jar->extractCookies(
            new Request('GET', 'http://127.0.0.%31/'),
            new Response(200, ['Set-Cookie' => 'sid=secret; Domain=127.0.0.%31; Path=/'])
        );

        self::assertCount(1, $this->jar);
        self::assertFalse($this->jar->withCookieHeader(
            new Request('GET', 'http://evil.127.0.0.%31/')
        )->hasHeader('Cookie'));
        self::assertSame('sid=secret', $this->jar->withCookieHeader(
            new Request('GET', 'http://127.0.0.%31/')
        )->getHeaderLine('Cookie'));
    }

    public function testDoesNotStoreMaxAgeZeroCookieFromResponse()
    {
        $this->jar->extractCookies(
            new Request('GET', 'http://example.com/path'),
            new Response(200, ['Set-Cookie' => 'sid=abc; Max-Age=0; Path=/'])
        );

        self::assertCount(0, $this->jar);
    }

    public function testMaxAgeZeroCookieFromResponseRemovesExistingCookie()
    {
        $this->jar->extractCookies(
            new Request('GET', 'http://example.com/path'),
            new Response(200, ['Set-Cookie' => 'sid=abc; Path=/'])
        );
        self::assertCount(1, $this->jar);

        $this->jar->extractCookies(
            new Request('GET', 'http://example.com/path'),
            new Response(200, ['Set-Cookie' => 'sid=abc; Max-Age=0; Path=/'])
        );

        self::assertCount(0, $this->jar);
    }

    public function testDoesNotStoreExpiredCookieFromResponse(): void
    {
        $this->jar->extractCookies(
            new Request('GET', 'https://example.com/'),
            new Response(200, ['Set-Cookie' => 'sid=abc; Expires=Thu, 01 Jan 1970 00:00:01 GMT; Path=/'])
        );

        self::assertCount(0, $this->jar);
    }

    /**
     * @dataProvider expiredCookieProvider
     */
    public function testExpiredCookieFromResponseRemovesExistingCookie(string $header): void
    {
        $request = new Request('GET', 'https://example.com/');
        $this->jar->extractCookies($request, new Response(200, ['Set-Cookie' => 'sid=abc; Expires=Wed, 21 Oct 2037 07:28:00 GMT; Path=/']));
        self::assertCount(1, $this->jar);

        $this->jar->extractCookies($request, new Response(200, ['Set-Cookie' => $header]));

        self::assertCount(0, $this->jar);
        self::assertFalse($this->jar->withCookieHeader($request)->hasHeader('Cookie'));
    }

    public static function expiredCookieProvider(): array
    {
        return [
            'same value' => ['sid=abc; Expires=Thu, 01 Jan 1970 00:00:01 GMT; Path=/'],
            'changed value' => ['sid=deleted; Expires=Thu, 01 Jan 1970 00:00:01 GMT; Path=/'],
        ];
    }

    public function testConstructorDropsExpiredCookies(): void
    {
        $jar = new CookieJar(false, [
            ['Name' => 'sid', 'Value' => 'abc', 'Domain' => 'example.com', 'Path' => '/', 'Expires' => 1],
        ]);

        self::assertCount(0, $jar);
    }

    public function testHostOnlyAndDomainCookiesWithSameNameCanCoexist(): void
    {
        $this->jar->extractCookies(
            new Request('GET', 'https://example.com/'),
            new Response(200, ['Set-Cookie' => 'sid=host; Path=/'])
        );
        $this->jar->extractCookies(
            new Request('GET', 'https://example.com/'),
            new Response(200, ['Set-Cookie' => 'sid=domain; Domain=example.com; Path=/'])
        );

        self::assertCount(2, $this->jar);
        self::assertSame('sid=host; sid=domain', $this->jar->withCookieHeader(new Request('GET', 'https://example.com/'))->getHeaderLine('Cookie'));
        self::assertSame('sid=domain', $this->jar->withCookieHeader(new Request('GET', 'https://www.example.com/'))->getHeaderLine('Cookie'));
    }

    /**
     * @dataProvider exactCookieDeletionProvider
     */
    public function testResponseDeletionPreservesTheOtherHostOnlyIdentity(string $deletion, string $sameHost, string $childHost): void
    {
        $this->jar->extractCookies(
            new Request('GET', 'https://example.com/'),
            new Response(200, ['Set-Cookie' => ['sid=host; Path=/', 'sid=domain; Domain=example.com; Path=/']])
        );

        $this->jar->extractCookies(
            new Request('GET', 'https://example.com/'),
            new Response(200, ['Set-Cookie' => $deletion])
        );

        self::assertCount(1, $this->jar);
        self::assertSame($sameHost, $this->jar->withCookieHeader(new Request('GET', 'https://example.com/'))->getHeaderLine('Cookie'));
        self::assertSame($childHost, $this->jar->withCookieHeader(new Request('GET', 'https://www.example.com/'))->getHeaderLine('Cookie'));
    }

    public static function exactCookieDeletionProvider(): array
    {
        return [
            'expired host-only cookie' => ['sid=deleted; Max-Age=0; Path=/', 'sid=domain', 'sid=domain'],
            'expired domain cookie' => ['sid=deleted; Domain=example.com; Max-Age=0; Path=/', 'sid=host', ''],
        ];
    }

    /**
     * @dataProvider equivalentCookieDomainProvider
     */
    public function testResponseDeletionMatchesEquivalentCookieDomain(string $storedDomain, string $deletionDomain): void
    {
        $this->jar->extractCookies(
            new Request('GET', 'https://example.com/'),
            new Response(200, ['Set-Cookie' => "sid=stored; Domain={$storedDomain}; Path=/"])
        );
        self::assertCount(1, $this->jar);

        $this->jar->extractCookies(
            new Request('GET', 'https://example.com/'),
            new Response(200, ['Set-Cookie' => "sid=deleted; Domain={$deletionDomain}; Max-Age=0; Path=/"])
        );

        self::assertCount(0, $this->jar);
    }

    public static function equivalentCookieDomainProvider(): array
    {
        return [
            'mixed case' => ['EXAMPLE.COM', 'example.com'],
            'stored leading dot' => ['.example.com', 'example.com'],
            'deletion leading dot and mixed case' => ['example.com', '.EXAMPLE.COM'],
        ];
    }

    public static function dotOnlySetCookieDomainProvider()
    {
        return [
            ['.'],
            ['..'],
            ['...'],
            [' . '],
        ];
    }

    /**
     * @dataProvider dotOnlySetCookieDomainProvider
     */
    public function testDoesNotStoreDotOnlyDomainCookiesFromResponse($domain)
    {
        $jar = new CookieJar();

        $jar->extractCookies(
            new Request('GET', 'https://attacker.example/'),
            (new Response(200))->withAddedHeader(
                'Set-Cookie',
                'sid=attacker-controlled; Domain='.$domain
            )
        );

        self::assertCount(0, $jar);

        $request = $jar->withCookieHeader(new Request('GET', 'https://victim.com/'));

        self::assertFalse($request->hasHeader('Cookie'));
    }

    public function testDoesNotStoreRepeatedLeadingDotDomainCookiesFromResponse()
    {
        $this->jar->extractCookies(
            new Request('GET', 'https://example.com/'),
            new Response(200, ['Set-Cookie' => 'sid=abc; Domain=..example.com; Path=/'])
        );

        self::assertCount(0, $this->jar);
    }

    public function testStoresTrailingDotDomainCookieOnOriginHostFromResponse(): void
    {
        $this->jar->extractCookies(
            new Request('GET', 'https://www.example.com/'),
            new Response(200, ['Set-Cookie' => 'a=b; Domain=example.com.; Path=/'])
        );

        self::assertCount(1, $this->jar);
        self::assertSame('www.example.com', $this->jar->toArray()[0]['Domain']);

        $request = $this->jar->withCookieHeader(new Request('GET', 'https://www.example.com/'));
        self::assertSame('a=b', $request->getHeaderLine('Cookie'));

        $request = $this->jar->withCookieHeader(new Request('GET', 'https://evil.example.com/'));
        self::assertFalse($request->hasHeader('Cookie'));

        $request = $this->jar->withCookieHeader(new Request('GET', 'https://example.com/'));
        self::assertFalse($request->hasHeader('Cookie'));

        $request = $this->jar->withCookieHeader(new Request('GET', 'https://deep.www.example.com/'));
        self::assertFalse($request->hasHeader('Cookie'));
    }

    /**
     * @dataProvider trailingDotDomainProvider
     */
    public function testStoresNonDotOnlyTrailingDotDomainCookieFromResponse(string $domain): void
    {
        $jar = new CookieJar();
        $jar->extractCookies(
            new Request('GET', 'https://www.example.com/'),
            new Response(200, ['Set-Cookie' => 'sid=abc; Domain='.$domain.'; Path=/'])
        );

        self::assertCount(1, $jar);
        self::assertSame('www.example.com', $jar->toArray()[0]['Domain']);
    }

    public static function trailingDotDomainProvider(): array
    {
        return [
            ['example.com.'],
            ['.example.com.'],
        ];
    }

    public static function getMatchingCookiesDataProvider()
    {
        return [
            ['https://example.com', 'foo=bar; baz=foobar'],
            ['http://example.com', ''],
            ['https://example.com:8912', 'foo=bar; baz=foobar'],
            ['https://foo.example.com', 'foo=bar; baz=foobar'],
            ['http://foo.example.com/test/acme/', 'googoo=gaga'],
        ];
    }

    /**
     * @dataProvider getMatchingCookiesDataProvider
     */
    public function testReturnsCookiesMatchingRequests(string $url, string $cookies)
    {
        $bag = [
            new SetCookie([
                'Name' => 'foo',
                'Value' => 'bar',
                'Domain' => 'example.com',
                'Path' => '/',
                'Max-Age' => '86400',
                'Secure' => true,
            ]),
            new SetCookie([
                'Name' => 'baz',
                'Value' => 'foobar',
                'Domain' => 'example.com',
                'Path' => '/',
                'Max-Age' => '86400',
                'Secure' => true,
            ]),
            new SetCookie([
                'Name' => 'test',
                'Value' => '123',
                'Domain' => 'www.foobar.com',
                'Path' => '/path/',
                'Discard' => true,
            ]),
            new SetCookie([
                'Name' => 'muppet',
                'Value' => 'cookie_monster',
                'Domain' => '.y.example.com',
                'Path' => '/acme/',
                'Expires' => \time() + 86400,
            ]),
            new SetCookie([
                'Name' => 'googoo',
                'Value' => 'gaga',
                'Domain' => '.example.com',
                'Path' => '/test/acme/',
                'Max-Age' => 1500,
            ]),
        ];

        foreach ($bag as $cookie) {
            $this->jar->setCookie($cookie);
        }

        $request = new Request('GET', $url);
        $request = $this->jar->withCookieHeader($request);
        self::assertSame($cookies, $request->getHeaderLine('Cookie'));
    }

    public function testThrowsExceptionWithStrictMode()
    {
        $a = new CookieJar(true);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid cookie: Cookie name must not contain invalid characters: ASCII Control characters (0-31;127), space, tab and the following characters: ()<>@,;:\\"/?={}');
        $a->setCookie(new SetCookie(['Name' => "abc\n", 'Value' => 'foo', 'Domain' => 'bar']));
    }

    public function testDeletesCookiesByName()
    {
        $cookies = $this->getTestCookies();
        $cookies[] = new SetCookie([
            'Name' => 'other',
            'Value' => '123',
            'Domain' => 'bar.com',
            'Path' => '/boo',
            'Expires' => \time() + 1000,
        ]);
        $jar = new CookieJar();
        foreach ($cookies as $cookie) {
            $jar->setCookie($cookie);
        }
        self::assertCount(4, $jar);
        $jar->clear('bar.com', '/boo', 'other');
        self::assertCount(3, $jar);
        $names = \array_map(static function (SetCookie $c) {
            return $c->getName();
        }, $jar->getIterator()->getArrayCopy());
        self::assertSame(['foo', 'test', 'you'], $names);
    }

    public function testCanConvertToAndLoadFromArray()
    {
        $jar = new CookieJar(true);
        foreach ($this->getTestCookies() as $cookie) {
            $jar->setCookie($cookie);
        }
        self::assertCount(3, $jar);
        $arr = $jar->toArray();
        self::assertCount(3, $arr);
        $newCookieJar = new CookieJar(false, $arr);
        self::assertCount(3, $newCookieJar);
        self::assertSame($jar->toArray(), $newCookieJar->toArray());
    }

    public function testAddsCookiesWithEmptyPathFromResponse()
    {
        $response = new Response(200, [
            'Set-Cookie' => "fpc=foobar; expires={$this->futureExpirationDate()}; path=;",
        ]);
        $request = new Request('GET', 'http://www.example.com');
        $this->jar->extractCookies($request, $response);
        $newRequest = $this->jar->withCookieHeader(new Request('GET', 'http://www.example.com/foo'));
        self::assertTrue($newRequest->hasHeader('Cookie'));
    }

    public static function getCookiePathsDataProvider()
    {
        return [
            ['', '/'],
            ['/', '/'],
            ['/foo', '/'],
            ['/foo/bar', '/foo'],
            ['/foo/bar/', '/foo/bar'],
        ];
    }

    /**
     * @dataProvider getCookiePathsDataProvider
     */
    public function testCookiePathWithEmptySetCookiePath(string $uriPath, string $cookiePath)
    {
        $response = (new Response(200))
            ->withAddedHeader(
                'Set-Cookie',
                "foo=bar; expires={$this->futureExpirationDate()}; domain=www.example.com; path=;"
            )
            ->withAddedHeader(
                'Set-Cookie',
                "bar=foo; expires={$this->futureExpirationDate()}; domain=www.example.com; path=foobar;"
            )
        ;
        $request = (new Request('GET', "https://www.example.com{$uriPath}"));
        $this->jar->extractCookies($request, $response);

        self::assertSame($cookiePath, $this->jar->toArray()[0]['Path']);
        self::assertSame($cookiePath, $this->jar->toArray()[1]['Path']);
    }

    /**
     * @dataProvider getCookiePathsDataProvider
     */
    public function testCookiePathWithOmittedSetCookiePath(string $uriPath, string $cookiePath)
    {
        $response = new Response(200, ['Set-Cookie' => 'foo=bar; Path; domain=www.example.com']);
        $this->jar->extractCookies(new Request('GET', "https://www.example.com{$uriPath}"), $response);

        self::assertSame($cookiePath, $this->jar->toArray()[0]['Path']);
    }

    public function testCookieWithOmittedPathIsNotSentOutsideTheDefaultPath()
    {
        $this->jar->extractCookies(
            new Request('GET', 'https://www.example.com/app/login'),
            new Response(200, ['Set-Cookie' => 'foo=bar'])
        );

        self::assertSame('foo=bar', $this->jar->withCookieHeader(new Request('GET', 'https://www.example.com/app/home'))->getHeaderLine('Cookie'));
        self::assertFalse($this->jar->withCookieHeader(new Request('GET', 'https://www.example.com/other'))->hasHeader('Cookie'));
    }

    public static function getDomainMatchesProvider()
    {
        return [
            ['www.example.com', 'www.example.com', true],
            ['www.example.com', 'www.EXAMPLE.com', true],
            ['www.example.com', 'www.example.net', false],
            ['www.example.com', 'ftp.example.com', false],
            ['www.example.com', 'example.com', true],
            ['www.example.com', 'EXAMPLE.com', true],
            ['fra.de.example.com', 'EXAMPLE.com', true],
            ['www.EXAMPLE.com', 'www.example.com', true],
            ['www.EXAMPLE.com', 'www.example.COM', true],
            ['evil.192.168.0.1', '192.168.0.1', false],
            ['evil.1', '1', false],
            ['192.168.0.1', '192.168.0.1', true],
            ['evil.0x7f000001', '0x7f000001', false],
            ['evil.0177.0.0.0x1', '0177.0.0.0x1', false],
            ['evil.127.0.0.%31', '127.0.0.%31', false],
            ['evil.%30x7f000001', '%30x7f000001', false],
            ['a.svc.0xdeadbeef', 'svc.0xdeadbeef', true],
            ['%65vil.example.com', 'example.com', true],
        ];
    }

    /**
     * @dataProvider getDomainMatchesProvider
     */
    public function testIgnoresCookiesForMismatchingDomains(string $requestHost, string $domainAttribute, bool $matches)
    {
        $response = (new Response(200))
            ->withAddedHeader(
                'Set-Cookie',
                "foo=bar; expires={$this->futureExpirationDate()}; domain={$domainAttribute}; path=/;"
            )
        ;
        $request = (new Request('GET', "https://{$requestHost}/"));
        $this->jar->extractCookies($request, $response);

        self::assertCount($matches ? 1 : 0, $this->jar->toArray());
    }

    private function futureExpirationDate()
    {
        return (new DateTimeImmutable())->add(new DateInterval('P1D'))->format(DateTime::COOKIE);
    }
}
