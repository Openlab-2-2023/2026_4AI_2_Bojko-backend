<?php
// Reviews: the buyer rates the seller after a paid purchase.
//
// Rules (all checked here, on the server):
//   - only the buyer of a PAID order can review it
//   - one review per purchase (reviews.listing_id is UNIQUE)
//   - 1–5 stars, an optional comment of at most 1000 characters
//   - the author can edit or delete it for 30 days, an admin can delete any review

const REVIEW_EDIT_DAYS      = 30;
const REVIEW_COMMENT_LENGTH = 1000;

// Base query: a review with the reviewer's name and the item it is about.
const REVIEW_SELECT = "
    SELECT r.*,
           reviewer.username AS reviewer_username,
           l.title           AS listing_title,
           r.created_at > NOW() - INTERVAL " . REVIEW_EDIT_DAYS . " DAY AS editable
    FROM reviews r
    JOIN users reviewer ON reviewer.id = r.reviewer_id
    JOIN listings l     ON l.id = r.listing_id
";

function createReview(int $listingId, int $reviewerId, int $rating, ?string $comment): int
{
    $order = findOrderByListing($listingId);
    if ($order === null || (int) $order['buyer_id'] !== $reviewerId) {
        throw new ApiException('Hodnotiť môže iba kupujúci tohto tovaru.', 403);
    }
    if ($order['status'] !== 'paid') {
        throw new ApiException('Hodnotiť možno až po zaplatení.', 409);
    }
    if (findReviewByListing($listingId) !== null) {
        throw new ApiException('Tento nákup ste už ohodnotili.', 409);
    }

    $stmt = db()->prepare('SELECT seller_id FROM listings WHERE id = :id');
    $stmt->execute(['id' => $listingId]);
    $sellerId = (int) $stmt->fetchColumn();

    try {
        db()->prepare(
            'INSERT INTO reviews (listing_id, reviewer_id, seller_id, rating, comment)
             VALUES (:listing, :reviewer, :seller, :rating, :comment)'
        )->execute([
            'listing'  => $listingId,
            'reviewer' => $reviewerId,
            'seller'   => $sellerId,   // copied here so "average rating of a seller" is a simple query
            'rating'   => $rating,
            'comment'  => $comment,
        ]);
    } catch (PDOException $e) {
        // Two requests at the same moment: the UNIQUE index rejected the second one.
        if ($e->getCode() === '23000') {
            throw new ApiException('Tento nákup ste už ohodnotili.', 409);
        }
        throw $e;
    }
    return (int) db()->lastInsertId();
}

function updateReview(int $reviewId, int $userId, int $rating, ?string $comment): void
{
    requireEditableReview($reviewId, $userId);
    db()->prepare('UPDATE reviews SET rating = :rating, comment = :comment, updated_at = NOW() WHERE id = :id')
        ->execute(['rating' => $rating, 'comment' => $comment, 'id' => $reviewId]);
}

function deleteReview(int $reviewId, int $userId): void
{
    requireEditableReview($reviewId, $userId);
    db()->prepare('DELETE FROM reviews WHERE id = :id')->execute(['id' => $reviewId]);
}

// For the admin: no author or time limit.
function adminDeleteReview(int $reviewId): void
{
    if (findReviewById($reviewId) === null) {
        throw new ApiException('Hodnotenie neexistuje.', 404);
    }
    db()->prepare('DELETE FROM reviews WHERE id = :id')->execute(['id' => $reviewId]);
}

/** The review must exist, be written by this user and be younger than 30 days. */
function requireEditableReview(int $reviewId, int $userId): array
{
    $review = findReviewById($reviewId);
    if ($review === null) {
        throw new ApiException('Hodnotenie neexistuje.', 404);
    }
    if ($review['reviewer']['id'] !== $userId) {
        throw new ApiException('Môžete meniť iba svoje hodnotenia.', 403);
    }
    if (!$review['editable']) {
        throw new ApiException('Hodnotenie možno upraviť alebo odstrániť iba do ' . REVIEW_EDIT_DAYS . ' dní.', 409);
    }
    return $review;
}

