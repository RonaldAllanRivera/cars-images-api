<?php

namespace App\Filament\Resources\SearchQueryResource\Pages;

use App\Filament\Resources\SearchQueryResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListSearchQueries extends ListRecords
{
    protected static string $resource = SearchQueryResource::class;

    /**
     * Cached per request: the header action asks for this to decide whether
     * to show itself, to label itself, and once more to queue the queries.
     *
     * @var array<int, int>|null
     */
    private ?array $runnableIdsCache = null;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('runAllPending')
                ->label(fn (): string => 'Run all pending in background ('.count($this->runnableSearchIds()).')')
                ->icon('heroicon-o-play')
                ->color('primary')
                ->visible(fn (): bool => $this->runnableSearchIds() !== [])
                ->requiresConfirmation()
                ->modalHeading('Run every pending search')
                ->modalDescription(fn (): string => count($this->runnableSearchIds())
                    .' queries match the current filters and have not run yet. '
                    .'The server runs them in the background; you can close this tab.')
                ->modalSubmitActionLabel('Run them')
                ->action(function (): void {
                    SearchQueryResource::queueInBackground($this->runnableSearchIds());
                    $this->runnableIdsCache = null;
                }),
        ];
    }

    /**
     * Every search the current filters select that still has work to do.
     *
     * Filter-scoped rather than table-wide so "CSV Import: 100.csv" plus this
     * button means "finish that import", not "run everything in the database".
     *
     * @return array<int, int>
     */
    public function runnableSearchIds(): array
    {
        return $this->runnableIdsCache ??= $this->getFilteredTableQuery()
            ?->whereIn('status', ['pending', 'failed'])
            ->reorder('id')
            ->pluck('id')
            ->all() ?? [];
    }
}
