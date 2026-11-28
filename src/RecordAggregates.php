<?php

namespace Alareqi\FilamentAiAssistant;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-import-type AggregateField from FilamentAiAssistantPlugin
 *
 * @phpstan-type Category array{label: string, options: array<string, string>}
 * @phpstan-type AggregateInput array{operation: string, field?: string, group_by?: string, period?: string, from?: string, to?: string, filters?: list<array{field: string, values: list<string>}>}
 */
final class RecordAggregates
{
    public const OPERATIONS = ['count', 'sum', 'avg', 'min', 'max'];

    public const PERIODS = ['today', 'yesterday', 'this_month', 'this_year'];

    public function __construct(private ResourceRegistry $resources) {}

    /** @return array<string, mixed> */
    public function describe(string $id): array
    {
        $resource = $this->resources->resource($id);
        $model = $resource::getEloquentQuery()->getModel();
        $definition = $this->definition($resource);

        return [
            'resource' => $resource::getPluralModelLabel(),
            'operations' => $definition['fields'] === [] ? ['count'] : self::OPERATIONS,
            'date_field' => $this->dateColumn($resource, $model) === null ? null : 'created_at',
            'today' => now()->toDateString(),
            'timezone' => config('app.timezone'),
            'fields' => $definition['fields'] === [] ? (object) [] : array_map(fn (array $field): array => [
                'label' => value($field['label']),
                'unit' => $field['unit'] ?? null,
            ], $definition['fields']),
            'categories' => (object) $definition['categories'],
        ];
    }

    /**
     * @param  AggregateInput  $args
     * @param  list<string>|null  $selectedIds
     * @return array<string, mixed>
     */
    public function summarize(string $id, array $args, ?array $selectedIds = null): array
    {
        $resource = $this->resources->resource($id);
        $query = $resource::getEloquentQuery();
        $model = $query->getModel();
        $definition = $this->definition($resource);
        $operation = $args['operation'];
        $fieldName = $args['field'] ?? null;
        $group = $args['group_by'] ?? null;
        $field = $fieldName === null ? null : ($definition['fields'][$fieldName] ?? null);

        if ($operation === 'count' ? $fieldName !== null : $field === null) {
            $this->invalid('field');
        }
        if ($group !== null && ($operation !== 'count' || ! isset($definition['categories'][$group]))) {
            $this->invalid('group');
        }

        if ($selectedIds !== null) {
            $query->whereKey($selectedIds);
        }
        if (isset($field['scope'])) {
            $field['scope']($query);
        }

        $filters = $this->applyCategories($query, $definition['categories'], $args['filters'] ?? []);
        $dates = $this->applyDates($query, $resource, $args);
        $result = $this->collectStatistics($query, $resource, $fieldName, $group, $operation, $field['scale'] ?? 2);

        return [
            'resource' => $resource::getPluralModelLabel(),
            'operation' => $operation,
            'scope' => $selectedIds === null ? 'resource' : 'selection',
            ...$result,
            ...($field === null ? [] : ['field' => value($field['label']), 'unit' => $field['unit'] ?? null]),
            ...($group === null ? [] : ['groups' => $this->labelGroups($result['groups'], $definition['categories'][$group]['options'])]),
            'filters' => $filters,
            'date_range' => $dates,
        ];
    }

    /**
     * @param  class-string<resource>  $resource
     * @return array{fields: array<string, AggregateField>, categories: array<string, Category>}
     */
    private function definition(string $resource): array
    {
        $plugin = FilamentAiAssistantPlugin::current();
        $definition = $plugin->getResourceAggregates($resource);
        $allowed = fn (string $name): bool => $plugin->allowsField($resource, $name);

        return [
            'fields' => array_filter($definition['fields'], $allowed, ARRAY_FILTER_USE_KEY),
            'categories' => array_map(fn (array $category): array => [
                'label' => value($category['label']),
                'options' => value($category['options']),
            ], array_filter($definition['categories'], $allowed, ARRAY_FILTER_USE_KEY)),
        ];
    }

    /**
     * @param  array<string, Category>  $categories
     * @param  list<array{field: string, values: list<string>}>  $filters
     * @return list<array{field: string, values: list<string>}>
     */
    private function applyCategories(Builder $query, array $categories, array $filters): array
    {
        $applied = [];
        foreach ($filters as $filter) {
            $column = $filter['field'];
            $category = $categories[$column] ?? null;
            $values = $filter['values'];
            if ($category === null || array_diff($values, array_keys($category['options'])) !== []) {
                $this->invalid('filter');
            }

            $query->whereIn($query->qualifyColumn($column), $values);
            $applied[] = [
                'field' => $category['label'],
                'values' => array_map(fn (string $value): string => $category['options'][$value], $values),
            ];
        }

        return $applied;
    }

