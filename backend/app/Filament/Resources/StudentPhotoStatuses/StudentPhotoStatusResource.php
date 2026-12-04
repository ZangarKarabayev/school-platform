<?php

namespace App\Filament\Resources\StudentPhotoStatuses;

use App\Filament\Resources\StudentPhotoStatuses\Pages\ListStudentPhotoStatuses;
use App\Models\Student;
use App\Models\StudentPhotoSync;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class StudentPhotoStatusResource extends Resource
{
    protected static ?string $model = Student::class;

    protected static ?string $slug = 'student-photo-statuses';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-photo';

    private const STATUS_SQL = "CASE WHEN students.photo IS NULL OR students.photo = '' THEN 'no_photo' ELSE COALESCE(photo_sync.status, 'not_sent') END";

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->withTrashed()
            ->where('students.photo_updated_at', '>=', StudentPhotoSync::PHOTO_UPDATES_FROM);
        // Device IDs are bigint in terminals and strings in the delivery journal.
        // Cast the terminal side so PostgreSQL can compare them and the journal index stays usable.
        $deviceIdType = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? 'CHAR(64)' : 'VARCHAR(64)';

        return $query
            ->leftJoin('terminals', 'terminals.school_id', '=', 'students.school_id')
            ->leftJoin('student_photo_syncs as photo_sync', 'photo_sync.id', '=', DB::raw('(SELECT MAX(attempt.id) FROM student_photo_syncs AS attempt
                WHERE attempt.student_id = students.id AND attempt.terminal_device_id = CAST(terminals.device_id AS '.$deviceIdType.')
                AND attempt.photo_path = students.photo
                AND (attempt.photo_updated_at = students.photo_updated_at OR (attempt.photo_updated_at IS NULL AND students.photo_updated_at IS NULL)))'))
            ->select('students.*', 'terminals.device_id as terminal_device_id',
                'photo_sync.sent_at as sync_sent_at', 'photo_sync.accepted_at as sync_accepted_at',
                'photo_sync.error as sync_error', 'photo_sync.response_code as sync_response_code')
            ->selectRaw(self::STATUS_SQL.' AS sync_status')
            ->with(['school', 'classroom']);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('full_name')->label(__('admin.labels.student'))
                ->searchable(query: fn (Builder $query, string $search) => $query->searchDirectory($search))
                ->description(fn (Student $record) => $record->trashed() ? __('photo_sync.deleted') : null),
            TextColumn::make('iin')->label(__('admin.labels.iin')),
            TextColumn::make('school.display_name')->label(__('admin.labels.organization'))
                ->wrap()
                ->grow(false)
                ->extraAttributes(['style' => 'width: 280px; max-width: 280px; white-space: normal; overflow-wrap: anywhere;'])
                ->tooltip(fn (Student $record): ?string => $record->school?->display_name),
            TextColumn::make('classroom.full_name')->label(__('admin.labels.class_full_name')),
            ImageColumn::make('photo')->label(__('photo_sync.photo'))->disk('public')->circular(),
            TextColumn::make('photo_updated_at')->label(__('photo_sync.updated_at'))->dateTime('d.m.Y H:i:s')->sortable(),
            TextColumn::make('terminal_device_id')->label(__('photo_sync.terminal'))->placeholder(__('photo_sync.no_terminal')),
            TextColumn::make('sync_status')->label(__('photo_sync.status'))->badge()
                ->formatStateUsing(fn (string $state) => __('photo_sync.statuses.'.$state))
                ->color(fn (string $state) => match ($state) {
                    'accepted' => 'success', 'rejected' => 'danger', 'sent' => 'warning', default => 'gray',
                }),
            TextColumn::make('sync_sent_at')->label(__('photo_sync.sent_at'))->dateTime('d.m.Y H:i:s')->placeholder('—')->sortable(),
            TextColumn::make('sync_accepted_at')->label(__('photo_sync.accepted_at'))->dateTime('d.m.Y H:i:s')->placeholder('—')->sortable(),
            TextColumn::make('sync_error')->label(__('photo_sync.error'))->wrap()->limit(120)
                ->tooltip(fn (Student $record) => $record->sync_error)->placeholder('—'),
        ])->filters([
            SelectFilter::make('status')->label(__('photo_sync.status'))
                ->options(__('photo_sync.statuses'))
                ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null,
                    fn (Builder $query, string $status) => $query->whereRaw(self::STATUS_SQL.' = ?', [$status]))),
            SelectFilter::make('school')->label(__('admin.labels.organization'))
                ->relationship('school', 'name')->searchable()->preload(),
            SelectFilter::make('terminal')->label(__('photo_sync.terminal'))
                ->options(fn () => \App\Models\Terminal::query()->orderBy('device_id')->pluck('device_id', 'device_id')->all())
                ->searchable()
                ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null,
                    fn (Builder $query, $id) => $query->where('terminals.device_id', $id))),
        ])->recordActions([])->toolbarActions([])->recordUrl(null)
            ->poll('15s')->defaultSort('students.id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListStudentPhotoStatuses::route('/')];
    }

    public static function getNavigationLabel(): string
    {
        return __('photo_sync.title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('photo_sync.title');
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
