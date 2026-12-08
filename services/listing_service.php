<?php
// Database queries and business rules for listings (auctions + fixed price).
// The API files in /api call these functions; they never write SQL themselves.

// Base query used by both the list and the detail.
// It joins the category and seller, counts bids and watchers,
// and calculates the status (it is not stored in the database).
const LISTING_SELECT = "
    SELECT
        l.*,
        c.name     AS category_name,
        c.slug     AS category_slug,
        u.username AS seller_username,
        u.blocked_at AS seller_blocked_at,
        (SELECT COUNT(*) FROM bids b      WHERE b.listing_id = l.id) AS bid_count,
        (SELECT COUNT(*) FROM watchlist w WHERE w.listing_id = l.id) AS watcher_count,
        CASE
            WHEN l.listing_type = 'fixed' THEN IF(o.id IS NULL, 'active', 'sold')
            WHEN NOW() < l.start_time     THEN 'upcoming'
            WHEN NOW() < l.end_time       THEN 'active'
            ELSE 'ended'
        END AS status
    FROM listings l
    JOIN categories c ON c.id = l.category_id
    JOIN users u      ON u.id = l.seller_id
    LEFT JOIN orders o ON o.listing_id = l.id
";

// Allowed values of listings.item_condition (the same list as the ENUM in schema.sql).
// The API sends the key ("very_good"); Angular shows the Slovak label.
const ITEM_CONDITIONS = ['new', 'like_new', 'very_good', 'good', 'acceptable'];

// Allowed sort options. The user only chooses a key, never raw SQL,
// so ORDER BY cannot be used for SQL injection.
const LISTING_SORTS = [
    'newest'      => 'start_time DESC',
    'ending_soon' => 'end_time IS NULL, end_time ASC',   // fixed-price items (no end) go last
    'price_asc'   => 'price ASC',
    'price_desc'  => 'price DESC',
    'most_bids'   => 'bid_count DESC',
];

/**
 * Returns one page of listings plus the total count for pagination.
 * $filters: q (search text), category (slug), type ('auction'|'fixed'|''),
 *           status ('active'|'all'|...), minPrice, maxPrice (float|null),
 *           conditions (list of ITEM_CONDITIONS keys), sort, page, limit
 */
function findListings(array $filters): array
{
    $where  = [];
    $params = [];

    // Listings of blocked sellers are hidden from search.
    $where[] = 'seller_blocked_at IS NULL';

    if ($filters['q'] !== '') {
        // Search in title, description and category name ("hodinky" finds watches,
        // even though the product texts are in English). % and _ typed by the user
        // are escaped, so they are searched as normal characters, not as wildcards.
        $search  = '%' . addcslashes($filters['q'], '%_\\') . '%';
        $where[] = '(title LIKE :q_title OR description LIKE :q_description OR category_name LIKE :q_category)';
        $params['q_title']       = $search;
        $params['q_description'] = $search;
        $params['q_category']    = $search;
    }
    if ($filters['category'] !== '') {
        $where[] = 'category_slug = :category';
        $params['category'] = $filters['category'];
    }
    if ($filters['type'] !== '') {
        $where[] = 'listing_type = :type';
        $params['type'] = $filters['type'];
    }
    if ($filters['status'] === 'current') {
        $where[] = "status IN ('active', 'upcoming')";
    } elseif ($filters['status'] !== 'all') {
        $where[] = 'status = :status';
        $params['status'] = $filters['status'];
    }
    if ($filters['minPrice'] !== null) {
        $where[] = 'price >= :min_price';
        $params['min_price'] = $filters['minPrice'];
    }
    if ($filters['maxPrice'] !== null) {
        $where[] = 'price <= :max_price';
        $params['max_price'] = $filters['maxPrice'];
    }
    if ($filters['conditions']) {
        // One placeholder per chosen condition: item_condition IN (:condition0, :condition1)
        $placeholders = [];
        foreach (array_values($filters['conditions']) as $i => $condition) {
            $placeholders[] = ":condition$i";
            $params["condition$i"] = $condition;
        }
        $where[] = 'item_condition IN (' . implode(', ', $placeholders) . ')';
    }

    // The base query is wrapped as a sub-query so we can filter on the calculated status.
    $from     = '(' . LISTING_SELECT . ') AS x';
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    // Running listings first, then the ones that haven't started, ended/sold ones last.
    $orderSql = "FIELD(status, 'active', 'upcoming', 'ended', 'sold'), " . (LISTING_SORTS[$filters['sort']] ?? LISTING_SORTS['newest']);

    // 1) total number of matching listings
    $countStmt = db()->prepare("SELECT COUNT(*) FROM $from $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    // 2) the requested page
    $offset = ($filters['page'] - 1) * $filters['limit'];
    $stmt = db()->prepare("SELECT * FROM $from $whereSql ORDER BY $orderSql, id DESC LIMIT :limit OFFSET :offset");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue('limit', $filters['limit'], PDO::PARAM_INT);
    $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    return [
        'items'      => array_map('formatListing', $stmt->fetchAll()),
        'total'      => $total,
        'page'       => $filters['page'],
        'limit'      => $filters['limit'],
        'totalPages' => (int) ceil($total / $filters['limit']),
    ];
}

/**
 * Returns one listing with its gallery, bid history and seller rating,
 * or null if it does not exist.
 */
function findListingById(int $id): ?array
{
    $stmt = db()->prepare(LISTING_SELECT . ' WHERE l.id = :id');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();

    if (!$row) {
        return null;
    }

    $listing = formatListing($row);
    $listing['images'] = findListingImages($id, $row['image_url']);
    $listing['bids']   = $row['listing_type'] === 'auction' ? findBids($id) : [];
    $listing['seller'] += findSellerRating((int) $row['seller_id']);

    // Has someone already bought / paid for it?
    $order = findOrderByListing($id);
    $listing['paid'] = $order !== null;

    // Information only for the logged-in visitor (computed from the session).
    $userId = currentUserId();
    $listing['viewer'] = [
        'watching' => $userId !== null && isWatching($userId, $id),
        // the order is visible only to its buyer and the seller
        'orderId'  => $order !== null && in_array($userId, [(int) $order['buyer_id'], (int) $row['seller_id']], true)
                        ? (int) $order['id'] : null,
        // the seller may still edit / delete it (the same rule the PUT/DELETE endpoints check)
        'canEdit'  => $userId === (int) $row['seller_id'] && listingEditBlocker($row) === null,
    ];

    return $listing;
}

function isWatching(int $userId, int $listingId): bool
{
    $stmt = db()->prepare('SELECT 1 FROM watchlist WHERE user_id = :user AND listing_id = :listing');
    $stmt->execute(['user' => $userId, 'listing' => $listingId]);
    return (bool) $stmt->fetchColumn();
}

/** Gallery images; falls back to the cover image if there are no extra images. */
function findListingImages(int $listingId, ?string $coverImage): array
{
    $stmt = db()->prepare('SELECT image_url FROM listing_images WHERE listing_id = :id ORDER BY sort_order');
    $stmt->execute(['id' => $listingId]);
    $images = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!$images && $coverImage) {
        $images = [$coverImage];
    }
    return $images;
}

