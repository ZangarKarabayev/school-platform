<?php

namespace App\Services\Students;

use App\Models\Student;
use App\Models\VerifyEvent;
use Illuminate\Support\Facades\DB;

class StudentPermanentDeletionService
{
    public function delete(Student $student): bool
    {
        return DB::transaction(function () use ($student): bool {
            VerifyEvent::query()->where('unique_qr', (string) $student->id)->delete();

            // Library relations restrict deletion; other student relations cascade.
            $loanIds = DB::table('library_loans')->where('student_id', $student->id)->select('id');
            DB::table('library_returns')->whereIn('loan_id', $loanIds)->delete();
            DB::table('library_loans')->where('student_id', $student->id)->delete();

            return (bool) $student->forceDelete();
        });
    }
}
