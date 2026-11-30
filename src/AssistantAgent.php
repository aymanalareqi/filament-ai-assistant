<?php

namespace Alareqi\FilamentAiAssistant;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Promptable;
use Laravel\Ai\Tools\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

#[MaxSteps(6)]
#[MaxTokens(1600)]
final class AssistantAgent implements Agent, Conversational, HasTools
{
    use Promptable;

    private const SEARCH_SINGLE_RECORD = 'single_record';

    private const SEARCH_BROWSE = 'browse';

    /** @var array<string, mixed>|null */
    private ?array $draft = null;

    /** @var array<string, list<array{id: string, label: string, can_edit: bool}>> */
    private array $searchMatches = [];

    /** @var array{resource: string, candidates: list<array{id: string, label: string}>}|null */
    private ?array $recordChoice = null;

    /** @var array{resource: string, record_id: ?string, record_ids: list<string>, options: list<array{id: string, label: string}>}|null */
    private ?array $actionChoice = null;

    /** @var (Closure(int): void)|null */
    private ?Closure $recordTokens = null;

    private ?string $formIssue = null;

    /**
     * @param  list<array{role: string, text: string}>  $history
     * @param  array{resource: string, record_id: string, resource_label: string, record_label: string, can_edit: bool}|null  $currentRecord
     * @param  array{resource: string, label: string}|null  $currentList
     * @param  array{resource: string, label: string, records: list<array{id: string, label: string}>}|null  $selection
     * @param  (Closure(string): void)|null  $onProgress
     * @param  array{resource: string, record_id: ?string, kind: string}|null  $actionTarget
     */
    public function __construct(
        private ResourceRegistry $resources,
        private DraftStore $drafts,
        private array $history = [],
        private ?array $currentRecord = null,
        private bool $recordExplicitlyChosen = false,
        private ?array $currentList = null,
        private ?array $selection = null,
        private ?Closure $onProgress = null,
        private ?array $actionTarget = null,
    ) {}

    public function formIssue(): ?string
    {
        return $this->formIssue;
    }

    public function instructions(): string
    {
        $instructions = FilamentAiAssistantPlugin::current()?->getInstructions() ?? Config::string('filament-ai-assistant.instructions');

        if ($this->actionTarget !== null) {
            $instructions .= "\n\nThe latest user message answers a pending action clarification. Interpret it with the preceding request. Keep its original resource and target, including the original checked rows if any. Use prepare_action for the clarified native action. If the answer is still unclear, ask another action choice or explain what is missing. Do not treat the answer as approval to execute anything.";
        }

        if ($this->recordExplicitlyChosen) {
            return $instructions."\n\nThe user already chose the exact record for this request. Call current_record for that selection, then continue the original request. Do not ask them to choose again or prepare a change for any other record.";
        }

        if ($this->currentList !== null) {
            $instructions .= "\n\nThe admin is on the {$this->currentList['label']} list (resource: {$this->currentList['resource']}). A standalone name, code, ID, or request that does not name a resource refers to this list. Omit resource from search_records to search the current list, or use list_records without a search term to show its records in chat. Use the exact spelling from the user's message. The current list takes precedence over resource assumptions in chat history, including previous assistant replies. Search another resource only when the user explicitly identifies it. If the list search has no matches, report that for this list instead of switching resources.";
        }

        if ($this->selection !== null) {
            $instructions .= "\n\nThe table has checked rows for this message. Use table_selection when the user refers to checked or selected rows, and current_record if exactly one checked row identifies what the user means by “this record”. If the request targets one of several checked rows and the exact row is unclear, call ask_record_choice for their resource. Do not assume a checked row overrides a different target explicitly named by the user.";
        }

        if ($this->currentRecord === null || $this->selection !== null) {
            return $instructions;
        }

        return $instructions."\n\nA record from the current panel page is attached to this message. Call current_record when the user says “this record” or talks about the record on the page. Use that tool's resource and record ID, unless the user explicitly identifies a different target. Never assume that the current record is the same as a record mentioned in chat history.";
    }

    public function messages(): iterable
    {
        foreach ($this->history as $message) {
            yield $message['role'] === 'user' ? new UserMessage($message['text']) : new AssistantMessage($message['text']);
        }
    }

