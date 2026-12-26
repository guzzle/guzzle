<?php

declare(strict_types=1);

namespace GuzzleHttp\Tests\Cookie;

use GuzzleHttp\Cookie\SetCookie;
use PHPUnit\Framework\TestCase;

/**
 * @covers \GuzzleHttp\Cookie\SetCookie
 */
class SetCookieTest extends TestCase
{
    public function testInitializesDefaultValues(): void
    {
        $cookie = new SetCookie();
        self::assertSame('/', $cookie->getPath());
    }

    public function testConvertsDateTimeMaxAgeToUnixTimestamp(): void
    {
        $cookie = new SetCookie(['Expires' => 'November 20, 1984']);
        self::assertIsInt($cookie->getExpires());
    }

    public function testIgnoresInvalidExpiresValue(): void
    {
        $cookie = new SetCookie(['Expires' => 'not a date']);
        self::assertNull($cookie->getExpires());
    }

    public function testUnparseableExpiresBecomesNull(): void
    {
        $cookie = new SetCookie();
        $cookie->setExpires('this-is-not-a-date');

        self::assertNull($cookie->getExpires(), 'an unparseable Expires must be normalized to null, not stored as false');
        self::assertFalse($cookie->isExpired(), 'an unparseable Expires must not make the cookie permanently expired');
    }

    public function testUnparseableExpiresFromStringBecomesNull(): void
    {
        $cookie = SetCookie::fromString('foo=bar; Expires=garbage');

        self::assertNull($cookie->getExpires());
        self::assertFalse($cookie->isExpired());
    }

    /**
     * @dataProvider zonelessExpiresProvider
     */
    public function testFromStringParsesZonelessExpiresAsUtc(string $expires): void
    {
        $timezone = \date_default_timezone_get();
        \date_default_timezone_set('Asia/Kolkata');

        try {
            $cookie = SetCookie::fromString('foo=bar; Expires='.$expires);
        } finally {
            \date_default_timezone_set($timezone);
        }

        self::assertSame(1445412480, $cookie->getExpires());
    }

    public static function zonelessExpiresProvider(): array
    {
        return [
            ['Wed Oct 21 07:28:00 2015'],
            ['Wed, 21 Oct 2015 07:28:00'],
        ];
    }

    public function testFromStringKeepsExplicitExpiresZone(): void
    {
        $timezone = \date_default_timezone_get();
        \date_default_timezone_set('Asia/Kolkata');

        try {
            $cookie = SetCookie::fromString('foo=bar; Expires=Wed, 21 Oct 2015 07:28:00 GMT');
        } finally {
            \date_default_timezone_set($timezone);
        }

        self::assertSame(1445412480, $cookie->getExpires());
    }

    public function testFromStringIgnoresEmptyExpires(): void
    {
        $cookie = SetCookie::fromString('foo=bar; Expires=');

        self::assertNull($cookie->getExpires());
    }

    public function testAddsExpiresBasedOnMaxAge(): void
    {
        $before = \time();
        $cookie = new SetCookie(['Max-Age' => 100]);
        $after = \time();
        $expires = $cookie->getExpires();

        self::assertIsInt($expires);
        self::assertGreaterThanOrEqual($before + 100, $expires);
        self::assertLessThanOrEqual($after + 100, $expires);
    }

    public function testKeepsExpiresFromDataWithMaxAge(): void
    {
        $cookie = new SetCookie(['Max-Age' => 60, 'Expires' => 1]);

        self::assertSame(1, $cookie->getExpires());
        self::assertTrue($cookie->isExpired());
    }

    public function testMaxAgeOverridesExpiresInSetCookieString(): void
    {
        $before = \time();
        $cookie = SetCookie::fromString('sid=abc; Expires=Wed, 21 Oct 2037 07:28:00 GMT; Max-Age=60');
        $after = \time();

        self::assertGreaterThanOrEqual($before + 60, $cookie->getExpires());
        self::assertLessThanOrEqual($after + 60, $cookie->getExpires());
    }

    public function testMaxAgeZeroExpiresCookie(): void
    {
        $cookie = SetCookie::fromString('sid=abc; Max-Age=0');

        self::assertSame(0, $cookie->getMaxAge());
        self::assertTrue($cookie->isExpired());
    }

    public function testMaxAgeOverridesFutureExpires(): void
    {
        $cookie = SetCookie::fromString('sid=abc; Expires=Wed, 21 Oct 2037 07:28:00 GMT; Max-Age=0');

        self::assertSame(0, $cookie->getMaxAge());
        self::assertTrue($cookie->isExpired());
    }

