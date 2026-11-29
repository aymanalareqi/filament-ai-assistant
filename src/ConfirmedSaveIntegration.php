<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;

interface ConfirmedSaveIntegration
{
    /** Return complete validated input for the host save workflow, or null to use the native page. Must be side-effect free. */
    public function preview(CreateRecord|EditRecord $page, array $patch): ?array;

    /** Run the same authorized domain save workflow used by the native page. Throw on failure. */
    public function save(CreateRecord|EditRecord $page, array $input): void;
}
