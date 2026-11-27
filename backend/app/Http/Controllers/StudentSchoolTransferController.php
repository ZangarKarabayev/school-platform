<?php

namespace App\Http\Controllers;

use App\Models\StudentSchoolTransfer;
use App\Modules\Organizations\Models\School;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StudentSchoolTransferController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user()->loadMissing('roles', 'scopes');
        $schoolRole = $user->hasRole('teacher') || $user->hasRole('director');
        $admin = $user->hasRole('super_admin') || $user->hasRole('support_admin');
        abort_unless($schoolRole || $admin, 403);
        $schoolId = $schoolRole ? $user->assignedSchoolId() : null;
        abort_if($schoolRole && $schoolId === null, 403);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'direction' => ['nullable', Rule::in(['all', 'incoming', 'outgoing'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'school_id' => ['nullable', 'integer', 'exists:schools,id'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $filters = [
            'search' => trim($validated['search'] ?? ''),
            'direction' => $validated['direction'] ?? 'all',
            'date_from' => $validated['date_from'] ?? '',
            'date_to' => $validated['date_to'] ?? '',
            'school_id' => $schoolRole ? $schoolId : ((int) ($validated['school_id'] ?? 0) ?: null),
        ];
        $selectedSchoolId = $filters['school_id'];
        $query = StudentSchoolTransfer::query()
            ->with(['student', 'fromSchool', 'toSchool', 'fromClassroom', 'toClassroom', 'changedByUser'])
            ->when($selectedSchoolId !== null, fn ($query) => $query->involvingSchool($selectedSchoolId))
            ->searchStudent($filters['search'])
            ->when($selectedSchoolId !== null && $filters['direction'] === 'incoming', fn ($query) => $query->where('to_school_id', $selectedSchoolId))
            ->when($selectedSchoolId !== null && $filters['direction'] === 'outgoing', fn ($query) => $query->where('from_school_id', $selectedSchoolId))
            ->when($filters['date_from'] !== '', fn ($query) => $query->whereDate('transferred_at', '>=', $filters['date_from']))
            ->when($filters['date_to'] !== '', fn ($query) => $query->whereDate('transferred_at', '<=', $filters['date_to']));

        return view('student-school-transfers.index', [
            'title' => __('school_transfers.history'),
            'user' => $user,
            'filters' => $filters,
            'canSelectSchool' => ! $schoolRole,
            'schools' => ! $schoolRole ? School::query()->orderBy('name')->get() : collect(),
            'selectedSchool' => $selectedSchoolId !== null ? School::query()->find($selectedSchoolId) : null,
            'transfers' => $query->orderByDesc('transferred_at')->orderByDesc('id')->paginate(25)
                ->appends(array_filter($filters, fn ($value) => $value !== null && $value !== '')),
        ]);
    }
}
