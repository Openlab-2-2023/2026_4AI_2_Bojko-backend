<?php
// Database queries for the administration (only called after requireAdmin()).

/** All users with a few numbers about each one; $q filters by username, name or e-mail. */
function adminFindUsers(string $q): array
{
    $search = '%' . addcslashes($q, '%_\\') . '%';
    $stmt = db()->prepare(
        'SELECT u.*,
                (SELECT COUNT(*) FROM listings l WHERE l.seller_id = u.id) AS listing_count,
                (SELECT COUNT(*) FROM bids b     WHERE b.bidder_id = u.id) AS bid_count,
                (SELECT COUNT(*) FROM orders o   WHERE o.buyer_id  = u.id) AS order_count
         FROM users u
         WHERE u.username LIKE :q1 OR u.full_name LIKE :q2 OR u.email LIKE :q3
         ORDER BY u.role = \'admin\' DESC, u.username
         LIMIT 200'
    );
    $stmt->execute(['q1' => $search, 'q2' => $search, 'q3' => $search]);

    return array_map(fn(array $row) => adminFormatUser($row) + [
        'listingCount' => (int) $row['listing_count'],
        'bidCount'     => (int) $row['bid_count'],
        'orderCount'   => (int) $row['order_count'],
    ], $stmt->fetchAll());
}

/** A user as the admin sees it: like formatUser(), plus the block date. */
function adminFormatUser(array $row): array
{
    return formatUser($row) + ['blockedAt' => toIsoDate($row['blocked_at'])];
}

/**
 * Blocks or unblocks an account. Rules: an admin can't block themselves
 * (they would lock themselves out) and can't block another admin.
 */
function setUserBlocked(int $userId, bool $blocked, int $adminId): void
{
    $user = findUserById($userId);
    if ($user === null) {
        throw new ApiException('Používateľ neexistuje.', 404);
    }
    if ($userId === $adminId) {
        throw new ApiException('Nemôžete zablokovať sám seba.', 409);
    }
    if ($user['role'] === 'admin') {
        throw new ApiException('Administrátora nemožno zablokovať.', 409);
    }

    db()->prepare('UPDATE users SET blocked_at = ' . ($blocked ? 'NOW()' : 'NULL') . ' WHERE id = :id')
        ->execute(['id' => $userId]);
}

/**
 * The admin may delete any listing, even one with bids (they are deleted with it,
 * ON DELETE CASCADE). Only a sold / paid listing stays, because its order is a
 * record of a finished purchase.
 */
function adminDeleteListing(int $listingId): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id FROM listings WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $listingId]);
        if (!$lock->fetch()) {
            throw new ApiException('Ponuka neexistuje.', 404);
        }
        if (findOrderByListing($listingId) !== null) {
            throw new ApiException('Predanú ponuku nemožno odstrániť – existuje k nej objednávka.', 409);
        }
        $pdo->prepare('DELETE FROM listings WHERE id = :id')->execute(['id' => $listingId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Ended auctions with their result: winner, final price, paid or not.
 * $state: 'all' | 'paid' (winner paid) | 'unpaid' (winner hasn't paid yet) | 'nobids'
 */
function adminFindEndedAuctions(string $state): array
{
    $stmt = db()->query(
        'SELECT x.*,
                (SELECT u.username FROM bids b JOIN users u ON u.id = b.bidder_id
                 WHERE b.listing_id = x.id ORDER BY b.amount DESC, b.id DESC LIMIT 1) AS winner,
                (SELECT id FROM orders WHERE listing_id = x.id) AS order_id
         FROM (' . LISTING_SELECT . ') AS x
         WHERE x.listing_type = \'auction\' AND x.status = \'ended\'
         ORDER BY x.end_time DESC'
    );

    $auctions = array_map(fn(array $row) => formatListing($row) + [
        'winner'  => $row['winner'],
        'orderId' => $row['order_id'] === null ? null : (int) $row['order_id'],
        'result'  => $row['winner'] === null ? 'nobids' : ($row['order_id'] === null ? 'unpaid' : 'paid'),
    ], $stmt->fetchAll());

    return $state === 'all' ? $auctions : array_values(array_filter($auctions, fn($a) => $a['result'] === $state));
}
