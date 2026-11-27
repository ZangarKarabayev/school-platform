<?php

namespace Tests\Feature\Web;

use App\Models\Student;
use App\Models\User;
use App\Modules\Access\Models\Role;
use App\Modules\Organizations\Models\District;
use App\Modules\Organizations\Models\Region;
use App\Modules\Organizations\Models\School;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentDirectorySearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_name_search_ignores_cyrillic_and_latin_case_and_matches_full_name(): void
    {
        $this->actingAs(User::factory()->create());
        $student = Student::create(['last_name' => 'Иванов', 'first_name' => 'Айдар', 'middle_name' => 'Сергеевич']);
        Student::create(['last_name' => 'Иванов', 'first_name' => 'Другой']);
        foreach (['иВаНоВ аЙдАр', 'АЙДАР ИВАНОВ', 'айдар сергеевич', '  ИвАнОв   аЙдАр  '] as $search) {
            $this->get(route('students.index', ['search' => $search]))->assertOk()
                ->assertViewHas('students', fn ($rows) => $rows->modelKeys() === [$student->id]);
        }
        $kazakh = Student::create(['last_name' => 'Әбдіұлы', 'first_name' => 'Іңкәр']);
        $this->get(route('students.index', ['search' => 'ӘБДІҰЛЫ іңкәр']))->assertOk()
            ->assertViewHas('students', fn ($rows) => $rows->modelKeys() === [$kazakh->id]);
        $latin = Student::create(['last_name' => 'Smith', 'first_name' => 'Alex']);
        $this->get(route('students.index', ['search' => 'sMITH aLEX']))->assertOk()
            ->assertViewHas('students', fn ($rows) => $rows->modelKeys() === [$latin->id]);
    }

    public function test_iin_and_student_number_remain_searchable(): void
    {
        $this->actingAs(User::factory()->create());
        $student = Student::create(['iin' => '123456789012', 'student_number' => 'ST-456']);
        Student::create(['iin' => '987654321012', 'student_number' => 'ST-789']);
        foreach (['123456789012', '456789', 'ST-456'] as $search) {
            $this->get(route('students.index', ['search' => $search]))->assertOk()
                ->assertViewHas('students', fn ($rows) => $rows->modelKeys() === [$student->id]);
        }
    }

    public function test_name_search_cannot_escape_teacher_school_scope(): void
    {
        $region = Region::create(['name' => 'Region', 'code' => 'search-r']);
        $district = District::create(['name' => 'District', 'code' => 'search-d', 'region_id' => $region->id]);
        $school = School::create(['name' => 'Own', 'code' => 'search-a', 'district_id' => $district->id]);
        $other = School::create(['name' => 'Other', 'code' => 'search-b', 'district_id' => $district->id]);
        $user = User::factory()->create(['school_id' => $school->id]);
        $user->roles()->attach(Role::create(['code' => 'teacher', 'name' => 'Teacher']));
        $student = Student::create(['school_id' => $school->id, 'last_name' => 'Иванов', 'first_name' => 'Айдар']);
        Student::create(['school_id' => $other->id, 'last_name' => 'Иванов', 'first_name' => 'Айдар']);
        $this->actingAs($user)->get(route('students.index', ['search' => 'иВаНоВ аЙдАр']))->assertOk()
            ->assertViewHas('students', fn ($rows) => $rows->modelKeys() === [$student->id]);
    }
}
