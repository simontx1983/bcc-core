<?php
/**
 * What PeepSoPhotoWriter needs beyond add-post-guard-stubs.php: an upload
 * that counts as one, a temp folder, and a picture that is accepted as it is.
 * PeepSo's own photo storage is not modelled.
 *
 * ⚠ SUBPROCESS-ONLY, like the file it goes with.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('PeepSoPhotosModel', false)) {
        class PeepSoPhotosModel
        {
            public function get_tmp_dir(): string
            {
                return (string) $GLOBALS['__bcc_apg']['tmp_dir'];
            }
        }
    }
}

namespace BCC\Core\Media {
    if (!class_exists(ImageNormaliser::class, false)) {
        final class ImageNormaliser
        {
            public static function normalise(string $path): bool
            {
                return is_file($path);
            }
        }
    }
}

namespace BCC\Core\PeepSo {
    if (!\function_exists('BCC\Core\PeepSo\is_uploaded_file')) {
        function is_uploaded_file(string $path): bool
        {
            return is_file($path);
        }

        function move_uploaded_file(string $from, string $to): bool
        {
            return rename($from, $to);
        }

        /** @return array{ext: string, type: string} */
        function wp_check_filetype_and_ext(string $path, string $name): array
        {
            unset($path, $name);

            return ['ext' => 'jpg', 'type' => 'image/jpeg'];
        }
    }
}
