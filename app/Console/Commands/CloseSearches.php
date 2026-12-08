<?php

namespace App\Console\Commands;

use App\Models\Search;
use App\Services\SearchService;
use Illuminate\Console\Command;

class CloseSearches extends Command
{
    protected $signature = 'searches:close';

    protected $description = 'Clôt les recherches dont le délai est passé, recrédite celles sans réponse et supprime les ordonnances';

    public function handle(SearchService $searches): void
    {
        $searches->closeOverdue(Search::query());
        $searches->purgeLeftovers();
    }
}
