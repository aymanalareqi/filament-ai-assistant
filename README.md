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

### Choose the panel's execution mode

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

#### Confirm one numeric field on a complex edit form

For a resource whose native edit page safely supports a partial update, opt in to one top-level decimal field without writing a separate adapter class:

```php
$plugin->chatExecution()->nativeNumericFieldEditFor(
    ItemResource::class,
    'price',
    eligible: fn (Item $item): bool => ! $item->published && $item->sale_price === null,
    reviewFields: ['name', 'published'],
    integerDigits: 10,
);
```

The eligibility predicate must be read-only and protect all application invariants. For a product with variants, for example, opt in only if the native partial update will preserve variants and relationships. The host must not depend on omitted form input or perform irreversible side effects before commit. Choose non-sensitive context fields explicitly; the card shows those unchanged values once, alongside the current and proposed price. Private and upload paths are not displayed. Only a stock numeric TextInput backed by a decimal cast is supported. Multiple edits, unsupported components and ineligible records return to native review. The package repeats the normal form validation, checks the record and reviewed values at confirmation, then invokes Filament's existing partial-save method; it does not write to the model directly. Existing custom save integrations still take precedence.

#### Confirm a supported single-record action

For a workflow not covered by automatic execution, register an exact discovered, allowed native action ID. The action must target one record, support native review and have no additional action form inputs. Implement `ConfirmedActionIntegration` in the host. Its side-effect-free `preview(Page $page, Model $record): ?string` describes the actual effect (for deletion, whether it can be restored and material consequences). Returning null falls back to native review. Its `execute(Page $page, Model $record): void` must call the same authorized domain service as the native action, including hooks, invariants and lifecycle work. Do not opt in when these cannot be shared. Throw on failure and defer external side effects until commit. Never register force delete or bulk operations as direct chat actions in this version.

The card shows the action, exact record and consequences. A destructive action uses its own **Confirm deletion** control. A typed response or the model cannot trigger execution. The server rechecks the panel mode, role, record eligibility, permissions, version and exact displayed consequence. It locks the scoped record and uses a shared native/chat claim plus a durable transaction claim. A failed action rolls back and needs a fresh proposal, not an automatic retry. Once a write commits, chat shows an execution receipt and refreshes the matching open list. Activity logging uses the existing opt-in activity setting.

### Confirm a supported create or edit in chat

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

### Resolve a named relationship in a native draft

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

### Assign chat attachments to native upload fields

Ask the assistant to prepare a create or edit draft, including an upload-only draft. Expand **Assign files to fields** in the draft card. Each eligible destination has a native Filament FileUpload control labelled with the field and its visibility. Drop files or browse, wait for the upload indicator to finish, check thumbnails and filenames, then choose **Review draft**. The same button opens the native form with the draft data and any files you assigned, or with just the draft data if no files were chosen. It does not navigate while an upload is pending or failed. Retry or remove a failed file before reviewing. The user can review or reorder an enabled gallery there before clicking the native save button.

For example, an item form can declare:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('main_image')->image()->required()
    ->disk('public')->directory('items/covers')->visibility('public');
FileUpload::make('attached_images')->image()->multiple()->reorderable()->maxFiles(6)
    ->disk('public')->directory('items/gallery')->visibility('public');
FileUpload::make('search_reference_images')->image()->multiple()
    ->disk('local')->directory('items/references')->visibility('private');
FileUpload::make('documents')->multiple()->acceptedFileTypes(['application/pdf'])
    ->disk('local')->directory('items/documents')->visibility('private');
