# Laravel WhatsApp Cloud API

A comprehensive Laravel package for integrating with the WhatsApp Cloud API. Supports sending and receiving messages, media handling, batch processing for AI agents, and multi-phone configurations.

## Features

- **Multi-Phone Support**: Manage multiple WhatsApp phone numbers with independent handlers
- **All Message Types**: Text, images, videos, audio, documents, stickers, locations, contacts, interactive buttons/lists, templates
- **Batch Processing**: Collect messages in time windows before processing (ideal for AI chatbots)
- **Media Handling**: Automatic download and storage of media files
- **Audio Transcription**: Built-in OpenAI Whisper integration for voice messages
- **Webhook Security**: HMAC-SHA256 signature verification
- **Event-Driven**: Observable events for all major operations
- **Queue Support**: Fully async processing pipeline with configurable queues

## Requirements

- PHP 8.2+
- Laravel 12.0+ (Laravel 11 reached end of security support in March 2026)

## Installation

```bash
composer require multek/laravel-whatsapp-cloud-api
```

Run the installation command:

```bash
php artisan whatsapp:install
```

This will publish the configuration file and migrations.

Run the migrations:

```bash
php artisan migrate
```

> Since v1.4.0 the package's migrations run automatically on `php artisan migrate` (loaded straight from vendor/), so future releases that add or change a migration no longer require re-publishing. If you ran `vendor:publish --tag=whatsapp-migrations` on an earlier version, delete those copies from `database/migrations` after upgrading: on the next `migrate` the package renames their rows in the `migrations` table to the vendor file names, so nothing runs twice and new migrations load normally. While the copies are still on disk they keep precedence on databases that already ran them, but a fresh database (`migrate:fresh`) refuses to run in that state and tells you to delete them. A hand-written equivalent under a different name is not recognized; rename its row in `migrations` to the package's file name. To opt out of vendor-loaded migrations entirely, call `WhatsAppServiceProvider::ignoreMigrations()` from your service provider's `register()` method.

## Configuration

### Environment Variables

Add these to your `.env` file:

```env
WHATSAPP_ACCESS_TOKEN=your_meta_access_token
WHATSAPP_WEBHOOK_VERIFY_TOKEN=your_webhook_verify_token
WHATSAPP_APP_SECRET=your_app_secret

# Optional: for audio transcription
OPENAI_API_KEY=your_openai_api_key

# Optional: queue settings
WHATSAPP_QUEUE_CONNECTION=redis
WHATSAPP_QUEUE_NAME=whatsapp
```

### Creating a Phone Configuration

Register each WhatsApp number as a row in `whatsapp_phones`:

```bash
php artisan whatsapp:phone:add support \
    --phone-id=your_meta_phone_number_id \
    --phone-number=+5511999999999 \
    --business-account-id=your_waba_id \
    --handler="App\WhatsApp\Handlers\SupportHandler" \
    --batch-window=3
```

Without `--token` the phone inherits `WHATSAPP_ACCESS_TOKEN`. Pass `--token` on its own to be
prompted for a token specific to this phone (it never shows up in your shell history), and rotate
it the same way later:

```bash
php artisan whatsapp:phone:update support --token
php artisan whatsapp:phone:list
```

Both commands also set the per-phone behaviour: `--display-name=`, `--processing-mode=batch|immediate`,
`--batch-max-messages=`, and the toggles `--transcription`/`--no-transcription`,
`--auto-typing`/`--no-auto-typing` and `--auto-download-media`/`--no-auto-download-media`.
Omitted flags keep the model default on `add`. Turn `--no-auto-typing` on when your handler sends
its own typing indicator, since auto typing fires on every inbound message before any handler runs:

```bash
php artisan whatsapp:phone:add suppliers --phone-id=... --phone-number=+5511988887777 \
    --business-account-id=... --display-name="Fornecedores" --transcription --no-auto-typing
```

`update` only touches the options you pass (`--phone-id`, `--phone-number`, `--business-account-id`,
`--token`, `--handler`, `--flow-handler`, `--batch-window`, the settings above, `--active`, `--inactive`); `--handler`
is checked to implement `MessageHandlerInterface` and `--flow-handler` to implement
`FlowHandlerInterface` at registration time; `list` shows whether a phone carries its
own token (never the token itself) and whether typing and transcription are on.

A phone's own token is encrypted at rest with your `APP_KEY`; `$phone->access_token` always reads it
back decrypted, and the token is hidden from `toArray()`/`toJson()`. Tokens stored in plaintext by earlier versions keep working and are encrypted the
next time their phone is saved. Rotating `APP_KEY` needs the old key in `APP_PREVIOUS_KEYS`, or the
stored tokens can no longer be read.

The remaining settings can be set on the model directly:

```php
use Multek\LaravelWhatsAppCloud\Models\WhatsAppPhone;

WhatsAppPhone::create([
    'key' => 'support',
    'phone_id' => 'your_meta_phone_number_id',
    'phone_number' => '+5511999999999',
    'business_account_id' => 'your_waba_id',
    'access_token' => null, // Uses default from config if null
    'handler' => \App\WhatsApp\Handlers\SupportHandler::class,
    'processing_mode' => 'batch', // or 'immediate'
    'batch_window_seconds' => 3,
    'auto_download_media' => true,
    'transcription_enabled' => true,
]);
```

### Webhook Setup

