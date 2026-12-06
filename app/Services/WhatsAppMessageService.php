<?php

namespace App\Services;

use App\Support\Observability\PlatformAlerts;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Sends outbound WhatsApp messages via the Meta Cloud API, using this
 * platform's single shared WABA number (no per-hotel credentials).
 */
class WhatsAppMessageService
{
    /**
     * Send a plain text message to the given WhatsApp number.
     *
     * @throws RuntimeException if the Graph API call does not succeed.
     */
    public function send(string $to, string $text): void
    {
        $version = config('services.whatsapp.graph_api_version');
        $phoneNumberId = config('services.whatsapp.phone_number_id');

        $response = Http::withToken(config('services.whatsapp.access_token'))
            ->post("https://graph.facebook.com/{$version}/{$phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => $to,
                'type' => 'text',
                'text' => ['body' => $text],
            ]);

        if ($response->failed()) {
            $this->alertOnRejectedCredentials($response);

            throw new RuntimeException(
                "Failed to send WhatsApp message to [{$to}]: ".$response->body()
            );
        }
    }

    /**
     * The shared number's credentials were refused (spec 037, N5): every
     * hotel's guests stop getting replies, and only the platform can fix it.
     * At most one alert an hour while it lasts. One guest's bad number is not
     * this. Never names the guest's number or the message.
     */
    private function alertOnRejectedCredentials(Response $response): void
    {
        $code = $response->json('error.code');

        if (! in_array($response->status(), [401, 403], true) && $code !== 190) {
            return;
        }

        PlatformAlerts::send('whatsapp-credentials-rejected', 60, 'WhatsApp credentials rejected', [
            'The WhatsApp Cloud API refused the platform\'s credentials, so guest messages are not being sent.',
            "HTTP status: {$response->status()}; error code: ".($code ?? 'none').'.',
            'Check WHATSAPP_ACCESS_TOKEN and the app\'s permissions in Meta Business settings.',
        ]);
    }

    /**
     * Download an inbound media attachment (e.g. an image) from the Graph API.
     * Media is fetched in two steps: resolve the media ID to a short-lived
     * CDN URL, then download the bytes from that URL (both calls require
     * the same bearer token).
     *
     * @return array{content: string, mime_type: ?string}
     *
     * @throws RuntimeException if either Graph API call does not succeed.
     */
    public function downloadMedia(string $mediaId): array
    {
        $version = config('services.whatsapp.graph_api_version');
        $token = config('services.whatsapp.access_token');

        $metadata = Http::withToken($token)
            ->get("https://graph.facebook.com/{$version}/{$mediaId}");

        if ($metadata->failed()) {
            throw new RuntimeException(
                "Failed to fetch WhatsApp media metadata for [{$mediaId}]: ".$metadata->body()
            );
        }

        $url = $metadata->json('url');

        $file = Http::withToken($token)->get($url);

        if ($file->failed()) {
            throw new RuntimeException("Failed to download WhatsApp media [{$mediaId}].");
        }

        return [
            'content' => $file->body(),
            'mime_type' => $metadata->json('mime_type'),
        ];
    }
}
