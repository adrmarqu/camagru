<?php

class ImageController
{
    private string $folder;

    public function __construct()
    {
        if (!isset($_SESSION['user']['id']))
            throw new FormException(401);

        if (empty($_SESSION['user']['folder']))
        {
            $folder = bin2hex(random_bytes(16));
            $_SESSION['user']['folder'] = $folder;
            try
            {
                $db = Database::getInstance();
                $stmt = $db->prepare("UPDATE users SET folder = :folder WHERE id = :id");
                $stmt->execute(['folder' => $folder, 'id' => $_SESSION['user']['id']]);
            }
            catch (Throwable $e) {}
        }

        $this->folder = $_SESSION['user']['folder'];
    }

    private function createFolder(string $name = "avatar"): void
    {
        $folder = $this->folder;
        $route = PUBLIC_PATH . "/uploads/$folder/$name";
        if (!is_dir($route) && !mkdir($route, 0755, true))
            throw new FormException(500, Lang::t('500.folder'));
    }

    private function getImageType(string $route): string
    {
        $info = @getimagesize($route);
        if ($info === false)
            throw new FormException(400, Lang::t('400.not_image'));

        return $info['mime'];
    }

    private function convertImage(string $route): GdImage
    {
        if (!file_exists($route))
            throw new FormException(400, Lang::t('400.not_image'));

        $data = @file_get_contents($route);
        $image = ($data !== false) ? @imagecreatefromstring($data) : false;

        // Fallbacks for various image formats if imagecreatefromstring fails
        if ($image === false)
            $image = @imagecreatefromjpeg($route);
        if ($image === false)
            $image = @imagecreatefrompng($route);
        if ($image === false)
            $image = @imagecreatefromwebp($route);
        if ($image === false)
            $image = @imagecreatefromgif($route);

        if ($image === false)
            throw new FormException(400, Lang::t('400.not_image'));

        return $image;
    }

    private function convertBase64(string $base64String): GdImage
    {
        // Strip data URI scheme prefix
        $data = explode(',', $base64String)[1] ?? $base64String;
        $binaryData = base64_decode($data);

        if ($binaryData === false)
            throw new FormException(400, Lang::t('400.not_image'));

        // Convert to GdImage
        $image = @imagecreatefromstring($binaryData);

        if ($image === false)
            throw new FormException(400, Lang::t('400.not_image'));

        return $image;
    }

