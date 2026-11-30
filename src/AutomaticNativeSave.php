<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use ReflectionMethod;
use ReflectionProperty;

final class AutomaticNativeSave implements ConfirmedSaveIntegration
{
    public function __construct(private ResourceRegistry $resources) {}

    public function preview(CreateRecord|EditRecord $page, array $patch): ?array
    {
        $creating = $page instanceof CreateRecord;
        $base = $creating ? CreateRecord::class : EditRecord::class;
        $methods = $creating
            ? ['create', 'mount', 'mutateFormDataBeforeCreate', 'handleRecordCreation']
            : ['save', 'mount', 'mutateFormDataBeforeFill', 'mutateFormDataBeforeSave', 'handleRecordUpdate'];
        foreach ($methods as $method) {
            if ((new ReflectionMethod($page, $method))->getDeclaringClass()->getName() !== $base) {
                return null;
            }
        }

        foreach (['beforeValidate', 'afterValidate', 'beforeCreate', 'afterCreate', 'beforeSave', 'afterSave', 'beforeFill', 'afterFill'] as $hook) {
            if (method_exists($page, $hook)) {
                return null;
            }
        }

        $form = $page->getSchema('form');
        $fields = $this->resources->fields($form);
        $components = $form->getComponents(withHidden: true);
        if ($components === [] || count($components) !== count($fields)) {
            return null;
        }

        foreach ($components as $component) {
            if (! in_array($component::class, [TextInput::class, Textarea::class, Toggle::class], true)
                || ($component instanceof TextInput && $component->isPassword())) {
                return null;
            }

            foreach (['beforeStateDehydrated', 'dehydrateStateUsing', 'mutateDehydratedStateUsing', 'saveRelationshipsUsing', 'loadStateFromRelationshipsUsing'] as $property) {
                if (! property_exists($component, $property) || (new ReflectionProperty($component, $property))->getValue($component) !== null) {
                    return null;
                }
            }

            foreach (['afterStateUpdated', 'afterStateUpdatedJs'] as $property) {
                if (! property_exists($component, $property) || (new ReflectionProperty($component, $property))->getValue($component) !== []) {
                    return null;
                }
            }
        }

        $model = $creating ? app($page::getResource()::getModel()) : $page->getRecord();
        $input = $form->getState(shouldCallHooksBefore: false);
        if (array_diff_key($patch, $input) || array_diff_key($input, $fields)) {
            return null;
        }

        foreach ($input as $key => $value) {
            $cast = $model->getCasts()[$key] ?? null;
            if (! $model->isFillable($key) || in_array($key, $model->getHidden(), true)
                || $model->hasSetMutator($key) || $model->hasAttributeSetMutator($key)
                || ($value !== null && (! is_scalar($value) || ! match ($cast) {
                    null, 'string' => is_string($value),
                    'bool', 'boolean' => is_bool($value),
                    default => false,
                }))
                || (array_key_exists($key, $patch) ? $patch[$key] !== $value
                    : (! $creating && $model->getAttribute($key) !== $value))) {
                return null;
            }
        }

        return $input;
    }

    public function save(CreateRecord|EditRecord $page, array $input): void
    {
        if ($page instanceof CreateRecord) {
            $page->create();
        } else {
            $page->save(shouldRedirect: false, shouldSendSavedNotification: false);
        }

        $record = $page->getRecord()?->fresh();
        abort_unless($record !== null, 409);
        foreach ($input as $key => $value) {
            abort_unless($record->getAttribute($key) === $value, 409);
        }
    }
}