Configure your webhook URL in the Meta Developer Portal:

```
https://yourdomain.com/webhooks/whatsapp
```

The package handles both verification (GET) and incoming events (POST).

### Webhook Logging

All incoming webhook payloads are automatically stored in the `whatsapp_webhook_logs` table for debugging and auditing purposes. This helps you:

- Debug issues by inspecting the exact payload Meta sent
- Audit and replay webhooks if processing fails
- Analyze edge cases in payload structures

Configure retention in your `.env`:

```env
WHATSAPP_WEBHOOK_LOG_RETENTION_DAYS=30  # Default: 30 days
```

To prune old logs, add this to your `app/Console/Kernel.php` scheduler:

```php
use Multek\LaravelWhatsAppCloud\Models\WhatsAppWebhookLog;

protected function schedule(Schedule $schedule): void
{
    $schedule->command('model:prune', [
        '--model' => [WhatsAppWebhookLog::class],
    ])->daily();
}
```

Or run manually:

```bash
php artisan model:prune --model="Multek\LaravelWhatsAppCloud\Models\WhatsAppWebhookLog"
```

## Usage

### Sending Messages

```php
use Multek\LaravelWhatsAppCloud\Facades\WhatsApp;

// Send a text message
WhatsApp::phone('support')->sendText('+5511999999999', 'Hello!');

// Send with fluent builder
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->text('Hello World!')
    ->send();

// Send an image
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->image('https://example.com/image.jpg')
    ->caption('Check this out!') // stored in text_body, like the caption of received media
    ->send();

// Send a document by URL (or by a media id already uploaded to Meta)
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->document('https://example.com/file.pdf')
    ->filename('report.pdf')
    ->send();

// Send a local file: pass an UploadedFile or Illuminate\Http\File instead of a URL.
// The package uploads it to Meta, keeps a copy on the media disk and fills the media
// columns (media_id, media_mime_type, media_size, local_media_path, ...) before
// MessageSent fires; an audio file is transcribed like an inbound one when the phone
// has transcription enabled. queue() stores the copy right away and uploads from it
// when the job runs.
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->audio($request->file('voice_note'))
    ->send();

WhatsApp::phone('support')
    ->to('+5511999999999')
    ->document(new \Illuminate\Http\File(storage_path('app/pedido.pdf')))
    ->filename('pedido-corbi.pdf') // defaults to the file's own name
    ->send();

// Send interactive buttons
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->interactive()
    ->body('Please choose an option:')
    ->headerImage('https://example.com/welcome.jpg') // URL or uploaded media ID
    ->button('btn_yes', 'Yes')
    ->button('btn_no', 'No')
    ->send();

// Send a WhatsApp Flow (native in-conversation form)
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->flow('Complete your signup', flowId: '1234567890', cta: 'Sign up')
    ->flowToken('signup-42')            // optional, a UUID is generated otherwise
    ->flowScreen('WELCOME', ['name' => 'Rodrigo'])
    ->header('Signup')
    ->footer('Takes one minute')
    ->send();

// Send a location
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->location(-23.5505, -46.6333)
    ->name('Sao Paulo')
    ->address('Sao Paulo, Brazil')
    ->send();

// Send a template. Positional parameters are a list; named ones ({{customer_name}})
// use string keys and go out as Meta's parameter_name.
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->template('order_update')
    ->language('pt_BR')
    ->headerText('#42', name: 'order_id')        // or ->headerText('#42') for positional
    ->bodyParameters(['customer_name' => 'Marina'])
    ->copyCodeButton(0, 'CORBI10')                // index = the button's position in the template
    ->urlButton(1, 'PED-42')
    ->quickReplyButton(2, 'talk_to_human')
    ->send();

// Template media headers take a file (uploaded to Meta, sent by id, kept on the media disk
// like any outbound media), a Meta media id (digits only) or a URL.
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->template('quote_ready')
    ->headerDocument($request->file('quote'), 'Orçamento.pdf')
    ->send();

// Anything the helpers don't cover: pass components exactly as Meta documents them.
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->template('flash_sale')
    ->components([
        ['type' => 'limited_time_offer', 'parameters' => [
            ['type' => 'limited_time_offer', 'limited_time_offer' => ['expiration_time_ms' => 1767225600000]],
        ]],
    ])
    ->send();

// buttonParameters([1 => 'PED-42']) still works for URL buttons: its keys are the button indexes.

// Send inside an existing conversation (addresses its contact and links the message to it)
WhatsApp::phone('support')
    ->conversation($conversation)
    ->text('Following up on your order')
    ->send();

// React to a message: the recipient is resolved from the stored message
// (sender of an inbound message, destination of an outbound one)
WhatsApp::phone('support')->sendReaction('wamid.HBgL...', '👍');
WhatsApp::phone('support')->removeReaction('wamid.HBgL...');

// Reacting to a message that is not stored locally requires the recipient
WhatsApp::phone('support')->sendReaction('wamid.HBgL...', '👍', to: '+5511999999999');

// Reply to a specific message, quoting it. Works on send() and queue()
WhatsApp::phone('support')
    ->to('+5511999999999')
    ->replyTo('wamid.HBgL...')
    ->text('Got your quote, thanks')
    ->send();
```

