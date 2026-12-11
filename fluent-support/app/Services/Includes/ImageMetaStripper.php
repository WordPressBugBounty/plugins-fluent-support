<?php

namespace FluentSupport\App\Services\Includes;

/**
 * Removes EXIF (GPS, camera, date), XMP, IPTC and comments from a JPEG, PNG, WebP or GIF by
 * rewriting its container: pixels and the ICC colour profile are kept as uploaded.
 * A non-normal Orientation is kept as a one-tag EXIF block, so the photo still displays upright.
 */
class ImageMetaStripper
{
    /**
     * The format is read from the file's first bytes: an emailed attachment's type comes from its name.
     *
     * @param string $filePath
     * @return bool True when the file holds no removable metadata afterwards.
     */
    public static function strip($filePath)
    {
        if (!is_file($filePath) || !is_writable($filePath)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
            return false;
        }

        $parser = self::parserFor((string) file_get_contents($filePath, false, null, 0, 12)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if (!$parser) {
            return false;
        }

        // The rewrite peaks at four copies of the file (WebP; JPEG three); keep a file that would not fit as uploaded.
        // Raise the limit only when needed: it stays raised for the rest of the request.
        $needed = filesize($filePath) * 4;
        if (!self::fitsInMemory($needed)) {
            wp_raise_memory_limit('image');
            if (!self::fitsInMemory($needed)) {
                return false;
            }
        }

        $data = file_get_contents($filePath); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if ($data === false) {
            return false;
        }

        $clean = call_user_func([self::class, $parser], $data);

        // Malformed container: leave the file as uploaded rather than risk corrupting it.
        if ($clean === null) {
            return false;
        }

        if ($clean === $data) {
            return true;
        }

        return self::replaceFile($filePath, $clean);
    }

    private static function fitsInMemory($bytes)
    {
        $limit = wp_convert_hr_to_bytes((string) ini_get('memory_limit'));

        return $limit < 0 || memory_get_usage(true) + $bytes < $limit;
    }

    private static function parserFor($head)
    {
        if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
            return 'stripJpeg';
        }

        if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) {
            return 'stripPng';
        }

        if (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {
            return 'stripWebp';
        }

        if (substr($head, 0, 6) === 'GIF87a' || substr($head, 0, 6) === 'GIF89a') {
            return 'stripGif';
        }

        return null;
    }

    public static function stripJpeg($data)
    {
        if (strncmp($data, "\xFF\xD8", 2) !== 0) {
            return null;
        }

        $length = strlen($data);
        $output = "\xFF\xD8";
        $pos = 2;

        while ($pos + 2 <= $length) {
            // Stray bytes between segments: skip to the next marker, as libjpeg and browsers do.
            if ($data[$pos] !== "\xFF") {
                $pos = strpos($data, "\xFF", $pos);
                if ($pos === false) {
                    return null;
                }
                continue;
            }

            $marker = ord($data[$pos + 1]);

            // Fill byte before a marker.
            if ($marker === 0xFF) {
                ++$pos;
                continue;
            }

            // End of image: drop what follows on purpose. A motion photo's video or a phone's extra images carry their
            // own metadata (GPS too), and the XMP that points viewers to them is stripped above, so they would be dead bytes.
            if ($marker === 0xD9) {
                return $output . "\xFF\xD9";
            }

            // TEM and RSTn have no length field.
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $output .= substr($data, $pos, 2);
                $pos += 2;
                continue;
            }

            if ($pos + 4 > $length) {
                return null;
            }

            $segmentLength = unpack('n', substr($data, $pos + 2, 2))[1];
            if ($segmentLength < 2 || $pos + 2 + $segmentLength > $length) {
                return null;
            }

            $segment = substr($data, $pos, 2 + $segmentLength);
            $payload = substr($segment, 4);
            $pos += 2 + $segmentLength;

            // Start of scan: keep the scan data and go on, as progressive files put more segments after it.
            if ($marker === 0xDA) {
                // No marker after the scan (file cut short): keep the image data as is, the metadata is already gone.
                $scanEnd = self::findScanEnd($data, $pos, $length);
                if ($scanEnd === null) {
                    return $output . $segment . substr($data, $pos);
                }

                $output .= $segment . substr($data, $pos, $scanEnd - $pos);
                $pos = $scanEnd;
                continue;
            }

            if ($marker === 0xE1 && strncmp($payload, "Exif\x00\x00", 6) === 0) {
                $orientation = self::readTiffOrientation(substr($payload, 6));
                if ($orientation > 1) {
                    $exif = "Exif\x00\x00" . self::minimalTiff($orientation);
                    $output .= "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif;
                }
                continue;
            }

            // Keep JFIF (APP0), the ICC profile (APP2) and the Adobe colour transform (APP14).
            $isApp = $marker >= 0xE0 && $marker <= 0xEF;
            $keepApp = $marker === 0xE0
                || $marker === 0xEE
                || ($marker === 0xE2 && strncmp($payload, "ICC_PROFILE\x00", 12) === 0);

            if (($isApp && !$keepApp) || $marker === 0xFE) {
                continue;
            }

            $output .= $segment;
        }

