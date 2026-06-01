<?php

// --- Configuration ---
$dbFile = 'products_catalog_v3.sqlite'; // Use new file for potentially new schema/data
$jsonFile = 'sample.json';
$productsPerPage = 12; // Reduced for more vertical space
$relatedProductsLimit = 5;

// --- Error Reporting (Development) ---
// ini_set('display_errors', 1); error_reporting(E_ALL); // Uncomment for debugging

// --- Utility & Core Functions ---

/** Basic Translation Function ( dimostration only ) */
function _t(string $text): string {
    // Simple example - map known strings. A real app would use gettext or similar.
    static $translations = [
        'Search Term' => 'Search Term', // Replace with actual translations if needed
        'Store' => 'Store',
        'Min Price ($)' => 'Min Price ($)',
        'Max Price ($)' => 'Max Price ($)',
        'Sort By' => 'Sort By',
        'Filter by Tags' => 'Filter by Tags',
        'Apply Filters' => 'Apply Filters',
        'Clear All' => 'Clear All',
        // Add more UI strings here...
    ];
    return $translations[$text] ?? $text; // Return translation or original text
}

function getDbConnection(string $dbFile): PDO {
    $isNewDb = !file_exists($dbFile);
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
         // Add Levenshtein function if SQLite version supports it (usually needs compiling extension)
        // $pdo->sqliteCreateFunction('levenshtein', 'levenshtein', 2); // Requires PHP levenshtein function
        if ($isNewDb) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS products (
                id INTEGER PRIMARY KEY, name TEXT NOT NULL, description TEXT,
                tags TEXT, image TEXT, price REAL, online_store TEXT,
                fake_rating REAL DEFAULT 0.0 -- Added for fake ratings
            )");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_name_lc ON products (LOWER(name))");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_store ON products (online_store)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_price ON products (price)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags_basic ON products (tags)");
        }
        $pdo->exec('PRAGMA journal_mode = WAL;');
        return $pdo;
    } catch (PDOException $e) { die("DB Connection Error: " . $e->getMessage()); }
}

