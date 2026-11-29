# Filament AI Assistant

Filament AI Assistant adds a floating chat to a Filament 5 panel. Admins can find records, ask questions about their data, and prepare changes. **Chat does not save records or execute resource actions.** Admins review and submit changes through the application's existing Filament forms and action dialogs.

## Quick start

Once the first stable release is available on Packagist, run these commands in your Laravel application's root directory.

```sh
composer require alareqi/filament-ai-assistant
php artisan migrate
php artisan filament:assets
```

Add the plugin to your panel provider:

```php
use Alareqi\FilamentAiAssistant\FilamentAiAssistantPlugin;

// In panel(Panel $panel), keep the rest of your panel configuration.
return $panel->plugin(FilamentAiAssistantPlugin::make());
```

Grant `use-filament-ai-assistant` through your application's Gate, or set a panel-specific `authorizeUsing()` callback. Access is denied unless one of these grants it. Set `GEMINI_API_KEY` in the host environment for the default provider, or configure another tool-capable Laravel AI SDK provider. For requirements, authorization examples, and deployment setup, see [Installation](docs/installation.md).

## Documentation

| Guide | What it covers |
| --- | --- |
| [Installation](docs/installation.md) | Requirements, Composer, migrations, AI credentials, panel registration, and first-run checks |
| [Configuration](docs/configuration.md) | Panel options, data allowlists, native action discovery, prompts, and locale |
| [Admin guide](docs/admin-guide.md) | Search, browsing, page context, saved chats, drafts, and action review |
| [Reporting and aggregates](docs/reporting.md) | Counts, totals, averages, filters, grouped results, and related counts |
| [Operations and troubleshooting](docs/operations.md) | Storage, provider data, activity, token budgets, deployment, and common issues |
| [Tool reference](docs/tool-reference.md) | Agent tools, inputs, examples, and runtime limits for maintainers |

## Development

```sh
composer install
composer test
```

The package tests run against a standalone Testbench panel with SQLite and a fake AI provider. They do not require API credentials or validate your host application's resource policies, production database, or live provider. See the [host smoke test](docs/installation.md#verify-your-panel) after installation.

### Developer-defined tools and role restrictions

Register read-only tools on the assistant plugin in your panel provider. A resource tool is available on that resource's authorized list or record context. Omit `resource` for a panel-wide tool. The name must be unique in the panel, start with a lowercase letter and contain at most 64 lowercase letters, digits or underscores. Built-in names are reserved, including context-dependent tools. Duplicate registrations fail during panel setup.

```php
use Alareqi\FilamentAiAssistant\AssistantTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

$plugin->tool(
    new AssistantTool('shipping_cutoff', 'Look up the shipping cutoff for a weekday.',
        fn (JsonSchema $schema) => ['weekday' => $schema->integer()->required()],
        function (Request $request) {
            $args = $request->validate(['weekday' => 'required|integer|between:1,7']);
            return ['cutoff' => config('shipping.cutoffs.'.$args['weekday'])];
        }),
    authorize: fn ($user, $panel) => $user->can('view-shipping-calendar'),
    resource: OrderResource::class,
);
```

Schemas describe input to the AI. Validate it again in PHP. Handlers are trusted host code. Use tenant-scoped resource queries and authorize each record and field you return. The package checks assistant access, resource visibility, tool authorization and the original panel/user/tenant scope before invoking the handler.

To enable **Assistant tool restrictions**, run `php artisan migrate` and configure your host role provider. For example, with Spatie roles and a panel-specific list of stable role names:

```php
$plugin->withToolRestrictions(
    roles: fn () => ['support', 'warehouse'],
    rolesForUser: fn ($user, $panel) => $user->getRoleNames()->all(),
    authorize: fn ($user, $panel) => $user->can('manage-assistant-tools'),
);
```

On the page, select a role and check the tools it should be blocked from using. Clearing the checkbox removes only that denial. Any matching role blocks the tool for the current panel, guard and tenant. Supply memberships for that scope. Tool restrictions cover built-ins and custom tools. Revoking prepare_change or prepare_action also blocks pending assistant reviews. With no configuration the package uses its existing discovery and authorization and does not query the denials table.

### Confirm a supported create or edit in chat

The default **Open review form** flow uses the native Filament create/edit page. To enable **Confirm and save** for one resource, run `php artisan migrate` and register a host integration on that panel:

```php
$plugin->confirmSavesFor(DeliveryZoneResource::class, DeliveryZoneChatSave::class);
```

Implement `ConfirmedSaveIntegration` only where the native page already delegates its validation, mutations, persistence and lifecycle work to a reusable host workflow. For example, a delivery-zone page might share a `ZoneEditor` service:

```php
use Alareqi\FilamentAiAssistant\ConfirmedSaveIntegration;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;

final class DeliveryZoneChatSave implements ConfirmedSaveIntegration
{
    public function __construct(private ZoneEditor $editor) {}

    public function preview(CreateRecord|EditRecord $page, array $patch): ?array
    {
        // This example supports renaming a zone only. Other edits and creates use the form.
        if (! $page instanceof EditRecord || array_keys($patch) !== ['name']) {
            return null;
        }

        return $this->editor->validatedRenameInput($page->getRecord(), $patch);
    }

    public function save(CreateRecord|EditRecord $page, array $input): void
    {
        $this->editor->rename($page->getRecord(), $input);
    }
}
```

The package fills a freshly mounted native form with the proposed patch and validates it. The integration's side-effect-free `preview()` returns the **complete**, validated input to the shared workflow, using permitted field paths and scalar or null values. Every proposed field must be represented. Its exact values appear in chat, including any normalization. Return null for unsupported operations, hidden inputs, uploads, relationships, or logic unique to the native page. Missing required form input or a validation exception during preparation also keeps the native review form. Use `save()` for the same host authorization, mutation hooks, events and persistence as the native workflow. Failure must throw. External side effects must be deferred until after commit.

Only the human-facing button invokes confirmation. The server resolves the stored draft and rechecks its original user, panel, tenant, resource, operation, record, role restrictions and current policy. It locks an edited row, checks its version and validates the input again. A changed preview or record requires a fresh draft. A unique confirmation claim and the host save commit together on the default database connection. Use native review for workflows spanning connections or external systems. Successful repeat requests cannot save twice. Confirmation expires after 30 minutes; expired claim rows are removed during subsequent confirmations.
