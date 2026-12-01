<?php

declare(strict_types=1);

namespace Multek\LaravelWhatsAppCloud\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\AudioContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\ContactsContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\DocumentContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\FlowResponseContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\ImageContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\InteractiveReplyContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\LocationContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\MessageContentInterface;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\OrderContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\ReactionContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\StickerContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\SystemContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\TextContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\UnknownContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\VideoContent;
use Multek\LaravelWhatsAppCloud\Events\MessageReady;
use Multek\LaravelWhatsAppCloud\Jobs\WhatsAppTranscribeAudio;
use Multek\LaravelWhatsAppCloud\Models\Relations\RepliedToMessage;
use Multek\LaravelWhatsAppCloud\Support\MediaResponse;
use Multek\LaravelWhatsAppCloud\Support\PhoneNumberHelper;
use Multek\LaravelWhatsAppCloud\Support\PricingCalculator;
use Symfony\Component\HttpFoundation\Response;

/**
 * @property int $id
 * @property int $whatsapp_phone_id
 * @property int|null $whatsapp_conversation_id
 * @property int|null $whatsapp_message_batch_id
 * @property string $message_id
 * @property string|null $reply_to_message_id
 * @property string $direction
 * @property string $type
 * @property string $from
 * @property string $to
 * @property array|null $content
 * @property string|null $text_body
 * @property string $status
 * @property string|null $filtered_reason
 * @property string|null $media_id
 * @property string|null $media_status
 * @property string|null $local_media_path
 * @property string|null $local_media_disk
 * @property string|null $media_mime_type
 * @property int|null $media_size
 * @property string|null $transcription_status
 * @property string|null $transcription
 * @property string|null $transcription_language
 * @property float|null $transcription_duration
 * @property string|null $delivery_status
 * @property string|null $error_message
 * @property Carbon|null $sent_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $read_at
 * @property bool|null $pricing_billable
 * @property string|null $pricing_model
 * @property string|null $pricing_category
 * @property string|null $pricing_type
 * @property float|null $cost
 * @property string|null $cost_currency
 * @property string|null $meta_conversation_id
 * @property string|null $conversation_origin
 * @property Carbon|null $conversation_expires_at
 * @property string|null $template_name
 * @property array|null $template_parameters
 * @property array|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WhatsAppPhone $phone
 * @property-read WhatsAppConversation|null $conversation
 * @property-read WhatsAppMessageBatch|null $batch
 * @property-read WhatsAppMessage|null $repliedTo
 */
class WhatsAppMessage extends Model
{
    protected $table = 'whatsapp_messages';

    protected static function booted(): void
    {
        static::created(function (self $message): void {
            if ($message->local_media_path) {
                $message->requestTranscription();
            }
        });

        static::updated(function (self $message): void {
            if (! $message->wasChanged('local_media_path') || ! $message->local_media_path) {
                return;
            }

            $message->requestTranscription();
        });
    }

    // Direction constants
    public const DIRECTION_INBOUND = 'inbound';

    public const DIRECTION_OUTBOUND = 'outbound';

    // Message types
    public const TYPE_TEXT = 'text';

    public const TYPE_IMAGE = 'image';

    public const TYPE_VIDEO = 'video';

    public const TYPE_AUDIO = 'audio';

    public const TYPE_DOCUMENT = 'document';

    public const TYPE_STICKER = 'sticker';

    public const TYPE_LOCATION = 'location';

    public const TYPE_CONTACTS = 'contacts';

    public const TYPE_INTERACTIVE = 'interactive';

    public const TYPE_BUTTON = 'button';

    public const TYPE_REACTION = 'reaction';

    public const TYPE_ORDER = 'order';

    public const TYPE_SYSTEM = 'system';

    public const TYPE_UNSUPPORTED = 'unsupported';

    // Processing status
    public const STATUS_RECEIVED = 'received';

    public const STATUS_FILTERED = 'filtered';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY = 'ready';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    // Media status
    public const MEDIA_STATUS_PENDING = 'pending';

    public const MEDIA_STATUS_DOWNLOADING = 'downloading';

    public const MEDIA_STATUS_DOWNLOADED = 'downloaded';

    public const MEDIA_STATUS_FAILED = 'failed';

    // Transcription status
    public const TRANSCRIPTION_STATUS_PENDING = 'pending';

    public const TRANSCRIPTION_STATUS_TRANSCRIBING = 'transcribing';

    public const TRANSCRIPTION_STATUS_TRANSCRIBED = 'transcribed';

