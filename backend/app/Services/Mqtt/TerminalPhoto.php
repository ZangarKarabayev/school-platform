<?php

namespace App\Services\Mqtt;

use RuntimeException;

class TerminalPhoto
{
    public const MAX_BYTES = 600_000;

    public function encode(string $binary): string
    {
        $size = @getimagesizefromstring($binary);
        if ($size === false || $size[0] * $size[1] > 40_000_000) {
            throw new RuntimeException('Invalid terminal photo or image exceeds 40 megapixels.');
        }

        $source = @imagecreatefromstring($binary);
        if ($source === false) {
            throw new RuntimeException('Cannot decode terminal photo.');
        }

        try {
            // Keep both sides below 1080p, preserving the crop and aspect ratio.
            $scale = min(1, 960 / imagesx($source), 960 / imagesy($source));
            $width = max(1, (int) round(imagesx($source) * $scale));
            $height = max(1, (int) round(imagesy($source) * $scale));
            $target = imagecreatetruecolor($width, $height);
            try {
                imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
                imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
                foreach ([90, 80, 70, 60, 50, 40] as $quality) {
                    ob_start();
                    try {
                        $ok = imagejpeg($target, null, $quality);
                        $jpeg = ob_get_contents();
                    } finally {
                        ob_end_clean();
                    }
                    if ($ok && is_string($jpeg) && strlen($jpeg) <= self::MAX_BYTES) {
                        return base64_encode($jpeg);
                    }
                }
                throw new RuntimeException('Terminal photo cannot fit within the size limit.');
            } finally {
                imagedestroy($target);
            }
        } finally {
            imagedestroy($source);
        }
    }
}
