<?php
// Endpoints of the administration. Every one starts with requireAdmin():
// a normal user gets 403, a logged-out visitor 401.

// GET /api/admin/users?q=jana
function adminListUsers(): never
{
    requireAdmin();
    sendJson(adminFindUsers(mb_substr(queryString('q'), 0, 100)));
}

// GET /api/admin/users/7 – the account with everything the user did.
// The "Môj účet" queries are reused here, just for another user.
function adminGetUser(string $id): never
{
    requireAdmin();
    $user = findUserById((int) $id);
    if ($user === null) {
        sendError('Používateľ neexistuje.', 404);
    }
    sendJson([
        'user'     => adminFormatUser($user),
        'listings' => findMyListings((int) $id),
        'bids'     => findMyBids((int) $id),
        'orders'   => findMyOrders((int) $id),
    ]);
}

// PUT /api/admin/users/7 – edit name, e-mail and location (not the password:
// an admin should never know or set other people's passwords).
function adminUpdateUser(string $id): never
{
    requireAdmin();
    if (findUserById((int) $id) === null) {
        sendError('Používateľ neexistuje.', 404);
    }
    $data = validateProfileInput(readJsonBody(), (int) $id);   // the same rules as "Môj účet"
    updateProfile((int) $id, $data['fullName'], $data['email'], $data['location']);
    sendJson(adminFormatUser(findUserById((int) $id)));
}

// POST /api/admin/users/7/block   and   DELETE /api/admin/users/7/block
function adminBlockUser(string $id): never
{
    $adminId = requireAdmin();
    readJsonBody();   // JSON only (CSRF protection), the body itself is empty
    setUserBlocked((int) $id, true, $adminId);
    sendJson(adminFormatUser(findUserById((int) $id)));
}

function adminUnblockUser(string $id): never
{
    $adminId = requireAdmin();
    setUserBlocked((int) $id, false, $adminId);
    sendJson(adminFormatUser(findUserById((int) $id)));
}

// DELETE /api/admin/listings/5 – remove any listing (e.g. an inappropriate one)
function adminDeleteListingEndpoint(string $id): never
{
    requireAdmin();
    adminDeleteListing((int) $id);
    sendJson(['deleted' => true]);
}

// GET /api/admin/auctions/ended?state=unpaid
function adminEndedAuctions(): never
{
    requireAdmin();
    $state = queryString('state', 'all');
    if (!in_array($state, ['all', 'paid', 'unpaid', 'nobids'], true)) {
        sendError('Neplatný filter.', 400);
    }
    sendJson(adminFindEndedAuctions($state));
}
