<?php
/**
 * @file MediaVideo.php
 * @path app/Support/Media/MediaVideo.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Removes the metadata of an uploaded video before it is stored on the public disk
 *   (GDPR: a phone video carries the GPS position, the device and the time of the recording).
 *   The video data stays untouched and the file keeps its size - the metadata blocks are blanked
 *   in place, so every offset into the media data stays valid and no re-encoding (ffmpeg) is
 *   needed on the server:
 *   - MP4 (ISO BMFF): `udta` and `meta` boxes (also inside tracks) and top-level `meta` / `uuid`
 *     (XMP) become `free` boxes with zeroed content; the creation / modification times of
 *     `mvhd`, `tkhd` and `mdhd` are zeroed.
 *   - WebM (Matroska / EBML): `Tags` and the `Title` / `DateUTC` of `Info` become `Void` elements
 *     with zeroed content.
 *   A file whose structure cannot be walked (broken, truncated) is refused - never stored with
 *   its metadata.
 * @dependencies MediaFileException.
 */

namespace App\Support\Media;

final class MediaVideo
{
    /** @description Largest `moov` box processed in memory (bytes) - real ones are a few MB. */
    private const MAX_MOOV = 64 * 1024 * 1024;

    /** @description MP4 boxes with metadata (blanked wherever they are walked). */
    private const MP4_METADATA = ['udta', 'meta'];

    /** @description MP4 boxes walked inside `moov` (the containers of the boxes above). */
    private const MP4_CONTAINERS = ['trak', 'mdia'];

    /** @description MP4 boxes whose creation / modification time is zeroed. */
    private const MP4_TIMES = ['mvhd', 'tkhd', 'mdhd'];

    /** @description EBML ids (with their marker bits). */
    private const EBML_HEADER = 0x1A45DFA3;
    private const EBML_SEGMENT = 0x18538067;
    private const EBML_INFO = 0x1549A966;
    private const EBML_TAGS = 0x1254C367;
    private const EBML_TITLE = 0x7BA9;
    private const EBML_DATE = 0x4461;
    private const EBML_VOID = 0xEC;

    /**
     * @description Cleans a video file in place.
     * @param string $path Local file (the upload).
     * @param string $mime video/mp4 | video/webm (detected by content).
     * @return void
     * @throws MediaFileException VIDEO_UNREADABLE when the structure cannot be walked.
     */
    public static function clean(string $path, string $mime): void
    {
        $handle = @fopen($path, 'r+b');
        if ($handle === false) {
            throw self::unreadable();
        }
        try {
            $mime === 'video/webm' ? self::cleanWebm($handle, (int) filesize($path)) : self::cleanMp4($handle, (int) filesize($path));
        } finally {
            fclose($handle);
        }
    }

    // ---------------------------------------------------------------- MP4

    /**
     * @param resource $handle Open file (r+b).
     * @param int $size File size.
     * @return void
     * @throws MediaFileException
     */
    private static function cleanMp4($handle, int $size): void
    {
        $offset = 0;
        $moov = false;
        while ($offset < $size) {
            fseek($handle, $offset);
            [$type, $header, $length] = self::mp4Box((string) fread($handle, 16), $size - $offset);
            if ($type === 'moov') {
                if ($length > self::MAX_MOOV) {
                    throw self::unreadable();
                }
                fseek($handle, $offset);
                $box = (string) fread($handle, $length);
                self::mp4Children($box, $header, $length);
                fseek($handle, $offset);
                fwrite($handle, $box);
                $moov = true;
            } elseif ($type === 'meta' || $type === 'uuid') {
                self::blankRange($handle, $offset, $length, 'free');
            }
            $offset += $length;
        }
        if (!$moov) {
            throw self::unreadable();
        }
    }

