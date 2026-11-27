<?php

namespace Tests\Unit;

use App\Services\Mqtt\MqttService;
use App\Services\Mqtt\TerminalPhoto;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class TerminalPhotoTest extends TestCase
{
    public function test_large_photo_is_resized_and_encoded_with_room_for_command_metadata(): void
    {
        $image = imagecreatetruecolor(2400, 1600);
        // High frequency detail exercises the byte limit as well as the pixel limit.
        for ($y = 0; $y < 1600; $y++) {
            for ($x = 0; $x < 2400; $x++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($image);
        $binary = ob_get_clean();
        imagedestroy($image);

        $encoded = (new TerminalPhoto)->encode($binary);
        $jpeg = base64_decode($encoded, true);
        $size = getimagesizefromstring($jpeg);

        $this->assertSame(960, $size[0]);
        $this->assertSame(640, $size[1]);
        $this->assertSame('image/jpeg', $size['mime']);
        $this->assertLessThanOrEqual(TerminalPhoto::MAX_BYTES, strlen($jpeg));
        $this->assertLessThanOrEqual(800_000, strlen($encoded));
    }

    public function test_small_transparent_photo_is_not_upscaled_and_has_white_background(): void
    {
        $image = imagecreatetruecolor(100, 200);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $binary = ob_get_clean();
        imagedestroy($image);

        $jpeg = base64_decode((new TerminalPhoto)->encode($binary), true);
        $size = getimagesizefromstring($jpeg);
        $this->assertSame([100, 200], [$size[0], $size[1]]);
        $decoded = imagecreatefromstring($jpeg);
        $this->assertSame(0xFFFFFF, imagecolorat($decoded, 0, 0));
        imagedestroy($decoded);
    }

    public function test_invalid_photo_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        (new TerminalPhoto)->encode('not an image');
    }

    public function test_oversized_command_is_rejected_before_connecting_to_broker(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Terminal command exceeds');
        (new MqttService)->sendEditPersonFromVendorSpec(['name' => str_repeat('a', 950_000)], 'test');
    }

    public function test_invalid_base64_is_rejected_before_connecting_to_broker(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid terminal photo base64');
        (new MqttService)->sendEditPersonFromVendorSpec(['pic' => '%%%'], 'test');
    }
}
