<?php

namespace App\Jobs;

use App\Models\Student;
use App\Services\Mqtt\MqttService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DeleteMissingFaceIdStudentJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public int $deviceId, public int $studentId) {}

    public function handle(MqttService $mqtt): void
    {
        // Recheck in case the student was restored while this job was queued.
        if ($this->deviceId <= 0 || $this->studentId <= 0
            || Student::query()->whereKey($this->studentId)->exists()) {
            return;
        }

        $messageId = (string) Str::uuid();
        $mqtt->publish("mqtt/face/{$this->deviceId}", [
            'messageId' => $messageId,
            'DataBegin' => 'BeginFlag',
            'operator' => 'DeletePersons',
            'PersonNum' => 1,
            'info' => ['customId' => [(string) $this->studentId]],
            'DataEnd' => 'EndFlag',
        ]);

        Log::info('FaceID missing student deletion command published', [
            'device_id' => $this->deviceId,
            'student_id' => $this->studentId,
            'message_id' => $messageId,
        ]);
    }
}
