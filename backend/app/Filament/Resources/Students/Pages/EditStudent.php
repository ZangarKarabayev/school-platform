<?php

namespace App\Filament\Resources\Students\Pages;

use App\Filament\Resources\Students\StudentResource;
use App\Models\AcademicClass;
use App\Models\Student;
use App\Modules\Organizations\Models\School;
use App\Rules\ValidSchoolYear;
use App\Services\Students\StudentPermanentDeletionService;
use App\Services\Students\StudentTransferService;
use Filament\Actions\Action;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditStudent extends EditRecord
{
    protected static string $resource = StudentResource::class;

    protected ?string $mealBenefitType = null;

    protected function getHeaderActions(): array
    {
        return [
            RestoreAction::make()->label('Восстановить'),
            Action::make('transferSchool')
                ->label(__('school_transfers.action'))
                ->icon('heroicon-o-arrow-right-circle')
                ->authorize(fn (): bool => StudentResource::canEdit($this->record))
                ->modalHeading(__('school_transfers.action'))
                ->modalDescription(__('school_transfers.description'))
                ->modalSubmitActionLabel(__('school_transfers.submit'))
                ->fillForm(fn (): array => [
                    'classroom_id' => $this->record->classroom_id,
                    'school_year' => $this->record->school_year,
                    'transfer_date' => now()->toDateString(),
                ])
                ->schema([
                    DatePicker::make('transfer_date')->label(__('school_transfers.date'))
                        ->required()->maxDate(now())->rules(['date_format:Y-m-d', 'before_or_equal:today']),
                    Select::make('school_id')
                        ->label(__('school_transfers.to_school'))
                        ->options(fn (): array => School::query()->whereKeyNot($this->record->school_id)
                            ->orderBy('name')->get()->mapWithKeys(fn (School $school): array => [$school->id => $school->display_name])->all())
                        ->searchable()->required(),
                    Select::make('classroom_id')
                        ->label(__('school_transfers.to_classroom'))
                        ->options(fn (): array => AcademicClass::query()->where('grade', '>', 0)
                            ->orderBy('grade')->orderBy('letter')->pluck('full_name', 'id')->all())
                        ->searchable()->required(),
                    TextInput::make('school_year')->label(__('admin.labels.school_year'))
                        ->required()->rules([new ValidSchoolYear]),
                ])
                ->action(function (array $data): void {
                    app(StudentTransferService::class)->transfer($this->record, $data);
                    $this->record->refresh();
                    $this->refreshFormData(['school_id', 'classroom_id', 'school_year']);
                    Notification::make()->title(__('school_transfers.completed'))->success()->send();
                }),
            ForceDeleteAction::make()
                ->visible(true)
                ->modalDescription('Ученик будет удалён навсегда вместе со всеми заказами и событиями. Восстановление невозможно.')
                ->using(fn (Student $record): bool => app(StudentPermanentDeletionService::class)->delete($record)),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->mealBenefitType = filled($data['meal_benefit_type'] ?? null)
            ? (string) $data['meal_benefit_type']
            : null;

        unset($data['meal_benefit_type'], $data['school_id']);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var Student $student */
        $student = $this->record->loadMissing('latestMealBenefit');

        if ($this->mealBenefitType !== null && $student->latestMealBenefit?->type !== $this->mealBenefitType) {
            $student->mealBenefits()->create([
                'type' => $this->mealBenefitType,
            ]);
        }
    }
}
