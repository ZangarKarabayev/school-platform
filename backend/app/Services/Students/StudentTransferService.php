<?php

namespace App\Services\Students;

use App\Models\Order;
use App\Models\Student;
use App\Modules\Organizations\Models\School;
use App\Rules\ValidSchoolYear;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudentTransferService
{
    public function transfer(Student $student, array $data): Student
    {
        $data = Validator::make($data, [
            'school_id' => ['required', 'integer', 'exists:schools,id'],
            'classroom_id' => ['required', 'integer', Rule::exists('classrooms', 'id')->where(fn ($query) => $query->where('grade', '>', 0))],
            'school_year' => ['required', 'string', new ValidSchoolYear],
            'transfer_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ])->validate();

        return DB::transaction(function () use ($student, $data): Student {
            $record = Student::query()->lockForUpdate()->findOrFail($student->id);
            if ((int) $record->school_id === (int) $data['school_id']) {
                throw ValidationException::withMessages(['school_id' => __('school_transfers.same_school')]);
            }
            if ($record->school_id !== $student->school_id) {
                throw ValidationException::withMessages(['school_id' => __('school_transfers.school_changed')]);
            }
            $transferDate = CarbonImmutable::parse($data['transfer_date'], config('app.timezone'))->startOfDay();
            $lastTransfer = $record->schoolTransfers()->first();
            if ($lastTransfer !== null && $transferDate->lt($lastTransfer->transferred_at->copy()->startOfDay())) {
                throw ValidationException::withMessages(['transfer_date' => __('school_transfers.before_last_transfer')]);
            }
            unset($data['transfer_date']);
            $record->schoolTransferDate = $transferDate;
            $record->update($data);

            Order::withTrashed()->where('student_id', $record->id)
                ->whereDate('order_date', '>=', $transferDate->toDateString())
                ->update([
                    'school_id' => $record->school_id,
                    'school_bin' => School::query()->whereKey($record->school_id)->value('bin'),
                    'classroom_id' => $record->classroom_id,
                ]);

            return $record;
        });
    }
}
