<?php

namespace Tests\Feature\Models;

use App\Jobs\GenerateReportJob;
use App\Models\AcademicClass;
use App\Models\GeneratedReport;
use App\Models\Order;
use App\Models\Student;
use App\Models\User;
use App\Modules\Organizations\Models\District;
use App\Modules\Organizations\Models\Region;
use App\Modules\Organizations\Models\School;
use App\Services\Dashboard\DashboardDataService;
use App\Services\SocialWallet\SocialWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class OrderSchoolSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private function schools(): array
    {
        $region = Region::create(['name' => 'Region', 'code' => 'snapshot-r']);
        $district = District::create(['name' => 'District', 'code' => 'snapshot-d', 'region_id' => $region->id]);

        return [
            School::create(['name' => 'A', 'code' => 'snapshot-a', 'district_id' => $district->id, 'bin' => '111111111111']),
            School::create(['name' => 'B', 'code' => 'snapshot-b', 'district_id' => $district->id, 'bin' => '222222222222']),
        ];
    }

    public function test_transfer_does_not_move_orders_dashboard_or_resend_to_the_new_school(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 21));
        [$oldSchool, $newSchool] = $this->schools();
        $class = AcademicClass::create(['grade' => 3, 'letter' => 'S']);
        $student = Student::create(['school_id' => $oldSchool->id, 'classroom_id' => $class->id, 'iin' => '123456789012']);
        $oldOrder = Order::create(['student_id' => $student->id, 'classroom_id' => $class->id, 'order_date' => '2026-10-20', 'transaction_status' => false, 'transaction_error' => 'timeout']);
        $student->update(['school_id' => $newSchool->id]);
        $newOrder = Order::create(['student_id' => $student->id, 'classroom_id' => $class->id, 'order_date' => '2026-10-21']);
        $this->assertEquals($oldSchool->id, $oldOrder->fresh()->school_id);
        $this->assertEquals($newSchool->id, $newOrder->school_id);

        foreach ([$oldSchool, $newSchool] as $school) {
            $user = User::factory()->create(['school_id' => $school->id]);
            $dashboard = app(DashboardDataService::class)->build($user, ['date_from' => '2026-10-20', 'date_to' => '2026-10-21']);
            $this->assertSame(1, $dashboard['stats']['orders_count']);
            $this->assertSame(1, $dashboard['ordersTable']['grand_total']);
            $this->assertEquals($school->id, $dashboard['ordersTable']['rows'][0]['school_id']);
            $this->assertSame($school->id === $oldSchool->id,
                str_contains($dashboard['ordersTable']['rows'][0]['full_name'], '('.__('school_transfers.departed').')'));
            $this->assertSame($school->id === $oldSchool->id ? 0 : 1, $dashboard['charts']['coverage'][0]['value']);
        }

        Bus::fake();
        $this->artisan('social-wallet:resend-failed-transactions', ['--school_id' => $newSchool->id])->assertSuccessful();
        Bus::assertNothingDispatched();
        $this->artisan('social-wallet:resend-failed-transactions', ['--school_id' => $oldSchool->id])->assertSuccessful();
        Bus::assertDispatched(\App\Jobs\SendSocialWalletTransactionJob::class, fn ($job) => $job->orderId === $oldOrder->id);

        config(['services.social_wallet.base_url' => 'https://wallet.test', 'services.social_wallet.username' => 'test', 'services.social_wallet.password' => 'test']);
        Http::fake(['*' => Http::response(['success' => true])]);
        $oldSchool->update(['bin' => '333333333333']);
        app(SocialWalletService::class)->sendMealTransaction($oldOrder->fresh());
        Http::assertSent(fn ($request) => $request['school_bin'] === '111111111111');
    }

    public function test_report_keeps_departed_student_and_order_class(): void
    {
        [$oldSchool, $newSchool] = $this->schools();
        $oldClass = AcademicClass::create(['grade' => 3, 'letter' => 'S']);
        $newClass = AcademicClass::create(['grade' => 5, 'letter' => 'S']);
        $student = Student::create(['school_id' => $oldSchool->id, 'classroom_id' => $oldClass->id, 'first_name' => 'Transferred']);
        $order = Order::create(['student_id' => $student->id, 'classroom_id' => $oldClass->id, 'order_date' => '2026-10-20']);
        $student->update(['school_id' => $newSchool->id, 'classroom_id' => $newClass->id]);
        $report = new GeneratedReport(['school_id' => $oldSchool->id, 'report_type' => GeneratedReport::TYPE_1_4]);
        $job = new GenerateReportJob($report);
        $query = Order::with(['student', 'classroom']);
        (new ReflectionMethod($job, 'applyOrderReportFilters'))->invoke($job, $query, $report);
        $orders = $query->get();
        $this->assertSame([$order->id], $orders->modelKeys());
        $rows = (new ReflectionMethod($job, 'buildClassRows'))->invoke($job, $orders, collect());
        $this->assertSame(1, $rows->get($oldClass->full_name)->first()['total']);
        $this->assertSame('Transferred ('.__('school_transfers.departed').')', $rows->get($oldClass->full_name)->first()['name']);
        $this->assertFalse($rows->has($newClass->full_name));
    }

    public function test_migration_freezes_current_school_for_archived_orders_without_changing_transaction_data(): void
    {
        [$oldSchool, $currentSchool] = $this->schools();
        $student = Student::create(['school_id' => $oldSchool->id]);
        $order = Order::create(['student_id' => $student->id, 'order_date' => '2026-10-20', 'transaction_status' => true]);
        $order->delete();
        $student->update(['school_id' => $currentSchool->id]);
        $student->delete();
        $before = (array) DB::table('orders')->find($order->id);

        $migration = require database_path('migrations/2026_11_25_120000_add_school_snapshot_to_orders.php');
        $migration->down();
        $migration->up();

        $after = (array) DB::table('orders')->find($order->id);
        $this->assertEquals($currentSchool->id, $after['school_id']);
        $this->assertSame($currentSchool->bin, $after['school_bin']);
        unset($before['school_id'], $before['school_bin'], $after['school_id'], $after['school_bin']);
        $this->assertEquals($before, $after);
    }

    public function test_kazakh_departure_marker_survives_pdf_name_abbreviation(): void
    {
        app()->setLocale('kk');
        $this->assertSame('ауысып кеткен', __('school_transfers.departed'));
        $controller = new \App\Http\Controllers\DashboardController;
        $method = new ReflectionMethod($controller, 'formatPdfStudentName');
        $this->assertSame('Иванов А.С. (ауысып кеткен)',
            $method->invoke($controller, 'Иванов Айдар Сергеевич (ауысып кеткен)'));
        $this->assertSame('Иванов А.С.', $method->invoke($controller, 'Иванов Айдар Сергеевич'));
    }
}
