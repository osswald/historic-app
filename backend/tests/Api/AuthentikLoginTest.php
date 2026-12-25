<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Security\Authentik\AuthentikLogin;
use App\Security\Authentik\AuthentikLoginException;
use App\Security\Authentik\HttpAuthentikLogin;
use App\Security\MemberUser;
use App\Tests\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Cookie;

final class AuthentikLoginTest extends ApiTestCase
{
    private const HOME = 'http://127.0.0.1:5173/';

    protected function tearDown(): void
    {
        $this->clearAuthentik();
        parent::tearDown();
    }

    public function testLoginIsRefusedWhenAuthentikIsNotConfigured(): void
    {
        $client = $this->browser();
        $client->request('GET', '/api/v1/auth/login');

        self::assertResponseRedirects('http://localhost/?anmeldung=nicht-bereit');
    }

    public function testLoginRedirectsToTheAuthorizeEndpoint(): void
    {
        $this->configureAuthentik();
        $client = $this->browser();
        $client->request('GET', '/api/v1/auth/login', server: $this->browserServer());

        self::assertResponseStatusCodeSame(302);
        $location = (string) $client->getResponse()->headers->get('Location');
        $parts = parse_url($location);
        parse_str((string) ($parts['query'] ?? ''), $query);

        self::assertSame('login.example.test', $parts['host'] ?? null);
        self::assertSame('/application/o/authorize/', $parts['path'] ?? null);
        self::assertSame('code', $query['response_type'] ?? null);
        self::assertSame('openid profile email', $query['scope'] ?? null);
        self::assertArrayNotHasKey('audience', $query);
        self::assertSame('http://127.0.0.1:5173/api/v1/auth/callback', $query['redirect_uri'] ?? null);
        self::assertSame('test-client', $query['client_id'] ?? null);
        self::assertArrayNotHasKey('client_secret', $query);
        self::assertSame(64, strlen((string) ($query['state'] ?? '')));

        $cookie = $this->sessionCookie($client);
        self::assertNotNull($cookie);
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_LAX, strtolower((string) $cookie->getSameSite()));
        self::assertSame('/', $cookie->getPath());
        self::assertFalse($cookie->isSecure());

