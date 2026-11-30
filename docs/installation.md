# Installation

[Documentation home](../README.md)

## Requirements

- PHP `^8.3`, Filament `^5.0`, and Laravel AI SDK `^1.4`. Composer resolves the Laravel version compatible with the installed dependencies.
- An authenticated Filament panel and a configured Laravel database. The package uses the host's default database connection for its own tables.
- A server-side session store such as database, Redis, or file. Use a shared store for a multi-server application. Draft and action review state lives in the session, even though chat history lives in the database.
- A working Laravel `APP_KEY` for encrypted conversation data and page context, and a Laravel cache store. Use a shared cache with atomic locks across workers when enforcing budgets or reviewing actions on multiple servers.
- AI provider credentials and a model that supports tool calls through the Laravel AI SDK.

## Install from Packagist

Install the stable package from your Laravel application's root directory. For a project using an old version or development branch, see [Upgrade an existing installation](operations.md#upgrade-an-existing-installation).

```sh
composer require alareqi/filament-ai-assistant
```

No custom Composer repository or development version constraint is needed. Commit your application's `composer.lock` to keep deployments on the tested version. For development builds, see [Install from source](#install-from-source).

Run the package's auto-discovered migrations and publish its Filament assets. There is no separate migration publish step.

```sh
php artisan migrate
php artisan filament:assets
```

This creates tables for conversations, messages, activity, token usage, tool denials, and confirmation claims. If you choose Laravel's database session or cache driver, set up the corresponding host application tables too.

Optionally publish the package configuration if you need to customize the defaults beyond environment variables and panel methods:

```sh
php artisan vendor:publish --tag=filament-ai-assistant-config
```

## Configure an AI provider

For the package's default Gemini setup, set the following in the host environment. Replace the placeholder with the host's secret or inject it through your deployment environment.

```dotenv
GEMINI_API_KEY=your-host-secret
FILAMENT_AI_ASSISTANT_PROVIDER=gemini
FILAMENT_AI_ASSISTANT_MODEL=gemini-3.1-flash-lite
```

The provider and model values above are the package defaults. The credential is read by the Laravel AI SDK, not by the plugin. To switch providers, configure that provider in the SDK, set `FILAMENT_AI_ASSISTANT_PROVIDER` to its configured name, and set `FILAMENT_AI_ASSISTANT_MODEL` to an available model that supports tools. If Laravel caches configuration in your environment, rebuild the cache after changing these settings.

## Register the plugin and grant access

In the provider for each Filament panel that should have the assistant, import the plugin and add it to the existing `panel()` chain:

```php
use Alareqi\FilamentAiAssistant\FilamentAiAssistantPlugin;

return $panel->plugin(FilamentAiAssistantPlugin::make());
```

In your application's service provider, define the `use-filament-ai-assistant` Gate using your existing permission system. The example below delegates to a host-defined `use-admin-ai` permission or Gate ability. Replace that string with the actual ability in your application.

```php
use App\Models\User;
use Illuminate\Support\Facades\Gate;

// In AppServiceProvider::boot():
Gate::define('use-filament-ai-assistant', fn (User $user): bool => $user->can('use-admin-ai'));
```

Alternatively, configure [a panel-specific authorizer](configuration.md#authorization-and-data-access). Granting assistant access does not grant access to any resource, record, or native action. Keep existing Filament and Laravel policies in place. You can also limit which resources the assistant discovers and which form and reporting fields it can use.

## Verify your panel

1. Sign in as a user with assistant access. Confirm that **Open AI assistant** appears, then sign in as a user without access and confirm it does not.
2. Ask **What can I manage here?**. Confirm a provider response and check that only intended resources appear. Test with a restricted user or tenant as well if your panel uses either.
3. Open a standard resource list, ask to see its records, and compare the answer with records the user can view. Test any reporting metric against a known fixture or native report.
4. Prepare a draft for a test record. Confirm chat did not change the record. Open the review form and confirm that native validation runs and only a deliberate save persists the changes.
5. If you enabled [execution from chat](chat-execution.md), verify on a test record that no write happens before explicit confirmation and an ineligible change still goes to native review.
6. Start a **New chat**, then open **Chat history** and reopen the earlier conversation.
7. If you enabled native actions, the activity page, or budgets, exercise each in a non-production panel with a representative user and test data.

If a step fails, see [Operations and troubleshooting](operations.md#troubleshooting).

## Install from source

Use one of these alternatives to test an unreleased change. Run the commands in your host application, then follow the same migration, asset, and panel setup steps above.

For a local checkout, use a Composer path repository.

```sh
composer config repositories.filament-ai-assistant path /absolute/path/to/filament-ai-assistant
composer require 'alareqi/filament-ai-assistant:@dev'
```

To test the Git repository's `main` branch instead, configure it as a Composer VCS repository.

```sh
composer config repositories.filament-ai-assistant vcs https://github.com/aymanalareqi/filament-ai-assistant.git
composer require 'alareqi/filament-ai-assistant:dev-main'
```

When switching back to Packagist, remove the custom repository and replace the development constraint with a stable release.
