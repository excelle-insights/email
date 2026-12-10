<?php

declare(strict_types=1);

namespace ExcelleInsights\Email\Tests\Unit\Providers\Infobip;

use ExcelleInsights\Email\Contracts\HttpResponse;
use ExcelleInsights\Email\Entities\ProviderCapabilities;
use ExcelleInsights\Email\Entities\SendRequest;
use ExcelleInsights\Email\Providers\Infobip\InfobipConfig;
use ExcelleInsights\Email\Providers\Infobip\InfobipProvider;
use ExcelleInsights\Email\Providers\Infobip\InfobipResponseMapper;
use ExcelleInsights\Email\Support\AttachmentResolver;
use ExcelleInsights\Email\Support\HttpRequestLogger;
use ExcelleInsights\Email\Tests\Support\EmailProviderContractTest;
use ExcelleInsights\Email\Tests\Support\HttpFixture;
use ExcelleInsights\Email\Tests\Support\MockHttpClient;
use ExcelleInsights\Email\Tests\Support\RecordingLogger;
use PDO;

final class InfobipProviderTest extends EmailProviderContractTest
{
    private const API_KEY = 'secret-infobip-key';

    private MockHttpClient $http;
    private RecordingLogger $logger;

    protected function makeProvider(): InfobipProvider
    {
        $this->http = new MockHttpClient();
        $this->logger = new RecordingLogger();

        return new InfobipProvider(
            $this->http,
            new InfobipResponseMapper(),
            new AttachmentResolver(),
            fn (): InfobipConfig => new InfobipConfig(
                apiKey: self::API_KEY,
                baseUrl: 'https://example.api.infobip.com',
            ),
            new HttpRequestLogger($this->pdo),
        );
    }

    protected function expectedCapabilities(): ProviderCapabilities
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

    protected function queueSuccessfulSend(): void
    {
        $this->http->queueResponse(HttpFixture::response('infobip_send_success.json'));
    }

    protected function logger(): RecordingLogger
    {
        return $this->logger;
    }

    /**
     * @return array<int, string>
     */
    protected function expectedSecrets(): array
    {
        return [self::API_KEY];
    }

    protected function assertProviderSpecificSecurity(): void
    {
        $stmt = $this->pdo->query(
            'SELECT request_headers, request_body, response_body FROM http_request_logs ORDER BY id DESC LIMIT 1',
        );
        $row = $stmt === false ? false : $stmt->fetch(PDO::FETCH_ASSOC);

        self::assertIsArray($row);
        foreach (['request_headers', 'request_body', 'response_body'] as $column) {
            self::assertStringNotContainsString(self::API_KEY, (string) $row[$column]);
        }
        self::assertStringNotContainsString('<p>Hello</p>', (string) $row['request_body']);
    }

    public function testItUsesTheEmailSendEndpointWithAppAuthAndTracking(): void
    {
        $this->queueSuccessfulSend();

        $result = $this->provider->send($this->request());

        self::assertSame('infobip-message-id-123', $result->providerMessageId);
        $request = $this->http->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://example.api.infobip.com/email/3/send', $request['url']);
        self::assertSame('App ' . self::API_KEY, $request['options']['headers']['Authorization']);

        parse_str((string) $request['options']['body'], $body);
        self::assertSame('"Example" <noreply@example.com>', $body['from']);
        self::assertSame('"Test User" <user@example.com>', $body['to']);
        self::assertSame('Contract test', $body['subject']);
        self::assertSame('<p>Hello</p>', $body['html']);
        self::assertSame('Hello', $body['text']);
        self::assertSame('true', $body['track']);
        self::assertSame('true', $body['trackClicks']);
        self::assertSame('true', $body['trackOpens']);
        self::assertSame('cc@example.com', $body['cc']);
        self::assertSame('bcc@example.com', $body['bcc']);
        self::assertSame('reply@example.com', $body['replyTo']);
    }

    public function testItSendsAttachmentsAsMultipart(): void
    {
        $attachment = tempnam(sys_get_temp_dir(), 'email-attachment-');
        self::assertIsString($attachment);
        file_put_contents($attachment, 'attachment contents');

        $this->queueSuccessfulSend();
        $request = new SendRequest(
            to: 'user@example.com',
            subject: 'Attachments',
            html: '<p>Hello</p>',
            fromEmail: 'noreply@example.com',
            attachments: [$attachment],
        );

        $this->provider->send($request);

        $multipart = $this->http->requests[0]['options']['multipart'];
        self::assertIsArray($multipart);
        self::assertSame('attachment', $multipart['files'][0]['name']);
        self::assertSame($attachment, $multipart['files'][0]['path']);
        self::assertArrayNotHasKey('body', $this->http->requests[0]['options']);

        unlink($attachment);
    }

    public function testItDoesNotLeakTheApiKeyInErrors(): void
    {
        $this->http->queueResponse(new HttpResponse(401, json_encode([
            'requestError' => [
                'serviceException' => [
                    'messageId' => 'UNAUTHORIZED',
                    'text' => 'Invalid login details ' . self::API_KEY,
                ],
            ],
        ]) ?: '{}'));

        try {
            $this->provider->send($this->request());
            self::fail('Expected the provider to throw');
        } catch (\RuntimeException $e) {
            self::assertStringNotContainsString(self::API_KEY, $e->getMessage());
        }
    }

    protected function request(): SendRequest
    {
        return new SendRequest(
            to: 'user@example.com',
            subject: 'Contract test',
            html: '<p>Hello</p>',
            text: 'Hello',
            recipientName: 'Test User',
            fromEmail: 'noreply@example.com',
            fromName: 'Example',
            replyTo: 'reply@example.com',
            cc: ['cc@example.com'],
            bcc: ['bcc@example.com'],
            metadata: ['source' => 'contract-test'],
        );
    }
}
