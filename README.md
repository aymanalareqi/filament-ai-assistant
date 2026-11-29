# Filament AI Assistant

Filament AI Assistant adds a floating chat to a Filament 5 panel. Admins can find records, ask questions about their data, and prepare changes. **Chat does not save records or execute resource actions.** Admins review and submit changes through the application's existing Filament forms and action dialogs.

## Quick start

From your Laravel application, with a local checkout of this package:

```sh
composer config repositories.filament-ai-assistant path /absolute/path/to/filament-ai-assistant
composer require 'alareqi/filament-ai-assistant:@dev'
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
