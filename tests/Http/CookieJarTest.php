<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Http;

use Omegaalfa\HttpClient\Http\CookieJar;
use Omegaalfa\HttpClient\Http\Headers;
use PHPUnit\Framework\TestCase;

final class CookieJarTest extends TestCase
{
    public function testSetAndAll(): void
    {
        $jar = new CookieJar();
        $jar->set('session', 'abc', 'example.com', '/api');

        $all = $jar->all();
        self::assertArrayHasKey('example.com', $all);
        self::assertSame('abc', $all['example.com']['/api']['session']['value']);
    }

    public function testSetManyStoresAllCookies(): void
    {
        $jar = new CookieJar();
        $jar->setMany(['a' => '1', 'b' => '2'], 'example.com', '/');

        self::assertSame('a=1; b=2', $jar->headerFor('example.com', '/', false));
    }

    public function testStoreFromHeadersParsesAttributesAndFlags(): void
    {
        $headers = new Headers();
        $headers->add('Set-Cookie', [
            'token=xyz; Domain=.example.com; Path=/secure; Secure; HttpOnly',
        ]);

        $jar = new CookieJar();
        $jar->storeFromHeaders($headers, 'api.example.com');

        self::assertNull($jar->headerFor('api.example.com', '/secure', false));
        self::assertSame('token=xyz', $jar->headerFor('api.example.com', '/secure', true));
    }

    public function testHeaderForMatchesSubdomainAndPath(): void
    {
        $jar = new CookieJar();
        $jar->set('global', '1', 'example.com', '/');
        $jar->set('api_only', '2', 'api.example.com', '/v1');

        self::assertSame('global=1; api_only=2', $jar->headerFor('api.example.com', '/v1/users', false));
        self::assertSame('global=1', $jar->headerFor('app.example.com', '/v1/users', false));
    }

    public function testHeaderForSkipsExpiredCookies(): void
    {
        $jar = new CookieJar();
        $jar->set('old', 'x', 'example.com', '/', time() - 10);
        $jar->set('fresh', 'y', 'example.com', '/', time() + 3600);

        self::assertSame('fresh=y', $jar->headerFor('example.com', '/', false));
    }

    public function testHeaderForRemovesEmptyExpiredCookieBranches(): void
    {
        $jar = new CookieJar();
        $jar->set('old', 'x', 'example.com', '/', time() - 10);

        self::assertNull($jar->headerFor('example.com', '/', false));
        self::assertSame([], $jar->all());
    }

    public function testStoreFromHeadersAppliesAttributesAndRejectsUnsafeDomains(): void
    {
        $headers = new Headers();
        $headers->add('Set-Cookie', [
            'secure=1; Path=/secure; Secure; HttpOnly; Max-Age=3600',
            'expired=1; Max-Age=-1',
            'bad=1; Domain=other.example',
            'ip=1; Domain=127.0.0.1',
        ]);

        $jar = new CookieJar();
        self::assertSame(['secure' => '1', 'expired' => '1', 'bad' => '1', 'ip' => '1'], $jar->storeFromHeaders($headers, 'api.example.com'));
        self::assertSame('secure=1', $jar->headerFor('api.example.com', '/secure', true));
        self::assertNull($jar->headerFor('api.example.com', '/secure', false));
        self::assertNull($jar->headerFor('api.example.com', '/other', true));
    }

    public function testDefaultDomainIsBoundToFirstRequestHostAndPathsAreBoundaries(): void
    {
        $jar = new CookieJar();
        $jar->set('host-only', '1');

        self::assertSame('host-only=1', $jar->headerFor('api.example.com', '/api'));
        self::assertNull($jar->headerFor('other.example.com', '/api'));

        $jar->set('nested', '2', 'example.com', '/api');
        self::assertSame('host-only=1; nested=2', $jar->headerFor('api.example.com', '/api/v1'));
        self::assertSame('host-only=1', $jar->headerFor('api.example.com', '/apix'));
    }

    public function testStoreFromHeadersUsesHostWhenDomainMissing(): void
    {
        $headers = new Headers();
        $headers->add('Set-Cookie', 'pref=pt; Path=/');

        $jar = new CookieJar();
        $jar->storeFromHeaders($headers, 'service.local');

        self::assertSame('pref=pt', $jar->headerFor('service.local', '/', false));
    }

    public function testHeaderForMatchesDomainOnlyAtLabelBoundary(): void
    {
        $jar = new CookieJar();
        $jar->set('session', 'secret', 'evil.com', '/');

        self::assertNull($jar->headerFor('notevil.com', '/', false));
        self::assertNull($jar->headerFor('xevil.com', '/', false));
        self::assertSame('session=secret', $jar->headerFor('evil.com', '/', false));
        self::assertSame('session=secret', $jar->headerFor('x.evil.com', '/', false));
    }

    public function testStoreFromHeadersRejectsDomainNotMatchingOriginHost(): void
    {
        $headers = new Headers();
        $headers->add('Set-Cookie', 'session=leak; Domain=bank.com; Path=/');

        $jar = new CookieJar();
        $jar->storeFromHeaders($headers, 'evil.com');

        self::assertSame([], $jar->all());
        self::assertNull($jar->headerFor('evil.com', '/', false));
        self::assertNull($jar->headerFor('bank.com', '/', false));
    }

    public function testStoreFromHeadersRejectsDomainWithoutLabelBoundaryMatch(): void
    {
        $headers = new Headers();
        $headers->add('Set-Cookie', 'session=leak; Domain=vil.com; Path=/');

        $jar = new CookieJar();
        $jar->storeFromHeaders($headers, 'evil.com');

        self::assertSame([], $jar->all());
    }

