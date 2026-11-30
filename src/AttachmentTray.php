<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class AttachmentTray extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    #[Locked]
    public string $draftId;

    #[Locked]
    public string $reviewUrl;

    public array $files = [];

    public function mount(string $draftId, string $reviewUrl): void
    {
        $this->draftId = $draftId;
        $this->reviewUrl = $reviewUrl;
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        $fields = [];
        foreach (app(DraftStore::class)->trayDestinations($this->draftId) as $path => $destination) {
            $field = FileUpload::make($path)
                ->label($destination['label'].' ('.$destination['visibility'].')')
                ->multiple($destination['multiple'])
                ->reorderable($destination['multiple'])
                ->maxSize(min($destination['maxSize'] ?? 12288, 12288))
                ->maxFiles(min($destination['maxFiles'] ?? 10, 10))
                ->preventFilePathTampering()
                ->storeFiles(false)
                ->getUploadedFileUsing(fn () => null)
                ->extraAttributes(['data-assistant-upload' => $path]);
            if ($destination['accept'] !== '') {
                $field->acceptedFileTypes(explode(',', $destination['accept']));
            }
            $fields[] = $field;
        }

        return $schema->components($fields)->statePath('files');
    }

    public function render(): View
    {
        return view('filament-ai-assistant::attachment-tray');
    }
}
