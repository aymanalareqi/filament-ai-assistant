<?php

namespace Alareqi\FilamentAiAssistant;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Responses\AgentResponse;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Ramsey\Uuid\Uuid;
use Throwable;

final class AssistantChat extends Component
{
    public string $message = '';

    #[Locked]
    public string $scope;

    private const MESSAGE_PAGE_SIZE = 20;

    private const CONVERSATION_PAGE_SIZE = 12;

    #[Locked]
    public ?string $conversationId = null;

    #[Locked]
    public bool $showHistory = false;

    #[Locked]
    public int $conversationLimit = self::CONVERSATION_PAGE_SIZE;

    #[Locked]
    public int $messageLimit = self::MESSAGE_PAGE_SIZE;

    private ?string $conversationTitle = null;

    private ?string $choiceMessage = null;

    private int $conversationVersion = 0;

    private bool $hasOlderMessages = false;

    /** @var list<array{role: string, text: string}> */
    #[Locked]
    public array $history = [];

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $draft = null;

    /** @var array{id: string, resource: string, candidates: list<array{id: string, label: string}>}|null */
    #[Locked]
    public ?array $recordChoice = null;

    /** @var array{id: string, resource: string, record_id: ?string, record_ids: list<string>, options: list<array{id: string, label: string}>}|null */
    #[Locked]
    public ?array $actionChoice = null;

    public static function canAccess(): bool
    {
        return FilamentAiAssistantPlugin::current()?->canUse() ?? false;
    }

    public function render(): View
    {
        $panel = Filament::getCurrentPanel();
        $resourceSlugs = array_map(fn (string $resource): string => $resource::getSlug($panel), $panel?->getResources() ?? []);
        $messages = array_map(fn (array $entry): array => [
            'role' => $entry['role'],
            'text' => $entry['role'] === 'assistant' ? $this->formatReply($entry['text'], $resourceSlugs) : $entry['text'],
        ], $this->history);
        $conversations = $this->showHistory
            ? app(ConversationStore::class)->recent($this->scope, $this->conversationLimit + 1)
            : [];

        return view('filament-ai-assistant::assistant', [
            'messages' => $messages,
            'conversationTitle' => $this->conversationTitle,
            'conversations' => array_slice($conversations, 0, $this->conversationLimit),
            'hasMoreConversations' => count($conversations) > $this->conversationLimit,
            'hasOlderMessages' => $this->hasOlderMessages,
            'quickPrompts' => FilamentAiAssistantPlugin::current()?->getQuickPrompts() ?? [],
            'liveProgressEnabled' => $this->supportsLiveProgress(),
            'budgetNotice' => app(TokenBudget::class)->notice($this->scope),
        ]);
    }

    public function mount(ConversationStore $conversations): void
    {
        abort_unless(self::canAccess(), 403);

        $this->scope = FilamentAiAssistantPlugin::current()->chatScope();
        $this->importSessionConversation($conversations);
        $id = session()->get($this->activeConversationKey());

        if (is_string($id) && ! $this->loadConversationState($conversations, $id)) {
            session()->forget($this->activeConversationKey());
        }
    }

    public function hydrate(ConversationStore $conversations): void
    {
        $this->authorizeConversation();
        if ($this->conversationId !== null && ! $this->loadConversationState($conversations, $this->conversationId)) {
            $this->resetConversationState();
        }
    }