    /**
     * @description Walks the children of a box held in memory, blanks the metadata and the times.
     * @param string $box Box bytes (changed in place).
     * @param int $start Offset of the first child.
     * @param int $end End of the children.
     * @return void
     * @throws MediaFileException
     */
    private static function mp4Children(string &$box, int $start, int $end): void
    {
        $offset = $start;
        while ($offset + 8 <= $end) {
            [$type, $header, $length] = self::mp4Box(substr($box, $offset, 16), $end - $offset);
            if (in_array($type, self::MP4_METADATA, true)) {
                $box = substr_replace($box, pack('N', $length) . 'free' . str_repeat("\0", $length - 8), $offset, $length);
            } elseif (in_array($type, self::MP4_CONTAINERS, true)) {
                self::mp4Children($box, $offset + $header, $offset + $length);
            } elseif (in_array($type, self::MP4_TIMES, true) && $length >= $header + 12) {
                // version (1) + flags (3), then creation + modification: 2 × 4 B (v0) or 2 × 8 B (v1)
                $times = ord($box[$offset + $header]) === 1 ? 16 : 8;
                if ($length >= $header + 4 + $times) {
                    $box = substr_replace($box, str_repeat("\0", $times), $offset + $header + 4, $times);
                }
            }
            $offset += $length;
        }
    }

    /**
     * @description Header of an MP4 box.
     * @param string $bytes At least 8 (16 for a 64-bit size) bytes from its start.
     * @param int $available Bytes until the end of the parent.
     * @return array{0: string, 1: int, 2: int} Type, header length, box length.
     * @throws MediaFileException A box that does not fit.
     */
    private static function mp4Box(string $bytes, int $available): array
    {
        if (strlen($bytes) < 8) {
            throw self::unreadable();
        }
        $length = unpack('N', substr($bytes, 0, 4))[1];
        $type = substr($bytes, 4, 4);
        $header = 8;
        if ($length === 1) {
            if (strlen($bytes) < 16) {
                throw self::unreadable();
            }
            $length = unpack('J', substr($bytes, 8, 8))[1];
            $header = 16;
        } elseif ($length === 0) {
            $length = $available;
        }
        if ($length < $header || $length > $available) {
            throw self::unreadable();
        }

        return [$type, $header, $length];
    }

    // ---------------------------------------------------------------- WebM

    /**
     * @param resource $handle Open file (r+b).
     * @param int $size File size.
     * @return void
     * @throws MediaFileException
     */
    private static function cleanWebm($handle, int $size): void
    {
        [$id, $headerLength, $payload] = self::ebmlElement($handle, 0, $size);
        if ($id !== self::EBML_HEADER) {
            throw self::unreadable();
        }
        $offset = $headerLength + $payload;
        [$id, $headerLength, $payload] = self::ebmlElement($handle, $offset, $size);
        if ($id !== self::EBML_SEGMENT) {
            throw self::unreadable();
        }
        $end = $payload === null ? $size : $offset + $headerLength + $payload;
        $offset += $headerLength;
        while ($offset < $end) {
            [$id, $headerLength, $payload] = self::ebmlElement($handle, $offset, $end);
            if ($payload === null) {
                break; // a live recording (unknown size) - nothing after it can be reached
            }
            if ($id === self::EBML_TAGS) {
                self::ebmlVoid($handle, $offset, $headerLength, $payload);
            } elseif ($id === self::EBML_INFO) {
                $child = $offset + $headerLength;
                $infoEnd = $child + $payload;
                while ($child < $infoEnd) {
                    [$childId, $childHeader, $childPayload] = self::ebmlElement($handle, $child, $infoEnd);
                    if ($childPayload === null) {
                        throw self::unreadable();
                    }
                    if ($childId === self::EBML_TITLE || $childId === self::EBML_DATE) {
                        self::ebmlVoid($handle, $child, $childHeader, $childPayload);
                    }
                    $child += $childHeader + $childPayload;
                }
            }
            $offset += $headerLength + $payload;
        }
    }

