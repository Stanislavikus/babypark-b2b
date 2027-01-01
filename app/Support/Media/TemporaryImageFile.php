<?php

namespace App\Support\Media;

use Illuminate\Http\UploadedFile;
use RuntimeException;

/** An image made by the platform on its way into the library. The temporary file lives as long as this object. */
final class TemporaryImageFile extends UploadedFile
{
    private readonly string $temporaryPath;

    public function __construct(string $bytes, string $name)
    {
        $path = tempnam(sys_get_temp_dir(), 'bp_image_');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            throw new RuntimeException('Cannot write a temporary image.');
        }
        $this->temporaryPath = $path;
        parent::__construct($path, $name, null, UPLOAD_ERR_OK, true);
    }

    public function __destruct()
    {
        @unlink($this->temporaryPath);
    }
}