function findReviewById(int $reviewId): ?array
{
    $stmt = db()->prepare(REVIEW_SELECT . ' WHERE r.id = :id');
    $stmt->execute(['id' => $reviewId]);
    $row = $stmt->fetch();
    return $row ? formatReview($row) : null;
}

function findReviewByListing(int $listingId): ?array
{
    $stmt = db()->prepare(REVIEW_SELECT . ' WHERE r.listing_id = :id');
    $stmt->execute(['id' => $listingId]);
    $row = $stmt->fetch();
    return $row ? formatReview($row) : null;
}

/** All reviews a seller received (from all their listings), newest first. */
function findSellerReviews(int $sellerId, ?int $limit = null): array
{
    $sql = REVIEW_SELECT . ' WHERE r.seller_id = :seller ORDER BY r.created_at DESC, r.id DESC';
    if ($limit !== null) {
        $sql .= ' LIMIT ' . $limit;   // an int from queryInt(), safe to put into SQL
    }
    $stmt = db()->prepare($sql);
    $stmt->execute(['seller' => $sellerId]);
    return array_map('formatReview', $stmt->fetchAll());
}

/** Average, count and how many reviews have 5, 4, 3, 2 and 1 star. */
function sellerRatingSummary(int $sellerId): array
{
    $stmt = db()->prepare('SELECT rating, COUNT(*) AS n FROM reviews WHERE seller_id = :id GROUP BY rating');
    $stmt->execute(['id' => $sellerId]);

    $distribution = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
    foreach ($stmt->fetchAll() as $row) {
        $distribution[(int) $row['rating']] = (int) $row['n'];
    }
    $count = array_sum($distribution);
    $sum = 0;
    foreach ($distribution as $stars => $n) {
        $sum += $stars * $n;
    }

    return [
        'average'      => $count === 0 ? null : round($sum / $count, 1),
        'count'        => $count,
        'distribution' => $distribution,
    ];
}

function formatReview(array $row): array
{
    return [
        'id'        => (int) $row['id'],
        'rating'    => (int) $row['rating'],
        'comment'   => $row['comment'],
        'createdAt' => toIsoDate($row['created_at']),
        'updatedAt' => toIsoDate($row['updated_at']),
        'editable'  => (bool) $row['editable'],   // still within the 30 days (only the author can actually edit)
        'reviewer'  => ['id' => (int) $row['reviewer_id'], 'username' => $row['reviewer_username']],
        'listing'   => ['id' => (int) $row['listing_id'], 'title' => $row['listing_title']],
    ];
}

/** Public seller profile: no e-mail, no full name – only what buyers need to see. */
function findSellerProfile(string $username): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE username = :username AND blocked_at IS NULL');
    $stmt->execute(['username' => $username]);
    $user = $stmt->fetch();
    if (!$user) {
        return null;   // also for blocked accounts – their profile is hidden like their listings
    }
    $sellerId = (int) $user['id'];

    $listings = db()->prepare(
        'SELECT x.* FROM (' . LISTING_SELECT . ') AS x
         WHERE x.seller_id = :seller AND x.status IN (\'active\', \'upcoming\')
         ORDER BY x.end_time IS NULL, x.end_time'
    );
    $listings->execute(['seller' => $sellerId]);

    $sold = db()->prepare('SELECT COUNT(*) FROM orders o JOIN listings l ON l.id = o.listing_id WHERE l.seller_id = :seller');
    $sold->execute(['seller' => $sellerId]);

    return [
        'user'      => [
            'id'        => $sellerId,
            'username'  => $user['username'],
            'location'  => $user['location'],
            'createdAt' => toIsoDate($user['created_at']),
        ],
        'rating'    => sellerRatingSummary($sellerId),
        'soldCount' => (int) $sold->fetchColumn(),
        'listings'  => array_map('formatListing', $listings->fetchAll()),
        'reviews'   => findSellerReviews($sellerId),
    ];
}