    /**
     * @description Id and size of an EBML element.
     * @param resource $handle Open file.
     * @param int $offset Start of the element.
     * @param int $end End of its parent.
     * @return array{0: int, 1: int, 2: int|null} Id (with marker), header length, payload length (null = unknown).
     * @throws MediaFileException
     */
    private static function ebmlElement($handle, int $offset, int $end): array
    {
        fseek($handle, $offset);
        $bytes = (string) fread($handle, 12);
        [$id, $idLength] = self::vint($bytes, 0, true);
        [$payload, $sizeLength, $unknown] = self::vint($bytes, $idLength, false);
        $header = $idLength + $sizeLength;
        if ($idLength > 4 || (!$unknown && $offset + $header + $payload > $end)) {
            throw self::unreadable();
        }

        return [$id, $header, $unknown ? null : $payload];
    }

    /**
     * @description Reads an EBML variable-length integer.
     * @param string $bytes Buffer.
     * @param int $at Position.
     * @param bool $keepMarker Id (marker kept) or size (marker removed).
     * @return array{0: int, 1: int, 2: bool} Value, length, all value bits set (unknown size).
     * @throws MediaFileException
     */
    private static function vint(string $bytes, int $at, bool $keepMarker): array
    {
        if (!isset($bytes[$at])) {
            throw self::unreadable();
        }
        $first = ord($bytes[$at]);
        $length = 1;
        while ($length <= 8 && ($first & (0x80 >> ($length - 1))) === 0) {
            $length++;
        }
        if ($length > 8 || strlen($bytes) < $at + $length) {
            throw self::unreadable();
        }
        $value = $keepMarker ? $first : $first & ((0x80 >> ($length - 1)) - 1);
        for ($i = 1; $i < $length; $i++) {
            $value = ($value << 8) | ord($bytes[$at + $i]);
        }
        $unknown = !$keepMarker && $value === (1 << (7 * $length)) - 1;

        return [$value, $length, $unknown];
    }

    /**
     * @description Turns an element into a Void element of the same total length (zeroed).
     * @param resource $handle Open file.
     * @param int $offset Start of the element.
     * @param int $header Its header length (id + size).
     * @param int $payload Its payload length.
     * @return void
     */
    private static function ebmlVoid($handle, int $offset, int $header, int $payload): void
    {
        // Void id (1 B) + size of (header - 1) bytes, at most 8; the rest joins the payload
        $sizeLength = min(8, $header - 1);
        $voidPayload = $payload + ($header - 1 - $sizeLength);
        $size = (0x80 >> ($sizeLength - 1)) << (8 * ($sizeLength - 1)) | $voidPayload;
        $sizeBytes = substr(pack('J', $size), 8 - $sizeLength);
        fseek($handle, $offset);
        fwrite($handle, chr(self::EBML_VOID) . $sizeBytes);
        self::zero($handle, $offset + 1 + $sizeLength, $voidPayload);
    }

    // ---------------------------------------------------------------- common

    /**
     * @description Turns a whole top-level MP4 box into a `free` box with zeroed content.
     * @param resource $handle Open file.
     * @param int $offset Start of the box.
     * @param int $length Box length (fits 32 bits for these boxes; a larger one keeps its 64-bit header).
     * @param string $type New type.
     * @return void
     */
    private static function blankRange($handle, int $offset, int $length, string $type): void
    {
        fseek($handle, $offset + 4);
        fwrite($handle, $type);
        fseek($handle, $offset);
        $header = unpack('N', (string) fread($handle, 4))[1] === 1 ? 16 : 8;
        self::zero($handle, $offset + $header, $length - $header);
    }

    /**
     * @description Writes zero bytes (in chunks).
     * @param resource $handle Open file.
     * @param int $offset Start.
     * @param int $length Count.
     * @return void
     */
    private static function zero($handle, int $offset, int $length): void
    {
        fseek($handle, $offset);
        $chunk = str_repeat("\0", 65536);
        while ($length > 0) {
            $write = min($length, 65536);
            fwrite($handle, $write === 65536 ? $chunk : substr($chunk, 0, $write));
            $length -= $write;
        }
    }

    /** @return MediaFileException The structure of the video cannot be walked. */
    private static function unreadable(): MediaFileException
    {
        return new MediaFileException(MediaFileException::VIDEO_UNREADABLE, 'The video file cannot be read.');
    }
}
