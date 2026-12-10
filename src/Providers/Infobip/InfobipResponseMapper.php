<?php

declare(strict_types=1);

namespace ExcelleInsights\Email\Providers\Infobip;

final class InfobipResponseMapper
{
    /**
     * @return array<string, mixed>
     */
    public function decode(string $body): array
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function messageId(string $body): ?string
    {
        $data = $this->decode($body);
        $messages = $data['messages'] ?? null;
        if (is_array($messages) && isset($messages[0]) && is_array($messages[0])) {
            $id = $messages[0]['messageId'] ?? null;
            if (is_string($id) && trim($id) !== '') {
                return trim($id);
            }
        }

        $id = $data['messageId'] ?? $data['id'] ?? null;
        if (is_string($id) && trim($id) !== '') {
            return trim($id);
        }

        return null;
    }

    public function error(int $statusCode, string $body): string
    {
        $data = $this->decode($body);

        $message = $this->extractMessage($data);
        if ($message !== null) {
            return 'Infobip send failed: ' . $message;
        }

        return 'Infobip send failed with HTTP ' . $statusCode;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function extractMessage(array $data): ?string
    {
        $candidates = [
            $data['requestError']['serviceException']['text'] ?? null,
            $data['requestError']['serviceException']['messageId'] ?? null,
            $data['requestError']['policyException']['text'] ?? null,
            $data['errorMessage'] ?? null,
            $data['message'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        $details = $data['requestError']['serviceException']['validationErrors'] ?? null;
        if (is_array($details)) {
            foreach ($details as $detail) {
                if (! is_array($detail)) {
                    continue;
                }
                $property = $detail['propertyName'] ?? null;
                $message = $detail['message'] ?? null;
                if (is_string($property) && is_string($message) && $message !== '') {
                    return $property . ': ' . $message;
                }
                if (is_string($message) && $message !== '') {
                    return $message;
                }
            }
        }

        return null;
    }
}
