<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Authentik\AuthentikClaims;
use App\Security\Authentik\AuthentikLoginException;
use App\Security\Authentik\AuthentikTenant;
use App\Security\Authentik\AuthentikTokenReader;
use App\Security\Authentik\HttpAuthentikLogin;
use App\Security\Authentik\OidcDiscovery;
use App\Security\Authentik\SigningKeys;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpAuthentikLoginTest extends TestCase
{
    use SignsAuth0Tokens;

    public function testAuthorizeUrlCarriesTheCodeFlowAndNotTheSecret(): void
    {
        $login = $this->login(new MockHttpClient());
        $url = $login->authorizeUrl('http://127.0.0.1:5173/api/v1/auth/callback', 'abc');
        $parts = parse_url($url);
        parse_str((string) ($parts['query'] ?? ''), $query);

        self::assertSame('https', $parts['scheme'] ?? null);
        self::assertSame('login.example.test', $parts['host'] ?? null);
        self::assertSame('/application/o/authorize/', $parts['path'] ?? null);
        self::assertSame('code', $query['response_type'] ?? null);
        self::assertSame('openid profile email', $query['scope'] ?? null);
        self::assertArrayNotHasKey('audience', $query);
        self::assertSame('http://127.0.0.1:5173/api/v1/auth/callback', $query['redirect_uri'] ?? null);
        self::assertSame('abc', $query['state'] ?? null);
        self::assertSame('test-client', $query['client_id'] ?? null);
        self::assertArrayNotHasKey('client_secret', $query);
        self::assertStringNotContainsString('test-secret', $url);

        $logout = parse_url($login->logoutUrl('http://127.0.0.1:5173/'));
        parse_str((string) ($logout['query'] ?? ''), $logoutQuery);
        self::assertSame('/application/o/app/end-session/', $logout['path'] ?? null);
        self::assertSame('http://127.0.0.1:5173/', $logoutQuery['post_logout_redirect_uri'] ?? null);
        self::assertArrayNotHasKey('client_secret', $logoutQuery);
        self::assertArrayNotHasKey('audience', $logoutQuery);
    }

    public function testCodeExchangeReadsTheIdToken(): void
    {
        $id = $this->token([
            'aud' => 'test-client',
            'sub' => 'authentik|42',
            'name' => 'Technik Team',
            'picture' => 'https://cdn.example.test/technik.jpg',
            'groups' => ['Technische Kommission', 'Mitglieder'],
            'clubs' => ['historic'],
            'spond_id' => 'member-1',
            'email' => 'technik@example.test',
        ]);
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($id): MockResponse {
            self::assertSame('POST', $method);
            $parts = parse_url($url);
            self::assertSame('login.example.test', $parts['host'] ?? null);
            self::assertSame('/application/o/token/', $parts['path'] ?? null);
            self::assertSame('', (string) ($parts['query'] ?? ''));
            $body = $options['body'] ?? null;
            if (is_string($body)) {
                parse_str($body, $parsed);
            } else {
                $parsed = $body;
            }
            self::assertIsArray($parsed);
            self::assertSame('authorization_code', $parsed['grant_type'] ?? null);
            self::assertSame('the-code', $parsed['code'] ?? null);
            self::assertSame('http://127.0.0.1:5173/api/v1/auth/callback', $parsed['redirect_uri'] ?? null);
            self::assertArrayHasKey('client_secret', $parsed);
            self::assertArrayNotHasKey('audience', $parsed);
            self::assertSame(0, $options['max_redirects'] ?? null);

            return new MockResponse(json_encode([
                'access_token' => 'opaque-access-token',
                'id_token' => $id,
                'token_type' => 'Bearer',
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]);
        });

        $member = $this->login($http)->authenticate('the-code', 'http://127.0.0.1:5173/api/v1/auth/callback');

        self::assertSame('Technik Team', $member->displayName());
        self::assertSame(['Technische Kommission', 'Mitglieder'], $member->groups());
        self::assertSame('https://cdn.example.test/technik.jpg', $member->picture());
        self::assertSame(['historic'], array_map(static fn ($club) => $club->value, $member->clubs()));
        self::assertSame('member-1', $member->spondId());
        self::assertSame('technik@example.test', $member->email());
        self::assertTrue($member->isFleet());
        self::assertFalse($member->isOrganizer());
    }

    public function testMissingIdTokenIsRejected(): void
    {
        $http = new MockHttpClient(new MockResponse(json_encode([
            'access_token' => 'opaque-userinfo-token',
            'token_type' => 'Bearer',
        ], JSON_THROW_ON_ERROR), ['http_code' => 200]));

        $this->expectException(AuthentikLoginException::class);
        $this->login($http)->authenticate('the-code', 'http://127.0.0.1:5173/api/v1/auth/callback');
    }

    public function testTokenEndpointErrorsStayGeneric(): void
    {
        $http = new MockHttpClient(new MockResponse('{"error":"leak-marker"}', ['http_code' => 401]));

        try {
            $this->login($http)->authenticate('the-code', 'http://127.0.0.1:5173/api/v1/auth/callback');
            self::fail('Expected the exchange to fail.');
        } catch (AuthentikLoginException $exception) {
            self::assertSame('Die Anmeldung hat nicht geklappt.', $exception->getMessage());
            self::assertStringNotContainsString('leak-marker', $exception->getMessage());
        }
    }

    public function testLocalTenantReadsAnbindungenWhenEnvironmentIsEmpty(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'authentik');
        self::assertNotFalse($file);
        file_put_contents($file, implode("\n", [
            'AUTHENTIK_ISSUER=https://login.example.test/application/o/app/',
            'AUTHENTIK_CLIENT_ID=file-client',
            'AUTHENTIK_CLIENT_SECRET=file-secret',
            'AUTHENTIK_SCOPES=openid profile email',
            'AUTHENTIK_GROUPS_CLAIM=groups',
            'AUTHENTIK_CLUBS_CLAIM=clubs',
            'AUTHENTIK_SPOND_ID_CLAIM=spond_id',
            'AUTHENTIK_EMAIL_CLAIM=email',
            'AUTHENTIK_PICTURE_CLAIM=picture',
        ]));

        try {
            $tenant = new AuthentikTenant('dev', $file, '', '', '', '', '', '', '', '', '', '', '');
            self::assertTrue($tenant->configured());
            self::assertSame('https://login.example.test/application/o/app/', $tenant->issuer());
            self::assertSame('file-client', $tenant->clientId());
            self::assertSame('groups', $tenant->groupsClaim());
            self::assertSame('clubs', $tenant->clubsClaim());
            self::assertSame('spond_id', $tenant->spondIdClaim());
        } finally {
            unlink($file);
        }
    }

    private function login(MockHttpClient $http): HttpAuthentikLogin
    {
        $tenant = new AuthentikTenant(
            'test',
            sys_get_temp_dir().'/missing-anbindungen.env',
            'https://login.example.test/application/o/app/',
            'test-client',
            'test-secret',
            'http://127.0.0.1:5173/api/v1/auth/callback',
            'https://app.historic-winterthur.ch/api/v1/auth/callback',
            'openid profile email',
            'groups',
            'clubs',
            'spond_id',
            'email',
            'picture',
        );
        $keys = new class(self::$publicKey) implements SigningKeys {
            public function __construct(private Key $key)
            {
            }

            public function keys(): Key|\ArrayAccess
            {
                return $this->key;
            }

            public function algorithms(): array
            {
                return ['RS256'];
            }
        };
        $discovery = new OidcDiscovery($tenant, $http, new ArrayAdapter(), 'test');

        return new HttpAuthentikLogin($tenant, new AuthentikTokenReader($tenant, $keys, new AuthentikClaims()), $discovery, $http);
    }
}
