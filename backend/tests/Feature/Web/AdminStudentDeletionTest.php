<?php

namespace Tests\Feature\Web;

use App\Filament\Resources\Students\Pages\EditStudent;
use App\Filament\Resources\Students\Pages\ListStudents;
use App\Models\Student;
use App\Models\User;
use App\Models\VerifyEvent;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminStudentDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_list_includes_deleted_students_and_bulk_deletes_both_states(): void
    {
        $active = Student::create(['first_name' => 'Active']);
        $deleted = Student::create(['first_name' => 'Deleted']);
        $other = Student::create(['first_name' => 'Other']);
        $deleted->delete();

        Livewire::test(ListStudents::class)
            ->assertCanSeeTableRecords([$active, $deleted, $other])
            ->assertSee('Удалён')
            ->callTableBulkAction('forceDelete', [$active, $deleted]);

        $this->assertDatabaseMissing('students', ['id' => $active->id]);
        $this->assertDatabaseMissing('students', ['id' => $deleted->id]);
        $this->assertDatabaseHas('students', ['id' => $other->id]);
    }

    public function test_list_restores_only_deleted_students(): void
    {
        $active = Student::create(['first_name' => 'Active']);
        $deleted = Student::create(['first_name' => 'Deleted']);
        $deleted->delete();

        Livewire::test(ListStudents::class)
            ->assertTableActionHidden('restore', $active)
            ->assertTableActionVisible('restore', $deleted)
            ->callTableAction('restore', $deleted)
            ->assertHasNoTableActionErrors()
            ->assertTableActionHidden('restore', $deleted);

        $this->assertNotNull(Student::find($deleted->id));
    }

    public function test_edit_restores_only_deleted_students(): void
    {
        $student = Student::create(['first_name' => 'Deleted']);

        Livewire::test(EditStudent::class, ['record' => $student->id])
            ->assertActionHidden('restore');

        $student->delete();

        Livewire::test(EditStudent::class, ['record' => $student->id])
            ->assertActionVisible('restore')
            ->callAction('restore')
            ->assertHasNoActionErrors()
            ->assertActionHidden('restore');

        $this->assertNotNull(Student::find($student->id));
    }

    public function test_edit_permanently_deletes_student_orders_and_events(): void
    {
        $student = Student::create(['first_name' => 'Deleted']);
        $other = Student::create(['first_name' => 'Other']);
        $order = $student->orders()->create(['order_date' => '2026-12-01']);
        $archivedOrder = $student->orders()->create(['order_date' => '2026-12-02']);
        $archivedOrder->delete();
        $event = VerifyEvent::create(['unique_qr' => (string) $student->id, 'bin' => '123']);
        $otherEvent = VerifyEvent::create(['unique_qr' => (string) $other->id, 'bin' => '123']);
        $student->delete();

        Livewire::test(EditStudent::class, ['record' => $student->id])->callAction('forceDelete');

        $this->assertDatabaseMissing('students', ['id' => $student->id]);
        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
        $this->assertDatabaseMissing('orders', ['id' => $archivedOrder->id]);
        $this->assertDatabaseMissing('verify_events', ['id' => $event->id]);
        $this->assertDatabaseHas('verify_events', ['id' => $otherEvent->id]);
    }
}
