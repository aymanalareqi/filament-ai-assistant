<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

final class DraftStore
{
    public function __construct(private ResourceRegistry $resources, private AssistantActivityRecorder $activity) {}

    /**
     * @param  list<array{field: string, value: mixed}>  $changes
     * @return array{id: string, url: string, label: string, fields: array}
     */
    public function prepare(string $slug, string $operation, ?string $key, array $changes): array
    {
        $plugin = FilamentAiAssistantPlugin::current();
        abort_unless($plugin?->canUse() && ! $plugin->restrictsTool('prepare_change'), 403);

        $resource = $this->resources->resource($slug);
        ['page' => $page, 'form' => $form, 'record' => $record] = $this->resources->form($resource, $operation, $key);
        $fields = $this->resources->fields($form);
        $relations = app(RelationshipSelections::class);
        $definitions = $relations->configured($form);
        $patch = $preview = $requestedRelations = [];
        $seen = [];

        foreach ($changes as $change) {
            $path = $change['field'];

            if (isset($seen[$path]) || (! isset($fields[$path]) && ! isset($definitions[$path]))) {
                throw ValidationException::withMessages(['assistant' => __('filament-ai-assistant::assistant.errors.unsupported_field', ['field' => $path])]);
            }

            $seen[$path] = true;
            if (isset($definitions[$path])) {
                $requestedRelations[$path] = $change['value'] ?? null;

                continue;
            }

            $field = $fields[$path];
            $current = $field->getState();
            $proposed = $this->resources->normalize($field, $change['value'] ?? null);
            if ($current === $proposed) {
                continue;
            }

            $patch[$path] = $proposed;
            $preview[] = [
                'label' => strip_tags((string) $field->getLabel()),
                'current' => $this->previewValue($current),
                'proposed' => $this->previewValue($proposed),
            ];
        }

        foreach ($patch as $path => $value) {
            $fields[$path]->state($value);
        }
        [$relationshipPatch, $relationshipPreview] = $relations->resolve($form, $requestedRelations);
        $destinations = app(DraftAttachments::class)->destinations($form);
        if ($patch === [] && $relationshipPatch === [] && ($changes !== [] || $destinations === [])) {
            throw ValidationException::withMessages(['assistant' => __('filament-ai-assistant::assistant.errors.no_changes')]);
        }

        $id = (string) Str::uuid();
        $drafts = array_filter(session()->get('filament-ai-assistant.drafts', []), fn (array $draft): bool => $draft['expires'] > now()->timestamp);
        $drafts[$id] = [
            'actor' => $this->actor(),
            'panel' => Filament::getCurrentPanel()->getId(),
            'tenant' => $this->tenant(),
            'resource' => $resource,
            'record' => $record === null ? null : (string) $record->getKey(),
            'version' => $this->fingerprint($record),
            'operation' => $operation,
            'patch' => $patch,
            'relationship_patch' => $relationshipPatch,
            'expires' => now()->addMinutes(30)->timestamp,
        ];
        if ($destinations !== []) {
            $drafts[$id]['attachment_scope'] = $plugin->chatScope();
        }
        $integration = $this->saveIntegration($plugin, $resource, $operation, $patch);
        $numericReview = null;
        $input = null;
        if ($patch !== [] && $relationshipPatch === [] && $integration !== null && app($resource::getModel())->getConnection() === DB::connection()) {
            try {
                $input = $this->confirmationInput($page, $patch, app($integration));
            } catch (ValidationException) {
                // The native form lets the user complete missing or invalid inputs.
            }
            if ($input !== null) {
                if ($integration === NativeNumericFieldSave::class) {
                    $field = array_key_first($input);
                    $numericReview = app(NativeNumericFieldSave::class)->review($page, $field);
                    $preview[0]['label'] = $numericReview['changeLabel'];
                    $preview[0]['current'] = $this->previewValue($record->getAttribute($field));
                    $preview[0]['proposed'] = $this->previewValue($input[$field]);
                }
                $drafts[$id]['confirmation'] = ['integration' => $integration, 'input' => $input, 'scope' => $plugin->chatScope(), 'numeric_review' => $numericReview];
            }
        }
        session()->put('filament-ai-assistant.drafts', array_slice($drafts, -8, preserve_keys: true));

        return [
            'id' => $id,
            'url' => $resource::getUrl($operation, [
                ...($record === null ? [] : ['record' => $record]),
                'assistantDraft' => $id,
            ]),
            'label' => $resource::getModelLabel(),
            'fields' => [...$preview, ...$relationshipPreview],
            ...($destinations && $numericReview === null ? ['upload_fields' => $destinations] : []),
            ...($numericReview === null ? [] : ['numeric_review' => $numericReview]),
            ...($input === null ? [] : ['confirmed_input' => $integration === AutomaticNativeSave::class && $record !== null ? array_intersect_key($input, $patch) : $input, 'operation' => $operation, 'record_id' => $drafts[$id]['record']]),
        ];
    }