    public function testNegativeMaxAgeOverridesFutureExpires(): void
    {
        $cookie = SetCookie::fromString('sid=abc; Expires=Wed, 21 Oct 2037 07:28:00 GMT; Max-Age=-1');

        self::assertSame(-1, $cookie->getMaxAge());
        self::assertTrue($cookie->isExpired());
    }

    public function testParsesMinimumMaxAge(): void
    {
        $cookie = SetCookie::fromString('sid=abc; Max-Age='.\PHP_INT_MIN);

        self::assertSame(\PHP_INT_MIN, $cookie->getMaxAge());
        self::assertTrue($cookie->isExpired());

        // Guard the <= 0 branch: this must use now - 1, not now + Max-Age.
        self::assertGreaterThan(0, $cookie->getExpires());
        self::assertLessThanOrEqual(\time(), $cookie->getExpires());
    }

    public function testFromStringTrimsOnlyRfc6265Whitespace(): void
    {
        $cookie = SetCookie::fromString("\tfoo\t=\t\x0Bbar\x0B\t; \tPath\t=\t/p\t");

        self::assertSame('foo', $cookie->getName());
        self::assertSame("\x0Bbar\x0B", $cookie->getValue());
        self::assertSame('/p', $cookie->getPath());
    }

    public function testFromStringIgnoresValuelessTypedAttributes(): void
    {
        $cookie = SetCookie::fromString('foo=bar; Domain; Path; Expires; Max-Age; Value; Secure');

        self::assertSame('foo', $cookie->getName());
        self::assertSame('bar', $cookie->getValue());
        self::assertNull($cookie->getDomain());
        self::assertSame('/', $cookie->getPath());
        self::assertNull($cookie->getExpires());
        self::assertNull($cookie->getMaxAge());
        self::assertTrue($cookie->getSecure());
    }

    public function testHoldsValues(): void
    {
        $t = \time();
        $data = [
            'Name' => 'foo',
            'Value' => 'baz',
            'Path' => '/bar',
            'Domain' => 'baz.com',
            'Expires' => $t,
            'Max-Age' => 100,
            'Secure' => true,
            'Discard' => true,
            'HttpOnly' => true,
            'foo' => 'baz',
            'bar' => 'bam',
        ];

        $cookie = new SetCookie($data);
        self::assertEquals($data, $cookie->toArray());

        self::assertSame('foo', $cookie->getName());
        self::assertSame('baz', $cookie->getValue());
        self::assertSame('baz.com', $cookie->getDomain());
        self::assertSame('/bar', $cookie->getPath());
        self::assertSame($t, $cookie->getExpires());
        self::assertSame(100, $cookie->getMaxAge());
        self::assertTrue($cookie->getSecure());
        self::assertTrue($cookie->getDiscard());
        self::assertTrue($cookie->getHttpOnly());
        self::assertSame('baz', $cookie->toArray()['foo']);
        self::assertSame('bam', $cookie->toArray()['bar']);

        $cookie->setName('a');
        $cookie->setValue('b');
        $cookie->setPath('c');
        $cookie->setDomain('bar.com');
        $cookie->setExpires(10);
        $cookie->setMaxAge(200);
        $cookie->setSecure(false);
        $cookie->setHttpOnly(false);
        $cookie->setDiscard(false);

        self::assertSame('a', $cookie->getName());
        self::assertSame('b', $cookie->getValue());
        self::assertSame('c', $cookie->getPath());
        self::assertSame('bar.com', $cookie->getDomain());
        self::assertSame(10, $cookie->getExpires());
        self::assertSame(200, $cookie->getMaxAge());
        self::assertFalse($cookie->getSecure());
        self::assertFalse($cookie->getDiscard());
        self::assertFalse($cookie->getHttpOnly());
    }

