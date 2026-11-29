<?php

namespace Alareqi\FilamentAiAssistant;

use Closure;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-import-type AggregateConstraints from RecordAggregates
 *
 * @phpstan-type RelatedCount array{id: string, label: string, related_resource: string, relation: string, constraint: ?Closure}
 */
final class RelatedRecordCounts
{
    public function __construct(
        private ResourceRegistry $resources,
        private NativeResourceActions $nativeActions,
        private RecordAggregates $aggregates,
    ) {}

    /** @return list<array{id: string, label: string, related_resource: string}> */
    public function describe(string $id): array
    {
        return array_values(array_map(
            fn (array $count): array => Arr::only($count, ['id', 'label', 'related_resource']),
            $this->definitions($this->resources->resource($id)),
        ));
    }

    /**
     * @param  AggregateConstraints&array{record_id?: string}  $args
     * @return array<string, mixed>
     */
    public function count(string $id, string $column, int $page, int $limit, array $args = []): array
    {
        $resource = $this->resources->resource($id);
        $definition = $this->definitions($resource)[$column] ?? null;
        if ($definition === null) {
            throw ValidationException::withMessages(['relationship' => __('filament-ai-assistant::assistant.aggregates.related_unavailable')]);
        }

        $recordId = $args['record_id'] ?? null;
        $groups = $recordId === null
            ? $this->resources->listRecords($id, $page, $limit)
            : $this->resources->listRecords($id, 1, 1, $recordId);
        $rows = $groups['records'];
        if ($recordId !== null && $rows === []) {
            throw ValidationException::withMessages(['record_id' => __('filament-ai-assistant::assistant.errors.record_missing')]);
        }
        $parents = $resource::getEloquentQuery()->whereKey(array_column($rows, 'id'))->get()->keyBy(
            fn (Model $record): string => (string) $record->getKey(),
        );
        $relatedResource = $this->resources->resource($definition['related_resource']);
        $visibleQuery = $relatedResource::getEloquentQuery();
        $applied = $this->aggregates->applyCountConstraints($visibleQuery, $relatedResource, $args);
        $related = $visibleQuery->getModel();
        $key = $related->getQualifiedKeyName();
        $visibleKeys = (clone $visibleQuery)->reorder()->select($key)->toBase();
        $counts = [];

        foreach ($rows as $row) {
            $parent = $parents->get($row['id']);
            if ($parent === null || ! $resource::canView($parent)) {
                continue;
            }

            $query = $parent->{$definition['relation']}()->getQuery()
                ->select($related->getTable().'.*')->whereIn($key, $visibleKeys)->with($visibleQuery->getEagerLoads());
            if ($definition['constraint'] !== null) {
                $query->where($definition['constraint']);
            }

            $count = 0;
            $lastKey = null;
            foreach ($query->reorder()->lazyById(100, $key, $related->getKeyName()) as $record) {
                if ($record->getKey() !== $lastKey && $relatedResource::canView($record)) {
                    $count++;
                }
                $lastKey = $record->getKey();
            }
            $counts[] = [...$row, 'count' => $count];
        }

        return [
            ...$groups,
            'records' => $counts,
            'count_label' => $definition['label'],
            ...$applied,
        ];
    }

    /**
     * @param  class-string<resource>  $resource
     * @return array<string, RelatedCount>
     */
    private function definitions(string $resource): array
    {
        $page = $this->nativeActions->page($resource, 'table', null);
        if (! $page instanceof ListRecords) {
            return [];
        }

        $plugin = FilamentAiAssistantPlugin::current();
        $model = $resource::getEloquentQuery()->getModel();
        $counts = [];
        foreach ($page->getTable()->getVisibleColumns() as $column) {
            $id = $column->getName();
            if (! $plugin->allowsField($resource, $id)) {
                continue;
            }

            foreach (Arr::wrap($column->getRelationshipsToCount()) as $key => $value) {
                $path = is_int($key) ? $value : $key;
                if (! is_string($path) || preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)(?: as ([a-zA-Z_][a-zA-Z0-9_]*))?$/iD', $path, $match) !== 1) {
                    continue;
                }

                $name = $match[1];
                if ($id !== ($match[2] ?? Str::snake($name).'_count') || ! $plugin->allowsField($resource, $name) || ! $model->isRelation($name)) {
                    continue;
                }

                $relation = $model->{$name}();
                if (! ($relation instanceof HasMany || $relation instanceof BelongsToMany || $relation instanceof HasManyThrough || $relation instanceof MorphMany)
                    || $relation->getRelated()->getConnection() !== $model->getConnection()) {
                    continue;
                }

                $relatedId = $this->resources->idForModel($relation->getRelated()::class);
                if ($relatedId !== null) {
                    $counts[$id] = [
                        'id' => $id,
                        'label' => strip_tags((string) $column->getLabel()),
                        'related_resource' => $relatedId,
                        'relation' => $name,
                        'constraint' => $value instanceof Closure ? $value : null,
                    ];
                }
            }
        }

        return $counts;
    }
}