    public function attach(string $id, array $uploads): string
    {
        $key = 'filament-ai-assistant.drafts.'.$id;
        $draft = $this->ownedAttachmentDraft($id);
        abort_unless($draft['expires'] > now()->timestamp, 410);
        abort_if(isset($draft['attachments']), 409);
        $resource = $draft['resource'];
        ['form' => $form, 'record' => $record] = $this->attachmentForm($draft);
        $attachments = app(DraftAttachments::class);
        $draft['attachments'] = $attachments->stage($form, $uploads, $draft['expires']);
        try {
            $draft['attachment_destinations'] = $attachments->destinationBindings($form, $draft['attachments']);
        } catch (\Throwable $error) {
            $attachments->discard($draft['attachments']);
            throw $error;
        }
        if (isset($draft['confirmation'])) {
            // Compete with an in-flight text confirmation using its existing unique claim.
            try {
                abort_unless(DB::table('filament_ai_assistant_confirmations')->insertOrIgnore([
                    'id' => $id, 'expires' => $draft['expires'],
                ]), 409);
            } catch (\Throwable $error) {
                app(DraftAttachments::class)->discard($draft['attachments']);
                throw $error;
            }
        }
        unset($draft['confirmation']);
        // Rotate the identifier so a previously opened review cannot save the old snapshot.
        $newId = (string) Str::uuid();
        session()->forget($key);
        session()->put('filament-ai-assistant.drafts.'.$newId, $draft);

        return $resource::getUrl($draft['operation'], [
            ...($record ? ['record' => $record] : []), 'assistantDraft' => $newId,
        ]);
    }

    private function attachmentForm(array $draft): array
    {
        $resource = $draft['resource'];
        ['page' => $page, 'form' => $form, 'record' => $record] = $this->resources->form($resource, $draft['operation'], $draft['record']);
        $this->authorize($page, $draft);
        $this->verifyVersion($page, $draft);
        $fields = $this->resources->fields($form);
        foreach ($draft['patch'] as $path => $value) {
            abort_unless(isset($fields[$path]), 409);
            $fields[$path]->state($value);
        }
        app(RelationshipSelections::class)->apply($form, $draft['relationship_patch'] ?? []);

        return ['form' => $form, 'record' => $record];
    }

    public function trayDestinations(string $id): array
    {
        // A previous Livewire snapshot can outlive its draft after handoff or expiry.
        if (! $this->isPending($id)) {
            return [];
        }

        $draft = $this->ownedAttachmentDraft($id);
        abort_unless($draft['expires'] > now()->timestamp && ! isset($draft['attachments']), 410);

        return app(DraftAttachments::class)->destinations($this->attachmentForm($draft)['form']);
    }

