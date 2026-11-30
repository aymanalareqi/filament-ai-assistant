# Configuration

[Documentation home](../README.md) · [Installation](installation.md)

## Application defaults

The package merges its defaults under `filament-ai-assistant`. See the [shipped config](../config/filament-ai-assistant.php) for the default instructions and settings.

| Config key | Environment variable | Default |
| --- | --- | --- |
| `provider` | `FILAMENT_AI_ASSISTANT_PROVIDER` | `gemini` |
| `model` | `FILAMENT_AI_ASSISTANT_MODEL` | `gemini-3.1-flash-lite` |
| `live_progress` | — | `true` |
| `token_budget.daily_budget` | `FILAMENT_AI_ASSISTANT_DAILY_TOKEN_BUDGET` | Unset |
| `token_budget.monthly_budget` | `FILAMENT_AI_ASSISTANT_MONTHLY_TOKEN_BUDGET` | Unset |
| `token_budget.warn_at_percentage` | `FILAMENT_AI_ASSISTANT_BUDGET_WARNING_PERCENT` | `80` |
| `instructions` | — | Package prompt |

The provider and model are application-wide. Each panel can independently configure authorization, data exposure, actions, prompts, progress, budgets, and activity.

## Authorization and data access

Use `authorizeUsing()` to replace the default Gate check for a panel. The callback receives the signed-in user and the current panel. `allowResourceUsing()` receives the Filament resource **class**, not its slug. `allowFieldUsing()` receives the resource class and the field identifier for the workflow, such as a form state path, metric, table filter, or condition column.

```php
use Alareqi\FilamentAiAssistant\FilamentAiAssistantPlugin;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\ProductResource;
use App\Models\User;
use Filament\Panel;

return $panel->plugin(
    FilamentAiAssistantPlugin::make()
        ->authorizeUsing(fn (User $user, Panel $panel): bool => $user->can('use-admin-ai'))
        ->allowResourceUsing(fn (string $resource): bool => in_array(
            $resource, [OrderResource::class, ProductResource::class], true,
        ))
        ->allowFieldUsing(fn (string $resource, string $path): bool => in_array(
            $path,
            match ($resource) {
                OrderResource::class => ['order_number', 'amount', 'service', 'created_at'],
                ProductResource::class => ['name', 'description', 'price', 'is_active'],
                default => [],
            },
            true,
        )),
);
```

Replace the example imports, abilities, and fields with those in your application. Without resource and field callbacks, the assistant considers the current panel's resources and eligible fields, subject to the relevant Filament checks and workflow restrictions. The callbacks can narrow that access but cannot make an unsupported field or unauthorized resource available.

**Field filters are not a data redaction layer.** Search uses its own conventional label columns, and current-record and action context can use the resource's record title. IDs can also be returned independently of field filters. If those identifiers or labels should not go to the provider, exclude the entire resource or use a dedicated resource with safe identifiers and labels. See [What goes to the AI provider](operations.md#what-goes-to-the-ai-provider).

## Native action discovery

Action proposals are off by default. Allow specific actions per resource, or enable discovery and optionally filter candidates. An explicit `actionsFor()` list overrides broad discovery for that resource. An empty list excludes it. `allowActionUsing()` only narrows actions already enabled by discovery or by an explicit list.

```php
use Alareqi\FilamentAiAssistant\FilamentAiAssistantPlugin;
use App\Filament\Resources\ProductResource;
use Filament\Actions\Action;

$assistant = FilamentAiAssistantPlugin::make()
    ->actionsFor(ProductResource::class, ['edit:delete', 'bulk:publish', 'bulk:unpublish'])
    ->allowActionUsing(fn (Action $action, string $resource, string $key): bool =>
        $resource === ProductResource::class
    );
```

The strings refer to actions already defined in the host application. The plugin does not create a publish, unpublish, or delete action for you.

| Action ID | Native location | Target |
| --- | --- | --- |
| `index:<name>` | List page header action | Resource |
| `create:<name>` | Create page header action | Resource |
| `view:<name>` | View page header action | One record |
| `edit:<name>` | Edit page header action | One record |
| `row:<name>` | Table row action | One record |
| `table:<name>` | Table header or non-bulk toolbar action | Resource |
| `bulk:<name>` | Table toolbar bulk action | Checked rows |

`<name>` is the Filament action name, not the visible label. The aliases `delete`, `bulk_delete`, `publish`, and `unpublish` map to `edit:delete`, `bulk:delete`, `bulk:publish`, and `bulk:unpublish` respectively. Prefer explicit IDs for new integrations.

Discovery requires a supported standard resource page and a visible, enabled, authorized action that opens a native review modal with a form or confirmation. URL-only actions, actions that execute immediately on click, and actions on nested resources are not supported. Bulk actions must fetch selected records and respect the table's selection limits. See [Reviewing native actions](admin-guide.md#review-a-native-action).

