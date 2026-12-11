<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Multek\LaravelWhatsAppCloud\Models\WhatsAppFlow;
use Multek\LaravelWhatsAppCloud\Models\WhatsAppPhone;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/whatsapp-publish-'.uniqid();
    File::ensureDirectoryExists("{$this->dir}/templates");
    File::ensureDirectoryExists("{$this->dir}/flows");

    $template = ['language' => 'pt_BR', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Oi']]];
    File::put("{$this->dir}/templates/order_update.json", json_encode($template));
    File::put("{$this->dir}/templates/welcome.json", json_encode($template));
    File::put("{$this->dir}/flows/checkout.json", json_encode(['version' => '7.0', 'data_api_version' => '3.0', 'screens' => [['id' => 'CART']]]));
    File::put("{$this->dir}/flows/survey.json", json_encode(['version' => '7.0', 'screens' => [['id' => 'RATE']]]));
    File::put("{$this->dir}/flows/signup.json", json_encode(['version' => '7.0', 'data_api_version' => '3.0', 'screens' => [['id' => 'FORM']]]));

    config([
        'app.url' => 'https://example.ngrok-free.app',
        'whatsapp.publish.templates_path' => "{$this->dir}/templates",
        'whatsapp.publish.flows_path' => "{$this->dir}/flows",
    ]);

    WhatsAppPhone::create([
        'key' => 'test',
        'phone_id' => 'PHONE1',
        'phone_number' => '+15551234567',
        'business_account_id' => 'WABA1',
        'access_token' => 'phone_token',
        'is_active' => true,
    ]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

/**
 * Fakes Meta: the template `welcome` (pt_BR) and the flow `signup` (F2) already exist.
 *
 * @param  array<string, array{0: array<string, mixed>, 1?: int}>  $overrides  "METHOD /path" => [body, status]
 */
function fakeMetaForPublish(array $overrides = []): void
{
    Http::fake(function (Request $request) use ($overrides) {
        $key = $request->method().' '.preg_replace('#^/v[\d.]+#', '', (string) parse_url($request->url(), PHP_URL_PATH));

        if (isset($overrides[$key])) {
            return Http::response(...$overrides[$key]);
        }

        return match ($key) {
            'GET /WABA1/message_templates' => Http::response(['data' => [
                ['id' => 'T9', 'name' => 'welcome', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => []],
                ['id' => 'T8', 'name' => 'order_update_old', 'language' => 'pt_BR', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => []],
            ]]),
            'GET /WABA1/flows' => Http::response(['data' => [['id' => 'F2', 'name' => 'signup', 'status' => 'DRAFT']]]),
            'POST /WABA1/message_templates' => Http::response(['id' => 'T1', 'status' => 'PENDING']),
            'POST /WABA1/flows' => Http::response(['id' => 'F1', 'validation_errors' => []]),
            default => Http::response(['success' => true]),
        };
    });
}

/** @return list<Request> */
function metaPostsTo(string $path): array
{
    return Http::recorded()
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => $request->method() === 'POST' && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), $path))
        ->values()
        ->all();
}

it('creates the missing templates and leaves the ones Meta already has', function () {
    fakeMetaForPublish();

    $this->artisan('whatsapp:publish', ['--phone' => 'test'])
        ->expectsOutputToContain('Template welcome: already on Meta (APPROVED)')
        ->assertSuccessful();

    $posts = metaPostsTo('/WABA1/message_templates');

    // order_update_old on Meta is another template, so order_update is still created
    expect($posts)->toHaveCount(1)
        ->and($posts[0]['name'])->toBe('order_update')
        ->and($posts[0]['language'])->toBe('pt_BR')
        ->and($posts[0]['components'][0]['type'])->toBe('BODY')
        ->and($posts[0]->hasHeader('Authorization', 'Bearer phone_token'))->toBeTrue();
});