    public function reviewFileMetadata(CreateRecord|EditRecord $page, string $id, string $key, array $metadata): array
    {
        $draft = $this->ownedAttachmentDraft($id);
        abort_unless($draft['expires'] > now()->timestamp && session()->get('filament-ai-assistant.reviews.'.$page->getId().'.id') === $id, 410);
        $this->authorize($page, $draft);
        $this->verifyVersion($page, $draft);
        $field = $page->getSchemaComponent($key);
        if (! $field instanceof FileUpload) {
            return $metadata;
        }
        $path = Str::after($field->getStatePath(), 'data.');
        $names = $draft['attachments'][$path] ?? [];
        if ($names === []) {
            return $metadata;
        }
        $bindings = app(DraftAttachments::class)->destinationBindings($page->getSchema('form'), [$path => $names]);
        abort_unless($bindings[$path] === $draft['attachment_destinations'][$path], 403);
        foreach ($field->getRawState() ?? [] as $fileKey => $file) {
            if (! $file instanceof TemporaryUploadedFile
                || ! in_array($file->getFilename(), $names, true)) {
                continue;
            }
            abort_unless($file->exists(), 410);
            $type = $file->getMimeType();
            $metadata[$fileKey] = [
                'name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'type' => DraftAttachments::isPreviewImage($type) ? $type : 'application/octet-stream',
                'url' => Filament::getCurrentPanel()->route('assistant-attachment-preview', array_filter([
                    'draft' => $id, 'field' => $path, 'token' => hash('sha256', $file->getFilename()), 'tenant' => Filament::getTenant(),
                ])),
            ];
        }

        return $metadata;
    }

    public function previewFile(string $id, string $field, string $token): TemporaryUploadedFile
    {
        $draft = $this->ownedAttachmentDraft($id);
        abort_unless($draft['expires'] > now()->timestamp, 410);
        $names = $draft['attachments'][$field] ?? [];
        abort_unless($names !== [], 404);
        $form = $this->attachmentForm($draft)['form'];
        $bindings = app(DraftAttachments::class)->destinationBindings($form, [$field => $names]);
        abort_unless($bindings[$field] === $draft['attachment_destinations'][$field], 403);
        foreach ($names as $name) {
            if (hash_equals(hash('sha256', $name), $token)) {
                $file = TemporaryUploadedFile::createFromLivewire($name);
                abort_unless($file->exists(), 410);

                return $file;
            }
        }
        abort(404);
    }

    public function cancelAttachments(string $id): void
    {
        $draft = $this->ownedAttachmentDraft($id);
        abort_unless(isset($draft['attachments']), 409);
        session()->forget('filament-ai-assistant.drafts.'.$id);
        app(DraftAttachments::class)->discard($draft['attachments']);
    }

    private function ownedAttachmentDraft(string $id): array
    {
        $key = 'filament-ai-assistant.drafts.'.$id;
        $draft = session()->get($key);
        $plugin = FilamentAiAssistantPlugin::current();
        abort_unless($draft && $plugin?->canUse() && ! $plugin->restrictsTool('prepare_change')
            && ($draft['attachment_scope'] ?? null) === $plugin->chatScope()
            && $draft['actor'] === $this->actor() && $draft['tenant'] === $this->tenant()
            && $draft['panel'] === Filament::getCurrentPanel()->getId()
            && $this->resources->contains($draft['resource']), 403);

        return $draft;
    }

    private function saveIntegration(FilamentAiAssistantPlugin $plugin, string $resource, string $operation, array $patch): ?string
    {
        $key = count($patch) === 1 && $operation === 'edit' ? array_key_first($patch) : null;

        return $plugin->confirmedSaveIntegration($resource)
            ?? ($key !== null && $plugin->nativeNumericFieldEdit($resource, $key) !== null ? NativeNumericFieldSave::class : null)
            ?? ($plugin->usesAutomaticChatExecution() ? AutomaticNativeSave::class : null);
    }

