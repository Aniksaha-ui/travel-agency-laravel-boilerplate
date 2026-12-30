<?php

namespace App\Console\Commands;

use App\Repository\Services\Trip\TripDraftService;
use Illuminate\Console\Command;

class GenerateTripDrafts extends Command
{
    protected $signature = 'trips:generate-drafts';

    protected $description = 'Draft a trip for every route that sold before and has nothing planned, for an admin to approve';

    public function handle(TripDraftService $tripDraftService)
    {
        $this->info($tripDraftService->generate() . ' trip drafts created');

        return 0;
    }
}