    public function send(
        ResourceRegistry $resources,
        DraftStore $drafts,
        CurrentRecordContext $context,
        ActionProposalStore $actions,
        ?string $recordContextToken = null,
        ?string $listContextToken = null,
        array $selectedRecordIds = [],
        bool $allRowsSelected = false,
    ): void {
        $this->authorizeConversation();
        $this->resetErrorBag('message');

        if ($this->conversationId !== null && $this->conversationVersion === 0) {
            $this->addError('message', __('filament-ai-assistant::assistant.conversations.changed'));

            return;
        }

        if ($this->recordChoice !== null) {
            $this->addError('message', __('filament-ai-assistant::assistant.errors.choice_pending'));

            return;
        }

        if ($this->actionChoice !== null) {
            $this->addError('message', __('filament-ai-assistant::assistant.errors.action_choice_pending'));

            return;
        }

        $this->validateMessage();

        $currentRecord = $recordContextToken === null ? null : $context->resolve($recordContextToken);
        if ($recordContextToken !== null && $currentRecord === null) {
            $this->addError('message', __('filament-ai-assistant::assistant.errors.current_record_unavailable'));

            return;
        }

        $currentList = $listContextToken === null ? null : $context->resolveList($listContextToken);
        if ($listContextToken !== null && $currentList === null) {
            $this->addError('message', __('filament-ai-assistant::assistant.errors.current_list_unavailable'));

            return;
        }

        $selection = null;
        if ($allRowsSelected || $selectedRecordIds !== []) {
            try {
                if ($allRowsSelected || count($selectedRecordIds) > ActionProposalStore::MAX_RECORDS) {
                    throw ValidationException::withMessages(['message' => __('filament-ai-assistant::assistant.errors.selection_size', ['max' => ActionProposalStore::MAX_RECORDS])]);
                }

                if ($currentList === null || validator(['ids' => $selectedRecordIds], [
                    'ids' => 'list',
                    'ids.*' => 'required|string|max:100|distinct:strict',
                ])->fails()) {
                    throw ValidationException::withMessages(['message' => __('filament-ai-assistant::assistant.errors.selection_required')]);
                }

                $selection = $actions->selectionFor($currentList['resource'], $selectedRecordIds);
            } catch (ValidationException $exception) {
                $this->addError('message', $exception->getMessage());

                return;
            }

            if (count($selectedRecordIds) === 1 && $currentRecord === null) {
                $currentRecord = $context->forRecord($currentList['resource'], $selectedRecordIds[0]);
            }
        }

        $this->answer($resources, $drafts, $this->message, $currentRecord, currentList: $currentList, selection: $selection);
    }

    public function chooseRecord(ResourceRegistry $resources, DraftStore $drafts, CurrentRecordContext $context, string $choiceId, string $recordId): void
    {
        $this->authorizeConversation();
        $this->resetErrorBag('message');

        if ($this->recordChoice === null || $this->recordChoice['id'] !== $choiceId
            || ! in_array($recordId, array_column($this->recordChoice['candidates'], 'id'), true)) {
            $this->addError('message', __('filament-ai-assistant::assistant.errors.choose_listed_record'));

            return;
        }

        $record = $context->forRecord($this->recordChoice['resource'], $recordId);
        $originalMessage = $this->choiceMessage;

        if ($record === null || ! is_string($originalMessage)) {
            $this->addError('message', __('filament-ai-assistant::assistant.errors.choice_unavailable'));

            return;
        }

        $this->answer($resources, $drafts, $originalMessage, $record, recordExplicitlyChosen: true);
    }

    public function cancelRecordChoice(string $choiceId): void
    {
        $this->authorizeConversation();

        if ($this->recordChoice === null || $this->recordChoice['id'] !== $choiceId) {
            return;
        }

        $this->recordChoice = null;
        $this->finishChoice(__('filament-ai-assistant::assistant.choice.cancelled_user'), __('filament-ai-assistant::assistant.choice.cancelled'));
    }

    public function confirmSave(string $draftId, DraftStore $drafts): void
    {
        $this->authorizeConversation();
        if ($this->draft === null) {
            return;
        }
        abort_unless(isset($this->draft['confirmed_input']) && $this->draft['id'] === $draftId, 409);
        $this->resetErrorBag('message');
        try {
            $resource = $drafts->confirm($draftId);
        } catch (ValidationException $exception) {
            foreach (array_slice($exception->validator->errors()->all(), 0, 6) as $message) {
                $this->addError('message', $message);
            }

            return;
        }
        $this->draft = null;
        $this->saveTurn(__('filament-ai-assistant::assistant.confirm_save'), __('filament-ai-assistant::assistant.confirmed_save'));
        $this->dispatch('filament-ai-assistant-executed', resource: $resource);
    }

    public function confirmChatAction(string $draftId, bool $destructive, ActionProposalStore $actions): void
    {
        $this->authorizeConversation();
        if ($this->draft === null) {
            return;
        }
        abort_unless(isset($this->draft['chat_action']) && $this->draft['id'] === $draftId
            && $this->draft['chat_action']['destructive'] === $destructive, 409);
        $this->resetErrorBag('message');
        try {
            $resource = $actions->confirmInChat($draftId, $destructive);
        } catch (ValidationException $exception) {
            if (! $actions->isPending($draftId)) {
                $this->draft = null;
            }
            $this->addError('message', $exception->getMessage());

            return;
        }
        $label = $this->draft['action_label'];
        $this->draft = null;
        $this->saveTurn(__('filament-ai-assistant::assistant.'.($destructive ? 'confirm_delete' : 'confirm_action')),
            __('filament-ai-assistant::assistant.confirmed_action', ['action' => $label]));
        $this->dispatch('filament-ai-assistant-executed', resource: $resource);
    }

