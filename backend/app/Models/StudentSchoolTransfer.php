<?php

namespace App\Models;

use App\Modules\Organizations\Models\School;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentSchoolTransfer extends Model
{
    protected $fillable = [
        'student_id', 'from_school_id', 'to_school_id',
        'from_classroom_id', 'to_classroom_id',
        'from_school_year', 'to_school_year',
        'changed_by_user_id', 'transferred_at',
    ];

    protected function casts(): array
    {
        return ['transferred_at' => 'date'];
    }

    public function scopeInvolvingSchool(Builder $query, int $schoolId): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->where('from_school_id', $schoolId)->orWhere('to_school_id', $schoolId));
    }

    public function scopeSearchStudent(Builder $query, ?string $search): Builder
    {
        if (trim($search ?? '') === '') {
            return $query;
        }
        $lower = 'LOWER';
        if ($query->getConnection()->getDriverName() === 'sqlite') {
            // SQLite's built-in LOWER handles ASCII only.
            $query->getConnection()->getPdo()->sqliteCreateFunction(
                'school_transfer_lower', fn ($value) => mb_strtolower((string) $value, 'UTF-8'), 1,
            );
            $lower = 'school_transfer_lower';
        }
        foreach (preg_split('/\s+/u', trim($search ?? ''), flags: PREG_SPLIT_NO_EMPTY) as $term) {
            $pattern = '%'.mb_strtolower($term, 'UTF-8').'%';
            $query->whereHas('student', fn (Builder $students) => $students->where(fn (Builder $names) => $names
                ->whereRaw($lower.'(first_name) LIKE ?', [$pattern])
                ->orWhereRaw($lower.'(last_name) LIKE ?', [$pattern])
                ->orWhereRaw($lower.'(middle_name) LIKE ?', [$pattern])
                ->orWhere('iin', 'like', '%'.$term.'%')));
        }

        return $query;
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    public function fromSchool(): BelongsTo
    {
        return $this->belongsTo(School::class, 'from_school_id');
    }

    public function toSchool(): BelongsTo
    {
        return $this->belongsTo(School::class, 'to_school_id');
    }

    public function fromClassroom(): BelongsTo
    {
        return $this->belongsTo(AcademicClass::class, 'from_classroom_id');
    }

    public function toClassroom(): BelongsTo
    {
        return $this->belongsTo(AcademicClass::class, 'to_classroom_id');
    }

    public function changedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
