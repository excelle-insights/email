<?php

declare(strict_types=1);

namespace ExcelleInsights\Email\Providers\Infobip;

use ExcelleInsights\Email\Contracts\EmailProviderInterface;
use ExcelleInsights\Email\Contracts\HttpClientInterface;
use ExcelleInsights\Email\Contracts\HttpResponse;
use ExcelleInsights\Email\Entities\EmailEvent;
use ExcelleInsights\Email\Entities\MessageStatus;
use ExcelleInsights\Email\Entities\ProviderCapabilities;
use ExcelleInsights\Email\Entities\SendRequest;
use ExcelleInsights\Email\Entities\SendResult;
use ExcelleInsights\Email\Support\AttachmentResolver;
use ExcelleInsights\Email\Support\HttpRequestLogger;

final class InfobipProvider implements EmailProviderInterface
{
    public const KEY = 'infobip';

    /**
     * @param \Closure(?int): InfobipConfig $configResolver
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly InfobipResponseMapper $mapper,
        private readonly AttachmentResolver $attachmentResolver,
        private readonly \Closure $configResolver,
        private readonly ?HttpRequestLogger $auditLogger = null,
    ) {
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getDisplayName(): string
    {
        return 'Infobip';
    }

    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            bulk: true,
            attachments: true,
            cc: true,
            bcc: true,
            tracking: true,
            webhookEvents: false,
        );
    }

    public function send(SendRequest $request): SendResult
    {
        $config = $this->resolveConfig($request->tenantId);
        $url = $config->sendUrl();
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => $config->authorizationHeader(),
        ];

        $fields = $this->fields($request, $config);
        $attachments = $this->attachmentResolver->resolve($request->attachments);

        $safeFields = $fields;
        if (isset($safeFields['html'])) {
            $safeFields['html'] = '[BODY OMITTED]';
        }
        if (isset($safeFields['text'])) {
            $safeFields['text'] = '[BODY OMITTED]';
        }

        if ($attachments === []) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $options = [
                'headers' => $headers,
                'body' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
            ];
            $auditBody = http_build_query($safeFields, '', '&', PHP_QUERY_RFC3986);
        } else {
            $multipartFields = [];
            foreach ($fields as $name => $value) {
                $multipartFields[$name] = (string) $value;
            }

            $files = [];
            foreach ($attachments as $index => $attachment) {
                $files[] = [
                    'name' => 'attachment',
                    'path' => $attachment['path'],
                    'filename' => $attachment['name'],
                    'type' => $attachment['type'],
                ];
            }

            $options = [
                'headers' => $headers,
                'multipart' => [
                    'fields' => $multipartFields,
                    'files' => $files,
                ],
            ];
            $auditBody = http_build_query($safeFields, '', '&', PHP_QUERY_RFC3986);
        }

        $startedAt = microtime(true);
        try {
            $response = $this->httpClient->post($url, $options);
        } catch (\Throwable $e) {
            $this->audit(
                $request,
                $url,
                $headers,
                $auditBody,
                null,
                (int) ((microtime(true) - $startedAt) * 1000),
            );

            throw $e;
        }

        $this->audit(
            $request,
            $url,
            $headers,
            $auditBody,
            $response,
            (int) ((microtime(true) - $startedAt) * 1000),
        );

        if (! $response->isSuccessful()) {
            throw new \RuntimeException(
                $this->redactSecrets($this->mapper->error($response->statusCode, $response->body), $config->secrets()),
            );
        }

        return new SendResult(
            status: MessageStatus::SENT,
            providerMessageId: $this->mapper->messageId($response->body),
        );
    }

    /**
     * @param array<string, string> $headers
     */
    public function parseWebhook(array $headers, string $payload): ?EmailEvent
    {
        return null;
    }

    private function resolveConfig(?int $tenantId): InfobipConfig
    {
        $config = ($this->configResolver)($tenantId);
        if (! $config instanceof InfobipConfig) {
            throw new \RuntimeException('Infobip config resolver did not return a valid config');
        }

        $config->validate();

        return $config;
    }

    /**
     * @return array<string, string>
     */
    private function fields(SendRequest $request, InfobipConfig $config): array
    {
        $fromEmail = $request->fromEmail ?? $config->fromEmail;
        if ($fromEmail === null || $fromEmail === '') {
            throw new \RuntimeException('Infobip From address is not configured');
        }

        $fields = [
            'from' => $this->formatAddress($fromEmail, $request->fromName ?? $config->fromName),
            'to' => $this->formatAddress($request->to, $request->recipientName),
            'subject' => $request->subject,
            'html' => $request->html,
            'track' => $this->flag($request, $config->tracking, 'tracking'),
            'trackClicks' => $this->flag($request, $config->clickTracking, 'click_tracking'),
            'trackOpens' => $this->flag($request, $config->openTracking, 'open_tracking'),
        ];

        if ($request->text !== null && $request->text !== '') {
            $fields['text'] = $request->text;
        }

        if ($request->cc !== []) {
            $fields['cc'] = implode(',', $request->cc);
        }

        if ($request->bcc !== []) {
            $fields['bcc'] = implode(',', $request->bcc);
        }

        $replyTo = $request->replyTo ?? $config->replyTo;
        if ($replyTo !== null && $replyTo !== '') {
            $fields['replyTo'] = $replyTo;
        }

        return $fields;
    }

    private function flag(SendRequest $request, bool $default, string $option): string
    {
        $enabled = array_key_exists($option, $request->options)
            ? (bool) $request->options[$option]
            : $default;

        return $enabled ? 'true' : 'false';
    }

    private function formatAddress(string $email, ?string $name): string
    {
        if ($name === null || trim($name) === '') {
            return $email;
        }

        $name = str_replace(["\r", "\n", '"'], ['', '', "'"], $name);

        return '"' . $name . '" <' . $email . '>';
    }

    private function audit(
        SendRequest $request,
        string $url,
        array $headers,
        ?string $body,
        ?HttpResponse $response,
        int $durationMs,
    ): void {
        if ($this->auditLogger === null) {
            return;
        }

        $this->auditLogger->log(
            $request->tenantId,
            self::KEY,
            'POST',
            $url,
            $headers,
            $body,
            $response?->statusCode,
            $response?->body,
            $response?->headers ?? [],
            $durationMs,
        );
    }

    /**
     * @param array<int, string> $secrets
     */
    private function redactSecrets(string $message, array $secrets): string
    {
        $message = str_replace($secrets, '[REDACTED]', $message);

        return preg_replace('/(App\s+)[A-Za-z0-9._-]+/i', '$1[REDACTED]', $message) ?? $message;
    }
}
