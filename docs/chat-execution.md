# Execution from chat

[Documentation home](../README.md)

## Enable confirmed execution

Native review is the default for a new panel. To permit reviewed chat execution without a class per ordinary resource:

```php
$plugin->discoverActions()->chatExecution();
```

`discoverActions()` makes allowed native action proposals available (or use the existing resource action allowlist); it never authorizes a write. `chatExecution()` lets the following eligible operations run after an explicit chat confirmation:

- A stock single-record Filament delete in a table row or edit-page header with its normal confirmation. The assistant displays the record and whether deletion is permanent or uses the trash, then runs the native mounted action. Bulk, force, replaced handlers, altered confirmation modals, action input schemas and custom action callbacks use native review.
- Standard Filament create/edit pages with a flat form of built-in text fields, textareas or toggles and compatible plain model attributes. The package checks the native form input and invokes Filament's create or save method. Custom page save overrides, transformations, uploads, relationships, nested forms, unsupported model casts and required input that cannot be validated safely use native review instead. On edit the chat displays the changed fields; unapproved fields must match the record.

Explicit host integrations still take precedence and may decline to run, so existing resource-specific rules are not silently replaced. For example:

```php
$plugin->chatExecution()
    ->confirmSavesFor(DeliveryZoneResource::class, DeliveryZoneChatSave::class)
    ->confirmActionFor(DeliveryZoneResource::class, 'edit:delete', DeliveryZoneChatDelete::class, destructive: true);
```

`chatExecution(false)` uses native review, even for registered integrations. Pass a closure returning a boolean to read a host-managed panel setting at runtime, or set `chat_execution` in the package configuration as the default across panels. Unset/null preserves already explicitly registered create/edit integrations for backward compatibility; it never enables new single-record action confirmations. Permissions, resource restrictions and tool denials are not changed by the switch. Use `php artisan migrate` to ensure the existing confirmations table is installed. On multi-worker deployments use a shared cache backend with atomic `add`, as for native action proposals.

## Which changes can run in chat?

| Request | Where you confirm |
| --- | --- |
| Execution disabled or the change is unsupported | Native Filament review |
| Eligible standard create or edit | **Confirm and save** in chat |
| Eligible standard single-record delete | **Confirm deletion** in chat |
| Registered decimal field with an eligible record | Compare the old and new values, then **Confirm and save** |
| Uploads, relationship changes, and force or bulk deletion | Native review only |

Typing “yes” does not execute a proposal. The package rechecks the record and permissions when you click.

## Confirm one numeric field on a complex edit form

For a resource whose native edit page safely supports a partial update, opt in to one top-level decimal field without writing a separate adapter class:

```php
$plugin->chatExecution()->nativeNumericFieldEditFor(
    ItemResource::class,
    'price',
    eligible: fn (Item $item): bool => ! $item->published
        && $item->sale_price === null && $item->sale_starts_at === null && $item->sale_ends_at === null
        && ! $item->options()->exists() && ! $item->variants()->exists(),
    reviewFields: ['name', 'published'],
    integerDigits: 10,
);
```

For example, a price change from 1,000 to 1,100 shows both values and the approved unchanged fields. A published product, discount or variant sends the request to native review with this example. Adapt the attributes and relationships to your own model.

The eligibility predicate must be read-only and protect all application invariants. For a product with variants, for example, opt in only if the native partial update will preserve variants and relationships. The host must not depend on omitted form input or perform irreversible side effects before commit. Choose non-sensitive context fields explicitly; the card shows those unchanged values once, alongside the current and proposed price. Private and upload paths are not displayed. Only a stock numeric TextInput backed by a decimal cast is supported. Multiple edits, unsupported components and ineligible records return to native review. The package repeats the normal form validation, checks the record and reviewed values at confirmation, then invokes Filament's existing partial-save method; it does not write to the model directly. Existing custom save integrations still take precedence.

## Confirm a supported single-record action

For a workflow not covered by automatic execution, register an exact discovered, allowed native action ID. The action must target one record, support native review and have no additional action form inputs. Implement `ConfirmedActionIntegration` in the host. Its side-effect-free `preview(Page $page, Model $record): ?string` describes the actual effect (for deletion, whether it can be restored and material consequences). Returning null falls back to native review. Its `execute(Page $page, Model $record): void` must call the same authorized domain service as the native action, including hooks, invariants and lifecycle work. Do not opt in when these cannot be shared. Throw on failure and defer external side effects until commit. Never register force delete or bulk operations as direct chat actions in this version.

The card shows the action, exact record and consequences. A destructive action uses its own **Confirm deletion** control. A typed response or the model cannot trigger execution. The server rechecks the panel mode, role, record eligibility, permissions, version and exact displayed consequence. It locks the scoped record and uses a shared native/chat claim plus a durable transaction claim. A failed action rolls back and needs a fresh proposal, not an automatic retry. Once a write commits, chat shows an execution receipt and refreshes the matching open list. Activity logging uses the existing opt-in activity setting.

## Confirm a supported create or edit in chat

The default **Open review form** flow uses the native Filament create/edit page. To override automatic behavior with a host-specific workflow, run `php artisan migrate` and register a host integration on that panel:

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

Only the human-facing button invokes confirmation. The server resolves the stored draft and rechecks its original user, panel, tenant, resource, operation, record, role restrictions and current policy. It locks an edited row, checks its version and validates the input again. A changed preview or record requires a fresh draft. A unique confirmation claim and the host save commit together on the default database connection. Use native review for workflows spanning connections or external systems. Successful repeat requests cannot save twice. Confirmation expires after 30 minutes; expired claim rows are removed during subsequent confirmations. Opening the native review instead consumes the direct-save option for that proposal. Relationship changes, attachment transfer, custom fields, and crop-enabled imagery still use the native form; enable further combinations only through a separately reviewed parity implementation.
