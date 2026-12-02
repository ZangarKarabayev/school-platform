<?php

namespace Tests\Feature\Jobs;

use App\Jobs\DeleteMissingFaceIdStudentJob;
use App\Models\Student;
use App\Services\FaceIDEventService;
use App\Services\Mqtt\MqttService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class DeleteMissingFaceIdStudentJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_student_event_queues_deletion_for_the_source_terminal(): void
    {
        Queue::fake();
        $this->verify('519');

        Queue::assertPushed(DeleteMissingFaceIdStudentJob::class,
            fn ($job) => $job->deviceId === 12345 && $job->studentId === 519);
        $this->assertDatabaseHas('verify_events', ['unique_qr' => '519']);
    }

    public function test_existing_student_without_school_or_class_is_not_deleted(): void
    {
        Queue::fake();
        $student = Student::query()->create(['first_name' => 'Test', 'last_name' => 'Student', 'iin' => '123456789012']);
        $this->verify((string) $student->id);

        Queue::assertNotPushed(DeleteMissingFaceIdStudentJob::class);
    }

    public function test_invalid_notes_do_not_queue_deletion(): void
    {
        Queue::fake();
        $this->verify('519abc');
        $this->verify('0');

        Queue::assertNothingPushed();
    }

    public function test_job_publishes_targeted_batch_deletion(): void
    {
        $mqtt = Mockery::mock(MqttService::class);
        $mqtt->shouldReceive('publish')->once()->with('mqtt/face/12345', Mockery::on(
            fn ($payload) => $payload['operator'] === 'DeletePersons'
                && $payload['PersonNum'] === 1
                && $payload['info']['customId'] === ['519']
                && $payload['DataBegin'] === 'BeginFlag'
                && $payload['DataEnd'] === 'EndFlag'
                && filled($payload['messageId'])
        ));

        (new DeleteMissingFaceIdStudentJob(12345, 519))->handle($mqtt);
    }

    public function test_job_does_not_delete_a_student_that_now_exists(): void
    {
        $student = Student::query()->create(['first_name' => 'Test', 'last_name' => 'Student', 'iin' => '123456789012']);
        $mqtt = Mockery::mock(MqttService::class);
        $mqtt->shouldNotReceive('publish');

        (new DeleteMissingFaceIdStudentJob(12345, $student->id))->handle($mqtt);
    }

    private function verify(string $notes): void
    {
        FaceIDEventService::handle([
            'operator' => 'VerifyPush',
            'info' => ['DeviceID' => 12345, 'Notes' => $notes, 'CreateTime' => '2026-12-02 13:09:49'],
        ]);
    }
}
