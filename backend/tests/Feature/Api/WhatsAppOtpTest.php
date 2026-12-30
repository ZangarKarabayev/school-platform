<?php

namespace Tests\Feature\Api;

use App\Models\Student;
use App\Modules\Identity\Models\OtpCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsAppOtpTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://graph.facebook.com/v25.0/1413672575172877/messages';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.whatsapp' => [
            'api_version' => 'v25.0',
            'phone_number_id' => '1413672575172877',
            'access_token' => 'test-whatsapp-token',
            'template_name' => 'otp_verification',
            'template_language' => 'ru',
        ]]);
    }

    public function test_parent_receives_a_template_code_and_can_log_in_in_production(): void
    {
        $this->freezeTime();
        $this->app->detectEnvironment(fn () => 'production');
        $student = Student::query()->create(['first_name' => 'Child']);
        $student->parents()->create(['phone' => '+77073659975']);
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.test']]])]);

        $this->postJson('/api/mobile/v1/auth/phone/request-otp', ['phone' => '8 (707) 365-99-75'])
            ->assertAccepted()->assertJsonPath('phone', '+77073659975')->assertJsonMissingPath('debug_code');

        Http::assertSentCount(1);
        $request = Http::recorded()[0][0];
        $code = $request['template']['components'][0]['parameters'][0]['text'];
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);
        $this->assertSame(self::ENDPOINT, $request->url());
        $this->assertSame('POST', $request->method());
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-whatsapp-token'));
        $this->assertSame([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => '77073659975',
            'type' => 'template',
            'template' => [
                'name' => 'otp_verification',
                'language' => ['code' => 'ru'],
                'components' => [
                    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $code]]],
                    ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $code]]],
                ],
            ],
        ], $request->data());

        $otp = OtpCode::query()->sole();
        $this->assertNotSame($code, $otp->code);
        $this->assertTrue(Hash::check($code, $otp->code));
        $this->assertTrue($otp->expires_at->equalTo(now()->addMinutes(5)->startOfSecond()));

        $payload = ['phone' => '+77073659975', 'code' => $code];
        $this->postJson('/api/mobile/v1/auth/phone/verify-otp', $payload)
            ->assertOk()->assertJsonPath('user.roles', ['parent']);
        $this->postJson('/api/mobile/v1/auth/phone/verify-otp', $payload)->assertUnprocessable();
    }

    public function test_configured_local_delivery_does_not_expose_the_code(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.test']]])]);

        $this->postJson('/api/mobile/v1/auth/phone/request-otp', ['phone' => '+77073659975'])
            ->assertAccepted()->assertJsonMissingPath('debug_code');
        Http::assertSentCount(1);
    }

    public static function unsuccessfulResponses(): array
    {
        return [
            'invalid token' => [401, ['error' => ['code' => 190]]],
            'template rejected' => [400, ['error' => ['code' => 132001]]],
            'rate limited' => [429, ['error' => ['code' => 130429]]],
            'upstream unavailable' => [500, ['error' => ['code' => 1]]],
            'missing message ID' => [200, ['messages' => []]],
            'empty message ID' => [200, ['messages' => [['id' => '']]]],
        ];
    }

    #[DataProvider('unsuccessfulResponses')]
    public function test_failed_delivery_returns_503_and_does_not_create_a_code(int $status, array $body): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        Http::fake([self::ENDPOINT => Http::response($body, $status)]);

        $this->postJson('/api/mobile/v1/auth/phone/request-otp', ['phone' => '+77073659975'])
            ->assertStatus(503)->assertJsonPath('message', 'WhatsApp delivery is temporarily unavailable.')
            ->assertJsonMissingPath('debug_code');
        $this->assertDatabaseCount('otp_codes', 0);
        Http::assertSentCount(1);
    }

    public function test_connection_failure_does_not_replace_the_previous_code(): void
    {
        $otp = OtpCode::query()->create([
            'phone' => '+77073659975', 'purpose' => 'login',
            'code' => Hash::make('123456'), 'expires_at' => now()->addMinutes(5),
        ]);
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        $this->postJson('/api/mobile/v1/auth/phone/request-otp', ['phone' => $otp->phone])->assertStatus(503);
        $this->assertDatabaseCount('otp_codes', 1);
        $this->assertDatabaseHas('otp_codes', ['id' => $otp->id, 'code' => $otp->code]);
    }

    public function test_successful_resend_replaces_the_previous_code(): void
    {
        $otp = OtpCode::query()->create([
            'phone' => '+77073659975', 'purpose' => 'login',
            'code' => Hash::make('123456'), 'expires_at' => now()->addMinutes(5),
        ]);
        Http::fake([self::ENDPOINT => Http::response(['messages' => [['id' => 'wamid.test']]])]);

        $this->postJson('/api/mobile/v1/auth/phone/request-otp', ['phone' => $otp->phone])->assertAccepted();
        $code = Http::recorded()[0][0]['template']['components'][0]['parameters'][0]['text'];
        $this->assertDatabaseCount('otp_codes', 1);
        $this->assertDatabaseMissing('otp_codes', ['id' => $otp->id]);
        $this->assertTrue(Hash::check($code, OtpCode::query()->sole()->code));
    }

    public function test_incomplete_configuration_is_rejected_in_production_without_http_calls(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['services.whatsapp.phone_number_id' => null]);
        Http::fake();

        $this->postJson('/api/mobile/v1/auth/phone/request-otp', ['phone' => '+77073659975'])
            ->assertStatus(503)->assertJsonPath('message', 'WhatsApp delivery is not configured.');
        $this->assertDatabaseCount('otp_codes', 0);
        Http::assertNothingSent();
    }
}
