<?php

declare(strict_types=1);

namespace App\Security\Authentik;

use Firebase\JWT\Key;

interface SigningKeys
{
    /** @return Key|\ArrayAccess<string, Key> */
    public function keys(): Key|\ArrayAccess;

    /** @return list<string> */
    public function algorithms(): array;
}
