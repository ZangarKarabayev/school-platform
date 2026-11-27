<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\Students\Pages\EditStudent;
use App\Models\AcademicClass;
use App\Models\Order;
use App\Models\Student;
use App\Models\User;
use App\Modules\Access\Models\Role;
use App\Modules\Organizations\Models\District;
use App\Modules\Organizations\Models\Region;
use App\Modules\Organizations\Models\School;
use App\Services\SocialWallet\SocialWalletService;
use App\Services\Students\StudentTransferService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class StudentTransferServiceTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        $this->travelTo(now()->setDate(2026, 11, 25)->startOfDay());
        $region = Region::create(['name' => 'Region', 'code' => 'transfer-r']);
        $district = District::create(['name' => 'District', 'code' => 'transfer-d', 'region_id' => $region->id]);
        $oldSchool = School::create(['name' => 'Old school', 'code' => 'transfer-a', 'district_id' => $district->id, 'bin' => '111111111111']);
        $newSchool = School::create(['name' => 'New school', 'code' => 'transfer-b', 'district_id' => $district->id, 'bin' => '222222222222']);
        $oldClass = AcademicClass::create(['grade' => 3, 'letter' => 'T']);
        $newClass = AcademicClass::create(['grade' => 3, 'letter' => 'N']);
        $student = Student::create(['first_name' => 'Transfer student', 'iin' => '123456789012', 'school_id' => $oldSchool->id, 'classroom_id' => $oldClass->id, 'school_year' => '2026-2027']);

        return [$student, $oldSchool, $newSchool, $oldClass, $newClass];
    }

    public function test_transfer_reassigns_orders_from_date_inclusively_and_retry_uses_new_bin(): void
    {
        [$student, $oldSchool, $newSchool, $oldClass, $newClass] = $this->scenario();
        $admin = User::factory()->create();
        $this->actingAs($admin);
        $before = Order::create(['student_id' => $student->id, 'classroom_id' => $oldClass->id, 'order_date' => '2026-11-19']);
        $onDate = Order::create(['student_id' => $student->id, 'classroom_id' => $oldClass->id, 'order_date' => '2026-11-20', 'order_time' => null, 'transaction_status' => false, 'transaction_error' => 'timeout']);
        $after = Order::create(['student_id' => $student->id, 'classroom_id' => $oldClass->id, 'order_date' => '2026-11-21', 'transaction_status' => true]);
        $after->delete();
        app(StudentTransferService::class)->transfer($student, ['school_id' => $newSchool->id, 'classroom_id' => $newClass->id, 'school_year' => '2026-2027', 'transfer_date' => '2026-11-20']);

        $this->assertEquals($oldSchool->id, $before->fresh()->school_id);
        $this->assertEquals($newSchool->id, $onDate->fresh()->school_id);
        $this->assertSame($newSchool->bin, $onDate->fresh()->school_bin);
        $this->assertEquals($newClass->id, $onDate->fresh()->classroom_id);
        $archived = Order::withTrashed()->findOrFail($after->id);
        $this->assertEquals($newSchool->id, $archived->school_id);
        $this->assertTrue($archived->transaction_status);
        $this->assertTrue($archived->trashed());
        $this->assertFalse($onDate->fresh()->transaction_status);
        $transfer = $student->schoolTransfers()->sole();
        $this->assertSame('2026-11-20', $transfer->transferred_at->toDateString());
        $this->assertEquals($admin->id, $transfer->changed_by_user_id);
        $this->assertEquals($oldSchool->id, $transfer->from_school_id);
        $this->assertEquals($newSchool->id, $transfer->to_school_id);
        $this->assertEquals($oldClass->id, $transfer->from_classroom_id);

        $backdated = Order::create(['student_id' => $student->id, 'order_date' => '2026-11-18']);
        $this->assertEquals($oldSchool->id, $backdated->school_id);
        $this->assertEquals($oldClass->id, $backdated->classroom_id);
        $this->assertFalse(app(\App\Services\Orders\OrderEligibilityService::class)
            ->isEligible($student->fresh(), '2026-2027', '2026-11-18', $newSchool->id));

        config(['services.social_wallet.base_url' => 'https://wallet.test', 'services.social_wallet.username' => 'test', 'services.social_wallet.password' => 'test']);
        Http::fake(['*' => Http::response(['success' => true])]);
        app(SocialWalletService::class)->sendMealTransaction($onDate->fresh());
        Http::assertSent(fn ($request) => $request['school_bin'] === $newSchool->bin);
        app(SocialWalletService::class)->sendMealTransaction($before->fresh());
        Http::assertSent(fn ($request) => $request['school_bin'] === $oldSchool->bin);
    }

    public function test_future_and_out_of_sequence_dates_are_rejected_without_changes(): void
    {
        [$student, $oldSchool, $newSchool, $oldClass, $newClass] = $this->scenario();
        $service = app(StudentTransferService::class);
        foreach (['2026-11-26', '2026-02-30'] as $date) {
            try {
                $service->transfer($student, ['school_id' => $newSchool->id, 'classroom_id' => $newClass->id, 'school_year' => '2026-2027', 'transfer_date' => $date]);
                $this->fail('Invalid date accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('transfer_date', $exception->errors());
            }
        }
        $this->assertEquals($oldSchool->id, $student->fresh()->school_id);
        $this->assertSame(0, $student->schoolTransfers()->count());
        $current = $service->transfer($student, ['school_id' => $newSchool->id, 'classroom_id' => $newClass->id, 'school_year' => '2026-2027', 'transfer_date' => '2026-11-20']);
        try {
            $service->transfer($current, ['school_id' => $oldSchool->id, 'classroom_id' => $oldClass->id, 'school_year' => '2026-2027', 'transfer_date' => '2026-11-19']);
            $this->fail('Out of sequence transfer accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('transfer_date', $exception->errors());
        }
        $this->assertEquals($newSchool->id, $student->fresh()->school_id);
        $this->assertSame(1, $student->schoolTransfers()->count());
    }

    public function test_admin_edit_action_transfers_student_and_shows_history(): void
    {
        [$student, $oldSchool, $newSchool, $oldClass, $newClass] = $this->scenario();
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('code', 'super_admin')->firstOrFail());
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get('/admin/students/'.$student->id.'/edit')->assertOk()->assertSeeText(__('school_transfers.action'));

        Livewire::test(EditStudent::class, ['record' => $student->id])
            ->callAction('transferSchool', data: ['school_id' => $newSchool->id, 'classroom_id' => $newClass->id, 'school_year' => '2026-2027', 'transfer_date' => '2026-11-20'])
            ->assertHasNoActionErrors();

        $this->assertEquals($newSchool->id, $student->fresh()->school_id);
        $this->assertSame(1, $student->schoolTransfers()->count());
        $this->get('/admin/students/'.$student->id.'/edit')->assertOk()
            ->assertSeeText(__('school_transfers.history'))->assertSeeText('20.11.2026')
            ->assertSeeText($oldSchool->display_name)->assertSeeText($newSchool->display_name);
    }
}
