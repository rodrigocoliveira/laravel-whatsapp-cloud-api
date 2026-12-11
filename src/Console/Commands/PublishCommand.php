<?php

declare(strict_types=1);

namespace Multek\LaravelWhatsAppCloud\Console\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Multek\LaravelWhatsAppCloud\Client\WhatsAppClient;
use Multek\LaravelWhatsAppCloud\Jobs\WhatsAppSyncFlows;
use Multek\LaravelWhatsAppCloud\Jobs\WhatsAppSyncTemplates;
use Multek\LaravelWhatsAppCloud\Models\WhatsAppFlow;
use Multek\LaravelWhatsAppCloud\Models\WhatsAppPhone;
use Throwable;

/**
 * Pushes the message templates and Flows kept in the app's repo to a phone's WhatsApp
 * Business Account: the opposite of whatsapp:sync-templates / whatsapp:sync-flows.
 *
 * Templates are only created: Meta reviews them, so an existing one is left alone.
 * Flows are created as drafts, or get their JSON and endpoint replaced while still drafts.
 */
class PublishCommand extends Command
{
    protected $signature = 'whatsapp:publish
                            {--phone= : Phone key whose business account receives the definitions}
                            {--only=* : Limit to these definitions (file names without .json)}
                            {--flow-category=* : Categories for newly created Flows (default: OTHER)}
                            {--publish-flows : Publish the Flows after uploading them (Meta allows no edits afterwards)}
                            {--dry-run : Show what would be sent, without changing anything on Meta}';

    protected $description = 'Push repo-kept message templates and Flows to Meta for a WhatsApp phone';

    private WhatsAppPhone $phone;

    private bool $failed = false;

    /**
     * What the business account already has, plus what this run sent.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $templatesOnMeta = [];

    private bool $warnedEndpointDisabled = false;

    public function handle(): int
    {
        $phone = WhatsAppPhone::where('key', (string) $this->option('phone'))->first();

        if ($phone === null) {
            $this->error("No phone found with key '{$this->option('phone')}'. Pass --phone=<key>.");

            return self::FAILURE;
        }

        $this->phone = $phone;

        $templates = $this->definitions('templates');
        $flows = $this->definitions('flows');

        if ($templates === [] && $flows === [] && $this->option('only') === []) {
            $this->error(sprintf(
                'No .json definitions found in %s or %s.',
                $this->path('templates'),
                $this->path('flows')
            ));

            return self::FAILURE;
        }

        foreach (array_diff($this->option('only'), array_keys($templates), array_keys($flows)) as $unknown) {
            $this->failItem((string) $unknown, 'no template or Flow file with this name');
        }

        if ($templates !== []) {
            $this->guard('Templates', function () use ($templates) {
                // Every page, read once: Meta's own name filter matches substrings
                $this->templatesOnMeta = (new WhatsAppClient($this->phone))->getTemplates();

                foreach ($templates as $name => $path) {
                    $this->guard("Template {$name}", fn () => $this->publishTemplate("Template {$name}", $name, $path));
                }
            });
        }

        if ($flows !== []) {
            $this->guard('Flows', function () use ($flows) {
                $onMeta = array_column((new WhatsAppClient($this->phone))->getFlows(), null, 'name');

                foreach ($flows as $name => $path) {
                    $this->guard("Flow {$name}", fn () => $this->publishFlow("Flow {$name}", $name, $path, $onMeta[$name] ?? null));
                }
            });
        }

        // The jobs, not the sync commands: those refuse an inactive phone
        if (! $this->option('dry-run')) {
            $this->guard('Template sync', fn () => (new WhatsAppSyncTemplates($phone))->handle());
            $this->guard('Flow sync', fn () => (new WhatsAppSyncFlows($phone))->handle());
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function publishTemplate(string $label, string $name, string $path): void
    {
        $template = json_decode(File::get($path), true);

        if (! is_array($template)) {
            $this->failItem($label, 'the file is not valid JSON');

            return;
        }

        $template['name'] ??= $name;
        $url = $this->url($this->phone->business_account_id.'/message_templates');

        // A template is one name in one language; the same name may exist in others
        $existing = collect($this->templatesOnMeta)->first(
            fn (array $onMeta) => $onMeta['name'] === $template['name']
                && ($template['language'] ?? $onMeta['language']) === $onMeta['language']
        );

        if ($existing !== null) {
            $this->line("{$label}: already on Meta ({$existing['status']}), left as is.");

            return;
        }

        // A second file for the same template is then left alone instead of refused by Meta
        $this->templatesOnMeta[] = [
            'name' => $template['name'],
            'language' => $template['language'] ?? null,
            'status' => 'sent by another file in this run',
        ];

        if ($this->option('dry-run')) {
            $this->line("{$label}: would be created.");

            return;
        }

        $response = $this->graph()->post($url, $template);

        if ($this->accepted($response, $label)) {
            $this->info("{$label}: created ({$response->json('status')}).");
        }
    }

    /**
     * @param  array<string, mixed>|null  $onMeta  The flow of this name on Meta, when there is one
     */
    private function publishFlow(string $label, string $name, string $path, ?array $onMeta): void
    {
        $id = $onMeta === null ? null : (string) $onMeta['id'];
        $status = $onMeta['status'] ?? WhatsAppFlow::STATUS_DRAFT;

        if ($status !== WhatsAppFlow::STATUS_DRAFT) {
            $this->line("{$label}: {$status} on Meta, which allows no more edits; left as is.");

            return;
        }

        $json = File::get($path);
        $definition = json_decode($json, true);

        if (! is_array($definition)) {
            $this->failItem($label, 'the file is not valid JSON');

            return;
        }

        // Only endpoint-backed flows declare data_api_version; static ones take no endpoint
        $endpoint = isset($definition['data_api_version']) ? $this->endpoint() : null;

        if ($endpoint !== null && ! str_starts_with($endpoint, 'https://')) {
            $this->failItem($label, "the endpoint {$endpoint} is not https; set APP_URL to the app's public URL");

            return;
        }

        if ($endpoint !== null && ! config('whatsapp.flows.endpoint_enabled') && ! $this->warnedEndpointDisabled) {
            $this->warnedEndpointDisabled = true;
            $this->warn('whatsapp.flows.endpoint_enabled is off: the endpoint answers 404 until it is enabled.');
        }

        if ($this->option('dry-run')) {
            $this->line("{$label}: would be ".($id === null ? 'created as draft' : 'updated').($endpoint ? " with endpoint {$endpoint}" : '').'.');

            return;
        }

        if ($id === null) {
            $response = $this->graph()->post($this->url($this->phone->business_account_id.'/flows'), array_filter([
                'name' => $name,
                'categories' => $this->option('flow-category') ?: ['OTHER'],
                'flow_json' => $json,
                'endpoint_uri' => $endpoint,
            ]));

            if (! $this->accepted($response, $label)) {
                return;
            }

            $id = (string) $response->json('id');
            $this->info("{$label}: created as draft.");
            $this->warnValidationErrors($response, $label);
        } else {
            $response = $this->graph()
                ->attach('file', $json, 'flow.json', ['Content-Type' => 'application/json'])
                ->post($this->url("{$id}/assets"), ['name' => 'flow.json', 'asset_type' => 'FLOW_JSON']);

            if (! $this->accepted($response, $label)) {
                return;
            }

            $this->info("{$label}: JSON updated.");
            $this->warnValidationErrors($response, $label);

            if ($endpoint !== null) {
                if (! $this->accepted($this->graph()->asForm()->post($this->url($id), ['endpoint_uri' => $endpoint]), $label)) {
                    return;
                }

                $this->info("{$label}: endpoint set to {$endpoint}.");
            }
        }

        if ($this->option('publish-flows') && $this->accepted($this->graph()->post($this->url("{$id}/publish")), $label)) {
            $this->info("{$label}: published.");
        }
    }

