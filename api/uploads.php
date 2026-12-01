<?php
// Endpoints for image uploads.

// POST /api/uploads   (multipart/form-data, field "image")
// Only logged-in users can upload. Returns { "url": "/api/uploads/….jpg" }.
// Note: this is not JSON, but CSRF is still prevented – the session cookie is
// SameSite=Lax, so a form on another website is sent without it (→ 401).
function uploadImage(): never
{
    requireLogin();
    $url = saveUploadedImage($_FILES['image'] ?? null);
    sendJson(['url' => $url], 201);
}

// GET /api/uploads/3f9a….jpg
// The router only lets through names of 32 hex characters + extension,
// so "../config/config.php" can never be requested here.
function serveUpload(string $name): never
{
    $path = UPLOAD_DIR . '/' . $name;
    if (!is_file($path)) {
        sendError('Obrázok neexistuje.', 404);
    }

    $extension = pathinfo($name, PATHINFO_EXTENSION);
    header('Content-Type: ' . array_search($extension, UPLOAD_TYPES, true));
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=31536000, immutable');   // the name never changes → cache forever
    readfile($path);
    exit;
}
