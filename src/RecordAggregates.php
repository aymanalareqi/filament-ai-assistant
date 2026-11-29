<?php

namespace Alareqi\FilamentAiAssistant;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-import-type AggregateField from FilamentAiAssistantPlugin
 *
 * @phpstan-type Category array{label: string, options: array<array-key, string>, filter?: SelectFilter}
 * @phpstan-type Condition array{field: string, operator: string, value?: string}
 * @phpstan-type AggregateConstraints array{period?: string, from?: string, to?: string, filters?: list<array{field: string, values: list<string>}>, conditions?: list<Condition>, condition_match?: 'all'|'any'}
 * @phpstan-type AggregateInput AggregateConstraints&array{operation: string, field?: string, group_by?: string}
 */
final class RecordAggregates
{
    public const OPERATIONS = ['count', 'sum', 'avg', 'min', 'max'];

    public const PERIODS = ['today', 'yesterday', 'this_month', 'this_year'];

    private const COMPARISONS = ['eq' => '=', 'ne' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];

    private const TEXT_OPERATORS = ['contains', 'starts_with', 'ends_with'];

    private const NULL_OPERATORS = ['is_null', 'is_not_null'];

    public function __construct(private ResourceRegistry $resources, private NativeResourceActions $nativeActions) {}

    /** @return list<string> */
    public static function conditionOperators(): array
    {
        return [...array_keys(self::COMPARISONS), ...self::TEXT_OPERATORS, ...self::NULL_OPERATORS];
    }

    /** @return array<string, mixed> */
    public function describe(string $id): array
    {
        $resource = $this->resources->resource($id);
        $model = $resource::getEloquentQuery()->getModel();
        $table = $this->table($resource);
        $definition = $this->definition($resource, $table);

        return [
            'resource' => $resource::getPluralModelLabel(),
            'operations' => $definition['fields'] === [] ? ['count'] : self::OPERATIONS,
            'date_field' => $this->dateColumn($resource, $model) === null ? null : $model->getCreatedAtColumn(),
            'today' => now()->toDateString(),
            'timezone' => config('app.timezone'),
            'fields' => $definition['fields'] === [] ? (object) [] : array_map(fn (array $field): array => [
                'label' => value($field['label']),
                'unit' => $field['unit'] ?? null,
            ], $definition['fields']),
            'categories' => (object) array_map(fn (array $category): array => [
                'label' => $category['label'],
                'options' => (object) $category['options'],
            ], $definition['categories']),
            'condition_fields' => (object) $this->conditionFields($resource, $model, $table),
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
        $needsCategories = isset($args['group_by']) || ($args['filters'] ?? []) !== [];
        $table = $needsCategories || ($args['conditions'] ?? []) !== [] ? $this->table($resource) : null;
        $definition = $this->definition($resource, $needsCategories ? $table : null);
        $operation = $args['operation'];
        $fieldName = $args['field'] ?? null;
        $group = $args['group_by'] ?? null;
        $field = $fieldName === null ? null : ($definition['fields'][$fieldName] ?? null);

        if ($operation === 'count' ? $fieldName !== null : $field === null) {
            $this->invalid('field');
        }
        if ($group !== null && (! in_array($operation, ['count', 'sum', 'avg'], true) || ! isset($definition['categories'][$group]))) {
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
        $conditions = $this->applyConditions($query, $resource, $args, $table);
        $category = $group === null ? null : $definition['categories'][$group];
        $nativeFilter = $category['filter'] ?? null;
        $scale = $field['scale'] ?? 2;
        $result = $this->collectStatistics($query, $resource, $fieldName, $nativeFilter === null ? $group : null, $operation, $scale, $category['options'] ?? []);

        if ($category !== null) {
            $result['group_label'] = $category['label'];
            if ($nativeFilter !== null) {
                $result['groups'] = $this->nativeGroups($query, $resource, $nativeFilter, $category['options'], $fieldName, $operation, $scale);
            }
        }

        return [
            'resource' => $resource::getPluralModelLabel(),
            'operation' => $operation,
            'scope' => $selectedIds === null ? 'resource' : 'selection',
            ...$result,
            ...($field === null ? [] : ['field' => value($field['label']), 'unit' => $field['unit'] ?? null]),
            'filters' => $filters,
            'date_range' => $dates,
            ...$conditions,
        ];
    }

    /**
     * @param  class-string<resource>  $resource
     * @param  AggregateConstraints  $args
     * @return array<string, mixed>
     */
    public function applyCountConstraints(Builder $query, string $resource, array $args): array
    {
        $filters = $args['filters'] ?? [];
        $table = $filters !== [] || ($args['conditions'] ?? []) !== [] ? $this->table($resource) : null;
        $definition = $this->definition($resource, $filters === [] ? null : $table);

        return [
            'filters' => $this->applyCategories($query, $definition['categories'], $filters),
            'date_range' => $this->applyDates($query, $resource, $args),
            ...$this->applyConditions($query, $resource, $args, $table),
        ];
    }

    /** @param class-string<resource> $resource */
    private function table(string $resource): ?Table
    {
        $page = $this->nativeActions->page($resource, 'table', null);

        return $page instanceof ListRecords ? $page->getTable() : null;
    }

    /**
     * @param  class-string<resource>  $resource
     * @return array<string, array{label: string, type: string, operators: list<string>}>
     */
    private function conditionFields(string $resource, Model $model, ?Table $table): array
    {
        if ($table === null) {
            return [];
        }

        $plugin = FilamentAiAssistantPlugin::current();
        $visible = $table->getVisibleColumns();
        $casts = $model->getCasts();
        $visibleAttributes = $model->getVisible();
        $translated = method_exists($model, 'getTranslatableAttributes') ? $model->getTranslatableAttributes() : [];
        $excluded = [...$model->getHidden(), ...$translated];
        $fields = [];

        foreach ($model->getConnection()->getSchemaBuilder()->getColumns($model->getTable()) as $column) {
            $name = $column['name'];
            if (! isset($visible[$name]) || ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)
                || ! $plugin->allowsField($resource, $name) || in_array($name, $excluded, true)
                || ($visibleAttributes !== [] && ! in_array($name, $visibleAttributes, true))) {
                continue;
            }

            $cast = explode(':', $casts[$name] ?? '')[0];
            if (in_array($cast, ['encrypted', 'hashed', 'array', 'json', 'object', 'collection'], true)) {
                continue;
            }

            $type = $this->conditionType($column['type_name'], $cast);
            if ($type === null) {
                continue;
            }
            $operators = match ($type) {
                'number', 'date' => array_keys(self::COMPARISONS),
                'boolean' => ['eq', 'ne'],
                'text' => ['eq', 'ne', ...self::TEXT_OPERATORS],
            };

            $fields[$name] = [
                'label' => strip_tags((string) $visible[$name]->getLabel()),
                'type' => $type,
                'operators' => [...$operators, ...self::NULL_OPERATORS],
            ];
        }

        return $fields;
    }

    private function conditionType(string $columnType, string $cast): ?string
    {
        $columnType = strtolower($columnType);

        return match (true) {
            in_array($cast, ['bool', 'boolean'], true), in_array($columnType, ['bool', 'boolean', 'bit'], true) => 'boolean',
            in_array($columnType, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'int2', 'int4', 'int8', 'decimal', 'numeric', 'real', 'float', 'float4', 'float8', 'double', 'double precision', 'money', 'smallmoney'], true) => 'number',
            in_array($columnType, ['date', 'datetime', 'datetime2', 'smalldatetime', 'datetimeoffset', 'timestamp', 'timestamptz'], true) => 'date',
            in_array($columnType, ['char', 'nchar', 'bpchar', 'varchar', 'nvarchar', 'character varying', 'text', 'tinytext', 'mediumtext', 'longtext', 'ntext', 'citext', 'enum'], true) => 'text',
            default => null,
        };
    }

