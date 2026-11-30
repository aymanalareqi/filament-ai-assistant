# Filament AI Assistant

Add a floating chat to a Filament 5 panel. Admins can search records, ask about their data, and prepare changes. By default, changes go through Filament’s native review. If you opt in, supported changes can run from chat after the admin explicitly confirms them.

## Quick start

**1. Install the package.**

```sh
composer require alareqi/filament-ai-assistant
php artisan migrate
php artisan filament:assets
```

**2. Add the plugin to your existing panel chain.**

```php
use Alareqi\FilamentAiAssistant\FilamentAiAssistantPlugin;

return $panel->plugin(FilamentAiAssistantPlugin::make());
```

**3. Grant access and configure AI.** In your application service provider's `boot()`, delegate assistant access to an existing app permission. Replace `use-admin-ai` with your own ability.

```php
use Illuminate\Support\Facades\Gate;

Gate::define('use-filament-ai-assistant', fn ($user): bool => $user->can('use-admin-ai'));
```

Set `GEMINI_API_KEY` in the host environment for the default provider. The [installation guide](docs/installation.md) covers provider alternatives and panel-specific access.

**4. Try it.** Sign in as an authorized admin, open **Open AI assistant**, and ask “What can I manage here?” Prepare a change to a test record and choose **Review draft** to check it in Filament.

If you want to confirm supported changes in chat, follow the [execution guide](docs/chat-execution.md). Test the panel’s permissions and fallback before enabling it for users.

## Guides

| Guide | What it covers |
| --- | --- |
| [Installation](docs/installation.md) | Requirements, migrations, AI providers and smoke tests |
| [Configuration](docs/configuration.md) | Panel options, access, relationships and dictation |
| [Admin guide](docs/admin-guide.md) | Search, drafts, actions and chat history |
| [Execution from chat](docs/chat-execution.md) | Opt-in, confirmation, price edits and native fallback |
| [Attachments](docs/attachments.md) | Uploads, storage and privacy |
| [Custom tools and role restrictions](docs/custom-tools.md) | Developer hooks and per-role denials |
| [Reporting and aggregates](docs/reporting.md) | Counts, filters, totals and averages |
| [Operations and upgrades](docs/operations.md) | Stable upgrades, deployment and troubleshooting |
| [Tool reference](docs/tool-reference.md) | Tool inputs and limits |
| [Development](docs/development.md) | PHP, JavaScript and browser tests |
