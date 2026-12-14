<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Multek\LaravelWhatsAppCloud\Models\WhatsAppConversation;
use Multek\LaravelWhatsAppCloud\Models\WhatsAppMessage;
use Multek\LaravelWhatsAppCloud\Models\WhatsAppPhone;
use Multek\LaravelWhatsAppCloud\WhatsAppManager;

beforeEach(function () {
    $this->phone = WhatsAppPhone::create([
        'key' => 'test',
        'phone_id' => 'test_phone_id',
        'phone_number' => '+15551234567',
        'business_account_id' => 'test_waba',
        'is_active' => true,
    ]);

    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.caption']]])]);
});

it('stores the caption of sent media in text_body, like inbound media', function (string $type) {
    $message = app(WhatsAppManager::class)->phone('test')->to('+5511999999999')
        ->{$type}('https://example.com/file')
        ->caption('Segue o arquivo')
        ->send();

    expect($message->text_body)->toBe('Segue o arquivo')
        ->and($message->content['caption'])->toBe('Segue o arquivo');
})->with(['image', 'video', 'document']);

it('stores the caption of queued media in text_body', function () {
    Queue::fake();

    $message = app(WhatsAppManager::class)->phone('test')->to('+5511999999999')
        ->image('https://example.com/a.jpg')
        ->caption('Segue a foto')
        ->queue();

    expect($message->text_body)->toBe('Segue a foto');
});

it('leaves text_body empty for media sent without a caption', function () {
    $message = app(WhatsAppManager::class)->phone('test')->to('+5511999999999')
        ->image('https://example.com/a.jpg')
        ->send();

    expect($message->text_body)->toBeNull();
});

it('backfills text_body from the caption of older outbound media', function () {
    $conversation = WhatsAppConversation::create([
        'whatsapp_phone_id' => $this->phone->id,
        'contact_phone' => '5511999999999',
        'last_message_at' => now(),
    ]);

    $row = fn (array $attributes) => WhatsAppMessage::create($attributes + [
        'whatsapp_phone_id' => $this->phone->id,
        'whatsapp_conversation_id' => $conversation->id,
        'message_id' => 'wamid.'.uniqid(),
        'direction' => 'outbound',
        'type' => 'image',
        'from' => '+15551234567',
        'to' => '5511999999999',
        'status' => 'processed',
    ]);

    $withCaption = $row(['content' => ['url' => 'https://example.com/a.jpg', 'caption' => 'Antiga']]);
    $withoutCaption = $row(['content' => ['url' => 'https://example.com/a.jpg']]);
    $alreadyFilled = $row(['content' => ['caption' => 'Outra'], 'text_body' => 'Mantida']);
    $inbound = $row(['direction' => 'inbound', 'content' => ['caption' => 'Do cliente']]);
    $audio = $row(['type' => 'audio', 'content' => ['caption' => 'Sem legenda no Meta']]);

    (require __DIR__.'/../../database/migrations/2024_01_01_000018_backfill_outbound_caption_into_text_body.php')->up();

    expect($withCaption->refresh()->text_body)->toBe('Antiga')
        ->and($withoutCaption->refresh()->text_body)->toBeNull()
        ->and($alreadyFilled->refresh()->text_body)->toBe('Mantida')
        ->and($inbound->refresh()->text_body)->toBeNull()
        ->and($audio->refresh()->text_body)->toBeNull();
});