    public const TRANSCRIPTION_STATUS_FAILED = 'failed';

    // Delivery status
    public const DELIVERY_STATUS_QUEUED = 'queued';

    public const DELIVERY_STATUS_SENT = 'sent';

    public const DELIVERY_STATUS_DELIVERED = 'delivered';

    public const DELIVERY_STATUS_READ = 'read';

    public const DELIVERY_STATUS_FAILED = 'failed';

    // Media types
    public const MEDIA_TYPES = [
        self::TYPE_IMAGE,
        self::TYPE_VIDEO,
        self::TYPE_AUDIO,
        self::TYPE_DOCUMENT,
        self::TYPE_STICKER,
    ];

    protected $fillable = [
        'whatsapp_phone_id',
        'whatsapp_conversation_id',
        'whatsapp_message_batch_id',
        'message_id',
        'reply_to_message_id',
        'direction',
        'type',
        'from',
        'to',
        'content',
        'text_body',
        'status',
        'filtered_reason',
        'media_id',
        'media_status',
        'local_media_path',
        'local_media_disk',
        'media_mime_type',
        'media_size',
        'transcription_status',
        'transcription',
        'transcription_language',
        'transcription_duration',
        'delivery_status',
        'error_message',
        'sent_at',
        'delivered_at',
        'read_at',
        'pricing_billable',
        'pricing_model',
        'pricing_category',
        'pricing_type',
        'cost',
        'cost_currency',
        'meta_conversation_id',
        'conversation_origin',
        'conversation_expires_at',
        'template_name',
        'template_parameters',
        'metadata',
    ];