/** Bid history, newest first. */
function findBids(int $listingId): array
{
    $stmt = db()->prepare(
        'SELECT b.id, b.amount, b.created_at, u.username
         FROM bids b
         JOIN users u ON u.id = b.bidder_id
         WHERE b.listing_id = :id
         ORDER BY b.amount DESC, b.created_at DESC'
    );
    $stmt->execute(['id' => $listingId]);

    return array_map(fn(array $row) => [
        'id'        => (int) $row['id'],
        'amount'    => (float) $row['amount'],
        'bidder'    => $row['username'],
        'createdAt' => toIsoDate($row['created_at']),
    ], $stmt->fetchAll());
}

/** Average rating and number of reviews a seller has received. */
function findSellerRating(int $sellerId): array
{
    $stmt = db()->prepare('SELECT AVG(rating) AS average, COUNT(*) AS count FROM reviews WHERE seller_id = :id');
    $stmt->execute(['id' => $sellerId]);
    $row = $stmt->fetch();

    return [
        'rating'      => $row['average'] === null ? null : round((float) $row['average'], 1),
        'reviewCount' => (int) $row['count'],
    ];
}

/**
 * The lowest amount the next bid must have.
 * No bids yet → the starting price. Otherwise → current price + minimum increment.
 * This rule lives only here in PHP; Angular just displays the result.
 */
function nextMinimumBid(array $row): ?float
{
    if ($row['listing_type'] !== 'auction') {
        return null;
    }
    if ((int) $row['bid_count'] === 0) {
        return (float) $row['starting_price'];
    }
    return round((float) $row['price'] + (float) $row['min_increment'], 2);
}

/** Converts a database row (snake_case, strings) to the JSON shape Angular uses. */
function formatListing(array $row): array
{
    return [
        'id'             => (int) $row['id'],
        'type'           => $row['listing_type'],
        'status'         => $row['status'],
        'title'          => $row['title'],
        'description'    => $row['description'],
        'condition'      => $row['item_condition'],
        'location'       => $row['location'],
        'imageUrl'       => $row['image_url'],
        'price'          => (float) $row['price'],
        'startingPrice'  => $row['starting_price'] === null ? null : (float) $row['starting_price'],
        'minIncrement'   => $row['min_increment'] === null ? null : (float) $row['min_increment'],
        'nextMinimumBid' => nextMinimumBid($row),
        'startTime'      => toIsoDate($row['start_time']),
        'endTime'        => toIsoDate($row['end_time']),
        'bidCount'       => (int) $row['bid_count'],
        'watcherCount'   => (int) $row['watcher_count'],
        'category'       => [
            'id'   => (int) $row['category_id'],
            'name' => $row['category_name'],
            'slug' => $row['category_slug'],
        ],
        'seller'         => [
            'id'       => (int) $row['seller_id'],
            'username' => $row['seller_username'],
        ],
    ];
}

