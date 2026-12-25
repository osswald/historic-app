<?php

declare(strict_types=1);

namespace App\Security\Authentik;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class AuthentikTenant
{
    private const KEYS = [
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
    ];

    /** @var array<string, string>|null */
    private ?array $fileValues = null;

    public function __construct(
        #[Autowire('%kernel.environment%')]
        private string $environment,
        #[Autowire('%kernel.project_dir%/../.local/anbindungen.env')]
        private string $filePath,
        #[Autowire('%env(default::AUTHENTIK_ISSUER)%')]
        private ?string $issuer,
        #[Autowire('%env(default::AUTHENTIK_CLIENT_ID)%')]
        private ?string $clientId,
        #[Autowire('%env(default::AUTHENTIK_CLIENT_SECRET)%')]
        #[\SensitiveParameter]
        private ?string $clientSecret,
        #[Autowire('%env(default::AUTHENTIK_REDIRECT_URI)%')]
        private ?string $redirectUri,
        #[Autowire('%env(default::AUTHENTIK_REDIRECT_URI_PROD)%')]
        private ?string $redirectUriProd,
        #[Autowire('%env(default::AUTHENTIK_SCOPES)%')]
        private ?string $scopes,
        #[Autowire('%env(default::AUTHENTIK_GROUPS_CLAIM)%')]
        private ?string $groupsClaim,
        #[Autowire('%env(default::AUTHENTIK_CLUBS_CLAIM)%')]
        private ?string $clubsClaim,
        #[Autowire('%env(default::AUTHENTIK_SPOND_ID_CLAIM)%')]
        private ?string $spondIdClaim,
        #[Autowire('%env(default::AUTHENTIK_EMAIL_CLAIM)%')]
        private ?string $emailClaim,
        #[Autowire('%env(default::AUTHENTIK_PICTURE_CLAIM)%')]
        private ?string $pictureClaim,
    ) {
        $this->issuer = $this->issuer ?? '';
        $this->clientId = $this->clientId ?? '';
        $this->clientSecret = $this->clientSecret ?? '';
        $this->redirectUri = $this->redirectUri ?? '';
        $this->redirectUriProd = $this->redirectUriProd ?? '';
        $this->scopes = $this->scopes ?? '';
        $this->groupsClaim = $this->groupsClaim ?? '';
        $this->clubsClaim = $this->clubsClaim ?? '';
        $this->spondIdClaim = $this->spondIdClaim ?? '';
        $this->emailClaim = $this->emailClaim ?? '';
        $this->pictureClaim = $this->pictureClaim ?? '';
    }

    public function configured(): bool
    {
        return $this->issuer() !== ''
            && $this->clientId() !== ''
            && $this->clientSecret() !== '';
    }

    public function issuer(): string
    {
        $issuer = trim($this->value('AUTHENTIK_ISSUER', $this->issuer));
        if ($issuer === '') {
            return '';
        }
        $parts = parse_url($issuer);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !is_string($parts['host'] ?? null) || $parts['host'] === '') {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return '';
        }

        return rtrim($issuer, '/').'/';
    }

    public function issuerHost(): string
    {
        $host = parse_url($this->issuer(), PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    public function clientId(): string
    {
        return trim($this->value('AUTHENTIK_CLIENT_ID', $this->clientId));
    }

    public function clientSecret(): string
    {
        return $this->value('AUTHENTIK_CLIENT_SECRET', $this->clientSecret);
    }

    public function redirectUri(): string
    {
        return trim($this->value('AUTHENTIK_REDIRECT_URI', $this->redirectUri));
    }

    public function redirectUriProd(): string
    {
        return trim($this->value('AUTHENTIK_REDIRECT_URI_PROD', $this->redirectUriProd));
    }

    public function scopes(): string
    {
        $scopes = trim($this->value('AUTHENTIK_SCOPES', $this->scopes));

        return $scopes !== '' ? $scopes : 'openid profile email';
    }

    public function groupsClaim(): string
    {
        return $this->claim('AUTHENTIK_GROUPS_CLAIM', $this->groupsClaim, 'groups');
    }

    public function clubsClaim(): string
    {
        return $this->claim('AUTHENTIK_CLUBS_CLAIM', $this->clubsClaim, 'clubs');
    }

    public function spondIdClaim(): string
    {
        return $this->claim('AUTHENTIK_SPOND_ID_CLAIM', $this->spondIdClaim, 'spond_id');
    }

    public function emailClaim(): string
    {
        return $this->claim('AUTHENTIK_EMAIL_CLAIM', $this->emailClaim, 'email');
    }

    public function pictureClaim(): string
    {
        return $this->claim('AUTHENTIK_PICTURE_CLAIM', $this->pictureClaim, 'picture');
    }

    public function discoveryUrl(): string
    {
        $issuer = $this->issuer();

        return $issuer === '' ? '' : $issuer.'.well-known/openid-configuration';
    }

    private function claim(string $key, ?string $fromEnv, string $fallback): string
    {
        $value = trim($this->value($key, $fromEnv));

        return $value !== '' ? $value : $fallback;
    }

    private function value(string $key, ?string $fromEnv): string
    {
        $fromEnv = trim((string) $fromEnv);
        if ($fromEnv !== '') {
            return $fromEnv;
        }
        if ($this->environment === 'prod' || $this->environment === 'test') {
            return '';
        }

        return $this->fromFile()[$key] ?? '';
    }

    /** @return array<string, string> */
    private function fromFile(): array
    {
        if ($this->fileValues !== null) {
            return $this->fileValues;
        }
        $found = array_fill_keys(self::KEYS, '');
        if (!is_file($this->filePath) || !is_readable($this->filePath)) {
            return $this->fileValues = $found;
        }
        $contents = file_get_contents($this->filePath);
        if ($contents === false) {
            return $this->fileValues = $found;
        }
        foreach (preg_split("/\r\n|\n|\r/", $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if (str_starts_with($key, 'export ')) {
                $key = trim(substr($key, 7));
            }
            if (!array_key_exists($key, $found)) {
                continue;
            }
            $found[$key] = $this->unwrap(trim($value));
        }

        return $this->fileValues = $found;
    }

    private function unwrap(string $value): string
    {
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[0] === $value[strlen($value) - 1]) {
            return substr($value, 1, -1);
        }

        return $value;
    }
}
