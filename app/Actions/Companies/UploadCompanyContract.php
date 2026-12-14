<?php

namespace App\Actions\Companies;

use App\Models\CompanyContract;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UploadCompanyContract
{
    /**
     * Make the file the rental company's contract, which renters read and agree to
     * at checkout. Any earlier contract is retired, not deleted: renters who agreed
     * to it can still open the copy they signed against.
     *
     * @throws ValidationException
     */
    public function handle(User $company, UploadedFile $file): CompanyContract
    {
        if (! $company->isVerifiedCompany()) {
            throw ValidationException::withMessages(['contractFile' => __('Only verified rental companies can upload a contract.')]);
        }

        $contract = DB::transaction(function () use ($company, $file): CompanyContract {
            $company->contracts()->current()->update(['retired_at' => now()]);

            return $company->contracts()->create([
                'path' => $file->store('company-contracts/'.$company->id, CompanyContract::DISK),
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'mime_type' => (string) $file->getMimeType(),
                'size' => (int) $file->getSize(),
            ]);
        });

        ActivityLogger::record('company.contract_uploaded', __(':company uploaded its rental contract.', ['company' => $company->displayName()]), $contract, ['file' => $contract->original_name], $company);

        $company->unsetRelation('currentContract');

        return $contract;
    }
}