`replyTo()` throws when combined with `reaction()`, because Meta doesn't allow a reaction as a
contextual reply. A template can be sent with it, but Meta delivers the template without the quoted
bubble. It also throws for a `pending_` or `unknown_` id, because a queued message has no WhatsApp
id until its job has sent it. Sending with it needs the package's `WhatsAppClient`, which is what
`WhatsApp::phone()` always uses.

A sent template's `template_parameters` column records what was sent, in Meta's shape:
`header` is Meta's header parameter (e.g. `{type: 'document', document: {id, filename}}`),
`body` is the list of body parameters and `buttons` the list of button components. Rows
recorded before this version keep the old shape (`header` a string, `body` a list of strings,
`buttons` as `[index => text]`), so readers of that column should accept both. A message queued with a header file has no `id` in its
header until the send job uploads the file (`{type: 'image', image: {}}` or
`{type: 'document', document: {filename}}` while pending).

Every outbound message is linked to a `WhatsAppConversation`, resolved from the sending phone and
the normalized recipient (created if none exists, so inbound and outbound land on the same thread),
and `send()` fires `MessageSent` once the API call succeeds. `queue()` links the pending message the
same way and fires `MessageSent` from the job after delivery.

### Business Profile (photo, about, description)

The profile lives at Meta, per phone number. Read it as customers see it — cached for
`whatsapp.profile_cache_hours` (default 6h, below the lifetime of Meta's CDN picture URLs):

```php
$profile = WhatsApp::phone('support')->profile();          // cached
$profile = WhatsApp::phone('support')->profile(fresh: true); // bypass cache
$profile['profile_picture_url'];

// Never throws: logs a warning and returns null on failure, then skips Meta for
// whatsapp.profile_failure_cache_minutes (default 5). profile(fresh: true) and updates reset it.
$url = WhatsApp::phone('support')->profilePictureUrl();

WhatsApp::phone('support')->updateProfile(['about' => 'Atendimento 8h-18h']);
WhatsApp::phone('support')->updateProfilePicture('/path/logo.jpg'); // needs WHATSAPP_APP_ID
```

Updates made through the package clear the cache. Changes made elsewhere (WhatsApp Business app,
Business Manager) show up when the cache expires or with `profile(fresh: true)`.

### Creating a Message Handler

Create a handler class that implements `MessageHandlerInterface`:

```php
namespace App\WhatsApp\Handlers;

use Multek\LaravelWhatsAppCloud\Contracts\MessageHandlerInterface;
use Multek\LaravelWhatsAppCloud\DTOs\IncomingMessageContext;

class SupportHandler implements MessageHandlerInterface
{
    public function handle(IncomingMessageContext $context): void
    {

        // Check for processing errors (failed media downloads or transcriptions)
        if ($context->hasFailedMediaDownloads()) {
            $context->reply(__('whatsapp.media_download_failed'));
            return;
        }

        if ($context->hasFailedTranscriptions()) {
            $context->reply(__('whatsapp.transcription_failed'));
            return;
        }

        // Or check for any processing error generically
        if ($context->hasProcessingErrors()) {
            foreach ($context->getProcessingErrors() as $message) {
                Log::warning('Processing error', [
                    'message_id' => $message->id,
                    'error' => $message->error_message,
                ]);
            }
            $context->reply(__('whatsapp.processing_error'));
            return;
        }

        // Get text content from all messages in the batch
        $textContent = $context->getTextContent();

        // Get media files (already downloaded)
        $mediaMessages = $context->getMedia();

        // Get audio transcriptions
        $transcriptions = $context->getTranscriptions();

        // Access the conversation
        $conversation = $context->conversation;
        $contactPhone = $conversation->contact_phone;

        // Reply to the user
        $context->reply('Thanks for your message! We will get back to you soon.');

        // Or use the fluent builder for complex replies
        $context->replyWith()
            ->text('Here is your summary:')
            ->send();
    }
}
```

### Working with Message Content

Each message type has a typed DTO accessible via `getTypedContent()`:

```php
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\TextContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\ImageContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\LocationContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\InteractiveReplyContent;
use Multek\LaravelWhatsAppCloud\DTOs\MessageContent\FlowResponseContent;

foreach ($context->messages as $message) {
    $content = $message->getTypedContent();

    if ($content instanceof TextContent) {
        $text = $content->body;
    }

    if ($content instanceof ImageContent) {
        $mediaId = $content->mediaId;
        $caption = $content->caption;
        $localPath = $message->local_media_path;
    }

    if ($content instanceof LocationContent) {
        $lat = $content->latitude;
        $lng = $content->longitude;
        $name = $content->name;
    }

    if ($content instanceof InteractiveReplyContent) {
        $buttonId = $content->id;
        $buttonTitle = $content->title;
    }

    if ($content instanceof FlowResponseContent) {
        $submitted = $content->data;          // decoded response_json
        $email = $content->get('email');
        $flowToken = $content->flowToken;
    }
}
```

When the contact replies to an earlier message, its wamid is stored in `reply_to_message_id` (also
set on outbound messages sent with `replyTo()`). The `repliedTo` relation returns that message, or
`null` when it isn't stored locally, so check the column to tell "not a reply" from "not stored":

```php
if ($message->reply_to_message_id !== null) {
    $quoted = $message->repliedTo; // e.g. the PDF the supplier marked
}
```

### Serving Media

The mime type of inbound media is chosen by the contact: anyone can send a document as
`text/html` or `image/svg+xml`. Never serve it from a public disk or `Storage::url()`, and never
stream it with `media_mime_type` as the Content-Type, or that HTML runs on your origin.

Put `mediaResponse()` behind your own route and authorization:

```php
Route::get('/admin/whatsapp/media/{message}', function (Request $request, WhatsAppMessage $message) {
    Gate::authorize('view-whatsapp-inbox');

    return $message->mediaResponse($request);
})->middleware('auth');
```

It answers 404 when the file is missing, renders `image/jpeg|png|webp|gif`, `video/mp4`,
`application/pdf` and `audio/*` inline and downloads everything else, always sends
`Content-Security-Policy: sandbox; default-src 'none'` (without `sandbox` for PDFs, so the browser
viewer works), `X-Content-Type-Options: nosniff` and `X-Frame-Options: SAMEORIGIN`, and honors
single byte ranges so `<video>`/`<audio>` play and seek in every browser.

### Receiving WhatsApp Flow Responses

When the user submits a Flow, WhatsApp sends an `nfm_reply` interactive message. The
package decodes the `response_json` payload for you:

```php
public function handle(IncomingMessageContext $context): void
{
    foreach ($context->getFlowResponses() as $message) {
        $data = $message->getFlowData();   // ['flow_token' => ..., 'name' => ..., ...]

        User::create([
            'name' => $data['name'],
            'email' => $data['email'],
        ]);
    }

    // Or grab the decoded payload of every flow in the batch at once
    $payloads = $context->getFlowData();
}
```

The `flow_token` you set with `->flowToken()` is echoed back inside the response data,
so you can correlate a submission with whatever you were collecting.

### Endpoint-Backed (`data_exchange`) Flows

Flows whose screens call back to your server between steps need the encrypted
data-exchange endpoint.

**1. Generate a key pair and upload the public half to Meta:**

```bash
php artisan whatsapp:flow-key generate
```

Store the private key in `WHATSAPP_FLOW_PRIVATE_KEY` (an inline PEM or a path to a key
file), then:

```bash
php artisan whatsapp:flow-key upload --phone=support
```

**2. Enable the endpoint** with `WHATSAPP_FLOW_ENDPOINT_ENABLED=true`. It is served at
`webhooks/whatsapp/flow` and answers `404` while disabled. Register that URL as the
endpoint URI of your Flow in the WhatsApp Manager.

**3. Write a handler** implementing `FlowHandlerInterface` and point
`whatsapp.flows.handler` at it. Health checks (`ping`) and client error notifications are
answered by the package and never reach your handler.

```php
use Multek\LaravelWhatsAppCloud\Contracts\FlowHandlerInterface;
use Multek\LaravelWhatsAppCloud\DTOs\Flows\FlowRequest;
use Multek\LaravelWhatsAppCloud\DTOs\Flows\FlowResponse;

class SignupFlowHandler implements FlowHandlerInterface
{
    public function handle(FlowRequest $request): FlowResponse
    {
        if ($request->screen === 'SIGNUP') {
            $user = User::create([
                'name' => $request->get('name'),
                'email' => $request->get('email'),
            ]);

            return FlowResponse::complete($request->flowToken, ['user_id' => $user->id]);
        }

        return FlowResponse::screen('SIGNUP', ['countries' => Country::pluck('name')]);
    }
}
```

Send the flow with `->flowDataExchange()` so the first screen calls your endpoint.

Inside a handler:

- `$request->isInit()`, `isBack()` and `isDataExchange()` tell the actions apart.
- `FlowResponse::error('SCREEN', 'CNPJ inválido')` keeps the user on a screen and sets
  `error_message` for the flow JSON to show.
- Throwing `FlowTokenException::noLongerValid('Pedido já realizado')` answers `427`: WhatsApp
  shows the message and disables that flow message's button.

**How it is secured:** Meta signs every endpoint request. While `whatsapp.webhook.app_secret`
is set, a missing or wrong `X-Hub-Signature-256` is answered with `432`. Any payload that
fails to decrypt is answered with `421`, which makes Meta refresh the public key. Use one
key pair for every phone: the encrypted request does not say which number it is for, so the
endpoint could not choose between per-phone keys.

### Synced Flows and Flow Sessions

Meta's endpoint requests carry only the `flow_token`. They do not say which phone, which
conversation or which flow they belong to. So every flow the package sends records a
**flow session** (`whatsapp_flow_sessions`) mapping its token to the outbound message, its
phone and conversation, and the synced flow when there is one.

**Mirror your flows** from Meta, per phone, like templates:

```bash
php artisan whatsapp:sync-flows --phone=vendas
```

Rows in `whatsapp_flows` hold Meta's `name`, `status`, `categories` and `validation_errors`.
The sync never touches the columns that belong to your app: `handler`, `single_use` and
`session_ttl_hours`. A flow no longer returned by Meta is marked `DELETED`, not removed.

**Send a flow by name.** The flow id is resolved through the current phone, and a flow with
a `handler` opens with `data_exchange`:

```php
WhatsAppFlow::query()
    ->where('whatsapp_phone_id', $phone->id)
    ->where('name', 'criar_pedido')
    ->update(['handler' => CriarPedidoFlow::class]);

$context->replyWith()
    ->flowNamed('criar_pedido', 'Vamos abrir seu pedido', 'Abrir pedido')
    ->send();
```

**Know who is on the other side.** The handler is chosen in this order:

1. The flow's own `whatsapp_flows.handler`.
2. The sending phone's default, `whatsapp_phones.flow_handler`, set with
   `php artisan whatsapp:phone:update vendas --flow-handler="App\WhatsApp\VendasFlows"`.
   It works like the phone's message `handler`, so two WABAs in one app can route differently.
3. `whatsapp.flows.handler`.

`flowNamed()` switches to `data_exchange` only for a flow with its own `handler`. When you
rely on the phone default, call `->flowDataExchange()` yourself.

The handler receives the session:

```php
public function handle(FlowRequest $request): FlowResponse
{
    $request->conversation();  // WhatsAppConversation behind the token
    $request->phone();         // WhatsAppPhone that sent the flow
    $request->flow();          // WhatsAppFlow, when it was synced
    $request->session()->remember($request->data);  // keep data between screens

    // ...
}
```

All of these are `null` for tokens the package did not send, such as flows sent before
upgrading or through the raw client. Those requests still reach the configured handler.

**Single use and expiry.** A completed session refuses further requests with `427`, so a
flow message creates one order, not two. To let the user start over, send a new flow
message, which gets a new token. Configure it like this:

| Config | Default | Per-flow override |
|--------|---------|-------------------|
| `whatsapp.flows.single_use` | `true` | `whatsapp_flows.single_use` |
| `whatsapp.flows.session_ttl_hours` | `null` (never expires) | `whatsapp_flows.session_ttl_hours` |
| `whatsapp.flows.token_no_longer_valid_message` | package default | — |

Single use is enforced per token. Reusing a fixed `->flowToken()` across sends restarts its
session on the newest message.

**Completion.** `FlowResponse::complete()` stores its params as the session `result`. When
the `nfm_reply` arrives, the package links it to the session, marks the session completed
(static flows keep the submitted data as `result`) and fires `FlowCompleted`. Static flows
never reach the endpoint, so a second submission of a single-use flow message is filtered
there instead. In a message handler:

```php
foreach ($context->getCompletedFlows() as $session) {
    $session->flow?->name;  // 'criar_pedido'
    $session->result;       // ['pedido_id' => 123]
}
```

### Brazilian 9th Digit

Meta delivers Brazilian mobile `wa_id`s without the 9th digit (`558291111097`) while apps usually
store them with it (`5582991111097`). The package resolves both forms to one conversation and,
once an inbound message arrives, keeps Meta's `wa_id` as `contact_phone`. Landlines (subscriber
starting 2-5) and non-BR numbers are never matched across forms.

