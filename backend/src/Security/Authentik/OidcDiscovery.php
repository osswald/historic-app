<?php

declare(strict_types=1);

namespace App\Security\Authentik;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OidcDiscovery
{
    public function __construct(
        private AuthentikTenant $tenant,
        private HttpClientInterface $http,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    /**
     * @return array{
     *     issuer: string,
     *     authorization_endpoint: string,
     *     token_endpoint: string,
     *     jwks_uri: string,
     *     end_session_endpoint: string,
     *     algorithms: list<string>
     * }
     */
    public function document(): array
    {
        $issuer = $this->tenant->issuer();
        if ($issuer === '') {
            throw new AuthentikLoginException('Die Anmeldung ist noch nicht eingerichtet.');
        }
        if ($this->environment === 'test') {
            return $this->fallback($issuer);
        }

        $cacheKey = 'authentik_oidc_'.hash('sha256', $issuer);
        $item = $this->cache->getItem($cacheKey);
        if ($item->isHit()) {
            $cached = $item->get();
            if (is_array($cached) && isset($cached['authorization_endpoint'], $cached['token_endpoint'], $cached['jwks_uri'])) {
                /** @var array{issuer: string, authorization_endpoint: string, token_endpoint: string, jwks_uri: string, end_session_endpoint: string, algorithms: list<string>} $cached */
                return $cached;
            }
        }

        try {
            $response = $this->http->request('GET', $this->tenant->discoveryUrl(), [
                'timeout' => 10,
                'max_duration' => 15,
                'max_redirects' => 0,
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new AuthentikLoginException('Die Anmeldung hat nicht geklappt.');
            }
            $data = $response->toArray(false);
        } catch (AuthentikLoginException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new AuthentikLoginException('Die Anmeldung hat nicht geklappt.');
        }

        $document = $this->normalize($issuer, $data);
        $item->set($document);
        $item->expiresAfter(3600);
        $this->cache->save($item);

        return $document;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{
     *     issuer: string,
     *     authorization_endpoint: string,
     *     token_endpoint: string,
     *     jwks_uri: string,
     *     end_session_endpoint: string,
     *     algorithms: list<string>
     * }
     */
    private function normalize(string $issuer, array $data): array
    {
        $discovered = isset($data['issuer']) && is_string($data['issuer']) ? rtrim($data['issuer'], '/').'/' : '';
        if ($discovered !== $issuer) {
            throw new AuthentikLoginException('Die Anmeldung hat nicht geklappt.');
        }

        $fallback = $this->fallback($issuer);
        $authorization = $this->httpsUrl($data['authorization_endpoint'] ?? null) ?? $fallback['authorization_endpoint'];
        $token = $this->httpsUrl($data['token_endpoint'] ?? null) ?? $fallback['token_endpoint'];
        $jwks = $this->httpsUrl($data['jwks_uri'] ?? null) ?? $fallback['jwks_uri'];
        $logout = $this->httpsUrl($data['end_session_endpoint'] ?? null) ?? $fallback['end_session_endpoint'];

        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $authorization,
            'token_endpoint' => $token,
            'jwks_uri' => $jwks,
            'end_session_endpoint' => $logout,
            'algorithms' => $this->algorithms($data['id_token_signing_alg_values_supported'] ?? null),
        ];
    }

    /**
     * @return array{
     *     issuer: string,
     *     authorization_endpoint: string,
     *     token_endpoint: string,
     *     jwks_uri: string,
     *     end_session_endpoint: string,
     *     algorithms: list<string>
     * }
     */
    private function fallback(string $issuer): array
    {
        $parts = parse_url($issuer);
        $scheme = is_array($parts) ? (string) ($parts['scheme'] ?? 'https') : 'https';
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        $port = is_array($parts) && isset($parts['port']) ? ':'.$parts['port'] : '';
        $origin = $scheme.'://'.$host.$port;

        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $origin.'/application/o/authorize/',
            'token_endpoint' => $origin.'/application/o/token/',
            'jwks_uri' => $issuer.'jwks/',
            'end_session_endpoint' => $issuer.'end-session/',
            'algorithms' => ['RS256'],
        ];
    }

    /** @return list<string> */
    private function algorithms(mixed $supported): array
    {
        $algorithms = [];
        if (is_array($supported)) {
            foreach ($supported as $algorithm) {
                if (!is_string($algorithm)) {
                    continue;
                }
                $algorithm = trim($algorithm);
                if ($algorithm === '' || strcasecmp($algorithm, 'none') === 0) {
                    continue;
                }
                $algorithms[] = $algorithm;
            }
        }

        return $algorithms !== [] ? array_values(array_unique($algorithms)) : ['RS256'];
    }

    private function httpsUrl(mixed $url): ?string
    {
        if (!is_string($url) || $url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !is_string($parts['host'] ?? null) || $parts['host'] === '') {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }
}
