<?php

namespace Alareqi\FilamentAiAssistant;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DraftAttachmentController
{
    public function preview(Request $request, DraftStore $drafts): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $file = $drafts->previewFile($request->route('draft'), $request->route('field'), $request->route('token'));

        $type = $file->getMimeType();
        $image = DraftAttachments::isPreviewImage($type);

        return response()->stream(function () use ($file): void {
            $stream = $file->readStream();
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $image ? $type : 'application/octet-stream',
            'Content-Disposition' => $image ? 'inline' : 'attachment',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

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