```

Cast multiple-file attributes to arrays in the Eloquent model. Configure a private disk with a private root and `'visibility' => 'private'` for private destinations. Filament 5.12 explicitly sets public visibility for public fields and inherits the disk’s default on private writes. Configure Livewire’s temporary upload disk outside public web roots and public storage links, and run Laravel’s scheduler. There is no new migration. The package checks the assistant gate, prepare-change restriction, resource and record policy, field filter, and original panel, guard, actor and tenant scope. The multipart endpoint uses the panel’s authenticated tenant route group. Configure the panel with session and CSRF middleware as for other authenticated forms.

The server stages at most ten files per submission, up to 12 MiB each, subject to PHP, web server, Livewire and native field limits. Exceptionally long filenames may exceed the temporary filesystem component limit. Filament validates the field's MIME, size and count rules both at handoff and on the native form. New gallery files follow existing paths in submitted order. Occupied single-file destinations must be changed directly on the native form. Uploaded bytes, filenames, storage paths and preview URLs never enter an assistant tool call. The tray uses Livewire temporary uploads for FilePond feedback. The browser then sends the selected original files in one CSRF-protected multipart POST. The server validates them against the mounted destination fields and creates the draft-owned temporary copies. Account for both transfers when setting request limits. Refresh Filament’s published assets after upgrading with `php artisan filament:assets`.

On native review, staged PNG, JPEG, GIF, WebP and AVIF images have session-authorized, non-cacheable previews. Other allowed types show their filename and size. Their authorized URL returns a binary attachment with MIME sniffing disabled, including for HTML and SVG. Preview access rechecks the draft owner, panel, tenant, expiry, record and field authorization. The native Save action is still required for final storage. Livewire manages its ordinary temporary uploads; the assistant manages only its draft-owned copies.

The assistant's form description reports visible, writable upload fields, without file contents or paths, and distinguishes uploads supported in the draft from uploads that must be completed during native review. This description does not enable new upload destinations.

Only top-level stock writable FileUpload fields with native storage and randomized naming are eligible. Custom components, preserved/custom filenames, browser image editing, configured crop/resize, hidden or disabled fields, and sensitive field names stay in the native uploader. A checked-out record that changed or a draft older than 30 minutes requires a fresh draft. Attaching files replaces the proposal with a new native-review draft, including on resources that support confirmed chat saves. Text-only proposals retain their existing workflow.

**Discard attachment draft** on the review page invalidates the draft and deletes its staged uploads. Leaving the page simply abandons the review. The hourly scheduler removes expired, package-signed files from Livewire’s temporary directory. Final storage paths and unrelated temporary uploads are outside that cleanup.

#### Private attachment destinations and native review

For a private field on Laravel’s stock local disk, set the disk’s default file visibility to `private`, keep private file permissions owner-only (normally `0600`), and provision the disk root outside the public directory and public storage links. Use a destination directory without symlinks. The assistant checks the configured and resolved disk when listing destinations, staging uploads, opening the form and saving. Changing the destination disk or visibility invalidates a pending handoff.

For a remote or custom disk, the application owner must independently verify private object access, default write permissions and serving policy. Then list that specific disk in the published assistant configuration. For example:

```php
'trusted_private_attachment_disks' => ['private_item_references'],
```

This list is empty by default. An explicit public disk name, public default visibility or non-private configured ACL disqualifies the disk. Standard local disks must pass the local checks even when listed. The package cannot inspect cloud bucket policies or external web server aliases. When a destination is ineligible, use the native uploader.

Livewire’s signed component snapshot identifies an attachment review across requests. Native save requires the matching session review and unexpired owning draft, current authorization, and the original field assignment for each remaining staged upload. Removing or reordering files and adding ordinary files with the native uploader are supported. If a review expires or its session entry is evicted, open a fresh draft.

### Optional browser dictation

Set `'browser_dictation' => true` in `config/filament-ai-assistant.php` and run `php artisan filament:assets` after updating the package. The default is disabled.

Set `browser_dictation_locale` to `ar-YE` (Arabic, Yemen; default) or `ar-SA` (Arabic, Saudi Arabia). Unsupported setting values use the default. Open the chat and select the microphone beside **Send**. The first use in an open composer shows a short privacy notice with **Continue** before a microphone session starts. The browser may request microphone permission and send audio to its speech provider. Browser, device and language support vary. This feature uses the browser’s built-in recognition service and requires no package API key. The package receives no audio.

While listening, tentative words appear inside the message frame and can change or disappear as the browser revises them. Each finalized phrase immediately joins the editable draft. You can keep typing and editing while you dictate. Press the microphone again to stop and receive any last final result. Sending, closing chat or navigating ends capture and drops tentative words. Only the editable draft is sent when you press **Send**. A phrase that exceeds the message limit leaves the existing draft intact.

### Test attachment previews in Chromium

With the Composer development dependencies, Python Playwright and Chromium installed, run `python3 tests/browser/attachment_preview.py`. Set `PHP_BINARY` or `CHROMIUM_EXECUTABLE` when those executables are outside the defaults. The check starts a loopback Testbench host with a synthetic admin, SQLite database and fake AI responses. It selects a generated PNG in the chat’s Filament picker, follows the review redirect and verifies the native thumbnail’s filename and pixels and a generic document’s filename and binary response before Save.
