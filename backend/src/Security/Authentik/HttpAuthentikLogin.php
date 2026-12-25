<?php

declare(strict_types=1);

namespace App\Security\Authentik;

use App\Security\MemberUser;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class HttpAuthentikLogin implements AuthentikLogin
{
    public function __construct(
        private AuthentikTenant $tenant,
        private AuthentikTokenReader $tokens,
        private OidcDiscovery $discovery,
        private HttpClientInterface $http,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->tenant->configured();
    }

    public function authorizeUrl(string $redirectUri, string $state): string
    {
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->tenant->clientId(),
            'redirect_uri' => $redirectUri,
            'scope' => $this->tenant->scopes(),
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        return $this->discovery->document()['authorization_endpoint'].'?'.$query;
    }

    public function authenticate(#[\SensitiveParameter] string $code, string $redirectUri): MemberUser
    {
        if (!$this->isConfigured()) {
            throw new AuthentikLoginException('Die Anmeldung ist noch nicht eingerichtet.');
        }

        try {
            $response = $this->http->request('POST', $this->discovery->document()['token_endpoint'], [
                'body' => [
                    'grant_type' => 'authorization_code',
                    'client_id' => $this->tenant->clientId(),
                    'client_secret' => $this->tenant->clientSecret(),
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                ],
                'timeout' => 10,
                'max_duration' => 15,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
        } catch (AuthentikLoginException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new AuthentikLoginException('Die Anmeldung hat nicht geklappt.');
        }
        if ($status !== 200) {
            throw new AuthentikLoginException('Die Anmeldung hat nicht geklappt.');
        }

        try {
            $data = $response->toArray(false);
        } catch (\Throwable) {
            throw new AuthentikLoginException('Die Anmeldung hat nicht geklappt.');
        }

        $id = $data['id_token'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new AuthentikLoginException('Die Anmeldung hat nicht geklappt.');
        }

        try {
            return $this->tokens->memberFromIdToken($id);
        } catch (AuthentikTokenException) {
            throw new AuthentikLoginException('Die Anmeldung hat nicht geklappt.');
        }
    }

    public function logoutUrl(string $returnTo): string
    {
        $query = http_build_query([
            'client_id' => $this->tenant->clientId(),
            'post_logout_redirect_uri' => $returnTo,
        ], '', '&', PHP_QUERY_RFC3986);

        try {
            $endpoint = $this->discovery->document()['end_session_endpoint'];
        } catch (AuthentikLoginException) {
            return $returnTo;
        }

        return $endpoint.'?'.$query;
    }
}
