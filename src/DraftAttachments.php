<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Schemas\Schema;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration as TemporaryStorage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

final class DraftAttachments
{
    public static function isPreviewImage(string $mime): bool
    {
        return in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif'], true);
    }

    public function fields(Schema $form, bool $includeOccupied = false): array
    {
        $disk = TemporaryStorage::disk();
        $config = config("filesystems.disks.$disk", []);
        if (($config['visibility'] ?? null) === 'public' || $disk === 'public'
            || (isset($config['root']) && str_starts_with(rtrim($config['root'], '/').'/', rtrim(public_path(), '/').'/'))) {
            return [];
        }
        $result = [];
        foreach ($form->getFlatFields(withAbsoluteKeys: true) as $field) {
            if ($field::class !== FileUpload::class) {
                continue;
            }
            $path = Str::after($field->getStatePath(), 'data.');
            if (! preg_match('/^[a-z][a-z0-9_]{0,99}$/D', $path)
                || ResourceRegistry::isSensitiveField($path)
                || ! FilamentAiAssistantPlugin::current()->allowsField($form->getLivewire()::getResource(), $path)
                || $field->isHidden() || $field->isDisabled() || ! $field->isDehydrated()
                || ! $this->allowsDestination($field) || ! $field->shouldStoreFiles() || $field->shouldPreserveFilenames() || ! $this->usesNativeStorage($field)
                || $field->isImageEditorExplicitlyEnabled() || $field->getImageCropAspectRatio()
                || $field->getImageResizeTargetHeight() || $field->getImageResizeTargetWidth()
                || (! $includeOccupied && ! $field->isMultiple() && filled($field->getRawState()))) {
                continue;
            }
            $stored = Arr::wrap($form->getRecord()?->getAttribute($path));
            if (! $includeOccupied && array_diff($stored, Arr::wrap($field->getRawState()))) {
                continue;
            }
            $result[$path] = $field;
        }

        return $result;
    }

    private function allowsDestination(FileUpload $field): bool
    {
        if ($field->getVisibility() === 'public') {
            return true;
        }
        $name = $field->getDiskName();
        $disk = $field->getDisk();
        $configured = config("filesystems.disks.$name", []);
        $effective = method_exists($disk, 'getConfig') ? $disk->getConfig() : [];
        if ($name === 'public' || $field->getVisibility() !== 'private') {
            return false;
        }
        foreach ([$configured, $effective] as $options) {
            if (($options['visibility'] ?? 'private') !== 'private' || ($options['options']['ACL'] ?? 'private') !== 'private') {
                return false;
            }
        }

        if ($disk::class === LocalFilesystemAdapter::class && $disk->getAdapter()::class === \League\Flysystem\Local\LocalFilesystemAdapter::class) {
            $root = realpath($disk->path(''));
            if ($root === false || ($effective['visibility'] ?? null) !== 'private'
                || (($effective['permissions']['file']['private'] ?? 0600) & 0077) !== 0) {
                return false;
            }
            $directory = trim($field->getDirectory() ?? '', '/');
            if (str_contains($directory, '\\') || in_array('..', explode('/', $directory), true)) {
                return false;
            }
            $destination = $root;
            foreach (array_filter(explode('/', $directory), 'strlen') as $segment) {
                $destination .= '/'.$segment;
                if (is_link($destination)) {
                    return false;
                }
            }
            $publicRoots = [public_path(), storage_path('app/public'), ...array_values(config('filesystems.links', []))];
            foreach ($publicRoots as $publicRoot) {
                $publicRoot = realpath($publicRoot) ?: $publicRoot;
                if (str_starts_with(rtrim($destination, '/').'/', rtrim($publicRoot, '/').'/')) {
                    return false;
                }
            }

            return true;
        }

        return in_array($name, config('filament-ai-assistant.trusted_private_attachment_disks', []), true);
    }

    public function destinationBindings(Schema $form, array $manifest): array
    {
        $fields = $this->fields($form, includeOccupied: true);
        $bindings = [];
        foreach (array_keys($manifest) as $path) {
            abort_unless(isset($fields[$path]), 403);
            $bindings[$path] = [$fields[$path]->getDiskName(), $fields[$path]->getVisibility()];
        }

        return $bindings;
    }

    public function verifyMountedFiles(array $state, array $manifest): void
    {
        $seen = [];
        foreach ($state as $path => $value) {
            foreach (Arr::dot(Arr::wrap($value)) as $key => $file) {
                if (! $file instanceof TemporaryUploadedFile || ! str_starts_with($file->getFilename(), 'fia-')) {
                    continue;
                }
                $name = $file->getFilename();
                abort_unless(! str_contains((string) $key, '.') && in_array($name, $manifest[$path] ?? [], true)
                    && ! isset($seen[$name]), 403);
                abort_unless($file->exists(), 410);
                $seen[$name] = true;
            }
        }
    }