    /** @param (Closure(int): void)|null $recordTokens */
    public function trackTokensUsing(?Closure $recordTokens): void
    {
        $this->recordTokens = $recordTokens;
    }

    public function recordStepTokens(int $tokens): void
    {
        if ($this->recordTokens !== null) {
            ($this->recordTokens)($tokens);
        }
    }

    /** @return array<string, mixed>|null */
    public function draft(): ?array
    {
        return $this->draft;
    }

    /** @return array{resource: string, candidates: list<array{id: string, label: string}>}|null */
    public function recordChoice(): ?array
    {
        return $this->recordChoice;
    }

    /** @return array{resource: string, record_id: ?string, record_ids: list<string>, options: list<array{id: string, label: string}>}|null */
    public function actionChoice(): ?array
    {
        return $this->actionChoice;
    }

    public function tools(): iterable
    {
        $actions = app(ActionProposalStore::class);

        $builtIns = [
            ...($this->currentRecord === null ? [] : [
                new AssistantTool('current_record', 'Identify the exact authorized record chosen by the user or attached from the page for this message. Does not change anything.',
                    fn (JsonSchema $schema): array => [],
                    fn (): array => ['record' => $this->currentRecord],
                ),
            ]),
            new AssistantTool('list_resources', 'List accessible panel resources and operations. Edit permission is checked per record.',
                fn (JsonSchema $schema): array => [],
                function (): array {
                    $this->reportProgress('checking_resources');

                    return $this->resources->catalog();
                },
            ),
            new AssistantTool('list_records', 'Browse a resource and show record names in chat, including requests like «هل يمكنك إرجاع قائمتها لي هنا؟». No search term or checked rows are needed. Use the current list when no different resource is named. Start on page 1. If next_page is present, mention that there are more records and use it with the same limit when asked to continue. If has_more is true but next_page is null, direct the user to the resource table for the remaining records.',
                fn (JsonSchema $schema): array => [
                    'resource' => $this->currentList === null && $this->currentRecord === null ? $schema->string()->required() : $schema->string(),
                    'page' => $schema->integer()->description('Page of visible results, starting at 1.'),
                    'limit' => $schema->integer()->description('Records per page, from 1 to 15. Defaults to 10.'),
                ],
                function (Request $request): array {
                    $currentResource = $this->currentList['resource'] ?? $this->currentRecord['resource'] ?? null;
                    $args = $request->validate([
                        'resource' => $currentResource === null ? 'required|string|max:150' : 'sometimes|required|string|max:150',
                        'page' => 'sometimes|required|integer|min:1|max:'.ResourceRegistry::MAX_BROWSE_PAGE,
                        'limit' => 'sometimes|required|integer|min:1|max:15',
                    ]);
                    $this->reportProgress('listing_records');

                    return $this->resources->listRecords($args['resource'] ?? $currentResource, (int) ($args['page'] ?? 1), (int) ($args['limit'] ?? 10));
                },
            ),
            ...$this->aggregateTools(app(RecordAggregates::class), app(RelatedRecordCounts::class)),
            new AssistantTool('search_records', $this->currentList === null
                ? 'Find records by name, title, code, or ID using the resources available to this admin.'
                : 'Find records by name, title, code, or ID. Leave resource unset to search the current list. Set resource only if the user explicitly identifies a different resource.',
                fn (JsonSchema $schema): array => [
                    'resource' => $this->currentList === null ? $schema->string()->required() : $schema->string(),
                    'query' => $schema->string()->required(),
                    'purpose' => $schema->string()
                        ->enum([self::SEARCH_SINGLE_RECORD, self::SEARCH_BROWSE])
                        ->description('Use single_record when the user needs one exact target, including “can I delete or edit this record?” Use browse only when the user wants a list of matches.')
                        ->required(),
                ],
                function (Request $request): array {
                    $args = $request->validate([
                        'resource' => $this->currentList === null ? 'required|string|max:150' : 'sometimes|string|max:150',
                        'query' => 'required|string|max:100',
                        'purpose' => 'sometimes|in:'.self::SEARCH_SINGLE_RECORD.','.self::SEARCH_BROWSE,
                    ]);
                    $resource = $args['resource'] ?? $this->currentList['resource'];

                    if ($resource === ($this->currentList['resource'] ?? null)) {
                        $this->reportProgress('searching_list', ['resource' => $this->currentList['label']]);
                    } else {
                        $this->reportProgress('searching');
                    }

                    $records = $this->resources->search($resource, $args['query']);
                    $this->searchMatches[$resource] = $records;

                    $result = ['resource' => $resource, 'records' => $records];

                    if (($args['purpose'] ?? null) === self::SEARCH_SINGLE_RECORD && ! $this->recordExplicitlyChosen && $this->actionTarget === null
                        && $this->recordChoice === null && $this->actionChoice === null && $this->draft === null && $this->offerRecordChoice($resource)) {
                        $result['next_tool'] = ['name' => 'ask_record_choice', 'arguments' => ['resource' => $resource]];
                    }

                    return $result;
                },
            ),
            new AssistantTool('ask_record_choice', 'Show clickable record choices. You must call this before any reply or draft when search_records returns next_tool for an ambiguous single-record request, or when the user must choose between several checked rows. Do not ask the user to choose in plain text. Stop when waiting_for_user is true. Do not call this for a browse-only list.',
                fn (JsonSchema $schema): array => ['resource' => $schema->string()->required()],
                function (Request $request): array {
                    $args = $request->validate(['resource' => 'required|string|max:150']);

                    return match (true) {
                        $this->recordChoice !== null || $this->actionChoice !== null => ['waiting_for_user' => true],
                        $this->draft !== null => ['prepared' => true],
                        $this->recordExplicitlyChosen || $this->actionTarget !== null => ['record_already_chosen' => true],
                        $this->offerRecordChoice($args['resource']) => ['waiting_for_user' => true],
                        default => ['error' => 'Search for multiple candidate records first.'],
                    };
                },
            ),
            new AssistantTool('describe_form', 'Describe fields and current values for a native Filament form. Use a canonical resource ID from list_resources or the current page context. On resource_not_found, discover the correct ID with list_resources and retry; on resource_ambiguous, ask which resource the user means. Report lack of permission only for permission_denied. For file_upload, state upload_via accurately: draft_attachments means the draft attachment picker; native_review_form means the field exists and is completed after opening Review draft. Do not infer absence or lack of permission from omission.',
                fn (JsonSchema $schema): array => $this->targetSchema($schema),
                fn (Request $request): array => $this->runFormTool(function () use ($request): array {
                    $args = $request->validate($this->targetRules());
                    $id = $this->formResourceId($args['resource'] ?? null);
                    $this->reportProgress('checking_form');
                    $resource = $this->resources->resource($id);
                    $context = $this->resources->form($resource, $args['operation'], $args['record_id'] ?? null);

                    return ['fields' => $this->resources->describe($context['form'])];
                }),
            ),
            new AssistantTool('prepare_change', 'Prepare a draft for admin review. Does not save any record. Use a canonical resource ID from list_resources or the current page context. On resource_not_found, discover the correct ID with list_resources and retry; on resource_ambiguous, ask which resource the user means. Report lack of permission only for permission_denied. For an upload-only request send an empty changes list so the user can choose files and destinations. Send selected field values as strings or null. Use true or false as strings for toggles. For relationship_name fields pass the exact related name given by the user, never a guessed ID. On relationship_ambiguous or relationship_dependent, ask for clarification or direct the user to the native form; never select an arbitrary match. Do not pass file_upload fields in changes.',
                fn (JsonSchema $schema): array => [
                    ...$this->targetSchema($schema),
                    'changes' => $schema->array()->items($schema->object([
                        'field' => $schema->string()->required(),
                        'value' => $schema->string()->nullable()->required(),
                    ]))->required(),
                ],
                fn (Request $request): array => $this->runFormTool(function () use ($request): array {
                    if ($this->draft !== null) {
                        return ['prepared' => true];
                    }

                    $args = $request->validate([
                        ...$this->targetRules(),
                        'changes' => 'present|array|list|max:20',
                        'changes.*' => 'required|array:field,value',
                        'changes.*.field' => 'required|string|max:100|distinct:strict',
                        'changes.*.value' => 'present|nullable|string|max:6000',
                    ]);

                    if ($this->actionTarget !== null) {
                        throw ValidationException::withMessages(['operation' => __('filament-ai-assistant::assistant.errors.action_choice_target')]);
                    }

                    $id = $this->formResourceId($args['resource'] ?? null);
                    if ($this->waitsForChoice($id, $args['operation'] === 'edit' ? $args['record_id'] : null)) {
                        return ['waiting_for_user' => true];
                    }

                    $this->reportProgress('preparing_draft');
                    $this->draft = $this->drafts->prepare($id, $args['operation'], $args['record_id'] ?? null, $args['changes']);

                    return ['prepared' => true, 'fields' => array_column($this->draft['fields'], 'label')];
                }),
            ),
            new AssistantTool('table_selection', 'Get the rows checked in the current resource table when this message was sent. Ask the admin to check specific rows if there is no selection.',
                fn (JsonSchema $schema): array => [],
                fn (): array => ['selection' => $this->selection],
            ),
            new AssistantTool('list_actions', 'Find native Filament actions that can be reviewed. Provide the exact record_id to find row, view and edit actions. Bulk actions are listed only when rows are checked in the current resource table.',
                fn (JsonSchema $schema): array => [
                    'resource' => $schema->string()->required(),
                    'record_id' => $schema->string(),
                ],
                function (Request $request) use ($actions): array {
                    $args = $request->validate(['resource' => 'required|string|max:150', 'record_id' => 'nullable|string|max:100']);
                    $this->reportProgress('checking_actions');

                    return ['actions' => $actions->describeActions($args['resource'], $args['record_id'] ?? null, $this->selection)];
                },
            ),
            new AssistantTool('ask_action_choice', 'Pause for the admin to choose between two or more plausible native actions for the same target. Use exact action IDs from list_actions and never invent options. Omit record_id for checked rows. Do not ask in plain text. Stop when waiting_for_user is true.',
                fn (JsonSchema $schema): array => [
                    'resource' => $schema->string()->required(),
                    'record_id' => $schema->string(),
                    'operations' => $schema->array()->items($schema->string())->required(),
                ],
                fn (Request $request): array => $this->offerActionChoice($request, $actions),
            ),
            new AssistantTool('prepare_action', 'Open an existing Filament action for review only. Use the exact action ID reported by list_actions as operation. Supply the exact record_id only for row, view, or edit actions. Bulk actions use the checked rows from the same resource table. Ask when a record is ambiguous. Action inputs are entered by the admin in Filament.',
                fn (JsonSchema $schema): array => [
                    'resource' => $schema->string()->required(),
                    'operation' => $schema->string()->required(),
                    'record_id' => $schema->string()->description('The exact ID for a row, view, or edit action only.'),
                ],
                function (Request $request) use ($actions): array {
                    if ($this->draft !== null) {
                        return ['prepared' => true];
                    }

                    $args = $request->validate([
                        'resource' => 'required|string|max:150',
                        'operation' => 'required|string|max:150',
                        'record_id' => 'nullable|string|max:100',
                    ]);

                    $this->assertActionTarget(
                        $args['resource'],
                        $args['record_id'] ?? null,
                        app(NativeResourceActions::class)->targetKind($args['operation']),
                    );
                    if ($this->waitsForChoice($args['resource'], $args['record_id'] ?? null)) {
                        return ['waiting_for_user' => true];
                    }

                    $this->reportProgress('preparing_action');
                    $this->draft = $actions->prepare($args['resource'], $args['operation'], $args['record_id'] ?? null, $this->selection);

                    return ['prepared' => true, 'records' => count($this->draft['records']), 'confirmation_in_chat' => isset($this->draft['chat_action'])];
                },
            ),
        ];

        return FilamentAiAssistantPlugin::current()?->availableTools($builtIns, $this->currentRecord['resource'] ?? $this->currentList['resource'] ?? null) ?? [];
    }

