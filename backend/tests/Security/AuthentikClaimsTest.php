<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Authentik\AuthentikClaims;
use App\Security\Authentik\AuthentikTokenException;
use PHPUnit\Framework\TestCase;

final class AuthentikClaimsTest extends TestCase
{
    use SignsAuth0Tokens;

    private const ISSUER = 'https://login.example.test/application/o/app/';
    private const CLIENT = 'test-client';
    private const GROUPS = 'groups';
    private const CLUBS = 'clubs';
    private const SPOND = 'spond_id';
    private const EMAIL = 'email';
    private const PICTURE = 'picture';

    private AuthentikClaims $claims;

    protected function setUp(): void
    {
        $this->claims = new AuthentikClaims();
    }

    public function testIdTokenGroupsAndNameBecomeTheMember(): void
    {
        $id = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
            self::GROUPS => ['Vorstand', 'Mitglieder'],
        ]);

        $member = $this->member($id);

        self::assertSame('authentik|42', $member->getUserIdentifier());
        self::assertSame('Vera Verein', $member->displayName());
        self::assertNull($member->email());
        self::assertSame(['Vorstand', 'Mitglieder'], $member->groups());
        self::assertTrue($member->isOrganizer());
        self::assertFalse($member->isAdmin());
    }

    public function testIdTokenEmailIsKeptApartFromTheSubject(): void
    {
        $id = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
            'email' => 'vera@example.test',
        ]);

        $member = $this->member($id);

        self::assertSame('authentik|42', $member->getUserIdentifier());
        self::assertSame('vera@example.test', $member->email());
        self::assertArrayNotHasKey('email', $member->profile());
    }

    public function testCustomClaimNamesAreReadFromTheIdToken(): void
    {
        $id = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
            'hw_groups' => ['Fahrtenplanung'],
            'hw_clubs' => ['historic', 'supporter', 'unbekannt'],
            'hw_spond' => ' member-1 ',
            'hw_mail' => 'vera@example.test',
            'hw_picture' => 'https://cdn.example.test/vera.jpg',
        ]);

        $claims = $this->claims->decode($id, self::$publicKey, self::ISSUER, self::CLIENT);
        $member = $this->claims->member($claims, 'hw_groups', 'hw_clubs', 'hw_spond', 'hw_mail', 'hw_picture');

        self::assertSame(['Fahrtenplanung'], $member->groups());
        self::assertTrue($member->canPlanRides());
        self::assertSame(['historic', 'supporter'], array_map(static fn ($club) => $club->value, $member->clubs()));
        self::assertSame('member-1', $member->spondId());
        self::assertSame('vera@example.test', $member->email());
        self::assertSame('https://cdn.example.test/vera.jpg', $member->picture());
    }

    public function testOidcPictureIsKeptWhenItIsHttps(): void
    {
        $id = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
            'picture' => 'https://cdn.example.test/vera.jpg',
        ]);

        self::assertSame('https://cdn.example.test/vera.jpg', $this->member($id)->picture());
    }

    public function testHttpPictureIsRejected(): void
    {
        $id = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
            'picture' => 'http://cdn.example.test/vera.jpg',
        ]);

        self::assertNull($this->member($id)->picture());
    }

    public function testClubsComeFromTheIdToken(): void
    {
        $id = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
            self::CLUBS => ['historic', 'supporter', 'unbekannt'],
        ]);

        $member = $this->member($id);

        self::assertSame(['historic', 'supporter'], array_map(static fn ($club) => $club->value, $member->clubs()));
    }

    public function testSpondIdComesFromTheIdToken(): void
    {
        $id = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
            self::SPOND => ' from-id ',
        ]);

        self::assertSame('from-id', $this->member($id)->spondId());
    }

    public function testMissingOrEmptySpondIdStaysUnset(): void
    {
        $id = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
        ]);
        self::assertNull($this->member($id)->spondId());

        $blank = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
            self::SPOND => '   ',
        ]);
        self::assertNull($this->member($blank)->spondId());

        $number = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
            self::SPOND => 42,
        ]);
        self::assertNull($this->member($number)->spondId());
    }

    public function testMissingClubClaimSeesNoClubs(): void
    {
        $id = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
        ]);

        $member = $this->member($id);

        self::assertSame([], $member->clubs());
        self::assertSame([], $member->profile()['clubs']);
    }

    public function testAdminGroupKeepsTheExistingRoleMapping(): void
    {
        $id = $this->token([
            'aud' => [self::CLIENT, 'another-audience'],
            'sub' => 'authentik|admin',
            'name' => 'Admin',
            self::GROUPS => 'admin',
        ]);

        $member = $this->member($id);

        self::assertEqualsCanonicalizing(['ROLE_USER', 'ROLE_ADMIN', 'ROLE_ORGANIZER'], $member->getRoles());
    }

    public function testRejectedTokensDoNotBecomeMembers(): void
    {
        $cases = [
            'Zielgruppe ungültig.' => $this->token([
                'aud' => 'https://example.test/other',
                'sub' => 'authentik|42',
            ]),
            'Aussteller ungültig.' => $this->token([
                'iss' => 'https://other.example.test/',
                'aud' => self::CLIENT,
                'sub' => 'authentik|42',
            ]),
            'Token ungültig.' => $this->token([
                'aud' => self::CLIENT,
                'sub' => 'authentik|42',
                'exp' => time() - 120,
            ]),
            'Nur RS256-Token sind erlaubt.' => $this->unsigned('HS256'),
            'alg none' => $this->unsigned('none'),
        ];

        foreach ($cases as $message => $jwt) {
            try {
                $this->claims->decode($jwt, self::$publicKey, self::ISSUER, self::CLIENT);
                self::fail('Token should have been rejected.');
            } catch (AuthentikTokenException $exception) {
                $expected = $message === 'alg none' ? 'Nur RS256-Token sind erlaubt.' : $message;
                self::assertSame($expected, $exception->getMessage());
            }
        }

        try {
            $this->claims->decode($this->badSignature(), self::$publicKey, self::ISSUER, self::CLIENT);
            self::fail('A bad signature should have been rejected.');
        } catch (AuthentikTokenException $exception) {
            self::assertSame('Token ungültig.', $exception->getMessage());
        }
    }

    public function testDiscoveryAlgorithmIsAcceptedWhenListed(): void
    {
        $id = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'name' => 'Vera Verein',
        ]);

        $decoded = $this->claims->decode($id, self::$publicKey, self::ISSUER, self::CLIENT, ['RS256', 'ES256']);

        self::assertSame('authentik|42', $decoded->sub);
    }

    private function member(string $id): \App\Security\MemberUser
    {
        $claims = $this->claims->decode($id, self::$publicKey, self::ISSUER, self::CLIENT);

        return $this->claims->member($claims, self::GROUPS, self::CLUBS, self::SPOND, self::EMAIL, self::PICTURE);
    }

    private function unsigned(string $algorithm): string
    {
        $header = $this->jsonPart(['alg' => $algorithm, 'typ' => 'JWT']);
        $body = $this->jsonPart([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
            'exp' => time() + 600,
        ]);

        return $header.'.'.$body.'.signature';
    }

    private function badSignature(): string
    {
        $jwt = $this->token([
            'aud' => self::CLIENT,
            'sub' => 'authentik|42',
        ]);
        $parts = explode('.', $jwt);
        $parts[2] = ($parts[2][0] === 'A' ? 'B' : 'A').substr($parts[2], 1);

        return implode('.', $parts);
    }

    /** @param array<string, mixed> $data */
    private function jsonPart(array $data): string
    {
        return rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }
}