function importDataIfNeeded(PDO $pdo, string $jsonFile): void {
    try {
        $checkStmt = $pdo->query("SELECT COUNT(*) FROM products");
        $needsImport = ($checkStmt->fetchColumn() == 0);

        // Check if fake_rating column exists, add if not (simple migration)
        try {
            $pdo->query("SELECT fake_rating FROM products LIMIT 1");
        } catch (PDOException $e) {
             if (str_contains($e->getMessage(), 'no such column')) {
                $pdo->exec("ALTER TABLE products ADD COLUMN fake_rating REAL DEFAULT 0.0");
                $needsImport = true; // Force re-check or update ratings after alter
             } else { throw $e; } // Re-throw other errors
        }


        if ($needsImport && file_exists($jsonFile)) {
            $jsonData = file_get_contents($jsonFile);
            $products = json_decode($jsonData, true);
            if (is_array($products)) {
                $pdo->beginTransaction();
                // Use REPLACE to update existing entries or insert new ones
                 $replaceSql = "REPLACE INTO products (id, name, description, tags, image, price, online_store, fake_rating)
                               VALUES (:id, :name, :description, :tags, :image, :price, :online_store, :fake_rating)";
                $stmt = $pdo->prepare($replaceSql);
                foreach ($products as $product) {
                    $id = $product['id'] ?? null;
                    if ($id === null) continue; // Skip products without an ID for replacement/rating generation

                    $price = isset($product['price']) ? (float)str_replace(['$', ','], '', $product['price']) : 0.0;
                    $tags = isset($product['tags']) && is_array($product['tags']) ? implode(',', array_map('trim', array_filter($product['tags']))) : '';
                    // Generate a deterministic fake rating based on ID and price range
                    $fakeRating = round( ( ($id % 15) / 14.0 * 2.0 + ($price > 100 ? 1.5 : ($price > 50 ? 1.0 : 0.5)) + 1.5) , 1);
                    $fakeRating = max(1.0, min(5.0, $fakeRating)); // Clamp between 1.0 and 5.0

                    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
                    $stmt->bindValue(':name', $product['name'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':description', $product['description'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':tags', $tags, PDO::PARAM_STR);
                    $stmt->bindValue(':image', $product['image'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':price', $price, PDO::PARAM_STR);
                    $stmt->bindValue(':online_store', $product['online_store'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':fake_rating', $fakeRating, PDO::PARAM_STR); // Bind as string for REAL
                    $stmt->execute();
                }
                $pdo->commit();
            } else { error_log("Error decoding JSON: " . $jsonFile); }
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Data Import/Migration Error: " . $e->getMessage());
    }
}

function getStoreSearchUrl(string $storeName, string $productName): string { /* ... same as before ... */
    $encodedProductName = urlencode($productName);
    switch ($storeName) {
        case 'Daraz.pk': return "https://www.daraz.pk/catalog/?q={$encodedProductName}&sort=priceasc";
        case 'Temu': return "https://www.temu.com/search_result.html?search_key={$encodedProductName}&sort=p_asc";
        case 'Various Shopify Stores': return "https://www.google.com/search?tbm=shop&q={$encodedProductName}";
        default: return "https://www.google.com/search?q={$encodedProductName}+" . urlencode($storeName);
    }
}
function sanitize_output(?string $string): string { /* ... same as before ... */
     return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}
// Function to get all unique tags
function getAllTags(PDO $pdo): array {
    try {
        $stmt = $pdo->query("SELECT tags FROM products WHERE tags != ''");
        $allTags = []; // Initialize as array

        // Fetch all non-empty tag strings
        while ($tagString = $stmt->fetch(PDO::FETCH_COLUMN)) {
             if ($tagString) { // Ensure we got a non-empty string
                $tags = explode(',', $tagString);
                foreach ($tags as $tag) {
                    $trimmedTag = trim($tag);
                    if (!empty($trimmedTag)) {
                        // Use keys for uniqueness, value doesn't matter much
                        $allTags[$trimmedTag] = true;
                    }
                }
            }
        } // End while loop

        // Safeguard: Ensure $allTags is an array before sorting
        if (!is_array($allTags)) {
            // Log this unexpected situation for debugging
            error_log("Warning: \$allTags was not an array before ksort in getAllTags. This should not happen. Resetting to empty array.");
            $allTags = [];
        }

        // Sort tags alphabetically by key (the tag name)
        ksort($allTags);

        // Return just the keys (the unique tag names)
        return array_keys($allTags);

    } catch (PDOException $e) {
        error_log("Error fetching tags: " . $e->getMessage());
        return []; // Return empty array on database error
    }
}
function highlightTerm(?string $text, ?string $term): string { /* ... same as before ... */
    if (empty($term) || empty($text)) { return $text ?? ''; }
    return preg_replace('/(' . preg_quote($term, '/') . ')/i', '<mark class="highlight">$1</mark>', $text);
}
/** Calculate Levenshtein distance (requires PHP function) */
function levenshtein_distance(string $s1, string $s2): int {
    return levenshtein($s1, $s2);
}

// --- Action Handling (Autocomplete, etc.) ---
$action = $_REQUEST['action'] ?? null;
$isAjax = isset($_REQUEST['ajax']) && $_REQUEST['ajax'] == '1';

$pdo = getDbConnection($dbFile);
importDataIfNeeded($pdo, $jsonFile); // Ensure DB is ready

if ($isAjax && $action === 'autocomplete') {
    header('Content-Type: application/json');
    $query = isset($_GET['query']) ? trim($_GET['query']) : '';
    $suggestions = [];
    if (strlen($query) >= 2) { // Only search if query is long enough
        $sql = "SELECT name FROM products WHERE LOWER(name) LIKE :query LIMIT 10";
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':query', strtolower($query) . '%', PDO::PARAM_STR);
        $stmt->execute();
        $suggestions = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
    echo json_encode($suggestions);
    exit;
}

// --- Parameter Processing (for main search/filter) ---
$params = $_GET; // Use GET for bookmarkable state
$searchTerm = isset($params['search']) ? trim($params['search']) : '';
// ... (rest of parameter processing: store, tags, price, sort, page - same as previous version) ...
$filterStore = isset($params['store']) ? $params['store'] : '';
$filterTags = isset($params['tags']) && is_array($params['tags']) ? array_filter(array_map('trim', $params['tags'])) : [];
$minPrice = isset($params['min_price']) && is_numeric($params['min_price']) ? (float)$params['min_price'] : null;
$maxPrice = isset($params['max_price']) && is_numeric($params['max_price']) ? (float)$params['max_price'] : null;
$sortOrder = isset($params['sort']) ? $params['sort'] : 'price_asc';
$currentPage = isset($params['page']) && filter_var($params['page'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ? (int)$params['page'] : 1;

// --- Build SQL Query (Main Search) ---
// ... (SQL building logic largely same as previous version, using $whereClauses, $queryParams) ...
$baseSql = "FROM products WHERE 1=1";
$queryParams = [];
$whereClauses = [];
// Search Term
if (!empty($searchTerm)) {
    $whereClauses[] = "(LOWER(name) LIKE :search OR LOWER(description) LIKE :search)";
    $queryParams[':search'] = '%' . strtolower($searchTerm) . '%';
}
// Store, Price, Tags filters... (add corresponding clauses and params)
if (!empty($filterStore)) { $whereClauses[] = "online_store = :store"; $queryParams[':store'] = $filterStore; }
if ($minPrice !== null) { $whereClauses[] = "price >= :min_price"; $queryParams[':min_price'] = $minPrice; }
if ($maxPrice !== null) { $whereClauses[] = "price <= :max_price"; $queryParams[':max_price'] = $maxPrice; }
// Multi-Tag Filter
if (!empty($filterTags)) {
    $tagConditions = [];
    foreach ($filterTags as $index => $tag) {
        $placeholder = ':tag' . $index;
        $tagConditions[] = "(tags = $placeholder OR tags LIKE ($placeholder || ',%') OR tags LIKE ('%,' || $placeholder || ',%') OR tags LIKE ('%,' || $placeholder))";
        $queryParams[$placeholder] = $tag;
    }
     if(!empty($tagConditions)) $whereClauses[] = "(" . implode(' AND ', $tagConditions) . ")"; // Match ALL selected tags
}

$whereSql = !empty($whereClauses) ? " AND " . implode(" AND ", $whereClauses) : "";

// --- Get Total Count & "Did You Mean?" ---
$countSql = "SELECT COUNT(*) " . $baseSql . $whereSql;
$didYouMeanSuggestions = [];
try {
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($queryParams);
    $totalResults = (int)$countStmt->fetchColumn();

    // "Did You Mean?" Logic (Simple Levenshtein on names if count is 0 and search term exists)
    if ($totalResults === 0 && !empty($searchTerm) && function_exists('levenshtein')) {
        // Performance: Fetch only names that *might* be similar (e.g., start with same letter)
        $potentialSql = "SELECT name FROM products WHERE SUBSTR(LOWER(name), 1, 1) = :first_letter LIMIT 200"; // Limit check
        $potentialStmt = $pdo->prepare($potentialSql);
        $potentialStmt->bindValue(':first_letter', strtolower(substr($searchTerm, 0, 1)), PDO::PARAM_STR);
        $potentialStmt->execute();
        $potentialNames = $potentialStmt->fetchAll(PDO::FETCH_COLUMN);

        $threshold = 3; // Max Levenshtein distance
        $closestMatches = [];
        foreach ($potentialNames as $name) {
            $distance = levenshtein(strtolower($searchTerm), strtolower($name));
            if ($distance > 0 && $distance <= $threshold) { // Exclude exact match if somehow missed
                $closestMatches[$name] = $distance;
            }
        }
        asort($closestMatches); // Sort by distance
        $didYouMeanSuggestions = array_slice(array_keys($closestMatches), 0, 3); // Take top 3
    }

} catch (PDOException $e) {
    $totalResults = 0; $errorMessage = "Error counting results: " . $e->getMessage(); error_log($errorMessage);
}

// --- Calculate Pagination ---
$totalPages = $totalResults > 0 ? ceil($totalResults / $productsPerPage) : 1;
$currentPage = max(1, min($currentPage, $totalPages)); // Ensure current page is valid
$offset = ($currentPage - 1) * $productsPerPage;

// --- Sorting ---
$orderBy = match ($sortOrder) { /* ... same as before ... */
    'price_desc' => "ORDER BY price DESC", 'name_asc' => "ORDER BY LOWER(name) ASC",
    'name_desc' => "ORDER BY LOWER(name) DESC", default => "ORDER BY price ASC", };

// --- Final Select Query ---
$selectSql = "SELECT * " . $baseSql . $whereSql . " " . $orderBy . " LIMIT :limit OFFSET :offset";
$queryParams[':limit'] = $productsPerPage;
$queryParams[':offset'] = $offset;
try { /* ... Execute query and fetch $results (same as before) ... */
    $stmt = $pdo->prepare($selectSql);
    foreach ($queryParams as $key => &$val) { $type = (strpos($key, 'limit') !== false || strpos($key, 'offset') !== false) ? PDO::PARAM_INT : PDO::PARAM_STR; if (strpos($key, 'price') !== false) $type = PDO::PARAM_STR; $stmt->bindParam($key, $val, $type); } unset($val);
    $stmt->execute();
    $results = $stmt->fetchAll();
} catch (PDOException $e) { $results = []; $errorMessage = "Error fetching results: " . $e->getMessage(); error_log($errorMessage); }


// --- Related Products Logic (Simple: find products sharing at least one tag) ---
$relatedProducts = [];
if (!empty($results)) {
    // Get tags from the first few results on the current page
    $currentResultTags = [];
    $currentResultIds = [];
    foreach (array_slice($results, 0, 3) as $res) { // Look at first 3 results
        $currentResultIds[] = $res['id'];
        if (!empty($res['tags'])) {
            $tags = explode(',', $res['tags']);
            foreach ($tags as $tag) $currentResultTags[trim($tag)] = true;
        }
    }
    $currentResultTags = array_keys(array_filter($currentResultTags));

    if (!empty($currentResultTags)) {
        $relatedSql = "SELECT * FROM products WHERE id NOT IN (" . implode(',', array_fill(0, count($currentResultIds), '?')) . ") AND (";
        $relatedParams = $currentResultIds;
        $tagConditions = [];
        foreach ($currentResultTags as $index => $tag) {
            $placeholder = ':related_tag' . $index;
            $tagConditions[] = "(tags = $placeholder OR tags LIKE ($placeholder || ',%') OR tags LIKE ('%,' || $placeholder || ',%') OR tags LIKE ('%,' || $placeholder))";
            $relatedParams[$placeholder] = $tag;
        }
        $relatedSql .= implode(' OR ', $tagConditions) . ") ORDER BY RANDOM() LIMIT :limit"; // Match ANY tag, random order
        $relatedParams[':limit'] = $relatedProductsLimit;

        try {
            $relatedStmt = $pdo->prepare($relatedSql);
             foreach ($relatedParams as $key => &$val) { $type = is_int($val) ? PDO::PARAM_INT : (strpos($key, 'limit') !== false ? PDO::PARAM_INT : PDO::PARAM_STR); $relatedStmt->bindParam(is_int($key) ? $key+1 : $key, $val, $type); } unset($val); // Handle positional (?) and named params
            $relatedStmt->execute();
            $relatedProducts = $relatedStmt->fetchAll();
        } catch (PDOException $e) { error_log("Error fetching related products: " . $e->getMessage()); $relatedProducts = []; }
    }
}


// --- HTML Rendering Functions ---
function renderStarRating(float $rating): string {
    $fullStars = floor($rating);
    $halfStar = ($rating - $fullStars) >= 0.5;
    $emptyStars = 5 - $fullStars - ($halfStar ? 1 : 0);
    $html = '<span class="star-rating" aria-label="Rating: '.number_format($rating,1).' out of 5 stars">';
    $html .= str_repeat('<span class="star full" aria-hidden="true">&#9733;</span>', $fullStars);
    if ($halfStar) $html .= '<span class="star half" aria-hidden="true">&#9733;</span>'; // Simple half, visually done with CSS potentially
    $html .= str_repeat('<span class="star empty" aria-hidden="true">&#9734;</span>', $emptyStars);
    $html .= '</span> <span class="rating-value">('.number_format($rating,1).')</span>';
    return $html;
}

function renderProductGrid(array $results, string $searchTerm): string {
    ob_start();
    if (!empty($results)): ?>
        <div id="product-grid-items" class="product-grid grid-view"> 
            <?php foreach ($results as $product): ?>
                <div class="product-card">
                    <?php $imagePath = !empty($product['image']) && filter_var($product['image'], FILTER_VALIDATE_URL) === false ? sanitize_output($product['image']) : 'https://via.placeholder.com/300x160/1f4068/e0e0e0?text=No+Image'; ?>
                    <img src="<?= $imagePath ?>" alt="<?= sanitize_output($product['name']) ?>" class="product-image" loading="lazy" onerror="this.src='https://via.placeholder.com/300x160/1f4068/e0e0e0?text=Img+Error'; this.onerror=null;">
                    <div class="product-content">
                        <h2 class="product-name" data-original="<?= sanitize_output($product['name']) ?>">
                             <?= highlightTerm(sanitize_output($product['name']), $searchTerm) ?>
                         </h2>
                        <div class="product-rating" title="<?= number_format($product['fake_rating'] ?? 0.0, 1) ?> / 5.0 Stars">
                             <?= renderStarRating($product['fake_rating'] ?? 0.0) ?>
                         </div>
                        <p class="product-description" data-original="<?= sanitize_output($product['description']) ?>">
                           <?= highlightTerm(sanitize_output($product['description']), $searchTerm) ?>
                        </p>
                         <div class="product-tags">
                             <?php $tags = !empty($product['tags']) ? explode(',', $product['tags']) : [];
                             if (!empty($tags)): echo '<span class="tags-label">Tags:</span> ';
                                foreach ($tags as $tag): $trimmedTag = trim($tag); if(empty($trimmedTag)) continue; ?>
                                <span class="tag"><?= sanitize_output($trimmedTag) ?></span>
                            <?php endforeach; endif; ?>
                        </div>
                         <div class="product-footer">
                            <span class="product-price">$<?= number_format($product['price'] ?? 0.0, 2) ?></span>
                            <?php $searchUrl = getStoreSearchUrl($product['online_store'], $product['name']);
                            $storeLabel = ($product['online_store'] === 'Various Shopify Stores') ? _t('Search Online') : sprintf(_t('On %s'), sanitize_output($product['online_store'])); ?>
                            <button class="product-store-link" data-url="<?= sanitize_output($searchUrl) ?>" onclick="window.open(this.getAttribute('data-url'), '_blank');">
                                <?= $storeLabel ?> &raquo;
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php elseif (empty($GLOBALS['didYouMeanSuggestions'])): // Only show no results if no suggestions either ?>
        <p class="no-results"><?= _t('No products found matching your criteria.') ?></p>
    <?php endif;
    return ob_get_clean();
}

function renderPagination(int $currentPage, int $totalPages, array $currentParams): string { /* ... same as before ... */
     ob_start(); ?>
     <nav class="pagination" aria-label="Product pagination">
         <?php
         if ($totalPages <= 1) return ''; // No pagination needed
         function getPageLinkQuery(array $params, int $page): string { $params['page'] = $page; unset($params['ajax']); unset($params['action']); return http_build_query($params); }
         $queryStringPrev = $currentPage > 1 ? getPageLinkQuery($currentParams, $currentPage - 1) : '#';
         $queryStringNext = $currentPage < $totalPages ? getPageLinkQuery($currentParams, $currentPage + 1) : '#';
         ?>
         <a href="?<?= $queryStringPrev ?>" class="page-link prev <?= $currentPage <= 1 ? 'disabled' : '' ?>" data-page="<?= $currentPage - 1 ?>" aria-disabled="<?= $currentPage <= 1 ? 'true' : 'false' ?>">&laquo; <?= _t('Prev') ?></a>
         <?php $range = 1; $start = max(1, $currentPage - $range); $end = min($totalPages, $currentPage + $range);
         if ($start > 1) echo '<a href="?'.getPageLinkQuery($currentParams, 1).'" class="page-link" data-page="1">1</a>';
         if ($start > 2) echo '<span class="page-link disabled">...</span>';
         for ($i = $start; $i <= $end; $i++): $isCurrent = ($i == $currentPage); $queryStringPage = getPageLinkQuery($currentParams, $i); ?>
             <a href="?<?= $queryStringPage ?>" class="page-link <?= $isCurrent ? 'current-page' : '' ?>" data-page="<?= $i ?>" <?= $isCurrent ? 'aria-current="page"' : '' ?>><?= $i ?></a>
         <?php endfor;
         if ($end < $totalPages - 1) echo '<span class="page-link disabled">...</span>';
         if ($end < $totalPages) echo '<a href="?'.getPageLinkQuery($currentParams, $totalPages).'" class="page-link" data-page="'.$totalPages.'">'.$totalPages.'</a>'; ?>
         <a href="?<?= $queryStringNext ?>" class="page-link next <?= $currentPage >= $totalPages ? 'disabled' : '' ?>" data-page="<?= $currentPage + 1 ?>" aria-disabled="<?= $currentPage >= $totalPages ? 'true' : 'false' ?>"><?= _t('Next') ?> &raquo;</a>
     </nav>
     <?php return ob_get_clean();
}

function renderRelatedProducts(array $relatedProducts): string {
    if (empty($relatedProducts)) return '';
    ob_start(); ?>
    <section class="related-products-section">
        <h2><?= _t('Related Products') ?></h2>
        <div class="related-products-grid">
             <?php foreach($relatedProducts as $product): ?>
                <div class="related-product-card">
                    <a href="?search=<?= urlencode($product['name']) ?>" class="related-link" title="<?= sanitize_output($product['name']) ?>">
                         <?php $imagePath = !empty($product['image']) && filter_var($product['image'], FILTER_VALIDATE_URL) === false ? sanitize_output($product['image']) : 'https://via.placeholder.com/150x100/1f4068/e0e0e0?text=No+Image'; ?>
                         <img src="<?= $imagePath ?>" alt="" class="related-image" loading="lazy" onerror="this.src='https://via.placeholder.com/150x100/1f4068/e0e0e0?text=Img+Error'; this.onerror=null;">
                         <span class="related-name"><?= sanitize_output($product['name']) ?></span>
                         <span class="related-price">$<?= number_format($product['price'] ?? 0.0, 2) ?></span>
                    </a>
                 </div>
             <?php endforeach; ?>
         </div>
     </section>
    <?php return ob_get_clean();
}


// --- AJAX Response Handling ---
if ($isAjax && $action !== 'autocomplete') { // Exclude autocomplete from this main response
    header('Content-Type: application/json');
    echo json_encode([
        'html_grid' => renderProductGrid($results, $searchTerm),
        'html_pagination' => renderPagination($currentPage, $totalPages, $params),
        'html_related' => renderRelatedProducts($relatedProducts), // Send related products HTML
        'total_results' => $totalResults,
        'current_page' => $currentPage,
        'total_pages' => $totalPages,
        'did_you_mean' => $didYouMeanSuggestions // Send suggestions
    ]);
    exit;
}

// --- Full Page Render ---
$availableTags = getAllTags($pdo); // Fetch tags for full page render too
$allStores = $pdo->query("SELECT DISTINCT online_store FROM products WHERE online_store != '' ORDER BY online_store")->fetchAll(PDO::FETCH_COLUMN); // Fetch stores again for consistency
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= _t('Advanced Product Discovery') ?></title>
    <style>
        /* ... (CSS from previous version, plus new styles below) ... */
        :root { /* ... existing vars ... */ --star-color: #ffc107; }
        body { /* ... existing ... */ transition: background-color 0.3s ease, color 0.3s ease; } /* Ensure transition */
        /* Autocomplete */
        .autocomplete-wrapper { position: relative; }
        .autocomplete-suggestions { position: absolute; top: 100%; left: 0; right: 0; background: var(--card-bg); border: 1px solid var(--border-color); border-top: none; border-radius: 0 0 5px 5px; max-height: 200px; overflow-y: auto; z-index: 100; box-shadow: 0 4px 8px rgba(0,0,0,0.1); list-style: none; padding: 0; margin: 0; }
        .autocomplete-suggestions li { padding: 8px 12px; cursor: pointer; transition: background-color 0.1s ease; border-bottom: 1px solid var(--border-color);}
        .autocomplete-suggestions li:last-child { border-bottom: none; }
        .autocomplete-suggestions li:hover, .autocomplete-suggestions li.active { background-color: var(--primary-color); color: var(--link-color); }
        /* Did You Mean */
        #did-you-mean-section { margin: 15px 0; text-align: center; font-size: 0.95em; color: var(--text-color); opacity: 0.9; }
        #did-you-mean-section a { color: var(--link-color); text-decoration: underline; cursor: pointer; margin: 0 5px; font-weight: 500;}
        #did-you-mean-section a:hover { color: var(--link-hover-color); }
        /* Star Ratings */
        .product-rating { margin-bottom: 8px; font-size: 0.9em; display: flex; align-items: center; gap: 5px;}
        .star-rating .star { color: var(--star-color); font-style: normal; }
        .star-rating .empty { color: var(--border-color); }
        /* Related Products */
        .related-products-section { margin-top: 40px; padding-top: 25px; border-top: 1px solid var(--border-color); }
        .related-products-section h2 { margin-bottom: 15px; font-size: 1.3rem; font-weight: 600; color: var(--text-color); }
        .related-products-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 15px; }
        .related-product-card { background: var(--card-bg); border-radius: 6px; overflow: hidden; border: 1px solid var(--border-color); transition: box-shadow 0.2s ease;}
        .related-product-card:hover { box-shadow: 0 4px 10px rgba(0,0,0,0.15); }
        body.dark-theme .related-product-card:hover { box-shadow: 0 4px 10px rgba(0,0,0,0.3); }
        .related-product-card .related-link { text-decoration: none; color: var(--text-color); display: block; }
        .related-product-card .related-image { display: block; width: 100%; height: 100px; object-fit: cover; background-color: var(--primary-color); }
        .related-product-card .related-name { font-size: 0.85em; padding: 8px 10px 2px; display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-weight: 500; }
        .related-product-card .related-price { font-size: 0.9em; padding: 0px 10px 8px; display: block; color: var(--secondary-color); font-weight: bold; }
        /* Saved Searches */
        .saved-searches-section { margin-bottom: 20px; background: var(--primary-color); padding: 15px; border-radius: 6px; }
        .saved-searches-section h3 { margin-bottom: 10px; font-size: 1rem; font-weight: 600; }
        #saved-searches-list { list-style: none; padding: 0; max-height: 100px; overflow-y: auto; }
        #saved-searches-list li { display: flex; justify-content: space-between; align-items: center; padding: 6px 0; border-bottom: 1px dashed var(--border-color); font-size: 0.9em; }
        #saved-searches-list li:last-child { border-bottom: none; }
        #saved-searches-list button { background: none; border: none; cursor: pointer; padding: 2px 5px; font-size: 0.85em; border-radius: 3px; margin-left: 5px; }
        #saved-searches-list .load-search-btn { color: var(--link-color); }
        #saved-searches-list .load-search-btn:hover { background: var(--card-bg); }
        #saved-searches-list .delete-search-btn { color: #dc3545; }
        #saved-searches-list .delete-search-btn:hover { background: #dc3545; color: white; }
        .save-search-btn { margin-left: 15px; padding: 5px 10px; font-size: 0.85em; background-color: #28a745; }
        .save-search-btn:hover { background-color: #218838; }
        /* Other minor styles */
        .tags-label { font-size: 0.8em; opacity: 0.7; margin-right: 5px; }
        /* ... Include all previous CSS here ... */
        :root {
            --font-main: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, Cantarell, 'Open Sans', 'Helvetica Neue', sans-serif;
            /* Light Theme (Default) */
            --bg-color-light: #f8f9fa; --card-bg-light: #ffffff; --text-color-light: #212529;
            --primary-color-light: #e9ecef; --secondary-color-light: #007bff; --accent-glow-light: rgba(0, 123, 255, 0.2);
            --border-color-light: #dee2e6; --input-bg-light: #fff; --input-border-light: #ced4da;
            --button-bg-light: var(--secondary-color-light); --button-hover-bg-light: #0056b3;
            --link-color-light: #0056b3; --link-hover-color-light: #003d80; --highlight-bg-light: #ffe082; --highlight-text-light: #333;
            /* Dark Theme */
            --bg-color-dark: #1a1d24; --card-bg-dark: #23272f; --text-color-dark: #e4e7eb;
            --primary-color-dark: #2c313a; --secondary-color-dark: #4dabf7; --accent-glow-dark: rgba(77, 171, 247, 0.3);
            --border-color-dark: #495057; --input-bg-dark: #343a40; --input-border-dark: #495057;
            --button-bg-dark: var(--secondary-color-dark); --button-hover-bg-dark: #1c7ed6;
            --link-color-dark: #74c0fc; --link-hover-color-dark: #a5d8ff; --highlight-bg-dark: #ffe066; --highlight-text-dark: #111;
             --star-color: #ffc107;
            /* Assign default */
            --bg-color: var(--bg-color-light); --card-bg: var(--card-bg-light); --text-color: var(--text-color-light);
            --primary-color: var(--primary-color-light); --secondary-color: var(--secondary-color-light); --accent-glow: var(--accent-glow-light);
            --border-color: var(--border-color-light); --input-bg: var(--input-bg-light); --input-border: var(--input-border-light);
            --button-bg: var(--button-bg-light); --button-hover-bg: var(--button-hover-bg-light);
            --link-color: var(--link-color-light); --link-hover-color: var(--link-hover-color-light); --highlight-bg: var(--highlight-bg-light); --highlight-text: var(--highlight-text-light);
        }
        body.dark-theme {
            --bg-color: var(--bg-color-dark); --card-bg: var(--card-bg-dark); --text-color: var(--text-color-dark);
            --primary-color: var(--primary-color-dark); --secondary-color: var(--secondary-color-dark); --accent-glow: var(--accent-glow-dark);
            --border-color: var(--border-color-dark); --input-bg: var(--input-bg-dark); --input-border: var(--input-border-dark);
            --button-bg: var(--button-bg-dark); --button-hover-bg: var(--button-hover-bg-dark);
            --link-color: var(--link-color-dark); --link-hover-color: var(--link-hover-color-dark); --highlight-bg: var(--highlight-bg-dark); --highlight-text: var(--highlight-text-dark);
        }
         * { box-sizing: border-box; margin: 0; padding: 0; }
        html { scroll-behavior: smooth; font-size: 16px; } /* Base font size */
        body { font-family: var(--font-main); background-color: var(--bg-color); color: var(--text-color); line-height: 1.6; transition: background-color 0.3s ease, color 0.3s ease; }
        .container { max-width: 1600px; margin: 20px auto; padding: clamp(15px, 3vw, 30px); }
        header { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 15px; margin-bottom: 30px; padding-bottom: 15px; border-bottom: 1px solid var(--border-color); }
        header h1 { color: var(--secondary-color); text-shadow: 0 0 8px var(--accent-glow); font-weight: 600; font-size: clamp(1.5rem, 4vw, 2rem); margin: 0; flex-grow: 1; }
        .header-controls { display: flex; gap: 10px; align-items: center; }
        .theme-toggle, .view-toggle button { background: none; border: 1px solid var(--border-color); color: var(--text-color); padding: 6px 10px; border-radius: 5px; cursor: pointer; transition: background-color 0.2s ease, border-color 0.2s ease; font-size: 1rem; } /* Icons might need size adjust */
        .view-toggle button.active { background-color: var(--secondary-color); color: white; border-color: var(--secondary-color); }
        .theme-toggle:hover, .view-toggle button:hover:not(.active) { background-color: var(--primary-color); border-color: var(--secondary-color); }
         /* Filters */
        .filter-section { background-color: var(--card-bg); border: 1px solid var(--border-color); padding: clamp(15px, 2vw, 25px); border-radius: 8px; margin-bottom: 30px; box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05); }
        body.dark-theme .filter-section { box-shadow: 0 2px 10px rgba(0, 0, 0, 0.15); }
        .filter-grid, .tags-filter-grid { display: grid; gap: 15px 20px; }
        .filter-grid { grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); align-items: end; }
        .filter-item label { display: block; margin-bottom: 6px; font-size: 0.85em; font-weight: 500; color: var(--text-color); opacity: 0.9; }
        .filter-item input, .filter-item select { width: 100%; padding: 10px 12px; border: 1px solid var(--input-border); border-radius: 4px; background-color: var(--input-bg); color: var(--text-color); font-size: 0.9rem; outline: none; transition: border-color 0.2s ease, box-shadow 0.2s ease; }
        .filter-item input::placeholder { color: #999; } body.dark-theme .filter-item input::placeholder { color: #777; }
        .filter-item input:focus, .filter-item select:focus { border-color: var(--secondary-color); box-shadow: 0 0 0 3px var(--accent-glow); }
        .autocomplete-wrapper { position: relative; grid-column: 1 / -1; } /* Make search wrapper span full */
        .tags-filter { margin-top: 20px; padding-top: 15px; border-top: 1px dashed var(--border-color); grid-column: 1 / -1; }
        .tags-filter legend { font-weight: 500; padding: 0 10px; margin-left: -10px; font-size: 0.9em; color: var(--text-color); opacity: 0.9; }
        .tags-filter-grid { grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); max-height: 150px; overflow-y: auto; background: rgba(0,0,0,0.05); padding: 10px; border-radius: 4px; border: 1px solid var(--border-color);} body.dark-theme .tags-filter-grid { background: rgba(255,255,255,0.05); }
        .tags-filter-item { display: flex; align-items: center; gap: 6px; font-size: 0.8rem; }
        .tags-filter-item input[type="checkbox"] { width: 14px; height: 14px; accent-color: var(--secondary-color); cursor: pointer; flex-shrink: 0;}
        .tags-filter-item label { margin-bottom: 0; cursor: pointer; font-weight: normal; opacity: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;}
        .filter-buttons { grid-column: 1 / -1; display: flex; justify-content: flex-end; flex-wrap: wrap; gap: 10px; margin-top: 20px; }
        .filter-buttons button { padding: 9px 18px; background-color: var(--button-bg); color: #fff; border: none; border-radius: 4px; cursor: pointer; font-size: 0.9rem; font-weight: 500; transition: background-color 0.2s ease, transform 0.1s ease; box-shadow: 0 1px 3px rgba(0,0,0, 0.1); }
        .filter-buttons button:hover { background-color: var(--button-hover-bg); transform: translateY(-1px); }
        .filter-buttons button.clear-btn { background-color: #6c757d; }
        .filter-buttons button.clear-btn:hover { background-color: #5a6268; }
        /* Saved Searches */
        .saved-searches-section { margin-bottom: 20px; background: var(--primary-color); padding: 15px; border-radius: 6px; }
        .saved-searches-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;}
        .saved-searches-header h3 { margin: 0; font-size: 1rem; font-weight: 600; }
        .save-search-btn { padding: 5px 10px; font-size: 0.8em; background-color: #28a745; color: white; border: none; border-radius: 4px; cursor: pointer; transition: background-color 0.2s; }
        .save-search-btn:hover { background-color: #218838; }
        #saved-searches-list { list-style: none; padding: 0; max-height: 100px; overflow-y: auto; margin: 0; }
        #saved-searches-list li { display: flex; justify-content: space-between; align-items: center; padding: 6px 0; border-bottom: 1px dashed var(--border-color); font-size: 0.85em; }
        #saved-searches-list li:last-child { border-bottom: none; }
        #saved-searches-list .search-name { flex-grow: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; margin-right: 10px; }
        #saved-searches-list button { background: none; border: none; cursor: pointer; padding: 2px 5px; font-size: 0.85em; border-radius: 3px; margin-left: 5px; transition: background-color 0.2s, color 0.2s;}
        #saved-searches-list .load-search-btn { color: var(--link-color); }
        #saved-searches-list .load-search-btn:hover { background: var(--card-bg); }
        #saved-searches-list .delete-search-btn { color: #e43f5a; } /* Use accent color */
        #saved-searches-list .delete-search-btn:hover { background: #e43f5a; color: white; }
        /* Results Area */
        .results-info { margin: 25px 0 20px; font-size: 0.9rem; color: var(--text-color); text-align: center; opacity: 0.8; }
        #results-container { position: relative; min-height: 300px; }
        .loading-overlay { position: absolute; inset: 0; background: rgba(0,0,0, 0.3); display: flex; justify-content: center; align-items: center; z-index: 10; backdrop-filter: blur(2px); opacity: 0; visibility: hidden; transition: opacity 0.3s ease, visibility 0.3s ease; border-radius: 8px;}
        .loading-overlay.visible { opacity: 1; visibility: visible; }
        .spinner { width: 36px; height: 36px; border: 4px solid var(--primary-color); border-top-color: var(--secondary-color); border-radius: 50%; animation: spin 1s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        /* Product Grid/List */
        .product-grid { display: grid; gap: clamp(15px, 2.5vw, 25px); }
        .product-grid.grid-view { grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); }
        .product-grid.list-view { grid-template-columns: 1fr; }
        .product-card { background-color: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; overflow: hidden; display: flex; transition: transform 0.2s ease, box-shadow 0.2s ease; box-shadow: 0 3px 8px rgba(0, 0, 0, 0.06); }
        body.dark-theme .product-card { box-shadow: 0 3px 8px rgba(0, 0, 0, 0.15); }
        .product-card:hover { transform: translateY(-3px); box-shadow: 0 6px 15px rgba(0, 0, 0, 0.1); }
        body.dark-theme .product-card:hover { box-shadow: 0 6px 15px rgba(0, 0, 0, 0.25); }
        .product-image { display: block; background-color: var(--primary-color); border-right: 1px solid var(--border-color); aspect-ratio: 16 / 10; object-fit: cover; }
        .product-content { padding: 12px 15px; flex-grow: 1; display: flex; flex-direction: column; }
        .product-name { font-size: 1.05rem; font-weight: 600; color: var(--text-color); margin-bottom: 6px; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; text-overflow: ellipsis; min-height: 2.6em; }
        .product-rating { margin-bottom: 8px; font-size: 0.85em; display: flex; align-items: center; gap: 4px; }
        .star-rating { line-height: 1; display: inline-block; }
        .star-rating .star { color: var(--star-color); font-style: normal; font-size: 1.1em; }
        .star-rating .empty { color: var(--border-color); }
        .rating-value { font-size: 0.9em; opacity: 0.8; }
        .product-description { font-size: 0.85rem; margin-bottom: 10px; color: var(--text-color); opacity: 0.85; flex-grow: 1; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; text-overflow: ellipsis; min-height: 2.5em;}
        .product-tags { margin-bottom: 12px; line-height: 1.6; font-size: 0.8rem; }
        .product-tags .tag { display: inline-block; background-color: var(--primary-color); color: var(--link-color); padding: 2px 7px; border-radius: 4px; margin: 2px; font-size: 0.7rem; text-decoration: none; white-space: nowrap; }
        .product-footer { margin-top: auto; display: flex; justify-content: space-between; align-items: center; padding-top: 10px; border-top: 1px solid var(--border-color); flex-wrap: wrap; gap: 8px;}
        .product-price { font-size: 1.15rem; font-weight: bold; color: var(--secondary-color); white-space: nowrap; }
        .product-store-link { padding: 6px 10px; background-color: var(--input-bg); color: var(--text-color); text-decoration: none; border-radius: 4px; font-size: 0.8rem; border: 1px solid var(--border-color); text-align: center; cursor: pointer; transition: background-color 0.2s, border-color 0.2s; }
        .product-store-link:hover { background-color: var(--primary-color); border-color: var(--secondary-color); }
        /* List View */
        .list-view .product-card { flex-direction: row; align-items: flex-start; }
        .list-view .product-image { width: 100px; height: auto; aspect-ratio: 1 / 1; flex-shrink: 0; border-bottom: none; border-right: 1px solid var(--border-color); }
        .list-view .product-content { padding: 15px 20px; }
        .list-view .product-description { -webkit-line-clamp: 3; min-height: 3.8em; }
        /* Highlight */
        mark.highlight { background-color: var(--highlight-bg); color: var(--highlight-text); padding: 0.1em 0; border-radius: 2px; font-weight: 600;}
        /* Pagination */
        .pagination { text-align: center; margin-top: 35px; padding-top: 20px; border-top: 1px solid var(--border-color); }
        .pagination .page-link { display: inline-block; padding: 7px 12px; margin: 0 3px; background-color: var(--card-bg); color: var(--text-color); text-decoration: none; border-radius: 4px; transition: background-color 0.2s ease, color 0.2s ease; border: 1px solid var(--border-color); font-size: 0.9rem;}
        .pagination .page-link:hover:not(.disabled):not(.current-page) { background-color: var(--primary-color); border-color: var(--secondary-color); }
        .pagination .page-link.current-page { background-color: var(--secondary-color); color: white; border-color: var(--secondary-color); font-weight: bold; cursor: default; }
        .pagination .page-link.disabled { opacity: 0.5; cursor: default; pointer-events: none; }
        /* Related Products Specific */
        .related-products-section h2 { font-size: 1.2rem; }
        .related-product-card .related-name { font-size: 0.8rem; }
        .related-product-card .related-price { font-size: 0.85rem; }
        .no-results { text-align: center; padding: 40px 20px; font-size: 1.05rem; color: var(--text-color); opacity: 0.7; }
        footer { text-align: center; margin-top: 40px; padding: 25px 15px; border-top: 1px solid var(--border-color); font-size: 0.85em; color: var(--text-color); opacity: 0.7; }
        /* Responsive */
        @media (max-width: 992px) { .filter-grid { grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); } }
        @media (max-width: 768px) {
             header { flex-direction: column; gap: 10px; align-items: stretch; text-align: center;}
             .header-controls { justify-content: center; }
            .list-view .product-card { flex-direction: column; }
            .list-view .product-image { width: 100%; height: 180px; aspect-ratio: unset; border-right: none; border-bottom: 1px solid var(--border-color); }
        }
        @media (max-width: 480px) {
             .filter-grid { grid-template-columns: 1fr; }
             .tags-filter-grid { grid-template-columns: repeat(auto-fit, minmax(110px, 1fr)); }
             .product-grid.grid-view { grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); }
             .product-name { font-size: 1rem; }
             .product-price { font-size: 1.1rem; }
        }
    </style>
</head>
<body class="<?= isset($_COOKIE['theme']) && $_COOKIE['theme'] === 'dark' ? 'dark-theme' : '' ?>">
    <div class="container">
        <header>
            <h1><?= _t('Product Discovery Engine') ?></h1>
            <div class="header-controls">
                 <div class="view-toggle" role="group" aria-label="View mode">
                    <button type="button" id="grid-view-btn" title="Grid View" aria-pressed="true">&#x25A3;</button>
                    <button type="button" id="list-view-btn" title="List View" aria-pressed="false">&#x2630;</button>
                 </div>
                 <button type="button" id="theme-toggle" class="theme-toggle" title="Toggle Theme" aria-live="polite">
                     <span class="theme-icon">☀️</span>
                 </button>
             </div>
        </header>

         <section class="saved-searches-section" aria-labelledby="saved-searches-heading">
            <div class="saved-searches-header">
                 <h3 id="saved-searches-heading"><?= _t('Saved Filters') ?></h3>
                 <button type="button" class="save-search-btn" id="save-search-btn"><?= _t('Save Current') ?></button>
             </div>
            <ul id="saved-searches-list">
                 <li id="no-saved-searches" style="display: none;"><?= _t('No saved filters yet.') ?></li>
             </ul>
         </section>

        <section class="filter-section" aria-labelledby="filters-heading">
            <form id="filterForm" action="" method="GET">
                 <h2 id="filters-heading" class="visually-hidden"><?= _t('Product Filters') ?></h2>
                <div class="filter-grid">
                    <div class="filter-item autocomplete-wrapper">
                        <label for="search"><?= _t('Search Term') ?></label>
                        <input type="search" id="search" name="search" placeholder="<?= _t('Product name, description...') ?>" value="<?= sanitize_output($searchTerm) ?>" autocomplete="off" aria-haspopup="listbox" aria-expanded="false" aria-controls="autocomplete-suggestions">
                         <ul id="autocomplete-suggestions" class="autocomplete-suggestions" role="listbox" style="display: none;"></ul>
                    </div>
                    <div class="filter-item">
                        <label for="store"><?= _t('Store') ?></label>
                        <select id="store" name="store">
                            <option value=""><?= _t('All Stores') ?></option>
                            <?php foreach ($allStores as $store): ?>
                                <option value="<?= sanitize_output($store) ?>" <?= ($filterStore == $store) ? 'selected' : '' ?>>
                                    <?= sanitize_output($store) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                     <div class="filter-item">
                        <label for="min_price"><?= _t('Min Price ($)') ?></label>
                        <input type="number" id="min_price" name="min_price" min="0" step="0.01" placeholder="<?= _t('Any') ?>" value="<?= sanitize_output($minPrice) ?>" title="Minimum price">
                    </div>
                    <div class="filter-item">
                        <label for="max_price"><?= _t('Max Price ($)') ?></label>
                        <input type="number" id="max_price" name="max_price" min="0" step="0.01" placeholder="<?= _t('Any') ?>" value="<?= sanitize_output($maxPrice) ?>" title="Maximum price">
                    </div>
                    <div class="filter-item">
                        <label for="sort"><?= _t('Sort By') ?></label>
                        <select id="sort" name="sort">
                            <option value="price_asc" <?= ($sortOrder == 'price_asc') ? 'selected' : '' ?>><?= _t('Price: Low to High') ?></option>
                            <option value="price_desc" <?= ($sortOrder == 'price_desc') ? 'selected' : '' ?>><?= _t('Price: High to Low') ?></option>
                            <option value="name_asc" <?= ($sortOrder == 'name_asc') ? 'selected' : '' ?>><?= _t('Name: A to Z') ?></option>
                            <option value="name_desc" <?= ($sortOrder == 'name_desc') ? 'selected' : '' ?>><?= _t('Name: Z to A') ?></option>
                        </select>
                    </div>
                     <div class="filter-item tags-filter">
                        <legend><?= _t('Filter by Tags') ?></legend>
                         <div class="tags-filter-grid" role="group" aria-labelledby="tags-legend">
                             <?php foreach($availableTags as $tag): $tagId = 'tag_'.md5($tag); ?>
                                <div class="tags-filter-item">
                                    <input type="checkbox" id="<?= $tagId ?>" name="tags[]" value="<?= sanitize_output($tag) ?>"
                                        <?= in_array($tag, $filterTags) ? 'checked' : '' ?>>
                                    <label for="<?= $tagId ?>"><?= sanitize_output($tag) ?></label>
                                </div>
                             <?php endforeach; ?>
                         </div>
                     </div>
                </div>
                <div class="filter-buttons">
                     <button type="button" class="clear-btn" onclick="window.location.href='?'"><?= _t('Clear All') ?></button>
                     <button type="submit"><?= _t('Apply Filters') ?></button>
                </div>
            </form>
        </section>

        <div id="did-you-mean-section" aria-live="polite">
            <?php if (!empty($didYouMeanSuggestions)): ?>
                <?= _t('Did you mean:') ?>
                <?php foreach ($didYouMeanSuggestions as $index => $suggestion): ?>
                    <a href="#" class="did-you-mean-link" data-suggestion="<?= sanitize_output($suggestion) ?>"><?= sanitize_output($suggestion) ?></a><?= $index < count($didYouMeanSuggestions) - 1 ? _t(' or') : '' ?>
                <?php endforeach; ?>?
            <?php endif; ?>
        </div>

        <div id="results-info" class="results-info" aria-live="polite">
             </div>

        <main id="results-container" aria-live="polite" aria-busy="false">
            <div id="loading-overlay" class="loading-overlay" role="status" aria-hidden="true"><div class="spinner"></div><span class="visually-hidden"><?= _t('Loading...') ?></span></div>
            <div id="product-grid-content">
                <?= renderProductGrid($results, $searchTerm) // Initial render ?>
            </div>
            <div id="pagination-content">
                <?= renderPagination($currentPage, $totalPages, $params) // Initial render ?>
            </div>
        </main>

         <div id="related-products-content">
             <?= renderRelatedProducts($relatedProducts) // Initial Render ?>
         </div>

        <footer>
             <?= _t('Product Discovery Engine | Data sourced locally.') ?>
        </footer>
    </div>

    {/* Visually Hidden Utility Class */}
    <style>.visually-hidden { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0; }</style>

<script>
document.addEventListener('DOMContentLoaded', () => {
    // --- Element References (Keep at top) ---
    const filterForm = document.getElementById('filterForm');
    const resultsContainer = document.getElementById('results-container');
    const gridContent = document.getElementById('product-grid-content');
    const paginationContent = document.getElementById('pagination-content');
    const relatedContent = document.getElementById('related-products-content');
    const resultsInfo = document.getElementById('results-info');
    const loadingOverlay = document.getElementById('loading-overlay');
    const themeToggleButton = document.getElementById('theme-toggle');
    const themeIcon = themeToggleButton?.querySelector('.theme-icon');
    const gridViewBtn = document.getElementById('grid-view-btn');
    const listViewBtn = document.getElementById('list-view-btn');
    const searchInput = document.getElementById('search');
    const suggestionsList = document.getElementById('autocomplete-suggestions');
    const didYouMeanSection = document.getElementById('did-you-mean-section');
    const saveSearchBtn = document.getElementById('save-search-btn');
    const savedSearchesList = document.getElementById('saved-searches-list');
    const noSavedSearchesMsg = document.getElementById('no-saved-searches');

    let currentSearchTerm = searchInput?.value || '';
    let autocompleteTimeout;

    // --- Helper Function Definitions (Define BEFORE use) ---

    const sanitize_output = (str) => { // Basic JS sanitize for display
        if (str === null || str === undefined) return '';
        const temp = document.createElement('div');
        temp.textContent = str;
        return temp.innerHTML;
    };

    const applyTheme = (theme) => {
        const isDark = theme === 'dark';
        document.body.classList.toggle('dark-theme', isDark);
        if (themeIcon) themeIcon.textContent = isDark ? '🌙' : '☀️';
        document.cookie = `theme=${theme};path=/;max-age=31536000;samesite=lax`; // Remember for 1 year
        themeToggleButton?.setAttribute('aria-label', isDark ? 'Switch to Light Theme' : 'Switch to Dark Theme');
    };

    let currentViewMode = localStorage.getItem('viewMode') || 'grid'; // Default to grid
    const applyViewMode = () => {
        const productGridContainer = gridContent?.querySelector('.product-grid');
        if (!productGridContainer) return; // Exit if grid isn't rendered yet

        const isList = currentViewMode === 'list';
        productGridContainer.classList.toggle('list-view', isList);
        productGridContainer.classList.toggle('grid-view', !isList);
        if (listViewBtn) listViewBtn.classList.toggle('active', isList);
        if (listViewBtn) listViewBtn.setAttribute('aria-pressed', String(isList));
        if (gridViewBtn) gridViewBtn.classList.toggle('active', !isList);
        if (gridViewBtn) gridViewBtn.setAttribute('aria-pressed', String(!isList));
    };

    const loadSavedSearches = () => {
        if (!savedSearchesList || !noSavedSearchesMsg) return;
        const searches = JSON.parse(localStorage.getItem('productDiscoverySavedSearches') || '{}');
        savedSearchesList.innerHTML = ''; // Clear existing
        if (Object.keys(searches).length === 0) {
            noSavedSearchesMsg.style.display = 'block';
            return;
        }
        noSavedSearchesMsg.style.display = 'none';

        for (const name in searches) {
            const params = searches[name];
            const li = document.createElement('li');
            li.innerHTML = `
                <span class="search-name">${sanitize_output(name)}</span>
                <span>
                    <button type="button" class="load-search-btn" data-params='${sanitize_output(JSON.stringify(params))}' title="Load this filter set">Load</button>
                    <button type="button" class="delete-search-btn" data-name="${sanitize_output(name)}" title="Delete this filter set">Delete</button>
                </span>
            `;
            savedSearchesList.appendChild(li);
        }
    };

    const updateFormFromUrlParams = (urlParams) => {
         if(!filterForm) return;
        filterForm.querySelector('#search').value = urlParams.get('search') || '';
        filterForm.querySelector('#store').value = urlParams.get('store') || '';
        filterForm.querySelector('#min_price').value = urlParams.get('min_price') || '';
        filterForm.querySelector('#max_price').value = urlParams.get('max_price') || '';
        filterForm.querySelector('#sort').value = urlParams.get('sort') || 'price_asc';
        // Update tag checkboxes
        const tagCheckboxes = filterForm.querySelectorAll('input[name="tags[]"]');
        const activeTags = urlParams.getAll('tags[]');
        tagCheckboxes.forEach(cb => {
            cb.checked = activeTags.includes(cb.value);
        });
    };

    // --- Core AJAX Function ---
    const fetchAndUpdateResults = async (page = 1, pushState = true, isSavedSearchLoad = false) => {
        if (!resultsContainer || !loadingOverlay || !gridContent || !paginationContent || !relatedContent || !resultsInfo) return; // Ensure elements exist

        loadingOverlay.classList.add('visible');
        resultsContainer.setAttribute('aria-busy', 'true');

        // Use current form state unless loading a saved search state from URL (e.g., popstate or load button)
        const currentParams = isSavedSearchLoad ? new URLSearchParams(window.location.search) : new URLSearchParams(new FormData(filterForm));
        currentParams.set('page', page); // Ensure correct page is set
        currentParams.append('ajax', '1'); // Signal AJAX request

        const urlQuery = currentParams.toString();
        const currentCleanUrl = `?${urlQuery.replace(/&?ajax=1/,'').replace(/&?action=[^&]*/,'')}`; // Clean URL for history

        try {
            const response = await fetch(`?${urlQuery}`, {
                method: 'GET',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (!response.ok) throw new Error(`HTTP error! status: ${response.status}`);
            const data = await response.json();

            // Update Content
            gridContent.innerHTML = data.html_grid || '<p class="no-results">No products found.</p>';
            paginationContent.innerHTML = data.html_pagination || '';
            relatedContent.innerHTML = data.html_related || '';
            resultsInfo.textContent = `Showing page ${data.current_page || 1} of ${data.total_pages || 1} (${data.total_results || 0} total products found).`;

            // Update "Did You Mean"
            didYouMeanSection.innerHTML = '';
            if (data.did_you_mean && data.did_you_mean.length > 0) {
                 let suggestionsHTML = 'Did you mean: ';
                 suggestionsHTML += data.did_you_mean.map((s, i) =>
                     `<a href="#" class="did-you-mean-link" data-suggestion="${sanitize_output(s)}">${sanitize_output(s)}</a>` +
                     (i < data.did_you_mean.length - 1 ? ' or' : '')
                 ).join('');
                 suggestionsHTML += '?';
                 didYouMeanSection.innerHTML = suggestionsHTML;
             }

            currentSearchTerm = currentParams.get('search') || '';
            applyViewMode(); // Re-apply view mode to newly loaded grid

            // Update URL & History only if requested
            if (pushState) {
                history.pushState({}, '', currentCleanUrl);
            }
             // If loading a saved search, ensure form reflects the loaded state
            if (isSavedSearchLoad) {
                updateFormFromUrlParams(new URLSearchParams(window.location.search));
            }

        } catch (error) {
            console.error('Fetch error:', error);
            if(gridContent) gridContent.innerHTML = '<p class="no-results error">Error loading results. Please try again.</p>';
            if(paginationContent) paginationContent.innerHTML = '';
            if(relatedContent) relatedContent.innerHTML = '';
            if(resultsInfo) resultsInfo.textContent = 'Could not load results.';
        } finally {
            loadingOverlay.classList.remove('visible');
            resultsContainer.setAttribute('aria-busy', 'false');
            // Only scroll if triggered by user action (not popstate)
            if (pushState) {
                 // Scroll smoothly towards the top of the results area
                resultsContainer.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }
    };

    // --- Autocomplete Function ---
    const fetchAutocomplete = async (query) => {
         if (!searchInput || !suggestionsList) return;
        if (query.length < 2) {
             suggestionsList.innerHTML = ''; suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); return;
         }
         try {
             const response = await fetch(`?action=autocomplete&ajax=1&query=${encodeURIComponent(query)}`);
             if (!response.ok) return;
             const suggestions = await response.json();
             suggestionsList.innerHTML = ''; // Clear previous
             if (suggestions.length > 0) {
                suggestions.forEach((s, index) => {
                    const li = document.createElement('li');
                    li.textContent = s; li.setAttribute('role', 'option'); li.id = `suggestion-${index}`;
                    li.addEventListener('click', () => {
                        searchInput.value = s; suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false');
                        filterForm.requestSubmit(); // Trigger form submission
                    });
                    suggestionsList.appendChild(li);
                });
                suggestionsList.style.display = 'block'; searchInput.setAttribute('aria-expanded', 'true'); searchInput.setAttribute('aria-activedescendant', 'suggestion-0'); // Focus first suggestion ideally
            } else {
                suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false');
            }
        } catch (error) { console.error("Autocomplete error:", error); }
    };


    // --- Event Listeners (Attach AFTER functions are defined) ---

    if (filterForm) {
        filterForm.addEventListener('submit', (e) => {
            e.preventDefault();
            fetchAndUpdateResults(1, true); // Start from page 1 on new filter/search
        });
    }
    if (paginationContent) {
        paginationContent.addEventListener('click', (e) => {
            const targetLink = e.target.closest('.page-link'); // Handle clicks inside link too
            if (targetLink && !targetLink.classList.contains('disabled') && !targetLink.classList.contains('current-page')) {
                e.preventDefault();
                const page = parseInt(targetLink.dataset.page, 10);
                if (!isNaN(page)) {
                    fetchAndUpdateResults(page, true);
                }
            }
        });
    }
    window.addEventListener('popstate', (e) => {
        // When navigating back/forward, URL changes, re-fetch based on new URL params
        // fetchAndUpdateResults handles reading the current URL params when isSavedSearchLoad=true
        fetchAndUpdateResults(new URLSearchParams(window.location.search).get('page') || 1, false, true); // Don't push state, signal load
    });

    if (themeToggleButton) {
        themeToggleButton.addEventListener('click', () => {
            const isDark = document.body.classList.contains('dark-theme');
            applyTheme(isDark ? 'light' : 'dark');
        });
    }

    if (gridViewBtn) {
        gridViewBtn.addEventListener('click', () => {
            if (currentViewMode !== 'grid') { currentViewMode = 'grid'; localStorage.setItem('viewMode', 'grid'); applyViewMode(); }
        });
    }
    if (listViewBtn) {
        listViewBtn.addEventListener('click', () => {
            if (currentViewMode !== 'list') { currentViewMode = 'list'; localStorage.setItem('viewMode', 'list'); applyViewMode(); }
        });
    }

    if (searchInput && suggestionsList) {
        searchInput.addEventListener('input', () => {
            clearTimeout(autocompleteTimeout);
            const query = searchInput.value;
            // Basic ARIA update for input change
            if (query.length < 2) {
                suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false');
            }
            autocompleteTimeout = setTimeout(() => fetchAutocomplete(query), 300); // Debounce
        });
        // Basic keyboard nav for autocomplete (example)
        searchInput.addEventListener('keydown', (e) => {
             if (suggestionsList.style.display !== 'none' && suggestionsList.children.length > 0) {
                 let currentActive = suggestionsList.querySelector('.active');
                 let newActive;
                 if (e.key === 'ArrowDown') {
                      e.preventDefault();
                      newActive = currentActive ? (currentActive.nextElementSibling || suggestionsList.firstElementChild) : suggestionsList.firstElementChild;
                  } else if (e.key === 'ArrowUp') {
                      e.preventDefault();
                      newActive = currentActive ? (currentActive.previousElementSibling || suggestionsList.lastElementChild) : suggestionsList.lastElementChild;
                  } else if (e.key === 'Enter' && currentActive) {
                      e.preventDefault();
                      currentActive.click(); // Trigger click on active suggestion
                 } else if (e.key === 'Escape') {
                     suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false');
                 }

                 if (newActive) {
                      if(currentActive) currentActive.classList.remove('active');
                      newActive.classList.add('active');
                      searchInput.setAttribute('aria-activedescendant', newActive.id);
                 }
             }
         });
         // Hide suggestions when clicking outside
        document.addEventListener('click', (e) => {
            if (!searchInput.contains(e.target) && !suggestionsList.contains(e.target)) {
                suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false');
            }
        });
    }

    if (didYouMeanSection) {
        didYouMeanSection.addEventListener('click', (e) => {
            if (e.target.matches('.did-you-mean-link')) {
                e.preventDefault();
                const suggestion = e.target.dataset.suggestion;
                if (suggestion && searchInput) {
                    searchInput.value = suggestion;
                    fetchAndUpdateResults(1, true); // Trigger search with suggestion
                }
            }
        });
    }

    if (saveSearchBtn) {
        saveSearchBtn.addEventListener('click', () => {
             const currentParams = Object.fromEntries(new URLSearchParams(window.location.search));
             delete currentParams.ajax; // Remove ajax param before saving
             delete currentParams.action;
             const searchName = prompt("Enter a name for this filter set:", currentParams.search || 'New Search');
             if (searchName) {
                 let searches = JSON.parse(localStorage.getItem('productDiscoverySavedSearches') || '{}');
                 searches[searchName] = currentParams;
                 localStorage.setItem('productDiscoverySavedSearches', JSON.stringify(searches));
                 loadSavedSearches(); // Refresh displayed list
             }
         });
    }
    if (savedSearchesList) {
        savedSearchesList.addEventListener('click', (e) => {
            if (e.target.matches('.load-search-btn')) {
                const paramsToLoad = JSON.parse(e.target.dataset.params || '{}');
                const newQueryString = new URLSearchParams(paramsToLoad).toString();
                history.pushState({}, '', `?${newQueryString}`); // Update URL first
                 // Trigger fetch, signalling it's loading state
                fetchAndUpdateResults(paramsToLoad.page || 1, false, true);
            } else if (e.target.matches('.delete-search-btn')) {
                const searchName = e.target.dataset.name;
                if (searchName && confirm(`Delete saved filter "${searchName}"?`)) {
                    let searches = JSON.parse(localStorage.getItem('productDiscoverySavedSearches') || '{}');
                    delete searches[searchName];
                    localStorage.setItem('productDiscoverySavedSearches', JSON.stringify(searches));
                    loadSavedSearches(); // Refresh displayed list
                }
            }
        });
    }


    // --- Initializations & Calls ---
    const currentTheme = document.cookie.split('; ').find(row => row.startsWith('theme='))?.split('=')[1] ||
                       (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'); // Use system preference if no cookie
    applyTheme(currentTheme);
    applyViewMode();
    loadSavedSearches();

    // Initial results info update based on PHP vars
    const initialTotalResults = <?php echo $totalResults; ?>;
    const initialCurrentPage = <?php echo $currentPage; ?>;
    const initialTotalPages = <?php echo $totalPages; ?>;
    if(resultsInfo) resultsInfo.textContent = `Showing page ${initialCurrentPage} of ${initialTotalPages} (${initialTotalResults} total products found).`;

    // Initial "Did You Mean" render based on PHP vars
     const initialDidYouMean = <?php echo json_encode($didYouMeanSuggestions); ?>;
     if (didYouMeanSection && initialDidYouMean && initialDidYouMean.length > 0) {
         let suggestionsHTML = 'Did you mean: ';
         suggestionsHTML += initialDidYouMean.map((s, i) =>
             `<a href="#" class="did-you-mean-link" data-suggestion="${sanitize_output(s)}">${sanitize_output(s)}</a>` +
             (i < initialDidYouMean.length - 1 ? ' or' : '')
         ).join('');
         suggestionsHTML += '?';
         didYouMeanSection.innerHTML = suggestionsHTML;
     }

});
</script>

</body>
</html>

</body>
</html>