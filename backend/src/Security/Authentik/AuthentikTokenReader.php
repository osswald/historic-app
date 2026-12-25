<?php

declare(strict_types=1);

namespace App\Security\Authentik;

use App\Security\MemberUser;

final class AuthentikTokenReader
{
    public function __construct(
        private AuthentikTenant $tenant,
        private SigningKeys $keys,
        private AuthentikClaims $claims,
    ) {
    }

    public function memberFromTokens(#[\SensitiveParameter] string $accessToken, #[\SensitiveParameter] ?string $idToken = null): MemberUser
    {
        if ($idToken !== null && $idToken !== '') {
            return $this->memberFromIdToken($idToken);
        }

        return $this->memberFromIdToken($accessToken);
    }

    public function memberFromIdToken(#[\SensitiveParameter] string $idToken): MemberUser
    {
        $id = $this->claims->decode(
            $idToken,
            $this->keys->keys(),
            $this->tenant->issuer(),
            $this->tenant->clientId(),
            $this->keys->algorithms(),
        );

        return $this->claims->member(
            $id,
            $this->tenant->groupsClaim(),
            $this->tenant->clubsClaim(),
            $this->tenant->spondIdClaim(),
            $this->tenant->emailClaim(),
            $this->tenant->pictureClaim(),
        );
    }
}
