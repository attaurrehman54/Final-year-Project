<?php

// --- Configuration ---
$dbFile = 'products_catalog.sqlite';
$jsonFile = 'sample.json';
$productsPerPage = 18; // Products per page

// --- Error Reporting (Development) ---
// ini_set('display_errors', 1); error_reporting(E_ALL); // Uncomment for debugging

// --- Utility Functions ---
function getDbConnection(string $dbFile): PDO {
    $isNewDb = !file_exists($dbFile);
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($isNewDb) {
             // Create Table with FTS5 for better text search if SQLite version supports it
            $pdo->exec("CREATE TABLE IF NOT EXISTS products (
                id INTEGER PRIMARY KEY, name TEXT NOT NULL, description TEXT,
                tags TEXT, image TEXT, price REAL, online_store TEXT
            )");
             // Simple Indexes (FTS handles text search better if available)
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_store ON products (online_store)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_price ON products (price)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags_basic ON products (tags)"); // Basic index for FIND_IN_SET
        }
        // Enable Write-Ahead Logging for potentially better concurrency
        $pdo->exec('PRAGMA journal_mode = WAL;');
        return $pdo;
    } catch (PDOException $e) { die("DB Connection Error: " . $e->getMessage()); }
}

function importDataIfNeeded(PDO $pdo, string $jsonFile): void {
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM products");
        if ($stmt->fetchColumn() == 0 && file_exists($jsonFile)) {
            $jsonData = file_get_contents($jsonFile);
            $products = json_decode($jsonData, true);
            if (is_array($products)) {
                $pdo->beginTransaction();
                $insertSql = "INSERT OR IGNORE INTO products (id, name, description, tags, image, price, online_store)
                              VALUES (:id, :name, :description, :tags, :image, :price, :online_store)";
                $stmt = $pdo->prepare($insertSql);
                foreach ($products as $product) {
                    $price = isset($product['price']) ? (float)str_replace(['$', ','], '', $product['price']) : 0.0;
                    $tags = isset($product['tags']) && is_array($product['tags']) ? implode(',', array_map('trim', array_filter($product['tags']))) : ''; // Ensure tags are trimmed and clean
                    $stmt->bindValue(':id', $product['id'] ?? null, PDO::PARAM_INT);
                    $stmt->bindValue(':name', $product['name'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':description', $product['description'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':tags', $tags, PDO::PARAM_STR);
                    $stmt->bindValue(':image', $product['image'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':price', $price, PDO::PARAM_STR);
                    $stmt->bindValue(':online_store', $product['online_store'] ?? '', PDO::PARAM_STR);
                    $stmt->execute();
                }
                $pdo->commit();
            } else { error_log("Error decoding JSON: " . $jsonFile); }
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Data Import Error: " . $e->getMessage());
    }
}

function getStoreSearchUrl(string $storeName, string $productName): string {
    $encodedProductName = urlencode($productName);
    switch ($storeName) {
        case 'Daraz.pk': return "https://www.daraz.pk/catalog/?q={$encodedProductName}&sort=priceasc";
        case 'Temu': return "https://www.temu.com/search_result.html?search_key={$encodedProductName}&sort=p_asc";
        case 'Various Shopify Stores': return "https://www.google.com/search?tbm=shop&q={$encodedProductName}";
        default: return "https://www.google.com/search?q={$encodedProductName}+" . urlencode($storeName);
    }
}

function sanitize_output(?string $string): string {
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}

// Function to get all unique tags
function getAllTags(PDO $pdo): array {
    try {
        $stmt = $pdo->query("SELECT tags FROM products WHERE tags != ''");
        $allTags = [];
        while ($row = $stmt->fetch(PDO::FETCH_COLUMN)) {
            $tags = explode(',', $row);
            foreach ($tags as $tag) {
                $trimmedTag = trim($tag);
                if (!empty($trimmedTag)) {
                    $allTags[$trimmedTag] = true; // Use keys for uniqueness
                }
            }
        }
        ksort($allTags); // Sort alphabetically
        return array_keys($allTags);
    } catch (PDOException $e) {
        error_log("Error fetching tags: " . $e->getMessage());
        return [];
    }
}

// --- Request Handling & Parameter Processing ---
$isAjax = isset($_REQUEST['ajax']) && $_REQUEST['ajax'] == '1';

$pdo = getDbConnection($dbFile);
importDataIfNeeded($pdo, $jsonFile);
$availableStores = $pdo->query("SELECT DISTINCT online_store FROM products WHERE online_store != '' ORDER BY online_store")->fetchAll(PDO::FETCH_COLUMN);
$availableTags = getAllTags($pdo); // Get all unique tags for filtering

// Get parameters from GET request
$params = $_GET;
$searchTerm = isset($params['search']) ? trim($params['search']) : '';
$filterStore = isset($params['store']) ? $params['store'] : '';
$filterTags = isset($params['tags']) && is_array($params['tags']) ? array_filter(array_map('trim', $params['tags'])) : [];
$minPrice = isset($params['min_price']) && is_numeric($params['min_price']) ? (float)$params['min_price'] : null;
$maxPrice = isset($params['max_price']) && is_numeric($params['max_price']) ? (float)$params['max_price'] : null;
$sortOrder = isset($params['sort']) ? $params['sort'] : 'price_asc';
$currentPage = isset($params['page']) && filter_var($params['page'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ? (int)$params['page'] : 1;

// --- Build SQL Query ---
$baseSql = "FROM products WHERE 1=1";
$queryParams = [];
$whereClauses = [];

// Search Term (Simple LIKE - Consider FTS5 for better relevance if available/needed)
if (!empty($searchTerm)) {
    $whereClauses[] = "(LOWER(name) LIKE :search OR LOWER(description) LIKE :search)"; // Only search name/desc now, tags handled separately
    $queryParams[':search'] = '%' . strtolower($searchTerm) . '%';
}

// Store Filter
if (!empty($filterStore)) {
    $whereClauses[] = "online_store = :store";
    $queryParams[':store'] = $filterStore;
}

// Price Range Filter
if ($minPrice !== null) {
    $whereClauses[] = "price >= :min_price";
    $queryParams[':min_price'] = $minPrice;
}
if ($maxPrice !== null) {
    $whereClauses[] = "price <= :max_price";
    $queryParams[':max_price'] = $maxPrice;
}

// Multi-Tag Filter (Using FIND_IN_SET - requires tags stored without spaces around commas)
if (!empty($filterTags)) {
    $tagPlaceholders = [];
    foreach ($filterTags as $index => $tag) {
        $placeholder = ':tag' . $index;
        // Need to search for tag at beginning, middle, or end, handling commas
        $whereClauses[] = "(tags = $placeholder OR tags LIKE ($placeholder || ',%') OR tags LIKE ('%,' || $placeholder || ',%') OR tags LIKE ('%,' || $placeholder))";
        $queryParams[$placeholder] = $tag; // Bind the exact tag
    }
    // If needed: Add OR logic grouping for tags: $whereClauses[] = "(" . implode(' OR ', $tagWhereParts) . ")";
}


$whereSql = !empty($whereClauses) ? " AND " . implode(" AND ", $whereClauses) : "";

// Get Total Count
$countSql = "SELECT COUNT(*) " . $baseSql . $whereSql;
try {
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($queryParams);
    $totalResults = (int)$countStmt->fetchColumn();
} catch (PDOException $e) {
    $totalResults = 0; $errorMessage = "Error counting results: " . $e->getMessage(); error_log($errorMessage);
}

// Calculate Pagination
$totalPages = $totalResults > 0 ? ceil($totalResults / $productsPerPage) : 1;
$currentPage = min($currentPage, $totalPages); // Adjust current page if it exceeds total pages
$offset = ($currentPage - 1) * $productsPerPage;

// Sorting Order
$orderBy = match ($sortOrder) {
    'price_desc' => "ORDER BY price DESC",
    'name_asc' => "ORDER BY LOWER(name) ASC",
    'name_desc' => "ORDER BY LOWER(name) DESC",
    default => "ORDER BY price ASC", // price_asc
};

// Final Select Query
$selectSql = "SELECT * " . $baseSql . $whereSql . " " . $orderBy . " LIMIT :limit OFFSET :offset";
$queryParams[':limit'] = $productsPerPage;
$queryParams[':offset'] = $offset;

// Execute final query
try {
    $stmt = $pdo->prepare($selectSql);
    foreach ($queryParams as $key => &$val) {
        $type = (strpos($key, 'limit') !== false || strpos($key, 'offset') !== false) ? PDO::PARAM_INT : PDO::PARAM_STR;
        if (strpos($key, 'price') !== false) $type = PDO::PARAM_STR;
        $stmt->bindParam($key, $val, $type);
    }
    unset($val);
    $stmt->execute();
    $results = $stmt->fetchAll();
} catch (PDOException $e) {
    $results = []; $errorMessage = "Error fetching results: " . $e->getMessage(); error_log($errorMessage);
}

// --- HTML Rendering Functions (used by both full page and AJAX response) ---
function renderProductGrid(array $results, string $searchTerm): string {
    ob_start();
    if (!empty($results)): ?>
        <div id="product-grid-items" class="product-grid">
            <?php foreach ($results as $product): ?>
                <div class="product-card">
                    <?php $imagePath = !empty($product['image']) && filter_var($product['image'], FILTER_VALIDATE_URL) === false ? sanitize_output($product['image']) : 'https://via.placeholder.com/300x160/1f4068/e0e0e0?text=No+Image'; ?>
                    <img src="<?= $imagePath ?>" alt="<?= sanitize_output($product['name']) ?>" class="product-image" loading="lazy" onerror="this.src='https://via.placeholder.com/300x160/1f4068/e0e0e0?text=Img+Error'; this.onerror=null;">
                    <div class="product-content">
                        <h2 class="product-name" data-original="<?= sanitize_output($product['name']) ?>">
                            <?= highlightTerm(sanitize_output($product['name']), $searchTerm) ?>
                        </h2>
                        <p class="product-description" data-original="<?= sanitize_output($product['description']) ?>">
                           <?= highlightTerm(sanitize_output($product['description']), $searchTerm) ?>
                        </p>
                        <div class="product-tags">
                             <?php $tags = !empty($product['tags']) ? explode(',', $product['tags']) : [];
                             if (!empty($tags)): echo 'Tags: ';
                                foreach ($tags as $tag): $trimmedTag = trim($tag); if(empty($trimmedTag)) continue; ?>
                                <span class="tag"><?= sanitize_output($trimmedTag) ?></span>
                            <?php endforeach; endif; ?>
                        </div>
                        <div class="product-footer">
                            <span class="product-price">$<?= number_format($product['price'] ?? 0.0, 2) ?></span>
                            <?php $searchUrl = getStoreSearchUrl($product['online_store'], $product['name']);
                            $storeLabel = ($product['online_store'] === 'Various Shopify Stores') ? 'Search Online' : 'On ' . sanitize_output($product['online_store']); ?>
                            <button class="product-store-link" data-url="<?= sanitize_output($searchUrl) ?>" onclick="window.open(this.getAttribute('data-url'), '_blank');">
                                <?= $storeLabel ?> &raquo;
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="no-results">No products found matching your criteria.</p>
    <?php endif;
    return ob_get_clean();
}

function renderPagination(int $currentPage, int $totalPages, array $currentParams): string {
    ob_start(); ?>
    <nav class="pagination" aria-label="Product pagination">
        <?php
        if ($totalPages <= 1) return ''; // No pagination needed if 1 or fewer pages

        function getPageLinkQuery(array $params, int $page): string {
            $params['page'] = $page; unset($params['ajax']); // Ensure ajax param is not in URL
            return http_build_query($params);
        }
        $queryStringPrev = $currentPage > 1 ? getPageLinkQuery($currentParams, $currentPage - 1) : '#';
        $queryStringNext = $currentPage < $totalPages ? getPageLinkQuery($currentParams, $currentPage + 1) : '#';
        ?>
        <a href="?<?= $queryStringPrev ?>" class="page-link prev <?= $currentPage <= 1 ? 'disabled' : '' ?>" data-page="<?= $currentPage - 1 ?>" aria-disabled="<?= $currentPage <= 1 ? 'true' : 'false' ?>">&laquo; Prev</a>

        <?php
        $range = 1; $start = max(1, $currentPage - $range); $end = min($totalPages, $currentPage + $range);
        if ($start > 1) echo '<a href="?'.getPageLinkQuery($currentParams, 1).'" class="page-link" data-page="1">1</a>';
        if ($start > 2) echo '<span class="page-link disabled">...</span>';

        for ($i = $start; $i <= $end; $i++):
            $isCurrent = ($i == $currentPage);
            $queryStringPage = getPageLinkQuery($currentParams, $i);
            ?>
            <a href="?<?= $queryStringPage ?>" class="page-link <?= $isCurrent ? 'current-page' : '' ?>" data-page="<?= $i ?>" <?= $isCurrent ? 'aria-current="page"' : '' ?>><?= $i ?></a>
        <?php endfor;

        if ($end < $totalPages - 1) echo '<span class="page-link disabled">...</span>';
        if ($end < $totalPages) echo '<a href="?'.getPageLinkQuery($currentParams, $totalPages).'" class="page-link" data-page="'.$totalPages.'">'.$totalPages.'</a>';
        ?>

        <a href="?<?= $queryStringNext ?>" class="page-link next <?= $currentPage >= $totalPages ? 'disabled' : '' ?>" data-page="<?= $currentPage + 1 ?>" aria-disabled="<?= $currentPage >= $totalPages ? 'true' : 'false' ?>">Next &raquo;</a>
    </nav>
    <?php
    return ob_get_clean();
}

function highlightTerm(?string $text, ?string $term): string {
    if (empty($term) || empty($text)) {
        return $text ?? '';
    }
    // Simple case-insensitive highlight
    return preg_replace('/(' . preg_quote($term, '/') . ')/i', '<mark class="highlight">$1</mark>', $text);
}


// --- AJAX Response Handling ---
if ($isAjax) {
    header('Content-Type: application/json');
    echo json_encode([
        'html_grid' => renderProductGrid($results, $searchTerm),
        'html_pagination' => renderPagination($currentPage, $totalPages, $params),
        'total_results' => $totalResults,
        'current_page' => $currentPage,
        'total_pages' => $totalPages
    ]);
    exit; // Important: Stop script execution after sending JSON
}

// --- Full Page Render (if not AJAX) ---
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Advanced Product Discovery</title>
    <style>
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
        html { scroll-behavior: smooth; }
        body { font-family: var(--font-main); background-color: var(--bg-color); color: var(--text-color); line-height: 1.6; font-size: 16px; transition: background-color 0.3s ease, color 0.3s ease; }
        .container { max-width: 1600px; margin: 20px auto; padding: clamp(15px, 3vw, 30px); }
        header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 30px; padding-bottom: 15px; border-bottom: 1px solid var(--border-color); }
        header h1 { color: var(--secondary-color); text-shadow: 0 0 8px var(--accent-glow); font-weight: 600; font-size: clamp(1.5rem, 4vw, 2.2rem); margin: 0;}
        .header-controls { display: flex; gap: 15px; align-items: center; }
        .theme-toggle, .view-toggle button { background: none; border: 1px solid var(--border-color); color: var(--text-color); padding: 6px 10px; border-radius: 5px; cursor: pointer; transition: background-color 0.2s ease, border-color 0.2s ease; }
        .view-toggle button.active { background-color: var(--secondary-color); color: white; border-color: var(--secondary-color); }
        .theme-toggle:hover, .view-toggle button:hover:not(.active) { background-color: var(--primary-color); border-color: var(--secondary-color); }
        /* Filters */
        .filter-section { background-color: var(--card-bg); border: 1px solid var(--border-color); padding: 20px; border-radius: 8px; margin-bottom: 30px; box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05); }
        body.dark-theme .filter-section { box-shadow: 0 2px 10px rgba(0, 0, 0, 0.2); }
        .filter-grid, .tags-filter-grid { display: grid; gap: 15px 20px; }
        .filter-grid { grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); align-items: end; }
        .filter-item label { display: block; margin-bottom: 6px; font-size: 0.9em; font-weight: 500; color: var(--text-color); opacity: 0.9; }
        .filter-item input, .filter-item select { width: 100%; padding: 10px 12px; border: 1px solid var(--input-border); border-radius: 4px; background-color: var(--input-bg); color: var(--text-color); font-size: 0.95rem; outline: none; transition: border-color 0.3s ease, box-shadow 0.3s ease; }
        .filter-item input::placeholder { color: #aaa; }
        .filter-item input:focus, .filter-item select:focus { border-color: var(--secondary-color); box-shadow: 0 0 0 3px var(--accent-glow); }
        .tags-filter { margin-top: 20px; padding-top: 15px; border-top: 1px dashed var(--border-color); }
        .tags-filter legend { font-weight: 500; padding: 0 10px; margin-left: -10px; font-size: 0.95em; color: var(--text-color); opacity: 0.9; }
        .tags-filter-grid { grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); max-height: 150px; overflow-y: auto; background: var(--bg-color); padding: 10px; border-radius: 4px; border: 1px solid var(--border-color);}
        .tags-filter-item { display: flex; align-items: center; gap: 6px; font-size: 0.85em; }
        .tags-filter-item input[type="checkbox"] { width: 14px; height: 14px; accent-color: var(--secondary-color); cursor: pointer;}
        .tags-filter-item label { margin-bottom: 0; cursor: pointer; font-weight: normal; opacity: 1; }
        .filter-buttons { grid-column: 1 / -1; display: flex; justify-content: flex-end; flex-wrap: wrap; gap: 10px; margin-top: 20px; }
        .filter-buttons button { padding: 10px 20px; background-color: var(--button-bg); color: #fff; border: none; border-radius: 4px; cursor: pointer; font-size: 0.95rem; font-weight: 500; transition: background-color 0.3s ease, transform 0.1s ease; box-shadow: 0 1px 3px rgba(0,0,0, 0.1); }
        .filter-buttons button:hover { background-color: var(--button-hover-bg); transform: translateY(-1px); }
        .filter-buttons button:active { transform: translateY(0px); }
        .filter-buttons button.clear-btn { background-color: #6c757d; }
        .filter-buttons button.clear-btn:hover { background-color: #5a6268; }
        /* Results Area */
        .results-info { margin: 25px 0 20px; font-size: 0.95em; color: var(--text-color); text-align: center; opacity: 0.8; }
        #results-container { position: relative; min-height: 300px; } /* For loading indicator */
        .loading-overlay { position: absolute; inset: 0; background: rgba(0,0,0, 0.3); display: flex; justify-content: center; align-items: center; z-index: 10; backdrop-filter: blur(2px); opacity: 0; visibility: hidden; transition: opacity 0.3s ease, visibility 0.3s ease; }
        .loading-overlay.visible { opacity: 1; visibility: visible; }
        .spinner { width: 40px; height: 40px; border: 4px solid var(--primary-color); border-top-color: var(--secondary-color); border-radius: 50%; animation: spin 1s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        /* Product Grid/List Styles */
        .product-grid { display: grid; gap: clamp(15px, 2.5vw, 25px); }
        .product-grid.grid-view { grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); }
        .product-grid.list-view { grid-template-columns: 1fr; }
        .product-card { background-color: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; overflow: hidden; display: flex; transition: transform 0.2s ease, box-shadow 0.2s ease; box-shadow: 0 3px 8px rgba(0, 0, 0, 0.06); }
        body.dark-theme .product-card { box-shadow: 0 3px 8px rgba(0, 0, 0, 0.2); }
        .product-card:hover { transform: translateY(-3px); box-shadow: 0 6px 15px rgba(0, 0, 0, 0.1); }
        body.dark-theme .product-card:hover { box-shadow: 0 6px 15px rgba(0, 0, 0, 0.3); }
        .product-image { display: block; background-color: var(--primary-color); border-right: 1px solid var(--border-color); }
        .product-content { padding: 15px; flex-grow: 1; display: flex; flex-direction: column; }
        .product-name { font-size: 1.1rem; font-weight: 600; color: var(--text-color); margin-bottom: 8px; line-height: 1.3; }
        .product-description { font-size: 0.9rem; margin-bottom: 12px; color: var(--text-color); opacity: 0.85; flex-grow: 1; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; text-overflow: ellipsis; }
        .product-tags { margin-bottom: 15px; line-height: 1.6; }
        .product-tags .tag { display: inline-block; background-color: var(--primary-color); color: var(--link-color); padding: 3px 8px; border-radius: 4px; margin: 3px; font-size: 0.75rem; text-decoration: none; white-space: nowrap; }
        .product-footer { margin-top: auto; display: flex; justify-content: space-between; align-items: center; padding-top: 10px; border-top: 1px solid var(--border-color); flex-wrap: wrap; gap: 10px;}
        .product-price { font-size: 1.25rem; font-weight: bold; color: var(--secondary-color); white-space: nowrap; }
        .product-store-link { padding: 7px 12px; background-color: var(--input-bg); color: var(--text-color); text-decoration: none; border-radius: 4px; font-size: 0.85rem; border: 1px solid var(--border-color); text-align: center; cursor: pointer; transition: background-color 0.2s, border-color 0.2s; }
        .product-store-link:hover { background-color: var(--primary-color); border-color: var(--secondary-color); }
        /* List View Specific */
        .list-view .product-card { flex-direction: row; align-items: stretch; }
        .list-view .product-image { width: 120px; height: auto; object-fit: cover; flex-shrink: 0; border-bottom: none; border-right: 1px solid var(--border-color); }
        .list-view .product-content { padding: 15px 20px; }
        .list-view .product-description { -webkit-line-clamp: 3; } /* Allow more lines in list view */
        /* Highlight */
        mark.highlight { background-color: var(--highlight-bg); color: var(--highlight-text); padding: 0.1em; border-radius: 3px; font-weight: bold;}
        /* Pagination */
        .pagination { text-align: center; margin-top: 30px; padding-top: 20px; border-top: 1px solid var(--border-color); }
        .pagination .page-link { display: inline-block; padding: 8px 14px; margin: 0 4px; background-color: var(--card-bg); color: var(--text-color); text-decoration: none; border-radius: 4px; transition: background-color 0.2s ease, color 0.2s ease; border: 1px solid var(--border-color); }
        .pagination .page-link:hover:not(.disabled):not(.current-page) { background-color: var(--primary-color); border-color: var(--secondary-color); }
        .pagination .page-link.current-page { background-color: var(--secondary-color); color: white; border-color: var(--secondary-color); font-weight: bold; cursor: default; }
        .pagination .page-link.disabled { opacity: 0.5; cursor: default; pointer-events: none; }
        .no-results { text-align: center; padding: 50px 20px; font-size: 1.1rem; color: var(--text-color); opacity: 0.7; }
        footer { text-align: center; margin-top: 40px; padding: 25px 15px; border-top: 1px solid var(--border-color); font-size: 0.9em; color: var(--text-color); opacity: 0.7; }
        /* Responsive */
        @media (max-width: 768px) {
            header { flex-direction: column; gap: 10px; align-items: flex-start; }
            .filter-grid { grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); }
            .list-view .product-card { flex-direction: column; } /* Stack list view vertically */
            .list-view .product-image { width: 100%; height: 180px; border-right: none; border-bottom: 1px solid var(--border-color); }
        }
    </style>
</head>
<body class="<?= isset($_COOKIE['theme']) && $_COOKIE['theme'] === 'dark' ? 'dark-theme' : '' ?>">
    <div class="container">
        <header>
            <h1>Product Discovery</h1>
            <div class="header-controls">
                 <div class="view-toggle">
                    <button type="button" id="grid-view-btn" class="active" title="Grid View">&#x25A3;</button> <button type="button" id="list-view-btn" title="List View">&#x2630;</button> </div>
                 <button type="button" id="theme-toggle" class="theme-toggle" title="Toggle Theme">
                     <span class="theme-icon">☀️</span> </button>
             </div>
        </header>

        <section class="filter-section">
            <form id="filterForm" action="" method="GET">
                <div class="filter-grid">
                    <div class="filter-item" style="grid-column: 1 / -1;"> {/* Full width search */}
                        <label for="search">Search Term</label>
                        <input type="search" id="search" name="search" placeholder="Product name, description..." value="<?= sanitize_output($searchTerm) ?>">
                    </div>
                    <div class="filter-item">
                        <label for="store">Store</label>
                        <select id="store" name="store">
                            <option value="">All Stores</option>
                            <?php foreach ($availableStores as $store): ?>
                                <option value="<?= sanitize_output($store) ?>" <?= ($filterStore == $store) ? 'selected' : '' ?>>
                                    <?= sanitize_output($store) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                     <div class="filter-item">
                        <label for="min_price">Min Price ($)</label>
                        <input type="number" id="min_price" name="min_price" min="0" step="0.01" placeholder="Any" value="<?= sanitize_output($minPrice) ?>">
                    </div>
                    <div class="filter-item">
                        <label for="max_price">Max Price ($)</label>
                        <input type="number" id="max_price" name="max_price" min="0" step="0.01" placeholder="Any" value="<?= sanitize_output($maxPrice) ?>">
                    </div>
                    <div class="filter-item">
                        <label for="sort">Sort By</label>
                        <select id="sort" name="sort">
                            <option value="price_asc" <?= ($sortOrder == 'price_asc') ? 'selected' : '' ?>>Price: Low to High</option>
                            <option value="price_desc" <?= ($sortOrder == 'price_desc') ? 'selected' : '' ?>>Price: High to Low</option>
                            <option value="name_asc" <?= ($sortOrder == 'name_asc') ? 'selected' : '' ?>>Name: A to Z</option>
                            <option value="name_desc" <?= ($sortOrder == 'name_desc') ? 'selected' : '' ?>>Name: Z to A</option>
                        </select>
                    </div>
                     <div class="filter-item tags-filter" style="grid-column: 1 / -1;">
                        <legend>Filter by Tags</legend>
                         <div class="tags-filter-grid">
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
                     <button type="button" class="clear-btn" onclick="window.location.href='?'">Clear All</button>
                     <button type="submit">Apply Filters</button>
                </div>
                </form>
        </section>

        <div id="results-info" class="results-info">
             </div>

        <div id="results-container">
            <div id="loading-overlay" class="loading-overlay"><div class="spinner"></div></div>
            <div id="product-grid-content">
                <?= renderProductGrid($results, $searchTerm) // Initial render ?>
            </div>
            <div id="pagination-content">
                <?= renderPagination($currentPage, $totalPages, $params) // Initial render ?>
            </div>
        </div>

        <footer>
            Explore products from various sources. Data updated periodically.
        </footer>
    </div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const filterForm = document.getElementById('filterForm');
    const resultsContainer = document.getElementById('results-container');
    const gridContent = document.getElementById('product-grid-content');
    const paginationContent = document.getElementById('pagination-content');
    const resultsInfo = document.getElementById('results-info');
    const loadingOverlay = document.getElementById('loading-overlay');
    const themeToggleButton = document.getElementById('theme-toggle');
    const themeIcon = themeToggleButton ? themeToggleButton.querySelector('.theme-icon') : null;
    const gridViewBtn = document.getElementById('grid-view-btn');
    const listViewBtn = document.getElementById('list-view-btn');
    const productGridItemsContainer = document.getElementById('product-grid-items'); // Needs to be targetable

    let currentSearchTerm = document.getElementById('search')?.value || '';

    // --- Core AJAX Function ---
    const fetchAndUpdateResults = async (page = 1, pushState = true) => {
        loadingOverlay.classList.add('visible');

        const formData = new FormData(filterForm);
        formData.set('page', page); // Ensure correct page is set
        formData.append('ajax', '1'); // Signal AJAX request

        const params = new URLSearchParams(formData).toString();
        const url = `?${params}`;

        try {
            const response = await fetch(url, {
                method: 'GET',
                headers: { 'X-Requested-With': 'XMLHttpRequest' } // Standard AJAX header
            });

            if (!response.ok) {
                throw new Error(`HTTP error! status: ${response.status}`);
            }

            const data = await response.json();

            // Update content
            gridContent.innerHTML = data.html_grid;
            paginationContent.innerHTML = data.html_pagination;
            resultsInfo.textContent = `Showing page ${data.current_page} of ${data.total_pages} (${data.total_results} total products found).`;

             // Update current search term for highlighting
            currentSearchTerm = formData.get('search') || '';
            // Re-apply highlighting (if needed, or rely on server-side)
            // highlightTermsInResults(); // You might call this here if doing client-side highlighting

             // Update view mode based on current state
             applyViewMode();

            // Update URL using History API
            if (pushState) {
                history.pushState({ page: data.current_page }, `Page ${data.current_page}`, url.replace('&ajax=1','').replace('?ajax=1&','?').replace('?ajax=1','?')); // Clean URL
            }

        } catch (error) {
            console.error('Fetch error:', error);
            gridContent.innerHTML = '<p class="no-results" style="color: var(--secondary-color);">Error loading results. Please try again.</p>';
            paginationContent.innerHTML = '';
            resultsInfo.textContent = 'Could not load results.';
        } finally {
            loadingOverlay.classList.remove('visible');
            window.scrollTo({ top: resultsContainer.offsetTop - 80, behavior: 'smooth' }); // Scroll towards results
        }
    };

    // --- Event Listeners ---
    // Form submission (Apply Filters)
    filterForm.addEventListener('submit', (e) => {
        e.preventDefault();
        fetchAndUpdateResults(1, true); // Start from page 1 on new filter/search
    });

    // Pagination clicks (using event delegation)
    paginationContent.addEventListener('click', (e) => {
        if (e.target.matches('.page-link') && !e.target.classList.contains('disabled') && !e.target.classList.contains('current-page')) {
            e.preventDefault();
            const page = parseInt(e.target.dataset.page, 10);
            if (!isNaN(page)) {
                fetchAndUpdateResults(page, true);
            }
        }
    });

    // Browser Back/Forward navigation
    window.addEventListener('popstate', (e) => {
        // When navigating back/forward, URL changes, re-fetch based on new URL params
        const urlParams = new URLSearchParams(window.location.search);
        const page = parseInt(urlParams.get('page') || '1', 10);

         // Manually update form fields to match the URL state from history
         document.getElementById('search').value = urlParams.get('search') || '';
         document.getElementById('store').value = urlParams.get('store') || '';
         document.getElementById('min_price').value = urlParams.get('min_price') || '';
         document.getElementById('max_price').value = urlParams.get('max_price') || '';
         document.getElementById('sort').value = urlParams.get('sort') || 'price_asc';
         // Update tag checkboxes
         const tagCheckboxes = filterForm.querySelectorAll('input[name="tags[]"]');
         const activeTags = urlParams.getAll('tags[]');
         tagCheckboxes.forEach(cb => {
             cb.checked = activeTags.includes(cb.value);
         });


        fetchAndUpdateResults(page, false); // Don't push state again
    });

    // --- Theme Toggle ---
    const applyTheme = (theme) => {
        if (theme === 'dark') {
            document.body.classList.add('dark-theme');
            if(themeIcon) themeIcon.textContent = '🌙';
            document.cookie = "theme=dark;path=/;max-age=31536000;samesite=lax"; // Remember for 1 year
        } else {
            document.body.classList.remove('dark-theme');
             if(themeIcon) themeIcon.textContent = '☀️';
            document.cookie = "theme=light;path=/;max-age=31536000;samesite=lax";
        }
    };

    if(themeToggleButton) {
        themeToggleButton.addEventListener('click', () => {
            const isDark = document.body.classList.contains('dark-theme');
            applyTheme(isDark ? 'light' : 'dark');
        });
        // Apply initial theme based on cookie or preference
        const currentTheme = document.cookie.split('; ').find(row => row.startsWith('theme='))?.split('=')[1] || 'light';
        applyTheme(currentTheme);
    }

     // --- View Toggle ---
    let currentViewMode = localStorage.getItem('viewMode') || 'grid'; // Default to grid

    const applyViewMode = () => {
         const gridContainer = gridContent.querySelector('.product-grid'); // Target the inner grid
         if (!gridContainer) return; // Exit if grid isn't rendered yet

         if (currentViewMode === 'list') {
             gridContainer.classList.remove('grid-view');
             gridContainer.classList.add('list-view');
             if(listViewBtn) listViewBtn.classList.add('active');
             if(gridViewBtn) gridViewBtn.classList.remove('active');
         } else { // Grid view
             gridContainer.classList.remove('list-view');
             gridContainer.classList.add('grid-view');
              if(gridViewBtn) gridViewBtn.classList.add('active');
             if(listViewBtn) listViewBtn.classList.remove('active');
         }
     };

    if(gridViewBtn) {
        gridViewBtn.addEventListener('click', () => {
            if (currentViewMode !== 'grid') {
                currentViewMode = 'grid';
                localStorage.setItem('viewMode', 'grid');
                applyViewMode();
            }
        });
    }
     if(listViewBtn) {
        listViewBtn.addEventListener('click', () => {
            if (currentViewMode !== 'list') {
                currentViewMode = 'list';
                localStorage.setItem('viewMode', 'list');
                applyViewMode();
            }
        });
    }
    // Apply initial view mode on load
    applyViewMode();


     // --- Client-side Highlighting (Simple version - relies on server render mostly) ---
     // Function to highlight terms (optional - server does it on initial load)
    /* function highlightTermsInResults() {
         if (!currentSearchTerm) return;
         const highlightPattern = new RegExp(`(${currentSearchTerm.replace(/[-\/\\^$*+?.()|[\]{}]/g, '\\$&')})`, 'gi'); // Escape special chars
         gridContent.querySelectorAll('.product-name, .product-description').forEach(el => {
             const originalText = el.dataset.original || el.textContent; // Use original text if stored
             el.innerHTML = originalText.replace(highlightPattern, '<mark class="highlight">$1</mark>');
         });
     } */


    // --- Initial results info update ---
    const initialTotalResults = <?= $totalResults ?>;
    const initialCurrentPage = <?= $currentPage ?>;
    const initialTotalPages = <?= $totalPages ?>;
    resultsInfo.textContent = `Showing page ${initialCurrentPage} of ${initialTotalPages} (${initialTotalResults} total products found).`;

});
</script>

</body>
</html>