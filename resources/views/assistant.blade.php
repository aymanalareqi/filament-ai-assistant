<div
    class="fia-widget"
    data-filament-ai-assistant
    x-data="{
        open: false,
        sending: false,
        recordContext: null,
        listContext: null,
        includeRecord: true,
        followLatest: true,
        lastScrollTop: 0,
        scrollFrame: null,
        scrollObserver: null,
        init() {
            this.syncPageContext();
            this.$nextTick(() => {
                const { thread, threadContent } = this.$refs;
                if (!thread?.isConnected || !threadContent?.isConnected) return;
                this.scrollObserver = new ResizeObserver(() => this.scheduleLatestScroll());
                this.scrollObserver.observe(thread);
                this.scrollObserver.observe(threadContent);
            });
        },
        destroy() {
            this.scrollObserver?.disconnect();
            if (this.scrollFrame !== null) cancelAnimationFrame(this.scrollFrame);
        },
        syncPageContext() {
            const list = document.querySelector('[data-fia-list-context]')?.dataset;
            this.listContext = list?.token ? { token: list.token, label: list.resourceLabel, component: list.component, resource: list.resource } : null;
            const next = document.querySelector('[data-fia-record-context]')?.dataset;
            if ((this.recordContext?.token ?? null) === (next?.token ?? null)) return;
            this.recordContext = next?.token ? { token: next.token, label: next.recordLabel, resource: next.resourceLabel } : null;
            this.includeRecord = true;
        },
        activeTable() {
            const root = this.listContext ? Livewire.find(this.listContext.component)?.$el : null;
            const table = root?.querySelector('.fi-ta');
            return table ? Alpine.$data(table) : null;
        },
        selectedCount() {
            return this.activeTable()?.getSelectedRecordsCount?.() ?? 0;
        },
        showChat() {
            this.syncPageContext();
            this.open = true;
            this.$nextTick(() => {
                this.scheduleLatestScroll(true);
                this.$refs.dialog.focus({ preventScroll: true });
            });
        },
        closeChat() {
            this.$dispatch('fia-stop-dictation');
            this.open = false;
            this.$refs.launcher.focus({ preventScroll: true });
        },
        trackScroll() {
            const thread = this.$refs.thread;
            if (!this.open || !thread?.clientHeight) return;
            const position = thread.scrollTop;
            if (thread.scrollHeight - thread.clientHeight - position <= 24) {
                this.followLatest = true;
            } else if (position < this.lastScrollTop) {
                this.followLatest = false;
            }
            this.lastScrollTop = position;
        },
        scheduleLatestScroll(force = false) {
            if (force) this.followLatest = true;
            if (!this.open || !this.followLatest || this.scrollFrame !== null) return;
            this.scrollFrame = requestAnimationFrame(() => {
                this.scrollFrame = null;
                const thread = this.$refs.thread;
                if (this.open && this.followLatest && thread?.clientHeight) {
                    thread.scrollTop = thread.scrollHeight;
                    this.lastScrollTop = thread.scrollTop;
                }
            });
        },
        async showOlderMessages() {
            const thread = this.$refs.thread;
            const height = thread.scrollHeight;
            const position = thread.scrollTop;
            this.followLatest = false;
            await this.$wire.loadOlderMessages();
            this.$nextTick(() => requestAnimationFrame(() => {
                thread.scrollTop = position + thread.scrollHeight - height;
                this.trackScroll();
            }));
        },
        usePrompt(prompt) {
            this.$wire.$set('message', prompt, false);
            this.$refs.message.focus({ preventScroll: true });
        },
        async submitMessage() {
            if (this.sending) return;
            const actionChoiceId = this.$wire.actionChoice?.id;
            if (actionChoiceId) {
                await this.runMessageRequest(() => this.$wire.answerActionChoice(actionChoiceId));
                return;
            }
            this.syncPageContext();
            const table = this.activeTable();
            const all = table?.isTrackingDeselectedRecords === true;
            const ids = table?.selectedRecords && !all ? Array.from(table.selectedRecords, String) : [];
            await this.runMessageRequest(() => this.$wire.send(this.includeRecord ? (this.recordContext?.token ?? null) : null, this.listContext?.token ?? null, ids, all));
        },
        async runMessageRequest(request) {
            this.$dispatch('fia-stop-dictation');
            if (this.sending) return;
            this.$refs.progress.textContent = this.$refs.progress.dataset.initial;
            this.sending = true;
            this.scheduleLatestScroll(true);
            try {
                await request();
            } finally {
                this.sending = false;
                this.scheduleLatestScroll();
            }
        },
    }"
    x-on:livewire:navigated.document="syncPageContext()"
    x-on:keydown.escape.stop="if (open) closeChat()"
    x-on:filament-ai-assistant-executed="syncPageContext(); if (listContext?.resource === $event.detail.resource) Livewire.find(listContext.component)?.$refresh()"
    x-on:filament-ai-assistant-response="scheduleLatestScroll($event.detail.resetScroll === true)"