// =====================================================================
// Creating, editing and deleting listings (by their seller)
// =====================================================================

const AUCTION_DURATIONS = [1, 3, 5, 7, 10];   // days the seller can choose

/**
 * Why this listing can no longer be changed, or null if it still can.
 * Once someone has bid or bought, changing the item would be unfair to them.
 * $row is a row from LISTING_SELECT (it has bid_count and the calculated status).
 */
function listingEditBlocker(array $row): ?string
{
    if ($row['listing_type'] === 'auction') {
        if ((int) $row['bid_count'] > 0) {
            return 'Aukciu, na ktorú už niekto prihodil, nemožno meniť ani odstrániť.';
        }
        if ($row['status'] === 'ended') {
            return 'Aukcia už skončila.';
        }
    } elseif ($row['status'] === 'sold') {
        return 'Predaný tovar nemožno meniť ani odstrániť.';
    }
    return null;
}

/** The same increment rule the demo data uses: bigger prices → bigger steps. */
function minIncrementFor(float $price): float
{
    foreach ([[50, 1], [200, 2], [500, 5], [2000, 10], [10000, 25]] as [$limit, $step]) {
        if ($price < $limit) {
            return $step;
        }
    }
    return 50;
}

/**
 * Creates a listing (when $listingId is null) or updates it. Returns its id.
 * $data is already validated (see validateListingInput in api/listings.php).
 */
function saveListing(?int $listingId, int $sellerId, array $data): int
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $isAuction = $data['type'] === 'auction';
        $values = [
            'category'    => $data['categoryId'],
            'title'       => $data['title'],
            'description' => $data['description'],
            'condition'   => $data['condition'],
            'location'    => $data['location'],
            'image'       => $data['images'][0],          // the first image is the cover
            'price'       => $isAuction ? $data['startingPrice'] : $data['price'],
            'starting'    => $isAuction ? $data['startingPrice'] : null,
            'increment'   => $isAuction ? minIncrementFor($data['startingPrice']) : null,
        ];

        if ($listingId === null) {
            $values += ['seller' => $sellerId, 'type' => $data['type']];
            $end = $isAuction ? 'NOW() + INTERVAL ' . (int) $data['durationDays'] . ' DAY' : 'NULL';
            $pdo->prepare(
                "INSERT INTO listings (seller_id, category_id, listing_type, title, description, item_condition, location,
                                       image_url, price, starting_price, min_increment, start_time, end_time)
                 VALUES (:seller, :category, :type, :title, :description, :condition, :location,
                         :image, :price, :starting, :increment, NOW(), $end)"
            )->execute($values);
            $listingId = (int) $pdo->lastInsertId();
        } else {
            lockEditableListing($listingId, $sellerId);
            // The type and the end time stay as they were.
            $pdo->prepare(
                'UPDATE listings SET category_id = :category, title = :title, description = :description,
                        item_condition = :condition, location = :location, image_url = :image,
                        price = :price, starting_price = :starting, min_increment = :increment
                 WHERE id = :id'
            )->execute($values + ['id' => $listingId]);
            $pdo->prepare('DELETE FROM listing_images WHERE listing_id = :id')->execute(['id' => $listingId]);
        }

        $insertImage = $pdo->prepare('INSERT INTO listing_images (listing_id, image_url, sort_order) VALUES (:id, :url, :sort)');
        foreach ($data['images'] as $sort => $url) {
            $insertImage->execute(['id' => $listingId, 'url' => $url, 'sort' => $sort]);
        }

        $pdo->commit();
        return $listingId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function deleteListing(int $listingId, int $sellerId): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        lockEditableListing($listingId, $sellerId);
        // listing_images and watchlist rows are removed automatically (ON DELETE CASCADE)
        $pdo->prepare('DELETE FROM listings WHERE id = :id')->execute(['id' => $listingId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Locks the listing row (so nobody can bid or buy at the same moment) and checks
 * that it exists, belongs to this seller and may still be changed.
 * Must be called inside a transaction.
 */
function lockEditableListing(int $listingId, int $sellerId): array
{
    $lock = db()->prepare('SELECT id FROM listings WHERE id = :id FOR UPDATE');
    $lock->execute(['id' => $listingId]);
    if (!$lock->fetch()) {
        throw new ApiException('Ponuka neexistuje.', 404);
    }

    $stmt = db()->prepare(LISTING_SELECT . ' WHERE l.id = :id');
    $stmt->execute(['id' => $listingId]);
    $row = $stmt->fetch();

    if ((int) $row['seller_id'] !== $sellerId) {
        throw new ApiException('Túto ponuku môže meniť iba jej predávajúci.', 403);
    }
    $blocker = listingEditBlocker($row);
    if ($blocker !== null) {
        throw new ApiException($blocker, 409);
    }
    return $row;
}
