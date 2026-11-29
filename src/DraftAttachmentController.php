<?php

namespace Alareqi\FilamentAiAssistant;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DraftAttachmentController
{
    public function discard(Request $request, DraftStore $drafts): RedirectResponse
    {
        $drafts->cancelAttachments($request->route('draft'));

        return redirect()->to(\Filament\Facades\Filament::getCurrentPanel()->getUrl(\Filament\Facades\Filament::getTenant()));
    }

    public function __invoke(Request $request, DraftStore $drafts): RedirectResponse
    {
        $uploads = $request->file('attachments', []);
        abort_unless(is_array($uploads), 422);
        try {
            return redirect()->to($drafts->attach($request->route('draft'), $uploads));
        } catch (\Illuminate\Validation\ValidationException $error) {
            throw \Illuminate\Validation\ValidationException::withMessages(['attachments' => $error->validator->errors()->first()]);
        }
    }
}
