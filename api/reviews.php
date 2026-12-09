<?php
// Endpoints for reviews and the public seller profile.

// GET /api/users/jana_k – public seller profile (no login needed)
function getSellerProfile(string $username): never
{
    $profile = findSellerProfile($username);
    if ($profile === null) {
        sendError('Používateľ neexistuje.', 404);
    }
    sendJson($profile);
}

// GET /api/users/jana_k/reviews?limit=5 – the seller's reviews from all their listings
// (the listing detail page shows the 5 newest, the profile all of them)
function getSellerReviews(string $username): never
{
    $profile = findSellerProfile($username);
    if ($profile === null) {
        sendError('Používateľ neexistuje.', 404);
    }
    $limit = queryInt('limit', 0, 0, 100);   // 0 = all
    sendJson([
        'rating'  => $profile['rating'],
        'reviews' => findSellerReviews($profile['user']['id'], $limit === 0 ? null : $limit),
    ]);
}

// POST /api/reviews   Body: { listingId, rating (1–5), comment }
// The reviewer is the logged-in user; the server checks they bought and paid for the item.
function createReviewEndpoint(): never
{
    $userId = requireLogin();
    $body   = readJsonBody();
    $listingId = $body['listingId'] ?? null;
    if (!is_int($listingId) || $listingId <= 0) {
        sendError('Chýba ponuka.', 422);
    }
    [$rating, $comment] = validateReviewInput($body);

    $reviewId = createReview($listingId, $userId, $rating, $comment);
    sendJson(findReviewById($reviewId), 201);
}

// PUT /api/reviews/12   Body: { rating, comment } – only the author, within 30 days
function updateReviewEndpoint(string $id): never
{
    $userId = requireLogin();
    [$rating, $comment] = validateReviewInput(readJsonBody());

    updateReview((int) $id, $userId, $rating, $comment);
    sendJson(findReviewById((int) $id));
}

// DELETE /api/reviews/12 – only the author, within 30 days
function deleteReviewEndpoint(string $id): never
{
    deleteReview((int) $id, requireLogin());
    sendJson(['deleted' => true]);
}

// DELETE /api/admin/reviews/12 – an admin removes an inappropriate review
function adminDeleteReviewEndpoint(string $id): never
{
    requireAdmin();
    adminDeleteReview((int) $id);
    sendJson(['deleted' => true]);
}

/** Returns [rating, comment]; an empty comment becomes null. */
function validateReviewInput(array $body): array
{
    $rating  = $body['rating'] ?? null;
    $comment = bodyString($body, 'comment');

    $errors = [];
    if (!is_int($rating) || $rating < 1 || $rating > 5) {
        $errors['rating'] = 'Vyberte 1 až 5 hviezdičiek.';
    }
    if (mb_strlen($comment) > REVIEW_COMMENT_LENGTH) {
        $errors['comment'] = 'Komentár môže mať najviac ' . REVIEW_COMMENT_LENGTH . ' znakov.';
    }
    if ($errors) {
        sendError('Skontrolujte hodnotenie.', 422, $errors);
    }
    return [$rating, $comment === '' ? null : $comment];
}
