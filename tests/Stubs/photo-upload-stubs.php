<?php

/**
 * ⚠⚠ SUBPROCESS-ONLY, required by the one test that drives
 * PeepSoPhotoWriter::createSelfPhotoPost() to its group attach.
 *
 * The writer's upload steps call PHP's is_uploaded_file() and
 * move_uploaded_file(), which refuse any file that did not arrive by HTTP
 * upload, and a unit run cannot produce one. They are called unqualified in
 * BCC\Core\PeepSo, so PHP resolves these namespaced versions first: a file
 * that exists counts as uploaded, and moving it copies it. The MIME check
 * answers JPEG, and PeepSoPhotosModel stages into $GLOBALS['__photo_tmp_dir'].
 * Nothing after the upload steps is touched.
 */

declare(strict_types=1);

namespace BCC\Core\PeepSo {
    if (!\function_exists('BCC\Core\PeepSo\is_uploaded_file')) {
        function is_uploaded_file(string $filename): bool
        {
            return \is_file($filename);
        }
    }

    if (!\function_exists('BCC\Core\PeepSo\move_uploaded_file')) {
        function move_uploaded_file(string $from, string $to): bool
        {
            return \copy($from, $to);
        }
    }

    if (!\function_exists('BCC\Core\PeepSo\wp_check_filetype_and_ext')) {
        /**
         * @param mixed $mimes
         * @return array{ext: string, type: string, proper_filename: false}
         */
        function wp_check_filetype_and_ext(string $file, string $filename, $mimes = null): array
        {
            unset($file, $filename, $mimes);

            return ['ext' => 'jpg', 'type' => 'image/jpeg', 'proper_filename' => false];
        }
    }
}

namespace {
    if (!\class_exists('PeepSoPhotosModel', false)) {
        class PeepSoPhotosModel
        {
            public function get_tmp_dir(): string
            {
                return (string) ($GLOBALS['__photo_tmp_dir'] ?? \sys_get_temp_dir());
            }
        }
    }
}
