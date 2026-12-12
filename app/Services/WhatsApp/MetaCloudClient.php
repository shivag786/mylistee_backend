<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client for Meta's WhatsApp Cloud API (graph.facebook.com), with no
 * middleman in between. Protocol only — which template goes to whom, and
 * whether it may cost money, is decided in WhatsAppSender.
 */
class MetaCloudClient
{
    /** Template languages the admin can make templates in (Meta's codes). */
    public const LANGUAGES = ['en' => 'English', 'hi' => 'Hindi'];

    public function __construct(private readonly WhatsAppSettings $settings) {}

    public function isConfigured(): bool
    {
        return $this->settings->configured();
    }

    /**
     * Send an approved template. Returns Meta's message id (wamid).
     *
     * @param  string  $to  full number with country code, digits only (919876543210)
     * @param  list<string>  $headerValues  the header's text value, or the media URL for an image header
     * @param  list<string>  $bodyValues
     * @param  array<string, list<string>>  $buttonValues  button index => values (URL tail or OTP code)
     */
    public function sendTemplate(
        string $to,
        string $name,
        string $language,
        ?string $headerFormat = null,
        array $headerValues = [],
        array $bodyValues = [],
        array $buttonValues = [],
    ): string {
        $components = [];

        if ($headerValues !== [] && $headerFormat !== null) {
            $value = (string) $headerValues[0];
            $components[] = [
                'type' => 'header',
                'parameters' => [match ($headerFormat) {
                    'IMAGE' => ['type' => 'image', 'image' => ['link' => $value]],
                    'VIDEO' => ['type' => 'video', 'video' => ['link' => $value]],
                    'DOCUMENT' => ['type' => 'document', 'document' => ['link' => $value, 'filename' => 'Bill.pdf']],
                    default => ['type' => 'text', 'text' => $value],
                }],
            ];
        }

        if ($bodyValues !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => (string) $v], array_values($bodyValues)),
            ];
        }

        // A URL button's changing tail, or an OTP template's copy-code button
        // (Meta takes the code as a "url" button parameter too).
        foreach ($buttonValues as $index => $values) {
            if ($values === []) {
                continue;
            }
            $components[] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => (string) $index,
                'parameters' => [['type' => 'text', 'text' => (string) $values[0]]],
            ];
        }

        $template = ['name' => $name, 'language' => ['code' => $language]];
        if ($components !== []) {
            $template['components'] = $components;
        }

        $data = $this->ok($this->post($this->phonePath('/messages'), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => $template,
        ]), 'send the message');

        return (string) ($data['messages'][0]['id'] ?? '');
    }

    /**
     * Free text. Meta delivers it only inside the 24-hour window after the
     * person last wrote to us, and then it costs nothing.
     */
    public function sendText(string $to, string $text): string
    {
        $data = $this->ok($this->post($this->phonePath('/messages'), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => ['body' => $text, 'preview_url' => false],
        ]), 'send the message');

        return (string) ($data['messages'][0]['id'] ?? '');
    }

    /**
     * Submit a template for Meta's approval.
     *
     * @param  array<string, mixed>  $payload  {name, language, category, components}
     * @return array{id?: string, status?: string, category?: string}
     */
    public function createTemplate(array $payload): array
    {
        return $this->ok($this->post($this->wabaPath('/message_templates'), $payload), 'create the template');
    }

    /**
     * Upload a header image so a template can be made with it (Meta's
     * resumable upload). Returns the handle the template refers to.
     */
    public function uploadMedia(UploadedFile $file): string
    {
        $appId = $this->settings->appId();
        if ($appId === '') {
            throw new RuntimeException('Add the Meta App ID (admin → WhatsApp → Connection) to make templates with an image.');
        }

        $bytes = (string) $file->get();
        $session = $this->ok($this->http()->post($this->graph("/{$appId}/uploads").'?'.http_build_query([
            'file_name' => $file->getClientOriginalName() ?: 'header.jpg',
            'file_length' => strlen($bytes),
            'file_type' => $file->getMimeType() ?: 'image/jpeg',
        ])), 'start the image upload');

        $uploadId = (string) ($session['id'] ?? '');
        if ($uploadId === '') {
            throw new RuntimeException('Meta did not start the image upload.');
        }

        $response = Http::withHeaders([
            'Authorization' => 'OAuth '.$this->settings->token(),
            'file_offset' => '0',
        ])->withBody($bytes, 'application/octet-stream')->timeout(60)->post($this->graph('/'.$uploadId));

        $handle = (string) ($this->ok($response, 'upload the image')['h'] ?? '');
        if ($handle === '') {
            throw new RuntimeException('Meta did not return the uploaded image.');
        }

        return $handle;
    }

    /**
     * Every template on the WhatsApp account, page by page.
     *
     * @return list<array<string, mixed>>
     */
    public function templates(): array
    {
        $all = [];
        $url = $this->graph($this->wabaPath('/message_templates'));
        $query = ['fields' => 'id,name,status,category,language,components,rejected_reason', 'limit' => 100];
        for ($page = 0; $page < 30 && $url; $page++) {
            $data = $this->ok($this->http()->get($url, $query), 'load the templates');
            array_push($all, ...array_values((array) ($data['data'] ?? [])));
            $url = $data['paging']['next'] ?? null;
            $query = []; // the next link carries its own query
        }

        return $all;
    }

    /**
     * The sending number as Meta sees it: name approval, quality, daily tier.
     *
     * @return array<string, mixed>
     */
    public function phoneInfo(): array
    {
        return $this->ok($this->http()->get($this->graph($this->phonePath('')), [
            'fields' => 'display_phone_number,verified_name,name_status,quality_rating,messaging_limit_tier,code_verification_status',
        ]), 'reach the WhatsApp number');
    }

    /** Subscribe the Meta app to the WhatsApp account, so the webhook gets events. */
    public function subscribeApp(): void
    {
        $this->ok($this->post($this->wabaPath('/subscribed_apps'), []), 'subscribe the app');
    }

    private function post(string $path, array $body): Response
    {
        return $this->http()->post($this->graph($path), $body);
    }

    /**
     * A photo or file someone sent us (Meta keeps it about 30 days).
     *
     * @return array{mime: string, bytes: string}
     */
    public function downloadMedia(string $mediaId): array
    {
        $info = $this->ok($this->http()->get($this->graph('/'.rawurlencode($mediaId))), 'find the file');
        $url = (string) ($info['url'] ?? '');
        if ($url === '') {
            throw new RuntimeException('Meta did not give a link for this file.');
        }
        $file = $this->http()->get($url);
        if (! $file->successful()) {
            throw new RuntimeException('Could not download the file from Meta.');
        }

        return ['mime' => (string) ($info['mime_type'] ?? $file->header('Content-Type') ?: 'application/octet-stream'), 'bytes' => $file->body()];
    }

    private function http(): PendingRequest
    {
        $token = $this->settings->token();
        if ($token === '') {
            throw new RuntimeException('WhatsApp is not connected. Add the Meta access token first.');
        }

        return Http::withToken($token)
            ->acceptJson()
            ->timeout(20)
            // Retry only when the network failed, never on Meta's answer, so a
            // message is never sent twice.
            ->retry(2, 500, fn ($e) => $e instanceof ConnectionException, throw: false);
    }

    private function phonePath(string $suffix): string
    {
        $id = $this->settings->phoneNumberId();
        if ($id === '') {
            throw new RuntimeException('Add the WhatsApp Phone number ID first.');
        }

        return '/'.$id.$suffix;
    }

    private function wabaPath(string $suffix): string
    {
        $id = $this->settings->wabaId();
        if ($id === '') {
            throw new RuntimeException('Add the WhatsApp Business Account ID first.');
        }

        return '/'.$id.$suffix;
    }

    private function graph(string $path): string
    {
        return rtrim((string) config('whatsapp.graph_url'), '/').'/'.config('whatsapp.api_version').$path;
    }

    /** @return array<string, mixed> */
    private function ok(Response $response, string $what): array
    {
        $data = (array) $response->json();
        if ($response->successful() && ! isset($data['error'])) {
            return $data;
        }

        $error = (array) ($data['error'] ?? []);
        $code = (int) ($error['code'] ?? 0);
        $message = (string) ($error['error_user_msg'] ?? $error['message'] ?? '');
        $message = match (true) {
            $code === 190 || $response->status() === 401 => 'Meta refused the access token. Make a new System User token in Meta Business settings.',
            $code === 131042 => 'Meta could not charge for messages. Add money or a payment method in Meta Business → Billing.',
            $code === 131047 => 'More than 24 hours since this person last wrote — only an approved template can be sent.',
            $code === 131026 => 'This number is not on WhatsApp.',
            $code === 132001 => 'Meta does not have this template in that language (or it is not approved yet).',
            default => $message,
        };

        throw new RuntimeException('Could not '.$what.': '.($message ?: 'Meta answered '.$response->status()), $code);
    }
}