    /**
     * @param  class-string<resource>  $resource
     * @param  AggregateConstraints  $args
     * @return array{conditions?: list<Condition>, condition_match?: 'all'|'any'}
     */
    private function applyConditions(Builder $query, string $resource, array $args, ?Table $table): array
    {
        $conditions = $args['conditions'] ?? [];
        if ($conditions === []) {
            return [];
        }

        $fields = $this->conditionFields($resource, $query->getModel(), $table);
        $match = $args['condition_match'] ?? 'all';
        $applied = [];

        foreach ($conditions as $condition) {
            ['field' => $field, 'operator' => $operator] = $condition;
            $definition = $fields[$field] ?? null;
            if ($definition === null || ! in_array($operator, $definition['operators'], true)) {
                $this->invalid('condition');
            }

            $value = $condition['value'] ?? null;
            $isNullCheck = in_array($operator, self::NULL_OPERATORS, true);
            if ($isNullCheck ? $value !== null : ! $this->validConditionValue($definition['type'], $value)) {
                $this->invalid('condition');
            }

            $applied[] = [...$condition, 'field' => $definition['label']];
        }

        $query->where(function (Builder $group) use ($conditions, $fields, $match): void {
            foreach ($conditions as $condition) {
                ['field' => $field, 'operator' => $operator] = $condition;
                $this->applyCondition($group, $group->qualifyColumn($field), $fields[$field]['type'], $operator, $condition['value'] ?? null, $match === 'any' ? 'or' : 'and');
            }
        });

        return ['conditions' => $applied, 'condition_match' => $match];
    }

