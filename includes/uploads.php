<?php
/**
 * Safe Image Upload Validation & Cleanup Helpers.
 */

if (!function_exists('aegis_validate_image_upload')) {
    /**
     * Validates an uploaded image file against extension, MIME type, image headers, and size.
     * Returns ['ok' => true, 'ext' => string] or ['ok' => false, 'error' => string].
     */
    function aegis_validate_image_upload(array $file, int $max_bytes = 5242880): array
    {
        if (!isset($file['error']) || is_array($file['error'])) {
            return ['ok' => false, 'error' => 'Invalid file upload payload.'];
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors = [
                UPLOAD_ERR_INI_SIZE   => 'Uploaded file exceeds the server size limit.',
                UPLOAD_ERR_FORM_SIZE  => 'Uploaded file exceeds the allowed size limit.',
                UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded. Please try again.',
                UPLOAD_ERR_NO_FILE    => 'Please choose an image file to upload.',
                UPLOAD_ERR_NO_TMP_DIR => 'Server temporary upload directory is missing.',
                UPLOAD_ERR_CANT_WRITE => 'Server could not write the uploaded file.',
                UPLOAD_ERR_EXTENSION  => 'File upload was stopped by a server extension.',
            ];
            return ['ok' => false, 'error' => $errors[$file['error']] ?? 'File upload failed.'];
        }

        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $max_bytes) {
            $mb = round($max_bytes / 1048576, 1);
            return ['ok' => false, 'error' => "Image must be between 1 byte and {$mb} MB."];
        }

        $tmp_name = (string)($file['tmp_name'] ?? '');
        if ($tmp_name === '' || !is_uploaded_file($tmp_name)) {
            return ['ok' => false, 'error' => 'Invalid temporary upload file.'];
        }

        $orig_name = (string)($file['name'] ?? '');
        $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
        $allowed_exts = ['jpg', 'jpeg', 'png', 'webp'];
        if (!in_array($ext, $allowed_exts, true)) {
            return ['ok' => false, 'error' => 'Only JPG, JPEG, PNG, and WEBP images are allowed.'];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmp_name);
        $allowed_mimes = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
        ];
        if (!in_array($mime, array_values($allowed_mimes), true) || $allowed_mimes[$ext] !== $mime) {
            return ['ok' => false, 'error' => 'Uploaded file content does not match a valid image type.'];
        }

        if (@getimagesize($tmp_name) === false) {
            return ['ok' => false, 'error' => 'Uploaded file is not a readable image.'];
        }

        return ['ok' => true, 'ext' => $ext === 'jpeg' ? 'jpg' : $ext];
    }
}

if (!function_exists('aegis_safe_delete_upload')) {
    /**
     * Deletes an old uploaded file only if it resolves strictly inside $allowed_dir.
     */
    function aegis_safe_delete_upload(?string $relative_path, string $allowed_dir): bool
    {
        $relative_path = trim((string)$relative_path);
        if ($relative_path === '' || $relative_path === 'default.png') {
            return false;
        }

        $base_real = realpath($allowed_dir);
        $file_real = realpath($relative_path);
        if ($base_real === false || $file_real === false || !is_file($file_real)) {
            return false;
        }

        $base_prefix = rtrim($base_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strpos($file_real, $base_prefix) !== 0) {
            return false;
        }

        return @unlink($file_real);
    }
}
