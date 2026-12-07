<?php
// Interactive API documentation (Swagger UI) – for development only.
//
//   http://localhost:4200/api/docs              → Swagger UI page
//   http://localhost:4200/api/docs/openapi.yaml → the API description it reads
//
// Opened through the Angular address (:4200), Swagger runs on the same origin as the
// website, so after "POST /auth/login" the session cookie is sent with every request.

const SWAGGER_UI_VERSION = '5.36.0';

// The docs exist only on the PHP development server (php -S / npm run api).
// On a real web server (Apache) PHP_SAPI is different, so these routes are not registered.
function docsEnabled(): bool
{
    return PHP_SAPI === 'cli-server';
}

// GET /api/docs
function showDocs(): never
{
    $version = SWAGGER_UI_VERSION;
    header('Content-Type: text/html; charset=utf-8');
    echo <<<HTML
    <!DOCTYPE html>
    <html lang="sk">
    <head>
      <meta charset="utf-8">
      <title>Sellio API – Swagger UI</title>
      <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swagger-ui-dist@{$version}/swagger-ui.css">
    </head>
    <body>
      <div id="swagger-ui"></div>
      <script src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@{$version}/swagger-ui-bundle.js"></script>
      <script>
        SwaggerUIBundle({
          url: '/api/docs/openapi.yaml',
          dom_id: '#swagger-ui',
          deepLinking: true,
          tryItOutEnabled: true,          // "Try it out" is open right away
          displayRequestDuration: true,
          requestInterceptor: (request) => {
            request.credentials = 'same-origin';   // send the session cookie (login state)
            return request;
          }
        });
      </script>
    </body>
    </html>
    HTML;
    exit;
}

// GET /api/docs/openapi.yaml
function showOpenApiSpec(): never
{
    header('Content-Type: application/yaml; charset=utf-8');
    readfile(__DIR__ . '/../docs/openapi.yaml');
    exit;
}
