<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Actions\Action;
use Filament\Actions\Events\ActionCalled;
use Filament\Actions\Events\ActionCalling;
use Filament\Resources\Events\RecordSaved;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Ai\Events\StepCompleted;
use Livewire\Component;
use Livewire\Livewire;
use Throwable;

final class FilamentAiAssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/filament-ai-assistant.php', 'filament-ai-assistant');
    }

    public function boot(): void
    {
        $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, function ($schedule): void {
            $schedule->call(fn () => app(DraftAttachments::class)->prune())->hourly()->name('assistant:prune-draft-attachments');
        });
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'filament-ai-assistant');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'filament-ai-assistant');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        Livewire::component('filament-ai-assistant.attachment-tray', AttachmentTray::class);
        Livewire::component('filament-ai-assistant.chat', AssistantChat::class);
        $this->publishes([
            __DIR__.'/../config/filament-ai-assistant.php' => config_path('filament-ai-assistant.php'),
        ], 'filament-ai-assistant-config');

        FilamentAsset::register([
            Js::make('attachment-tray', __DIR__.'/../resources/js/attachment-tray.js'),
            Js::make('dictation', __DIR__.'/../resources/js/dictation.js'),
            Css::make('chat', __DIR__.'/../resources/css/chat.css'),
        ], 'alareqi/filament-ai-assistant');

        Event::listen(StepCompleted::class, static function (StepCompleted $event): void {
            if ($event->agent instanceof AssistantAgent) {
                $event->agent->recordStepTokens($event->response->usage->totalTokens());
            }
        });
        Event::listen(ActionCalling::class, static fn (Action $action) => app(ActionProposalStore::class)->claimConfirmation($action));
        Event::listen(ActionCalled::class, static fn (Action $action) => app(AssistantActivityRecorder::class)->actionReturned($action));
        Event::listen(RecordSaved::class, static fn (Model $record, array $data, Page $page) => app(AssistantActivityRecorder::class)->rememberSavedRecord($page, $record));

        Livewire::listen('exception', static function (Component $component, Throwable $exception): void {
            if ($component instanceof Page) {
                app(AssistantActivityRecorder::class)->failed($component, $exception);
            }
        });

        // The native resource page has mounted and authorized the record before rendering its form.
        Livewire::listen('hydrate', static function (Component $component, array $memo): void {
            if (isset($memo['assistantAttachmentDraft'])) {
                \Livewire\store($component)->set('assistantAttachmentDraft', $memo['assistantAttachmentDraft']);
            }
        });
        Livewire::listen('dehydrate', static function (Component $component, $context): void {
            $draft = \Livewire\store($component)->get('assistantAttachmentDraft');
            if ($draft !== null) {
                $context->addMemo('assistantAttachmentDraft', $draft);
            }
        });

        Livewire::listen('render', static function (Component $component): void {
            if (($component instanceof EditRecord || $component instanceof ViewRecord)
                && request()->isMethod('GET') && request()->routeIs($component::getRouteName())) {
                request()->attributes->set('filament-ai-assistant.current-record',
                    app(CurrentRecordContext::class)->issue($component::getResource(), $component->getRecord()));
            } elseif ($component instanceof ListRecords
                && request()->isMethod('GET') && request()->routeIs($component::getRouteName())) {
                $listContext = app(CurrentRecordContext::class)->issueList($component::getResource());
                request()->attributes->set('filament-ai-assistant.current-list',
                    $listContext === null ? null : [...$listContext, 'component' => $component->getId(),
                        'resource' => $component::getResource()::getSlug(\Filament\Facades\Filament::getCurrentPanel())]);
            }

            $actionId = request()->query('assistantAction');
            if ($component instanceof Page
                && is_string($actionId) && Str::isUuid($actionId)) {
                app(ActionProposalStore::class)->open($component, $actionId);

                return;
            }

            if (! $component instanceof CreateRecord && ! $component instanceof EditRecord) {
                return;
            }

            $id = request()->query('assistantDraft');
            if (is_string($id) && Str::isUuid($id) && FilamentAiAssistantPlugin::current() !== null) {
                app(DraftStore::class)->load($component, $id);
            }
        });

        Livewire::listen('call', static function (Component $component, string $method, array $parameters): ?callable {
            if (($component instanceof CreateRecord || $component instanceof EditRecord)
                && $method === 'callSchemaComponentMethod' && ($parameters[1] ?? null) === 'getUploadedFiles'
                && is_string($parameters[0] ?? null) && ($id = \Livewire\store($component)->get('assistantAttachmentDraft'))) {
                // Keep Filament's result (including native path authorization) for every stored file.
                return static fn ($result) => is_array($result)
                    ? app(DraftStore::class)->reviewFileMetadata($component, $id, $parameters[0], $result)
                    : $result;
            }

            if ($component instanceof Page) {
                $proposals = app(ActionProposalStore::class);

                if (in_array($method, ['unmountAction', 'unmountTableBulkAction'], true)) {
                    return static function ($result) use ($component, $proposals) {
                        if (blank($component->mountedActions)) {
                            $proposals->cancel($component);
                        }

                        return $result;
                    };
                }

                if (in_array($method, ['callMountedAction', 'callMountedTableAction', 'callMountedTableBulkAction'], true)) {
                    $proposal = $proposals->beforeConfirm($component, $parameters);

                    return $proposal === null ? null : static function ($result) use ($component, $proposals, $proposal) {
                        $proposals->afterConfirm($component, $proposal);

                        return $result;
                    };
                }
            }

            if (! (($method === 'create' && $component instanceof CreateRecord)
                || (in_array($method, ['save', 'saveFormComponentOnly'], true) && $component instanceof EditRecord))) {
                return null;
            }

            $store = app(DraftStore::class);
            $review = $store->beforeSave($component);
            if ($review !== null) {
                $operation = $review['operation'];
                app(AssistantActivityRecorder::class)->watch(
                    $component,
                    $review['id'],
                    'draft:'.$operation,
                    __('filament-ai-assistant::activity.'.$operation),
                    $review['record'] === null ? [] : [$review['record']],
                );
            }

            return $review === null ? null : static function ($result) use ($store, $component, $review) {
                $store->afterSave($component, $review);

                return $result;
            };
        });
    }
}