    /** @param class-string<resource> $resource */
    private function dateColumn(string $resource, Model $model): ?string
    {
        $column = $model->getCreatedAtColumn();
        if ($column === null || ! FilamentAiAssistantPlugin::current()->allowsField($resource, $column)
            || ! $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), $column)) {
            return null;
        }

        return $model->qualifyColumn($column);
    }

    /**
     * @param  class-string<resource>  $resource
     * @param  AggregateInput  $args
     * @return array{from: ?string, to: ?string, timezone: string}|null
     */
    private function applyDates(Builder $query, string $resource, array $args): ?array
    {
        if (! isset($args['period']) && ! isset($args['from']) && ! isset($args['to'])) {
            return null;
        }

        $column = $this->dateColumn($resource, $query->getModel());
        if ($column === null) {
            $this->invalid('dates');
        }

        $today = CarbonImmutable::today();
        [$from, $to] = match ($args['period'] ?? null) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            'this_month' => [$today->startOfMonth(), $today],
            'this_year' => [$today->startOfYear(), $today],
            default => [
                isset($args['from']) ? CarbonImmutable::parse($args['from'])->startOfDay() : null,
                isset($args['to']) ? CarbonImmutable::parse($args['to'])->startOfDay() : null,
            ],
        };
        if ($from !== null && $to !== null && $from->gt($to)) {
            $this->invalid('dates');
        }
        if ($from !== null) {
            $query->where($column, '>=', $from);
        }
        if ($to !== null) {
            $query->where($column, '<', $to->addDay());
        }

        return ['from' => $from?->toDateString(), 'to' => $to?->toDateString(), 'timezone' => $today->timezoneName];
    }

    /**
     * @param  class-string<resource>  $resource
     * @return array{value: int|string|null, records: int, samples?: int, groups?: array<array-key, int>}
     */
    private function collectStatistics(Builder $query, string $resource, ?string $field, ?string $group, string $operation, int $scale): array
    {
        $count = 0;
        $samples = 0;
        $groups = [];
        $sum = BigDecimal::zero();
        $extreme = null;
        $lastKey = null;
        $model = $query->getModel();

        foreach ($query->reorder()->lazyById(250, $model->getQualifiedKeyName(), $model->getKeyName()) as $record) {
            if ($record->getKey() === $lastKey || ! $resource::canView($record)) {
                continue;
            }
            $lastKey = $record->getKey();
            $count++;

            if ($group !== null) {
                $key = (string) $record->getRawOriginal($group);
                $groups[$key] = ($groups[$key] ?? 0) + 1;
            }

            if ($field === null || ! is_numeric($raw = $record->getRawOriginal($field))) {
                continue;
            }

            $samples++;
            $number = BigDecimal::of((string) $raw);
            if ($operation === 'sum' || $operation === 'avg') {
                $sum = $sum->plus($number);
            } elseif ($extreme === null || ($operation === 'min' ? $number->isLessThan($extreme) : $number->isGreaterThan($extreme))) {
                $extreme = $number;
            }
        }

        $value = match ($operation) {
            'count' => $count,
            'sum' => (string) $sum->toScale($scale, RoundingMode::HalfUp),
            'avg' => $samples === 0 ? null : (string) $sum->dividedBy($samples, $scale, RoundingMode::HalfUp),
            default => $extreme === null ? null : (string) $extreme->toScale($scale, RoundingMode::HalfUp),
        };

        return ['value' => $value, 'records' => $count, ...($field === null ? [] : ['samples' => $samples]), ...($group === null ? [] : ['groups' => $groups])];
    }

    /**
     * @param  array<array-key, int>  $counts
     * @param  array<string, string>  $options
     * @return list<array{label: string, count: int}>
     */
    private function labelGroups(array $counts, array $options): array
    {
        $groups = [];
        foreach ($options as $key => $label) {
            $groups[] = ['label' => $label, 'count' => $counts[$key] ?? 0];
        }
        $other = array_sum(array_diff_key($counts, $options));
        if ($other > 0) {
            $groups[] = ['label' => __('filament-ai-assistant::assistant.aggregates.other'), 'count' => $other];
        }

        return $groups;
    }

    private function invalid(string $key): never
    {
        throw ValidationException::withMessages(['aggregate' => __('filament-ai-assistant::assistant.aggregates.'.$key)]);
    }
}
