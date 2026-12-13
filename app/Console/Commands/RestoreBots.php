<?php

namespace App\Console\Commands;

use App\Services\RegenService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class RestoreBots extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'game:restore-bots';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fully heal every hurt bot, in hospital or not';

    /**
     * Execute the console command.
     */
    public function handle(RegenService $regenService): void
    {
        $healed = $regenService->restoreBots();

        $this->info("Restored {$healed} ".Str::plural('bot', $healed).'.');
    }
}
