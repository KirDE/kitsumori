<?php

namespace kirde\KobametalBot\Helpers;

class ImageHelper
{
    public static function addWatermark($imagePath)
    {
        $watermarkPath = 'images/watermark.png';
        if (!file_exists($watermarkPath)) {
            return;
        }

        $image = null;
        $info = getimagesize($imagePath);
        if ($info) {
            switch ($info[2]) { // 2 is the image type
                case IMAGETYPE_PNG:
                    $image = @imagecreatefrompng($imagePath);
                    break;
                case IMAGETYPE_JPEG:
                    $image = @imagecreatefromjpeg($imagePath);
                    break;
                case IMAGETYPE_WEBP:
                    $image = @imagecreatefromwebp($imagePath);
                    break;
            }
        }
        
        if (!$image) {
            // Fallback to string loading if getimagesize fails or type not handled explicitly but supported by GD
            $data = file_get_contents($imagePath);
            if ($data) {
                $image = @imagecreatefromstring($data);
            }
        }

        if (!$image) {
            return;
        }

        $watermark = @imagecreatefrompng($watermarkPath);
        if (!$watermark) {
            imagedestroy($image);
            return;
        }

        $imageWidth = imagesx($image);
        $imageHeight = imagesy($image);
        $watermarkWidth = imagesx($watermark);
        $watermarkHeight = imagesy($watermark);

        $newWatermarkWidth = $imageWidth * 0.20;
        $newWatermarkHeight = $watermarkHeight * ($newWatermarkWidth / $watermarkWidth);

        $paddingBottom = $imageHeight * 0.05;
        $paddingLeft = 0;

        $destX = $paddingLeft;
        $destY = $imageHeight - $newWatermarkHeight - $paddingBottom;

        imagecopyresampled(
            $image, 
            $watermark, 
            (int)$destX, 
            (int)$destY, 
            0, 
            0, 
            (int)$newWatermarkWidth, 
            (int)$newWatermarkHeight, 
            $watermarkWidth, 
            $watermarkHeight
        );

        imagepng($image, $imagePath);
        imagedestroy($image);
        imagedestroy($watermark);
    }
}