    private function confirmationInput(CreateRecord|EditRecord $page, array $patch, ConfirmedSaveIntegration $integration): ?array
    {
        $form = $page->getSchema('form');
        $fields = $this->resources->fields($form);
        foreach ($patch as $path => $value) {
            if (! isset($fields[$path])) {
                return null;
            }
            $fields[$path]->state($value);
        }
        $form->validate();
        $input = $integration->preview($page, $patch);
        if ($input === null || array_diff_key($patch, $input) || array_diff_key($input, $this->resources->fields($form))) {
            return null;
        }
        foreach ($input as $value) {
            if ($value !== null && ! is_scalar($value)) {
                return null;
            }
        }

        return $input;
    }

    public function confirm(string $id): string
    {
        $draft = session()->get('filament-ai-assistant.drafts.'.$id);
        $confirmation = $draft['confirmation'] ?? null;
        $plugin = FilamentAiAssistantPlugin::current();
        abort_unless($confirmation && $plugin?->canUse() && ! $plugin->restrictsTool('prepare_change')
            && $plugin->chatScope() === $confirmation['scope'], 403);
        $resource = $draft['resource'];
        abort_unless($this->resources->contains($resource)
            && $this->saveIntegration($plugin, $resource, $draft['operation'], $draft['patch']) === $confirmation['integration'], 403);
        abort_unless($draft['expires'] > now()->timestamp, 410);
        abort_unless(app($resource::getModel())->getConnection() === DB::connection(), 409);

        [$page, $savedRecord] = DB::transaction(function () use ($id, $resource, $draft, $confirmation): array {
            $claims = DB::table('filament_ai_assistant_confirmations');
            (clone $claims)->where('expires', '<=', now()->timestamp)->delete();
            abort_unless($claims->insertOrIgnore(['id' => $id, 'expires' => $draft['expires']]), 409);
            abort_unless($draft['expires'] > now()->timestamp, 410);
            if ($draft['record'] !== null) {
                $record = $resource::getEloquentQuery()->whereKey($draft['record'])->lockForUpdate()->first();
                abort_unless($record && $resource::canEdit($record), 403);
                abort_unless($this->fingerprint($record) === $draft['version'], 409);
            }
            ['page' => $page] = $this->resources->form($resource, $draft['operation'], $draft['record']);
            $this->authorize($page, $draft);
            $integration = app($confirmation['integration']);
            $input = $this->confirmationInput($page, $draft['patch'], $integration);
            abort_unless($input !== null && $input === $confirmation['input'], 409);
            if ($integration instanceof NativeNumericFieldSave) {
                abort_unless($integration->review($page, array_key_first($input)) === ($confirmation['numeric_review'] ?? null), 409);
            }
            $this->activity->watch($page, $id, 'draft:'.$draft['operation'], $resource::getModelLabel(), $draft['record'] === null ? [] : [$draft['record']]);
            $integration->save($page, $input);

            return [$page, $this->activity->savedRecord($page) ?? $page->getRecord()];
        });
        session()->forget('filament-ai-assistant.drafts.'.$id);
        if ($savedRecord instanceof Model) {
            $this->activity->draftSaved($page, $savedRecord);
        } else {
            $this->activity->chatSaveFinished($page);
        }
        Log::info('Filament AI assistant chat draft saved.', [
            'actor_id' => $draft['actor'], 'resource' => $resource, 'operation' => $draft['operation'],
            'record_id' => $savedRecord?->getKey(), 'fields' => array_keys($confirmation['input']),
        ]);

        return $resource::getSlug(Filament::getCurrentPanel());
    }

    public function isPending(string $id): bool
    {
        return session()->get('filament-ai-assistant.drafts.'.$id.'.expires', 0) > now()->timestamp;
    }

