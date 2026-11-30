<form method="post" enctype="multipart/form-data" x-data="filamentAssistantAttachmentTray()"
    action="{{ \Filament\Facades\Filament::getCurrentPanel()->route('assistant-attachments', array_filter(['draft' => $draftId, 'tenant' => \Filament\Facades\Filament::getTenant()])) }}"
    x-on:submit="prepare($event)">
    @csrf
    {{ $this->form }}
    <button type="submit" class="fia-review">{{ __('filament-ai-assistant::assistant.review_files') }}</button>
    <p role="alert" x-show="invalid" x-cloak>{{ __('filament-ai-assistant::assistant.attachment_invalid') }}</p>
    @error('attachments') <p role="alert">{{ $message }}</p> @enderror
</form>