To match a contact under either form in your own queries:

```php
use Multek\LaravelWhatsAppCloud\Support\PhoneNumberHelper;

PhoneNumberHelper::variants('5582991111097'); // ['+5582991111097', '+558291111097']

WhatsAppConversation::where('whatsapp_phone_id', $phone->id)
    ->forContact('5582991111097')
    ->latest()
    ->first();
```

Conversations split before this was handled can be merged with
`php artisan whatsapp:merge-br-duplicate-conversations` (see Console Commands).

### Listening to Events

```php
use Multek\LaravelWhatsAppCloud\Events\MessageReceived;
use Multek\LaravelWhatsAppCloud\Events\BatchProcessed;
use Multek\LaravelWhatsAppCloud\Events\MediaDownloaded;

// In your EventServiceProvider or using Event facade
Event::listen(MessageReceived::class, function (MessageReceived $event) {
    Log::info('New message from: ' . $event->message->from);
});

Event::listen(BatchProcessed::class, function (BatchProcessed $event) {
    Log::info('Batch processed with ' . $event->batch->messages->count() . ' messages');
});

Event::listen(MediaDownloaded::class, function (MediaDownloaded $event) {
    Log::info('Media saved to: ' . $event->message->local_media_path);
});
```

### Available Events

| Event | Description |
|-------|-------------|
| `MessageReceived` | When a message arrives at webhook |
| `MessageFiltered` | When a message type is not allowed |
| `MessageReady` | When media/transcription complete |
| `BatchReady` | When batch is about to be processed |
| `BatchProcessed` | After handler completes |
| `MessageSent` | When outbound message is sent |
| `MessageDelivered` | When message is delivered |
| `MessageRead` | When message is read |
| `MessageFailed` | When message send fails |
| `FlowCompleted` | When a flow the package sent is submitted (`nfm_reply`) |
| `MediaDownloaded` | After media saved locally |
| `AudioTranscribed` | After audio transcribed |
| `AudioTranscriptionFailed` | After transcription retries are exhausted (reason in `error_message`) |

