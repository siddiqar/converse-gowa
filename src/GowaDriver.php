<?php

declare(strict_types=1);

namespace Siddiqar\ConverseGowa;

use Carbon\CarbonImmutable;
use Closure;
use Gowa\Sdk\Config;
use Gowa\Sdk\Dto\MediaPayload;
use Gowa\Sdk\Dto\MediaType;
use Gowa\Sdk\Dto\MediaUpload;
use Gowa\Sdk\Dto\SentMessage as GowaSentMessage;
use Gowa\Sdk\Exceptions\GowaException;
use Gowa\Sdk\Exceptions\GowaRequestException;
use Gowa\Sdk\GowaClient;
use Gowa\Sdk\Security\WebhookSignature;
use Gowa\Sdk\Webhook\Dto\IncomingMessage;
use Gowa\Sdk\Webhook\WebhookParser;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\Drivers\SupportsDownloadAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsSendAttachments;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\AttachmentTooLargeException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Siddiqar\ConverseGowa\Support\PhoneNumber;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

class GowaDriver extends Driver implements ReceivesWebhooks, SupportsDownloadAttachments, SupportsOpenDirectMessages, SupportsSendAttachments
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, protected ?GowaClient $client = null)
    {
        parent::__construct($config);
    }

    public function verify(Request $request): bool
    {
        $content = $request->getContent();

        if (! json_validate($content)) {
            return false;
        }

        if (! WebhookSignature::verify(
            $content,
            (string) $request->header('X-Hub-Signature-256', ''),
            (string) ($this->config['webhook_secret'] ?? ''),
        )) {
            return false;
        }

        $configuredDeviceId = trim((string) ($this->config['device_id'] ?? ''));

        if ($configuredDeviceId === '') {
            return true;
        }

        $payload = $request->json()->all();

        // GOWA v9.7 puts the slot id registered through POST /devices in
        // `session_id` and the WhatsApp JID in `device_id`; older payloads only
        // carry `device_id`. Accept either, with or without the JID domain.
        foreach ([$payload['session_id'] ?? '', $payload['device_id'] ?? ''] as $raw) {
            $incoming = is_scalar($raw) ? trim((string) $raw) : '';

            if ($incoming === '') {
                continue;
            }

            if (hash_equals($configuredDeviceId, $incoming)
                || hash_equals($configuredDeviceId, Str::before($incoming, '@'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, Message>
     */
    public function events(array $payload): iterable
    {
        $webhook = WebhookParser::parse($payload);
        $message = $webhook->message();

        if (! $webhook->isMessage() || ! $message instanceof IncomingMessage || $this->shouldIgnore($message)) {
            return;
        }

        $phone = PhoneNumber::normalize($message->senderPhone() ?? '');

        if ($phone === null) {
            return;
        }

        $text = $this->inboundText($message);
        $attachments = $this->attachments($message, $phone);
        $command = $attachments->isEmpty() ? $this->parseCommand($text) : null;

        if ($command !== null) {
            yield new Command(
                thread: $this->thread($phone),
                name: $command[0],
                user: new User($phone, $message->senderName),
                text: $command[1],
                eventId: $webhook->eventId,
                raw: $payload,
                isDirectMessage: true,
            );

            return;
        }

        yield Message::make(
            thread: $this->thread($phone),
            text: $text,
            user: new User($phone, $message->senderName),
            sentAt: $this->timestamp($message->timestamp),
        )->withId($message->id)
            ->withEventId($webhook->eventId)
            ->withDirectMessage()
            ->withAttachments($attachments);
    }

    /**
     * Parse a leading `/command [arguments]` into a Converse command event.
     *
     * @return array{0: string, 1: string}|null
     */
    protected function parseCommand(string $text): ?array
    {
        if (preg_match('/^\/([a-z0-9_]{1,32})(?:\s+(.*))?$/is', ltrim($text), $matches) !== 1) {
            return null;
        }

        return [strtolower($matches[1]), trim($matches[2] ?? '')];
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        $text = $this->plainText($content);

        if (trim($text) === '') {
            throw new DriverException('GOWA cannot send an empty message.');
        }

        return $this->sent($thread, fn (): GowaSentMessage => $this->client()->sendText(
            $this->deviceId(),
            $this->recipient($thread),
            $text,
        ));
    }

    /**
     * WhatsApp has no interactive buttons, so an approval is a numbered reply:
     * `1` approves every tool on the card, `2` rejects them.
     */
    public function requestApproval(Thread $thread, Approval $approval): SentMessage
    {
        $lines = ['*Persetujuan diperlukan*'];

        foreach ($approval->tools() as $tool) {
            $action = trim((string) $tool->reason());

            if ($action !== '') {
                $lines[] = '';
                $lines[] = '*Tindakan:* '.$action;
            }

            foreach ($tool->arguments() as $name => $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                $name = (string) $name;

                $lines[] = $this->approvalFieldLabel($name).': '.$this->approvalFieldValue($name, $value);
            }
        }

        $lines[] = '';
        $lines[] = 'Balas 1 untuk Setuju, 2 untuk Tolak.';

        return $this->sendMessage($thread, implode("\n", $lines));
    }

    /**
     * Arguments are shown with the same human labels as the WebChat approval
     * card when the application configures a presenter, and with a readable
     * fallback otherwise.
     */
    protected function approvalFieldLabel(string $name): string
    {
        $presenter = $this->config['approval_presenter'] ?? null;

        if (is_string($presenter) && class_exists($presenter) && method_exists($presenter, 'label')) {
            return (string) $presenter::label($name);
        }

        return (string) str($name)->replaceLast('_id', '')->replace('_', ' ')->headline();
    }

    protected function approvalFieldValue(string $name, mixed $value): string
    {
        $presenter = $this->config['approval_presenter'] ?? null;

        if (is_string($presenter) && class_exists($presenter) && method_exists($presenter, 'format')) {
            return (string) $presenter::format($name, $value);
        }

        return $this->approvalArgument($value);
    }

    /**
     * @param  array<string, bool>  $decisions
     */
    public function resolveApproval(Thread $thread, Approval $approval, SentMessage $request, array $decisions): SentMessage
    {
        $names = $approval->tools()
            ->map(static fn (ApprovalTool $tool): string => trim((string) ($tool->reason() ?: $tool->name())))
            ->implode(', ');

        $summary = Approval::wasApproved($decisions) ? 'Disetujui' : 'Ditolak';
        $text = rtrim($names === '' ? $summary : $summary.': '.$names, '.');

        return $this->sendMessage($thread, $text.'.');
    }

    public function sendAttachment(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        $type = match ($attachment->type()) {
            AttachmentType::Image => MediaType::Image,
            AttachmentType::Video => MediaType::Video,
            AttachmentType::Audio => MediaType::Audio,
            AttachmentType::Document => MediaType::Document,
        };

        $stream = null;

        try {
            if ($attachment->hasContents() || $attachment->isStored()) {
                $stream = fopen('php://temp', 'r+b');

                if (! is_resource($stream) || fwrite($stream, $attachment->contents()) === false) {
                    throw new AttachmentException('GOWA could not stage the attachment for upload.');
                }

                rewind($stream);
                $upload = MediaUpload::fromStream($stream, $attachment->mimeType(), $this->fileName($attachment));
            } elseif (($url = $attachment->url()) !== null) {
                $upload = MediaUpload::fromUrl($url, $attachment->mimeType(), $this->fileName($attachment));
            } else {
                throw new AttachmentException('The attachment has no contents or URL to upload to GOWA.');
            }

            $media = new MediaPayload(
                type: $type,
                upload: $upload,
                caption: $caption === null ? null : $this->plainText($caption),
            );

            return $this->sent($thread, fn (): GowaSentMessage => $this->client()->sendMedia(
                $this->deviceId(),
                $this->recipient($thread),
                $media,
            ));
        } catch (Throwable $exception) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            throw $exception;
        }
    }

    public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        [$phone, $messageId] = $this->attachmentReference($attachment);
        $path = tempnam(sys_get_temp_dir(), 'converse-gowa-');

        if ($path === false) {
            throw new AttachmentException('GOWA could not create a temporary file for the attachment.');
        }

        try {
            $remote = $this->client()->describeMedia($this->deviceId(), $phone, $messageId);

            if ($remote === null) {
                throw new AttachmentException("GOWA could not prepare the attachment [{$messageId}].");
            }

            if ($remote->sizeBytes > 0 && $remote->sizeBytes > $maxBytes) {
                throw new AttachmentTooLargeException;
            }

            $this->client()->downloadMedia($remote->url, $path, $timeout);

            $size = is_file($path) ? filesize($path) : false;

            if ($size === false || $size === 0) {
                throw new AttachmentException("GOWA delivered an empty attachment [{$messageId}].");
            }

            if ($size > $maxBytes) {
                throw new AttachmentTooLargeException;
            }

            $contents = file_get_contents($path);

            if ($contents === false) {
                throw new AttachmentException("GOWA delivered an unreadable attachment [{$messageId}].");
            }

            return $contents;
        } catch (GowaException $exception) {
            throw new AttachmentException('GOWA could not download the attachment: '.$exception->getMessage());
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function openDirectMessage(string $recipient): Thread
    {
        $phone = PhoneNumber::normalize($recipient);

        if ($phone === null) {
            throw new DriverException("The recipient [{$recipient}] is not a valid WhatsApp number.");
        }

        return new Thread($this->connection(), $phone, directMessage: true);
    }

    protected function shouldIgnore(IncomingMessage $message): bool
    {
        if ($message->isEcho || $message->isGroup) {
            return true;
        }

        $chatId = strtolower($message->chatId);

        return str_starts_with($chatId, 'status@')
            || str_ends_with($chatId, '@broadcast')
            || str_ends_with($chatId, '@newsletter');
    }

    protected function inboundText(IncomingMessage $message): string
    {
        $location = $message->location();

        if ($message->isLocation() && $location !== null) {
            return implode("\n", [
                "Location: {$location->latitude}, {$location->longitude}",
                'https://www.google.com/maps/search/?api=1&query='.$location->latitude.','.$location->longitude,
            ]);
        }

        return (string) ($message->body ?? '');
    }

    /**
     * @return Collection<int, Attachment>
     */
    protected function attachments(IncomingMessage $message, string $phone): Collection
    {
        if (! $message->isMedia()) {
            return collect();
        }

        $mimeType = $this->inboundMimeType($message);
        $media = $message->mediaPayload();

        return collect([new Attachment(
            type: AttachmentType::fromMimeType($mimeType),
            mimeType: $mimeType,
            name: $this->inboundName($media),
            size: $this->inboundSize($media),
            id: $phone.':'.$message->id,
        )]);
    }

    protected function inboundMimeType(IncomingMessage $message): string
    {
        $mimeType = $message->mediaMimeType();

        if ($mimeType !== null && str_contains($mimeType, '/')) {
            return $mimeType;
        }

        return match ($message->type) {
            'image' => 'image/jpeg',
            'sticker' => 'image/webp',
            'video', 'video_note' => 'video/mp4',
            'audio' => $message->isVoiceNote() ? 'audio/ogg' : 'audio/mpeg',
            default => Attachment::DEFAULT_MIME_TYPE,
        };
    }

    /**
     * @param  array<string, mixed>  $media
     */
    protected function inboundName(array $media): ?string
    {
        $name = $media['file_name'] ?? $media['filename'] ?? null;

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * @param  array<string, mixed>  $media
     */
    protected function inboundSize(array $media): ?int
    {
        foreach (['file_length', 'file_size', 'size'] as $key) {
            $value = $media[$key] ?? null;

            if (is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    protected function thread(string $phone): Thread
    {
        return new Thread($this->connection(), $phone, directMessage: true);
    }

    protected function timestamp(?string $value): CarbonImmutable
    {
        $value = trim((string) $value);

        if ($value === '') {
            return CarbonImmutable::now('UTC');
        }

        if (is_numeric($value)) {
            $seconds = (int) $value;

            if (strlen($value) > 12) {
                $seconds = (int) floor($seconds / 1000);
            }

            return CarbonImmutable::createFromTimestamp($seconds, 'UTC');
        }

        try {
            return CarbonImmutable::parse($value, 'UTC');
        } catch (Throwable) {
            return CarbonImmutable::now('UTC');
        }
    }

    /**
     * @param  Closure(): GowaSentMessage  $callback
     */
    protected function sent(Thread $thread, Closure $callback): SentMessage
    {
        try {
            $sent = $callback();
        } catch (GowaException $exception) {
            $reason = $exception instanceof GowaRequestException
                ? ($exception->gowaMessage ?? $exception->getMessage())
                : $exception->getMessage();

            throw new DriverException("GOWA could not send the message: {$reason}");
        }

        return new SentMessage($thread, $sent->providerMessageId, $sent->raw);
    }

    protected function plainText(Card|Markdown|string $content): string
    {
        return match (true) {
            $content instanceof Card => $this->cardText($content),
            $content instanceof Markdown => $content->content(),
            default => $content,
        };
    }

    protected function cardText(Card $card): string
    {
        $blocks = [];

        foreach ([$card->title(), $card->subtitle()] as $line) {
            if (is_string($line) && trim($line) !== '') {
                $blocks[] = trim($line);
            }
        }

        foreach ($card->children() as $child) {
            if ($child instanceof Actions) {
                $actions = $child->children()
                    ->map(fn (ActionElement $action): string => $action->fallbackText())
                    ->filter(fn (string $text): bool => trim($text) !== '')
                    ->implode(' / ');

                if ($actions !== '') {
                    $blocks[] = $actions;
                }

                continue;
            }

            $text = trim($child->fallbackText());

            if ($text !== '') {
                $blocks[] = $text;
            }
        }

        $text = implode("\n\n", $blocks);

        return $text !== '' ? $text : $card->fallbackText();
    }

    protected function fileName(Attachment $attachment): string
    {
        $name = trim(str_replace(['/', '\\'], '-', (string) $attachment->name()));

        if ($name !== '') {
            return Str::limit($name, 120, '');
        }

        return 'attachment.'.$this->extension($attachment->mimeType());
    }

    protected function extension(string $mimeType): string
    {
        $normalized = strtolower(trim(Str::before($mimeType, ';')));

        if ($normalized === 'audio/mp3') {
            return 'mp3';
        }

        return MimeTypes::getDefault()->getExtensions($normalized)[0] ?? 'bin';
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function attachmentReference(Attachment $attachment): array
    {
        $id = (string) $attachment->id();
        $phone = Str::beforeLast($id, ':');
        $messageId = Str::afterLast($id, ':');

        if ($phone === $id || $messageId === '') {
            throw new AttachmentException('The attachment does not carry a GOWA message reference.');
        }

        return [PhoneNumber::normalize($phone) ?? $phone, $messageId];
    }

    protected function client(): GowaClient
    {
        if ($this->client instanceof GowaClient) {
            return $this->client;
        }

        $baseUrl = trim((string) ($this->config['base_url'] ?? ''));

        if ($baseUrl === '') {
            throw new DriverException('The GOWA connection is missing its base URL.');
        }

        $username = (string) ($this->config['username'] ?? '');
        $password = (string) ($this->config['password'] ?? '');
        $timeout = max(1, (int) ($this->config['timeout'] ?? 15));

        return $this->client = new GowaClient(
            new Config(
                baseUrl: $baseUrl,
                username: $username,
                password: $password,
                timeout: $timeout,
            ),
            handler: Http::baseUrl($baseUrl)->buildHandlerStack(),
        );
    }

    protected function deviceId(): string
    {
        $deviceId = trim((string) ($this->config['device_id'] ?? ''));

        if ($deviceId === '') {
            throw new DriverException('The GOWA connection is missing its device ID.');
        }

        return $deviceId;
    }

    protected function recipient(Thread $thread): string
    {
        return PhoneNumber::recipient($thread->channel()->id());
    }
}