    public function chooseAction(ActionProposalStore $actions, string $choiceId, string $operation): void
    {
        $this->authorizeConversation();
        $this->resetErrorBag('message');
        $choice = $this->pendingActionChoice($choiceId);
        if ($choice === null) {
            return;
        }

        $options = array_column($choice['options'], 'label', 'id');
        if (! isset($options[$operation])) {
            $this->addError('message', __('filament-ai-assistant::assistant.errors.choose_listed_action'));

            return;
        }

        try {
            $selection = $choice['record_ids'] === [] ? null : $actions->selectionFor($choice['resource'], $choice['record_ids']);
            $this->draft = $actions->prepare($choice['resource'], $operation, $choice['record_id'], $selection);
        } catch (ValidationException $exception) {
            $this->addError('message', $exception->getMessage());

            return;
        }

        $this->actionChoice = null;
        $this->finishChoice($options[$operation], __('filament-ai-assistant::assistant.actions.prepared'));
    }

    public function answerActionChoice(
        ResourceRegistry $resources,
        DraftStore $drafts,
        CurrentRecordContext $context,
        ActionProposalStore $actions,
        string $choiceId,
    ): void {
        $this->authorizeConversation();
        $this->resetErrorBag('message');
        $choice = $this->pendingActionChoice($choiceId);
        if ($choice === null) {
            return;
        }

        $this->validateMessage();

        try {
            $resource = $resources->resource($choice['resource']);
            $selection = $choice['record_ids'] === [] ? null : $actions->selectionFor($choice['resource'], $choice['record_ids']);
            $record = $choice['record_id'] === null ? null : $context->forRecord($choice['resource'], $choice['record_id']);
        } catch (ValidationException $exception) {
            $this->addError('message', $exception->getMessage());

            return;
        }

        if ($choice['record_id'] !== null && $record === null) {
            $this->addError('message', __('filament-ai-assistant::assistant.errors.choice_unavailable'));

            return;
        }

        $this->answer(
            $resources,
            $drafts,
            $this->message,
            $record,
            currentList: ['resource' => $choice['resource'], 'label' => $resource::getPluralModelLabel()],
            selection: $selection,
            actionTarget: [
                'resource' => $choice['resource'],
                'record_id' => $choice['record_id'],
                'kind' => $record !== null ? 'record' : ($selection === null ? 'resource' : 'selection'),
            ],
        );
    }

    public function cancelActionChoice(string $choiceId): void
    {
        $this->authorizeConversation();
        if ($this->actionChoice === null || $this->actionChoice['id'] !== $choiceId) {
            return;
        }

        $this->actionChoice = null;
        $this->finishChoice(__('filament-ai-assistant::assistant.choice.cancelled_user'), __('filament-ai-assistant::assistant.choice.cancelled'));
    }

    /** @return array{id: string, resource: string, record_id: ?string, record_ids: list<string>, options: list<array{id: string, label: string}>}|null */
    private function pendingActionChoice(string $choiceId): ?array
    {
        if ($this->actionChoice === null || $this->actionChoice['id'] !== $choiceId) {
            $this->addError('message', __('filament-ai-assistant::assistant.errors.choose_listed_action'));

            return null;
        }

        return $this->actionChoice;
    }

    private function validateMessage(): void
    {
        $this->message = trim($this->message);
        $this->validate(['message' => 'required|string|max:2000'], [
            'message.required' => __('filament-ai-assistant::assistant.errors.message_required'),
            'message.string' => __('filament-ai-assistant::assistant.errors.message_invalid'),
            'message.max' => __('filament-ai-assistant::assistant.errors.message_too_long'),
        ]);
    }

    private function finishChoice(string $userText, string $assistantText): void
    {
        $this->resetErrorBag('message');
        $this->saveTurn($userText, $assistantText);
    }

