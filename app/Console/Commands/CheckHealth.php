<?php

namespace App\Console\Commands;

use App\Services\SystemStatus;
use App\Support\AdminAlert;
use Illuminate\Console\Command;

class CheckHealth extends Command
{
    protected $signature = 'app:check-health {--mail : Also e-mail the problems to ADMIN_CRASH_EMAILS}';

    protected $description = 'Reports missing backups, a stuck queue, failed jobs and incomplete settings';

    public function handle(SystemStatus $status): int
    {
        $problems = $status->problems();

        if ($problems === []) {
            $this->info('Vše je v pořádku.');

            return self::SUCCESS;
        }

        array_map($this->warn(...), $problems);

        if ($this->option('mail')) {
            AdminAlert::send('Systém potřebuje pozornost', $problems, skipQueue: true);
        }

        return self::FAILURE;
    }
}
