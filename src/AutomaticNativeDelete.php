<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\Page;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use ReflectionFunction;
use ReflectionProperty;

final class AutomaticNativeDelete
{
    public function preview(DeleteAction $action, Model $record): ?string
    {
        if ($action::class !== DeleteAction::class || ! $action->isConfirmationRequired()
            || $action->hasModalContent() || $action->hasModalContentFooter()) {
            return null;
        }

        $handler = $action->getActionFunction();
        if ($handler === null || (new ReflectionFunction($handler))->getClosureScopeClass()?->getName() !== DeleteAction::class) {
            return null;
        }

        foreach (['using', 'mountUsing', 'before', 'after', 'beforeFormFilled', 'afterFormFilled', 'beforeFormValidated', 'afterFormValidated', 'modalDescription', 'modalSubmitAction', 'modalFooterActions'] as $property) {
            if (! property_exists($action, $property) || (new ReflectionProperty($action, $property))->getValue($action) !== null) {
                return null;
            }
        }

        if (! property_exists($action, 'extraModalFooterActions')
            || (new ReflectionProperty($action, 'extraModalFooterActions'))->getValue($action) !== []) {
            return null;
        }

        if (! property_exists($action, 'modalHeading')) {
            return null;
        }
        $heading = (new ReflectionProperty($action, 'modalHeading'))->getValue($action);
        if (! $heading instanceof \Closure || (new ReflectionFunction($heading))->getClosureScopeClass()?->getName() !== DeleteAction::class) {
            return null;
        }

        return __(in_array(SoftDeletes::class, class_uses_recursive($record), true)
            ? 'filament-ai-assistant::assistant.direct_soft_delete'
            : 'filament-ai-assistant::assistant.direct_permanent_delete');
    }

    /** @param array<string, mixed> $context */
    public function execute(Page $page, DeleteAction $action, Model $record, array $context): void
    {
        abort_unless($page->mountedActions === [], 409);
        $page->mountAction($action->getName(), context: ['mountedFromUrl' => true, ...$context]);
        $mounted = $page->getMountedAction();

        // A modal-less mount must not run, and a substituted action must not receive the confirmation.
        abort_unless($mounted === $action && $mounted->getRecord()?->is($record)
            && $mounted->isAuthorized() && $page::getResource()::canDelete($record)
            && $page->mountedActionShouldOpenModal($mounted) && ! $page->mountedActionHasSchema($mounted), 409);
        $page->callMountedAction();
    }
}