        $client->request('GET', '/api/v1/auth/login', server: ['HTTP_HOST' => 'app.historic-winterthur.ch']);
        $production = parse_url((string) $client->getResponse()->headers->get('Location'));
        parse_str((string) ($production['query'] ?? ''), $productionQuery);
        self::assertSame('https://app.historic-winterthur.ch/api/v1/auth/callback', $productionQuery['redirect_uri'] ?? null);
    }

    public function testCallbackWithoutStateDoesNotSignIn(): void
    {
        $this->configureAuthentik();
        $client = $this->browser();
        $client->request('GET', '/api/v1/auth/callback?code=abc&state=nope', server: $this->browserServer());

        self::assertResponseRedirects(self::HOME.'?anmeldung=fehlgeschlagen');
        $client->request('GET', '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testCallbackSessionSignsInAndKeepsTheDemoToken(): void
    {
        $client = $this->signIn(new MemberUser('authentik|vera', 'Vera Verein', ['Mitglieder']));

        $client->request('GET', '/api/v1/me');
        self::assertResponseIsSuccessful();
        $profile = $this->jsonBody($client);
        self::assertSame('Vera Verein', $profile['displayName']);
        self::assertSame(['Mitglieder'], $profile['groups']);
        self::assertFalse($profile['canOrganize']);
        self::assertArrayNotHasKey('picture', $profile);

        $client->request('POST', '/api/v1/events', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer dev']);
        self::assertResponseIsSuccessful();
        self::assertSame('Demo Mitglied', $this->jsonBody($client)['displayName']);
    }

    public function testCallbackSessionReturnsThePictureUrl(): void
    {
        $client = $this->signIn(new MemberUser(
            'authentik|vera',
            'Vera Verein',
            ['Mitglieder'],
            'https://cdn.example.test/vera.jpg',
        ));

        $client->request('GET', '/api/v1/me');
        self::assertResponseIsSuccessful();
        self::assertSame('https://cdn.example.test/vera.jpg', $this->jsonBody($client)['picture']);

        $client->request('GET', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer dev']);
        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('picture', $this->jsonBody($client));
    }

    public function testOrganizerSessionUsesTheSameRoleCheck(): void
    {
        $client = $this->signIn(new MemberUser('authentik|board', 'Vorstandsperson', ['Vorstand']));

        $client->request('GET', '/api/v1/me');
        self::assertTrue($this->jsonBody($client)['canOrganize']);

        $client->request('POST', '/api/v1/events', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(422);
    }

    public function testLogoutClearsTheSessionAndRedirectsToAuthentik(): void
    {
        $client = $this->signIn(new MemberUser('authentik|vera', 'Vera Verein', ['Mitglieder']));
        $client->request('POST', '/api/v1/auth/logout', server: $this->browserServer());

        self::assertResponseStatusCodeSame(303);
        $location = (string) $client->getResponse()->headers->get('Location');
        $parts = parse_url($location);
        parse_str((string) ($parts['query'] ?? ''), $query);
        self::assertSame('login.example.test', $parts['host'] ?? null);
        self::assertSame('/application/o/app/end-session/', $parts['path'] ?? null);
        self::assertSame(self::HOME, $query['post_logout_redirect_uri'] ?? null);
        self::assertSame('test-client', $query['client_id'] ?? null);
        self::assertArrayNotHasKey('client_secret', $query);

        $client->request('GET', '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    private function signIn(MemberUser $member): KernelBrowser
    {
        $this->configureAuthentik();
        $client = $this->browser();
        $client->disableReboot();
        self::getContainer()->set(HttpAuthentikLogin::class, new FixedAuthentikLogin($member));
        $client->request('GET', '/api/v1/auth/login', server: $this->browserServer());
        $location = (string) $client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $client->request('GET', '/api/v1/auth/callback?code=ok&state='.rawurlencode((string) ($query['state'] ?? '')), server: $this->browserServer());
        self::assertResponseRedirects(self::HOME);

        return $client;
    }

    /** @return array<string, string> */
    private function browserServer(): array
    {
        return [
            'HTTP_HOST' => '127.0.0.1:5173',
        ];
    }

    private function sessionCookie(KernelBrowser $client): ?Cookie
    {
        foreach ($client->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'historic_session') {
                return $cookie;
            }
        }

        return null;
    }

    private function configureAuthentik(): void
    {
        $values = [
            'AUTHENTIK_ISSUER' => 'https://login.example.test/application/o/app/',
            'AUTHENTIK_CLIENT_ID' => 'test-client',
            'AUTHENTIK_CLIENT_SECRET' => 'test-secret',
            'AUTHENTIK_SCOPES' => 'openid profile email',
            'AUTHENTIK_GROUPS_CLAIM' => 'groups',
            'AUTHENTIK_CLUBS_CLAIM' => 'clubs',
            'AUTHENTIK_SPOND_ID_CLAIM' => 'spond_id',
            'AUTHENTIK_EMAIL_CLAIM' => 'email',
            'AUTHENTIK_PICTURE_CLAIM' => 'picture',
        ];
        foreach ($values as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
            putenv($key.'='.$value);
        }
    }

    private function clearAuthentik(): void
    {
        foreach ([
            'AUTHENTIK_ISSUER',
            'AUTHENTIK_CLIENT_ID',
            'AUTHENTIK_CLIENT_SECRET',
            'AUTHENTIK_REDIRECT_URI',
            'AUTHENTIK_REDIRECT_URI_PROD',
            'AUTHENTIK_SCOPES',
            'AUTHENTIK_GROUPS_CLAIM',
            'AUTHENTIK_CLUBS_CLAIM',
            'AUTHENTIK_SPOND_ID_CLAIM',
            'AUTHENTIK_EMAIL_CLAIM',
            'AUTHENTIK_PICTURE_CLAIM',
        ] as $key) {
            $_ENV[$key] = $_SERVER[$key] = '';
            putenv($key.'=');
        }
    }
}

final class FixedAuthentikLogin implements AuthentikLogin
{
    public function __construct(private MemberUser $member)
    {
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function authorizeUrl(string $redirectUri, string $state): string
    {
        return 'https://login.example.test/application/o/authorize/?'.http_build_query([
            'response_type' => 'code',
            'client_id' => 'test-client',
            'redirect_uri' => $redirectUri,
            'scope' => 'openid profile email',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function authenticate(string $code, string $redirectUri): MemberUser
    {
        if ($code !== 'ok') {
            throw new AuthentikLoginException('Die Anmeldung hat nicht geklappt.');
        }

        return $this->member;
    }

    public function logoutUrl(string $returnTo): string
    {
        return 'https://login.example.test/application/o/app/end-session/?'.http_build_query([
            'client_id' => 'test-client',
            'post_logout_redirect_uri' => $returnTo,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
