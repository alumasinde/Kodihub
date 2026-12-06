<?php

declare(strict_types=1);

namespace App\Shared\Storage\Image;

use RuntimeException;

/** The file is not an image we accept. The message is safe to show the uploader. */
final class ImageRejected extends RuntimeException
{
}
