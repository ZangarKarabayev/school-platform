<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\StudentPhotoStatuses\Pages\ListStudentPhotoStatuses;
use App\Filament\Resources\StudentPhotoStatuses\StudentPhotoStatusResource;
use App\Jobs\SyncFaceIdStudentsJob;
use App\Models\AcademicClass;
use App\Models\Student;
use App\Models\StudentPhotoSync;
use App\Models\Terminal;
use App\Models\User;
use App\Modules\Organizations\Models\School;
use App\Services\Mqtt\MqttService;
use App\Services\Mqtt\TerminalPhoto;
use App\Services\Students\StudentPhotoSyncService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use PhpMqtt\Client\MqttClient;
use Tests\TestCase;

class StudentPhotoSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-04 12:00:00'));
    }

    private function student(): Student
    {
        return Student::create(['first_name' => 'PhotoStudent', 'photo' => 'photos/current.jpg']);
    }

    private function ack(string $messageId, string $code = '200'): array
    {
        return ['operator' => 'EditPerson-Ack', 'messageId' => $messageId, 'code' => $code,
            'info' => ['result' => $code === '200' ? 'ok' : 'error', 'detail' => 'Invalid face']];
    }

    private function school(): School
    {
        $region = \App\Modules\Organizations\Models\Region::create(['name_ru' => 'Region', 'code' => 'photo-region']);
        $district = \App\Modules\Organizations\Models\District::create(['region_id' => $region->id, 'name_ru' => 'District', 'code' => 'photo-district']);

        return School::create(['district_id' => $district->id, 'name_ru' => 'Photo School', 'code' => 'photo-school']);
    }

    public function test_send_acceptance_is_correlated_by_message_and_terminal_and_is_idempotent(): void
    {
        $student = $this->student();
        $tracker = app(StudentPhotoSyncService::class);
        $sync = $tracker->prepare($student, '123', 'message-1');
        $tracker->sent($sync);
        $sentAt = now();
        $this->travel(5)->seconds();

        $this->assertNull($tracker->acknowledge('other-terminal', $this->ack('message-1')));
        $this->assertNull($tracker->acknowledge('123', $this->ack('unknown')));
        $this->assertNull($tracker->acknowledge('123', ['operator' => 'EditPerson-Ack']));
        $accepted = $tracker->acknowledge('123', $this->ack('message-1'));
        $this->assertSame('accepted', $accepted->status);
        $this->assertTrue($accepted->sent_at->equalTo($sentAt));
        $this->assertTrue($accepted->accepted_at->equalTo(now()));
        $this->assertTrue($student->refresh()->photo_synced_at->equalTo(now()));

        $acceptedAt = now();
        $this->travel(5)->seconds();
        $tracker->acknowledge('123', $this->ack('message-1'));
        $this->assertTrue($sync->refresh()->accepted_at->equalTo($acceptedAt));
    }

    public function test_rejection_and_late_ack_do_not_confirm_new_photo(): void
    {
        $student = $this->student();
        $tracker = app(StudentPhotoSyncService::class);
        $rejected = $tracker->prepare($student, '123', 'rejected');
        $tracker->sent($rejected);
        $tracker->acknowledge('123', $this->ack('rejected', '464'));
        $this->assertSame('rejected', $rejected->refresh()->status);
        $this->assertNull($rejected->accepted_at);
        $this->assertSame('464', $rejected->response_code);
        $this->assertSame('Invalid face', $rejected->error);

        $old = $tracker->prepare($student, '123', 'old-photo');
        $this->travel(5)->seconds();
        $student->update(['photo' => 'photos/new.jpg']);
        // ACK may arrive before the publisher finishes; sent() must not overwrite it.
        $tracker->acknowledge('123', $this->ack('old-photo'));
        $tracker->sent($old);
        $this->assertSame('accepted', $old->refresh()->status);
        $this->assertNull($student->refresh()->photo_synced_at);
    }

    public function test_mqtt_publish_records_send_and_connection_failure(): void
    {
        $student = $this->student();
        $this->mock(TerminalPhoto::class)->shouldReceive('encode')->twice()->andReturn('encoded-photo');
        $mqtt = Mockery::mock(MqttClient::class);
        $mqtt->shouldReceive('publish')->once()->with('mqtt/face/123', Mockery::type('string'), 1);
        $mqtt->shouldReceive('disconnect')->once();
        $service = Mockery::mock(MqttService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('connect')->once()->andReturn($mqtt);
        $id = $service->sendEditPersonFromVendorSpec(['pic' => base64_encode('photo'), 'customId' => (string) $student->id], '123', $student);
        $this->assertDatabaseHas('student_photo_syncs', ['message_id' => $id, 'status' => 'sent']);

        $service->shouldReceive('connect')->once()->andThrow(new \RuntimeException('Broker unavailable'));
        try {
            $service->sendEditPersonFromVendorSpec(['pic' => base64_encode('photo')], '123', $student);
            $this->fail('Expected connection failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Broker unavailable', $exception->getMessage());
        }
        $this->assertDatabaseHas('student_photo_syncs', ['student_id' => $student->id, 'status' => 'not_sent', 'sent_at' => null, 'error' => 'Broker unavailable']);
    }

    public function test_page_shows_every_student_and_terminal_with_filters_and_photo_version(): void
    {
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $school = $this->school();
        Terminal::create(['school_id' => $school->id, 'device_id' => 123]);
        Terminal::create(['school_id' => $school->id, 'device_id' => 456]);
        $student = $this->student();
        $student->update(['school_id' => $school->id]);
        $withoutPhoto = Student::create(['first_name' => 'NoPhoto']);
        $tracker = app(StudentPhotoSyncService::class);
        $old = $tracker->prepare($student, '456', 'old');
        $tracker->sent($old);
        $tracker->acknowledge('456', $this->ack('old'));
        $this->travel(5)->seconds();
        $student->update(['photo' => 'photos/new.jpg']);
        $sync = $tracker->prepare($student, '123', 'current');
        $tracker->sent($sync);
        $tracker->acknowledge('123', $this->ack('current'));

        // Non-numeric journal IDs must not break comparison with numeric terminal IDs.
        $unknownDevice = $tracker->prepare($student, 'unknown-device', 'unknown-device-message');
        $tracker->sent($unknownDevice);

        $rows = StudentPhotoStatusResource::getEloquentQuery()->orderBy('terminals.device_id')->get();
        $this->assertSame(2, StudentPhotoStatusResource::getEloquentQuery()->count());
        $this->assertCount(2, $rows);
        $this->assertNull($rows->firstWhere('id', $withoutPhoto->id));
        $studentRows = $rows->where('id', $student->id)->values();
        $this->assertSame(['accepted', 'not_sent'], $studentRows->pluck('sync_status')->all());

        Livewire::test(ListStudentPhotoStatuses::class)
            ->assertSee('PhotoStudent')->assertDontSee('NoPhoto')
            ->assertSee(__('photo_sync.statuses.accepted'))
            ->filterTable('status', 'accepted')
            ->assertSee('PhotoStudent')->assertDontSee('NoPhoto')
            ->resetTableFilters()->filterTable('terminal', '456')
            ->assertSee(__('photo_sync.statuses.not_sent'))->assertDontSee('NoPhoto')
            ->resetTableFilters()->searchTable('NoPhoto')
            ->assertDontSee('PhotoStudent');

        $student->forceDelete();
        $this->assertSame(0, StudentPhotoSync::where('student_id', $student->id)->count());
    }

    public function test_page_includes_september_first_and_excludes_older_or_undated_photos(): void
    {
        $school = $this->school();
        Terminal::create(['school_id' => $school->id, 'device_id' => 123]);
        $old = Student::create(['first_name' => 'Old', 'photo' => 'old.jpg']);
        $old->forceFill(['photo_updated_at' => '2026-08-31 23:59:59'])->save();
        $boundary = Student::create(['first_name' => 'September', 'photo' => 'september.jpg']);
        $boundary->forceFill(['photo_updated_at' => '2026-09-01 00:00:00'])->save();
        $current = $this->student();
        $undated = Student::create(['first_name' => 'Undated', 'photo' => 'undated.jpg']);
        $undated->forceFill(['photo_updated_at' => null])->save();
        Student::query()->update(['school_id' => $school->id]);

        $ids = StudentPhotoStatusResource::getEloquentQuery()->pluck('students.id')->all();
        $this->assertEqualsCanonicalizing([$boundary->id, $current->id], $ids);
    }

    public function test_job_sends_bounded_batches_and_continues_without_skipping_students_after_ack(): void
    {
        Queue::fake([SyncFaceIdStudentsJob::class]);
        config(['mqtt.server_ip' => '127.0.0.1']);
        $school = $this->school();
        $classroom = AcademicClass::create(['grade' => 1, 'letter' => 'A']);
        Storage::disk('public')->put('photos/batch.jpg', 'photo-content');
        $ids = [];
        for ($i = 0; $i < SyncFaceIdStudentsJob::BATCH_SIZE + 2; $i++) {
            $ids[] = Student::create(['first_name' => 'Batch '.$i, 'photo' => 'photos/batch.jpg',
                'school_id' => $school->id, 'classroom_id' => $classroom->id])->id;
        }

        $sentIds = [];
        $tracker = app(StudentPhotoSyncService::class);
        $mqtt = Mockery::mock(MqttService::class);
        $mqtt->shouldReceive('configureHttpVerifySubscription')->once()->andReturn('config-id');
        $mqtt->shouldReceive('configureSysTime')->once()->andReturn('time-id');
        $mqtt->shouldReceive('sendEditPersonFromVendorSpec')->times(count($ids))
            ->andReturnUsing(function (array $info, string $terminalId, Student $student) use (&$sentIds, $tracker): string {
                $sentIds[] = $student->id;
                $message = 'batch-'.$student->id;
                $sync = $tracker->prepare($student, $terminalId, $message);
                $tracker->sent($sync);
                $tracker->acknowledge($terminalId, $this->ack($message));

                return $message;
            });

        $initial = (new SyncFaceIdStudentsJob($school->id, '123'))->onConnection('database')->onQueue('photo-test');
        $initial->handle($mqtt);
        $this->assertSame(array_slice($ids, 0, SyncFaceIdStudentsJob::BATCH_SIZE), $sentIds);
        $continuation = null;
        Queue::assertPushed(SyncFaceIdStudentsJob::class, function ($job) use (&$continuation, $ids, $initial): bool {
            $continuation = $job;

            return $job->afterStudentId === $ids[SyncFaceIdStudentsJob::BATCH_SIZE - 1]
                && $job->forcedTerminalId === '123' && $job->connection === 'database'
                && $job->queue === 'photo-test' && $job->uniqueId() !== $initial->uniqueId();
        });
        $continuation->handle($mqtt);
        $this->assertSame($ids, $sentIds);
        Queue::assertPushed(SyncFaceIdStudentsJob::class, 1);
    }

    public function test_live_progress_counts_current_deliveries_respects_search_and_terminal_and_ignores_status_filter(): void
    {
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $school = $this->school();
        Terminal::create(['school_id' => $school->id, 'device_id' => 123]);
        Terminal::create(['school_id' => $school->id, 'device_id' => 456]);
        $students = [];
        for ($i = 0; $i < 4; $i++) {
            $students[] = Student::create(['first_name' => 'ProgressStudent'.$i, 'school_id' => $school->id, 'photo' => 'progress-'.$i.'.jpg']);
        }
        $tracker = app(StudentPhotoSyncService::class);
        foreach (array_slice($students, 0, 3) as $i => $student) {
            $sync = $tracker->prepare($student, '123', 'progress-'.$i);
            $tracker->sent($sync);
            if ($i !== 1) {
                $tracker->acknowledge('123', $this->ack('progress-'.$i, $i === 0 ? '200' : '464'));
            }
        }
        Student::create(['first_name' => 'NoTerminalStudent', 'photo' => 'other.jpg']);
        $schoolWithoutTerminal = School::create(['district_id' => $school->district_id, 'name_ru' => 'No terminal', 'code' => 'no-terminal']);
        Student::create(['first_name' => 'SchoolWithoutTerminalStudent', 'school_id' => $schoolWithoutTerminal->id, 'photo' => 'other.jpg']);
        $deleted = Student::create(['first_name' => 'DeletedStudent', 'school_id' => $school->id, 'photo' => 'deleted.jpg']);
        $deleted->delete();

        $page = Livewire::test(ListStudentPhotoStatuses::class)
            ->assertDontSee('NoTerminalStudent')
            ->assertDontSee('SchoolWithoutTerminalStudent')
            ->assertDontSee('DeletedStudent')
            ->assertSee(__('photo_sync.progress.title'))
            ->assertSee('role="progressbar"', escape: false);
        $progress = $page->instance()->getPhotoSyncProgress();
        $this->assertSame(8, $progress['total']);
        $this->assertSame(['not_sent' => 5, 'sent' => 1, 'accepted' => 1, 'rejected' => 1, 'no_photo' => 0], $progress['counts']);
        $this->assertSame(37.5, $progress['dispatch_percent']);

        $page->filterTable('school', $school->id);
        $this->assertSame(8, $page->instance()->getPhotoSyncProgress()['total']);
        $page->filterTable('terminal', '123')->filterTable('status', 'accepted');
        $progress = $page->instance()->getPhotoSyncProgress();
        $this->assertSame(4, $progress['total']);
        $this->assertEquals(75, $progress['dispatch_percent']);
        $this->assertEquals(25, $progress['accepted_percent']);

        $tracker->acknowledge('123', $this->ack('progress-1'));
        $page->call('$refresh');
        $progress = $page->instance()->getPhotoSyncProgress();
        $this->assertSame(2, $progress['counts']['accepted']);
        $this->assertSame(0, $progress['counts']['sent']);
        $this->assertEquals(50, $progress['accepted_percent']);

        $page->searchTable('progressstudent0');
        $this->assertSame(1, $page->instance()->getPhotoSyncProgress()['total']);
        $this->assertEquals(100, $page->instance()->getPhotoSyncProgress()['accepted_percent']);
        $page->searchTable('does-not-exist');
        $this->assertSame(0, $page->instance()->getPhotoSyncProgress()['total']);
        $this->assertEquals(0, $page->instance()->getPhotoSyncProgress()['dispatch_percent']);
    }

    public function test_terminal_lock_blocks_same_terminal_batches_but_allows_other_terminals(): void
    {
        $school = $this->school();
        Terminal::create(['school_id' => $school->id, 'device_id' => 123]);
        $initial = new SyncFaceIdStudentsJob($school->id, '123');
        $blockedJobs = [
            new SyncFaceIdStudentsJob($school->id, '123', 1200, 100),
            new SyncFaceIdStudentsJob($school->id),
            new SyncFaceIdStudentsJob($school->id + 1, '123'),
        ];
        $ranDifferentTerminal = false;
        $initial->middleware()[0]->handle($initial, function () use ($school, $blockedJobs, &$ranDifferentTerminal): void {
            foreach ($blockedJobs as $blocked) {
                $queued = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
                $queued->shouldReceive('release')->once()->with(15);
                $blocked->setJob($queued);
                $blocked->middleware()[0]->handle($blocked, fn () => $this->fail('Same-terminal batches must wait'));
            }

            $other = new SyncFaceIdStudentsJob($school->id, '456');
            $other->middleware()[0]->handle($other, function () use (&$ranDifferentTerminal): void {
                $ranDifferentTerminal = true;
            });
        });
        $this->assertTrue($ranDifferentTerminal);

        // Once the first batch finishes, its continuation can acquire the terminal lock.
        $ranContinuation = false;
        $continuation = new SyncFaceIdStudentsJob($school->id, '123', 1200, 100);
        $continuation->middleware()[0]->handle($continuation, function () use (&$ranContinuation): void {
            $ranContinuation = true;
        });
        $this->assertTrue($ranContinuation);

        // Exceptions must release the terminal as well, so a retry can make progress.
        try {
            $initial->middleware()[0]->handle($initial, fn () => throw new \RuntimeException('Send failed'));
        } catch (\RuntimeException $exception) {
            $this->assertSame('Send failed', $exception->getMessage());
        }
        $ranAfterFailure = false;
        $initial->middleware()[0]->handle($initial, function () use (&$ranAfterFailure): void {
            $ranAfterFailure = true;
        });
        $this->assertTrue($ranAfterFailure);
    }

    public function test_job_checks_acceptance_for_the_target_terminal_and_current_photo(): void
    {
        config(['mqtt.server_ip' => '127.0.0.1']);
        $school = $this->school();
        $classroom = AcademicClass::create(['grade' => 1, 'letter' => 'A']);
        $older = Student::create(['first_name' => 'BeforeSeptember', 'photo' => 'photos/august.jpg',
            'school_id' => $school->id, 'classroom_id' => $classroom->id]);
        $older->forceFill(['photo_updated_at' => '2026-08-31 23:59:59'])->save();
        Storage::disk('public')->put($older->photo, 'old-photo-content');
        $student = $this->student();
        $student->update(['school_id' => $school->id, 'classroom_id' => $classroom->id]);
        Storage::disk('public')->put($student->photo, 'photo-content');
        $tracker = app(StudentPhotoSyncService::class);
        $sync = $tracker->prepare($student, '123', 'accepted-first-terminal');
        $tracker->sent($sync);
        $tracker->acknowledge('123', $this->ack('accepted-first-terminal'));
        $this->assertNotNull($student->refresh()->photo_synced_at);

        $mqtt = Mockery::mock(MqttService::class);
        $mqtt->shouldReceive('configureHttpVerifySubscription')->times(3)->andReturn('config-id');
        $mqtt->shouldReceive('configureSysTime')->times(3)->andReturn('time-id');
        $mqtt->shouldReceive('sendEditPersonFromVendorSpec')->once()
            ->with(Mockery::type('array'), '456', Mockery::on(fn (Student $sent) => $sent->id === $student->id))
            ->andReturn('second-terminal');
        (new SyncFaceIdStudentsJob($school->id, '456'))->handle($mqtt);
        // This terminal has already accepted this version: do not send it again.
        (new SyncFaceIdStudentsJob($school->id, '123'))->handle($mqtt);

        $this->travel(5)->seconds();
        $student->update(['photo' => 'photos/new-version.jpg']);
        Storage::disk('public')->put($student->photo, 'new-photo-content');
        $mqtt->shouldReceive('sendEditPersonFromVendorSpec')->once()
            ->with(Mockery::type('array'), '123', Mockery::on(fn (Student $sent) => $sent->photo === 'photos/new-version.jpg'))
            ->andReturn('new-version');
        (new SyncFaceIdStudentsJob($school->id, '123'))->handle($mqtt);
    }
}
