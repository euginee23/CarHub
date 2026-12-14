<?php

namespace App\Http\Controllers;

use App\Models\CompanyContract;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyContractController extends Controller
{
    /**
     * Stream a rental company's contract to someone allowed to read it, inline so
     * it opens in the browser.
     */
    public function show(CompanyContract $companyContract): StreamedResponse
    {
        Gate::authorize('view', $companyContract);

        $disk = Storage::disk(CompanyContract::DISK);

        abort_unless($disk->exists($companyContract->path), 404);

        return $disk->response($companyContract->path, $companyContract->original_name, [
            'Content-Type' => $companyContract->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