>
    <section
        id="fia-chat-{{ $this->getId() }}"
        class="fia-popover"
        role="dialog"
        aria-labelledby="fia-title-{{ $this->getId() }}"
        tabindex="-1"
        x-ref="dialog"
        x-show="open"
        x-transition:enter="fia-transition"
        x-transition:enter-start="fia-transition-offset"
        x-transition:leave="fia-transition"
        x-transition:leave-end="fia-transition-offset"
        x-cloak
    >
        <header class="fia-header">
            <div class="fia-brand">
                <span class="fia-brand-mark" aria-hidden="true">
                    <x-filament::icon icon="heroicon-o-sparkles" class="fia-icon" />
                </span>
                <div>
                    <h2 id="fia-title-{{ $this->getId() }}">{{ __('filament-ai-assistant::assistant.title') }}</h2>
                    <p dir="auto" @if ($conversationTitle) title="{{ $conversationTitle }}" @endif>{{ $conversationTitle ?? __('filament-ai-assistant::assistant.subtitle') }}</p>
                </div>
            </div>

            <div class="fia-tools">
                <button type="button" class="fia-tool" x-on:click="$dispatch('fia-stop-dictation')" wire:click="clearChat" wire:loading.attr="disabled" x-bind:disabled="sending"
                    title="{{ __('filament-ai-assistant::assistant.conversations.new') }}" aria-label="{{ __('filament-ai-assistant::assistant.conversations.new') }}">
                    <x-filament::icon icon="heroicon-o-pencil-square" class="fia-icon" aria-hidden="true" />
                </button>
                <button type="button" class="fia-tool" wire:click="toggleHistory" wire:loading.attr="disabled" x-bind:disabled="sending"
                    aria-expanded="{{ $showHistory ? 'true' : 'false' }}" aria-controls="fia-history-{{ $this->getId() }}"
                    title="{{ __('filament-ai-assistant::assistant.conversations.history') }}" aria-label="{{ __('filament-ai-assistant::assistant.conversations.history') }}">
                    <x-filament::icon icon="heroicon-o-clock" class="fia-icon" aria-hidden="true" />
                </button>

                <button type="button" class="fia-tool" x-on:click="closeChat()" aria-label="{{ __('filament-ai-assistant::assistant.close') }}">
                    <x-filament::icon icon="heroicon-m-x-mark" class="fia-icon" aria-hidden="true" />
                </button>
            </div>
        </header>

        @if ($showHistory)
            <div id="fia-history-{{ $this->getId() }}" class="fia-history" wire:key="fia-history-pane">
                <div class="fia-history-header">
                    <h3>{{ __('filament-ai-assistant::assistant.conversations.history') }}</h3>
                    <button type="button" class="fia-record-toggle" wire:click="toggleHistory" wire:loading.attr="disabled">
                        {{ __('filament-ai-assistant::assistant.conversations.back') }}
                    </button>
                </div>
                @forelse ($conversations as $conversation)
                    <div @class(['fia-history-item', 'fia-history-active' => $conversationId === $conversation['id']])
                         wire:key="fia-conversation-{{ $conversation['id'] }}">
                        <button type="button" class="fia-history-open" x-on:click="$dispatch('fia-stop-dictation')" wire:click="openConversation('{{ $conversation['id'] }}')"
                            wire:loading.attr="disabled" @if ($conversationId === $conversation['id']) aria-current="true" @endif>
                            <span dir="auto">{{ $conversation['title'] }}</span>
                            <small>{{ \Illuminate\Support\Carbon::parse($conversation['updated_at'])->locale(app()->getLocale())->diffForHumans() }}</small>
                        </button>
                        <button type="button" class="fia-tool fia-history-delete" x-on:click="$dispatch('fia-stop-dictation')" wire:click="deleteConversation('{{ $conversation['id'] }}')"
                            wire:confirm="{{ __('filament-ai-assistant::assistant.conversations.confirm_delete') }}" wire:loading.attr="disabled"
                            title="{{ __('filament-ai-assistant::assistant.conversations.delete') }}"
                            aria-label="{{ __('filament-ai-assistant::assistant.conversations.delete_named', ['title' => $conversation['title']]) }}">
                            <x-filament::icon icon="heroicon-o-trash" class="fia-icon" aria-hidden="true" />
                        </button>
                    </div>
                @empty
                    <p class="fia-history-empty">{{ __('filament-ai-assistant::assistant.conversations.empty') }}</p>
                @endforelse

                @if ($hasMoreConversations)
                    <button type="button" class="fia-record-toggle fia-history-more" wire:click="loadMoreConversations" wire:loading.attr="disabled">
                        {{ __('filament-ai-assistant::assistant.conversations.more') }}
                    </button>
                @endif
            </div>
        @endif

        <div @class(['fia-chat-body', 'fia-chat-hidden' => $showHistory]) @if ($showHistory) inert @endif>
        <div class="fia-record-context" x-show="recordContext" x-cloak>
            <x-filament::icon icon="heroicon-o-document-text" class="fia-icon" aria-hidden="true" />
            <div class="fia-record-details" aria-live="polite">
                <small>{{ __('filament-ai-assistant::assistant.current_record') }}</small>
                <span x-show="includeRecord" x-text="recordContext ? recordContext.resource + ' · ' + recordContext.label : ''" dir="auto"></span>
                <span x-show="!includeRecord">{{ __('filament-ai-assistant::assistant.record_not_attached') }}</span>
            </div>
            <button type="button" class="fia-record-toggle" x-on:click="includeRecord = !includeRecord"
                x-text="includeRecord ? @js(__('filament-ai-assistant::assistant.detach_record')) : @js(__('filament-ai-assistant::assistant.attach_record'))"></button>
        </div>

        <div class="fia-record-context" x-show="listContext" x-cloak>
            <x-filament::icon icon="heroicon-o-list-bullet" class="fia-icon" aria-hidden="true" />
            <div class="fia-record-details" aria-live="polite">
                <small>{{ __('filament-ai-assistant::assistant.current_list') }}</small>
                <span x-text="listContext?.label ?? ''" dir="auto"></span>
            </div>
        </div>

        <div class="fia-selection" x-show="selectedCount() > 0" x-cloak aria-live="polite">
            <x-filament::icon icon="heroicon-o-check-circle" class="fia-icon" aria-hidden="true" />
            <span x-text="@js(__('filament-ai-assistant::assistant.actions.selected_rows')).replace(':count', selectedCount())"></span>
        </div>

        <div class="fia-thread" x-ref="thread" x-on:scroll.passive="trackScroll()">
            <div class="fia-thread-content" x-ref="threadContent" wire:key="fia-thread-content">
            @if ($hasOlderMessages)
                <button type="button" class="fia-record-toggle fia-history-more" x-on:click="showOlderMessages()"
                    x-bind:disabled="sending" wire:loading.attr="disabled">
                    {{ __('filament-ai-assistant::assistant.conversations.older') }}
                </button>
            @endif

            @if (count($history))
                <div class="fia-messages" role="log" aria-live="polite">
                    @foreach ($messages as $entry)
                        @php($isUser = $entry['role'] === 'user')
                        <article @class(['fia-message', 'fia-message-user' => $isUser])>
                            @unless ($isUser)
                                <span class="fia-message-mark" aria-hidden="true">
                                    <x-filament::icon icon="heroicon-o-sparkles" class="fia-icon" />
                                </span>
                            @endunless
                            <div class="fia-message-body">
                                <p class="fia-message-author">{{ __('filament-ai-assistant::assistant.'.($isUser ? 'you' : 'title')) }}</p>
                                <div @class(['fia-bubble', 'fia-bubble-reply' => ! $isUser]) dir="auto">{{ $entry['text'] }}</div>
                            </div>
                        </article>
                    @endforeach
                </div>
            @else
                <div class="fia-empty" x-show="!sending">
                    <div class="fia-welcome-mark" aria-hidden="true">
                        <x-filament::icon icon="heroicon-o-sparkles" class="fia-icon" />
                    </div>
                    <div class="fia-welcome-copy">
                        <h3>{{ __('filament-ai-assistant::assistant.welcome') }}</h3>
                        <p>{{ __('filament-ai-assistant::assistant.intro') }}</p>
                    </div>
                    @if ($quickPrompts !== [])
                        <div class="fia-prompts">
                            @foreach ($quickPrompts as $quickPrompt)
                                <button type="button" class="fia-prompt"
                                    @if ($quickPrompt['requiresRecord'] ?? false) x-show="recordContext && includeRecord" x-cloak @endif
                                    x-on:click="usePrompt(@js($quickPrompt['prompt']))">
                                    <x-filament::icon :icon="$quickPrompt['icon'] ?? 'heroicon-o-chat-bubble-left-right'" class="fia-icon" aria-hidden="true" />
                                    <span>{{ $quickPrompt['label'] }}</span>
                                    <x-filament::icon icon="heroicon-o-arrow-up-right" class="fia-icon fia-directional" aria-hidden="true" />
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endif

            @if ($recordChoice)
                <div class="fia-draft" wire:key="fia-choice-{{ $recordChoice['id'] }}" role="group"
                    aria-labelledby="fia-choice-title-{{ $this->getId() }}">
                    <div class="fia-draft-heading">
                        <span class="fia-draft-mark" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-magnifying-glass" class="fia-icon" />
                        </span>
                        <div>
                            <h3 id="fia-choice-title-{{ $this->getId() }}">{{ __('filament-ai-assistant::assistant.choice.title') }}</h3>
                        </div>
                    </div>
                    <div class="fia-choices">
                        @foreach ($recordChoice['candidates'] as $candidate)
                            <button type="button" class="fia-prompt" data-choice="{{ $recordChoice['id'] }}" data-record="{{ $candidate['id'] }}"
                                x-on:click="runMessageRequest(() => $wire.chooseRecord($el.dataset.choice, $el.dataset.record))"
                                x-bind:disabled="sending" wire:loading.attr="disabled">
                                <span dir="auto">{{ $candidate['label'] }}</span>
                                <small dir="ltr">#{{ $candidate['id'] }}</small>
                            </button>
                        @endforeach
                    </div>
                    <button type="button" class="fia-record-toggle" data-choice="{{ $recordChoice['id'] }}"
                        x-on:click="$wire.cancelRecordChoice($el.dataset.choice)" wire:loading.attr="disabled">
                        {{ __('filament-ai-assistant::assistant.choice.cancel') }}
                    </button>
                </div>
            @endif

            @if ($actionChoice)
                <div class="fia-draft" wire:key="fia-action-choice-{{ $actionChoice['id'] }}" role="group"
                    aria-labelledby="fia-action-choice-title-{{ $this->getId() }}">
                    <div class="fia-draft-heading">
                        <span class="fia-draft-mark" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-question-mark-circle" class="fia-icon" />
                        </span>
                        <div>
                            <h3 id="fia-action-choice-title-{{ $this->getId() }}">{{ __('filament-ai-assistant::assistant.choice.action_title') }}</h3>
                            @if ($actionChoice['record_ids'] !== [])
                                <p>{{ __('filament-ai-assistant::assistant.actions.selected_rows', ['count' => count($actionChoice['record_ids'])]) }}</p>
                            @endif
                        </div>
                    </div>
                    <div class="fia-choices">
                        @foreach ($actionChoice['options'] as $option)
                            <button type="button" class="fia-prompt" data-choice="{{ $actionChoice['id'] }}" data-operation="{{ $option['id'] }}"
                                x-on:click="runMessageRequest(() => $wire.chooseAction($el.dataset.choice, $el.dataset.operation))"
                                x-bind:disabled="sending" wire:loading.attr="disabled">
                                <span dir="auto">{{ $option['label'] }}</span>
                            </button>
                        @endforeach
                    </div>
                    <button type="button" class="fia-record-toggle" data-choice="{{ $actionChoice['id'] }}"
                        x-on:click="$wire.cancelActionChoice($el.dataset.choice)" wire:loading.attr="disabled">
                        {{ __('filament-ai-assistant::assistant.choice.cancel') }}
                    </button>
                </div>
            @endif

            @if ($draft)
                @php($isAction = ($draft['kind'] ?? null) === 'action')
                <div class="fia-draft" x-data="{ choosingFiles: false, hasFiles: false }"
                    x-on:fia-attachment-toggle="choosingFiles = $event.detail"
                    x-on:fia-attachment-selection="hasFiles = $event.detail">
                    <div class="fia-draft-heading">
                        <span class="fia-draft-mark" aria-hidden="true">
                            <x-filament::icon icon="heroicon-o-document-text" class="fia-icon" />
                        </span>
                        <div>
                            <p>{{ __('filament-ai-assistant::assistant.draft_status') }}</p>
                            <h3>
                                @if ($isAction)
                                    {{ $draft['action_label'] ?? __('filament-ai-assistant::assistant.actions.'.$draft['operation']) }}
                                    · {{ $draft['records'] === [] ? $draft['label'] : __('filament-ai-assistant::assistant.actions.selection', ['count' => count($draft['records']), 'resource' => $draft['label']]) }}
                                @else
                                    {{ __('filament-ai-assistant::assistant.draft_for', ['resource' => $draft['label']]) }}
                                @endif
                            </h3>
                        </div>
                    </div>
                    @if ($isAction)
                        <ul class="fia-action-records">
                            @foreach ($draft['records'] as $record)
                                <li><span dir="auto">{{ $record['label'] }}</span><small dir="ltr">#{{ $record['id'] }}</small></li>
                            @endforeach
                        </ul>
                        @if ($draft['warning'])
                            <p class="fia-action-warning">{{ $draft['warning'] }}</p>
                        @endif
                    @else
                        @if (isset($draft['numeric_review']))
                            <p class="fia-action-warning" dir="auto">{{ $draft['numeric_review']['title'] }}</p>
                            <dl class="fia-changes">
                                @foreach ($draft['numeric_review']['fields'] as $field)
                                    <div class="fia-change">
                                        <dt>{{ $field['label'] }}</dt>
                                        <dd><span dir="auto">{{ $field['value'] }}</span></dd>
                                    </div>
                                @endforeach
                            </dl>
                        @endif
                        <dl class="fia-changes">
                            @foreach ($draft['fields'] as $field)
                                <div class="fia-change">
                                    <dt>{{ $field['label'] }}</dt>
                                    <dd><small>{{ __('filament-ai-assistant::assistant.before') }}</small><span dir="auto">{{ $field['current'] }}</span></dd>
                                    <dd class="fia-change-proposed"><small>{{ __('filament-ai-assistant::assistant.after') }}</small><span dir="auto">{{ $field['proposed'] }}</span></dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif
                    @if (!empty($draft['upload_fields']))
                        @livewire('filament-ai-assistant.attachment-tray', ['draftId' => $draft['id'], 'reviewUrl' => $draft['url']], key('attachment-tray-'.$draft['id']))
                    @endif
                    @if (isset($draft['chat_action']))
                        <p class="fia-action-warning">{{ $draft['chat_action']['effect'] }}</p>
                        <button type="button" class="fia-review" wire:loading.attr="disabled" x-on:click="$dispatch('fia-stop-dictation')"
                            wire:click="confirmChatAction('{{ $draft['id'] }}', {{ $draft['chat_action']['destructive'] ? 'true' : 'false' }})">
                            {{ __('filament-ai-assistant::assistant.'.($draft['chat_action']['destructive'] ? 'confirm_delete' : 'confirm_action')) }}
                        </button>
                        <a class="fia-review" href="{{ $draft['url'] }}">{{ __('filament-ai-assistant::assistant.actions.review') }}</a>
                    @elseif (isset($draft['confirmed_input']))
                        <p>{{ __('filament-ai-assistant::assistant.confirm_'.$draft['operation'], ['resource' => $draft['label'], 'id' => $draft['record_id']]) }}</p>
                        @unless (isset($draft['numeric_review']))
                            <pre dir="auto">{{ json_encode($draft['confirmed_input'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}</pre>
                        @endunless
                        <button type="button" class="fia-review" x-show="!choosingFiles && !hasFiles" wire:loading.attr="disabled" x-on:click="$dispatch('fia-stop-dictation')" wire:click="confirmSave('{{ $draft['id'] }}')">
                            {{ __('filament-ai-assistant::assistant.confirm_save') }}
                        </button>
                        @if (empty($draft['upload_fields']))
                            <a class="fia-review" href="{{ $draft['url'] }}">{{ __('filament-ai-assistant::assistant.review') }}</a>
                        @endif
                    @elseif (empty($draft['upload_fields']))
                    <a class="fia-review" href="{{ $draft['url'] }}">
                        {{ __('filament-ai-assistant::assistant.'.($isAction ? 'actions.review' : 'review')) }}
                        <x-filament::icon icon="heroicon-o-arrow-up-right" class="fia-icon fia-directional" aria-hidden="true" />
                    </a>
                    @endif
                </div>
            @endif

            <div class="fia-thinking" role="status" aria-atomic="true" x-show="sending" x-cloak>
                <span class="fia-dots" aria-hidden="true"><i></i><i></i><i></i></span>
                <span @if ($liveProgressEnabled) wire:stream="fia-progress" @endif
                    x-ref="progress" data-initial="{{ __('filament-ai-assistant::assistant.working') }}">
                    {{ __('filament-ai-assistant::assistant.working') }}
                </span>
            </div>
            </div>
        </div>

        <form class="fia-compose" x-on:submit.prevent="submitMessage()"
            @if (config('filament-ai-assistant.browser_dictation'))
                x-data="filamentAssistantDictation(@js(config('filament-ai-assistant.browser_dictation_locale', 'ar-YE')))"
                x-on:fia-stop-dictation.window="cancel()" x-on:livewire:navigating.document="cancel()" x-on:pagehide.window="cancel()"
            @endif
        >
            <div class="fia-input">
                <div class="fia-message-field"
                    @if (config('filament-ai-assistant.browser_dictation'))
                        x-bind:class="{ 'fia-show-transcript': Boolean(interim) }"
                        x-on:scroll.capture="if (interim && $event.target === $refs.message) $refs.transcript.scrollTop = $refs.message.scrollTop"
                    @endif
                >
                    <label class="fia-sr-only" for="fia-message-{{ $this->getId() }}">{{ __('filament-ai-assistant::assistant.message') }}</label>
                    <textarea id="fia-message-{{ $this->getId() }}" x-ref="message" wire:model="message"
                        wire:loading.attr="readonly" wire:target="send, answerActionChoice, chooseAction" rows="2" maxlength="2000" dir="auto"
                        @disabled($recordChoice !== null)
                        placeholder="{{ __('filament-ai-assistant::assistant.'.($actionChoice ? 'choice.action_placeholder' : 'placeholder')) }}" @error('message') aria-invalid="true" aria-describedby="fia-error-{{ $this->getId() }}" @enderror></textarea>
                    @if (config('filament-ai-assistant.browser_dictation'))
                        <div class="fia-transcript-mirror" x-ref="transcript" dir="auto" aria-hidden="true"
                            x-show="interim" x-cloak x-text="displayText($wire.message)"
                            x-effect="if (interim) $nextTick(() => {
                                const input = $refs.message;
                                $el.scrollTop = document.activeElement === input && input.selectionStart < input.value.length
                                    ? input.scrollTop : $el.scrollHeight;
                            })"></div>
                    @endif
                </div>
                @if (config('filament-ai-assistant.browser_dictation'))
                    @include('filament-ai-assistant::dictation')
                @endif
                <button type="submit" class="fia-send" wire:loading.attr="disabled"
                    x-bind:disabled="sending || Boolean($wire.recordChoice)" @disabled($recordChoice !== null)
                    title="{{ __('filament-ai-assistant::assistant.send') }}" aria-label="{{ __('filament-ai-assistant::assistant.send') }}">
                    <x-filament::icon icon="heroicon-o-arrow-up" class="fia-icon" aria-hidden="true" />
                </button>
            </div>
            @if (config('filament-ai-assistant.browser_dictation'))
                <div class="fia-dictation-disclosure" x-show="disclosing" x-cloak
                    id="fia-dictation-note-{{ $this->getId() }}"
                    x-on:keydown.escape.stop.prevent="dismissDisclosure(); $nextTick(() => $refs.dictationMic.focus())">
                    <span>{{ __('filament-ai-assistant::assistant.dictation.notice') }}</span>
                    <button type="button" x-ref="dictationContinue"
                        x-on:click="acceptDisclosure(); $nextTick(() => $refs.dictationMic.focus())">
                        {{ __('filament-ai-assistant::assistant.dictation.continue') }}
                    </button>
                </div>
                <p class="fia-dictation-feedback" role="status" aria-live="polite"
                    x-text="(@js(__('filament-ai-assistant::assistant.dictation')))[status] || ''"></p>
            @endif
            @if ($errors->has('message'))
                <div id="fia-error-{{ $this->getId() }}" role="alert" class="fia-error">
                    @foreach ($errors->get('message') as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif
            @if ($budgetNotice && ! $errors->has('message'))
                <p class="fia-action-warning" role="status">{{ $budgetNotice }}</p>
            @endif
            <p class="fia-review-note">
                <x-filament::icon icon="heroicon-o-shield-check" class="fia-icon" aria-hidden="true" />
                <span>{{ __('filament-ai-assistant::assistant.review_note') }}</span>
            </p>
        </form>
        </div>
    </section>

    <button
        type="button"
        class="fia-launcher"
        x-ref="launcher"
        x-on:click="open ? closeChat() : showChat()"
        aria-label="{{ __('filament-ai-assistant::assistant.open') }}"
        title="{{ __('filament-ai-assistant::assistant.open') }}"
        x-bind:aria-label="open ? @js(__('filament-ai-assistant::assistant.close')) : @js(__('filament-ai-assistant::assistant.open'))"
        x-bind:title="open ? @js(__('filament-ai-assistant::assistant.close')) : @js(__('filament-ai-assistant::assistant.open'))"
        aria-expanded="false"
        x-bind:aria-expanded="open.toString()"
        aria-controls="fia-chat-{{ $this->getId() }}"
    >
        <x-filament::icon icon="heroicon-o-sparkles" class="fia-icon" x-show="!open" aria-hidden="true" />
        <x-filament::icon icon="heroicon-m-x-mark" class="fia-icon" x-show="open" x-cloak aria-hidden="true" />
    </button>
</div>
