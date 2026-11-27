<?php

namespace Tests\Feature\Web;

use App\Filament\Resources\StudentSchoolTransfers\Pages\ListStudentSchoolTransfers;
use App\Filament\Resources\StudentSchoolTransfers\StudentSchoolTransferResource;
use App\Models\Student;
use App\Models\StudentSchoolTransfer;
use App\Models\User;
use App\Modules\Access\Models\Role;
use App\Modules\Organizations\Models\District;
use App\Modules\Organizations\Models\Region;
use App\Modules\Organizations\Models\School;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudentSchoolTransferHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        $this->seed(RolePermissionSeeder::class);
        $region = Region::create(['name' => 'Region', 'code' => 'history-r']);
        $district = District::create(['name' => 'District', 'code' => 'history-d', 'region_id' => $region->id]);
        $schools = collect(['A', 'B', 'C', 'D'])->map(fn ($code) => School::create([
            'name' => 'School '.$code, 'code' => 'history-'.$code, 'district_id' => $district->id,
        ]))->all();
        $student = Student::create(['school_id' => $schools[3]->id, 'last_name' => 'Иванов', 'first_name' => 'Айдар', 'middle_name' => 'Сергеевич', 'iin' => '123456789012']);
        $other = Student::create(['school_id' => $schools[3]->id, 'last_name' => 'Петров', 'first_name' => 'Другой', 'iin' => '987654321012']);
        $logs = collect([
            [$student, 0, 1, '2026-11-01'],
            [$student, 1, 2, '2026-11-10'],
            [$student, 2, 3, '2026-11-20'],
            [$other, 0, 3, '2026-11-20'],
        ])->map(fn ($row) => StudentSchoolTransfer::create([
            'student_id' => $row[0]->id, 'from_school_id' => $schools[$row[1]]->id,
            'to_school_id' => $schools[$row[2]]->id, 'transferred_at' => $row[3],
        ]));
        $student->delete();

        return [$schools, $logs];
    }

    private function login(string $role, ?School $school = null): User
    {
        $user = User::factory()->create(['school_id' => $school?->id]);
        $user->roles()->attach(Role::where('code', $role)->firstOrFail());
        $this->actingAs($user);

        return $user;
    }

    public static function schoolRoles(): array
    {
        return [['teacher'], ['director']];
    }

    #[DataProvider('schoolRoles')]
    public function test_school_roles_see_only_incoming_and_outgoing_even_after_student_leaves(string $role): void
    {
        [$schools, $logs] = $this->scenario();
        $this->login($role, $schools[1]);
        $this->get(route('student-school-transfers.index', ['school_id' => $schools[3]->id]))
            ->assertOk()->assertSeeText(__('school_transfers.history'))
            ->assertViewHas('filters', fn ($filters) => $filters['school_id'] === $schools[1]->id)
            ->assertViewHas('transfers', fn ($rows) => $rows->modelKeys() === [$logs[1]->id, $logs[0]->id]);
        $this->get(route('student-school-transfers.index', ['direction' => 'incoming']))
            ->assertOk()->assertViewHas('transfers', fn ($rows) => $rows->modelKeys() === [$logs[0]->id]);
        $this->get(route('student-school-transfers.index', ['direction' => 'outgoing']))
            ->assertOk()->assertViewHas('transfers', fn ($rows) => $rows->modelKeys() === [$logs[1]->id]);
    }

    public function test_web_search_handles_cyrillic_case_iin_and_date_boundaries(): void
    {
        [$schools, $logs] = $this->scenario();
        $this->login('teacher', $schools[0]);
        foreach (['иВаНоВ аЙдАр', 'СЕРГЕЕВИЧ', '123456789012', '456789'] as $search) {
            $this->get(route('student-school-transfers.index', ['search' => $search]))
                ->assertOk()->assertViewHas('transfers', fn ($rows) => $rows->modelKeys() === [$logs[0]->id]);
        }
        $this->get(route('student-school-transfers.index', ['search' => 'иванов петров']))
            ->assertOk()->assertViewHas('transfers', fn ($rows) => $rows->isEmpty());
        $this->get(route('student-school-transfers.index', ['date_from' => '2026-11-01', 'date_to' => '2026-11-01']))
            ->assertOk()->assertViewHas('transfers', fn ($rows) => $rows->modelKeys() === [$logs[0]->id]);
    }

    public function test_web_admin_sees_all_and_can_filter_by_school_and_direction(): void
    {
        [$schools, $logs] = $this->scenario();
        $this->login('support_admin');
        $this->get(route('student-school-transfers.index'))->assertOk()
            ->assertViewHas('transfers', fn ($rows) => $rows->total() === 4);
        $this->get(route('student-school-transfers.index', ['school_id' => $schools[1]->id, 'direction' => 'outgoing']))
            ->assertOk()->assertViewHas('transfers', fn ($rows) => $rows->modelKeys() === [$logs[1]->id]);
    }

    public function test_adding_admin_role_does_not_expand_school_user_history(): void
    {
        [$schools, $logs] = $this->scenario();
        $user = $this->login('teacher', $schools[1]);
        $user->roles()->attach(Role::where('code', 'super_admin')->firstOrFail());
        $this->get(route('student-school-transfers.index', ['school_id' => $schools[3]->id]))->assertOk()
            ->assertViewHas('transfers', fn ($rows) => $rows->modelKeys() === [$logs[1]->id, $logs[0]->id]);
    }

    public function test_access_requires_authorized_role_and_school_assignment(): void
    {
        [$schools] = $this->scenario();
        $this->get(route('student-school-transfers.index'))->assertRedirect(route('login'));
        $this->login('kitchen', $schools[0]);
        $this->get(route('student-school-transfers.index'))->assertForbidden();
        $this->login('teacher');
        $this->get(route('student-school-transfers.index'))->assertRedirect(route('auth.pending', ['reason' => 'school']));
    }

    public function test_admin_history_is_read_only_and_filters_source_destination_and_search(): void
    {
        [$schools, $logs] = $this->scenario();
        $this->login('support_admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get(StudentSchoolTransferResource::getUrl('index'))->assertOk();
        $this->assertFalse(StudentSchoolTransferResource::canCreate());
        $this->assertFalse(StudentSchoolTransferResource::canEdit($logs[0]));
        $this->assertFalse(StudentSchoolTransferResource::canDelete($logs[0]));
        Livewire::test(ListStudentSchoolTransfers::class)
            ->assertCanSeeTableRecords($logs)
            ->filterTable('school_id', $schools[1]->id)
            ->assertCanSeeTableRecords([$logs[0], $logs[1]])
            ->assertCanNotSeeTableRecords([$logs[2], $logs[3]])
            ->resetTableFilters()
            ->filterTable('from_school_id', $schools[1]->id)
            ->assertCanSeeTableRecords([$logs[1]])
            ->assertCanNotSeeTableRecords([$logs[0], $logs[2], $logs[3]])
            ->resetTableFilters()
            ->filterTable('to_school_id', $schools[1]->id)
            ->assertCanSeeTableRecords([$logs[0]])
            ->assertCanNotSeeTableRecords([$logs[1], $logs[2], $logs[3]])
            ->resetTableFilters()
            ->searchTable('иВаНоВ аЙдАр')
            ->assertCanSeeTableRecords([$logs[0], $logs[1], $logs[2]])
            ->assertCanNotSeeTableRecords([$logs[3]])
            ->searchTable('987654321012')
            ->assertCanSeeTableRecords([$logs[3]])
            ->assertCanNotSeeTableRecords([$logs[0], $logs[1], $logs[2]])
            ->searchTable('')
            ->filterTable('period', ['date_from' => '2026-11-01', 'date_to' => '2026-11-01'])
            ->assertCanSeeTableRecords([$logs[0]])
            ->assertCanNotSeeTableRecords([$logs[1], $logs[2], $logs[3]]);
    }

    public function test_teacher_cannot_open_admin_history(): void
    {
        [$schools] = $this->scenario();
        $this->login('teacher', $schools[0]);
        $this->get('/admin/student-school-transfers')->assertForbidden();
    }
}