        return null;
    }

    /**
     * Offset of the first marker after entropy-coded data, where 0xFF is only followed by a stuffed 0x00 or RSTn.
     */
    private static function findScanEnd($data, $pos, $length)
    {
        while (true) {
            $pos = strpos($data, "\xFF", $pos);
            if ($pos === false || $pos + 1 >= $length) {
                return null;
            }

            $next = ord($data[$pos + 1]);

            if ($next === 0x00 || ($next >= 0xD0 && $next <= 0xD7)) {
                $pos += 2;
                continue;
            }

            // Fill bytes: the marker starts at the last 0xFF of the run.
            if ($next === 0xFF) {
                ++$pos;
                continue;
            }

            return $pos;
        }
    }

    public static function stripPng($data)
    {
        $signature = "\x89PNG\r\n\x1A\n";
        if (strncmp($data, $signature, 8) !== 0) {
            return null;
        }

        $removable = ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'];
        $length = strlen($data);
        $output = $signature;
        $pos = 8;

        while ($pos + 12 <= $length) {
            $chunkLength = unpack('N', substr($data, $pos, 4))[1];
            $type = substr($data, $pos + 4, 4);

            if ($pos + 12 + $chunkLength > $length) {
                return null;
            }

            $chunk = substr($data, $pos, 12 + $chunkLength);
            $pos += 12 + $chunkLength;

            if ($type === 'eXIf') {
                $orientation = self::readTiffOrientation(substr($chunk, 8, $chunkLength));
                if ($orientation > 1) {
                    $output .= self::pngChunk('eXIf', self::minimalTiff($orientation));
                }
                continue;
            }

            if (in_array($type, $removable, true)) {
                continue;
            }

            $output .= $chunk;

            if ($type === 'IEND') {
                return $output;
            }
        }

        // No IEND, but every chunk ended on the file's last byte: browsers still show it, so strip it too.
        return $pos === $length ? $output : null;
    }

    public static function stripWebp($data)
    {
        if (strlen($data) < 12 || substr($data, 0, 4) !== 'RIFF' || substr($data, 8, 4) !== 'WEBP') {
            return null;
        }

        // Readers stop at the declared RIFF size, so bytes appended after it are not chunks.
        $length = min(strlen($data), 8 + unpack('V', substr($data, 4, 4))[1]);
        $body = 'WEBP';
        $flagsOffset = null;
        $keptExif = false;
        $pos = 12;

        while ($pos + 8 <= $length) {
            $fourCC = substr($data, $pos, 4);
            $chunkLength = unpack('V', substr($data, $pos + 4, 4))[1];

            if ($pos + 8 + $chunkLength > $length) {
                return null;
            }

            $payload = substr($data, $pos + 8, $chunkLength);
            $pos += 8 + $chunkLength + ($chunkLength & 1);

            if ($fourCC === 'EXIF') {
                $orientation = self::readTiffOrientation($payload);
                if ($orientation > 1) {
                    $body .= self::webpChunk('EXIF', self::minimalTiff($orientation));
                    $keptExif = true;
                }
                continue;
            }

            if ($fourCC === 'XMP ') {
                continue;
            }

            if ($fourCC === 'VP8X' && $chunkLength >= 1) {
                $flagsOffset = strlen($body) + 8;
            }

            $body .= self::webpChunk($fourCC, $payload);
        }

        if ($flagsOffset !== null) {
            // VP8X flags: 0x08 = has EXIF, 0x04 = has XMP.
            $flags = ord($body[$flagsOffset]) & ~0x04;
            $flags = $keptExif ? ($flags | 0x08) : ($flags & ~0x08);
            $body[$flagsOffset] = chr($flags);
        }

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    /**
     * Drops comment blocks and application blocks (XMP among them), keeping only animation looping and the ICC profile.
     */
    public static function stripGif($data)
    {
        $length = strlen($data);
        if ($length < 13 || !in_array(substr($data, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            return null;
        }

        $keptApplications = ['NETSCAPE2.0', 'ANIMEXTS1.0', 'ICCRGBG1012'];
        $pos = 13 + self::gifColorTableSize(ord($data[10]));
        $output = substr($data, 0, $pos);

        while ($pos < $length) {
            $introducer = $data[$pos];

            // Trailer: what follows it is not part of the image, as with the JPEG end marker.
            if ($introducer === ';') {
                return $output . ';';
            }

            $label = null;

            if ($introducer === ',') {
                if ($pos + 10 > $length) {
                    return null;
                }
                // Image descriptor, local colour table, then the LZW code size byte before the data sub-blocks.
                $start = $pos;
                $pos += 10 + self::gifColorTableSize(ord($data[$pos + 9])) + 1;
            } elseif ($introducer === '!' && $pos + 2 <= $length) {
                $start = $pos;
                $label = ord($data[$pos + 1]);
                $pos += 2;
            } else {
                return null;
            }

            $end = self::gifSubBlocksEnd($data, $pos, $length);
            if ($end === null) {
                return null;
            }

            $block = substr($data, $start, $end - $start);
            $pos = $end;

            if ($label === 0xFE) {
                continue;
            }

            // The first sub-block of an application extension is its 11-byte identifier.
            if ($label === 0xFF && !in_array(substr($block, 3, 11), $keptApplications, true)) {
                continue;
            }

            $output .= $block;
        }

        return null;
    }

    private static function gifColorTableSize($packed)
    {
        return ($packed & 0x80) ? 3 * (2 << ($packed & 0x07)) : 0;
    }

    /**
     * Offset just past the zero-length sub-block that ends a GIF block; null when the file ends first.
     */
    private static function gifSubBlocksEnd($data, $pos, $length)
    {
        while ($pos < $length) {
            $size = ord($data[$pos]);
            $pos += 1 + $size;
            if ($size === 0) {
                return $pos;
            }
        }

        return null;
    }

    /**
     * Tag 0x0112 from IFD0 of a TIFF/EXIF block; 0 when absent or unreadable.
     */
    public static function readTiffOrientation($tiff)
    {
        // Some PNG and WebP writers keep the JPEG-style "Exif\0\0" prefix inside the chunk.
        if (strncmp($tiff, "Exif\x00\x00", 6) === 0) {
            $tiff = substr($tiff, 6);
        }

        if (strlen($tiff) < 8) {
            return 0;
        }

        $byteOrder = substr($tiff, 0, 2);
        if ($byteOrder === 'II') {
            $short = 'v';
            $long = 'V';
        } elseif ($byteOrder === 'MM') {
            $short = 'n';
            $long = 'N';
        } else {
            return 0;
        }

        $ifdOffset = unpack($long, substr($tiff, 4, 4))[1];
        if ($ifdOffset + 2 > strlen($tiff)) {
            return 0;
        }

        $entryCount = unpack($short, substr($tiff, $ifdOffset, 2))[1];

        for ($i = 0; $i < $entryCount; $i++) {
            $entryPos = $ifdOffset + 2 + $i * 12;
            if ($entryPos + 12 > strlen($tiff)) {
                return 0;
            }

            if (unpack($short, substr($tiff, $entryPos, 2))[1] === 0x0112) {
                // The spec says SHORT, but some writers store a LONG (type 4).
                $isLong = unpack($short, substr($tiff, $entryPos + 2, 2))[1] === 4;
                $orientation = $isLong
                    ? unpack($long, substr($tiff, $entryPos + 8, 4))[1]
                    : unpack($short, substr($tiff, $entryPos + 8, 2))[1];

                return ($orientation >= 1 && $orientation <= 8) ? $orientation : 0;
            }
        }

        return 0;
    }

    /**
     * A big-endian TIFF block whose only IFD0 entry is Orientation (SHORT, count 1).
     */
    private static function minimalTiff($orientation)
    {
        return "MM\x00\x2A" . pack('N', 8)
            . pack('n', 1)
            . pack('nnN', 0x0112, 3, 1) . pack('nn', $orientation, 0)
            . pack('N', 0);
    }

    private static function pngChunk($type, $payload)
    {
        return pack('N', strlen($payload)) . $type . $payload . pack('N', crc32($type . $payload));
    }

    private static function webpChunk($fourCC, $payload)
    {
        return $fourCC . pack('V', strlen($payload)) . $payload . ((strlen($payload) & 1) ? "\x00" : '');
    }

    /**
     * Write beside the original and swap it in, so a failed write never damages the upload.
     */
    private static function replaceFile($filePath, $contents)
    {
        $tempPath = $filePath . '.fs-tmp';

        if (file_put_contents($tempPath, $contents, LOCK_EX) !== strlen($contents)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @unlink($tempPath); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
            return false;
        }

        @chmod($tempPath, fileperms($filePath) & 0777); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod

        if (!rename($tempPath, $filePath)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
            @unlink($tempPath); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
            return false;
        }

        return true;
    }
}
