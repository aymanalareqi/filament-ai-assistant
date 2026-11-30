# Operations and troubleshooting

[Documentation home](../README.md) · [Configuration](configuration.md)

## What goes to the AI provider

An assistant request sends the current prompt, recent chat messages, and agent instructions through the Laravel AI SDK. Depending on the workflow, page context and tool results can add resource or action labels, record IDs and titles, supported form fields and current values, checked row details, and aggregate results. Chat text can include anything an admin typed, including content the tool filters would otherwise exclude.

Review which resources, titles, labels, and fields are appropriate for your provider. Use `allowResourceUsing()` to exclude sensitive resources and `allowFieldUsing()` to narrow eligible forms and reports. Search labels and native context are not consistently filtered by `allowFieldUsing()`. The draft form has separate built-in exclusions for fields such as passwords, tokens, and credentials. Ask admins not to paste secrets into chat.

Provider handling of prompts is governed by your provider setup. Encryption of saved chats in the host database does not change what is sent to the provider.

## Storage and retention

| Storage | What it contains |
| --- | --- |
| `filament_ai_assistant_conversations` | Encrypted thread titles and pending conversation state, with scope, version, and timestamps |
| `filament_ai_assistant_messages` | Message role and encrypted content, linked to the conversation |
| `filament_ai_assistant_activity` | Review metadata and outcomes when activity is enabled |
| `filament_ai_assistant_token_usage` | Daily totals per budget scope when a token limit is configured |
| Laravel session | Active thread pointer, form draft values, and pending native action/review state |
| Laravel cache | Request throttling, token-budget locks, and claims that protect native confirmation from replay |

Chat history and budget usage are isolated by panel, auth guard, user, and tenant. Activity is scoped to the panel, guard, and tenant and can show reviews by multiple users in that scope. The current package imports compatible legacy session history once for the active session. Local conversation deletion removes its messages through the database foreign key. It does not remove data from your backups, logs, or provider.

No automatic retention or pruning job ships with the package. Align database retention, backups, sessions, and logs with your host's requirements. Keep the Laravel encryption keys needed to read existing conversations across deployments and key rotation. Only encrypted columns are protected by the conversation encryption. Metadata and activity entries are not encrypted by the package.

## Assistant Activity

Activity is off by default. Enable it on the panel's plugin and authorize the page separately from chat access:

```php
use Alareqi\FilamentAiAssistant\FilamentAiAssistantPlugin;
use App\Models\User;
use Filament\Panel;

$assistant = FilamentAiAssistantPlugin::make()->withActivity(
    fn (User $user, Panel $panel): bool => $user->can('view-admin-ai-activity'),
    navigationGroup: 'Administration',
);
```

Replace `view-admin-ai-activity` with your own permission or Gate ability. The viewer callback controls access to the **Assistant Activity** navigation item and page. Once enabled, the plugin records qualifying reviews even if the admin confirming them cannot view that page.

The page lists the time, actor, resource, operation, record IDs, and outcome for reviewed saves and native action attempts. It supports searching entries and filtering by succeeded, failed or incomplete, and interrupted. It does not store chat transcripts, form payloads, or exception messages. It is not a complete audit trail for ordinary Filament activity or abandoned chat drafts. Review logging is best-effort and does not roll back a native operation if storing its activity entry fails.

The package also logs saved-draft metadata, including proposed and saved field **names**, and confirmed-action metadata through Laravel's application log.

## Token budgets

Set either or both limits in the host environment:

```dotenv
FILAMENT_AI_ASSISTANT_DAILY_TOKEN_BUDGET=20000
FILAMENT_AI_ASSISTANT_MONTHLY_TOKEN_BUDGET=300000
FILAMENT_AI_ASSISTANT_BUDGET_WARNING_PERCENT=80
```

To replace the settings for just one panel, add `->tokenBudget(daily: 20_000, monthly: 300_000, warnAtPercentage: 80)` to its plugin chain. This replaces all three settings for the panel. An omitted or non-positive limit disables that period. With neither limit configured, the plugin does not meter tokens in its usage table.

Usage is counted from the Laravel AI SDK's reported totals, including usage already reported by completed steps when a later step fails. Reaching either configured limit blocks the next provider request for that scope. The warning threshold is a percentage of the limit and defaults to 80. Days and months reset at calendar boundaries in the application timezone.

A budget is a request admission limit, not a hard provider spending cap. A request already admitted can cross the threshold. Requests for the same budget scope use a cache lock so a second request does not start while that lock is held. The plugin also applies a separate request throttle, even when budgets are disabled.

## Upgrade an existing installation

After the target stable version appears on Packagist, replace any development branch constraint with the stable series. For example, for the 1.1 series:

```sh
composer require 'alareqi/filament-ai-assistant:^1.1'
php artisan migrate
php artisan filament:assets
composer show alareqi/filament-ai-assistant
```

If a temporary path or VCS repository takes precedence over Packagist, remove that temporary override first. Commit the updated host lockfile and run the [host smoke test](installation.md#verify-your-panel). Check the [execution setting](chat-execution.md) in every intended panel.

## Upgrade and deploy

1. Resolve the package version in the host and include the resulting lockfile in the deployment. Build from the same dependency set you tested.
2. Run `php artisan migrate --force` as part of the production release. Apply migrations before exposing the updated launcher to users. The migrations are loaded by the package service provider.
3. Run `php artisan filament:assets` in the host. The generated stylesheet is `public/css/alareqi/filament-ai-assistant/chat.css`. If assets are built separately, include the refreshed package CSS and JavaScript in what you deploy.
4. Rebuild the host's configuration cache if necessary. If you published `config/filament-ai-assistant.php`, compare it against the package config after upgrades. A published `instructions` value overrides the newer packaged prompt and may omit new workflow guidance.
5. Run the [host smoke test](installation.md#verify-your-panel) with a representative account. Check any configured actions, reports, activity, and budgets.

## Troubleshooting

| Symptom | What to check |
| --- | --- |
| Launcher is missing | The plugin is registered on this panel. The user is signed in through the panel's guard and is allowed by the Gate or panel callback. |
| Chat is unstyled or the layout did not update | Re-run `php artisan filament:assets` in the host and confirm the published stylesheet is served. |
| Missing assistant table | Run `php artisan migrate:status` and apply outstanding migrations to the database used by the panel. Verify the package service provider was discovered. |
| The assistant could not complete a request | Check the provider credential, effective configuration, model tool support, connectivity, and Laravel logs. The user-facing error is generic and the logged warning records the exception type. A database or cache failure during budget enforcement can also surface here. |
| History fails after a deploy | Confirm the app is using the expected database and can still decrypt existing data. Verify encryption key consistency across workers and deploys. |
| Draft or action link fails | Reopen the correct panel and tenant in the original session. A missing or forbidden target, an expired review, or a changed record can make the link invalid. Prepare a new proposal if the old one is no longer valid. |
| An action is missing | Check its allowlist or discovery setting, exact action ID, resource/page policy, and whether it opens a review modal. For bulk, check specific visible rows and any lower table limit. |
| A report disagrees with the table | Compare the same resource query, record policies, filters, time zone, and date range. The web table's live filters are not automatically included. Check that the metric uses the correct stored unit. |
| Tool progress arrives only with the final answer | Check `liveProgress`, the session driver, and whether the reverse proxy or web server buffers Livewire responses. The final answer is not streamed token by token. |
| A chat changed in another tab | Reopen it from history and retry against the latest turn. This prevents the older tab from overwriting the newer exchange. |
| A token budget or rate limit is reached | Follow the reset time shown in the chat. For a busy budget scope, wait for the current request to finish before retrying. |
