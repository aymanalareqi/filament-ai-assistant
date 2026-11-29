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

| Method | Effect |
| --- | --- |
| `aggregatesFor($resource, fields: [...], categories: [...])` | Exposes numeric metrics and/or explicit categories. See [Reporting](reporting.md#configure-numeric-metrics-and-categories). |
| `tokenBudget(daily: ..., monthly: ..., warnAtPercentage: 80)` | Replaces the panel's token-budget settings. See [Token budgets](operations.md#token-budgets). |
| `withActivity($authorize, navigationGroup: ...)` | Enables recording and registers the **Assistant Activity** page with a separate authorizer. See [Activity](operations.md#assistant-activity). |
