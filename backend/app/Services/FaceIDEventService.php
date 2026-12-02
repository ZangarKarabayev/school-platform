<?php

namespace App\Services;

use App\Jobs\DeleteMissingFaceIdStudentJob;
use App\Jobs\SendSocialWalletTransactionJob;
use App\Models\Order;
use App\Models\Student;
use App\Models\Terminal;
use App\Models\VerifyEvent;
use App\Modules\Organizations\Models\School;
use App\Services\Orders\OrderEligibilityService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class FaceIDEventService
{
    public static function handle(array $data): void
    {
        $operator = $data['operator'] ?? null;

        if (! $operator) {
            throw new \InvalidArgumentException('Missing operator field.');
        }

        match ($operator) {
            'VerifyPush' => self::handleVerify($data),
            'HeartBeat' => self::handleHeartBeat($data),
            default => null,
        };
    }

    protected static function handleVerify(array $data): void
    {
        $info = self::normalizeInfo($data);
        $deviceId = self::nullableInt($info['DeviceID'] ?? null);
        $notes = trim((string) ($info['Notes'] ?? ''));
        $studentId = ctype_digit($notes) && (int) $notes > 0 ? (int) $notes : null;

        if ($studentId === null) {
            Log::warning('FaceID verify skipped: invalid student_id in Notes', [
                'device_id' => $deviceId,
                'payload' => $info,
            ]);

            return;
        }

        $createTime = self::parseTimestamp($info['CreateTime'] ?? null);
        if ($createTime->isBefore(Carbon::parse('2026-01-01'))) {
            Log::warning('FaceID verify skipped: create_time too old', [
                'device_id' => $deviceId,
                'student_id' => $studentId,
                'create_time' => $createTime->toDateTimeString(),
            ]);

            return;
        }

        $school = self::resolveSchoolByAddress($info['Address'] ?? null);

        $verifyEvent = VerifyEvent::query()->updateOrCreate(
            [
                'device_id' => $deviceId,
                'unique_qr' => (string) $studentId,
                'create_time' => $createTime,
            ],
            [
                'person_id' => self::nullableInt($info['PersonID'] ?? null),
                'name' => self::nullableString($info['Name'] ?? null),
                'verify_status' => self::nullableInt($info['VerifyStatus'] ?? null),
                // Only explicit directions are accepted; verification status is not a direction.
                'direction' => in_array($info['Direction'] ?? null, ['entry', 'exit'], true)
                    ? $info['Direction'] : null,
                'bin' => self::resolveBin($info['Address'] ?? null) ?? 'no data',
            ],
        );

        $terminal = self::upsertTerminal($info, $school?->id, $createTime);

        $student = Student::query()
            ->with(['classroom', 'latestMealBenefit', 'enrollments.classroom'])
            ->find($studentId);

        if (! $student || ! $student->classroom_id || ! $student->school_id) {
            Log::warning('FaceID verify saved without matched student', [
                'verify_event_id' => $verifyEvent->id,
                'student_id' => $studentId,
                'student_found' => (bool) $student,
                'classroom_id' => $student?->classroom_id,
                'school_id' => $student?->school_id,
            ]);

            if (! $student && $deviceId !== null && $deviceId > 0) {
                DeleteMissingFaceIdStudentJob::dispatch($deviceId, $studentId);
            }

            return;
        }

        if ($school !== null && (int) $student->school_id !== (int) $school->id) {
            Log::warning('FaceID verify student does not belong to terminal school', [
                'verify_event_id' => $verifyEvent->id,
                'student_id' => $student->id,
                'student_school_id' => $student->school_id,
                'terminal_school_id' => $school->id,
            ]);

            return;
        }

        $resolvedSchoolYear = filled($student->school_year)
            ? $student->school_year
            : self::resolveDefaultSchoolYear($createTime->toDateString());

        $eligibility = app(OrderEligibilityService::class)->evaluate(
            $student,
            $resolvedSchoolYear,
            $createTime,
            $school?->id,
        );
        $grade = $eligibility['grade'] ?? 0;
        $orderCalendarService = app(OrderCalendarService::class);
        $resolvedClassroomId = $eligibility['classroom_id'] ?? $student->classroom_id;

        if (! $eligibility['eligible']) {
            return;
        }

        if ($orderCalendarService->isBlockedOrderDate($createTime, $grade)) {
            return;
        }

        $order = Order::query()->firstOrCreate(
            [
                'student_id' => $student->id,
                'order_date' => $createTime->toDateString(),
            ],
            [
                'school_year' => $resolvedSchoolYear,
                'classroom_id' => $resolvedClassroomId,
                'created_by_user_id' => null,
                'created_by_terminal_id' => $terminal?->id,
                'order_time' => $createTime->format('H:i:s'),
                'status' => 'created',
                'transaction_status' => null,
                'transaction_error' => null,
            ],
        );

        if ($order->wasRecentlyCreated) {
            SendSocialWalletTransactionJob::dispatch($order->id);
        }
    }

    protected static function handleHeartBeat(array $data): void
    {
        $info = self::normalizeInfo($data);
        $school = self::resolveSchoolByAddress($info['Address'] ?? null);
        $time = self::parseTimestamp($info['Time'] ?? null);

        self::upsertTerminal($info, $school?->id, $time);
    }

    protected static function normalizeInfo(array $data): array
    {
        $info = $data['info'] ?? $data;

        if (is_string($info)) {
            $decoded = json_decode($info, true);

            return is_array($decoded) ? $decoded : [];
        }

        return is_array($info) ? $info : [];
    }

    protected static function upsertTerminal(array $info, ?int $schoolId, Carbon $time): ?Terminal
    {
        $deviceId = self::nullableInt($info['DeviceID'] ?? null);
        if ($deviceId === null) {
            return null;
        }

        $attributes = [
            'ip' => self::nullableString($info['Ip'] ?? null),
            'mac_addr' => self::nullableString($info['MacAddr'] ?? null),
            'time' => $time,
        ];

        if ($schoolId !== null) {
            $attributes['school_id'] = $schoolId;
        }

        return Terminal::query()->updateOrCreate(
            ['device_id' => $deviceId],
            $attributes,
        );
    }

    protected static function resolveSchoolByAddress(mixed $address): ?School
    {
        $bin = self::resolveBin($address);
        if ($bin === null) {
            return null;
        }

        return School::query()->where('bin', $bin)->first();
    }

    protected static function resolveBin(mixed $address): ?string
    {
        $value = trim((string) $address);
        if ($value === '') {
            return null;
        }

        $normalized = preg_replace('/\D+/', '', $value);

        return $normalized !== '' ? $normalized : $value;
    }

    protected static function resolveDefaultSchoolYear(string $orderDate): string
    {
        $date = Carbon::parse($orderDate);
        $startYear = $date->month >= 9 ? $date->year : $date->year - 1;

        return $startYear.'-'.($startYear + 1);
    }

    protected static function parseTimestamp(mixed $value): Carbon
    {
        return $value ? Carbon::parse($value, config('app.timezone')) : now();
    }

    protected static function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    protected static function nullableString(mixed $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }
}
