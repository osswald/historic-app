<?php

declare(strict_types=1);

namespace App\Security\Authentik;

use App\Security\MemberUser;

interface AuthentikLogin
{
    public function isConfigured(): bool;

    public function authorizeUrl(string $redirectUri, string $state): string;

    public function authenticate(#[\SensitiveParameter] string $code, string $redirectUri): MemberUser;

    public function logoutUrl(string $returnTo): string;
}
