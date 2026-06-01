<?php

// --- Configuration ---
$dbFile = 'products_catalog.sqlite';
$jsonFile = 'sample.json';
$productsPerPage = 18; // Products to display per page

// --- Error Reporting (Development) ---
ini_set('display_errors', 1);
error_reporting(E_ALL);

// --- Database Connection & Setup ---
function getDbConnection(string $dbFile): PDO {
    $isNewDb = !file_exists($dbFile);
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($isNewDb) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS products (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                description TEXT,
                tags TEXT,
                image TEXT,
                price REAL,
                online_store TEXT
            )");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_name ON products (LOWER(name))"); // Index on lower case
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags ON products (LOWER(tags))"); // Index on lower case
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_store ON products (online_store)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_price ON products (price)");
        }
        return $pdo;
    } catch (PDOException $e) {
        die("Database Connection Error: " . $e->getMessage());
    }
}

// --- Import Data from JSON (if DB is empty) ---
function importDataIfNeeded(PDO $pdo, string $jsonFile): void {
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM products");
        if ($stmt->fetchColumn() == 0 && file_exists($jsonFile)) {
            $jsonData = file_get_contents($jsonFile);
            $products = json_decode($jsonData, true);
            if (is_array($products)) {
                $pdo->beginTransaction();
                $insertSql = "INSERT OR IGNORE INTO products (id, name, description, tags, image, price, online_store)
                              VALUES (:id, :name, :description, :tags, :image, :price, :online_store)"; // Use INSERT OR IGNORE
                $stmt = $pdo->prepare($insertSql);
                foreach ($products as $product) {
                    $price = isset($product['price']) ? (float)str_replace(['$', ','], '', $product['price']) : 0.0;
                    $tags = isset($product['tags']) && is_array($product['tags']) ? implode(',', $product['tags']) : '';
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
            } else { error_log("Error decoding JSON or JSON is not an array: " . $jsonFile); }
        } elseif ($stmt->fetchColumn() == 0 && !file_exists($jsonFile)) { error_log("DB empty, JSON file not found: " . $jsonFile); }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Data Import Error: " . $e->getMessage());
    }
}

// --- Generate External Search URL ---
function getStoreSearchUrl(string $storeName, string $productName): string {
    $encodedProductName = urlencode($productName);
    switch ($storeName) {
        case 'Daraz.pk': return "https://www.daraz.pk/catalog/?q={$encodedProductName}&sort=priceasc";
        case 'Temu': return "https://www.temu.com/search_result.html?search_key={$encodedProductName}&sort=p_asc";
        case 'Various Shopify Stores': return "https://www.google.com/search?tbm=shop&q={$encodedProductName}";
        default: return "https://www.google.com/search?q={$encodedProductName}+" . urlencode($storeName);
    }
}

// --- Sanitize helper ---
function sanitize_output(?string $string): string {
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}

// --- Main Application Logic ---
$pdo = getDbConnection($dbFile);
importDataIfNeeded($pdo, $jsonFile);

