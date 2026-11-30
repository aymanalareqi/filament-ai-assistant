<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionProperty;

final class NativeNumericFieldSave implements ConfirmedSaveIntegration
{
    public function __construct(private ResourceRegistry $resources) {}

    public function preview(CreateRecord|EditRecord $page, array $patch): ?array
    {
        if (! $page instanceof EditRecord || count($patch) !== 1
            || (new ReflectionMethod($page, 'saveFormComponentOnly'))->getDeclaringClass()->getName() !== EditRecord::class) {
            return null;
        }

        $key = array_key_first($patch);
        $option = FilamentAiAssistantPlugin::current()?->nativeNumericFieldEdit($page::getResource(), $key);
        $field = $this->resources->fields($page->getSchema('form'))[$key] ?? null;
        $record = $page->getRecord();
        $value = $patch[$key];
        $cast = $record->getCasts()[$key] ?? '';
        if ($option === null || ! $field instanceof TextInput || $field::class !== TextInput::class || ! $field->isNumeric()
            || ! $record->isFillable($key) || in_array($key, $record->getHidden(), true)
            || $record->hasSetMutator($key) || $record->hasAttributeSetMutator($key)
            || ! is_string($value) || ! preg_match('/^decimal:([1-6])$/D', $cast, $scaleMatch)) {
            return null;
        }

        foreach (['beforeStateDehydrated', 'dehydrateStateUsing', 'mutateDehydratedStateUsing', 'saveRelationshipsUsing', 'loadStateFromRelationshipsUsing'] as $property) {
            if (! property_exists($field, $property) || (new ReflectionProperty($field, $property))->getValue($field) !== null) {
                return null;
            }
        }
        foreach (['afterStateUpdated', 'afterStateUpdatedJs'] as $property) {
            if (! property_exists($field, $property) || (new ReflectionProperty($field, $property))->getValue($field) !== []) {
                return null;
            }
        }

        $scale = (int) $scaleMatch[1];
        $digits = $option['integerDigits'];
        if (! preg_match('/^([0-9]{1,'.$digits.'})(?:\.([0-9]{1,'.$scale.'}))?$/D', $value, $parts)
            || ! ($option['eligible'])($record)) {
            return null;
        }

        $normalized = (ltrim($parts[1], '0') ?: '0').'.'.str_pad($parts[2] ?? '', $scale, '0');

        return $normalized === $record->getAttribute($key) ? null : [$key => $normalized];
    }

    /** @return array{title: string, changeLabel: string, fields: list<array{label: string, value: string}>} */
    public function review(EditRecord $page, string $key): array
    {
        $resource = $page::getResource();
        $option = FilamentAiAssistantPlugin::current()->nativeNumericFieldEdit($resource, $key);
        $available = $this->resources->writableFields($page->getSchema('form'));
        $fields = [];
        $record = $page->getRecord();
        $title = $this->text((string) $resource::getRecordTitle($record));

        foreach (array_unique($option['reviewFields']) as $path) {
            $field = $available[$path] ?? null;
            if ($field === null || $path === $key || in_array(Str::before($path, '.'), $record->getHidden(), true)
                || ($field instanceof TextInput && $field->isPassword())) {
                continue;
            }
            $value = $field->getState();
            if ($field instanceof Select && ! $field->isMultiple() && filled($value)) {
                $value = $field->getOptionLabel();
            }
            if ($field instanceof FileUpload || (! is_scalar($value) && $value !== null)) {
                continue;
            }
            if (is_string($value) && $title === $this->text($value)
                && Str::before($path, '.') === $resource::getRecordTitleAttribute()) {
                continue;
            }
            $fields[] = [
                'label' => $this->text((string) $field->getLabel()),
                'value' => is_bool($value) ? __('filament-ai-assistant::assistant.'.($value ? 'yes' : 'no'))
                    : ($value === null || $value === '' ? '—' : $this->text((string) $value)),
            ];
        }

        return ['title' => $title, 'changeLabel' => $this->text((string) $available[$key]->getLabel()), 'fields' => $fields];
    }

    public function save(CreateRecord|EditRecord $page, array $input): void
    {
        abort_unless($page instanceof EditRecord && $this->preview($page, $input) === $input, 409);
        $key = array_key_first($input);
        $record = $page->getRecord();
        $except = [$key, $record->getUpdatedAtColumn()];
        $before = Arr::except($record->getRawOriginal(), $except);
        $field = $this->resources->fields($page->getSchema('form'))[$key];
        $field->state($input[$key]);
        $page->saveFormComponentOnly($field);
        $saved = $record->fresh();
        abort_unless($saved !== null && $saved->getAttribute($key) === $input[$key]
            && Arr::except($saved->getRawOriginal(), $except) === $before, 409);
    }

    private function text(string $value): string
    {
        return Str::limit(trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 600);
    }
}
