<?php
/**
 * @file MediaFileException.php
 * @path app/Support/Media/MediaFileException.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An uploaded medium that cannot be stored. Carries the `error_code` of the 422
 *   answer (the admin shows its own text for it, `data-handler.codes`) and the field it concerns.
 * @dependencies none
 */

namespace App\Support\Media;

use RuntimeException;

final class MediaFileException extends RuntimeException
{
    /** @description The file is not a JPG / PNG / WebP (an MP4 / WebM for a video). */
    public const TYPE = 'MEDIA_FILE_TYPE';

    /** @description The file is over the limit of its slot (KB). */
    public const SIZE = 'MEDIA_FILE_SIZE';

    /** @description The upload did not arrive whole (limit of the server, broken connection). */
    public const UPLOAD_FAILED = 'MEDIA_UPLOAD_FAILED';

    /** @description The image cannot be decoded (a broken file, a renamed other format). */
    public const UNREADABLE = 'MEDIA_IMAGE_UNREADABLE';

    /** @description An animated image (only still images are stored). */
    public const ANIMATED = 'MEDIA_IMAGE_ANIMATED';

    /** @description Too many pixels / too long a side to process safely. */
    public const TOO_LARGE = 'MEDIA_IMAGE_TOO_LARGE';

    /** @description A poster without a video to belong to. */
    public const NO_VIDEO = 'MEDIA_NO_VIDEO';

    /** @description The video file has a structure that cannot be cleaned of its metadata. */
    public const VIDEO_UNREADABLE = 'MEDIA_VIDEO_UNREADABLE';

    /** @description Another upload of the same slot is being saved right now. */
    public const BUSY = 'MEDIA_BUSY';

    /**
     * @param string $errorCode One of the constants.
     * @param string $message English description (logs, API clients).
     * @param string $field Request field: file | poster.
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly string $field = 'file',
    ) {
        parent::__construct($message);
    }
}