    private function saveImage(GdImage $image, string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir))
        {
            @mkdir($dir, 0755, true);
        }

        if (imagewebp($image, $path, 85) === false)
            throw new FormException(500, Lang::t('500.save_image'));
        imagedestroy($image);
    }

    private function activateTransparence(GdImage $image): void
    {
        imagealphablending($image, true);
        imagesavealpha($image, true);
    }

    private function getImage(string $url): string
    {
        $filename = basename(parse_url($url, PHP_URL_PATH));
        $path = rtrim(STICKER_PATH, '/') . '/' . $filename;
        if (!file_exists($path))
            throw new FormException(400, Lang::t('400.not_image'));

        return $path;
    }

    private function scaleImage(GdImage $sticker, float $size, float $scaleRatio, float $baseWidth = 120.0): GdImage
    {
        $origW = imagesx($sticker);
        $origH = imagesy($sticker);
        $aspectRatio = $origH / $origW;

        $targetW = max(1, (int)round($baseWidth * $size * $scaleRatio));
        $targetH = max(1, (int)round($targetW * $aspectRatio));

        $scaled = imagescale($sticker, $targetW, $targetH);
        if ($scaled === false)
            throw new FormException(500, Lang::t('500.save_image'));

        $this->activateTransparence($scaled);
        imagedestroy($sticker);

        return $scaled;
    }

    private function rotateImage(GdImage $scaled, float $rotation): GdImage
    {
        if ((int)$rotation !== 0)
        {
            $trans = imagecolorallocatealpha($scaled, 0, 0, 0, 127);
            
            $rotated = imagerotate($scaled, -$rotation, $trans);
            if ($rotated === false)
                throw new FormException(500, Lang::t('500.save_image'));

            $this->activateTransparence($rotated);
            imagedestroy($scaled);

            return $rotated;
        }
        return $scaled;
    }

    /* From profile */
    public function changeAvatar(string $tmpRoute): string
    {
        $image = $this->convertImage($tmpRoute);

        // Create directory if necessary
        $this->createFolder("avatar");

        // Convert palette image to true color and handle alpha
        if (!imageistruecolor($image))
        {
            imagepalettetotruecolor($image);
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        // Center-crop and scale to clean square 400x400 avatar
        $srcW = imagesx($image);
        $srcH = imagesy($image);
        $minDim = min($srcW, $srcH);
        $srcX = (int)(($srcW - $minDim) / 2);
        $srcY = (int)(($srcH - $minDim) / 2);

        $targetSize = 400;
        $avatarCanvas = imagecreatetruecolor($targetSize, $targetSize);
        imagealphablending($avatarCanvas, false);
        imagesavealpha($avatarCanvas, true);

        $transparent = imagecolorallocatealpha($avatarCanvas, 0, 0, 0, 127);
        imagefilledrectangle($avatarCanvas, 0, 0, $targetSize, $targetSize, $transparent);

        imagecopyresampled($avatarCanvas, $image, 0, 0, $srcX, $srcY, $targetSize, $targetSize, $minDim, $minDim);
        imagedestroy($image);

        $folder = $this->folder;
        $path = PUBLIC_PATH . "/uploads/$folder/avatar/avatar.webp";

        $this->saveImage($avatarCanvas, $path);

        return "/uploads/$folder/avatar/avatar.webp?v=" . time();
    }

    /* From photo-editor */
    public function upload(string $base64Image, array $stickers, ?array $stage = null): string
    {
        $image = $this->convertBase64($base64Image);
        $this->activateTransparence($image);

        $baseW = imagesx($image);
        $baseH = imagesy($image);

        $stageW = (!empty($stage['width']) && (float)$stage['width'] > 0) ? (float)$stage['width'] : (float)$baseW;
        $stageH = (!empty($stage['height']) && (float)$stage['height'] > 0) ? (float)$stage['height'] : (float)$baseH;

        $scaleRatio = $baseW / $stageW;

        foreach ($stickers as $st)
        {
            $name = $st['name'];
            $x = (float)$st['x'];
            $y = (float)$st['y'];
            $size = (float)($st['size'] ?? 1.0);
            $rotation = (float)($st['rotation'] ?? 0.0);
            $baseWidth = (float)($st['width'] ?? 120.0);

            // Get sticker path
            $stickerPath = $this->getImage($name);
            // Convert to GdImage
            $sticker = $this->convertImage($stickerPath);
            // Enable transparency
            $this->activateTransparence($sticker);
            // Scale image
            $scaled = $this->scaleImage($sticker, $size, $scaleRatio, $baseWidth);
            // Rotate image
            $rotated = $this->rotateImage($scaled, $rotation);

            // Calculate centered position on base image
            $posX = ($stageW / 2 + $x) * $scaleRatio - (imagesx($rotated) / 2);
            $posY = ($stageH / 2 + $y) * $scaleRatio - (imagesy($rotated) / 2);

            // Merge sticker onto base image
            imagecopy(
                $image, 
                $rotated, 
                (int)round($posX), 
                (int)round($posY), 
                0, 
                0, 
                imagesx($rotated), 
                imagesy($rotated)
            );
            // Free memory
            imagedestroy($rotated);
        }

        $this->createFolder('media');
        // Generate unique random filename
        $filename = bin2hex(random_bytes(16)) . '.webp';

        $pdo = Database::getConnection();
        try
        {
            $pdo->beginTransaction();

            // Save image to disk
            $folder = $this->folder;
            $path = PUBLIC_PATH . "/uploads/$folder/media/$filename";
            $this->saveImage($image, $path);
            
            // Record image in database
            $media = new MediaModel();
            if (!$media->addImage($_SESSION['user']['id'], $filename))
                throw new FormException(500, Lang::t('500.db'));

            $pdo->commit();
        }
        catch (Throwable $e)
        {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        
        return "/uploads/$folder/media/$filename";
    }

    /* Delete photo from editor / private gallery */
    public function deletePhoto(string $srcOrFilename): void
    {
        $filename = basename(parse_url($srcOrFilename, PHP_URL_PATH));
        if (empty($filename))
            throw new FormException(400, Lang::t('400.data'));

        $folder = $this->folder;
        $userId = (int)$_SESSION['user']['id'];
        $path = PUBLIC_PATH . "/uploads/$folder/media/$filename";

        $pdo = Database::getConnection();
        try
        {
            $pdo->beginTransaction();

            $media = new MediaModel();
            $deleted = $media->removeImage($userId, $filename);

            if (!$deleted)
                throw new FormException(404, Lang::t('404.no_file'));

            if (file_exists($path))
                @unlink($path);

            $pdo->commit();
        }
        catch (Throwable $e)
        {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}
