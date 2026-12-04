<?php

namespace App\Services\Students;

use App\Models\Student;
use App\Models\StudentPhotoSync;
use Illuminate\Support\Facades\DB;

class StudentPhotoSyncService
{
    public function prepare(Student $student, string $terminalId, string $messageId): StudentPhotoSync
    {
        return StudentPhotoSync::create([
            'student_id' => $student->id,
            'terminal_device_id' => $terminalId,
            'message_id' => $messageId,
            'photo_path' => $student->photo,
            'photo_updated_at' => $student->photo_updated_at,
            'status' => 'not_sent',
        ]);
    }

    public function sent(StudentPhotoSync $sync): void
    {
        // ACK can arrive before publish returns. Preserve its result and timestamp.
        StudentPhotoSync::whereKey($sync->id)->whereNull('sent_at')->update(['sent_at' => now()]);
        StudentPhotoSync::whereKey($sync->id)->whereNull('responded_at')->update(['status' => 'sent', 'error' => null]);
    }

    public function failed(StudentPhotoSync $sync, string $error): void
    {
        StudentPhotoSync::whereKey($sync->id)->whereNull('responded_at')->whereNull('sent_at')
            ->update(['status' => 'not_sent', 'error' => $error]);
    }

    public function acknowledge(string $terminalId, array $data): ?StudentPhotoSync
    {
        if (($data['operator'] ?? null) !== 'EditPerson-Ack') {
            return null;
        }

        $messageId = $data['messageId'] ?? ($data['info']['messageId'] ?? null);
        if (! is_scalar($messageId) || (string) $messageId === '') {
            return null;
        }

        return DB::transaction(function () use ($terminalId, $messageId, $data): ?StudentPhotoSync {
            $sync = StudentPhotoSync::where('terminal_device_id', $terminalId)
                ->where('message_id', (string) $messageId)->lockForUpdate()->first();
            if (! $sync || $sync->responded_at !== null) {
                return $sync;
            }

            $code = (string) ($data['code'] ?? '');
            $accepted = $code === '200' && ($data['info']['result'] ?? '') === 'ok';
            $sync->update([
                'status' => $accepted ? 'accepted' : 'rejected',
                'sent_at' => $sync->sent_at ?? $sync->created_at,
                'accepted_at' => $accepted ? now() : null,
                'responded_at' => now(),
                'response_code' => $code,
                'error' => $accepted ? null : (string) ($data['info']['detail'] ?? $data['info']['result'] ?? $code),
            ]);

            if ($accepted) {
                // Conditional update prevents late ACKs from confirming a newer photo.
                Student::whereKey($sync->student_id)->where('photo', $sync->photo_path)
                    ->where('photo_updated_at', $sync->photo_updated_at)
                    ->update(['photo_synced_at' => $sync->accepted_at]);
            }

            return $sync;
        });
    }
}
