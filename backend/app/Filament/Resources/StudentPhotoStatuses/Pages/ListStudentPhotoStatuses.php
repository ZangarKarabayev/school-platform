<?php

namespace App\Filament\Resources\StudentPhotoStatuses\Pages;

use App\Filament\Resources\StudentPhotoStatuses\StudentPhotoStatusResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ListStudentPhotoStatuses extends ListRecords
{
    protected static string $resource = StudentPhotoStatusResource::class;

    public function content(Schema $schema): Schema
    {
        $schema = parent::content($schema);

        return $schema->components([
            View::make('filament.student-photo-statuses.progress')
                ->viewData(fn (): array => ['progress' => $this->getPhotoSyncProgress()]),
            ...$schema->getComponents(),
        ]);
    }

    public function getPhotoSyncProgress(): array
    {
        $query = StudentPhotoStatusResource::getEloquentQuery();
        // Keep the full progress visible even when the table shows a single status.
        foreach ($this->getTable()->getFilters() as $filter) {
            if ($filter->getName() === 'status') {
                continue;
            }
            $state = $this->getTableFilterState($filter->getName()) ?? [];
            $filter->applyToBaseQuery($query, $state);
            $filter->apply($query, $state);
        }
        $this->applySearchToTableQuery($query);

        $counts = array_fill_keys(['not_sent', 'sent', 'accepted', 'rejected', 'no_photo'], 0);
        $totals = DB::query()->fromSub($query->toBase(), 'photo_statuses')
            ->selectRaw('sync_status, COUNT(*) AS total')->groupBy('sync_status')->pluck('total', 'sync_status');
        foreach ($totals as $status => $count) {
            $counts[$status] = (int) $count;
        }
        $total = array_sum($counts);
        $dispatched = $counts['sent'] + $counts['accepted'] + $counts['rejected'];

        return [
            'counts' => $counts,
            'total' => $total,
            'dispatched' => $dispatched,
            'dispatch_percent' => $total > 0 ? round($dispatched / $total * 100, 1) : 0,
            'accepted_percent' => $total > 0 ? round($counts['accepted'] / $total * 100, 1) : 0,
        ];
    }

    public function getTableRecordKey(Model|array $record): string
    {
        return $record->id.':'.($record->terminal_device_id ?? 'none');
    }

    public function getSubheading(): ?string
    {
        return __('photo_sync.description');
    }
}