    public function testStoreFromHeadersRejectsSingleLabelAndCommonPublicSuffixDomains(): void
    {
        $jar = new CookieJar();
        $comCookie = new Headers(['Set-Cookie' => 'root=leak; Domain=com; Path=/']);
        $ukCookie = new Headers(['Set-Cookie' => 'uk=leak; Domain=co.uk; Path=/']);
        $jar->storeFromHeaders($comCookie, 'api.example.com');
        $jar->storeFromHeaders($ukCookie, 'api.example.co.uk');

        self::assertNull($jar->headerFor('example.com', '/', false));
        self::assertNull($jar->headerFor('bank.co.uk', '/', false));
    }

    public function testStoreFromHeadersRejectsPrivateAndWildcardPublicSuffixes(): void
    {
        $jar = new CookieJar();
        $privateSuffixCookie = new Headers(['Set-Cookie' => 'session=leak; Domain=github.io; Path=/']);
        $wildcardSuffixCookie = new Headers(['Set-Cookie' => 'session=leak; Domain=foo.ck; Path=/']);

        $jar->storeFromHeaders($privateSuffixCookie, 'tenant.github.io');
        $jar->storeFromHeaders($wildcardSuffixCookie, 'shop.foo.ck');

        self::assertSame([], $jar->all());
        self::assertNull($jar->headerFor('other.github.io', '/', false));
        self::assertNull($jar->headerFor('other.foo.ck', '/', false));
    }

    public function testStoreFromHeadersAcceptsDomainBelowPrivatePublicSuffix(): void
    {
        $headers = new Headers(['Set-Cookie' => 'session=ok; Domain=tenant.github.io; Path=/']);
        $jar = new CookieJar();
        $jar->storeFromHeaders($headers, 'api.tenant.github.io');

        self::assertSame('session=ok', $jar->headerFor('tenant.github.io', '/', false));
        self::assertNull($jar->headerFor('other.github.io', '/', false));
    }

    public function testStoreFromHeadersUsesRequestDirectoryForDefaultPath(): void
    {
        $jar = new CookieJar();
        $jar->storeFromHeaders(new Headers(['Set-Cookie' => 'session=ok']), 'example.com', '/account/login');

        self::assertSame('session=ok', $jar->headerFor('example.com', '/account/profile'));
        self::assertNull($jar->headerFor('example.com', '/other'));
    }

    public function testStoreFromHeadersNormalizesInvalidPathAndRemovesExpiredCookie(): void
    {
        $jar = new CookieJar();
        $jar->storeFromHeaders(new Headers(['Set-Cookie' => 'old=x; Path=relative; Max-Age=0']), 'example.com', '/api/login');

        self::assertNull($jar->headerFor('example.com', '/api/test'));
        self::assertSame([], $jar->all());
    }

    public function testStoreFromHeadersAcceptsParentDomain(): void
    {
        $headers = new Headers();
        $headers->add('Set-Cookie', 'token=ok; Domain=.example.com; Path=/');

        $jar = new CookieJar();
        $jar->storeFromHeaders($headers, 'api.example.com');

        self::assertSame('token=ok', $jar->headerFor('api.example.com', '/', false));
        self::assertSame('token=ok', $jar->headerFor('other.example.com', '/', false));
        self::assertNull($jar->headerFor('example.org', '/', false));
    }

    public function testStoreFromHeadersIgnoresEmptyDomainAttribute(): void
    {
        $headers = new Headers();
        $headers->add('Set-Cookie', 'pref=1; Domain=; Path=/');

        $jar = new CookieJar();
        $jar->storeFromHeaders($headers, 'service.local');

        self::assertSame('pref=1', $jar->headerFor('service.local', '/', false));
        self::assertNull($jar->headerFor('other.local', '/', false));
    }

    public function testMaxAgeTakesPrecedenceOverExpires(): void
    {
        $headers = new Headers();
        $headers->add('Set-Cookie', 'short=1; Expires=Wed, 21 Oct 2037 07:28:00 GMT; Max-Age=0');

        $jar = new CookieJar();
        $jar->storeFromHeaders($headers, 'service.local');

        self::assertNull($jar->headerFor('service.local', '/', false));
    }

    public function testInvalidMaxAgeIsIgnored(): void
    {
        $headers = new Headers(['Set-Cookie' => [
            'empty=1; Max-Age=',
            'sign=2; Max-Age=-',
            'text=3; Max-Age=abc',
        ]]);

        $jar = new CookieJar();
        $jar->storeFromHeaders($headers, 'service.local');

        self::assertSame('empty=1; sign=2; text=3', $jar->headerFor('service.local', '/', false));
    }

    public function testExplicitHostOnlyCookieIsNotSentToASubdomain(): void
    {
        $jar = new CookieJar();
        $jar->set('host-only', '1', 'example.com', '/', null, false, false, true);

        self::assertNull($jar->headerFor('api.example.com', '/', false));
    }

    public function testIpDomainIsRejectedWhenItMatchesTheOrigin(): void
    {
        $jar = new CookieJar();
        $jar->storeFromHeaders(
            new Headers(['Set-Cookie' => 'ip=blocked; Domain=127.0.0.1; Path=/']),
            '127.0.0.1'
        );

        self::assertNull($jar->headerFor('127.0.0.1', '/', false));
    }
}