### Message Pricing

Meta reports the **billing classification** of every outbound message on its status
webhooks, but never the amount charged. The package stores that classification on
`whatsapp_messages` and estimates the cost from a configurable rate card.

Columns populated from the `sent`/`delivered`/`read` status webhook:

| Column | Source | Example |
|--------|--------|---------|
| `pricing_billable` | `pricing.billable` | `true` |
| `pricing_model` | `pricing.pricing_model` | `PMP` (per-message) or `CBP` (legacy per-conversation) |
| `pricing_category` | `pricing.category` | `marketing`, `utility`, `authentication`, `service` |
| `pricing_type` | `pricing.type` | `regular`, `free_customer_service`, `free_entry_point` |
| `meta_conversation_id` | `conversation.id` | Meta's conversation identifier |
| `conversation_origin` | `conversation.origin.type` | `marketing`, `user_initiated`, ... |
| `conversation_expires_at` | `conversation.expiration_timestamp` | End of the pricing window |

Configure the rate card in `config/whatsapp.php` under `pricing.rates`, keyed by
E.164 dial-code prefix (longest match wins, `default` as fallback):

```php
'pricing' => [
    'currency' => 'USD',
    'rates' => [
        // Brazil, USD rate card effective 2026-10-01
        '55' => ['marketing' => 0.0625, 'utility' => 0.0068, 'authentication' => 0.0068, 'service' => 0.0068],
    ],
],
```

