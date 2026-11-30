<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Resources\Pages\Page;
use Illuminate\Database\Eloquent\Model;

interface ConfirmedActionIntegration
{
    /** Return the user-facing consequence from the native domain workflow, or null to require native review. No writes. */
    public function preview(Page $page, Model $record): ?string;

    /** Execute the same authorized domain workflow as the native action. Throw on failure. */
    public function execute(Page $page, Model $record): void;
}