    private function usesNativeStorage(FileUpload $field): bool
    {
        // Filament exposes setters but no getters for these storage callbacks.
        foreach (['saveUploadedFileUsing', 'getUploadedFileNameForStorageUsing'] as $property) {
            if (! property_exists(BaseFileUpload::class, $property)) {
                return false;
            }
            $callback = (new \ReflectionProperty(BaseFileUpload::class, $property))->getValue($field);
            if (! $callback instanceof \Closure || (new \ReflectionFunction($callback))->getClosureScopeClass()?->getName() !== BaseFileUpload::class) {
                return false;
            }
        }

        return true;
    }

    public function destinations(Schema $form): array
    {
        $options = [];
        foreach ($this->fields($form) as $path => $field) {
            $options[$path] = [
                'label' => strip_tags((string) $field->getLabel()),
                'multiple' => $field->isMultiple(),
                'accept' => implode(',', $field->getAcceptedFileTypes() ?? []),
                'visibility' => $field->getVisibility(),
                'maxFiles' => $field->getMaxFiles(),
                'maxSize' => $field->getMaxSize(),
            ];
        }

        return $options;
    }

    /** Only server-generated temporary filenames enter the session manifest. */
    public function stage(Schema $form, array $uploads, int $expires): array
    {
        $fields = $this->fields($form);
        Validator::make(['files' => $uploads], [
            'files' => ['required', 'array', 'max:10'],
            'files.*' => ['required', 'array', 'list', 'max:10'],
            'files.*.*' => ['bail', 'required', 'file', 'max:12288', ...TemporaryStorage::rules()],
        ])->validate();
        $count = array_sum(array_map('count', $uploads));
        if ($count > 10 || array_diff_key($uploads, $fields)) {
            throw ValidationException::withMessages(['attachments' => __('filament-ai-assistant::assistant.attachment_invalid')]);
        }

        $owned = [];
        try {
            foreach ($uploads as $path => $files) {
                foreach ($files as $file) {
                    $name = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded($file);
                    $signature = substr(hash_hmac('sha256', $expires.'-'.$name, app('encrypter')->getKey()), 0, 24);
                    $name = "fia-{$expires}-{$signature}-{$name}";
                    if (strlen($name) > 240 || ! TemporaryStorage::storage()->putFileAs(TemporaryStorage::directory(), $file, $name, 'private')) {
                        throw ValidationException::withMessages(['attachments' => __('filament-ai-assistant::assistant.attachment_invalid')]);
                    }
                    $owned[$path][] = $name;
                }
            }
            $this->fill($form, $owned);
        } catch (\Throwable $error) {
            $this->discard($owned);
            throw $error;
        }

        return $owned;
    }

    public function fill(Schema $form, array $owned): void
    {
        $fields = $this->fields($form);
        foreach ($owned as $path => $names) {
            abort_unless(isset($fields[$path]), 409);
            $field = $fields[$path];
            $state = Arr::wrap($field->getRawState());
            foreach ($names as $name) {
                $file = TemporaryUploadedFile::createFromLivewire($name);
                abort_unless($file->exists(), 410);
                // A predictable/custom storage name could overwrite an existing object.
                if ($field->getUploadedFileNameForStorage($file) !== $file->hashName()) {
                    throw ValidationException::withMessages(['attachments' => __('filament-ai-assistant::assistant.attachment_invalid')]);
                }
                $state[(string) Str::uuid()] = $file;
            }
            if (! $field->isMultiple() && count($state) > 1) {
                throw ValidationException::withMessages(['attachments' => __('filament-ai-assistant::assistant.attachment_invalid')]);
            }
            Validator::make([$path => $state], [$path => $field->getValidationRules()])->validate();
            $field->rawState($state);
        }
    }

    public function discard(array $owned): void
    {
        foreach (Arr::flatten($owned) as $name) {
            TemporaryStorage::storage()->delete(TemporaryStorage::path($name, false));
        }
    }

    public function prune(): void
    {
        foreach (TemporaryStorage::storage()->files(TemporaryStorage::directory()) as $path) {
            if (preg_match('/^fia-([0-9]+)-([a-f0-9]{24})-([A-Za-z0-9]{30}-meta[A-Za-z0-9_+=]+-\.bin)$/D', basename($path), $matches)
                && (int) $matches[1] <= now()->timestamp
                && hash_equals(substr(hash_hmac('sha256', $matches[1].'-'.$matches[3], app('encrypter')->getKey()), 0, 24), $matches[2])) {
                TemporaryStorage::storage()->delete($path);
            }
        }
    }
}