When a status webhook carries pricing, the cost is computed against the rate card and
frozen on the message (`cost`, `cost_currency`), so later rate card changes do not
rewrite history. Messages without a frozen cost fall back to the current rate card.

The cost is the **list (tier 1) rate**, an upper bound. Meta discounts utility and
authentication by monthly volume tiers counted across the whole business portfolio,
and webhooks do not report the tier, so the actual charge can be lower. Keep
`pricing.currency` and the rates in your WABA's billing currency (e.g. the BRL rate
card for a BRL WABA); Meta does not convert between them.

Then read the estimate on any message:

```php
$message->isBillable();     // true, false, or null if no status webhook with pricing yet
$message->estimatedCost();  // 0.0625, 0.0 for non-billable or free_* types, or null when no rate is configured

// Monthly spend per category for one phone
WhatsAppMessage::where('whatsapp_phone_id', $phone->id)
    ->whereBetween('sent_at', [$start, $end])
    ->groupBy('pricing_category')
    ->selectRaw('pricing_category, sum(cost) as total')
    ->pluck('total', 'pricing_category');
```

Since 2026-10-01 Meta bills **service messages** (free-form replies inside the 24h
customer service window): each business phone number gets 1,000 free per month, and
every service message after that is billed at the market's service rate. The package
does not count the allowance itself; it relies on Meta's `pricing.billable` and
`pricing.type` (`free_customer_service`, `free_entry_point`) on each status webhook.
A market or category missing from the rate card returns `null`, never "free".

Always verify the shipped rates against Meta's current rate card
(<https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing>). For exact billed amounts
use the WABA `pricing_analytics` Graph API endpoint, which reports cost aggregated by
day, country and category.

## Processing Modes

### Batch Mode (Default)

Messages are collected in a time window before being processed together. Ideal for AI chatbots that need context from multiple messages.

```php
'processing_mode' => 'batch',
'batch_window_seconds' => 3,  // Wait 3 seconds after last message
'batch_max_messages' => 10,   // Process after 10 messages regardless of time
```

### Immediate Mode

Each message is processed immediately as it arrives.

```php
'processing_mode' => 'immediate',
```

## Batch Processing Architecture

Understanding how messages flow through the system helps configure it correctly.

### Flow Diagram

```
┌─────────────────────────────────────────────────────────────────────────────────┐
│                           MESSAGE PROCESSING FLOW                               │
└─────────────────────────────────────────────────────────────────────────────────┘

  WhatsApp User                        Your Server
       │
       │  Sends message (text, audio, image, etc.)
       ▼
┌──────────────┐
│   Meta API   │──────────────────────────────────────────────────────────────────┐
└──────────────┘                                                                  │
                                                                                  ▼
                                                                    ┌──────────────────────┐
                                                                    │  WebhookController   │
                                                                    │  (validates sig)     │
                                                                    └──────────┬───────────┘
                                                                               │
                                                                               ▼
                                                                    ┌──────────────────────┐
                                                                    │  WebhookProcessor    │
                                                                    │  • Creates Message   │
                                                                    │  • Creates Convo     │
                                                                    └──────────┬───────────┘
                                                                               │
                                                                               ▼
                                                              ┌────────────────────────────────┐
                                                              │ WhatsAppProcessIncomingMessage │
                                                              │ (Job - runs async on queue)    │
                                                              └────────────────┬───────────────┘
                                                                               │
                                              ┌────────────────────────────────┴────────────────────────────────┐
                                              │                                                                 │
                                              ▼                                                                 ▼
                                    ┌───────────────────┐                                             ┌───────────────────┐
                                    │  IMMEDIATE MODE   │                                             │    BATCH MODE     │
                                    └─────────┬─────────┘                                             └─────────┬─────────┘
                                              │                                                                 │
                                              │                                                                 ▼
                                              │                                                   ┌───────────────────────────┐
                                              │                                                   │ Find/Create Batch         │
                                              │                                                   │ • Atomic transaction      │
                                              │                                                   │ • Lock for update         │
                                              │                                                   │ • Set process_after       │
                                              │                                                   └─────────────┬─────────────┘
                                              │                                                                 │
                                              └─────────────────────────┬───────────────────────────────────────┘
                                                                        │
                                                           ┌────────────┴────────────┐
                                                           │                         │
                                                           ▼                         ▼
                                                   ┌───────────────┐         ┌───────────────┐
                                                   │  Has Media?   │         │   No Media    │
                                                   │     YES       │         │               │
                                                   └───────┬───────┘         └───────┬───────┘
                                                           │                         │
                                                           ▼                         │
                                              ┌────────────────────────┐             │
                                              │ WhatsAppDownloadMedia  │             │
                                              │ (Job - downloads file) │             │
                                              └────────────┬───────────┘             │
                                                           │                         │
                                              ┌────────────┴────────────┐            │
                                              │                         │            │
                                              ▼                         ▼            │
                                      ┌───────────────┐         ┌───────────────┐    │
                                      │ Audio + Trans │         │  Other Media  │    │
                                      │   Enabled?    │         │   or Failed   │    │
                                      └───────┬───────┘         └───────┬───────┘    │
                                              │                         │            │
                                              ▼                         │            │
                                 ┌─────────────────────────┐            │            │
                                 │ WhatsAppTranscribeAudio │            │            │
                                 │ (Job - calls OpenAI)    │            │            │
                                 └────────────┬────────────┘            │            │
                                              │                         │            │
                                              └────────────┬────────────┴────────────┘
                                                           │
                                                           ▼
                                              ┌────────────────────────┐
                                              │   message.markAsReady  │
                                              │   status = 'ready'     │
                                              └────────────┬───────────┘
                                                           │
                                                           ▼
                                              ┌────────────────────────┐
                                              │ WhatsAppCheckBatchReady│◄─────────── Scheduled check
                                              │ • All messages ready?  │             (process_after + 1s)
                                              │ • Window elapsed?      │
                                              │ • Max messages?        │
                                              └────────────┬───────────┘
                                                           │
                                          ┌────────────────┴────────────────┐
                                          │                                 │
                                          ▼                                 ▼
                                  ┌───────────────┐                 ┌───────────────┐
                                  │  NOT READY    │                 │    READY!     │
                                  │ (still proc.) │                 │               │
                                  └───────┬───────┘                 └───────┬───────┘
                                          │                                 │
                                          ▼                                 ▼
                                ┌──────────────────┐             ┌──────────────────────┐
                                │ Re-check in 5s   │             │  WhatsAppProcessBatch │
                                │ (max 10 min)     │             │  • Chronological lock │
                                └──────────────────┘             │  • Calls your Handler │
                                                                 └──────────┬───────────┘
                                                                            │
                                                                            ▼
                                                                 ┌──────────────────────┐
                                                                 │  YourHandler::handle │
                                                                 │  (your business code)│
                                                                 └──────────────────────┘
```

