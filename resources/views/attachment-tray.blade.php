<form method="post" enctype="multipart/form-data" x-data="filamentAssistantAttachmentTray()"
    action="{{ \Filament\Facades\Filament::getCurrentPanel()->route('assistant-attachments', array_filter(['draft' => $draftId, 'tenant' => \Filament\Facades\Filament::getTenant()])) }}"
    data-review-url="{{ $reviewUrl }}" x-on:submit="prepare($event)">
    @csrf
    <details x-on:toggle="$dispatch('fia-attachment-toggle', $el.open)">
        <summary>{{ __('filament-ai-assistant::assistant.attach_files') }}</summary>
        {{ $this->form }}
    </details>
    <button type="submit" class="fia-review" x-bind:disabled="notice !== ''">{{ __('filament-ai-assistant::assistant.review') }}</button>
    <p role="status" x-show="notice === 'pending'" x-cloak>{{ __('filament-ai-assistant::assistant.attachment_pending') }}</p>
    <p role="alert" x-show="notice === 'failed'" x-cloak>{{ __('filament-ai-assistant::assistant.attachment_failed') }}</p>
    @error('attachments') <p role="alert">{{ $message }}</p> @enderror
</form>
