<?php
// Endpoints for the "Môj účet" page. All of them need a logged-in user,
// and all of them work only with that user's own data (the id comes from the session).

// GET /api/account/bids
function myBidsEndpoint(): never
{
    sendJson(findMyBids(requireLogin()));
}

// GET /api/account/listings
function myListingsEndpoint(): never
{
    sendJson(findMyListings(requireLogin()));
}

// GET /api/account/orders
function myOrdersEndpoint(): never
{
    sendJson(findMyOrders(requireLogin()));
}

// GET /api/account/watchlist
function myWatchlistEndpoint(): never
{
    sendJson(findMyWatchlist(requireLogin()));
}

// PUT /api/account
// Body: { fullName, email, location }  – the username can't be changed.
function updateProfileEndpoint(): never
{
    $userId = requireLogin();
    $data   = validateProfileInput(readJsonBody(), $userId);

    updateProfile($userId, $data['fullName'], $data['email'], $data['location']);
    sendJson(formatUser(findUserById($userId)));
}

/**
 * Checks name, e-mail and location – the same rules as registration (api/auth.php).
 * Also used by the admin when editing someone else's account (api/admin.php).
 * $userId is the account being edited, so its own e-mail doesn't count as "taken".
 */
function validateProfileInput(array $body, int $userId): array
{
    $data = [
        'fullName' => bodyString($body, 'fullName'),
        'email'    => mb_strtolower(bodyString($body, 'email')),
        'location' => bodyString($body, 'location'),
    ];

    $errors = [];
    if (mb_strlen($data['fullName']) < 2 || mb_strlen($data['fullName']) > 100) {
        $errors['fullName'] = 'Zadajte meno a priezvisko (2–100 znakov).';
    }
    if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($data['email']) > 255) {
        $errors['email'] = 'Zadajte platnú e-mailovú adresu.';
    } elseif (isEmailTakenByOther($data['email'], $userId)) {
        $errors['email'] = 'Účet s týmto e-mailom už existuje.';
    }
    if (mb_strlen($data['location']) < 2 || mb_strlen($data['location']) > 100) {
        $errors['location'] = 'Zadajte lokalitu (2–100 znakov).';
    }
    if ($errors) {
        sendError('Skontrolujte vyplnené údaje.', 422, $errors);
    }
    return $data;
}

// PUT /api/account/password
// Body: { currentPassword, newPassword }
// The current password is required, so someone at an unlocked computer
// can't take over the account by changing the password.
function changePasswordEndpoint(): never
{
    $userId  = requireLogin();
    $body    = readJsonBody();
    $current = is_string($body['currentPassword'] ?? null) ? $body['currentPassword'] : '';
    $new     = is_string($body['newPassword'] ?? null) ? $body['newPassword'] : '';

    $user = findUserById($userId);
    if (!password_verify($current, $user['password_hash'])) {
        sendError('Skontrolujte vyplnené údaje.', 422, ['currentPassword' => 'Nesprávne aktuálne heslo.']);
    }
    if (strlen($new) < 8 || strlen($new) > 72) {
        sendError('Skontrolujte vyplnené údaje.', 422, ['newPassword' => 'Heslo musí mať 8–72 znakov.']);
    }

    updatePassword($userId, $new);
    session_regenerate_id(true);   // a new session id after a security change
    sendJson(['changed' => true]);
}
