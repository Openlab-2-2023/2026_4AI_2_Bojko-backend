<?php
// Data for the "Môj účet" (my account) page: my bids, my listings, my purchases,
// my watchlist, and changing my profile / password.
// Every function gets the user id from the endpoint, which takes it from the session.

/**
 * Auctions I have bid on, with the result for me:
 *   leading – the auction is running and my bid is the highest
 *   outbid  – the auction is running and someone bid more
 *   won     – the auction ended and my bid was the highest
 *   lost    – the auction ended and someone else won
 */
function findMyBids(int $userId): array
{
    $stmt = db()->prepare(
        'SELECT x.*,
                (SELECT MAX(amount) FROM bids WHERE listing_id = x.id AND bidder_id = :me1) AS my_bid,
                (SELECT bidder_id FROM bids WHERE listing_id = x.id ORDER BY amount DESC, id DESC LIMIT 1) AS top_bidder_id,
                (SELECT id FROM orders WHERE listing_id = x.id AND buyer_id = :me2) AS my_order_id
         FROM (' . LISTING_SELECT . ') AS x
         WHERE x.id IN (SELECT listing_id FROM bids WHERE bidder_id = :me3)
         -- running auctions first (the soonest ending on top), then ended ones (the newest on top)
         ORDER BY x.status = \'ended\',
                  IF(x.status = \'ended\', -UNIX_TIMESTAMP(x.end_time), UNIX_TIMESTAMP(x.end_time))'
    );
    $stmt->execute(['me1' => $userId, 'me2' => $userId, 'me3' => $userId]);

    return array_map(function (array $row) use ($userId) {
        $isTop = (int) $row['top_bidder_id'] === $userId;
        $ended = $row['status'] === 'ended';
        return formatListing($row) + [
            'myBid'    => (float) $row['my_bid'],
            'bidState' => $ended ? ($isTop ? 'won' : 'lost') : ($isTop ? 'leading' : 'outbid'),
            'orderId'  => $row['my_order_id'] === null ? null : (int) $row['my_order_id'],
        ];
    }, $stmt->fetchAll());
}

/**
 * Listings I am selling, with who won / bought them and whether I can still edit them.
 */
function findMyListings(int $userId): array
{
    $stmt = db()->prepare(
        'SELECT x.*,
                o.id AS order_id,
                -- the buyer: who paid (order), otherwise the highest bidder of an ended auction
                COALESCE(
                    (SELECT u.username FROM users u WHERE u.id = o.buyer_id),
                    IF(x.status = \'ended\',
                       (SELECT u.username FROM bids b JOIN users u ON u.id = b.bidder_id
                        WHERE b.listing_id = x.id ORDER BY b.amount DESC, b.id DESC LIMIT 1),
                       NULL)
                ) AS buyer_username
         FROM (' . LISTING_SELECT . ') AS x
         LEFT JOIN orders o ON o.listing_id = x.id
         WHERE x.seller_id = :me
         ORDER BY FIELD(x.status, \'active\', \'upcoming\', \'ended\', \'sold\'), x.created_at DESC'
    );
    $stmt->execute(['me' => $userId]);

    return array_map(fn(array $row) => formatListing($row) + [
        'buyer'   => $row['buyer_username'],
        'paid'    => $row['order_id'] !== null,
        'orderId' => $row['order_id'] === null ? null : (int) $row['order_id'],
        'canEdit' => listingEditBlocker($row) === null,
    ], $stmt->fetchAll());
}

/** Things I bought (fixed price) or paid for (won auctions), newest first. */
function findMyOrders(int $userId): array
{
    $stmt = db()->prepare('SELECT id FROM orders WHERE buyer_id = :me ORDER BY created_at DESC');
    $stmt->execute(['me' => $userId]);
    return array_map(fn($id) => findOrderById((int) $id), $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Listings I am watching, the most recently added first. */
function findMyWatchlist(int $userId): array
{
    $stmt = db()->prepare(
        'SELECT x.* FROM (' . LISTING_SELECT . ') AS x
         JOIN watchlist w ON w.listing_id = x.id
         WHERE w.user_id = :me
         ORDER BY w.created_at DESC'
    );
    $stmt->execute(['me' => $userId]);
    return array_map('formatListing', $stmt->fetchAll());
}

// ---------------------------------------------------------------- profile

function updateProfile(int $userId, string $fullName, string $email, string $location): void
{
    db()->prepare('UPDATE users SET full_name = :name, email = :email, location = :location WHERE id = :id')
        ->execute(['name' => $fullName, 'email' => $email, 'location' => $location, 'id' => $userId]);
}

function isEmailTakenByOther(string $email, int $userId): bool
{
    $stmt = db()->prepare('SELECT 1 FROM users WHERE email = :email AND id <> :id');
    $stmt->execute(['email' => $email, 'id' => $userId]);
    return (bool) $stmt->fetchColumn();
}

function updatePassword(int $userId, string $newPassword): void
{
    db()->prepare('UPDATE users SET password_hash = :hash WHERE id = :id')
        ->execute(['hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => $userId]);
}