    /** @return list<AssistantTool> */
    private function aggregateTools(RecordAggregates $aggregates, RelatedRecordCounts $relatedCounts): array
    {
        $resourceSchema = fn (JsonSchema $schema) => $this->currentList === null ? $schema->string()->required() : $schema->string();
        $resourceRule = $this->currentList === null ? 'required|string|max:150' : 'sometimes|required|string|max:150';

        return [
            new AssistantTool('describe_aggregates', 'Find supported aggregate fields, categories, condition fields with their operators, and related counts for a resource. For “how many products per brand”, inspect the parent (brands). For conditions on products, also inspect the related resource. Omit resource when using the current list.',
                fn (JsonSchema $schema): array => ['resource' => $resourceSchema($schema)],
                function (Request $request) use ($aggregates, $relatedCounts, $resourceRule): array {
                    $args = $request->validate(['resource' => $resourceRule]);
                    $id = $args['resource'] ?? $this->currentList['resource'];

                    return [...$aggregates->describe($id), 'related_counts' => $relatedCounts->describe($id)];
                },
            ),
            new AssistantTool('count_related_records', 'Count related records for each accessible parent, including zero counts. Use the parent and related count ID from describe_aggregates. To count a single named parent, get its ID via search_records. Describe the related resource and use its filters and conditions (for example, price gt 0). In follow-ups keep the same parent and any criteria the user did not change. Use next_page and the same limit to continue.',
                fn (JsonSchema $schema): array => [
                    'resource' => $resourceSchema($schema)->description('Parent resource ID. Omit for the current list.'),
                    'relationship' => $schema->string()->description('Exact related count ID from describe_aggregates.')->required(),
                    'record_id' => $schema->string()->description('Exact parent record ID when the user asks about only one parent.'),
                    'page' => $schema->integer(),
                    'limit' => $schema->integer(),
                    ...$this->aggregateConstraintSchema($schema),
                ],
                function (Request $request) use ($relatedCounts, $resourceRule): array {
                    $args = $request->validate([
                        'resource' => $resourceRule,
                        'relationship' => 'required|string|max:100',
                        'record_id' => 'sometimes|required|string|max:100',
                        'page' => 'sometimes|required|integer|min:1|max:'.ResourceRegistry::MAX_BROWSE_PAGE,
                        'limit' => 'sometimes|required|integer|min:1|max:15',
                        ...$this->aggregateConstraintRules(),
                    ]);
                    $this->reportProgress('aggregating');

                    return $relatedCounts->count(
                        $args['resource'] ?? $this->currentList['resource'],
                        $args['relationship'],
                        (int) ($args['page'] ?? 1),
                        (int) ($args['limit'] ?? 10),
                        $args,
                    );
                },
            ),
            new AssistantTool('aggregate_records', 'Get a fresh, exact count or statistic from the database. Use for “how many”, total, average, minimum, maximum, or counts, totals and averages by category. Never count search results. Use describe_aggregates before choosing a field, category, or condition. For a filtered count leave the top-level field unset and send the column in conditions or filters. Leave scope unset for the whole accessible resource, even when rows are checked.',
                fn (JsonSchema $schema): array => [
                    'resource' => $resourceSchema($schema)->description('Resource ID from list_resources. Omit to aggregate the current resource list.'),
                    'operation' => $schema->string()->enum(RecordAggregates::OPERATIONS)->required(),
                    'field' => $schema->string()->description('Numeric field ID from describe_aggregates. Required except for count.'),
                    'group_by' => $schema->string()->description('Category field ID from describe_aggregates. Use with count, sum or avg. For both total and average call twice with identical constraints. Each numeric group includes count, samples and value (null when no numeric samples).'),
                    'scope' => $schema->string()->enum(['resource', 'selection'])->description('Use selection only when the user asks about the checked rows.'),
                    ...$this->aggregateConstraintSchema($schema),
                ],
                function (Request $request) use ($aggregates, $resourceRule): array {
                    $args = $request->validate([
                        'resource' => $resourceRule,
                        'operation' => 'required|string|in:'.implode(',', RecordAggregates::OPERATIONS),
                        'field' => 'sometimes|required|string|max:100',
                        'group_by' => 'sometimes|required|string|max:100',
                        'scope' => 'sometimes|required|in:resource,selection',
                        ...$this->aggregateConstraintRules(),
                    ]);

                    $id = $args['resource'] ?? $this->currentList['resource'];
                    $ids = null;
                    if (($args['scope'] ?? null) === 'selection') {
                        if (($this->selection['resource'] ?? null) !== $id || $this->selection['records'] === []) {
                            return ['error' => __('filament-ai-assistant::assistant.errors.selection_required')];
                        }
                        $ids = array_column($this->selection['records'], 'id');
                    }
                    $this->reportProgress('aggregating');

                    return $aggregates->summarize($id, $args, $ids);
                },
            ),
        ];
    }