    public function load(CreateRecord|EditRecord $page, string $id): void
    {
        if (session()->get('filament-ai-assistant.reviews.'.$page->getId().'.id') === $id) {
            return;
        }

        $draft = session()->get('filament-ai-assistant.drafts.'.$id);
        $this->authorize($page, $draft);
        abort_unless($draft['expires'] > now()->timestamp, 410, __('filament-ai-assistant::assistant.errors.expired'));
        $this->verifyVersion($page, $draft);
        if (isset($draft['confirmation'])) {
            // Opening the native form and confirming in chat are mutually exclusive for this proposal.
            abort_unless(DB::table('filament_ai_assistant_confirmations')->insertOrIgnore(['id' => $id, 'expires' => $draft['expires']]), 409);
            unset($draft['confirmation']);
            session()->put('filament-ai-assistant.drafts.'.$id, $draft);
        }

        $fields = $this->resources->fields($page->getSchema('form'));
        foreach ($draft['patch'] as $path => $value) {
            abort_unless(isset($fields[$path]), 409, __('filament-ai-assistant::assistant.errors.changed'));
            $fields[$path]->state($value);
        }

        app(RelationshipSelections::class)->apply($page->getSchema('form'), $draft['relationship_patch'] ?? []);

        if (isset($draft['attachments'])) {
            $attachments = app(DraftAttachments::class);
            abort_unless($attachments->destinationBindings($page->getSchema('form'), $draft['attachments']) === ($draft['attachment_destinations'] ?? null), 403);
            $attachments->fill($page->getSchema('form'), $draft['attachments']);
            \Livewire\store($page)->set('assistantAttachmentDraft', $id);
            request()->attributes->set('filament-ai-assistant.attachment-review', $id);
        }
        $reviews = array_filter(session()->get('filament-ai-assistant.reviews', []), fn (array $review): bool => $review['expires'] > now()->timestamp);
        $reviews[$page->getId()] = ['id' => $id, ...$draft, 'patch' => array_keys($draft['patch'] + ($draft['relationship_patch'] ?? []))];
        session()->put('filament-ai-assistant.reviews', array_slice($reviews, -16, preserve_keys: true));
    }

    /** @return array<string, mixed>|null */
    public function beforeSave(CreateRecord|EditRecord $page): ?array
    {
        $review = session()->get('filament-ai-assistant.reviews.'.$page->getId());

        $binding = \Livewire\store($page)->get('assistantAttachmentDraft');
        $manifest = [];
        if ($binding !== null || isset($review['attachments'])) {
            abort_unless($binding !== null && ($review['id'] ?? null) === $binding, 410);
            abort_unless(session()->has('filament-ai-assistant.drafts.'.$binding), 410);
            $draft = $this->ownedAttachmentDraft($binding);
            $this->authorize($page, $draft);
            abort_unless($draft['expires'] > now()->timestamp, 410);
            $manifest = $draft['attachments'] ?? [];
            abort_unless($manifest !== [] && $manifest === ($review['attachments'] ?? null), 403);
            abort_unless(app(DraftAttachments::class)->destinationBindings($page->getSchema('form'), $manifest)
                === ($draft['attachment_destinations'] ?? null), 403);
        }
        app(DraftAttachments::class)->verifyMountedFiles($page->data ?? [], $manifest);

        if ($review !== null) {
            $this->authorize($page, $review);
            abort_unless($review['expires'] > now()->timestamp && session()->has('filament-ai-assistant.drafts.'.$review['id']), 410, __('filament-ai-assistant::assistant.errors.expired'));
            if (! empty($review['relationship_patch'])) {
                $form = $page->getSchema('form');
                $relations = app(RelationshipSelections::class);
                $submitted = [];
                foreach (array_keys($review['relationship_patch']) as $path) {
                    $field = $relations->field($form, $path);
                    abort_unless($field !== null, 409);
                    $submitted[$path] = $field->getState();
                }
                $relations->apply($form, $submitted);
            }
            $review['before'] = $this->draftFieldValues($this->verifyVersion($page, $review), $review['patch']);
        }

        return $review;
    }

