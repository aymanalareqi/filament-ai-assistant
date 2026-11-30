<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Gate;

/** @internal Opted-in single BelongsTo selections, with native-form persistence only. */
final class RelationshipSelections
{
    public function configured(Schema $form): array
    {
        return FilamentAiAssistantPlugin::current()->relationshipSelections($form->getLivewire()::getResource());
    }

    public function field(Schema $form, string $path): ?Select
    {
        $field = app(ResourceRegistry::class)->writableFields($form)[$path] ?? null;

        if (! $field instanceof Select || $field->isMultiple()) {
            return null;
        }
        $relationship = $field->getRelationship();

        return $relationship instanceof BelongsTo && $relationship->getForeignKeyName() === $path ? $field : null;
    }

    public function resolve(Schema $form, array $requested): array
    {
        $definitions = $this->configured($form);
        $patch = $preview = [];
        foreach ($definitions as $path => $definition) {
            if (! array_key_exists($path, $requested)) {
                if (array_intersect($definition['depends_on'], array_keys($patch))
                    && filled(data_get($form->getLivewire()->data, $path))) {
                    $this->fail('relationship_dependent', $path);
                }

                continue;
            }
            $field = $this->field($form, $path) ?? $this->fail('relationship_unavailable', $path);
            $current = $field->getState();
            $requestedName = $requested[$path];
            if ($requestedName === null) {
                if ($field->isRequired()) {
                    $this->fail('relationship_unavailable', $path);
                }
                $value = $label = null;
            } else {
                if (! is_string($requestedName) || trim($requestedName) === '' || mb_strlen($requestedName) > 200) {
                    $this->fail('relationship_unavailable', $path);
                }
                $this->requireDependencies($form, $definition['depends_on']);
                $relationship = $field->getRelationship();
                $query = ($definition['query'])(trim($requestedName));
                if (! $query instanceof Builder || $query->getModel()::class !== $relationship->getRelated()::class) {
                    $this->fail('relationship_unavailable', $path);
                }

                $matches = [];
                $candidates = $query->limit(51)->get();
                if ($candidates->count() > 50) {
                    $this->fail('relationship_unavailable', $path);
                }
                foreach ($candidates as $candidate) {
                    if (! $this->canView($candidate)) {
                        continue;
                    }
                    $key = (string) $candidate->getAttribute($relationship->getOwnerKeyName());
                    if ($record = $this->nativeRecord($field, $key)) {
                        $matches[$key] = strip_tags($field->getOptionLabel(withDefault: false) ?? trim($requestedName));
                    }
                }
                $field->state($current);
                if (count($matches) > 1) {
                    $this->fail('relationship_ambiguous', $path);
                }
                if ($matches === []) {
                    $this->fail('relationship_unavailable', $path);
                }
                $value = (string) array_key_first($matches);
                $label = reset($matches);
            }
            $field->state($value);
            if ((string) $current !== (string) $value || array_intersect($definition['depends_on'], array_keys($patch))) {
                $patch[$path] = $value;
                $preview[] = [
                    'label' => strip_tags((string) $field->getLabel()),
                    'current' => null,
                    'proposed' => $label,
                ];
            }
        }

        return [$patch, $preview];
    }

    public function apply(Schema $form, array $patch): void
    {
        $definitions = $this->configured($form);
        foreach ($patch as $path => $value) {
            abort_unless(isset($definitions[$path]), 409);
            $field = $this->field($form, $path);
            abort_unless($field !== null, 409);
            if ($value === null) {
                abort_if($field->isRequired(), 409);
                $field->state(null);

                continue;
            }
            $this->requireDependencies($form, $definitions[$path]['depends_on']);
            abort_unless(is_scalar($value) && $this->nativeRecord($field, (string) $value), 409);
        }
    }

    private function requireDependencies(Schema $form, array $dependencies): void
    {
        foreach ($dependencies as $path) {
            $field = $this->field($form, $path);
            $value = $field?->getState();
            if (! is_scalar($value) || ! $field || ! $this->nativeRecord($field, (string) $value)) {
                $this->fail('relationship_unavailable', $path);
            }
        }
    }

    private function nativeRecord(Select $field, string $key): ?Model
    {
        // The native Select applies its own relationship query, including Get-dependent filters.
        $field->state($key);
        if ($field->getInValidationRuleValues() === []) {
            return null;
        }
        $record = $field->getSelectedRecord();

        return $record && $this->canView($record)
            && (string) $record->getAttribute($field->getRelationship()->getOwnerKeyName()) === $key
            ? $record
            : null;
    }

    private function canView(Model $record): bool
    {
        $user = Filament::auth()->user();

        return $user !== null && Gate::forUser($user)->allows('view', $record);
    }

    private function fail(string $code, string $path): never
    {
        throw new FormTargetException($code, __('filament-ai-assistant::assistant.errors.'.$code, ['field' => $path]));
    }
}
