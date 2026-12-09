<?php
// Single entry point of the API. Every request to /api/... arrives here.
//
// Development:  php -S localhost:8000 backend/index.php
// Angular (ng serve) forwards /api requests here via proxy.conf.json.

date_default_timezone_set('Europe/Bratislava');

require __DIR__ . '/config/database.php';
require __DIR__ . '/config/session.php';
require __DIR__ . '/helpers/response.php';
require __DIR__ . '/middleware/auth.php';
require __DIR__ . '/services/listing_service.php';
require __DIR__ . '/services/category_service.php';
require __DIR__ . '/services/user_service.php';
require __DIR__ . '/services/bid_service.php';
require __DIR__ . '/services/order_service.php';
require __DIR__ . '/services/upload_service.php';
require __DIR__ . '/services/account_service.php';
require __DIR__ . '/services/admin_service.php';
require __DIR__ . '/services/review_service.php';
require __DIR__ . '/api/listings.php';
require __DIR__ . '/api/categories.php';
require __DIR__ . '/api/auth.php';
require __DIR__ . '/api/bids.php';
require __DIR__ . '/api/orders.php';
require __DIR__ . '/api/watchlist.php';
require __DIR__ . '/api/uploads.php';
require __DIR__ . '/api/docs.php';
require __DIR__ . '/api/account.php';
require __DIR__ . '/api/admin.php';
require __DIR__ . '/api/reviews.php';

// A broken business rule (ApiException) → its message and status code.
// Any other error (e.g. database down) → log the details, send a generic 500.
// The real error message is never shown to the browser.
set_exception_handler(function (Throwable $e) {
    if ($e instanceof ApiException) {
        sendError($e->getMessage(), $e->status, $e->fields);  
    }
    error_log($e);
    sendError('Nastala chyba na serveri.', 500);
});

// Remember who is logged in (see config/session.php).
startSession();

// ---------------------------------------------------------------------
// Routes: [HTTP method, URL pattern, handler function]
// (\d+) captures a number from the URL and passes it to the handler.
// ---------------------------------------------------------------------
$routes = [
    ['GET',    '#^/api/health$#',                 fn() => sendJson(['status' => 'ok'])],
    ['GET',    '#^/api/categories$#',             'listCategories'],

    ['GET',    '#^/api/listings$#',               'listListings'],
    ['POST',   '#^/api/listings$#',               'createListingEndpoint'],
    ['GET',    '#^/api/listings/(\d+)$#',         'getListing'],
    ['PUT',    '#^/api/listings/(\d+)$#',         'updateListingEndpoint'],
    ['DELETE', '#^/api/listings/(\d+)$#',         'deleteListingEndpoint'],
    ['POST',   '#^/api/listings/(\d+)/bids$#',    'createBid'],
    ['POST',   '#^/api/listings/(\d+)/watch$#',   'watchListing'],
    ['DELETE', '#^/api/listings/(\d+)/watch$#',   'unwatchListing'],

    ['POST',   '#^/api/uploads$#',                'uploadImage'],
    // only names like 3f9a…c1.jpg (32 hex characters) – no "../" possible
   ['GET',    '#^/api/uploads/([a-f0-9]{32}\.(?:jpg|png|webp))$#', 'serveUpload'],

    ['POST',   '#^/api/orders$#',                 'createOrderEndpoint'],
    ['GET',    '#^/api/orders/(\d+)$#',           'getOrder'],

    ['POST',   '#^/api/auth/register$#',          'register'],
    ['POST',   '#^/api/auth/login$#',             'login'],
    ['POST',   '#^/api/auth/logout$#',            'logout'],
    ['GET',    '#^/api/auth/me$#',                'me'],

    // "Môj účet" – only the logged-in user's own data
    ['PUT',    '#^/api/account$#',                'updateProfileEndpoint'],
    ['PUT',    '#^/api/account/password$#',       'changePasswordEndpoint'],
    ['GET',    '#^/api/account/bids$#',           'myBidsEndpoint'],
    ['GET',    '#^/api/account/listings$#',       'myListingsEndpoint'],
    ['GET',    '#^/api/account/orders$#',         'myOrdersEndpoint'],
    ['GET',    '#^/api/account/watchlist$#',      'myWatchlistEndpoint'],

    // Administration – every handler checks requireAdmin()
    ['GET',    '#^/api/admin/users$#',                'adminListUsers'],
    ['GET',    '#^/api/admin/users/(\d+)$#',          'adminGetUser'],
    ['PUT',    '#^/api/admin/users/(\d+)$#',          'adminUpdateUser'],
    ['POST',   '#^/api/admin/users/(\d+)/block$#',    'adminBlockUser'],
    ['DELETE', '#^/api/admin/users/(\d+)/block$#',    'adminUnblockUser'],
    ['DELETE', '#^/api/admin/listings/(\d+)$#',       'adminDeleteListingEndpoint'],
    ['GET',    '#^/api/admin/auctions/ended$#',       'adminEndedAuctions'],
    ['DELETE', '#^/api/admin/reviews/(\d+)$#',        'adminDeleteReviewEndpoint'],

    // Reviews and the public seller profile (usernames: letters, digits, _)
    ['GET',    '#^/api/users/([a-zA-Z0-9_]{3,30})$#',          'getSellerProfile'],
    ['GET',    '#^/api/users/([a-zA-Z0-9_]{3,30})/reviews$#',  'getSellerReviews'],
    ['POST',   '#^/api/reviews$#',                    'createReviewEndpoint'],
    ['PUT',    '#^/api/reviews/(\d+)$#',              'updateReviewEndpoint'],
    ['DELETE', '#^/api/reviews/(\d+)$#',              'deleteReviewEndpoint'],
];

// Swagger UI (API documentation) – only on the development server, see api/docs.php
if (docsEnabled()) {
    $routes[] = ['GET', '#^/api/docs$#',              'showDocs'];
    $routes[] = ['GET', '#^/api/docs/openapi\.yaml$#', 'showOpenApiSpec'];
}

$method = $_SERVER['REQUEST_METHOD'];

$url = $_SERVER['REQUEST_URI'];
$path = parse_url($url, PHP_URL_PATH);
$path = rtrim($path, '/');

$pathExists = false;
foreach ($routes as [$routeMethod, $pattern, $handler]) {
    if (preg_match($pattern, $path, $matches)) {
        $pathExists = true;
        if ($routeMethod === $method) {
            $handler(...array_slice($matches, 1));   // e.g. getListing('5')
        }
    }
}

// The URL exists but not with this method (e.g. DELETE /api/listings) → 405
if ($pathExists) {
    sendError('Metóda nie je povolená.', 405);
}
sendError('Endpoint neexistuje.', 404);
