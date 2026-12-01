<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Multek\LaravelWhatsAppCloud\Models\WhatsAppMessage;
use Multek\LaravelWhatsAppCloud\Models\WhatsAppPhone;
use Multek\LaravelWhatsAppCloud\Services\MediaService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(function () {
    Storage::fake('local');

    $this->phone = WhatsAppPhone::create([
        'key' => 'test',
        'phone_id' => 'test_phone_id',
        'phone_number' => '+15551234567',
        'business_account_id' => 'test_waba',
        'is_active' => true,
    ]);

    $this->media = function (string $mime, string $contents = '0123456789abcdefghij', array $content = []): WhatsAppMessage {
        Storage::disk('local')->put('whatsapp/media/file.bin', $contents);

        return WhatsAppMessage::create([
            'whatsapp_phone_id' => $this->phone->id,
            'message_id' => 'wamid.'.uniqid(),
            'direction' => WhatsAppMessage::DIRECTION_INBOUND,
            'type' => WhatsAppMessage::TYPE_DOCUMENT,
            'from' => '+5511999999999',
            'to' => '+15551234567',
            'content' => $content,
            'status' => WhatsAppMessage::STATUS_RECEIVED,
            'media_mime_type' => $mime,
            'local_media_path' => 'whatsapp/media/file.bin',
            'local_media_disk' => 'local',
        ]);
    };

    $this->serve = fn (WhatsAppMessage $message, array $headers = []): TestResponse => TestResponse::fromBaseResponse(
        $message->mediaResponse(Request::create('/media', 'GET', server: collect($headers)
            ->mapWithKeys(fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all()))
    );
});

it('downloads html and svg under a sandbox instead of rendering them', function (string $mime) {
    $response = ($this->serve)(($this->media)($mime, '<script>alert(1)</script>', ['filename' => "evil\".html\r\nX: y"]));

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/octet-stream')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'; frame-ancestors 'self'");
    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment;')
        ->not->toContain("\r")->not->toContain("\n");
})->with(['text/html', 'image/svg+xml', 'TEXT/HTML; charset=utf-8']);

it('renders allowlisted images inline', function () {
    ($this->serve)(($this->media)('Image/JPEG; foo=bar'))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Accept-Ranges', 'bytes')
        ->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'; frame-ancestors 'self'")
        ->assertStreamedContent('0123456789abcdefghij');
});

it('renders pdf inline without sandbox so the browser viewer works', function () {
    $response = ($this->serve)(($this->media)('application/pdf'));

    $response->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'self'");
    expect($response->headers->get('Content-Disposition'))->toStartWith('inline');
});

it('renders any audio inline', function () {
    $response = ($this->serve)(($this->media)('audio/ogg; codecs=opus'));

    $response->assertHeader('Content-Type', 'audio/ogg');
    expect($response->headers->get('Content-Disposition'))->toStartWith('inline');
});

it('answers a byte range with 206 and the exact bytes', function (string $range, string $bytes, string $contentRange) {
    ($this->serve)(($this->media)('video/mp4'), ['Range' => $range])
        ->assertStatus(206)
        ->assertHeader('Content-Range', $contentRange)
        ->assertHeader('Content-Length', (string) strlen($bytes))
        ->assertStreamedContent($bytes);
})->with([
    'start-end' => ['bytes=0-9', '0123456789', 'bytes 0-9/20'],
    'open end' => ['bytes=15-', 'fghij', 'bytes 15-19/20'],
    'suffix' => ['bytes=-5', 'fghij', 'bytes 15-19/20'],
    'end past size' => ['bytes=18-99', 'ij', 'bytes 18-19/20'],
]);

it('answers 416 when the range cannot be satisfied', function () {
    ($this->serve)(($this->media)('video/mp4'), ['Range' => 'bytes=50-60'])
        ->assertStatus(416)
        ->assertHeader('Content-Range', 'bytes */20');
});

it('sends the whole file for a multi-range', function () {
    ($this->serve)(($this->media)('video/mp4'), ['Range' => 'bytes=0-1,5-6'])
        ->assertOk()
        ->assertStreamedContent('0123456789abcdefghij');
});

it('returns 404 when the media is missing', function () {
    $message = ($this->media)('image/png');
    Storage::disk('local')->delete('whatsapp/media/file.bin');

    ($this->serve)($message);
})->throws(NotFoundHttpException::class);

it('returns 404 when the media was never downloaded', function () {
    $message = ($this->media)('image/png');
    $message->update(['local_media_path' => null]);

    ($this->serve)($message);
})->throws(NotFoundHttpException::class);

it('stores media with a content type that cannot render as html', function (string $declared, string $stored) {
    $disk = Mockery::mock();
    $disk->shouldReceive('put')->once()->withArgs(fn ($path, $contents, $options) => $options['mimetype'] === $stored
        && $options['ContentType'] === $stored
        && $options['metadata']['contentType'] === $stored);
    Storage::shouldReceive('disk')->andReturn($disk);

    app(MediaService::class)->store('<html><script>alert(1)</script></html>', $declared);
})->with([
    'html' => ['text/html', 'application/octet-stream'],
    'svg' => ['image/svg+xml', 'application/octet-stream'],
    'jpeg' => ['image/jpeg; x=y', 'image/jpeg'],
]);