    /**
     * @dataProvider invalidCookieFieldProvider
     *
     * @param mixed[] $data
     */
    public function testRejectsInvalidCookieFieldTypes(array $data): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SetCookie($data);
    }

    public static function invalidCookieFieldProvider(): array
    {
        return [
            [['Name' => false]],
            [['Value' => false]],
            [['Domain' => false]],
            [['Path' => false]],
            [['Max-Age' => '10']],
            [['Expires' => false]],
            [['Secure' => 'true']],
            [['Discard' => 'true']],
            [['HttpOnly' => 'true']],
            [['HostOnly' => 'true']],
        ];
    }

    public function testAllowsZeroNameAndValue(): void
    {
        $cookie = new SetCookie([
            'Name' => '0',
            'Value' => '0',
            'Domain' => 'example.com',
        ]);

        self::assertSame('0', $cookie->getName());
        self::assertSame('0', $cookie->getValue());
    }

    public function testFromStringStillNormalizesFlagsAndMaxAge(): void
    {
        $cookie = SetCookie::fromString('foo=bar; Max-Age=10; Secure; HttpOnly');

        self::assertSame(10, $cookie->getMaxAge());
        self::assertTrue($cookie->getSecure());
        self::assertTrue($cookie->getHttpOnly());
    }

    /**
     * @dataProvider floatLikeMaxAgeProvider
     */
    public function testIgnoresFloatLikeMaxAge(string $maxAge): void
    {
        $cookie = SetCookie::fromString('foo=bar; Max-Age='.$maxAge.'; Expires=Wed, 21 Oct 2037 07:28:00 GMT');

        self::assertNull($cookie->getMaxAge());
        self::assertFalse($cookie->isExpired());
    }

    public static function floatLikeMaxAgeProvider(): array
    {
        return [
            ['0.5'],
            ['1.5'],
            ['1e3'],
            ['5.'],
            ['.5'],
        ];
    }

    /**
     * @dataProvider integerMaxAgeProvider
     */
    public function testAcceptsIntegerMaxAgeSyntax(string $maxAge, ?int $expected): void
    {
        $cookie = SetCookie::fromString('foo=bar; Max-Age='.$maxAge);

        self::assertSame($expected, $cookie->getMaxAge());
    }

    public static function integerMaxAgeProvider(): array
    {
        return [
            ['10', 10],
            ['+5', 5],
            ['-3', -3],
            ['999999999999999999999999', null],
        ];
    }

    public function testSetExpiresStillParsesFloatLikeNumericString(): void
    {
        $cookie = new SetCookie();
        $cookie->setExpires('1.5');

        self::assertSame(1, $cookie->getExpires());
    }

    public function testIgnoresHugeMaxAge(): void
    {
        $cookie = SetCookie::fromString('foo=bar; Max-Age=999999999999999999999999');

        self::assertNull($cookie->getMaxAge());
    }

    public function testClampsMaxAgeThatWouldOverflowExpiry(): void
    {
        $cookie = SetCookie::fromString('foo=bar; Max-Age='.\PHP_INT_MAX);

        self::assertSame(\PHP_INT_MAX, $cookie->getMaxAge());
        self::assertSame(\PHP_INT_MAX, $cookie->getExpires());
    }

    public function testIgnoresHugeNumericExpires(): void
    {
        $cookie = SetCookie::fromString('foo=bar; Expires=999999999999999999999999');

        self::assertNull($cookie->getExpires());
    }

    public function testDeterminesIfExpired(): void
    {
        $c = new SetCookie();
        $c->setExpires(10);
        self::assertTrue($c->isExpired());
        $c->setExpires(\time() + 10000);
        self::assertFalse($c->isExpired());
    }

    public function testMatchesIpv6DomainsAcrossSpellings(): void
    {
        $cookie = new SetCookie(['Domain' => '[2001:0DB8:0:0:0:0:0:1]']);
        self::assertSame('[2001:db8::1]', $cookie->getDomain());
        self::assertTrue($cookie->matchesDomain('[2001:0db8::1]'));
        self::assertTrue($cookie->matchesDomain('[2001:db8::1]'));
        self::assertFalse($cookie->matchesDomain('[2001:db8::2]'));
    }

    public function testMatchesBareIpv6DomainsAcrossSpellings(): void
    {
        $cookie = new SetCookie(['Domain' => '2001:0DB8:0:0:0:0:0:1']);
        self::assertSame('2001:db8::1', $cookie->getDomain());
        self::assertTrue($cookie->matchesDomain('2001:0db8::1'));
        self::assertFalse($cookie->matchesDomain('[2001:db8::1]'));
        self::assertFalse($cookie->matchesDomain('2001:db8::2'));

        $cookie->setDomain('2001:0DB8::2');
        self::assertSame('2001:db8::2', $cookie->getDomain());
    }

    public function testZoneBearingIpv6DomainsMatchExactTextOnly(): void
    {
        $cookie = new SetCookie(['Domain' => '[fe80::1%25eth0]']);
        self::assertTrue($cookie->matchesDomain('[fe80::1%25ETH0]'));
        self::assertFalse($cookie->matchesDomain('[fe80::1]'));
        self::assertFalse($cookie->matchesDomain('x.[fe80::1%25eth0]'));
    }

    public function testLiteralLikeDomainsDoNotSuffixMatch(): void
    {
        $ipvFuture = new SetCookie(['Domain' => '[v1.AB]']);
        self::assertTrue($ipvFuture->matchesDomain('[v1.ab]'));
        self::assertFalse($ipvFuture->matchesDomain('x.[v1.ab]'));

        $malformed = new SetCookie(['Domain' => '[::1']);
        self::assertTrue($malformed->matchesDomain('[::1'));
        self::assertFalse($malformed->matchesDomain('x.[::1'));

        $bareZoned = new SetCookie(['Domain' => 'fe80::1%eth0']);
        self::assertTrue($bareZoned->matchesDomain('FE80::1%ETH0'));
        self::assertFalse($bareZoned->matchesDomain('x.fe80::1%eth0'));
    }

    public function testInvalidRequestHostsDoNotSuffixMatch(): void
    {
        $cookie = new SetCookie(['Domain' => 'example.com']);
        self::assertTrue($cookie->matchesDomain('www.example.com'));
        self::assertFalse($cookie->matchesDomain('[v1.ab].example.com'));
        self::assertFalse($cookie->matchesDomain('fe80::1.example.com'));
        self::assertFalse($cookie->matchesDomain("evil\t.example.com"));
    }

    public function testMatchesDomain(): void
    {
        $cookie = new SetCookie();
        self::assertFalse($cookie->matchesDomain('baz.com'));

        $cookie->setDomain('baz.com');
        self::assertTrue($cookie->matchesDomain('baz.com'));
        self::assertFalse($cookie->matchesDomain('bar.com'));

        $cookie->setDomain('.baz.com');
        self::assertTrue($cookie->matchesDomain('.baz.com'));
        self::assertTrue($cookie->matchesDomain('foo.baz.com'));
        self::assertFalse($cookie->matchesDomain('baz.bar.com'));
        self::assertTrue($cookie->matchesDomain('baz.com'));
        self::assertFalse($cookie->matchesDomain("foo.baz.com\n"));

        $cookie->setDomain('..example.com');
        self::assertSame('.example.com', $cookie->getDomain());
        self::assertFalse($cookie->matchesDomain('example.com'));
        self::assertFalse($cookie->matchesDomain('sub.example.com'));

        $cookie->setDomain('.127.0.0.1');
        self::assertTrue($cookie->matchesDomain('127.0.0.1'));

        $cookie->setDomain('127.0.0.1');
        self::assertTrue($cookie->matchesDomain('127.0.0.1'));

        $cookie->setDomain('.com.');
        self::assertFalse($cookie->matchesDomain('baz.com'));

        $cookie->setDomain('.local');
        self::assertTrue($cookie->matchesDomain('example.local'));

        $cookie->setDomain('example.com/'); // malformed domain
        self::assertFalse($cookie->matchesDomain('example.com'));
    }

    public function testIpLiteralDomainIsExactMatchOnly(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '192.168.0.1', 'Path' => '/']);

        self::assertTrue($cookie->matchesDomain('192.168.0.1'));
        self::assertFalse($cookie->matchesDomain('evil.192.168.0.1'));
        self::assertFalse($cookie->matchesDomain('10.192.168.0.1'));
    }

    public function testBareNumericDomainIsExactMatchOnly(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '1', 'Path' => '/']);

        self::assertTrue($cookie->matchesDomain('1'));
        self::assertFalse($cookie->matchesDomain('evil.1'));
    }

    public function testHexadecimalNumericDomainsAreExactMatchOnly(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '0x7f000001', 'Path' => '/']);

        self::assertTrue($cookie->matchesDomain('0x7f000001'));
        self::assertFalse($cookie->matchesDomain('evil.0x7f000001'));

        $dotted = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '0177.0.0.0x1', 'Path' => '/']);

        self::assertTrue($dotted->matchesDomain('0177.0.0.0x1'));
        self::assertFalse($dotted->matchesDomain('evil.0177.0.0.0x1'));
    }

    public function testNonNumericHexPrefixedDomainsKeepSuffixMatching(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '0xname', 'Path' => '/']);

        self::assertTrue($cookie->matchesDomain('sub.0xname'));
    }

    public function testPercentEscapedDomainIsExactMatchOnly(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '192.168.0.%31', 'Path' => '/']);

        self::assertTrue($cookie->matchesDomain('192.168.0.%31'));
        self::assertFalse($cookie->matchesDomain('evil.192.168.0.%31'));

        $whole = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '%30x7f000001', 'Path' => '/']);

        self::assertTrue($whole->matchesDomain('%30x7f000001'));
        self::assertFalse($whole->matchesDomain('evil.%30x7f000001'));
    }

    public function testBareUnbracketedIpv6DomainIsExactMatchOnly(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '::1', 'Path' => '/']);

        self::assertTrue($cookie->matchesDomain('::1'));
        self::assertFalse($cookie->matchesDomain('evil.::1'));
    }

    public function testBracketedIpv6DomainIsExactMatchOnly(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '[::1]', 'Path' => '/']);

        self::assertTrue($cookie->matchesDomain('[::1]'));
        self::assertFalse($cookie->matchesDomain('x.[::1]'));
    }

    public function testLeadingDotIpDomainIsExactMatchOnly(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '.192.168.0.1', 'Path' => '/']);

        self::assertTrue($cookie->matchesDomain('192.168.0.1'));
        self::assertFalse($cookie->matchesDomain('evil.192.168.0.1'));
    }

    public function testRegistrableDomainStillMatchesSubdomains(): void
    {
        $cookie = new SetCookie(['Name' => 'a', 'Value' => 'b', 'Domain' => 'example.com', 'Path' => '/']);

        self::assertTrue($cookie->matchesDomain('sub.example.com'));
    }

    public function testTrailingDotIpDomainDoesNotLeak(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '192.168.0.1.', 'Path' => '/']);

        self::assertFalse($cookie->matchesDomain('evil.192.168.0.1.'));
    }

    public function testTrailingDotBareNumericDomainDoesNotLeak(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'v', 'Domain' => '1.', 'Path' => '/']);

        self::assertFalse($cookie->matchesDomain('evil.1.'));
    }

    public static function dotOnlyDomainProvider(): array
    {
        return [
            ['.'],
            ['..'],
            ['...'],
        ];
    }

    /**
     * @dataProvider dotOnlyDomainProvider
     */
    public function testDoesNotMatchDotOnlyDomain(string $domain): void
    {
        $cookie = new SetCookie([
            'Name' => 'sid',
            'Value' => 'attacker-controlled',
            'Domain' => $domain,
        ]);

        self::assertFalse($cookie->matchesDomain('victim.com'));
    }

    public function testHostOnlyCookieOnlyMatchesExactDomain(): void
    {
        $cookie = new SetCookie([
            'Name' => 'sid',
            'Value' => 'abc',
            'Domain' => 'example.com',
            'HostOnly' => true,
        ]);

        self::assertTrue($cookie->matchesDomain('example.com'));
        self::assertFalse($cookie->matchesDomain('foo.example.com'));
        self::assertFalse($cookie->matchesDomain('not-example.com'));
    }

    public function testHostOnlyCookieMatchesIpExactly(): void
    {
        $cookie = new SetCookie([
            'Name' => 'sid',
            'Value' => 'abc',
            'Domain' => '127.0.0.1',
            'HostOnly' => true,
        ]);

        self::assertTrue($cookie->matchesDomain('127.0.0.1'));
        self::assertFalse($cookie->matchesDomain('foo.127.0.0.1'));
    }

    public static function pathMatchProvider(): array
    {
        return [
            ['/foo', '/foo', true],
            ['/foo', '/Foo', false],
            ['/foo', '/fo', false],
            ['/foo', '/foo/bar', true],
            ['/foo', '/foo/bar/baz', true],
            ['/foo', '/foo/bar//baz', true],
            ['/foo', '/foobar', false],
            ['/foo/bar', '/foo', false],
            ['/foo/bar', '/foobar', false],
            ['/foo/bar', '/foo/bar', true],
            ['/foo/bar', '/foo/bar/', true],
            ['/foo/bar', '/foo/bar/baz', true],
            ['/foo/bar/', '/foo/bar', false],
            ['/foo/bar/', '/foo/bar/', true],
            ['/foo/bar/', '/foo/bar/baz', true],
            ['0e0', '0', false],
            ['0', '0', true],
        ];
    }

    /**
     * @dataProvider pathMatchProvider
     */
    public function testMatchesPath(string $cookiePath, string $requestPath, bool $isMatch): void
    {
        $cookie = new SetCookie();
        $cookie->setPath($cookiePath);
        self::assertSame($isMatch, $cookie->matchesPath($requestPath));
    }

    public static function cookieValidateProvider(): array
    {
        return [
            ['foo', 'baz', 'bar', true],
            ['0', '0', '0', true],
            ['foo[bar]', 'baz', 'bar', true],
            ['foo', '', 'bar', true],
            ['', 'baz', 'bar', 'The cookie name must not be empty'],
            ['foo', null, 'bar', 'The cookie value must not be empty'],
            ['foo', 'baz', '', 'The cookie domain must not be empty'],
            ['foo', 'baz', '.', 'The cookie domain must not be empty'],
            ['foo', 'baz', '..', 'The cookie domain must not be empty'],
            ['foo', 'baz', '...', 'The cookie domain must not be empty'],
            ['foo', 'baz', null, true],
            ["foo\r", 'baz', '0', 'Cookie name must not contain invalid characters: ASCII Control characters (0-31;127), space, tab and the following characters: ()<>@,;:\"/?={}'],
        ];
    }

    /**
     * @dataProvider cookieValidateProvider
     *
     * @param bool|string $result
     */
    public function testValidatesCookies(string $name, ?string $value, ?string $domain, $result): void
    {
        $cookie = new SetCookie([
            'Name' => $name,
            'Value' => $value,
            'Domain' => $domain,
        ]);
        self::assertSame($result, $cookie->validate());
    }

    public function testDoesNotMatchIp(): void
    {
        $cookie = new SetCookie(['Domain' => '192.168.16.']);
        self::assertFalse($cookie->matchesDomain('192.168.16.121'));
    }

    public function testConvertsToString(): void
    {
        $t = 1382916008;
        $cookie = new SetCookie([
            'Name' => 'test',
            'Value' => '123',
            'Domain' => 'foo.com',
            'Expires' => $t,
            'Path' => '/abc',
            'HttpOnly' => true,
            'Secure' => true,
        ]);
        self::assertSame(
            'test=123; Domain=foo.com; Path=/abc; Expires=Sun, 27 Oct 2013 23:20:08 GMT; Secure; HttpOnly',
            (string) $cookie
        );
    }

    public function testConvertsToStringWithoutDomainAttribute(): void
    {
        $cookie = new SetCookie([
            'Name' => 'test',
            'Value' => '123',
        ]);

        self::assertSame('test=123; Path=/', (string) $cookie);
    }

    public function testConvertsHostOnlyCookieToStringWithoutDomainAttribute(): void
    {
        $cookie = new SetCookie([
            'Name' => 'test',
            'Value' => '123',
            'Domain' => 'example.com',
            'HostOnly' => true,
        ]);

        self::assertSame('test=123; Path=/', (string) $cookie);
        self::assertTrue($cookie->toArray()['HostOnly']);
    }

    public function testIgnoresHostOnlySetCookieExtension(): void
    {
        $cookie = SetCookie::fromString('test=123; HostOnly; Domain=example.com');

        self::assertFalse($cookie->getHostOnly());
        self::assertArrayNotHasKey('HostOnly', $cookie->toArray());
    }

    /**
     * @dataProvider nameAndValueAttributeProvider
     */
    public function testIgnoresNameAndValueSetCookieAttributes(string $header): void
    {
        $cookie = SetCookie::fromString($header);

        self::assertSame('test', $cookie->getName());
        self::assertSame('123', $cookie->getValue());
        self::assertSame('test=123; Domain=example.com; Path=/', (string) $cookie);
    }

    public static function nameAndValueAttributeProvider(): array
    {
        return [
            ['test=123; Name=other; Domain=example.com'],
            ['test=123; Value=other; Domain=example.com'],
            ['test=123; Domain=example.com; nAmE=other; vAlUe=other'],
        ];
    }

    public function testRejectsHostOnlyCookieWithoutDomain(): void
    {
        $cookie = new SetCookie([
            'Name' => 'test',
            'Value' => '123',
            'HostOnly' => true,
        ]);

        self::assertSame('Host-only cookies must have a domain', $cookie->validate());
    }

    /**
     * Provides the parsed information from a cookie
     */
    public static function cookieParserDataProvider(): array
    {
        return [
            [
                'ASIHTTPRequestTestCookie=This+is+the+value; expires=Sat, 26-Jul-2008 17:00:42 GMT; path=/tests; domain=allseeing-i.com; PHPSESSID=6c951590e7a9359bcedde25cda73e43c; path=/;',
                [
                    'Domain' => 'allseeing-i.com',
                    'Path' => '/',
                    'PHPSESSID' => '6c951590e7a9359bcedde25cda73e43c',
                    'Max-Age' => null,
                    'Expires' => 'Sat, 26-Jul-2008 17:00:42 GMT',
                    'Secure' => null,
                    'Discard' => null,
                    'Name' => 'ASIHTTPRequestTestCookie',
                    'Value' => 'This+is+the+value',
                    'HttpOnly' => false,
                ],
            ],
            ['', []],
            ['foo', []],
            ['; foo', []],
            [
                'foo="bar"',
                [
                    'Name' => 'foo',
                    'Value' => '"bar"',
                    'Discard' => null,
                    'Domain' => null,
                    'Expires' => null,
                    'Max-Age' => null,
                    'Path' => '/',
                    'Secure' => null,
                    'HttpOnly' => false,
                ],
            ],
            // Test setting a blank value for a cookie
            [[
                'foo=', 'foo =', 'foo =;', 'foo= ;', 'foo =', 'foo= ', ],
                [
                    'Name' => 'foo',
                    'Value' => '',
                    'Discard' => null,
                    'Domain' => null,
                    'Expires' => null,
                    'Max-Age' => null,
                    'Path' => '/',
                    'Secure' => null,
                    'HttpOnly' => false,
                ],
            ],
            // Test setting a value and removing quotes
            [[
                'foo=1', 'foo =1', 'foo =1;', 'foo=1 ;', 'foo =1', 'foo= 1', 'foo = 1 ;', ],
                [
                    'Name' => 'foo',
                    'Value' => '1',
                    'Discard' => null,
                    'Domain' => null,
                    'Expires' => null,
                    'Max-Age' => null,
                    'Path' => '/',
                    'Secure' => null,
                    'HttpOnly' => false,
                ],
            ],
            // Some of the following tests are based on https://github.com/zendframework/zf1/blob/master/tests/Zend/Http/CookieTest.php
            [
                'justacookie=foo; domain=example.com',
                [
                    'Name' => 'justacookie',
                    'Value' => 'foo',
                    'Domain' => 'example.com',
                    'Discard' => null,
                    'Expires' => null,
                    'Max-Age' => null,
                    'Path' => '/',
                    'Secure' => null,
                    'HttpOnly' => false,
                ],
            ],
            [
                'expires=tomorrow; secure; path=/Space Out/; expires=Tue, 21-Nov-2006 08:33:44 GMT; domain=.example.com',
                [
                    'Name' => 'expires',
                    'Value' => 'tomorrow',
                    'Domain' => 'example.com',
                    'Path' => '/Space Out/',
                    'Expires' => 'Tue, 21-Nov-2006 08:33:44 GMT',
                    'Discard' => null,
                    'Secure' => true,
                    'Max-Age' => null,
                    'HttpOnly' => false,
                ],
            ],
            [
                'domain=unittests; expires=Tue, 21-Nov-2006 08:33:44 GMT; domain=example.com; path=/some value/',
                [
                    'Name' => 'domain',
                    'Value' => 'unittests',
                    'Domain' => 'example.com',
                    'Path' => '/some value/',
                    'Expires' => 'Tue, 21-Nov-2006 08:33:44 GMT',
                    'Secure' => false,
                    'Discard' => null,
                    'Max-Age' => null,
                    'HttpOnly' => false,
                ],
            ],
            [
                'path=indexAction; path=/; domain=.foo.com; expires=Tue, 21-Nov-2006 08:33:44 GMT',
                [
                    'Name' => 'path',
                    'Value' => 'indexAction',
                    'Domain' => 'foo.com',
                    'Path' => '/',
                    'Expires' => 'Tue, 21-Nov-2006 08:33:44 GMT',
                    'Secure' => false,
                    'Discard' => null,
                    'Max-Age' => null,
                    'HttpOnly' => false,
                ],
            ],
            [
                'secure=sha1; secure; SECURE; domain=some.really.deep.domain.com; version=1; Max-Age=86400',
                [
                    'Name' => 'secure',
                    'Value' => 'sha1',
                    'Domain' => 'some.really.deep.domain.com',
                    'Path' => '/',
                    'Secure' => true,
                    'Discard' => null,
                    'Max-Age' => 86400,
                    'HttpOnly' => false,
                    'version' => '1',
                ],
            ],
            [
                'PHPSESSID=123456789+abcd%2Cef; secure; discard; domain=.localdomain; path=/foo/baz; expires=Tue, 21-Nov-2006 08:33:44 GMT;',
                [
                    'Name' => 'PHPSESSID',
                    'Value' => '123456789+abcd%2Cef',
                    'Domain' => 'localdomain',
                    'Path' => '/foo/baz',
                    'Expires' => 'Tue, 21-Nov-2006 08:33:44 GMT',
                    'Secure' => true,
                    'Discard' => true,
                    'Max-Age' => null,
                    'HttpOnly' => false,
                ],
            ],
            [
                'fr=synced; Max-Age=604800 Expires=Mon, 12 Dec 2022 13:27:50 GMT; Domain=.example.com; Path=/; SameSite=None; Secure; HttpOnly',
                [
                    'Name' => 'fr',
                    'Value' => 'synced',
                    'Domain' => 'example.com',
                    'Path' => '/',
                    'Expires' => null,
                    'Secure' => true,
                    'Discard' => false,
                    'Max-Age' => null,
                    'HttpOnly' => true,
                    'SameSite' => 'None',
                ],
            ],
            [
                'SESS3a6f27284c4d8b34b6f4ff98cb87703e=Ts-5YeSyvOCMS%2CzkEb9eDfW4C4ZNFOcRYdu-3JpEAXIm58aH; expires=Wed, 07-Jun-2023 15:56:35 GMT; Max-Age=2000000; path=/; domain=.example.com; HttpOnly; SameSite=Lax',
                [
                    'Name' => 'SESS3a6f27284c4d8b34b6f4ff98cb87703e',
                    'Value' => 'Ts-5YeSyvOCMS%2CzkEb9eDfW4C4ZNFOcRYdu-3JpEAXIm58aH',
                    'Domain' => 'example.com',
                    'Path' => '/',
                    'Secure' => false,
                    'Discard' => false,
                    'Max-Age' => 2000000,
                    'HttpOnly' => true,
                    'SameSite' => 'Lax',
                ],
            ],
            [
                'SESS3a6f27284c4d8b34b6f4ff98cb87703e=Ts-5YeSyvOCMS%2CzkEb9eDfW4C4ZNFOcRYdu-3JpEAXIm58aH; expires=Wed, 07-Jun-2023 15:56:35 GMT; Max-Age=qwerty; path=/; domain=.example.com; HttpOnly; SameSite=Lax',
                [
                    'Name' => 'SESS3a6f27284c4d8b34b6f4ff98cb87703e',
                    'Value' => 'Ts-5YeSyvOCMS%2CzkEb9eDfW4C4ZNFOcRYdu-3JpEAXIm58aH',
                    'Domain' => 'example.com',
                    'Path' => '/',
                    'Expires' => 'Wed, 07-Jun-2023 15:56:35 GMT',
                    'Secure' => false,
                    'Discard' => false,
                    'Max-Age' => null,
                    'HttpOnly' => true,
                    'SameSite' => 'Lax',
                ],
            ],
        ];
    }

    /**
     * @dataProvider cookieParserDataProvider
     *
     * @param string|string[] $cookie
     * @param mixed[]         $parsed
     */
    public function testParseCookie($cookie, array $parsed): void
    {
        foreach ((array) $cookie as $v) {
            $before = \time();
            $c = SetCookie::fromString($v);
            $after = \time();
            $p = $c->toArray();

            if (isset($p['Expires'])) {
                $maxAge = $parsed['Max-Age'] ?? null;
                $message = 'Comparing Expires '.\var_export($p['Expires'], true).' : '.\var_export($parsed, true).' | '.\var_export($p, true);

                if (\is_int($maxAge)) {
                    self::assertGreaterThanOrEqual($before + $maxAge, $p['Expires'], $message);
                    self::assertLessThanOrEqual($after + $maxAge, $p['Expires'], $message);
                } else {
                    $parsedExpires = \is_numeric($parsed['Expires']) ? (int) $parsed['Expires'] : \strtotime($parsed['Expires']);
                    self::assertSame($parsedExpires, $p['Expires'], $message);
                }

                unset($p['Expires']);
                unset($parsed['Expires']);
            }

            if (!empty($parsed)) {
                foreach ($parsed as $key => $value) {
                    self::assertEquals($parsed[$key], $p[$key], 'Comparing '.$key.' '.\var_export($value, true).' : '.\var_export($parsed, true).' | '.\var_export($p, true));
                }
                foreach ($p as $key => $value) {
                    self::assertEquals($p[$key], $parsed[$key], 'Comparing '.$key.' '.\var_export($value, true).' : '.\var_export($parsed, true).' | '.\var_export($p, true));
                }
            } else {
                self::assertSame([
                    'Name' => null,
                    'Value' => null,
                    'Domain' => null,
                    'Path' => '/',
                    'Max-Age' => null,
                    'Expires' => null,
                    'Secure' => false,
                    'Discard' => false,
                    'HttpOnly' => false,
                ], $p);
            }
        }
    }

    /**
     * Provides the data for testing isExpired
     */
    public static function isExpiredProvider(): array
    {
        return [
            [
                'FOO=bar; expires=Thu, 01 Jan 1970 00:00:00 GMT;',
                true,
            ],
            [
                'FOO=bar; expires=Thu, 01 Jan 1970 00:00:01 GMT;',
                true,
            ],
            [
                'FOO=bar; Max-Age=3600;',
                false,
            ],
            [
                'FOO=bar; Max-Age=0;',
                true,
            ],
            [
                'FOO=bar;',
                false,
            ],
        ];
    }

    /**
     * @dataProvider isExpiredProvider
     */
    public function testIsExpired(string $cookie, bool $expired): void
    {
        self::assertSame(
            $expired,
            SetCookie::fromString($cookie)->isExpired()
        );
    }
}
