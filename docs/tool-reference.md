# Tool reference

[Documentation home](../README.md) · [Reporting](reporting.md)

These are internal tools registered on the package's Laravel AI SDK agent, not public HTTP endpoints. They operate in the authenticated Filament request. Resource IDs are panel resource slugs from `list_resources`; record IDs are strings from the relevant tool result. Responses are JSON. Tool validation errors return an `error` message.

## Discovery and context

| Tool | Inputs | Result or behavior |
| --- | --- | --- |
| `list_resources` | None | Accessible resource IDs and labels with supported capabilities. Edit permission is checked per record. |
| `current_record` | None | The authorized, attached or explicitly selected record. This tool is present only when the turn has current-record context. |
| `table_selection` | None | The IDs and labels of rows checked when the message was sent, or no selection. |
| `list_records` | `resource`, optional `page`, `limit` | Paged IDs and labels for viewable records. Omit `resource` to use the current list, then the current record's resource. |
| `search_records` | `resource`, `query`, `purpose` | Bounded name, title, code, or numeric-ID search. Returns IDs, labels, and edit capability. Omit `resource` only on a current list. Use `single_record` for one exact target or `browse` for a list of matches. |
| `ask_record_choice` | `resource` | Shows buttons for an ambiguous single-record target. If search returns `next_tool`, use it and wait for the user. |

Search examines the model's existing `name`, `title`, `code`, `slug`, `sku`, and `order_number` columns, rather than the table's arbitrary search definitions. Numeric input can match a primary key or exact numeric label. A record can appear in search if it is viewable or editable. `list_records` and reports require view access.

## Form and action review

| Tool | Inputs | Result or behavior |
| --- | --- | --- |
| `describe_form` | `resource`, `operation`, `record_id` for edit | Eligible fields, current values, and supported options for the standard native form. `operation` is `create` or `edit`. |
| `prepare_change` | Same target as `describe_form` plus `changes` | Prepares a form review from `{ "field": "…", "value": "…" }` entries. `value` is a string or `null`. Use `"true"` or `"false"` for toggles. Does not save. |
| `list_actions` | `resource`, optional `record_id` | Authorized native actions that can open a review modal. Record actions need the record ID and bulk actions need a matching selection. |
| `ask_action_choice` | `resource`, optional `record_id`, `operations` | Offers plausible action IDs for the same target and waits. The selection clarifies intent. |
| `prepare_action` | `resource`, `operation`, `record_id` for `row`, `view`, or `edit` actions | Prepares a link to the native dialog. Use the exact action ID from `list_actions` as `operation`. The user supplies inputs and confirms in Filament. |

The agent can prepare a review but cannot submit it. For configuration and supported action surfaces, see [Native action discovery](configuration.md#native-action-discovery).

## Reporting tools

| Tool | Inputs | Result or behavior |
| --- | --- | --- |
| `describe_aggregates` | `resource` | Available operations, metrics, categories, conditions, date field, and related count IDs. |
| `aggregate_records` | `resource`, `operation`, optional `field`, `group_by`, `scope`, constraints | Whole-resource results by default. Use the same resource and `scope: "selection"` to calculate over checked rows. Omit `field` for counts. Use a discovered metric for other operations. |
| `count_related_records` | Parent `resource`, `relationship`, optional parent `record_id`, `page`, `limit`, constraints | Per-parent counts with zero counts included. Use the discovered related count ID for `relationship`, and discover any constraints on the related resource. |

The reporting tools can omit `resource` when a current list is available. `aggregate_records` and `count_related_records` accept `period` or `from` and/or `to`, `filters` with `field` and `values`, and `conditions` with `field`, `operator`, and string `value`. Omit `value` for `is_null` and `is_not_null`. Set `condition_match` to `any` for OR conditions. The default is `all`.

After discovery, an example filtered count request to `aggregate_records` is:

```json
{
  "resource": "products",
  "operation": "count",
  "filters": [{ "field": "status", "values": ["active"] }],
  "conditions": [{ "field": "price", "operator": "gt", "value": "0" }]
}
```

To calculate each service's total for orders created this month, use an available metric and category:

```json
{
  "resource": "orders",
  "operation": "sum",
  "field": "amount",
  "group_by": "service",
  "period": "this_month"
}
```

Repeat with `"operation": "avg"` and identical constraints for averages. See [numeric breakdowns](reporting.md#interpret-a-numeric-breakdown) for empty groups and sample counts.

## Runtime limits

| Limit | Behavior |
| --- | --- |
| Chat turn | Up to 2,000 characters of user input. The last 10 chat messages are included at most. Plain model replies are shortened at about 4,000 characters. |
| Provider request | The agent requests a 20-second timeout, up to six steps, and a max-token setting of 1,600. The separate Laravel throttle allows eight provider attempts per panel ID and user ID in its 60-second window. |
| Search | Query up to 100 characters. At most 12 candidates are fetched before policy filtering and at most eight matches are returned. |
| Browse and related count pages | 10 results by default, up to 15 per page and a maximum page number of 100. Follow `next_page` when present. |
| Draft tool | Up to 20 changed fields per proposal and up to 6,000 characters per proposed value. Select descriptions return at most 80 enabled options. |
| Review state | Drafts and action proposals expire after 30 minutes, with up to eight of each kept per session. Bulk and selection workflows support up to 100 explicitly selected IDs, subject to table restrictions. |
| Aggregate constraints | Up to eight distinct category filters and 16 values per filter. Up to 12 conditions. |

For configuration, storage, and review guarantees, see [Operations and troubleshooting](operations.md).

## Resource selection for draft tools

The form tools use canonical IDs from the current panel's authorized resource catalog. If the assistant is already on a resource page, it can use that verified resource when the request does not name another. The server accepts an exact accessible ID or an unambiguous exact label (ignoring case and extra spaces), but never guesses among several resources. An unknown ID is not a permission denial: rediscover the resource from the catalog and retry when the target is clear, or specify the exact resource. Form errors, unsupported operations, and actual permission denials are reported separately. The panel, resource, and record authorization checks still apply.
