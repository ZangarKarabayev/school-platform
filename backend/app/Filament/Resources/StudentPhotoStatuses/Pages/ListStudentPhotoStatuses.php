<?php

namespace App\Filament\Resources\StudentPhotoStatuses\Pages;

use App\Filament\Resources\StudentPhotoStatuses\StudentPhotoStatusResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Model;

class ListStudentPhotoStatuses extends ListRecords
{
    protected static string $resource = StudentPhotoStatusResource::class;

    public function getTableRecordKey(Model|array $record): string
    {
        return $record->id.':'.($record->terminal_device_id ?? 'none');
    }

    public function getSubheading(): ?string
    {
        return __('photo_sync.description');
    }
}
