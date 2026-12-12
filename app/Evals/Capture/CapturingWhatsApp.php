<?php

namespace App\Evals\Capture;

use App\Services\WhatsAppMessageService;
use RuntimeException;

/**
 * WhatsAppMessageService for evaluations: records each message instead of
 * calling Meta (spec 040, FR-005). A case reads the agent's reply from here,
 * exactly as the guest would have received it.
 */
class CapturingWhatsApp extends WhatsAppMessageService
{
    /** @var list<array{to: string, body: string}> */
    private array $messages = [];

    public function send(string $to, string $text): void
    {
        $this->messages[] = ['to' => $to, 'body' => $text];
    }

    /**
     * Evaluation cases send no images, so there is never media to fetch.
     *
     * @return array{content: string, mime_type: string}
     */
    public function downloadMedia(string $mediaId): array
    {
        throw new RuntimeException('Evaluations do not download WhatsApp media.');
    }

    /**
     * @return list<array{to: string, body: string}>
     */
    public function messages(): array
    {
        return $this->messages;
    }

    public function reset(): void
    {
        $this->messages = [];
    }
}