## Prompts, language, and live progress

```php
use Alareqi\FilamentAiAssistant\FilamentAiAssistantPlugin;

$assistant = FilamentAiAssistantPlugin::make()
    ->quickPrompts(fn (): array => [
        ['label' => __('Find an order'), 'prompt' => __('Help me find an order.')],
        [
            'label' => __('Draft a description'),
            'prompt' => __('Help me draft a clearer description for this record.'),
            'icon' => 'heroicon-o-pencil-square',
            'requiresRecord' => true,
        ],
    ])
    ->instructions(fn (): string => config('filament-ai-assistant.instructions')
        ."\nUse the terminology from this panel's resource labels.")
    ->liveProgress(false);
```

- `quickPrompts(array|Closure)` replaces the default welcome shortcuts. A shortcut fills the composer and does not send the message. `requiresRecord` shows it only while a current record is attached. Use `quickPrompts([])` to hide shortcuts.
- `instructions(string|Closure)` replaces the base prompt. Append to the shipped instructions if you want to keep its workflow guidance. Server-side authorization and review still apply. Keep credentials out of instructions.
- `liveProgress(bool|Closure)` overrides the application setting for the panel. It shows localized tool stages during the request, not a token-by-token stream of the answer. The plugin disables streaming with the cookie session driver.
- The package includes English and Arabic interface strings and handles right-to-left chat layout. The interface follows the application's locale. The default prompt asks the model to reply in the language of the user's message.

## Optional integrations

- [Execution from chat](chat-execution.md) explains direct confirmation and fallback.
- [Attachments](attachments.md) covers upload eligibility and storage.
- [Custom tools and role restrictions](custom-tools.md) covers trusted host handlers and per-role denials.

| Method | Effect |
| --- | --- |
| `aggregatesFor($resource, fields: [...], categories: [...])` | Exposes numeric metrics and/or explicit categories. See [Reporting](reporting.md#configure-numeric-metrics-and-categories). |
| `tokenBudget(daily: ..., monthly: ..., warnAtPercentage: 80)` | Replaces the panel's token-budget settings. See [Token budgets](operations.md#token-budgets). |
| `withActivity($authorize, navigationGroup: ...)` | Enables recording and registers the **Assistant Activity** page with a separate authorizer. See [Activity](operations.md#assistant-activity). |

## Resolve a named relationship in a native draft

Opt in to each existing single `BelongsTo` Filament `Select` that the assistant can fill by name. The resolver returns an Eloquent builder for **exact** names, already narrowed to the application's allowed catalog and tenant. The field's native relationship query, disabled options, and the related model's `view` policy also have to allow the chosen value. No IDs from the model or new related records are accepted. Register a prerequisite before any field that depends on it.

```php
FilamentAiAssistantPlugin::make()
    ->relationshipSelectionFor(ItemResource::class, 'category_id',
        fn (string $name): Builder => Category::query()->where('name', $name))
    ->relationshipSelectionFor(ItemResource::class, 'brand_id',
        fn (string $name): Builder => Brand::query()->where('name', $name),
        dependsOn: ['category_id'],
    );
```

The corresponding `brand_id` Select should already filter its native options based on the category and validate that pair on save. For translated fields, match the supported locales by their JSON paths, grouped within the existing tenant/catalog scope. If the authorized results are ambiguous, the assistant must ask for clarification or direct the administrator to the native form. When changing a category on edit would affect a brand that is already selected, the assistant asks for the replacement or explicit clearing of the optional brand; it does not silently retain or discard it. Relationship drafts always use the native review form, not confirmed chat saves. Many-to-many fields, repeaters, and other custom controls remain in the native form.

## Optional browser dictation

Set `'browser_dictation' => true` in `config/filament-ai-assistant.php` and run `php artisan filament:assets` after updating the package. The default is disabled.

Set `browser_dictation_locale` to `ar-YE` (Arabic, Yemen; default) or `ar-SA` (Arabic, Saudi Arabia). Unsupported setting values use the default. Open the chat and select the microphone beside **Send**. The first use in an open composer shows a short privacy notice with **Continue** before a microphone session starts. The browser may request microphone permission and send audio to its speech provider. Browser, device and language support vary. This feature uses the browser’s built-in recognition service and requires no package API key. The package receives no audio.

While listening, tentative words appear inside the message frame and can change or disappear as the browser revises them. Each finalized phrase immediately joins the editable draft. You can keep typing and editing while you dictate. Press the microphone again to stop and receive any last final result. Sending, closing chat or navigating ends capture and drops tentative words. Only the editable draft is sent when you press **Send**. A phrase that exceeds the message limit leaves the existing draft intact.
