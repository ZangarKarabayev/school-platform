<?php

namespace Tests\Feature\Services;

use App\Models\MealBenefit;
use App\Models\Order;
use App\Models\Student;
use App\Modules\Organizations\Models\District;
use App\Modules\Organizations\Models\Region;
use App\Modules\Organizations\Models\School;
use App\Services\SocialWallet\FailedTransactionRetryService;
use App\Services\SocialWallet\SocialWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SocialWalletServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_rejections_are_saved_without_warning_even_with_http_200(): void
    {
        config()->set('services.social_wallet.base_url', 'https://wallet.test');
        config()->set('services.social_wallet.username', 'demo');
        config()->set('services.social_wallet.password', 'secret');
        $school = $this->makeSchool();
        $student = Student::query()->create([
            'school_id' => $school->id, 'first_name' => 'Test', 'last_name' => 'Student', 'iin' => '123456789012',
        ]);
        Log::spy();

        $messages = [
            'Невозможно провести транзакцию по ваучеру со статусом Expired/Cancel/Deleted',
            'Указанный ваучер привязан к другой школе',
            'iin не найден',
        ];
        $sequence = Http::sequence();
        foreach ($messages as $message) {
            $sequence->push(['success' => false, 'error_msg' => $message], 200);
        }
        Http::fake(['*' => $sequence]);

        foreach ($messages as $index => $message) {
            $order = Order::query()->create([
                'student_id' => $student->id, 'order_date' => '2026-12-'.sprintf('%02d', $index + 1), 'order_time' => '12:00:00',
            ]);

            $this->assertFalse(app(SocialWalletService::class)->sendMealTransaction($order));
            $this->assertFalse($order->fresh()->transaction_status);
            $this->assertSame('[200] '.$message, $order->fresh()->transaction_error);
            $this->assertFalse(app(FailedTransactionRetryService::class)->isRetryable($order->fresh()->transaction_error));
        }

        Log::shouldNotHaveReceived('warning');
    }

    public function test_unexpected_bad_request_still_produces_a_warning(): void
    {
        config()->set('services.social_wallet.base_url', 'https://wallet.test');
        config()->set('services.social_wallet.username', 'demo');
        config()->set('services.social_wallet.password', 'secret');
        $student = Student::query()->create([
            'school_id' => $this->makeSchool()->id, 'first_name' => 'Test', 'last_name' => 'Student', 'iin' => '123456789012',
        ]);
        $order = Order::query()->create([
            'student_id' => $student->id, 'order_date' => '2026-12-02', 'order_time' => '12:00:00',
        ]);
        Http::fake(['*' => Http::response(['success' => false, 'error_msg' => 'Bad Request'], 400)]);
        Log::spy();

        $this->assertFalse(app(SocialWalletService::class)->sendMealTransaction($order));
        Log::shouldHaveReceived('warning')->once();
        $this->assertTrue(app(FailedTransactionRetryService::class)->isRetryable($order->fresh()->transaction_error));
    }

    public function test_it_syncs_active_vouchers_and_updates_existing_voucher_records(): void
    {
        config()->set('services.social_wallet.base_url', 'https://api.dev.socialwallet.kz');
        config()->set('services.social_wallet.username', 'demo');
        config()->set('services.social_wallet.password', 'secret');

        $school = $this->makeSchool();

        $studentWithExistingVoucher = Student::query()->create([
            'school_id' => $school->id,
            'first_name' => 'Aida',
            'last_name' => 'Existing',
            'iin' => '123456789012',
            'status' => 'active',
        ]);

        $existingVoucher = MealBenefit::query()->create([
            'student_id' => $studentWithExistingVoucher->id,
            'type' => 'voucher',
            'voucher_update_datetime' => now()->subDay(),
        ]);

        $studentWithoutVoucher = Student::query()->create([
            'school_id' => $school->id,
            'first_name' => 'Bota',
            'last_name' => 'Created',
            'iin' => '123456789013',
            'status' => 'active',
        ]);

        MealBenefit::query()->create([
            'student_id' => $studentWithoutVoucher->id,
            'type' => 'paid',
        ]);

        Http::fake([
            'https://api.dev.socialwallet.kz/api/v1/sdu/meal/voucher/list/active*' => function ($request) {
                $page = (int) ($request['page'] ?? 0);

                return $page === 0
                    ? Http::response([
                        'content' => [
                            ['iin' => '123456789012', 'voucherCreatedAt' => '2026-09-08T14:20:20.412301'],
                        ],
                        'last' => false,
                    ], 200)
                    : Http::response([
                        'content' => [
                            ['iin' => '123456789013', 'voucherCreatedAt' => '2026-09-09T08:25:37.450645'],
                            ['iin' => '999999999999', 'voucherCreatedAt' => '2026-09-09T08:40:14.604248'],
                            ['iin' => '123456789012', 'voucherCreatedAt' => '2026-09-08T14:20:20.412301'],
                            ['voucherCreatedAt' => '2026-09-09T08:40:14.604248'],
                        ],
                        'last' => true,
                    ], 200);
            },
        ]);

        $result = app(SocialWalletService::class)->syncActiveVouchersForSchool($school);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => (int) $request['page'] === 1 && $request['schoolBin'] === $school->bin);

        $this->assertSame(3, $result['total']);
        $this->assertSame(2, $result['matched']);
        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(1, $result['unmatched']);

        $this->assertNotNull($existingVoucher->fresh()->voucher_update_datetime);
        $this->assertSame('2026-09-08 14:20:20', $existingVoucher->fresh()->social_wallet_voucher_created_at->format('Y-m-d H:i:s'));
        $this->assertSame(
            '2026-09-09 08:25:37',
            $studentWithoutVoucher->mealBenefits()->where('type', 'voucher')->firstOrFail()->social_wallet_voucher_created_at->format('Y-m-d H:i:s')
        );
        $this->assertTrue(
            MealBenefit::query()
                ->where('student_id', $studentWithoutVoucher->id)
                ->where('type', 'voucher')
                ->exists()
        );
    }

    public function test_absent_iins_are_reset_to_paid_except_susn_and_other_schools(): void
    {
        config()->set('services.social_wallet.base_url', 'https://wallet.test');
        config()->set('services.social_wallet.username', 'demo');
        config()->set('services.social_wallet.password', 'secret');
        $school = $this->makeSchool();
        $students = [];
        foreach (['voucher', 'susn', 'paid', null] as $index => $type) {
            $student = Student::query()->create([
                'school_id' => $school->id, 'first_name' => 'Test', 'last_name' => 'Student',
                'iin' => '12345678901'.$index,
            ]);
            if ($type !== null) {
                $student->mealBenefits()->create(['type' => $type]);
            }
            $students[] = $student;
        }
        $otherStudent = Student::query()->create([
            'first_name' => 'Other', 'last_name' => 'School', 'iin' => '999999999999',
        ]);
        $otherStudent->mealBenefits()->create(['type' => 'voucher']);
        Http::fake(['*' => Http::response(['content' => [], 'last' => true])]);
        $service = app(SocialWalletService::class);

        // An empty filtered list must not revoke vouchers outside the filter.
        $this->assertSame(0, $service->syncActiveVouchersForSchool($school, ['gradeFrom' => 5])['reset']);
        $this->assertSame('voucher', $students[0]->fresh()->latestMealBenefit->type);

        $this->assertSame(2, $service->syncActiveVouchersForSchool($school)['reset']);
        foreach (['paid', 'susn', 'paid', 'paid'] as $index => $expected) {
            $this->assertSame($expected, $students[$index]->fresh()->latestMealBenefit->type);
        }
        $this->assertSame(2, $students[0]->mealBenefits()->count());
        $this->assertSame('voucher', $otherStudent->fresh()->latestMealBenefit->type);
        $this->assertSame(0, $service->syncActiveVouchersForSchool($school)['reset']);
    }

    public function test_school_bulk_action_syncs_selected_schools_and_hides_delete(): void
    {
        $permission = \App\Modules\Access\Models\Permission::query()->create([
            'code' => 'filament.access', 'name' => 'Filament access', 'group' => 'admin',
        ]);
        $role = \App\Modules\Access\Models\Role::query()->create([
            'code' => 'support_admin', 'name' => 'Support Admin', 'is_system' => true,
        ]);
        $role->permissions()->attach($permission->id);
        $user = \App\Models\User::factory()->create();
        $user->roles()->attach($role->id);
        $this->actingAs($user);
        $school = $this->makeSchool();
        $this->mock(SocialWalletService::class, function ($mock) use ($school): void {
            $mock->shouldReceive('syncActiveVouchersForSchool')->once()
                ->with(\Mockery::on(fn ($record) => $record->is($school)))
                ->andReturn(['created' => 2, 'updated' => 3, 'reset' => 1]);
        });

        \Livewire\Livewire::test(\App\Filament\Resources\Schools\Pages\ListSchools::class)
            ->assertTableBulkActionDoesNotExist('delete')
            ->callTableBulkAction('syncMealVouchers', [$school])
            ->assertHasNoActionErrors()
            ->assertNotified(__('social_wallet.sync_finished'));
    }

    private function makeSchool(): School
    {
        $region = Region::query()->create([
            'name' => 'Region',
            'name_ru' => 'Region',
            'name_kk' => 'Region',
            'code' => 'reg-1',
        ]);

        $district = District::query()->create([
            'region_id' => $region->id,
            'name' => 'District',
            'name_ru' => 'District',
            'name_kk' => 'District',
            'code' => 'dist-1',
        ]);

        return School::query()->create([
            'district_id' => $district->id,
            'name' => 'School A',
            'name_ru' => 'School A',
            'name_kk' => 'School A',
            'code' => 'school-a',
            'bin' => '111111111111',
            'address' => 'Address A',
            'is_active' => true,
        ]);
    }
}
