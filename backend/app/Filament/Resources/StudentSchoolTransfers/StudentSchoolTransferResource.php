<?php

namespace App\Filament\Resources\StudentSchoolTransfers;

use App\Filament\Resources\StudentSchoolTransfers\Pages\ListStudentSchoolTransfers;
use App\Models\StudentSchoolTransfer;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class StudentSchoolTransferResource extends Resource
{
    protected static ?string $model = StudentSchoolTransfer::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('transferred_at')->label(__('school_transfers.date'))->date('d.m.Y')->sortable(),
            TextColumn::make('student.full_name')->label(__('admin.labels.student'))
                ->searchable(query: fn (Builder $query, string $search) => $query->searchStudent($search))
                ->placeholder('-'),
            TextColumn::make('student.iin')->label(__('admin.labels.iin'))->placeholder('-'),
            TextColumn::make('fromSchool.display_name')->label(__('school_transfers.from_school'))->placeholder('-'),
            TextColumn::make('toSchool.display_name')->label(__('school_transfers.to_school'))->placeholder('-'),
            TextColumn::make('fromClassroom.full_name')->label(__('school_transfers.from_classroom'))->placeholder('-'),
            TextColumn::make('toClassroom.full_name')->label(__('school_transfers.to_classroom'))->placeholder('-'),
            TextColumn::make('changedByUser.full_name')->label(__('school_transfers.changed_by'))->placeholder(__('school_transfers.system')),
        ])->filters([
            SelectFilter::make('school_id')->label(__('school_transfers.any_school'))
                ->relationship('fromSchool', 'name')->searchable()->preload()
                ->getOptionLabelFromRecordUsing(fn ($record) => $record->display_name)
                ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null,
                    fn (Builder $query, $schoolId) => $query->involvingSchool((int) $schoolId))),
            SelectFilter::make('from_school_id')->label(__('school_transfers.from_school'))
                ->relationship('fromSchool', 'name')->searchable()->preload()
                ->getOptionLabelFromRecordUsing(fn ($record) => $record->display_name),
            SelectFilter::make('to_school_id')->label(__('school_transfers.to_school'))
                ->relationship('toSchool', 'name')->searchable()->preload()
                ->getOptionLabelFromRecordUsing(fn ($record) => $record->display_name),
            Filter::make('period')->label(__('school_transfers.period'))
                ->schema([
                    DatePicker::make('date_from')->label(__('school_transfers.date_from')),
                    DatePicker::make('date_to')->label(__('school_transfers.date_to'))->afterOrEqual('date_from'),
                ])->query(fn (Builder $query, array $data) => $query
                ->when($data['date_from'] ?? null, fn (Builder $query, $date) => $query->whereDate('transferred_at', '>=', $date))
                ->when($data['date_to'] ?? null, fn (Builder $query, $date) => $query->whereDate('transferred_at', '<=', $date))),
        ])->recordActions([])->toolbarActions([])->recordUrl(null)
            ->searchPlaceholder(__('school_transfers.search'))
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('transferred_at')->orderByDesc('id'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['student', 'fromSchool', 'toSchool', 'fromClassroom', 'toClassroom', 'changedByUser']);
    }

    public static function getPages(): array
    {
        return ['index' => ListStudentSchoolTransfers::route('/')];
    }

    public static function getNavigationLabel(): string
    {
        return __('school_transfers.history');
    }

    public static function getPluralModelLabel(): string
    {
        return __('school_transfers.history');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('admin.groups.org_structure');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }
}