    /** @param array<string, mixed> $review */
    public function afterSave(CreateRecord|EditRecord $page, array $review): void
    {
        $record = $page->getRecord() ?? $this->activity->savedRecord($page);
        $savedRecord = $record?->exists ? $record->fresh() : null;
        if ($savedRecord === null || ($review['operation'] === 'edit' && $this->fingerprint($savedRecord) === $review['version'])) {
            return;
        }

        $before = $review['before'];
        $after = $this->draftFieldValues($savedRecord, $review['patch']);
        $savedFields = array_values(array_filter($review['patch'], fn (string $path): bool => ($before[$path] ?? null) !== ($after[$path] ?? null)
            || array_key_exists($path, $before) !== array_key_exists($path, $after)));

        $this->activity->draftSaved($page, $savedRecord);

        Log::info('Filament AI assistant draft reviewed and saved.', [
            'actor_id' => $review['actor'],
            'resource' => $review['resource'],
            'record_id' => $savedRecord->getKey(),
            'operation' => $review['operation'],
            'proposed_fields' => $review['patch'],
            'saved_fields' => $savedFields,
        ]);

        \Livewire\store($page)->set('assistantAttachmentDraft', null);
        session()->forget('filament-ai-assistant.drafts.'.$review['id']);
        session()->forget('filament-ai-assistant.reviews.'.$page->getId());
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, mixed>
     */
    private function draftFieldValues(?Model $record, array $paths): array
    {
        $attributes = $record?->getRawOriginal() ?? [];
        $values = [];

        foreach ($paths as $path) {
            [$attribute, $child] = array_pad(explode('.', $path, 2), 2, null);

            if (! array_key_exists($attribute, $attributes)) {
                continue;
            }

            $value = $attributes[$attribute];
            if ($child === null) {
                $values[$path] = $value;

                continue;
            }

            $nested = is_string($value) ? json_decode($value, true) : $value;
            if (is_array($nested) && Arr::has($nested, $child)) {
                $values[$path] = Arr::get($nested, $child);
            }
        }

        return $values;
    }

    /** @param array<string, mixed>|null $draft */
    private function authorize(CreateRecord|EditRecord $page, ?array $draft): void
    {
        $record = $page instanceof EditRecord ? $page->getRecord() : null;
        $resource = $page::getResource();
        $plugin = FilamentAiAssistantPlugin::current();

        abort_unless($draft !== null && $plugin?->canUse() && ! $plugin->restrictsTool('prepare_change')
            && (! isset($draft['attachments']) || $draft['attachment_scope'] === $plugin->chatScope())
            && $plugin->allowsResource($resource)
            && $draft['actor'] === $this->actor()
            && $draft['panel'] === Filament::getCurrentPanel()->getId()
            && $draft['tenant'] === $this->tenant()
            && $draft['resource'] === $resource
            && $draft['operation'] === ($record === null ? 'create' : 'edit')
            && $draft['record'] === ($record === null ? null : (string) $record->getKey())
            && $resource::canViewAny()
            && ($record === null ? $resource::canCreate() : $resource::canEdit($record)), 403);
    }

    /** @param array<string, mixed> $draft */
    private function verifyVersion(CreateRecord|EditRecord $page, array $draft): ?Model
    {
        if (! $page instanceof EditRecord) {
            return null;
        }

        $resource = $page::getResource();
        $current = $this->resources->record($resource, (string) $page->getRecord()->getKey());

        abort_unless($resource::canEdit($current), 403);
        abort_unless($this->fingerprint($current) === $draft['version'], 409, __('filament-ai-assistant::assistant.errors.changed'));

        return $current;
    }

    private function fingerprint(?Model $record): ?string
    {
        if ($record === null) {
            return null;
        }

        $attributes = $record->getRawOriginal();
        ksort($attributes);

        return hash('sha256', serialize($attributes));
    }

    private function actor(): string
    {
        return (string) Filament::auth()->id();
    }

    private function tenant(): ?string
    {
        $tenant = Filament::getTenant();

        return $tenant === null ? null : $tenant::class.':'.$tenant->getKey();
    }

    private function previewValue(mixed $value): string
    {
        return match (true) {
            $value === null, $value === '' => '—',
            is_bool($value) => __('filament-ai-assistant::assistant.'.($value ? 'yes' : 'no')),
            is_scalar($value) => Str::limit(html_entity_decode(strip_tags((string) $value)), 400),
            default => '—',
        };
    }
}