    private function validConditionValue(string $type, ?string $value): bool
    {
        if ($value === null) {
            return false;
        }

        return match ($type) {
            'number' => preg_match('/^-?[0-9]{1,38}(?:\.[0-9]{1,30})?$/D', $value) === 1,
            'boolean' => in_array($value, ['true', 'false', '1', '0'], true),
            'date' => validator(['value' => $value], ['value' => 'date_format:Y-m-d'])->passes(),
            'text' => $value !== '' && ! str_contains($value, "\0"),
        };
    }

    private function applyCondition(Builder $query, string $column, string $type, string $operator, ?string $value, string $match): void
    {
        if (in_array($operator, self::NULL_OPERATORS, true)) {
            $query->whereNull($column, $match, $operator === 'is_not_null');
        } elseif ($type === 'date') {
            $query->whereDate($column, self::COMPARISONS[$operator], $value, $match);
        } elseif (in_array($operator, self::TEXT_OPERATORS, true)) {
            $literal = strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_', ...($query->getConnection()->getDriverName() === 'sqlsrv' ? ['[' => '!['] : [])]);
            $pattern = ($operator === 'starts_with' ? '' : '%').$literal.($operator === 'ends_with' ? '' : '%');
            $wrapped = $query->getQuery()->getGrammar()->wrap($column);
            $query->whereRaw($wrapped." like ? escape '!'", [$pattern], $match);
        } else {
            $binding = $type === 'boolean' ? in_array($value, ['true', '1'], true) : $value;
            $query->where($column, self::COMPARISONS[$operator], $binding, $match);
        }
    }

    /**
     * @param  class-string<resource>  $resource
     * @return array{fields: array<string, AggregateField>, categories: array<string, Category>}
     */
    private function definition(string $resource, ?Table $table): array
    {
        $plugin = FilamentAiAssistantPlugin::current();
        $definition = $plugin->getResourceAggregates($resource);
        $allowed = fn (string $name): bool => $plugin->allowsField($resource, $name);

        $categories = $table === null ? [] : $this->discoverCategories($resource, $table);

        return [
            'fields' => array_filter($definition['fields'], $allowed, ARRAY_FILTER_USE_KEY),
            'categories' => array_replace($categories, array_map(fn (array $category): array => [
                'label' => value($category['label']),
                'options' => value($category['options']),
            ], array_filter($definition['categories'], $allowed, ARRAY_FILTER_USE_KEY))),
        ];
    }

    /**
     * @param  class-string<resource>  $resource
     * @return array<string, Category>
     */
    private function discoverCategories(string $resource, Table $table): array
    {
        $plugin = FilamentAiAssistantPlugin::current();
        $categories = [];
        foreach ($table->getFilters() as $name => $filter) {
            if (! in_array($filter::class, [SelectFilter::class, TernaryFilter::class], true)
                || $filter->hasRelationship()
                || ! $plugin->allowsField($resource, $name)
                || ! $plugin->allowsField($resource, $filter->getAttribute())) {
                continue;
            }

            $options = $filter instanceof TernaryFilter
                ? [1 => $filter->getTrueLabel(), 0 => $filter->getFalseLabel()]
                : $filter->getOptions();
            $options = collect($options)->mapWithKeys(fn (mixed $label, int|string $key): array => match (true) {
                is_array($label) => $label,
                is_string($label) => [$key => $label],
                default => [],
            })->filter(fn (mixed $label): bool => is_string($label) && filled($label))->all();

            if ($options !== [] && ! array_key_exists('', $options)) {
                $categories[$name] = ['label' => (string) $filter->getLabel(), 'options' => $options, 'filter' => $filter];
            }
        }

        return $categories;
    }

    /**
     * @param  array<string, Category>  $categories
     * @param  list<array{field: string, values: list<string>}>  $filters
     * @return list<array{field: string, values: list<string>}>
     */
    private function applyCategories(Builder $query, array $categories, array $filters): array
    {
        $applied = [];
        $base = clone $query;
        foreach ($filters as $filter) {
            $column = $filter['field'];
            $category = $categories[$column] ?? null;
            $values = $filter['values'];
            if ($category === null || array_diff($values, array_keys($category['options'])) !== []) {
                $this->invalid('filter');
            }

            if (isset($category['filter'])) {
                $this->applyNativeFilter($query, $base, $category['filter'], $values);
            } else {
                $query->whereIn($query->qualifyColumn($column), $values);
            }
            $applied[] = [
                'field' => $category['label'],
                'values' => array_map(fn (string $value): string => $category['options'][$value], $values),
            ];
        }

        return $applied;
    }

    /** @param list<string> $values */
    private function applyNativeFilter(Builder $query, Builder $base, SelectFilter $filter, array $values): void
    {
        $key = $query->getModel()->getQualifiedKeyName();
        $base = (clone $base)->reorder()->select($key);
        $states = $filter->isMultiple()
            ? [['values' => $values]]
            : array_map(fn (string $value): array => ['value' => $value], $values);

        // Intersect with the authorized resource query even if a native filter changes its base query.
        $query->where(function (Builder $group) use ($key, $base, $filter, $states): void {
            foreach ($states as $state) {
                $filtered = $filter->applyToBaseQuery(clone $base, $state);
                $filtered->where(fn (Builder $scope): Builder => $filter->apply($scope, $state));
                $filtered = $filtered->reorder()->select($key)->toBase();

                if ($filtered->toSql() === $base->toSql() && $filtered->getBindings() === $base->getBindings()) {
                    $this->invalid('filter');
                }

                $group->orWhereIn($key, $filtered);
            }
        });
    }

    /**
     * @param  class-string<resource>  $resource
     * @param  array<array-key, string>  $options
     * @return list<array{label: string, count: int, samples?: int, value?: string|null}>
     */
    private function nativeGroups(Builder $query, string $resource, SelectFilter $filter, array $options, ?string $field, string $operation, int $scale): array
    {
        $groups = [];
        foreach ($options as $value => $label) {
            $groupQuery = clone $query;
            $this->applyNativeFilter($groupQuery, $query, $filter, [(string) $value]);
            $stats = $this->collectStatistics($groupQuery, $resource, $field, null, $operation, $scale);
            $groups[] = $this->groupResult($label, $stats);
        }

        return $groups;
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
     * @param  array{period?: string, from?: string, to?: string}  $args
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
     * @return array{value: int|string|null, records: int, samples?: int, groups?: list<array{label: string, count: int, samples?: int, value?: string|null}>}
     */
    private function collectStatistics(Builder $query, string $resource, ?string $field, ?string $group, string $operation, int $scale, array $options = []): array
    {
        $count = 0;
        $samples = 0;
        $empty = ['records' => 0, 'samples' => 0, 'sum' => BigDecimal::zero()];
        $indexes = array_flip(array_keys($options));
        $otherIndex = count($indexes);
        $buckets = array_fill(0, $otherIndex + 1, $empty);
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
                $index = $indexes[$key] ?? $otherIndex;
                $buckets[$index]['records']++;
            }

            if ($field === null || ! is_numeric($raw = $record->getRawOriginal($field))) {
                continue;
            }

            $samples++;
            $number = BigDecimal::of((string) $raw);
            if ($operation === 'sum' || $operation === 'avg') {
                $sum = $sum->plus($number);
                if ($group !== null) {
                    $buckets[$index]['sum'] = $buckets[$index]['sum']->plus($number);
                    $buckets[$index]['samples']++;
                }
            } elseif ($extreme === null || ($operation === 'min' ? $number->isLessThan($extreme) : $number->isGreaterThan($extreme))) {
                $extreme = $number;
            }
        }

        $value = match ($operation) {
            'count' => $count,
            'sum', 'avg' => $this->numericValue($operation, $sum, $samples, $scale),
            default => $extreme === null ? null : (string) $extreme->toScale($scale, RoundingMode::HalfUp),
        };

        $result = ['value' => $value, 'records' => $count, ...($field === null ? [] : ['samples' => $samples])];
        if ($group !== null) {
            $groups = [];
            foreach (array_values($options) as $index => $label) {
                $groups[] = $this->bucketResult($label, $buckets[$index], $operation, $scale);
            }
            if ($buckets[$otherIndex]['records'] > 0) {
                $groups[] = $this->bucketResult(__('filament-ai-assistant::assistant.aggregates.other'), $buckets[$otherIndex], $operation, $scale);
            }
            $result['groups'] = $groups;
        }

        return $result;
    }

    private function numericValue(string $operation, BigDecimal $sum, int $samples, int $scale): ?string
    {
        if ($operation === 'sum') {
            return (string) $sum->toScale($scale, RoundingMode::HalfUp);
        }

        return $samples === 0 ? null : (string) $sum->dividedBy($samples, $scale, RoundingMode::HalfUp);
    }

    private function bucketResult(string $label, array $bucket, string $operation, int $scale): array
    {
        if ($operation !== 'count') {
            $bucket['value'] = $this->numericValue($operation, $bucket['sum'], $bucket['samples'], $scale);
        }

        return $this->groupResult($label, $bucket);
    }

    private function groupResult(string $label, array $stats): array
    {
        $group = ['label' => $label, 'count' => $stats['records']];
        if (array_key_exists('value', $stats) && isset($stats['samples'])) {
            $group['samples'] = $stats['samples'];
            $group['value'] = $stats['samples'] === 0 ? null : $stats['value'];
        }

        return $group;
    }

    private function invalid(string $key): never
    {
        throw ValidationException::withMessages(['aggregate' => __('filament-ai-assistant::assistant.aggregates.'.$key)]);
    }
}
