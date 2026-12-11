<?php
/**
 * A stored JPEG, PNG or WebP attachment keeps no EXIF, XMP or IPTC: a phone photo carries the GPS
 * location and camera, and the attachment link can be passed on. Only the metadata is cut out: the
 * image data and ICC profile stay byte-identical, and a non-normal Orientation is kept.
 *
 * The portal and agent upload (handleTempFileUpload) and avatar upload need a real HTTP upload,
 * so the strip is checked through the email, MCP and importer paths, which share stripImageMetadata().
 * Downloads are faked through pre_http_request.
 */

use FluentSupport\App\Models\Attachment;
use FluentSupport\App\Models\Meta;
use FluentSupport\App\Modules\MCP\Helpers\MCPHelper;
use FluentSupport\App\Modules\MCP\Support\AttachmentStager;
use FluentSupport\App\Modules\TicketImport\Importers\BaseImporter;
use FluentSupport\App\Services\EmailNotification\Settings;
use FluentSupport\App\Services\Helper;
use FluentSupport\App\Services\Includes\FileSystem;
use FluentSupport\App\Services\Includes\ImageMetaStripper;
use FluentSupport\App\Services\Includes\UploadService;

return function () {
    if (!is_callable('exif_read_data')) {
        FsTest::skip('the exif extension is not loaded');
        return;
    }

    $fixtures = __DIR__ . '/fixtures/images/';
    $files = [];
    $dirs = [];

    $emailAttachment = function ($filename, $contentType, $body) use (&$files) {
        $fake = function () use ($contentType, $body) {
            return [
                'headers'  => ['content-type' => $contentType],
                'body'     => $body,
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies'  => [],
                'filename' => null,
            ];
        };
        add_filter('pre_http_request', $fake, 10, 3);
        try {
            $upload = UploadService::handleEmailAttachments([
                'url'         => 'https://pipe.invalid/att/' . rawurlencode($filename),
                'filename'    => $filename,
                'contentType' => $contentType,
            ], null, Helper::ticketAcceptedFileMiles());
        } finally {
            remove_filter('pre_http_request', $fake, 10);
        }
        if ($upload && !empty($upload['file'])) {
            $files[] = $upload['file'];
        }
        return $upload;
    };

    try {
        FsTest::case('image metadata: an emailed JPEG loses GPS and camera details, and nothing else', function () use ($emailAttachment, $fixtures) {
            $original = file_get_contents($fixtures . 'exif-gps.jpg');
            $before = @exif_read_data($fixtures . 'exif-gps.jpg');
            FsTest::assert(!empty($before['GPSLatitude']) && ($before['Make'] ?? '') === 'NIKON', 'the fixture carries GPS and camera data');

            // A colour profile (APP2 ICC_PROFILE) that must survive: dropping it shifts wide-gamut phone colours.
            $icc = "ICC_PROFILE\0\x01\x01" . str_repeat('P', 32);
            $withIcc = "\xFF\xD8\xFF\xE2" . pack('n', strlen($icc) + 2) . $icc . substr($original, 2);

            $upload = $emailAttachment(FsTest::uniq('photo') . '.jpg', 'image/jpeg', $withIcc);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');

            $stored = file_get_contents($upload['file']);
            $after = @exif_read_data($upload['file']) ?: [];
            FsTest::assert(empty($after['GPSLatitude']) && empty($after['Make']) && empty($after['Model']), 'no GPS or camera data left');
            FsTest::assert(strpos($stored, 'NIKON') === false, 'no camera make anywhere in the file');
            FsTest::assert(strpos($stored, $icc) !== false, 'the ICC colour profile is kept');
            FsTest::assertSame(substr($original, strpos($original, "\xFF\xDA")), substr($stored, strpos($stored, "\xFF\xDA")), 'the compressed image data is byte-identical (not re-encoded)');
            FsTest::assertSame([40, 20], array_slice((array) getimagesize($upload['file']), 0, 2), 'still a readable 40x20 JPEG');
            // No clearstatcache() here: the attachment row records filesize() in the same request.
            FsTest::assertSame(strlen($stored), filesize($upload['file']), 'filesize() reports the stripped size');
        });

        FsTest::case('image metadata: images a phone appends after the photo (and their index) are dropped', function () use ($emailAttachment, $fixtures) {
            $original = file_get_contents($fixtures . 'exif-gps.jpg');
            // A multi-picture JPEG: an APP2 "MPF" index after SOI, and a second JPEG with its own GPS after EOI.
            $mpf = "\xFF\xE2" . pack('n', 10) . "MPF\0II*\0";
            $multi = "\xFF\xD8" . $mpf . substr($original, 2) . $original;

            $upload = $emailAttachment(FsTest::uniq('multi') . '.jpg', 'image/jpeg', $multi);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');

            $stored = file_get_contents($upload['file']);
            FsTest::assert(strpos($stored, 'NIKON') === false, 'no camera make left in the appended image');
            FsTest::assert(strpos($stored, "MPF\0") === false, 'no index pointing at the dropped images');
            FsTest::assertSame([40, 20], array_slice((array) getimagesize($upload['file']), 0, 2), 'the primary image is kept');
        });

        FsTest::case('image metadata: a photo stored sideways keeps only its orientation, so it still displays upright', function () use ($emailAttachment, $fixtures) {
            $upload = $emailAttachment(FsTest::uniq('rotated') . '.jpg', 'image/jpeg', file_get_contents($fixtures . 'exif-gps-rotated.jpg'));
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');

            $after = @exif_read_data($upload['file']) ?: [];
            FsTest::assert(empty($after['GPSLatitude']) && empty($after['Make']), 'no GPS or camera data left');
            FsTest::assertSame(6, (int) ($after['Orientation'] ?? 0), 'the Orientation tag is kept for viewers to apply');
            FsTest::assertSame([40, 20], array_slice((array) getimagesize($upload['file']), 0, 2), 'the pixels are untouched');
        });

        FsTest::case('image metadata: an emailed PNG loses its eXIf and text chunks', function () use ($emailAttachment, $fixtures) {
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVQI12P4z8AAAAMBAQAY3Y2wAAAAAElFTkSuQmCC');
            $chunk = function ($type, $payload) {
                return pack('N', strlen($payload)) . $type . $payload . pack('N', crc32($type . $payload));
            };
            $jpeg = file_get_contents($fixtures . 'exif-gps.jpg');
            $tiff = substr($jpeg, strpos($jpeg, "Exif\0\0") + 6);
            $iend = strpos($png, 'IEND') - 4;
            $tagged = substr($png, 0, $iend) . $chunk('eXIf', $tiff) . $chunk('tEXt', "Comment\0taken at home") . substr($png, $iend);

            $upload = $emailAttachment(FsTest::uniq('tagged') . '.png', 'image/png', $tagged);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');
            FsTest::assertSame($png, file_get_contents($upload['file']), 'only the metadata chunks were removed');
        });

        FsTest::case('image metadata: a PNG with no IEND, which browsers still show, loses its metadata', function () use ($emailAttachment, $fixtures) {
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVQI12P4z8AAAAMBAQAY3Y2wAAAAAElFTkSuQmCC');
            $chunk = function ($type, $payload) {
                return pack('N', strlen($payload)) . $type . $payload . pack('N', crc32($type . $payload));
            };
            $jpeg = file_get_contents($fixtures . 'exif-gps.jpg');
            $iend = strpos($png, 'IEND') - 4;
            $noIend = substr($png, 0, $iend);
            $tagged = $noIend . $chunk('eXIf', substr($jpeg, strpos($jpeg, "Exif\0\0") + 6)) . $chunk('tEXt', "Comment\0taken at home");

            $upload = $emailAttachment(FsTest::uniq('no-iend') . '.png', 'image/png', $tagged);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');
            FsTest::assertSame($noIend, file_get_contents($upload['file']), 'only the metadata chunks were removed');

            // A chunk that runs past the end is still a broken file: kept as uploaded.
            $cut = substr($tagged, 0, -3);
            $upload = $emailAttachment(FsTest::uniq('cut-chunk') . '.png', 'image/png', $cut);
            FsTest::assert(!empty($upload['file']), 'the cut attachment is stored');
            FsTest::assertSame($cut, file_get_contents($upload['file']), 'a cut-off chunk leaves the file as uploaded');
        });

        FsTest::case('image metadata: an emailed WebP loses its EXIF and XMP chunks', function () use ($emailAttachment, $fixtures) {
            if (!function_exists('imagewebp')) {
                FsTest::skip('GD has no WebP support');
                return;
            }
            $image = imagecreatetruecolor(4, 2);
            ob_start();
            imagewebp($image);
            $simple = ob_get_clean();
            imagedestroy($image);

            $chunk = function ($fourCC, $payload) {
                return $fourCC . pack('V', strlen($payload)) . $payload . ((strlen($payload) & 1) ? "\0" : '');
            };
            $jpeg = file_get_contents($fixtures . 'exif-gps.jpg');
            $tiff = substr($jpeg, strpos($jpeg, "Exif\0\0") + 6);
            // Extended WebP: VP8X with the EXIF (0x08) and XMP (0x04) flags, the image, then both metadata chunks.
            $vp8x = $chunk('VP8X', chr(0x0C) . "\0\0\0" . substr(pack('V', 3), 0, 3) . substr(pack('V', 1), 0, 3));
            $body = 'WEBP' . $vp8x . substr($simple, 12) . $chunk('EXIF', $tiff) . $chunk('XMP ', '<x:xmpmeta>NIKON</x:xmpmeta>');
            $webp = 'RIFF' . pack('V', strlen($body)) . $body;

            $upload = $emailAttachment(FsTest::uniq('tagged') . '.webp', 'image/webp', $webp);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');

            $stored = file_get_contents($upload['file']);
            FsTest::assert(strpos($stored, 'NIKON') === false, 'no camera make left');
            FsTest::assert(strpos($stored, 'EXIF') === false && strpos($stored, 'XMP ') === false, 'no EXIF or XMP chunk left');
            FsTest::assertSame(0, ord($stored[20]) & 0x0C, 'the VP8X flags no longer announce EXIF or XMP');
            FsTest::assertSame([4, 2], array_slice((array) getimagesize($upload['file']), 0, 2), 'still a readable 4x2 WebP');
        });

        FsTest::case('image metadata: an emailed GIF loses its XMP and comments, and keeps its animation loop', function () use ($emailAttachment) {
            $image = imagecreatetruecolor(4, 2);
            ob_start();
            imagegif($image);
            $plain = 'GIF89a' . substr(ob_get_clean(), 6);
            imagedestroy($image);

            $packed = ord($plain[10]);
            $header = 13 + (($packed & 0x80) ? 3 * (2 << ($packed & 0x07)) : 0);
            $loop = "!\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
            // XMP as Adobe writes it: raw packet, then a 258-byte "magic trailer" so sub-block readers land on a terminator.
            $xmp = "!\xFF\x0BXMP DataXMP" . '<x:xmpmeta><exif:GPSLatitude>51,30N</exif:GPSLatitude></x:xmpmeta>' . "\x01" . implode('', array_map('chr', range(0xFF, 0x00))) . "\x00";
            $comment = "!\xFE\x0Etaken at home\x00\x00";
            $tagged = substr($plain, 0, $header) . $loop . $xmp . $comment . substr($plain, $header);

            $upload = $emailAttachment(FsTest::uniq('tagged') . '.gif', 'image/gif', $tagged);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');
            FsTest::assertSame(substr($plain, 0, $header) . $loop . substr($plain, $header), file_get_contents($upload['file']), 'only the XMP and comment blocks were removed');
            FsTest::assertSame([4, 2], array_slice((array) getimagesize($upload['file']), 0, 2), 'still a readable 4x2 GIF');
        });

        FsTest::case('image metadata: a GIF cut off inside a block is stored as uploaded', function () use ($emailAttachment) {
            $image = imagecreatetruecolor(4, 2);
            ob_start();
            imagegif($image);
            $cut = substr(ob_get_clean(), 0, -4);
            imagedestroy($image);

            $upload = $emailAttachment(FsTest::uniq('cut') . '.gif', 'image/gif', $cut);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');
            FsTest::assertSame($cut, file_get_contents($upload['file']), 'bytes unchanged');
        });

        FsTest::case('image metadata: an emailed JPEG named .png (typed by its name) is still stripped', function () use ($emailAttachment, $fixtures) {
            $upload = $emailAttachment(FsTest::uniq('disguised') . '.png', 'image/png', file_get_contents($fixtures . 'exif-gps.jpg'));
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');
            FsTest::assertSame('image/png', $upload['type'], 'the stored type still comes from the name');
            FsTest::assert(strpos(file_get_contents($upload['file']), 'NIKON') === false, 'no camera make left');
        });

        FsTest::case('image metadata: a PNG without metadata is stored untouched', function () use ($emailAttachment) {
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVQI12P4z8AAAAMBAQAY3Y2wAAAAAElFTkSuQmCC');
            $upload = $emailAttachment(FsTest::uniq('pixel') . '.png', 'image/png', $png);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');
            FsTest::assertSame($png, file_get_contents($upload['file']), 'bytes unchanged');
        });

        FsTest::case('image metadata: a malformed JPEG is stored as uploaded', function () use ($emailAttachment, $fixtures) {
            $original = file_get_contents($fixtures . 'exif-gps.jpg');
            $truncated = substr($original, 0, 40);
            $upload = $emailAttachment(FsTest::uniq('broken') . '.jpg', 'image/jpeg', $truncated);
            if (empty($upload['file'])) {
                FsTest::skip('the truncated file was not accepted as an attachment');
                return;
            }
            FsTest::assertSame($truncated, file_get_contents($upload['file']), 'bytes unchanged');
            FsTest::assert(!is_file($upload['file'] . '.fs-tmp'), 'no temp file left behind');
        });

        FsTest::case('image metadata: a JPEG cut short (no end marker) still loses GPS and camera details', function () use ($emailAttachment, $fixtures) {
            $original = file_get_contents($fixtures . 'exif-gps.jpg');
            $variants = [
                'no-eoi'   => substr($original, 0, -2),
                'mid-scan' => substr($original, 0, strrpos($original, "\xFF\xD9") - 20),
            ];

            foreach ($variants as $label => $cut) {
                $upload = $emailAttachment(FsTest::uniq($label) . '.jpg', 'image/jpeg', $cut);
                FsTest::assert(!empty($upload['file']), "$label: the attachment is stored");

                $stored = file_get_contents($upload['file']);
                $after = @exif_read_data($upload['file']) ?: [];
                FsTest::assert(empty($after['GPSLatitude']) && strpos($stored, 'NIKON') === false, "$label: no GPS or camera data left");
                $scan = strpos($cut, "\xFF\xDA");
                FsTest::assertSame(substr($cut, $scan), substr($stored, strpos($stored, "\xFF\xDA")), "$label: the image data is kept byte for byte");
            }
        });

        FsTest::case('image metadata: stray bytes between JPEG segments do not stop the strip', function () use ($emailAttachment, $fixtures) {
            $original = file_get_contents($fixtures . 'exif-gps.jpg');
            $comment = "\xFF\xFE" . pack('n', 7) . 'hello';
            // Padding after a header segment, which libjpeg and browsers skip.
            $padded = "\xFF\xD8" . $comment . "\x00\x00" . substr($original, 2);

            $upload = $emailAttachment(FsTest::uniq('padded') . '.jpg', 'image/jpeg', $padded);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');

            $after = @exif_read_data($upload['file']) ?: [];
            FsTest::assert(empty($after['GPSLatitude']) && strpos(file_get_contents($upload['file']), 'NIKON') === false, 'no GPS or camera data left');
            FsTest::assertSame([40, 20], array_slice((array) getimagesize($upload['file']), 0, 2), 'still a readable 40x20 JPEG');
        });

        FsTest::case('image metadata: a JPEG loses its XMP (APP1) and IPTC (APP13) blocks', function () use ($emailAttachment, $fixtures) {
            $original = file_get_contents($fixtures . 'exif-gps.jpg');
            $xmp = "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta><exif:GPSLatitude>51,30N</exif:GPSLatitude></x:xmpmeta>";
            $iptc = "Photoshop 3.0\0" . '8BIM' . "\x04\x04\0\0" . pack('N', 12) . "\x1C\x02\x5A\0\x08Shoreham";
            $segment = function ($marker, $payload) {
                return "\xFF" . $marker . pack('n', strlen($payload) + 2) . $payload;
            };
            $tagged = "\xFF\xD8" . $segment("\xE1", $xmp) . $segment("\xED", $iptc) . substr($original, 2);

            $upload = $emailAttachment(FsTest::uniq('xmp-iptc') . '.jpg', 'image/jpeg', $tagged);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');

            $stored = file_get_contents($upload['file']);
            FsTest::assert(strpos($stored, 'ns.adobe.com/xap') === false && strpos($stored, 'GPSLatitude') === false, 'no XMP left');
            FsTest::assert(strpos($stored, 'Photoshop 3.0') === false && strpos($stored, 'Shoreham') === false, 'no IPTC left');
            FsTest::assertSame([40, 20], array_slice((array) getimagesize($upload['file']), 0, 2), 'still a readable 40x20 JPEG');
        });

        FsTest::case('image metadata: a 60000x60000 JPEG is stripped without decoding its pixels', function () use ($emailAttachment, $fixtures) {
            $original = file_get_contents($fixtures . 'exif-gps.jpg');
            // Declare huge dimensions in the frame header: decoding would need gigabytes, the byte rewrite does not.
            $sof = false;
            foreach (["\xFF\xC0", "\xFF\xC2"] as $marker) {
                for ($at = strpos($original, $marker); $at !== false; $at = strpos($original, $marker, $at + 1)) {
                    if (substr($original, $at + 5, 4) === pack('nn', 20, 40)) {
                        $sof = $at;
                        break 2;
                    }
                }
            }
            FsTest::assert($sof !== false, 'the fixture has a 40x20 frame header');
            $huge = substr_replace($original, pack('nn', 60000, 60000), $sof + 5, 4);

            if (!function_exists('memory_reset_peak_usage')) {
                FsTest::skip('memory_reset_peak_usage() needs PHP 8.2');
                return;
            }
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $upload = $emailAttachment(FsTest::uniq('huge') . '.jpg', 'image/jpeg', $huge);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');
            FsTest::assert(memory_get_peak_usage() - $before < 32 * MB_IN_BYTES, 'the strip stays far below a decode of 60000x60000 pixels');

            $stored = file_get_contents($upload['file']);
            FsTest::assert(strpos($stored, 'NIKON') === false, 'no camera make left');
            FsTest::assertSame([60000, 60000], array_slice((array) getimagesize($upload['file']), 0, 2), 'the frame header is kept as uploaded');
        });

        FsTest::case('image metadata: a WebP too large for the memory left is kept as uploaded instead of a fatal', function () use (&$files) {
            // The strip raises the limit to WP_MAX_MEMORY_LIMIT, as a web request does. A WebP rewrite peaks at four
            // copies, so size the file between a quarter and a third of what is left: a three-copy reserve lets it through.
            $savedLimit = ini_get('memory_limit');
            ini_set('memory_limit', WP_MAX_MEMORY_LIMIT);
            $left = wp_convert_hr_to_bytes(WP_MAX_MEMORY_LIMIT) - memory_get_usage(true);
            $imageBytes = (int) ($left / 4) + 2 * MB_IN_BYTES;
            $imageBytes += $imageBytes & 1;
            FsTest::assert($imageBytes < $left / 3, 'the file fits a three-copy reserve');

            $tiff = "MM\x00\x2A" . pack('N', 8) . pack('n', 1) . pack('nnN', 0x0112, 3, 1) . pack('nn', 6, 0) . pack('N', 0) . 'NIKON';
            $exif = 'EXIF' . pack('V', strlen($tiff)) . $tiff . ((strlen($tiff) & 1) ? "\0" : '');
            $vp8x = 'VP8X' . pack('V', 10) . chr(0x08) . "\0\0\0" . substr(pack('V', 99), 0, 3) . substr(pack('V', 99), 0, 3);
            $riffSize = 4 + strlen($vp8x) + 8 + $imageBytes + strlen($exif);

            $path = get_temp_dir() . FsTest::uniq('big') . '.webp';
            $files[] = $path;
            $handle = fopen($path, 'wb');
            fwrite($handle, 'RIFF' . pack('V', $riffSize) . 'WEBP' . $vp8x . 'VP8 ' . pack('V', $imageBytes));
            $block = str_repeat('v', MB_IN_BYTES);
            for ($written = 0; $written < $imageBytes; $written += strlen($block)) {
                fwrite($handle, $imageBytes - $written >= MB_IN_BYTES ? $block : substr($block, 0, $imageBytes - $written));
            }
            fwrite($handle, $exif);
            fclose($handle);
            $hash = md5_file($path);

            try {
                $result = UploadService::stripImageMetadata($path);
            } finally {
                ini_set('memory_limit', $savedLimit);
            }

            FsTest::assertSame(false, $result, 'the strip is skipped');
            FsTest::assertSame($hash, md5_file($path), 'bytes unchanged');
        });

        FsTest::case('image metadata: a PNG eXIf with the JPEG-style Exif prefix keeps its orientation', function () use ($emailAttachment) {
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVQI12P4z8AAAAMBAQAY3Y2wAAAAAElFTkSuQmCC');
            $chunk = function ($type, $payload) {
                return pack('N', strlen($payload)) . $type . $payload . pack('N', crc32($type . $payload));
            };
            $tiff = "MM\x00\x2A" . pack('N', 8) . pack('n', 1) . pack('nnN', 0x0112, 3, 1) . pack('nn', 6, 0) . pack('N', 0) . 'NIKON';
            $iend = strpos($png, 'IEND') - 4;
            $tagged = substr($png, 0, $iend) . $chunk('eXIf', "Exif\0\0" . $tiff) . substr($png, $iend);

            $upload = $emailAttachment(FsTest::uniq('prefixed') . '.png', 'image/png', $tagged);
            FsTest::assert(!empty($upload['file']), 'the attachment is stored');

            $stored = file_get_contents($upload['file']);
            FsTest::assert(strpos($stored, 'NIKON') === false, 'no camera make left');
            $at = strpos($stored, 'eXIf');
            FsTest::assert($at !== false, 'a minimal eXIf is kept');
            FsTest::assertSame(6, ImageMetaStripper::readTiffOrientation(substr($stored, $at + 4, unpack('N', substr($stored, $at - 4, 4))[1])), 'with Orientation 6');
        });

        FsTest::case('image metadata: an upload that throws does not leave the strip filter on', function () {
            $throwing = new class {
                public function toArray()
                {
                    throw new \RuntimeException('bad upload');
                }
            };
            try {
                FileSystem::setSubDir('temp_files')->put([$throwing]);
                FsTest::assert(false, 'put() throws');
            } catch (\RuntimeException $e) {
                FsTest::assertSame('bad upload', $e->getMessage(), 'the upload exception surfaces');
            }
            FsTest::assertSame(false, has_filter('wp_handle_upload', [UploadService::class, 'stripUploadedImage']), 'the strip filter is removed');
        });

        FsTest::case('image metadata: an image an agent attaches through MCP is stripped', function () use ($fixtures) {
            $ticket = FsFactory::ticket();
            try {
                $staged = AttachmentStager::stage(
                    [['filename' => 'photo.jpg', 'content_base64' => base64_encode(file_get_contents($fixtures . 'exif-gps.jpg'))]],
                    $ticket,
                    MCPHelper::resolveAgent()
                );
                FsTest::assert(is_array($staged) && count($staged) === 1, 'the photo is staged, got: ' . (is_wp_error($staged) ? $staged->get_error_message() : wp_json_encode($staged)));

                $attachment = Attachment::where('ticket_id', $ticket->id)->first();
                $stored = file_get_contents($attachment->file_path);
                FsTest::assert(strpos($stored, 'NIKON') === false, 'no camera make left');
                FsTest::assert(empty((@exif_read_data($attachment->file_path) ?: [])['GPSLatitude']), 'no GPS left');
                FsTest::assertSame(strlen($stored), (int) $attachment->file_size, 'file_size is the stripped size');
            } finally {
                foreach (Attachment::where('ticket_id', $ticket->id)->get() as $attachment) {
                    if ($attachment->file_path && file_exists($attachment->file_path)) {
                        wp_delete_file($attachment->file_path);
                    }
                    $attachment->delete();
                }
            }
        });

        FsTest::case('image metadata: an image a ticket importer downloads is stripped', function () use ($fixtures, &$files, &$dirs) {
            if (!BaseImporter::isSafeRemoteUrl('https://example.com/photo.jpg')) {
                FsTest::skip('example.com does not resolve in this lab');
                return;
            }
            $body = file_get_contents($fixtures . 'exif-gps.jpg');
            $fake = function () use ($body) {
                return [
                    'headers'  => ['content-type' => 'image/jpeg'],
                    'body'     => $body,
                    'response' => ['code' => 200, 'message' => 'OK'],
                    'cookies'  => [],
                    'filename' => null,
                ];
            };
            add_filter('pre_http_request', $fake, 10, 3);
            try {
                $path = BaseImporter::downloadFile('https://example.com/photo.jpg', get_temp_dir() . FsTest::uniq('import'), FsTest::uniq('photo') . '.jpg');
            } finally {
                remove_filter('pre_http_request', $fake, 10);
            }
            FsTest::assert(is_string($path) && is_file($path), 'the attachment is saved');
            $files[] = $path;
            $dirs[] = dirname($path);

            FsTest::assert(strpos(file_get_contents($path), 'NIKON') === false, 'no camera make left');
            FsTest::assert(!glob(dirname($path) . '/*.part*'), 'no temp file left behind');
        });

        FsTest::case('image metadata: the setting is on by default, and turning it off keeps the file as uploaded', function () use ($emailAttachment, $fixtures) {
            $saved = Meta::where('object_type', 'option')->where('key', 'global_business_settings')->value('value');
            $original = file_get_contents($fixtures . 'exif-gps.jpg');
            try {
                Meta::where('object_type', 'option')->where('key', 'global_business_settings')->delete();
                FsTest::assertSame('yes', (new Settings())->globalBusinessSettings(false)['strip_image_metadata'], 'on for a site that never saved it');

                Helper::updateOption('global_business_settings', ['strip_image_metadata' => 'no']);
                (new Settings())->globalBusinessSettings(false);
                $upload = $emailAttachment(FsTest::uniq('setting-off') . '.jpg', 'image/jpeg', $original);
                FsTest::assertSame($original, file_get_contents($upload['file']), 'bytes unchanged');
            } finally {
                if ($saved === null) {
                    Meta::where('object_type', 'option')->where('key', 'global_business_settings')->delete();
                } else {
                    Helper::updateOption('global_business_settings', Helper::safeUnserialize($saved));
                }
                (new Settings())->globalBusinessSettings(false);
            }
        });

        FsTest::case('image metadata: fluent_support/strip_image_metadata false keeps the file as uploaded', function () use ($emailAttachment, $fixtures) {
            $original = file_get_contents($fixtures . 'exif-gps.jpg');
            add_filter('fluent_support/strip_image_metadata', '__return_false');
            try {
                $upload = $emailAttachment(FsTest::uniq('kept') . '.jpg', 'image/jpeg', $original);
            } finally {
                remove_filter('fluent_support/strip_image_metadata', '__return_false');
            }
            FsTest::assertSame($original, file_get_contents($upload['file']), 'bytes unchanged');
        });
    } finally {
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        foreach ($dirs as $dir) {
            @rmdir($dir);
        }
    }
};