    /**
     * @param  array{resource: string, record_id: string, resource_label: string, record_label: string, can_edit: bool}|null  $currentRecord
     * @param  array{resource: string, label: string}|null  $currentList
     * @param  array{resource: string, label: string, records: list<array{id: string, label: string}>}|null  $selection
     * @param  array{resource: string, record_id: ?string, kind: string}|null  $actionTarget
     */
    private function answer(
        ResourceRegistry $resources,
        DraftStore $drafts,
        string $originalMessage,
        ?array $currentRecord,
        bool $recordExplicitlyChosen = false,
        ?array $currentList = null,
        ?array $selection = null,
        ?array $actionTarget = null,
    ): void {
        $key = 'filament-ai-assistant:'.Filament::getCurrentPanel()->getId().':'.Filament::auth()->id();

        if (RateLimiter::tooManyAttempts($key, 8)) {
            $this->addError('message', __('filament-ai-assistant::assistant.errors.rate_limit'));

            return;
        }

        $agentHistory = $recordExplicitlyChosen ? array_slice($this->history, 0, -2) : $this->history;
        $agent = new AssistantAgent(
            $resources,
            $drafts,
            array_slice($agentHistory, -10),
            $currentRecord,
            $recordExplicitlyChosen,
            $currentList,
            $selection,
            $this->progressStream(),
            $actionTarget,
        );

        try {
            $response = app(TokenBudget::class)->run($this->scope, function (?Closure $recordTokens) use ($agent, $key, $originalMessage): AgentResponse {
                $agent->trackTokensUsing($recordTokens);
                RateLimiter::hit($key);

                return $agent->prompt(
                    $originalMessage,
                    provider: config('filament-ai-assistant.provider'),
                    model: config('filament-ai-assistant.model'),
                    timeout: 20,
                );
            });
        } catch (Throwable $exception) {
            Log::warning('Filament AI assistant could not complete a request.', ['exception_type' => $exception::class]);
            $this->addError('message', __('filament-ai-assistant::assistant.errors.provider'));

            return;
        }

        if (is_string($response)) {
            $this->addError('message', $response);

            return;
        }

        $this->draft = $agent->draft();
        $choice = $agent->recordChoice();
        $this->recordChoice = $choice === null ? null : ['id' => (string) Str::uuid(), ...$choice];
        $actionChoice = $agent->actionChoice();
        $this->actionChoice = $actionChoice === null ? null : ['id' => (string) Str::uuid(), ...$actionChoice];

        $text = match (true) {
            $choice !== null => __('filament-ai-assistant::assistant.choice.prompt'),
            $actionChoice !== null => __('filament-ai-assistant::assistant.choice.action_prompt'),
            isset($this->draft['confirmed_input']) => __('filament-ai-assistant::assistant.review_input'),
            $this->draft !== null => __('filament-ai-assistant::assistant.'.(($this->draft['kind'] ?? null) === 'action' ? 'actions.prepared' : 'prepared')),
            $agent->formIssue() !== null => $agent->formIssue(),
            default => Str::limit($response->text, 4000),
        };
        $userText = $recordExplicitlyChosen
            ? __('filament-ai-assistant::assistant.choice.selected', ['record' => $currentRecord['record_label'], 'id' => $currentRecord['record_id']])
            : $originalMessage;

        $this->saveTurn($userText, $text, $choice === null ? null : $originalMessage);
    }

    /** @return (Closure(string): void)|null */
    private function progressStream(): ?Closure
    {
        if (app()->runningUnitTests() || ! $this->supportsLiveProgress()) {
            return null;
        }

        $previous = null;

        return function (string $message) use (&$previous): void {
            if ($message === $previous) {
                return;
            }

            $previous = $message;
            $this->stream(to: 'fia-progress', content: e($message), replace: true);
        };
    }

    private function supportsLiveProgress(): bool
    {
        return config('session.driver') !== 'cookie'
            && (FilamentAiAssistantPlugin::current()?->hasLiveProgress() ?? false);
    }

    private function saveTurn(string $userText, string $assistantText, ?string $choiceMessage = null): void
    {
        $conversations = app(ConversationStore::class);
        $messages = [
            ['role' => 'user', 'text' => $userText],
            ['role' => 'assistant', 'text' => $assistantText],
        ];
        $state = [
            'draft' => $this->draft,
            'record_choice' => $this->recordChoice,
            'action_choice' => $this->actionChoice,
            'choice_message' => $choiceMessage,
        ];

        $id = $this->conversationId;
        if ($id === null) {
            $id = $conversations->create($this->scope, $messages, $state);
            session()->put($this->activeConversationKey(), $id);
        } elseif (! $conversations->append($this->scope, $id, $this->conversationVersion, $messages, $state)) {
            if (! $this->loadConversationState($conversations, $id)) {
                $this->resetConversationState();
            }
            $this->addError('message', __('filament-ai-assistant::assistant.conversations.changed'));

            return;
        }

        $this->loadConversationState($conversations, $id);
        $this->reset('message');
        $this->dispatch('filament-ai-assistant-response');
    }

    public function toggleHistory(): void
    {
        $this->authorizeConversation();
        $this->showHistory = ! $this->showHistory;
        $this->dispatch('filament-ai-assistant-response', resetScroll: true);
    }

