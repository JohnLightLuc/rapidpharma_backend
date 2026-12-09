<?php

namespace App\Console\Commands;

use App\Services\ClientDataService;
use Illuminate\Console\Command;

class BuildDataExports extends Command
{
    protected $signature = 'data:exports';

    protected $description = 'Prépare les exports de données demandés par les patients et supprime ceux arrivés à échéance';

    public function handle(ClientDataService $data): void
    {
        $data->buildPending();
        $data->pruneExpired();
    }
}
