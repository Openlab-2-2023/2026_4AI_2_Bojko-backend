<?php
// Endpoints for listings. They read and validate the request,
// call the listing service and send back JSON.

// GET /api/listings?q=iphone&category=elektronika&type=auction&status=active
//                  &minPrice=100&maxPrice=500&condition=new,like_new&sort=ending_soon&page=1&limit=24
function listListings(): never
{
    $q        = mb_substr(queryString('q'), 0, 100);
    $category = queryString('category');
    $type     = queryString('type');
    $status   = queryString('status', 'current');   // current = running + not started yet
    $sort     = queryString('sort', 'newest');
    $minPrice = queryPrice('minPrice');
    $maxPrice = queryPrice('maxPrice');

    // ?condition=new,like_new → ['new', 'like_new']
    $conditionText = queryString('condition');
    $conditions = $conditionText === '' ? [] : array_unique(explode(',', $conditionText));

    if (!in_array($type, ['', 'auction', 'fixed'], true)) {
        sendError('Neplatný typ ponuky.', 400);
    }
    if (!in_array($status, ['all', 'current', 'active', 'upcoming', 'ended', 'sold'], true)) {
        sendError('Neplatný stav ponuky.', 400);
    }
    if (!array_key_exists($sort, LISTING_SORTS)) {
        sendError('Neplatné zoradenie.', 400);
    }
    if (array_diff($conditions, ITEM_CONDITIONS)) {
        sendError('Neplatný stav tovaru.', 400);
    }
    if ($minPrice !== null && $maxPrice !== null && $minPrice > $maxPrice) {
        sendError('Cena „od“ nemôže byť vyššia ako cena „do“.', 400);
    }

    sendJson(findListings([
        'q'          => $q,
        'category'   => $category,
        'type'       => $type,
        'status'     => $status,
        'minPrice'   => $minPrice,
        'maxPrice'   => $maxPrice,
        'conditions' => $conditions,
        'sort'       => $sort,
        'page'       => queryInt('page', 1, 1, 10000),
        'limit'      => queryInt('limit', 24, 1, 100),
    ]));
}

// Reads an optional price from the query string: missing/empty → null, invalid → 400.
function queryPrice(string $name): ?float
{
    $value = queryString($name);
    if ($value === '') {
        return null;
    }
    if (!is_numeric($value) || (float) $value < 0) {
        sendError('Neplatná cena.', 400);
    }
    return (float) $value;
}

// GET /api/listings/5
function getListing(string $id): never
{
    $listing = findListingById((int) $id);

    if ($listing === null) {
        sendError('Ponuka neexistuje.', 404);
    }
    sendJson($listing);
}

// POST /api/listings – create a new listing. The seller is the logged-in user.
// Body: { type, title, description, categoryId, condition, location, images: [urls],
//         price (fixed)  |  startingPrice + durationDays (auction) }
function createListingEndpoint(): never
{
    $sellerId = requireLogin();
    $data = validateListingInput(readJsonBody(), null);

    $listingId = saveListing(null, $sellerId, $data);
    sendJson(findListingById($listingId), 201);
}

// PUT /api/listings/5 – edit a listing (only its seller, only before the first bid / sale).
function updateListingEndpoint(string $id): never
{
    $sellerId = requireLogin();
    $existing = findListingById((int) $id);
    if ($existing === null) {
        sendError('Ponuka neexistuje.', 404);
    }

    $data = validateListingInput(readJsonBody(), $existing);
    saveListing((int) $id, $sellerId, $data);   // checks the seller and the edit rules
    sendJson(findListingById((int) $id));
}

// DELETE /api/listings/5 – only its seller, only before the first bid / sale.
function deleteListingEndpoint(string $id): never
{
    $sellerId = requireLogin();
    deleteListing((int) $id, $sellerId);
    sendJson(['deleted' => true]);
}

/**
 * Checks every field of a listing form and returns clean values.
 * All problems are collected and sent at once (422 + "fields"),
 * so Angular can show each message under the right input.
 * $existing is the listing being edited (null when creating).
 */
function validateListingInput(array $body, ?array $existing): array
{
    $errors = [];
    $type = $existing['type'] ?? bodyString($body, 'type');   // the type can't change after creating

    $data = [
        'type'        => $type,
        'title'       => bodyString($body, 'title'),
        'description' => bodyString($body, 'description'),
        'categoryId'  => $body['categoryId'] ?? null,
        'condition'   => bodyString($body, 'condition'),
        'location'    => bodyString($body, 'location'),
        'images'      => $body['images'] ?? null,
    ];

    if (!in_array($type, ['auction', 'fixed'], true)) {
        $errors['type'] = 'Vyberte typ ponuky.';
    }
    if (mb_strlen($data['title']) < 5 || mb_strlen($data['title']) > 200) {
        $errors['title'] = 'Názov musí mať 5–200 znakov.';
    }
    if (mb_strlen($data['description']) < 20 || mb_strlen($data['description']) > 5000) {
        $errors['description'] = 'Popis musí mať 20–5000 znakov.';
    }
    if (!is_int($data['categoryId']) || !categoryExists($data['categoryId'])) {
        $errors['categoryId'] = 'Vyberte kategóriu.';
    }
    if (!in_array($data['condition'], ITEM_CONDITIONS, true)) {
        $errors['condition'] = 'Vyberte stav tovaru.';
    }
    if (mb_strlen($data['location']) < 2 || mb_strlen($data['location']) > 100) {
        $errors['location'] = 'Zadajte lokalitu.';
    }

    // Images: 1–8, and each must be uploaded to our server (or already belong to this listing).
    // Random addresses from the internet are not accepted.
    $allowedOld = $existing['images'] ?? [];
    if (!is_array($data['images']) || count($data['images']) < 1 || count($data['images']) > 8) {
        $errors['images'] = 'Pridajte 1 až 8 obrázkov.';
    } else {
        foreach ($data['images'] as $url) {
            if (!is_string($url) || (!isUploadedImageUrl($url) && !in_array($url, $allowedOld, true))) {
                $errors['images'] = 'Niektorý z obrázkov je neplatný. Nahrajte ho znova.';
                break;
            }
        }
        $data['images'] = array_values(array_unique($data['images'] ?: []));
    }

    if ($type === 'fixed') {
        $data['price'] = validMoney($body['price'] ?? null, 0.5);
        if ($data['price'] === null) {
            $errors['price'] = 'Zadajte cenu od 0,50 € do 1 000 000 €.';
        }
    } elseif ($type === 'auction') {
        $data['startingPrice'] = validMoney($body['startingPrice'] ?? null, 1);
        if ($data['startingPrice'] === null) {
            $errors['startingPrice'] = 'Zadajte vyvolávaciu cenu od 1 € do 1 000 000 €.';
        }
        if ($existing === null) {   // the length is chosen only when creating
            $data['durationDays'] = $body['durationDays'] ?? null;
            if (!in_array($data['durationDays'], AUCTION_DURATIONS, true)) {
                $errors['durationDays'] = 'Vyberte dĺžku aukcie.';
            }
        }
    }

    if ($errors) {
        sendError('Skontrolujte vyplnené údaje.', 422, $errors);
    }
    return $data;
}

// A number between $min and 1 000 000 with at most 2 decimals, otherwise null.
function validMoney(mixed $value, float $min): ?float
{
    if ((!is_int($value) && !is_float($value)) || $value < $min || $value > MAX_BID || round($value, 2) != $value) {
        return null;
    }
    return (float) $value;
}