    public function loadMoreConversations(): void
    {
        $this->authorizeConversation();
        if ($this->showHistory) {
            $this->conversationLimit += self::CONVERSATION_PAGE_SIZE;
        }
    }

    public function loadOlderMessages(ConversationStore $conversations): void
    {
        $this->authorizeConversation();
        if ($this->conversationId !== null && $this->hasOlderMessages) {
            $this->messageLimit += self::MESSAGE_PAGE_SIZE;
            $this->loadConversationState($conversations, $this->conversationId);
        }
    }

    public function openConversation(ConversationStore $conversations, string $id): void
    {
        $this->authorizeConversation();
        abort_unless(Str::isUuid($id), 404);

        $this->reset('message', 'showHistory', 'messageLimit');
        abort_unless($this->loadConversationState($conversations, $id), 404);
        session()->put($this->activeConversationKey(), $id);
        $this->resetErrorBag();
        $this->dispatch('filament-ai-assistant-response', resetScroll: true);
    }

    public function deleteConversation(ConversationStore $conversations, string $id): void
    {
        $this->authorizeConversation();
        abort_unless(Str::isUuid($id) && $conversations->delete($this->scope, $id), 404);

        if (session()->get($this->activeConversationKey()) === $id) {
            session()->forget($this->activeConversationKey());
        }

        if ($this->conversationId === $id) {
            $this->resetConversationState();
            $this->reset('conversationId', 'message', 'messageLimit');
            $this->resetErrorBag();
        }
    }

    public function clearChat(): void
    {
        $this->authorizeConversation();

        session()->forget($this->activeConversationKey());
        $this->resetConversationState();
        $this->reset('conversationId', 'message', 'messageLimit', 'showHistory', 'conversationLimit');
        $this->resetErrorBag();
        $this->dispatch('filament-ai-assistant-response', resetScroll: true);
    }

    private function authorizeConversation(): void
    {
        abort_unless(self::canAccess() && $this->scope === FilamentAiAssistantPlugin::current()->chatScope(), 403);
    }

    /** @param array<string> $resourceSlugs */
    private function formatReply(string $text, array $resourceSlugs): HtmlString
    {
        $text = preg_replace_callback(
            '~\h+\(\h*([\x60"\']?)([\p{L}\p{N}._/-]+)\1\h*\)~u',
            fn (array $match): string => in_array($match[2], $resourceSlugs, true) ? '' : $match[0],
            $text,
        ) ?? $text;

        $html = Str::markdown($text, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br>\n"],
        ]);

        return new HtmlString(trim(strip_tags($html, [
            'p', 'br', 'strong', 'em', 'del', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code',
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
        ])));
    }

    private function loadConversationState(ConversationStore $conversations, string $id): bool
    {
        $conversation = $conversations->load($this->scope, $id, $this->messageLimit + 1);
        if ($conversation === null) {
            return false;
        }

        $this->conversationId = $id;
        $this->conversationTitle = $conversation['title'];
        $this->conversationVersion = $conversation['version'];
        $this->hasOlderMessages = count($conversation['messages']) > $this->messageLimit;
        $this->history = array_slice($conversation['messages'], -$this->messageLimit);
        $state = $conversation['state'];
        $this->recordChoice = $state['record_choice'] ?? null;
        $this->actionChoice = $state['action_choice'] ?? null;
        $this->choiceMessage = $state['choice_message'] ?? null;
        $draft = $state['draft'] ?? null;
        $store = ($draft['kind'] ?? null) === 'action' ? ActionProposalStore::class : DraftStore::class;
        $this->draft = $draft !== null && app($store)->isPending($draft['id']) ? $draft : null;

        return true;
    }

    private function resetConversationState(): void
    {
        $this->conversationTitle = null;
        $this->conversationVersion = 0;
        $this->choiceMessage = null;
        $this->hasOlderMessages = false;
        $this->reset('history', 'draft', 'recordChoice', 'actionChoice');
    }

    private function importSessionConversation(ConversationStore $conversations): void
    {
        $key = 'filament-ai-assistant.conversations.'.$this->scope;
        $state = session()->get($key, []);
        $messages = $state['history'] ?? [];

        if ($messages !== []) {
            unset($state['history']);
            $id = (string) Uuid::uuid5(Uuid::NAMESPACE_OID, $key.'|'.session()->getId());
            $conversations->create($this->scope, $messages, $state, $id);
            session()->put($this->activeConversationKey(), $id);
            session()->forget($key);
        }
    }

    private function activeConversationKey(): string
    {
        return 'filament-ai-assistant.active-conversation.'.$this->scope;
    }
}
