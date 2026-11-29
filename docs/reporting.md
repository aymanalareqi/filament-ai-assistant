# Reporting and aggregates

[Documentation home](../README.md) · [Tool reference](tool-reference.md)

Use chat to ask for fresh counts, totals, averages, extremes, or category breakdowns. Reports use the Filament resource's query, including its scopes, and exclude records the admin cannot view. A count covers the full matching resource by default, not the current table page, search results, checked rows, or live table filter state. Ask explicitly about checked rows to restrict a report to the selection.

## What you can ask

| Request | Requirements |
| --- | --- |
| “How many orders are there?” | An accessible resource |
| “How many products have a price above zero?” | `price` exposed as a condition field |
| “How many orders were created last month?” | An allowed creation date column. An explicit date range represents last month. |
| “What were the total and average order amounts by service this month?” | A configured `amount` metric, an available `service` category, and a creation date column |
| “What is the highest amount for these checked orders?” | A configured metric and explicitly selected rows |
| “How many products with a price above zero belong to each brand?” | A supported product count on the brands table and a condition field on the products resource |

Available operations are `count`, `sum`, `avg`, `min`, and `max`. Grouping supports `count`, `sum`, and `avg`. Conditions, category filters, and date ranges can be combined. Unsupported criteria are rejected by the reporting tools instead of being silently dropped.

## Configure numeric metrics and categories

Counts do not require registration. To expose numeric metrics or categories explicitly, configure `aggregatesFor()` on your panel's plugin instance:

```php
use Alareqi\FilamentAiAssistant\FilamentAiAssistantPlugin;
use App\Filament\Resources\OrderResource;
use Illuminate\Database\Eloquent\Builder;

$assistant = FilamentAiAssistantPlugin::make()->aggregatesFor(
    OrderResource::class,
    fields: [
        'amount' => [
            'label' => fn (): string => __('Order amount'),
            'unit' => 'USD',
            'scale' => 2,
            'scope' => function (Builder $query): void {
                $query->where('currency', 'USD');
            },
        ],
    ],
    categories: [
        'service' => [
            'label' => fn (): string => __('Service'),
            'options' => fn (): array => [
                'delivery' => __('Delivery'),
                'pickup' => __('Pickup'),
            ],
        ],
    ],
);
```

Metric keys and explicit category keys must match real columns on the resource model. Metrics read raw stored values, so an accessor that converts cents to dollars is not applied. Set `unit` to match the stored values and use `scope` to restrict a metric to comparable records when necessary. The default `scale` is 2, with half-up rounding. Explicit categories match stored option keys. Values outside the configured options appear in **Other** when present.

Eligible visible, non-relationship `SelectFilter` and `TernaryFilter` definitions on a standard resource list can also provide categories and reuse their native query rules. An explicit category overrides discovery for the same ID. If native filter options overlap, a record can appear in multiple groups. Use the top-level result for the overall statistic.

## Apply dates, filters, and conditions

- Date shortcuts are `today`, `yesterday`, `this_month`, and `this_year`. The current month and year run through today. Explicit date boundaries use `YYYY-MM-DD` and are inclusive. Date ranges apply to the model's configured creation column in the application timezone, if that column exists and is allowed.
- Category filters use exposed option keys. Multiple values within a filter are combined with OR, while different filters are combined with AND. The criteria specified in chat are applied independently of whatever filter state is visible on the web page.
- Conditions come from allowed, visible table columns backed by supported scalar database columns. Computed, related, translated, hidden, and unsupported cast attributes are not automatically exposed. Numbers and dates support equality and ordering comparisons. Booleans support equality and inequality. Text also supports contains, starts with, and ends with. All exposed types support null checks.
- Conditions are combined with AND by default, or OR when requested as an `any` condition group. Either group must also match the date and category criteria.

## Interpret a numeric breakdown

Each numeric result tracks the number of records matched and the number with a numeric value (`samples`). A group with three orders, two numeric amounts, and a sum of `15.16` returns `count: 3`, `samples: 2`, and `value: "15.16"`. Zero is a valid sample. Missing or non-numeric values do not contribute.

Empty numeric groups return `null`. The overall sum of no numeric samples is zero at the configured scale. The overall average, minimum, and maximum return `null` when there are no samples. For a grouped count, each group contains just its label and count. Totals and averages require separate calculations with the same criteria.

## Expose a related count

Add a visible count column to the parent resource's Filament table:

```php
use Filament\Tables\Columns\TextColumn;

// In the BrandResource table columns:
TextColumn::make('products_count')
    ->label(__('Products'))
    ->counts('products');
```

For this example, the brand model must have a `products()` relationship, and exactly one accessible, non-nested resource in the panel must map to the related product model. The plugin recognizes direct `HasMany`, `BelongsToMany`, `HasManyThrough`, and `MorphMany` relationships on the same database connection. It also recognizes a count column alias that matches the definition and applies any constraint closure from the column. The field allowlist must permit both the count column and relationship name on the parent.

Counts are paged by parent, include visible parents with zero matching records, and respect both resource queries and both record policies. Specify a parent by name if you only want its count. Dates, filters, and conditions constrain the **related** records being counted, so configure those on the related resource, not the parent.

## Consider performance on large datasets

Reporting checks view permission for each record. The calculations read matching records in chunks, and native categories can run a separate scan per option. Related counts also query the related records for each returned parent. Try representative filters, date ranges, queries, and policies in your host before exposing broad reports over large datasets.