    private function aggregateConstraintSchema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()->enum(RecordAggregates::PERIODS)->description('Relative period based on creation date in the application timezone.'),
            'from' => $schema->string()->description('Inclusive creation date (YYYY-MM-DD), without period.'),
            'to' => $schema->string()->description('Inclusive creation date (YYYY-MM-DD), without period.'),
            'filters' => $schema->array()->items($schema->object([
                'field' => $schema->string()->required(),
                'values' => $schema->array()->items($schema->string())->required(),
            ]))->description('Category IDs and option IDs from describe_aggregates on the records being counted. Values within one field are combined with OR.'),
            'conditions' => $schema->array()->items($schema->object([
                'field' => $schema->string()->description('Exact ID from condition_fields on the resource being counted.')->required(),
                'operator' => $schema->string()->enum(RecordAggregates::conditionOperators())->description('Choose an operator listed for this field. gt means strictly greater than.')->required(),
                'value' => $schema->string()->description('Literal value as a string, such as "0", "false", or "2026-11-29" (ISO date). Omit for is_null and is_not_null.'),
            ]))->description('Column comparisons. A range uses two conditions on the same field. When combining conditions with category filters or a date period, the condition group must also match those filters.'),
            'condition_match' => $schema->string()->enum(['all', 'any'])->description('Combine the conditions with AND (all, default) or OR (any).'),
        ];
    }

    /** @return array<string, string> */
    private function aggregateConstraintRules(): array
    {
        return [
            'period' => 'sometimes|required|in:'.implode(',', RecordAggregates::PERIODS),
            'from' => 'sometimes|required|date_format:Y-m-d|prohibits:period',
            'to' => 'sometimes|required|date_format:Y-m-d|prohibits:period',
            'filters' => 'sometimes|array|list|max:8',
            'filters.*' => 'required|array:field,values',
            'filters.*.field' => 'required|string|max:100|distinct:strict',
            'filters.*.values' => 'required|array|list|max:16',
            'filters.*.values.*' => 'required|string|max:100',
            'conditions' => 'sometimes|array|list|max:12',
            'conditions.*' => 'required|array:field,operator,value',
            'conditions.*.field' => 'required|string|max:100',
            'conditions.*.operator' => 'required|string|in:'.implode(',', RecordAggregates::conditionOperators()),
            'conditions.*.value' => 'sometimes|required|string|max:255',
            'condition_match' => 'sometimes|required|in:all,any',
        ];
    }

    /** @return array{waiting_for_user?: bool, prepared?: bool, error?: string} */
    private function offerActionChoice(Request $request, ActionProposalStore $actions): array
    {
        if ($this->draft !== null) {
            return ['prepared' => true];
        }

        $args = $request->validate([
            'resource' => 'required|string|max:150',
            'record_id' => 'nullable|string|max:100',
            'operations' => 'required|array|list|min:2|max:5',
            'operations.*' => 'required|string|max:150|distinct:strict',
        ]);
        $resource = $args['resource'];
        $recordId = $args['record_id'] ?? null;
        $selection = $recordId === null && ($this->selection['resource'] ?? null) === $resource ? $this->selection : null;
        $kind = $recordId !== null ? 'record' : ($selection === null ? 'resource' : 'selection');
        $this->assertActionTarget($resource, $recordId, $kind);
        if ($this->waitsForChoice($resource, $recordId)) {
            return ['waiting_for_user' => true];
        }

        $this->reportProgress('checking_actions');
        $native = app(NativeResourceActions::class);
        $options = [];
        foreach ($actions->describeActions($resource, $recordId, $selection) as $action) {
            if (in_array($action['id'], $args['operations'], true) && $native->targetKind($action['id']) === $kind) {
                $options[] = ['id' => $action['id'], 'label' => $action['label']];
            }
        }

        if (count($options) < 2) {
            return ['error' => 'At least two available native actions for the same target are required.'];
        }

        $this->actionChoice = [
            'resource' => $resource,
            'record_id' => $recordId,
            'record_ids' => $selection === null ? [] : array_column($selection['records'], 'id'),
            'options' => $options,
        ];

        return ['waiting_for_user' => true];
    }

    private function assertActionTarget(string $resource, ?string $recordId, string $kind): void
    {
        if ($this->actionTarget !== null && ($this->actionTarget['resource'] !== $resource
            || $this->actionTarget['record_id'] !== $recordId || $this->actionTarget['kind'] !== $kind)) {
            throw ValidationException::withMessages(['operation' => __('filament-ai-assistant::assistant.errors.action_choice_target')]);
        }
    }

    /** @param array<string, string> $replace */
    private function reportProgress(string $stage, array $replace = []): void
    {
        if ($this->onProgress !== null) {
            ($this->onProgress)(__('filament-ai-assistant::assistant.progress.'.$stage, $replace));
        }
    }

    private function offerRecordChoice(string $resource): bool
    {
        $matches = $this->searchMatches[$resource]
            ?? ($resource === ($this->selection['resource'] ?? null) ? $this->selection['records'] : []);

        if (count($matches) < 2) {
            return false;
        }

        $this->recordChoice = [
            'resource' => $resource,
            'candidates' => array_map(fn (array $match): array => ['id' => $match['id'], 'label' => $match['label']], $matches),
        ];

        return true;
    }

    private function waitsForChoice(string $resource, ?string $recordId): bool
    {
        if ($this->recordChoice !== null || $this->actionChoice !== null) {
            return true;
        }

        $matchesExactRecord = $resource === ($this->currentRecord['resource'] ?? null)
            && $recordId === ($this->currentRecord['record_id'] ?? null);

        if ($this->recordExplicitlyChosen && ! $matchesExactRecord) {
            throw ValidationException::withMessages(['record_id' => __('filament-ai-assistant::assistant.errors.choose_listed_record')]);
        }

        return $recordId !== null && ! $matchesExactRecord && $this->offerRecordChoice($resource);
    }

    private function currentFormResource(): ?string
    {
        return $this->currentRecord['resource'] ?? $this->currentList['resource'] ?? null;
    }

    private function formResourceId(?string $input): string
    {
        return $this->resources->resolveFormResourceId($input ?? $this->currentFormResource() ?? '');
    }

    private function runFormTool(Closure $execute): array
    {
        try {
            $result = $execute();
            $this->formIssue = null;

            return $result;
        } catch (FormTargetException $error) {
            $this->formIssue = $error->getMessage();

            return [
                'error' => $this->formIssue,
                'code' => $error->reason,
                ...($error->candidates === [] ? [] : ['candidates' => $error->candidates]),
            ];
        } catch (ValidationException $error) {
            $this->formIssue = __('filament-ai-assistant::assistant.errors.form_input_invalid');

            return ['error' => $error->getMessage(), 'code' => 'form_input_invalid'];
        } catch (Throwable $error) {
            $denied = ($error instanceof AuthorizationException && (! $error->hasStatus() || $error->status() === 403))
                || ($error instanceof HttpExceptionInterface && $error->getStatusCode() === 403);
            if (! $denied) {
                Log::warning('Filament AI assistant could not open or stage a form.', ['exception_type' => $error::class]);
            }
            $this->formIssue = __('filament-ai-assistant::assistant.errors.'.($denied ? 'form_access_denied' : 'form_unavailable'));

            return ['error' => $this->formIssue, 'code' => $denied ? 'permission_denied' : 'form_unavailable'];
        }
    }

    private function targetSchema(JsonSchema $schema): array
    {
        $resource = $schema->string()->description('Exact ID returned by list_resources. Omit only to use the verified current page resource.');
        $ids = $this->resources->formResourceIds();
        if ($ids !== []) {
            $resource = $resource->enum($ids);
        }

        return [
            'resource' => $this->currentFormResource() === null ? $resource->required() : $resource,
            'operation' => $schema->string()->enum(['create', 'edit'])->required(),
            'record_id' => $schema->string()->description('The exact ID returned by current_record or search_records for an edit. Omit for a create.'),
        ];
    }

    private function targetRules(): array
    {
        return [
            'resource' => ($this->currentFormResource() === null ? 'required' : 'sometimes|required').'|string|max:150',
            'operation' => 'required|in:create,edit',
            'record_id' => 'required_if:operation,edit|nullable|string|max:100',
        ];
    }
}
