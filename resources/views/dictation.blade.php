<div x-data="filamentAssistantDictation()" x-on:fia-stop-dictation.window="cancel()"
    x-on:livewire:navigating.document="cancel()" x-on:pagehide.window="cancel()">
    <p class="fia-review-note" id="fia-dictation-note-{{ $this->getId() }}" x-show="supported">
        {{ __('filament-ai-assistant::assistant.dictation.notice') }}
    </p>
    <div x-show="supported" x-cloak>
        <label>
            {{ __('filament-ai-assistant::assistant.dictation.locale') }}
            <select x-model="language" x-bind:disabled="listening">
                <option value="ar-YE">{{ __('filament-ai-assistant::assistant.dictation.yemen') }}</option>
                <option value="ar-SA">{{ __('filament-ai-assistant::assistant.dictation.saudi') }}</option>
            </select>
        </label>
        <button type="button" x-on:click="toggle()" x-bind:disabled="sending || stopping || Boolean($wire.recordChoice)"
            aria-describedby="fia-dictation-note-{{ $this->getId() }}" x-bind:aria-pressed="listening.toString()">
            <x-filament::icon icon="heroicon-o-microphone" class="fia-icon" aria-hidden="true" />
            <span x-show="!listening">{{ __('filament-ai-assistant::assistant.dictation.start') }}</span>
            <span x-show="listening" x-cloak>{{ __('filament-ai-assistant::assistant.dictation.stop') }}</span>
        </button>
    </div>
    <p x-show="!supported" x-cloak>{{ __('filament-ai-assistant::assistant.dictation.unsupported') }}</p>
    <p dir="auto" x-text="interim" x-show="interim" x-cloak></p>
    <p role="status" aria-live="polite" x-text="(@js(__('filament-ai-assistant::assistant.dictation')))[status] || ''"></p>
</div>