### Key Concepts

**Batch Window** (`batch_window_seconds`): Time to wait after the *last* message before processing. Each new message resets this timer, allowing users to send multiple messages that get grouped together.

**Max Window** (`batch_max_window_seconds`): Maximum total time a batch can stay open. Prevents infinite extension when users keep sending messages. After this time, the batch processes regardless of new messages.

**Process After**: The timestamp when a batch becomes eligible for processing. This is the *minimum* wait time - if messages are still downloading/transcribing, the batch waits until they're ready.

**Message Status Flow**:
```
received → processing → ready → processed
              │
              └──► (downloading media / transcribing audio)
```

**Batch Status Flow**:
```
collecting → processing → completed
                │
                └──► failed (timeout or error)
```

### Timing Configuration

| Config | Default | Description |
|--------|---------|-------------|
| `batch_window_seconds` | `3` | Seconds to wait after last message. Resets with each new message. |
| `batch_max_window_seconds` | `30` | Maximum seconds a batch can stay open. Hard limit. |
| `batch_max_messages` | `10` | Process immediately when this many messages are collected. |

### Safety Mechanisms

**1. Atomic Batch Creation**: Batch creation and message association happen in a database transaction with row locking, preventing race conditions when multiple messages arrive simultaneously.

**2. Chronological Processing**: Batches for the same conversation are processed in order. Batch #2 waits for Batch #1 to complete, ensuring message ordering.

**3. Timeout Protection** (10 minutes): If media download or transcription takes too long, messages are force-marked as ready with error flags. The batch processes with available data rather than waiting forever.

**4. Graceful Degradation**: Failed downloads or transcriptions don't block processing. Your handler receives the messages with error flags so you can decide how to respond.

### Example Scenarios

**Scenario 1: User sends 3 quick texts**
```
00:00 - "Hi"        → Batch created, process_after = 00:03
00:01 - "I need"    → Added to batch, process_after = 00:04
00:02 - "help"      → Added to batch, process_after = 00:05
00:05 - Window elapsed, all ready → Handler receives 3 messages
```

**Scenario 2: User sends text + audio (with transcription)**
```
00:00 - "Check this" (text)  → Batch created, message ready
00:01 - [2min audio]         → Added to batch, starts download
00:04 - Window elapsed BUT audio still processing → Waits
00:15 - Download complete    → Starts transcription
00:25 - Transcription done   → Message ready
00:25 - All ready            → Handler receives text + audio with transcription
```

**Scenario 3: User keeps sending messages (max window protection)**
```
00:00 - Msg 1 → Batch created, process_after = 00:03
00:02 - Msg 2 → process_after = 00:05
00:04 - Msg 3 → process_after = 00:07
...
00:28 - Msg 15 → process_after would be 00:31, BUT max_window (30s) caps it at 00:30
00:30 - Max window reached → Handler receives all 15 messages
```

**Scenario 4: Slow transcription with timeout**
```
00:00 - [Long audio]         → Batch created, starts download
03:00 - Download complete    → Starts transcription
10:00 - TIMEOUT (10 min)     → Message forced to ready with error
10:00 - Handler receives message with transcription_status = 'failed'
```