// Get parameters from URL or set defaults
$searchTerm = isset($_GET['search']) ? trim($_GET['search']) : '';
$filterStore = isset($_GET['store']) ? $_GET['store'] : '';
$minPrice = isset($_GET['min_price']) && is_numeric($_GET['min_price']) ? (float)$_GET['min_price'] : null;
$maxPrice = isset($_GET['max_price']) && is_numeric($_GET['max_price']) ? (float)$_GET['max_price'] : null;
$sortOrder = isset($_GET['sort']) ? $_GET['sort'] : 'price_asc';
$currentPage = isset($_GET['page']) && filter_var($_GET['page'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ? (int)$_GET['page'] : 1;

// Build SQL Query parts
$baseSql = "FROM products WHERE 1=1";
$countSql = "SELECT COUNT(*) " . $baseSql;
$selectSql = "SELECT * " . $baseSql;
$whereClauses = [];
$params = [];

// Search Term
if (!empty($searchTerm)) {
    $whereClauses[] = "(LOWER(name) LIKE :search OR LOWER(description) LIKE :search OR LOWER(tags) LIKE :search)";
    $params[':search'] = '%' . strtolower($searchTerm) . '%';
}

// Store Filter
if (!empty($filterStore)) {
    $whereClauses[] = "online_store = :store";
    $params[':store'] = $filterStore;
}

// Price Range Filter
if ($minPrice !== null) {
    $whereClauses[] = "price >= :min_price";
    $params[':min_price'] = $minPrice;
}
if ($maxPrice !== null) {
    $whereClauses[] = "price <= :max_price";
    $params[':max_price'] = $maxPrice;
}

// Append WHERE clauses if any
if (!empty($whereClauses)) {
    $whereSql = " AND " . implode(" AND ", $whereClauses);
    $countSql .= $whereSql;
    $selectSql .= $whereSql;
}

// Get Total Count (before pagination)
try {
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $totalResults = (int)$countStmt->fetchColumn();
} catch (PDOException $e) {
    $totalResults = 0;
    $errorMessage = "Error counting products: " . $e->getMessage();
    error_log($errorMessage);
}

// Calculate Pagination
$totalPages = ceil($totalResults / $productsPerPage);
$offset = ($currentPage - 1) * $productsPerPage;

// Sorting Order
switch ($sortOrder) {
    case 'price_desc': $orderBy = "ORDER BY price DESC"; break;
    case 'name_asc': $orderBy = "ORDER BY LOWER(name) ASC"; break;
    case 'name_desc': $orderBy = "ORDER BY LOWER(name) DESC"; break;
    case 'price_asc':
    default: $orderBy = "ORDER BY price ASC"; break;
}
$selectSql .= " " . $orderBy;

// Add Pagination Limit/Offset
$selectSql .= " LIMIT :limit OFFSET :offset";
$params[':limit'] = $productsPerPage;
$params[':offset'] = $offset;

// Execute final query for results
try {
    $stmt = $pdo->prepare($selectSql);
    // Bind all parameters including limit and offset
    foreach ($params as $key => &$val) {
         // Determine type - needed for LIMIT/OFFSET which require INT
        $type = (strpos($key, 'limit') !== false || strpos($key, 'offset') !== false) ? PDO::PARAM_INT : PDO::PARAM_STR;
         // Special handling for price which is REAL but bound as STR
        if (strpos($key, 'price') !== false) $type = PDO::PARAM_STR;
        $stmt->bindParam($key, $val, $type);
    }
    unset($val); // break the reference with the last element

    $stmt->execute();
    $results = $stmt->fetchAll();
} catch (PDOException $e) {
    $results = [];
    $errorMessage = "Error fetching products: " . $e->getMessage();
    error_log($errorMessage);
}

// Get distinct store names for the filter dropdown
try {
    $storeStmt = $pdo->query("SELECT DISTINCT online_store FROM products WHERE online_store != '' ORDER BY online_store");
    $availableStores = $storeStmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    $availableStores = [];
     error_log("Error fetching stores: " . $e->getMessage());
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enhanced Product Search</title>
    <style>
        :root {
            --bg-color: #1a1a2e; --card-bg: #162447; --text-color: #e0e0e0;
            --primary-color: #1f4068; --secondary-color: #e43f5a; --accent-glow: rgba(228, 63, 90, 0.5);
            --border-color: #333; --input-bg: #2a2a4a; --futuristic-font: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            --button-bg: var(--secondary-color); --button-hover-bg: #d1304a;
            --link-color: #61dafb; --link-hover-color: #21a1f1;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { font-family: var(--futuristic-font); background-color: var(--bg-color); color: var(--text-color); line-height: 1.6; min-height: 100vh; }
        .container { max-width: 1400px; margin: 20px auto; padding: 20px; background: rgba(0,0,0, 0.1); border-radius: 8px; }
        header { text-align: center; margin-bottom: 30px; padding-bottom: 15px; border-bottom: 1px solid var(--border-color); }
        header h1 { color: var(--secondary-color); text-shadow: 0 0 8px var(--accent-glow); margin-bottom: 5px; font-weight: 600; }
        .filter-section { background-color: var(--primary-color); padding: 20px; border-radius: 6px; margin-bottom: 30px; box-shadow: 0 4px 15px rgba(0, 0, 0, 0.2); }
        .filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 15px; align-items: center; }
        .filter-item label { display: block; margin-bottom: 5px; font-size: 0.9em; color: #ccc; }
        .filter-item input, .filter-item select { width: 100%; padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 4px; background-color: var(--input-bg); color: var(--text-color); font-size: 0.95rem; outline: none; transition: border-color 0.3s ease, box-shadow 0.3s ease; }
        .filter-item input::placeholder, .filter-item select { color: #aaa; }
        .filter-item input:focus, .filter-item select:focus { border-color: var(--secondary-color); box-shadow: 0 0 5px var(--accent-glow); }
        .filter-item input[type="number"]::-webkit-outer-spin-button,
        .filter-item input[type="number"]::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
        .filter-item input[type="number"] { -moz-appearance: textfield; }
        .filter-buttons { grid-column: 1 / -1; display: flex; justify-content: flex-end; gap: 10px; margin-top: 15px; }
        .filter-buttons button { padding: 10px 25px; background-color: var(--button-bg); color: #fff; border: none; border-radius: 4px; cursor: pointer; font-size: 1rem; font-weight: 500; transition: background-color 0.3s ease, transform 0.1s ease; box-shadow: 0 2px 5px rgba(0,0,0, 0.2); }
        .filter-buttons button:hover { background-color: var(--button-hover-bg); transform: translateY(-1px); }
        .filter-buttons button:active { transform: translateY(0px); }
        .filter-buttons button.clear-btn { background-color: #555; }
        .filter-buttons button.clear-btn:hover { background-color: #777; }
        .results-info { margin: 20px 0; font-size: 0.9em; color: #bbb; text-align: center; }
        .product-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 25px; }
        .product-card { background-color: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; overflow: hidden; display: flex; flex-direction: column; transition: transform 0.3s ease, box-shadow 0.3s ease; box-shadow: 0 5px 15px rgba(0, 0, 0, 0.3); }
        .product-card:hover { transform: translateY(-5px); box-shadow: 0 10px 25px rgba(0, 0, 0, 0.4), 0 0 10px var(--accent-glow); }
        .product-image { width: 100%; height: 160px; object-fit: cover; background-color: #333; border-bottom: 1px solid var(--border-color); display: block; }
        .product-content { padding: 15px; flex-grow: 1; display: flex; flex-direction: column; }
        .product-name { font-size: 1.1rem; font-weight: 600; color: #fff; margin-bottom: 8px; min-height: 44px; } /* Fixed height for name */
        .product-description { font-size: 0.85rem; margin-bottom: 12px; color: #ccc; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; text-overflow: ellipsis; min-height: 40px; } /* Fixed height for description */
        .product-tags { margin-bottom: 15px; line-height: 1.5; flex-grow: 1; min-height: 40px;}
        .product-tags .tag { display: inline-block; background-color: var(--primary-color); color: var(--link-color); padding: 2px 6px; border-radius: 3px; margin: 2px; font-size: 0.75rem; text-decoration: none; transition: background-color 0.2s ease; white-space: nowrap; }
        .product-tags .tag:hover { background-color: #2a4b7c; color: var(--link-hover-color); }
        .product-footer { margin-top: auto; display: flex; justify-content: space-between; align-items: center; padding-top: 10px; border-top: 1px solid var(--border-color); }
        .product-price { font-size: 1.2rem; font-weight: bold; color: var(--secondary-color); white-space: nowrap; }
        .product-store-link { padding: 7px 10px; background-color: var(--input-bg); color: var(--text-color); text-decoration: none; border-radius: 4px; font-size: 0.8rem; font-weight: 500; transition: background-color 0.3s ease; border: 1px solid #555; text-align: center; cursor: pointer; }
        .product-store-link:hover { background-color: #3a3a5a; }
        .pagination { text-align: center; margin-top: 30px; padding-top: 20px; border-top: 1px solid var(--border-color); }
        .pagination a, .pagination span { display: inline-block; padding: 8px 12px; margin: 0 3px; background-color: var(--primary-color); color: var(--text-color); text-decoration: none; border-radius: 4px; transition: background-color 0.3s ease; }
        .pagination a:hover { background-color: #2a4b7c; }
        .pagination span.current-page { background-color: var(--secondary-color); color: #fff; font-weight: bold; }
        .pagination span.disabled { background-color: #444; color: #888; cursor: default; }
        .no-results { text-align: center; padding: 40px; font-size: 1.1rem; color: #aaa; }
        footer { text-align: center; margin-top: 40px; padding-top: 20px; border-top: 1px solid var(--border-color); font-size: 0.85em; color: #888; }
        @media (max-width: 768px) { .filter-grid { grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); } .product-grid { grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); } }
        @media (max-width: 480px) { .product-grid { grid-template-columns: 1fr; } .filter-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
    <div class="container">
        <header>
            <h1>Enhanced Product Search</h1>
            <p>Filter, sort, and explore products efficiently.</p>
        </header>

        <section class="filter-section">
            <form id="filterForm" action="" method="GET">
                <div class="filter-grid">
                    <div class="filter-item" style="grid-column: span 2;">
                        <label for="search">Search Term</label>
                        <input type="search" id="search" name="search" placeholder="Keyword, name, tag..." value="<?= sanitize_output($searchTerm) ?>">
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
                        <input type="number" id="min_price" name="min_price" min="0" step="0.01" placeholder="e.g., 10" value="<?= sanitize_output($minPrice) ?>">
                    </div>
                    <div class="filter-item">
                        <label for="max_price">Max Price ($)</label>
                        <input type="number" id="max_price" name="max_price" min="0" step="0.01" placeholder="e.g., 100" value="<?= sanitize_output($maxPrice) ?>">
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
                    <input type="hidden" name="page" value="1">
                </div>
                <div class="filter-buttons">
                     <button type="button" class="clear-btn" onclick="window.location.href='?'">Clear Filters</button>
                     <button type="submit">Apply Filters</button>
                </div>
            </form>
        </section>

        <div class="results-info">
            Showing page <?= $currentPage ?> of <?= $totalPages ?> (<?= $totalResults ?> total products found).
        </div>

         <?php if (isset($errorMessage)): ?>
            <p class="no-results" style="color: var(--secondary-color);"><?= sanitize_output($errorMessage) ?></p>
         <?php endif; ?>

        <?php if (!empty($results)): ?>
            <div class="product-grid">
                <?php foreach ($results as $product): ?>
                    <div class="product-card">
                        <?php
                           $imagePath = !empty($product['image']) && filter_var($product['image'], FILTER_VALIDATE_URL) === false // Basic check if not URL
                                      ? sanitize_output($product['image']) // Assuming local placeholder filename
                                      : 'https://via.placeholder.com/300x160/162447/e0e0e0?text=No+Image'; // Placeholder if empty or external
                        ?>
                        <img src="<?= $imagePath ?>" alt="<?= sanitize_output($product['name']) ?>" class="product-image" loading="lazy" onerror="this.src='https://via.placeholder.com/300x160/162447/e0e0e0?text=Image+Error'; this.onerror=null;">
                        <div class="product-content">
                            <h2 class="product-name"><?= sanitize_output($product['name']) ?></h2>
                            <p class="product-description"><?= sanitize_output($product['description']) ?></p>
                            <div class="product-tags">
                                <?php
                                    $tags = !empty($product['tags']) ? explode(',', $product['tags']) : [];
                                    if (!empty($tags)):
                                        echo 'Tags: ';
                                        foreach ($tags as $tag):
                                            $trimmedTag = trim($tag);
                                            if(empty($trimmedTag)) continue;
                                            // Make tag clickable - searches for this tag
                                            $tagSearchLink = '?' . http_build_query(array_merge($_GET, ['search' => $trimmedTag, 'page' => 1]));
                                            ?>
                                            <a href="<?= sanitize_output($tagSearchLink) ?>" class="tag"><?= sanitize_output($trimmedTag) ?></a>
                                        <?php endforeach; ?>
                                     <?php else: ?>
                                         &nbsp; <?php endif; ?>
                            </div>
                             <div class="product-footer">
                                <span class="product-price">$<?= number_format($product['price'] ?? 0.0, 2) ?></span>
                                <?php
                                $searchUrl = getStoreSearchUrl($product['online_store'], $product['name']);
                                $storeLabel = ($product['online_store'] === 'Various Shopify Stores') ? 'Search Online' : 'Search on ' . sanitize_output($product['online_store']);
                                ?>
                                <button class="product-store-link"
                                        data-url="<?= sanitize_output($searchUrl) ?>"
                                        onclick="window.open(this.getAttribute('data-url'), '_blank');">
                                    <?= $storeLabel ?> &raquo;
                                </button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="pagination">
                <?php
                // Function to generate query string for pagination links
                function getPageLinkParams(array $currentParams, int $page): string {
                    $currentParams['page'] = $page;
                    return http_build_query($currentParams);
                }

                $queryParams = $_GET; // Get current URL parameters

                // Previous Button
                if ($currentPage > 1): ?>
                    <a href="?<?= getPageLinkParams($queryParams, $currentPage - 1) ?>">&laquo; Previous</a>
                <?php else: ?>
                    <span class="disabled">&laquo; Previous</span>
                <?php endif; ?>

                <?php
                // Page Number Links (Simplified: show a few pages around current)
                $range = 2; // Number of pages to show before and after current page
                for ($i = max(1, $currentPage - $range); $i <= min($totalPages, $currentPage + $range); $i++):
                    if ($i == $currentPage): ?>
                        <span class="current-page"><?= $i ?></span>
                    <?php else: ?>
                        <a href="?<?= getPageLinkParams($queryParams, $i) ?>"><?= $i ?></a>
                    <?php endif;
                endfor;
                ?>

                 <?php // Ellipsis if needed (end)
                 if ($currentPage + $range < $totalPages -1): ?>
                      <span>...</span>
                      <a href="?<?= getPageLinkParams($queryParams, $totalPages) ?>"><?= $totalPages ?></a>
                 <?php elseif ($currentPage + $range == $totalPages -1): ?>
                     <a href="?<?= getPageLinkParams($queryParams, $totalPages) ?>"><?= $totalPages ?></a>
                 <?php endif; ?>

                <?php if ($currentPage < $totalPages): ?>
                    <a href="?<?= getPageLinkParams($queryParams, $currentPage + 1) ?>">Next &raquo;</a>
                <?php else: ?>
                    <span class="disabled">Next &raquo;</span>
                <?php endif; ?>
            </div>

        <?php elseif (empty($errorMessage)): ?>
            <p class="no-results">No products found matching your criteria. Try adjusting the filters or search term.</p>
        <?php endif; ?>

        <footer>
            Product data sourced locally. Prices and availability may vary on external sites.
            <br>Current Time (Server): <?= date('Y-m-d H:i:s T') ?>
        </footer>
    </div>
     <script>
         // Optional: Clear price fields if only one is filled incorrectly for better UX
        const minPriceInput = document.getElementById('min_price');
        const maxPriceInput = document.getElementById('max_price');

        if(minPriceInput && maxPriceInput) {
            minPriceInput.addEventListener('change', () => {
                if (maxPriceInput.value !== '' && parseFloat(minPriceInput.value) > parseFloat(maxPriceInput.value)) {
                    maxPriceInput.value = ''; // Clear max if min is higher
                }
            });
            maxPriceInput.addEventListener('change', () => {
                if (minPriceInput.value !== '' && parseFloat(maxPriceInput.value) < parseFloat(minPriceInput.value)) {
                    minPriceInput.value = ''; // Clear min if max is lower
                }
            });
        }
     </script>
</body>
</html>