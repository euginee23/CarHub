<?php

namespace App\Actions\Companies;

use App\Models\User;
use App\Support\ActivityLogger;

class RemoveCompanyContract
{
    /**
     * Stop asking renters to agree to the rental company's own contract. The file
     * is kept (retired) for renters who already agreed to it.
     */
    public function handle(User $company): void
    {
        $contract = $company->currentContract;

        if ($contract === null) {
            return;
        }

        $contract->forceFill(['retired_at' => now()])->save();

        ActivityLogger::record('company.contract_removed', __(':company removed its rental contract.', ['company' => $company->displayName()]), $contract, [], $company);

        $company->unsetRelation('currentContract');
    }
}