    /**
     * The .json files of a kind, keyed by name (file name without extension), filtered by --only.
     *
     * @return array<string, string>
     */
    private function definitions(string $kind): array
    {
        $only = $this->option('only');
        $files = [];

        foreach (is_dir($this->path($kind)) ? File::files($this->path($kind)) : [] as $file) {
            $name = $file->getBasename('.json');

            if ($file->getExtension() === 'json' && ($only === [] || in_array($name, $only, true))) {
                $files[$name] = $file->getPathname();
            }
        }

        return $files;
    }

    /** Resolved here, not in the config file, so a cached config never freezes the path. */
    private function path(string $kind): string
    {
        return (string) (config("whatsapp.publish.{$kind}_path") ?? resource_path("whatsapp/{$kind}"));
    }

    /** One item failing (a refused request, a network error) never stops the others. */
    private function guard(string $label, Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            $this->failItem($label, $e->getMessage());
        }
    }

    private function accepted(Response $response, string $label): bool
    {
        if ($response->successful()) {
            return true;
        }

        $this->failItem($label, 'Meta refused: '.(
            $response->json('error.error_user_msg') ?? $response->json('error.message') ?? $response->body()
        ));

        return false;
    }

    private function failItem(string $label, string $reason): void
    {
        $this->failed = true;
        $this->error("{$label}: {$reason}");
    }

    /** Meta accepts a flow whose JSON has errors, but it cannot be published until they are fixed. */
    private function warnValidationErrors(Response $response, string $label): void
    {
        foreach ((array) $response->json('validation_errors', []) as $error) {
            $this->warn("{$label}: ".($error['message'] ?? json_encode($error)));
        }
    }

    private function endpoint(): string
    {
        return implode('/', [
            rtrim((string) config('app.url'), '/'),
            trim((string) config('whatsapp.webhook.path', 'webhooks/whatsapp'), '/'),
            ltrim((string) config('whatsapp.flows.endpoint_path', 'flow'), '/'),
        ]);
    }

    private function graph(): PendingRequest
    {
        return Http::withToken($this->phone->access_token)->acceptJson()->timeout(30);
    }

    private function url(string $path): string
    {
        return sprintf(
            '%s/%s/%s',
            config('whatsapp.api_base_url', 'https://graph.facebook.com'),
            config('whatsapp.api_version', 'v24.0'),
            $path
        );
    }
}
