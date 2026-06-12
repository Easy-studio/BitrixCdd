<?php

namespace BitrixCdd\Infrastructure;

/**
 * Ресайз изображений инфоблоков с конвертацией в webp
 *
 * Используется ElementDataExtractor для полей с опцией resize:
 * 'resize' => ['width' => 700, 'height' => 470]
 *
 * Ресайз делает CFile::ResizeImageGet (кеш в upload/resize_cache),
 * webp-копия сохраняется рядом с ресайзнутым файлом (тот же путь + .webp)
 * и пересоздаётся только при изменении исходника.
 */
class ImageProcessor
{
    private const WEBP_QUALITY = 80;

    /**
     * Получить URL уменьшенной webp-копии файла
     *
     * @param int|string $fileId ID файла в b_file
     * @param array{width?: int, height?: int} $resize Размеры вписывания (пропорционально)
     * @return string|null URL webp-копии; URL ресайза без конвертации, если webp недоступен;
     *                     null если файл не изображение (видео, pdf) или ресайз не удался
     */
    public function resize($fileId, array $resize): ?string
    {
        $width = (int)($resize['width'] ?? 0);
        $height = (int)($resize['height'] ?? 0);
        if ($width <= 0 && $height <= 0) {
            return null;
        }

        $fileArray = \CFile::GetFileArray($fileId);
        if (!$fileArray || !self::isImage($fileArray)) {
            return null;
        }

        $resized = \CFile::ResizeImageGet(
            $fileArray,
            ['width' => $width ?: $height, 'height' => $height ?: $width],
            BX_RESIZE_IMAGE_PROPORTIONAL,
            true
        );
        if (empty($resized['src'])) {
            return null;
        }

        return $this->convertToWebp($resized['src']) ?? $resized['src'];
    }

    /**
     * Конвертировать файл по url в webp-копию рядом с ним (кешируется по mtime)
     *
     * @param string $src URL файла относительно DOCUMENT_ROOT
     * @return string|null URL webp-копии или null, если конвертация недоступна/не удалась
     */
    private function convertToWebp(string $src): ?string
    {
        if (!function_exists('imagewebp')) {
            return null;
        }

        $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
        if ($ext === 'webp') {
            return $src;
        }

        $sourcePath = $_SERVER['DOCUMENT_ROOT'] . $src;
        if (!is_file($sourcePath)) {
            return null;
        }

        $webpSrc = $src . '.webp';
        $webpPath = $sourcePath . '.webp';
        if (is_file($webpPath) && filemtime($webpPath) >= filemtime($sourcePath)) {
            return $webpSrc;
        }

        $image = $this->createImage($sourcePath, $ext);
        if (!$image) {
            return null;
        }

        $saved = imagewebp($image, $webpPath, self::WEBP_QUALITY);
        imagedestroy($image);

        return $saved ? $webpSrc : null;
    }

    /**
     * @return resource|\GdImage|false
     */
    private function createImage(string $path, string $ext)
    {
        switch ($ext) {
            case 'jpg':
            case 'jpeg':
                return @imagecreatefromjpeg($path);
            case 'png':
                $image = @imagecreatefrompng($path);
                if ($image) {
                    // Прозрачность: палитровые png в truecolor, альфа-канал сохраняется в webp
                    imagepalettetotruecolor($image);
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                }
                return $image;
            case 'gif':
                return @imagecreatefromgif($path);
            default:
                return false;
        }
    }

    /**
     * Файл является растровым изображением, пригодным для ресайза
     */
    private static function isImage(array $fileArray): bool
    {
        $contentType = (string)($fileArray['CONTENT_TYPE'] ?? '');
        if (strpos($contentType, 'image/') === 0) {
            return strpos($contentType, 'svg') === false;
        }

        $ext = strtolower(pathinfo($fileArray['FILE_NAME'] ?? '', PATHINFO_EXTENSION));
        return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
    }
}
