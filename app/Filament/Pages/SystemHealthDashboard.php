<?php

namespace App\Filament\Pages;

use App\Services\SystemStatus;
use Filament\Pages\Page;

class SystemHealthDashboard extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-heart';

    protected static ?string $navigationLabel = 'Zdraví systému';

    protected static ?string $title = 'Zdraví systému';

    protected ?string $heading = 'Přehled zdraví systému';

    protected static string|\UnitEnum|null $navigationGroup = 'Správa';

    protected static ?int $navigationSort = 900;

    protected string $view = 'filament.pages.system-health-dashboard';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_super_admin;
    }

    protected function getViewData(): array
    {
        $status = app(SystemStatus::class);
        $ago = fn ($time, string $never) => $time?->diffForHumans() ?? $never;

        return [
            'problems' => $status->problems(),
            'errors' => $status->recentErrors(),
            'facts' => [
                'Poslední záloha databáze' => $ago($status->lastBackupAt(), 'žádná'),
                'Poslední běh plánovače' => $ago($status->schedulerLastRunAt(), 'zatím neběžel'),
                'Úlohy čekající ve frontě' => $status->pendingJobs(),
                'Selhané úlohy' => $status->failedJobs(),
                'Import plateb z Fio banky' => $status->fioIsConfigured()
                    ? 'naposledy v pořádku '.$ago($status->fioLastSuccessAt(), '– zatím ani jednou')
                    : 'vypnutý, platby zapisujte ručně',
                'Nespárované platby' => $status->unmatchedPayments(),
            ],
        ];
    }
}
