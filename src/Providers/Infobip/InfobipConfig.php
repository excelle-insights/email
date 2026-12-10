<?php

declare(strict_types=1);

namespace ExcelleInsights\Email\Providers\Infobip;

final class InfobipConfig
{
    public function __construct(
        public readonly string $apiKey = '',
        public readonly string $baseUrl = '',
        public readonly bool $tracking = true,
        public readonly bool $clickTracking = true,
        public readonly bool $openTracking = true,
        public readonly ?string $fromEmail = null,
        public readonly ?string $fromName = null,
        public readonly ?string $replyTo = null,
    ) {
    }

    /**
     * @param array<string, mixed> $credentials
     */
    public static function fromArray(array $credentials): self
    {
        return new self(
            apiKey: (string) ($credentials['api_key'] ?? $credentials['key'] ?? ''),
            baseUrl: self::optionalString($credentials['base_url'] ?? null) ?? '',
            tracking: array_key_exists('tracking', $credentials) ? (bool) $credentials['tracking'] : true,
            clickTracking: array_key_exists('click_tracking', $credentials) ? (bool) $credentials['click_tracking'] : true,
            openTracking: array_key_exists('open_tracking', $credentials) ? (bool) $credentials['open_tracking'] : true,
            fromEmail: self::optionalString($credentials['from_email'] ?? null),
            fromName: self::optionalString($credentials['from_name'] ?? null),
            replyTo: self::optionalString($credentials['reply_to'] ?? null),
        );
    }

    public function sendUrl(): string
    {
        return rtrim($this->baseUrl, '/') . '/email/3/send';
    }

    public function validate(): void
    {
        if ($this->apiKey === '' || $this->baseUrl === '') {
            throw new \RuntimeException('Infobip credentials are not configured');
        }
    }

    public function authorizationHeader(): string
    {
        return 'App ' . $this->apiKey;
    }

    /**
     * @return array<int, string>
     */
    public function secrets(): array
    {
        return $this->apiKey === '' ? [] : [$this->apiKey];
    }

    private static function optionalString(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