### Recommended Configurations

**For AI Chatbots** (collect context):
```php
'batch_window_seconds' => 5,       // Wait for user to finish typing
'batch_max_window_seconds' => 60,  // Allow longer conversations
'batch_max_messages' => 20,        // Higher limit for context
'transcription_enabled' => true,   // Understand voice messages
```

**For Quick Support Bots** (fast responses):
```php
'batch_window_seconds' => 2,       // Quick turnaround
'batch_max_window_seconds' => 15,  // Don't wait too long
'batch_max_messages' => 5,         // Process smaller batches
```

**For Immediate Processing** (no batching):
```php
'processing_mode' => 'immediate',  // Each message processed alone
```

## Message Type Filtering

Control which message types are accepted:

```php
// In config/whatsapp.php or per-phone in database
'allowed_message_types' => ['text', 'image', 'audio'], // Only these types
'allowed_message_types' => ['*'],  // All types (default)

// What to do with disallowed types
'on_disallowed_type' => 'ignore',     // Silently ignore
'on_disallowed_type' => 'auto_reply', // Send configured reply
'disallowed_type_reply' => 'Sorry, we only accept text messages.',
```

## Console Commands

```bash
# Install the package
php artisan whatsapp:install

# Register, change and list phone numbers (pass --token alone to be prompted for it)
php artisan whatsapp:phone:add support --phone-id=123 --phone-number=+5511999999999 --business-account-id=456 --handler="App\WhatsApp\Handlers\SupportHandler"
php artisan whatsapp:phone:update support --token
php artisan whatsapp:phone:list

# Sync message templates from Meta (follows every page; if Meta returns an error, nothing is
# changed for that phone and the command reports it and exits with failure; queued syncs
# via --queue are retried. Templates are never disabled by mistake)
php artisan whatsapp:sync-templates

# Mirror WhatsApp Flows from Meta into whatsapp_flows (same options as sync-templates)
php artisan whatsapp:sync-flows

# Push the templates and Flows kept in your repo to a phone's business account (see below)
php artisan whatsapp:publish --phone=support

# Process stale/stuck batches (runs automatically every 5 min)
php artisan whatsapp:process-stale-batches

# Merge conversations split by the Brazilian 9th digit into the row holding Meta's wa_id
# (new messages already resolve to one conversation; this cleans up older pairs)
php artisan whatsapp:merge-br-duplicate-conversations --dry-run

# Generate the RSA key pair for endpoint-backed Flows
php artisan whatsapp:flow-key generate

# Upload the Flow public key to Meta for a phone
php artisan whatsapp:flow-key upload --phone=support

# Smoke-test a flow against real traffic
php artisan whatsapp:flow-test send --phone=support --flow-id=123 --to=5511999999999
php artisan whatsapp:flow-test ping
```

`whatsapp:publish` is the opposite of the sync commands: it reads one `.json` per template
from `resources/whatsapp/templates` and one per Flow from `resources/whatsapp/flows` (both
paths are in `whatsapp.publish`) and sends them to the business account of `--phone`. The
file name is the template or Flow name.

- **Templates** hold Meta's create payload (`language`, `category`, `components`...). They are
  only created: one that already exists in that language is left as it is, because Meta
  reviews every edit. Give the file its own `"name"` to keep several languages of a template.
- **Flows** hold the Flow JSON. A new one is created as a draft; an existing draft gets its
  JSON replaced. A Flow that is no longer a draft (published, deprecated...) is left as it is,
  because Meta allows no more edits: ship the change under a new name. Flows that declare
  `data_api_version` also get their endpoint set to `APP_URL` + the webhook path +
  `whatsapp.flows.endpoint_path`, so a changed URL (ngrok) is one command away; `APP_URL` must
  be https. The endpoint is never removed: if a Flow stops using one, clear it in WhatsApp
  Manager. Meta's validation errors for the JSON are printed as warnings.

```bash
php artisan whatsapp:publish --phone=support --dry-run          # show what would change
php artisan whatsapp:publish --phone=support --only=order_update --only=checkout
php artisan whatsapp:publish --phone=support --flow-category=SIGN_UP   # for newly created Flows
php artisan whatsapp:publish --phone=support --publish-flows    # Meta allows no edits afterwards
```

What Meta refuses is reported per item without stopping the others, and the command exits
with failure. It ends by syncing the phone's templates and Flows back from Meta, like
`whatsapp:sync-templates` and `whatsapp:sync-flows` do.

`whatsapp:flow-test send` delivers a real flow message (in `draft` mode by default, so the
flow does not need publishing) and prints the wamid Meta returned, or the Graph API error
if it was rejected. `whatsapp:flow-test ping` encrypts a health check the way Meta does and
posts it to your own endpoint, proving the private key, the route and the response
encryption line up — a `421` there means the configured key does not match the one
uploaded to Meta.

## Queue Configuration

The package uses Laravel's queue system for async processing. Configure in `config/whatsapp.php`:

```php
'queue' => [
    'connection' => env('WHATSAPP_QUEUE_CONNECTION'), // null uses default
    'queue' => env('WHATSAPP_QUEUE_NAME', 'default'),
],
```

Make sure to run your queue worker:

```bash
php artisan queue:work --queue=whatsapp
```

## Testing

```bash
./vendor/bin/pest
```

## License

MIT License. See [LICENSE](LICENSE) for details.
