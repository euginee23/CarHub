<?php

namespace App\Http\Controllers;

use App\Models\VerificationDocument;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    /**
     * Stream a privately stored verification document to an authorized viewer:
     * the front of an ID (or the passport's photo page), a selfie, or a company paper.
     */
    public function show(VerificationDocument $document): StreamedResponse
    {
        Gate::authorize('view', $document);

        return $this->stream($document->path, $document->original_name);
    }

    /**
     * Stream the back of a card ID, to the same viewers as its front.
     */
    public function back(VerificationDocument $document): StreamedResponse
    {
        Gate::authorize('view', $document);

        abort_unless($document->hasBack(), 404);

        return $this->stream((string) $document->back_path, $document->back_original_name);
    }

    /**
     * Send one stored file, never cached by shared caches.
     */
    protected function stream(string $path, ?string $name): StreamedResponse
    {
        $disk = Storage::disk(VerificationDocument::DISK);

        abort_unless($disk->exists($path), 404);

        return $disk->response($path, $name, [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
