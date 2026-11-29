<button type="button" class="fia-mic" x-ref="dictationMic" x-cloak x-show="supported"
    x-on:click="toggle(); if (disclosing) $nextTick(() => $refs.dictationContinue.focus())"
    x-bind:disabled="sending || stopping || Boolean($wire.recordChoice)"
    x-bind:aria-label="listening ? @js(__('filament-ai-assistant::assistant.dictation.stop')) : @js(__('filament-ai-assistant::assistant.dictation.start'))"
    x-bind:title="listening ? @js(__('filament-ai-assistant::assistant.dictation.stop')) : @js(__('filament-ai-assistant::assistant.dictation.start'))"
    x-bind:aria-pressed="listening.toString()"
    x-bind:aria-expanded="disclosing.toString()" aria-controls="fia-dictation-note-{{ $this->getId() }}">
    <x-filament::icon icon="heroicon-o-microphone" class="fia-icon" x-show="!listening" aria-hidden="true" />
    <x-filament::icon icon="heroicon-o-stop" class="fia-icon" x-show="listening" x-cloak aria-hidden="true" />
</button>