it('creates a template whose name exists only in another language', function () {
    fakeMetaForPublish();
    File::put("{$this->dir}/templates/welcome.en.json", json_encode(['name' => 'welcome', 'language' => 'en_US', 'category' => 'MARKETING', 'components' => []]));

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--only' => ['welcome.en']])->assertSuccessful();

    expect(metaPostsTo('/WABA1/message_templates')[0]['language'])->toBe('en_US');
});

it('creates new Flows as drafts, with the endpoint only for endpoint-backed ones', function () {
    fakeMetaForPublish();

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--flow-category' => ['SIGN_UP']])->assertSuccessful();

    $created = collect(metaPostsTo('/WABA1/flows'))->keyBy(fn (Request $request) => $request['name']);

    expect($created->keys()->sort()->values()->all())->toBe(['checkout', 'survey'])
        ->and($created['checkout']['endpoint_uri'])->toBe('https://example.ngrok-free.app/webhooks/whatsapp/flow')
        ->and($created['checkout']['categories'])->toBe(['SIGN_UP'])
        ->and(json_decode($created['checkout']['flow_json'], true)['screens'][0]['id'])->toBe('CART')
        ->and($created['survey']->data())->not->toHaveKey('endpoint_uri')
        ->and(metaPostsTo('/F1/publish'))->toBe([]);
});

it('replaces the JSON and endpoint of a Flow Meta already has, then syncs', function () {
    fakeMetaForPublish();

    $this->artisan('whatsapp:publish', ['--phone' => 'test'])->assertSuccessful();

    expect(metaPostsTo('/F2/assets'))->toHaveCount(1)
        ->and(metaPostsTo('/F2')[0]['endpoint_uri'])->toBe('https://example.ngrok-free.app/webhooks/whatsapp/flow')
        ->and(collect(metaPostsTo('/WABA1/flows'))->pluck('name')->all())->not->toContain('signup')
        ->and(WhatsAppFlow::where('flow_id', 'F2')->exists())->toBeTrue();
});

it('publishes Flows only when asked', function () {
    fakeMetaForPublish();

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--publish-flows' => true])->assertSuccessful();

    expect(metaPostsTo('/F1/publish'))->toHaveCount(2)
        ->and(metaPostsTo('/F2/publish'))->toHaveCount(1);
});

it('limits the run to the names passed with --only', function () {
    fakeMetaForPublish();

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--only' => ['order_update', 'checkout']])->assertSuccessful();

    expect(collect(metaPostsTo('/WABA1/message_templates'))->pluck('name')->all())->toBe(['order_update'])
        ->and(collect(metaPostsTo('/WABA1/flows'))->pluck('name')->all())->toBe(['checkout'])
        ->and(metaPostsTo('/F2/assets'))->toBe([]);
});

it('fails on an --only name that matches no file', function () {
    fakeMetaForPublish();

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--only' => ['order_updat']])
        ->expectsOutputToContain('order_updat: no template or Flow file with this name')
        ->assertFailed();
});

it('changes nothing on a dry run', function () {
    fakeMetaForPublish();

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--dry-run' => true])
        ->expectsOutputToContain('Template order_update: would be created.')
        ->expectsOutputToContain('Flow signup: would be updated with endpoint')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    expect(WhatsAppFlow::count())->toBe(0);
});

it('reports what Meta refused and fails without stopping the others', function () {
    fakeMetaForPublish(['POST /WABA1/message_templates' => [['error' => ['message' => 'Invalid parameter']], 400]]);

    $this->artisan('whatsapp:publish', ['--phone' => 'test'])
        ->expectsOutputToContain('Template order_update: Meta refused: Invalid parameter')
        ->assertFailed();

    expect(collect(metaPostsTo('/WABA1/flows'))->pluck('name')->all())->toContain('checkout');
});

it('does not create a template when the lookup fails', function () {
    fakeMetaForPublish(['GET /WABA1/message_templates' => [['error' => ['message' => 'Invalid OAuth access token']], 401]]);

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--only' => ['order_update']])
        ->expectsOutputToContain('Invalid OAuth access token')
        ->assertFailed();

    expect(metaPostsTo('/WABA1/message_templates'))->toBe([]);
});

