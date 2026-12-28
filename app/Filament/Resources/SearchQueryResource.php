<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SearchQueryResource\Pages;
use App\Models\CarSearch;
use App\Models\CsvImport;
use App\Services\Runner\RunnerHealth;
use App\Services\Search\QueueSearchQueries;
use App\Support\DisplayTime;
use BackedEnum;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

class SearchQueryResource extends Resource
{
    protected static ?string $model = CarSearch::class;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-queue-list';

    protected static UnitEnum|string|null $navigationGroup = 'Cars';

    protected static ?string $navigationLabel = 'Search Queries';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'search-queries';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereNotNull('csv_import_id');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function table(Table $table): Table
    {
        return $table
            // Reports the background runner. The table's own poll refreshes it.
            ->header(function (RunnerHealth $health): ?View {
                $waiting = $health->waitingCount();
                $blocked = $health->isBlocked();

                return $waiting > 0 || $blocked
                    ? view('filament.bulk-run-progress', [
                        'waiting' => $waiting,
                        'lastRan' => DisplayTime::ago($health->lastRanAt()),
                        'retryingAt' => $blocked ? DisplayTime::moment($health->blockedUntil()) : null,
                    ])
                    : null;
            })
            ->poll('3s')
            ->columns([
                Tables\Columns\TextColumn::make('from_year')->label('Year')->sortable(),
                Tables\Columns\TextColumn::make('make')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('model')->searchable(),
                Tables\Columns\TextColumn::make('commons_category')
                    ->label('Commons category')
                    ->placeholder('none found')
                    ->toggleable()
                    ->tooltip('The Commons category this search read. Empty means no category could be resolved from the model string. Set, with zero images, means the category holds no photograph naming that year.'),
                Tables\Columns\TextColumn::make('csvImport.original_filename')->label('Source CSV')->limit(30),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->colors([
                        'gray' => 'pending',
                        'warning' => 'running',
                        'success' => 'completed',
                        'danger' => 'failed',
                    ]),
                Tables\Columns\TextColumn::make('images_count')
                    ->label('Images')
                    ->counts('images'),
            ])
            ->defaultSort('id', 'asc')
            ->filters([
                SelectFilter::make('csv_import_id')
                    ->label('CSV Import')
                    ->options(fn () => CsvImport::pluck('original_filename', 'id')->all()),
                SelectFilter::make('status')->options([
                    'pending' => 'Pending',
                    'running' => 'Running',
                    'completed' => 'Completed',
                    'failed' => 'Failed',
                ]),
                /*
                 * The question `status` cannot answer.
                 *
                 * A search that ran and found nothing is `completed`, exactly
                 * like one that found five images — so the rows a CSV import
                 * silently produced no pictures for were only findable by
                 * reading the Images column down every page. This filter is
                 * what the Results coverage panel links into.
                 */
                SelectFilter::make('coverage')
                    ->label('Coverage')
                    ->options([
                        'with_images' => 'Found images',
                        'no_images' => 'Ran, found nothing',
                        'not_run' => 'Not run yet',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'with_images' => $query->whereHas('images'),
                        'no_images' => $query->where('status', 'completed')->whereDoesntHave('images'),
                        'not_run' => $query->whereIn('status', ['pending', 'running']),
                        default => $query,
                    }),
            ])
            ->recordActions([
                Actions\Action::make('run')
                    ->label('Run in background')
                    ->icon('heroicon-o-play')
                    ->color('primary')
                    ->visible(fn (CarSearch $record) => in_array($record->status, ['pending', 'failed'], true))
                    ->action(fn (CarSearch $record) => self::queueInBackground([$record->id])),
                Actions\Action::make('viewResults')
                    ->label('View results')
                    ->icon('heroicon-o-photo')
                    ->color('success')
                    ->visible(fn (CarSearch $record) => $record->status === 'completed')
                    ->url(fn (CarSearch $record) => route('filament.admin.pages.results', ['searchId' => $record->id])),
            ])
            ->toolbarActions([
                Actions\BulkAction::make('runSelected')
                    ->label('Run selected in background')
                    ->icon('heroicon-o-play')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalDescription('Queues every selected query. The server runs them in the background; you can close this tab.')
                    ->action(fn (Collection $records) => self::queueInBackground($records->modelKeys())),
            ]);
    }

    /**
     * @param  array<int, int>  $searchIds
     */
    public static function queueInBackground(array $searchIds): void
    {
        ['queued' => $queued, 'skipped_cancelled' => $skipped] = app(QueueSearchQueries::class)
            ->queue($searchIds, auth()->user());

        $body = "{$queued} queries queued.";

        if ($queued > 0) {
            $body .= ' The background runner picks them up on its next run.';
        }

        if ($skipped > 0) {
            $body .= " {$skipped} belong to cancelled imports and were not queued.";
        }

        Notification::make()
            ->title($queued > 0 ? 'Queued' : 'Nothing queued')
            ->body($body)
            ->status($queued > 0 ? 'success' : 'warning')
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSearchQueries::route('/'),
        ];
    }
}
