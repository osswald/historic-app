<?php

declare(strict_types=1);

namespace App\Security\Authentik;

use Firebase\JWT\CachedKeySet;
use Firebase\JWT\Key;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\Psr18Client;

final class TenantJwks implements SigningKeys
{
    public function __construct(
        private AuthentikTenant $tenant,
        private OidcDiscovery $discovery,
        private Psr18Client $http,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    public function keys(): Key|\ArrayAccess
    {
        $jwks = $this->discovery->document()['jwks_uri'];
        if ($jwks === '' || $this->tenant->issuer() === '') {
            throw new AuthentikTokenException('Token ungültig.');
        }

        return new CachedKeySet(
            $jwks,
            $this->http,
            $this->http,
            $this->cache,
            3600,
            true,
            $this->algorithms()[0] ?? 'RS256',
        );
    }

    public function algorithms(): array
    {
        try {
            return $this->discovery->document()['algorithms'];
        } catch (AuthentikLoginException) {
            return ['RS256'];
        }
    }
}