    protected $casts = [
        'content' => 'array',
        'template_parameters' => 'array',
        'metadata' => 'array',
        'media_size' => 'integer',
        'transcription_duration' => 'float',
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'read_at' => 'datetime',
        'pricing_billable' => 'boolean',
        'cost' => 'float',
        'conversation_expires_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<WhatsAppPhone, $this>
     */
    public function phone(): BelongsTo
    {
        return $this->belongsTo(WhatsAppPhone::class, 'whatsapp_phone_id');
    }

    /**
     * @return BelongsTo<WhatsAppConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConversation::class, 'whatsapp_conversation_id');
    }

    /**
     * @return BelongsTo<WhatsAppMessageBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessageBatch::class, 'whatsapp_message_batch_id', 'id');
    }

    /**
     * The message this one quotes, on the same phone; null when it isn't stored locally.
     */
    public function repliedTo(): RepliedToMessage
    {
        return new RepliedToMessage(
            $this->newRelatedInstance(self::class)->newQuery(),
            $this,
            'reply_to_message_id',
            'message_id',
            'repliedTo'
        );
    }

    /**
     * Get typed content DTO.
     */
    public function getTypedContent(): MessageContentInterface
    {
        $content = $this->content ?? [];

        return match ($this->type) {
            self::TYPE_TEXT => new TextContent($content['body'] ?? $this->text_body ?? ''),
            self::TYPE_IMAGE => new ImageContent(
                mediaId: $content['id'] ?? $this->media_id ?? $content['url'] ?? '',
                caption: $content['caption'] ?? null,
                mimeType: $content['mime_type'] ?? $this->media_mime_type,
                sha256: $content['sha256'] ?? null,
            ),
            self::TYPE_VIDEO => new VideoContent(
                mediaId: $content['id'] ?? $this->media_id ?? $content['url'] ?? '',
                caption: $content['caption'] ?? null,
                mimeType: $content['mime_type'] ?? $this->media_mime_type,
                sha256: $content['sha256'] ?? null,
            ),
            self::TYPE_AUDIO => new AudioContent(
                mediaId: $content['id'] ?? $this->media_id ?? $content['url'] ?? '',
                mimeType: $content['mime_type'] ?? $this->media_mime_type,
                voice: $content['voice'] ?? false,
            ),
            self::TYPE_DOCUMENT => new DocumentContent(
                mediaId: $content['id'] ?? $this->media_id ?? $content['url'] ?? '',
                filename: $content['filename'] ?? null,
                caption: $content['caption'] ?? null,
                mimeType: $content['mime_type'] ?? $this->media_mime_type,
                sha256: $content['sha256'] ?? null,
            ),
            self::TYPE_STICKER => new StickerContent(
                mediaId: $content['id'] ?? $this->media_id ?? $content['url'] ?? '',
                mimeType: $content['mime_type'] ?? $this->media_mime_type,
                animated: $content['animated'] ?? false,
            ),
            self::TYPE_LOCATION => new LocationContent(
                latitude: (float) ($content['latitude'] ?? 0),
                longitude: (float) ($content['longitude'] ?? 0),
                name: $content['name'] ?? null,
                address: $content['address'] ?? null,
            ),
            self::TYPE_CONTACTS => new ContactsContent(contacts: $content['contacts'] ?? []),
            self::TYPE_INTERACTIVE, self::TYPE_BUTTON => ($content['type'] ?? null) === 'nfm_reply'
                ? $this->buildFlowResponseContent($content)
                : new InteractiveReplyContent(
                    replyType: $content['type'] ?? 'button_reply',
                    id: $content['button_reply']['id'] ?? $content['list_reply']['id'] ?? '',
                    title: $content['button_reply']['title'] ?? $content['list_reply']['title'] ?? '',
                    description: $content['list_reply']['description'] ?? null,
                ),
            self::TYPE_REACTION => new ReactionContent(
                messageId: $content['message_id'] ?? '',
                emoji: $content['emoji'] ?? '',
            ),
            self::TYPE_ORDER => new OrderContent(
                catalogId: $content['catalog_id'] ?? '',
                productItems: $content['product_items'] ?? [],
                text: $content['text'] ?? null,
            ),
            self::TYPE_SYSTEM => new SystemContent(
                body: $content['body'] ?? '',
                identity: $content['identity'] ?? null,
                newWaId: $content['new_wa_id'] ?? null,
                type: $content['type'] ?? null,
            ),
            default => new UnknownContent(type: $this->type, data: $content),
        };
    }

    // Pricing

    /**
     * Whether Meta flagged this message as billable.
     * Null until a status webhook carrying pricing info has been received.
     */
    public function isBillable(): ?bool
    {
        return $this->pricing_billable;
    }

    /**
     * Estimated cost from the configured rate card (config `whatsapp.pricing`).
     *
     * Uses the cost frozen when the pricing webhook arrived; messages without
     * one (sent before it existed) are priced against the current rate card.
     * Returns null when pricing info has not arrived yet or no rate is
     * configured for the recipient's country and category; 0.0 when Meta
     * marked the message as not billable.
     */
    public function estimatedCost(): ?float
    {
        return $this->cost ?? app(PricingCalculator::class)->costFor(
            $this->to,
            $this->pricing_billable,
            $this->pricing_category,
            $this->pricing_type,
        );
    }

    // Type checks
    public function isText(): bool
    {
        return $this->type === self::TYPE_TEXT;
    }

    public function isMedia(): bool
    {
        return in_array($this->type, self::MEDIA_TYPES, true);
    }

    public function isImage(): bool
    {
        return $this->type === self::TYPE_IMAGE;
    }

    public function isVideo(): bool
    {
        return $this->type === self::TYPE_VIDEO;
    }

    public function isAudio(): bool
    {
        return $this->type === self::TYPE_AUDIO;
    }

    public function isVoiceNote(): bool
    {
        if (! $this->isAudio()) {
            return false;
        }

        $content = $this->content ?? [];

        return $content['voice'] ?? false;
    }

    public function isDocument(): bool
    {
        return $this->type === self::TYPE_DOCUMENT;
    }

    public function isSticker(): bool
    {
        return $this->type === self::TYPE_STICKER;
    }

    public function isLocation(): bool
    {
        return $this->type === self::TYPE_LOCATION;
    }

    public function isContacts(): bool
    {
        return $this->type === self::TYPE_CONTACTS;
    }

    public function isInteractiveReply(): bool
    {
        return in_array($this->type, [self::TYPE_INTERACTIVE, self::TYPE_BUTTON], true)
            && ! $this->isFlowResponse();
    }

    /**
     * Whether this message is a submitted WhatsApp Flow (`nfm_reply`).
     */
    public function isFlowResponse(): bool
    {
        return $this->type === self::TYPE_INTERACTIVE
            && ($this->content['type'] ?? null) === 'nfm_reply';
    }

    /**
     * The decoded data submitted through a WhatsApp Flow.
     *
     * @return array<string, mixed>|null
     */
    public function getFlowData(): ?array
    {
        if (! $this->isFlowResponse()) {
            return null;
        }

        return $this->buildFlowResponseContent($this->content ?? [])->data;
    }

    /**
     * @param  array<string, mixed>  $content
     */
    protected function buildFlowResponseContent(array $content): FlowResponseContent
    {
        $reply = $content['nfm_reply'] ?? [];
        $responseJson = $reply['response_json'] ?? null;

        $data = is_string($responseJson) ? json_decode($responseJson, true) : null;
        $data = is_array($data) ? $data : [];

        $flowToken = $data['flow_token'] ?? null;

        return new FlowResponseContent(
            data: $data,
            responseJson: is_string($responseJson) ? $responseJson : null,
            body: $reply['body'] ?? null,
            name: $reply['name'] ?? null,
            flowToken: is_string($flowToken) ? $flowToken : null,
        );
    }

    public function isReaction(): bool
    {
        return $this->type === self::TYPE_REACTION;
    }

    public function isInbound(): bool
    {
        return $this->direction === self::DIRECTION_INBOUND;
    }

    public function isOutbound(): bool
    {
        return $this->direction === self::DIRECTION_OUTBOUND;
    }

    // Media helpers
    public function hasMedia(): bool
    {
        return $this->isMedia() && ($this->media_id !== null || $this->getContentUrl() !== null);
    }

    public function getMediaPath(): ?string
    {
        return $this->local_media_path;
    }

    /**
     * Serve the stored media safely: allowlisted types inline, everything else as a download,
     * always under a script-blocking CSP, with byte-range support. Put it behind your own
     * route and authorization.
     */
    public function mediaResponse(Request $request): Response
    {
        return MediaResponse::make($this, $request);
    }

    /**
     * The media URL, whether it was downloaded locally (inbound) or sent
     * directly by URL (outbound, before any local media_id is assigned).
     *
     * For inbound media prefer mediaResponse(): a disk URL serves the file with whatever
     * content type the storage assigned, on whatever origin the disk lives.
     */
    public function getMediaUrl(): ?string
    {
        if ($this->local_media_path !== null && $this->local_media_disk !== null) {
            return Storage::disk($this->local_media_disk)->url($this->local_media_path);
        }

        return $this->getContentUrl();
    }

    /**
     * The raw `content['url']` for outbound media sent by URL, if present.
     */
    protected function getContentUrl(): ?string
    {
        $url = ($this->content ?? [])['url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function getMediaFullPath(): ?string
    {
        if ($this->local_media_path === null || $this->local_media_disk === null) {
            return null;
        }

        return Storage::disk($this->local_media_disk)->path($this->local_media_path);
    }

    // Transcription
    public function hasTranscription(): bool
    {
        return $this->transcription !== null && $this->transcription !== '';
    }

    public function getTranscription(): ?string
    {
        return $this->transcription;
    }

    public function getTranscriptionLanguage(): ?string
    {
        return $this->transcription_language;
    }

    public function getTranscriptionDuration(): ?float
    {
        return $this->transcription_duration;
    }

    /**
     * Queue transcription for this audio message when the phone has it enabled.
     *
     * Works for both directions: the job only advances the inbound ready/batch
     * pipeline for contact messages, so outbound rows just get transcribed.
     */
    public function requestTranscription(): bool
    {
        if (! $this->isAudio() || ! $this->local_media_path || ! $this->phone->transcription_enabled) {
            return false;
        }

        if (in_array($this->transcription_status, [
            self::TRANSCRIPTION_STATUS_PENDING,
            self::TRANSCRIPTION_STATUS_TRANSCRIBING,
            self::TRANSCRIPTION_STATUS_TRANSCRIBED,
        ], true)) {
            return false;
        }

        $this->update(['transcription_status' => self::TRANSCRIPTION_STATUS_PENDING]);

        WhatsAppTranscribeAudio::dispatch($this)->afterCommit();

        return true;
    }

    // Status helpers
    public function markAsReady(): void
    {
        $this->update(['status' => self::STATUS_READY]);

        event(new MessageReady($this));
    }

    public function markAsProcessed(): void
    {
        $this->update(['status' => self::STATUS_PROCESSED]);
    }

    public function markAsFailed(string $errorMessage): void
    {
        $this->update([
            'status' => self::STATUS_FAILED,
            'error_message' => $errorMessage,
        ]);
    }

    public function markAsFiltered(string $reason): void
    {
        $this->update([
            'status' => self::STATUS_FILTERED,
            'filtered_reason' => $reason,
        ]);
    }

    /**
     * Normalize 'from' phone number to E.164 format when setting.
     */
    public function setFromAttribute(string $value): void
    {
        $this->attributes['from'] = PhoneNumberHelper::normalize($value);
    }

    /**
     * Normalize 'to' phone number to E.164 format when setting.
     */
    public function setToAttribute(string $value): void
    {
        $this->attributes['to'] = PhoneNumberHelper::normalize($value);
    }
}
