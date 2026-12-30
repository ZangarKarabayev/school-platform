<?php

namespace App\Modules\Identity\Application\Actions;

use App\Modules\Identity\Application\DTO\PhoneLoginData;
use App\Modules\Identity\Infrastructure\Messaging\WhatsAppOtpSender;
use App\Modules\Identity\Models\OtpCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class StartPhoneLoginAction
{
    public function __construct(private readonly WhatsAppOtpSender $sender) {}

    public function execute(PhoneLoginData $data): array
    {
        $sendViaWhatsApp = $this->sender->isConfigured();
        abort_unless($sendViaWhatsApp || app()->environment(['local', 'testing']), 503, 'WhatsApp delivery is not configured.');

        $otpLength = (int) config('services.phone_auth.otp_length', 6);
        $code = str_pad((string) random_int(0, (10 ** $otpLength) - 1), $otpLength, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes((int) config('services.phone_auth.otp_ttl_minutes', 5));

        DB::transaction(function () use ($data, $code, $expiresAt, $sendViaWhatsApp): void {
            OtpCode::query()
                ->where('phone', $data->phone)
                ->where('purpose', $data->purpose)
                ->delete();

            OtpCode::query()->create([
                'phone' => $data->phone,
                'purpose' => $data->purpose,
                'code' => Hash::make($code),
                'expires_at' => $expiresAt,
            ]);

            if ($sendViaWhatsApp) {
                $this->sender->send($data->phone, $code);
            }
        });

        $result = [
            'phone' => $data->phone,
            'purpose' => $data->purpose,
            'status' => 'pending_otp',
            'expires_at' => $expiresAt->toIso8601String(),
        ];

        if (! $sendViaWhatsApp && app()->environment(['local', 'testing'])) {
            $result['debug_code'] = $code;
        }

        return $result;
    }
}