it('reports a file that is not valid JSON', function () {
    fakeMetaForPublish();
    File::put("{$this->dir}/flows/broken.json", '{nope');

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--only' => ['broken']])
        ->expectsOutputToContain('Flow broken: the file is not valid JSON')
        ->assertFailed();
});

it('warns about the validation errors Meta found in a Flow', function () {
    fakeMetaForPublish(['POST /WABA1/flows' => [['id' => 'F1', 'validation_errors' => [['message' => 'Missing terminal screen']]]]]);

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--only' => ['survey']])
        ->expectsOutputToContain('Flow survey: Missing terminal screen')
        ->assertSuccessful();
});

it('fails on an unknown phone', function () {
    fakeMetaForPublish();

    $this->artisan('whatsapp:publish', ['--phone' => 'nope'])->assertFailed();

    Http::assertNothingSent();
});

it('fails when there is nothing to publish', function () {
    fakeMetaForPublish();
    config(['whatsapp.publish.templates_path' => "{$this->dir}/none", 'whatsapp.publish.flows_path' => "{$this->dir}/none"]);

    $this->artisan('whatsapp:publish', ['--phone' => 'test'])->assertFailed();
});

it('leaves a Flow that is no longer a draft as it is', function () {
    fakeMetaForPublish(['GET /WABA1/flows' => [['data' => [['id' => 'F2', 'name' => 'signup', 'status' => 'PUBLISHED']]]]]);

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--only' => ['signup'], '--publish-flows' => true])
        ->expectsOutputToContain('Flow signup: PUBLISHED on Meta')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
});

it('publishes and syncs for an inactive phone', function () {
    fakeMetaForPublish();
    WhatsAppPhone::where('key', 'test')->update(['is_active' => false]);

    $this->artisan('whatsapp:publish', ['--phone' => 'test'])->assertSuccessful();

    expect(WhatsAppFlow::where('flow_id', 'F2')->exists())->toBeTrue();
});

it('refuses to send an endpoint that is not https', function () {
    fakeMetaForPublish();
    config(['app.url' => 'http://localhost']);

    $this->artisan('whatsapp:publish', ['--phone' => 'test', '--only' => ['checkout', 'survey']])
        ->expectsOutputToContain('Flow checkout: the endpoint http://localhost/webhooks/whatsapp/flow is not https')
        ->assertFailed();

    // The static flow needs no endpoint and still goes through
    expect(collect(metaPostsTo('/WABA1/flows'))->pluck('name')->all())->toBe(['survey']);
});

it('sends a template once when two files describe it', function () {
    fakeMetaForPublish();
    File::put("{$this->dir}/templates/order_update.copy.json", json_encode(['name' => 'order_update', 'language' => 'pt_BR', 'category' => 'MARKETING', 'components' => []]));

    $this->artisan('whatsapp:publish', ['--phone' => 'test'])
        ->expectsOutputToContain('sent by another file in this run')
        ->assertSuccessful();

    expect(metaPostsTo('/WABA1/message_templates'))->toHaveCount(1);
});

it('reads resources/whatsapp when no path is configured', function () {
    fakeMetaForPublish();
    config(['whatsapp.publish.templates_path' => null, 'whatsapp.publish.flows_path' => null]);
    File::ensureDirectoryExists(resource_path('whatsapp/templates'));
    File::put(resource_path('whatsapp/templates/from_resources.json'), json_encode(['language' => 'pt_BR', 'category' => 'UTILITY', 'components' => []]));

    try {
        $this->artisan('whatsapp:publish', ['--phone' => 'test'])->assertSuccessful();
    } finally {
        File::deleteDirectory(resource_path('whatsapp'));
    }

    expect(collect(metaPostsTo('/WABA1/message_templates'))->pluck('name')->all())->toBe(['from_resources']);
});
