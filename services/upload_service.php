<?php
// Saving and serving uploaded listing images.
//
// Files are stored in backend/uploads/ under a random name, e.g. 3f9a…c1.jpg,
// and served by the API at /api/uploads/3f9a…c1.jpg.
// The user's original file name is never used (it could contain "../" or "evil.php").

const UPLOAD_DIR       = __DIR__ . '/../uploads';
const UPLOAD_MAX_BYTES = 5 * 1024 * 1024;   // 5 MB (PHP itself must allow it, see package.json "api")
const UPLOAD_TYPES     = [                  // real content type → file extension
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
];
const UPLOAD_URL_PATTERN = '#^/api/uploads/([a-f0-9]{32}\.(?:jpg|png|webp))$#';

/**
 * Checks an uploaded file from $_FILES and saves it. Returns its URL.
 * Throws ApiException if the file is missing, too big or not an image.
 */
function saveUploadedImage(?array $file): string
{
    if ($file === null || !isset($file['error']) || is_array($file['error'])) {
        throw new ApiException('Vyberte obrázok.', 422);
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
        throw new ApiException('Obrázok je príliš veľký (max. 5 MB).', 422);
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new ApiException('Obrázok sa nepodarilo nahrať.', 422);
    }
    if ($file['size'] > UPLOAD_MAX_BYTES) {
        throw new ApiException('Obrázok je príliš veľký (max. 5 MB).', 422);
    }

    // The type is read from the file's CONTENT, not from its name or from what the
    // browser claims – a renamed "virus.exe → photo.jpg" is rejected here.
    $type = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset(UPLOAD_TYPES[$type]) || getimagesize($file['tmp_name']) === false) {
        throw new ApiException('Povolené sú len obrázky JPG, PNG alebo WebP.', 422);
    }

    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0755, true);
    }
    $name = bin2hex(random_bytes(16)) . '.' . UPLOAD_TYPES[$type];   // random, impossible to guess

    // move_uploaded_file only accepts files that really came from this upload request.
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . '/' . $name)) {
        throw new RuntimeException('Could not save uploaded file.');
    }
    return '/api/uploads/' . $name;
}

/** true if the URL points to an image that was uploaded to this server. */
function isUploadedImageUrl(string $url): bool
{
    return preg_match(UPLOAD_URL_PATTERN, $url, $m) === 1 && is_file(UPLOAD_DIR . '/' . $m[1]);
}
