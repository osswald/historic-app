<?php

declare(strict_types=1);

namespace App\Security\Authentik;

use App\Security\MemberUser;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

final class AuthentikClaims
{
    /**
     * @param Key|\ArrayAccess<string, Key> $keys
     * @param list<string> $algorithms
     */
    public function decode(string $jwt, Key|\ArrayAccess $keys, string $issuer, string $audience, array $algorithms = ['RS256']): \stdClass
    {
        try {
            $parts = explode('.', $jwt);
            if (count($parts) !== 3) {
                throw new AuthentikTokenException('Token ungültig.');
            }
            $header = JWT::jsonDecode(JWT::urlsafeB64Decode($parts[0]));
            $algorithm = is_object($header) ? ($header->alg ?? null) : null;
            if (!is_string($algorithm) || $algorithm === '' || strcasecmp($algorithm, 'none') === 0 || !in_array($algorithm, $algorithms, true)) {
                throw new AuthentikTokenException($this->algorithmMessage($algorithms));
            }
            JWT::$leeway = 60;
            $decoded = JWT::decode($jwt, $keys);
        } catch (AuthentikTokenException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new AuthentikTokenException('Token ungültig.');
        }

        if (($decoded->iss ?? null) !== $issuer) {
            throw new AuthentikTokenException('Aussteller ungültig.');
        }
        $audiences = $decoded->aud ?? null;
        $audiences = is_array($audiences) ? $audiences : [$audiences];
        if (!in_array($audience, $audiences, true)) {
            throw new AuthentikTokenException('Zielgruppe ungültig.');
        }

        return $decoded;
    }

    public function member(
        \stdClass $id,
        string $groupsClaim,
        string $clubsClaim,
        string $spondIdClaim,
        string $emailClaim,
        string $pictureClaim,
    ): MemberUser {
        $sub = trim((string) ($id->sub ?? ''));
        if ($sub === '') {
            throw new AuthentikTokenException('Token ohne Benutzer.');
        }

        return new MemberUser(
            $sub,
            $this->name($id, $sub),
            $this->groups($id, $groupsClaim),
            $this->picture($id, $pictureClaim),
            $this->clubs($id, $clubsClaim),
            $this->spondId($id, $spondIdClaim),
            $this->email($id, $emailClaim),
        );
    }

    /** @param list<string> $algorithms */
    private function algorithmMessage(array $algorithms): string
    {
        if ($algorithms === ['RS256']) {
            return 'Nur RS256-Token sind erlaubt.';
        }

        return 'Token-Algorithmus ungültig.';
    }

    private function email(\stdClass $id, string $claim): ?string
    {
        $email = MemberUser::normalizeEmail($this->claim($id, $claim));
        if ($email !== null) {
            return $email;
        }

        return MemberUser::normalizeEmail($id->email ?? null);
    }

    private function spondId(\stdClass $id, string $claim): ?string
    {
        return MemberUser::normalizeSpondId($this->claim($id, $claim));
    }

    /** @return list<string> */
    private function clubs(\stdClass $id, string $claim): array
    {
        $value = $this->claim($id, $claim);
        if (is_string($value)) {
            $value = [$value];
        }
        if (!is_array($value)) {
            return [];
        }

        return MemberUser::normalizeClubs($value);
    }

    /** @return list<string> */
    private function groups(\stdClass $id, string $groupsClaim): array
    {
        $claim = $groupsClaim !== '' ? $this->claim($id, $groupsClaim) : null;
        $groups = $claim ?? ($id->groups ?? []);
        if (is_string($groups)) {
            $groups = [$groups];
        }
        if (!is_array($groups)) {
            return [];
        }

        $names = [];
        foreach ($groups as $group) {
            if (!is_string($group)) {
                continue;
            }
            $group = trim($group);
            if ($group !== '') {
                $names[] = $group;
            }
        }

        return array_values(array_unique($names));
    }

    private function picture(\stdClass $id, string $claim): ?string
    {
        $url = MemberUser::normalizePicture($this->claim($id, $claim));
        if ($url !== null) {
            return $url;
        }

        return MemberUser::normalizePicture($id->picture ?? null);
    }

    private function name(\stdClass $id, string $sub): string
    {
        foreach (['name', 'preferred_username', 'nickname', 'email'] as $claim) {
            $value = trim((string) ($id->{$claim} ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return $sub;
    }

    private function claim(\stdClass $token, string $name): mixed
    {
        if ($name === '') {
            return null;
        }

        return $token->{$name} ?? null;
    }
}
