# Custom tools and role restrictions

[Documentation home](../README.md)

## Register read-only tools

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

## Restrict tools by role

To enable **Assistant tool restrictions**, run `php artisan migrate` and configure your host role provider. For example, with Spatie roles and a panel-specific list of stable role names:

```php
$plugin->withToolRestrictions(
    roles: fn () => ['support', 'warehouse'],
    rolesForUser: fn ($user, $panel) => $user->getRoleNames()->all(),
    authorize: fn ($user, $panel) => $user->can('manage-assistant-tools'),
);
```

On the page, select a role and check the tools it should be blocked from using. Clearing the checkbox removes only that denial. Any matching role blocks the tool for the current panel, guard and tenant. Supply memberships for that scope. Tool restrictions cover built-ins and custom tools. Revoking prepare_change or prepare_action also blocks pending assistant reviews. With no configuration the package uses its existing discovery and authorization and does not query the denials table.
