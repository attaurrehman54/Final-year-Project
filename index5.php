<?php
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}
$dbFile = 'products_catalog_v5.sqlite'; 
$jsonFile = 'sample.json';
$productsPerPage = 12;
$relatedProductsLimit = 5;
$adminAccessParameter = 'admin_mode'; 
$adInjectionInterval = 6; 
$adminUsername = 'admin';
$adminPasswordHash = password_hash('password123', PASSWORD_DEFAULT); 
function _t(string $text): string {
    static $translations = [ 
        'Login' => 'Login', 'Username' => 'Username', 'Password' => 'Password', 'Invalid credentials.' => 'Invalid credentials.', 'Logout' => 'Logout', 'Admin Login' => 'Admin Login', 'Advertisement' => 'Advertisement', 'Exit Admin' => 'Exit Admin', 'Search Term' => 'Search Term', 'Store' => 'Store', 'Min Price ($)' => 'Min Price ($)', 'Max Price ($)' => 'Max Price ($)', 'Sort By' => 'Sort By', 'Filter by Tags' => 'Filter by Tags', 'Apply Filters' => 'Apply Filters', 'Clear All' => 'Clear All', 'Product Discovery Engine' => 'Product Discovery Engine', 'Saved Filters' => 'Saved Filters', 'Save Current' => 'Save Current', 'No saved filters yet.' => 'No saved filters yet.', 'Product Filters' => 'Product Filters', 'Product name, description...' => 'Product name, description...', 'All Stores' => 'All Stores', 'Any' => 'Any', 'Price: Low to High' => 'Price: Low to High', 'Price: High to Low' => 'Price: High to Low', 'Name: A to Z' => 'Name: A to Z', 'Name: Z to A' => 'Name: Z to A', 'Did you mean:' => 'Did you mean:', ' or' => ' or', 'Loading...' => 'Loading...', 'No products found matching your criteria.' => 'No products found matching your criteria.', 'Error loading results. Please try again.' => 'Error loading results. Please try again.', 'Showing page {currentPage} of {totalPages} ({totalResults} total products found).' => 'Showing page {currentPage} of {totalPages} ({totalResults} total products found).', 'Prev' => 'Prev', 'Next' => 'Next', 'Related Products' => 'Related Products', 'Search Online' => 'Search Online', 'On %s' => 'On %s', 'Product Discovery Engine | Data sourced locally.' => 'Product Discovery Engine | Data sourced locally.', 'Are you sure you want to delete this ad?' => 'Are you sure you want to delete this ad?', 'Enter a name for this filter set:' => 'Enter a name for this filter set:', 'Delete saved filter "{searchName}"?' => 'Delete saved filter "{searchName}"?',
    ];
    return $translations[$text] ?? $text;
}
function getDbConnection(string $dbFile): PDO { 
    $isNewDb = !file_exists($dbFile);
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($isNewDb) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS products ( id INTEGER PRIMARY KEY, name TEXT NOT NULL, description TEXT, tags TEXT, image TEXT, price REAL, online_store TEXT, fake_rating REAL DEFAULT 0.0 )");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_name_lc ON products (LOWER(name))"); $pdo->exec("CREATE INDEX IF NOT EXISTS idx_store ON products (online_store)"); $pdo->exec("CREATE INDEX IF NOT EXISTS idx_price ON products (price)"); $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags_basic ON products (tags)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS ads ( id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, image_url TEXT NOT NULL, target_url TEXT NOT NULL, is_active INTEGER DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP )");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ads_active ON ads (is_active)");
        }
        try { $pdo->query("SELECT fake_rating FROM products LIMIT 1"); } catch (PDOException $e) { if (str_contains($e->getMessage(), 'no such column')) { try { $pdo->exec("ALTER TABLE products ADD COLUMN fake_rating REAL DEFAULT 0.0"); } catch (PDOException $alterError) {} } else { throw $e; } }
        $pdo->exec('PRAGMA journal_mode = WAL;'); return $pdo;
    } catch (PDOException $e) { die("DB Connection Error: " . $e->getMessage()); }
}
function importDataIfNeeded(PDO $pdo, string $jsonFile): void { 
     try { $checkStmt = $pdo->query("SELECT COUNT(*) FROM products"); $needsImport = ($checkStmt->fetchColumn() == 0); try { $pdo->query("SELECT fake_rating FROM products LIMIT 1"); } catch (PDOException $e) { if (str_contains($e->getMessage(), 'no such column')) { if (!isset($GLOBALS['isNewDb']) || !$GLOBALS['isNewDb']) { try { $pdo->exec("ALTER TABLE products ADD COLUMN fake_rating REAL DEFAULT 0.0"); } catch (PDOException $alterError) {} } $needsImport = true; } else { throw $e; } } if ($needsImport && file_exists($jsonFile)) { $jsonData = file_get_contents($jsonFile); $products = json_decode($jsonData, true); if (is_array($products)) { $pdo->beginTransaction(); $replaceSql = "REPLACE INTO products (id, name, description, tags, image, price, online_store, fake_rating) VALUES (:id, :name, :description, :tags, :image, :price, :online_store, :fake_rating)"; $stmt = $pdo->prepare($replaceSql); foreach ($products as $product) { $id = $product['id'] ?? null; if ($id === null) continue; $price = isset($product['price']) ? (float)str_replace(['$', ','], '', $product['price']) : 0.0; $tags = isset($product['tags']) && is_array($product['tags']) ? implode(',', array_map('trim', array_filter($product['tags']))) : ''; $fakeRating = round( ( ($id % 15) / 14.0 * 2.0 + ($price > 100 ? 1.5 : ($price > 50 ? 1.0 : 0.5)) + 1.5) , 1); $fakeRating = max(1.0, min(5.0, $fakeRating)); $stmt->bindValue(':id', $id, PDO::PARAM_INT); $stmt->bindValue(':name', $product['name'] ?? '', PDO::PARAM_STR); $stmt->bindValue(':description', $product['description'] ?? '', PDO::PARAM_STR); $stmt->bindValue(':tags', $tags, PDO::PARAM_STR); $stmt->bindValue(':image', $product['image'] ?? '', PDO::PARAM_STR); $stmt->bindValue(':price', $price, PDO::PARAM_STR); $stmt->bindValue(':online_store', $product['online_store'] ?? '', PDO::PARAM_STR); $stmt->bindValue(':fake_rating', $fakeRating, PDO::PARAM_STR); $stmt->execute(); } $pdo->commit(); } else { error_log("Error decoding JSON: " . $jsonFile); } } } catch (Exception $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log("Data Import/Migration Error: " . $e->getMessage()); }
}
function getStoreSearchUrl(string $storeName, string $productName): string { 
    $encodedProductName = urlencode($productName); switch ($storeName) { case 'Daraz.pk': return "https://www.daraz.pk/catalog/?q={$encodedProductName}&sort=priceasc"; case 'Temu': return "https://www.temu.com/search_result.html?search_key={$encodedProductName}&sort=p_asc"; case 'Various Shopify Stores': return "https://www.google.com/search?tbm=shop&q={$encodedProductName}"; default: return "https://www.google.com/search?q={$encodedProductName}+" . urlencode($storeName); }
}
function sanitize_output(?string $string): string {  return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8'); }
function getAllTags(PDO $pdo): array { 
     try { $stmt = $pdo->query("SELECT tags FROM products WHERE tags IS NOT NULL AND tags != ''"); $allTags = []; while ($tagString = $stmt->fetch(PDO::FETCH_COLUMN)) { if ($tagString) { $tags = explode(',', $tagString); foreach ($tags as $tag) { $trimmedTag = trim($tag); if (!empty($trimmedTag)) { $allTags[$trimmedTag] = true; } } } } if (!is_array($allTags)) { error_log("Warning: \$allTags was not an array before ksort in getAllTags."); $allTags = []; } ksort($allTags); return array_keys($allTags); } catch (PDOException $e) { error_log("Error fetching tags: " . $e->getMessage()); return []; }
}
function highlightTerm(?string $text, ?string $term): string {  if (empty($term) || empty($text)) { return $text ?? ''; } return preg_replace('/(' . preg_quote($term, '/') . ')/i', '<mark class="highlight">$1</mark>', $text); }
function levenshtein_distance(string $s1, string $s2): int { return function_exists('levenshtein') ? levenshtein($s1, $s2) : 999; }
function handleLoginLogout(): ?string { 
    global $adminUsername, $adminPasswordHash; $loginMessage = null; if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') { $username = $_POST['username'] ?? ''; $password = $_POST['password'] ?? ''; if ($username === $adminUsername && password_verify($password, $adminPasswordHash)) { $_SESSION['is_admin'] = true; header("Location: ?" . $GLOBALS['adminAccessParameter'] . "=true"); exit; } else { $loginMessage = _t('Invalid credentials.'); } } if (isset($_GET['action']) && $_GET['action'] === 'logout') { $_SESSION = []; if (ini_get("session.use_cookies")) { $params = session_get_cookie_params(); setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]); } session_destroy(); header("Location: ?"); exit; } return $loginMessage;
}
function handleAdminActions(PDO $pdo): array { 
    $message = ''; $error = false; if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_ad') { $adId = isset($_POST['ad_id']) && $_POST['ad_id'] !== '' ? filter_var($_POST['ad_id'], FILTER_VALIDATE_INT) : null; $title = trim($_POST['title'] ?? ''); $imageUrl = filter_var(trim($_POST['image_url'] ?? ''), FILTER_VALIDATE_URL); $targetUrl = filter_var(trim($_POST['target_url'] ?? ''), FILTER_VALIDATE_URL); $isActive = isset($_POST['is_active']) ? 1 : 0; if (empty($title) || $imageUrl === false || $targetUrl === false) { $message = 'Error: Title, valid Image URL, and valid Target URL are required.'; $error = true; } else { try { if ($adId) { $sql = "UPDATE ads SET title = :title, image_url = :image_url, target_url = :target_url, is_active = :is_active WHERE id = :id"; $stmt = $pdo->prepare($sql); $stmt->bindParam(':id', $adId, PDO::PARAM_INT); } else { $sql = "INSERT INTO ads (title, image_url, target_url, is_active) VALUES (:title, :image_url, :target_url, :is_active)"; $stmt = $pdo->prepare($sql); } $stmt->bindParam(':title', $title, PDO::PARAM_STR); $stmt->bindParam(':image_url', $imageUrl, PDO::PARAM_STR); $stmt->bindParam(':target_url', $targetUrl, PDO::PARAM_STR); $stmt->bindParam(':is_active', $isActive, PDO::PARAM_INT); $stmt->execute(); $message = $adId ? 'Ad updated successfully.' : 'Ad added successfully.'; } catch (PDOException $e) { $message = 'Database error saving ad: ' . $e->getMessage(); $error = true; } } } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_ad') { $adId = filter_var($_POST['ad_id'] ?? 0, FILTER_VALIDATE_INT); if ($adId > 0) { try { $stmt = $pdo->prepare("DELETE FROM ads WHERE id = :id"); $stmt->bindParam(':id', $adId, PDO::PARAM_INT); $stmt->execute(); $message = 'Ad deleted successfully.'; } catch (PDOException $e) { $message = 'Database error deleting ad: ' . $e->getMessage(); $error = true; } } else { $message = 'Invalid Ad ID for deletion.'; $error = true; } } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle_ad_status') { $adId = filter_var($_POST['ad_id'] ?? 0, FILTER_VALIDATE_INT); if ($adId > 0) { try { $fetchStmt = $pdo->prepare("SELECT is_active FROM ads WHERE id = :id"); $fetchStmt->bindParam(':id', $adId, PDO::PARAM_INT); $fetchStmt->execute(); $currentStatus = $fetchStmt->fetchColumn(); if ($currentStatus !== false) { $newStatus = $currentStatus == 1 ? 0 : 1; $updateStmt = $pdo->prepare("UPDATE ads SET is_active = :status WHERE id = :id"); $updateStmt->bindParam(':status', $newStatus, PDO::PARAM_INT); $updateStmt->bindParam(':id', $adId, PDO::PARAM_INT); $updateStmt->execute(); $message = 'Ad status updated successfully.'; } else { $message = 'Ad not found.'; $error = true; } } catch (PDOException $e) { $message = 'Database error updating ad status: ' . $e->getMessage(); $error = true; } } else { $message = 'Invalid Ad ID for toggling status.'; $error = true; } } $ads = []; try { $ads = $pdo->query("SELECT * FROM ads ORDER BY created_at DESC")->fetchAll(); } catch (PDOException $e) { $message = ($message ? $message . ' ' : '') . 'Error fetching ads: ' . $e->getMessage(); $error = true; } return ['message' => $message, 'error' => $error, 'ads' => $ads];
}
$action = $_REQUEST['action'] ?? null;
$loginMessage = handleLoginLogout(); 
$isAdminLoggedIn = isset($_SESSION['is_admin']) && $_SESSION['is_admin'] === true;
$showAdminArea = $isAdminLoggedIn && isset($_GET[$adminAccessParameter]) && $_GET[$adminAccessParameter] === 'true'; 
$isAjax = isset($_REQUEST['ajax']) && $_REQUEST['ajax'] == '1';
$pdo = getDbConnection($dbFile);
importDataIfNeeded($pdo, $jsonFile);
$adminData = ['message' => $loginMessage ?? '', 'error' => !empty($loginMessage), 'ads' => []]; 
if ($showAdminArea) {
    $adminData = handleAdminActions($pdo);
    if (empty($adminData['message']) && !empty($loginMessage)) { $adminData['message'] = $loginMessage; $adminData['error'] = true; }
}
if ($isAjax && $action === 'autocomplete') { 
    header('Content-Type: application/json'); $query = isset($_GET['query']) ? trim($_GET['query']) : ''; $suggestions = []; if (strlen($query) >= 2) { $sql = "SELECT name FROM products WHERE LOWER(name) LIKE :query LIMIT 10"; $stmt = $pdo->prepare($sql); $stmt->bindValue(':query', strtolower($query) . '%', PDO::PARAM_STR); $stmt->execute(); $suggestions = $stmt->fetchAll(PDO::FETCH_COLUMN); } echo json_encode($suggestions); exit;
}
$params = $_GET;
$searchTerm = isset($params['search']) ? trim($params['search']) : '';
$filterStore = isset($params['store']) ? $params['store'] : '';
$filterTags = isset($params['tags']) && is_array($params['tags']) ? array_filter(array_map('trim', $params['tags'])) : [];
$minPrice = isset($params['min_price']) && $params['min_price'] !== '' ? filter_var($params['min_price'], FILTER_VALIDATE_FLOAT) : null;
$maxPrice = isset($params['max_price']) && $params['max_price'] !== '' ? filter_var($params['max_price'], FILTER_VALIDATE_FLOAT) : null;
$sortOrder = isset($params['sort']) ? $params['sort'] : 'price_asc';
$currentPage = isset($params['page']) && filter_var($params['page'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ? (int)$params['page'] : 1;
$results = []; $totalResults = 0; $totalPages = 1; $relatedProducts = []; $didYouMeanSuggestions = []; $errorMessage = ''; $activeAds = [];
if (!$showAdminArea) { 
    $baseSql = "FROM products WHERE 1=1"; $queryParams = []; $whereClauses = [];
    if (!empty($searchTerm)) { $whereClauses[] = "(LOWER(name) LIKE :search OR LOWER(description) LIKE :search)"; $queryParams[':search'] = '%' . strtolower($searchTerm) . '%'; }
    if (!empty($filterStore)) { $whereClauses[] = "online_store = :store"; $queryParams[':store'] = $filterStore; }
    if ($minPrice !== null && $minPrice !== false) { $whereClauses[] = "price >= :min_price"; $queryParams[':min_price'] = $minPrice; }
    if ($maxPrice !== null && $maxPrice !== false) { $whereClauses[] = "price <= :max_price"; $queryParams[':max_price'] = $maxPrice; }
    if (!empty($filterTags)) { $tagConditions = []; foreach ($filterTags as $index => $tag) { $placeholder = ':tag' . $index; $tagConditions[] = "(tags = $placeholder OR tags LIKE ($placeholder || ',%') OR tags LIKE ('%,' || $placeholder || ',%') OR tags LIKE ('%,' || $placeholder))"; $queryParams[$placeholder] = $tag; } if(!empty($tagConditions)) $whereClauses[] = "(" . implode(' AND ', $tagConditions) . ")"; }
    $whereSql = !empty($whereClauses) ? " AND " . implode(" AND ", $whereClauses) : "";
    $countSql = "SELECT COUNT(*) " . $baseSql . $whereSql;
    try { $countStmt = $pdo->prepare($countSql); $countStmt->execute($queryParams); $totalResults = (int)$countStmt->fetchColumn(); if ($totalResults === 0 && !empty($searchTerm)) { if (function_exists('levenshtein')) { $potentialSql = "SELECT name FROM products WHERE SUBSTR(LOWER(name), 1, 1) = :first_letter LIMIT 200"; $potentialStmt = $pdo->prepare($potentialSql); $potentialStmt->bindValue(':first_letter', strtolower(substr($searchTerm, 0, 1)), PDO::PARAM_STR); $potentialStmt->execute(); $potentialNames = $potentialStmt->fetchAll(PDO::FETCH_COLUMN); $threshold = 3; $closestMatches = []; foreach ($potentialNames as $name) { $distance = levenshtein(strtolower($searchTerm), strtolower($name)); if ($distance > 0 && $distance <= $threshold) { $closestMatches[$name] = $distance; } } asort($closestMatches); $didYouMeanSuggestions = array_slice(array_keys($closestMatches), 0, 3); } } } catch (PDOException $e) { $totalResults = 0; $errorMessage = "Error counting results: " . $e->getMessage(); error_log($errorMessage); }
    $totalPages = $totalResults > 0 ? ceil($totalResults / $productsPerPage) : 1;
    $currentPage = max(1, min($currentPage, $totalPages)); $offset = ($currentPage - 1) * $productsPerPage;
    $orderBy = match ($sortOrder) { 'price_desc' => "ORDER BY price DESC", 'name_asc' => "ORDER BY LOWER(name) ASC", 'name_desc' => "ORDER BY LOWER(name) DESC", default => "ORDER BY price ASC", };
    $selectSql = "SELECT * " . $baseSql . $whereSql . " " . $orderBy . " LIMIT :limit OFFSET :offset";
    $queryParams[':limit'] = $productsPerPage; $queryParams[':offset'] = $offset;
    try { $stmt = $pdo->prepare($selectSql); foreach ($queryParams as $key => &$val) { $type = (strpos($key, 'limit') !== false || strpos($key, 'offset') !== false) ? PDO::PARAM_INT : PDO::PARAM_STR; if (strpos($key, 'price') !== false) $type = PDO::PARAM_STR; $stmt->bindParam($key, $val, $type); } unset($val); $stmt->execute(); $results = $stmt->fetchAll(); } catch (PDOException $e) { $results = []; $errorMessage = "Error fetching results: " . $e->getMessage(); error_log($errorMessage); }
    if (!empty($results)) {  $currentResultTags = []; $currentResultIds = []; foreach (array_slice($results, 0, 3) as $res) { $currentResultIds[] = $res['id']; if (!empty($res['tags'])) { $tags = explode(',', $res['tags']); foreach ($tags as $tag) $currentResultTags[trim($tag)] = true; } } $currentResultTags = array_keys(array_filter($currentResultTags)); if (!empty($currentResultTags)) { $relatedSql = "SELECT * FROM products WHERE id NOT IN (" . implode(',', array_fill(0, count($currentResultIds), '?')) . ") AND ("; $relatedParams = $currentResultIds; $tagConditions = []; foreach ($currentResultTags as $index => $tag) { $placeholder = ':related_tag' . $index; $tagConditions[] = "(tags = $placeholder OR tags LIKE ($placeholder || ',%') OR tags LIKE ('%,' || $placeholder || ',%') OR tags LIKE ('%,' || $placeholder))"; $relatedParams[$placeholder] = $tag; } $relatedSql .= implode(' OR ', $tagConditions) . ") ORDER BY RANDOM() LIMIT :limit"; $relatedParams[':limit'] = $relatedProductsLimit; try { $relatedStmt = $pdo->prepare($relatedSql); $paramIndex = 1; foreach ($relatedParams as $key => &$val) { $type = is_int($val) ? PDO::PARAM_INT : (strpos($key, 'limit') !== false ? PDO::PARAM_INT : PDO::PARAM_STR); $bindKey = is_int($key) ? $paramIndex++ : $key; $relatedStmt->bindParam($bindKey, $val, $type); } unset($val); $relatedStmt->execute(); $relatedProducts = $relatedStmt->fetchAll(); } catch (PDOException $e) { error_log("Error fetching related products: " . $e->getMessage()); $relatedProducts = []; } } }
    try {
        $adStmt = $pdo->query("SELECT * FROM ads WHERE is_active = 1 ORDER BY RANDOM()"); 
        $activeAds = $adStmt->fetchAll();
    } catch (PDOException $e) { error_log("Error fetching ads: " . $e->getMessage()); $activeAds = []; }
} 
function renderStarRating(float $rating): string { 
    $fullStars = floor($rating); $halfStar = ($rating - $fullStars) >= 0.5; $emptyStars = 5 - $fullStars - ($halfStar ? 1 : 0); $html = '<span class="star-rating" aria-label="Rating: '.number_format($rating,1).' out of 5 stars">'; $html .= str_repeat('<span class="star full" aria-hidden="true">&#9733;</span>', $fullStars); if ($halfStar) $html .= '<span class="star half" aria-hidden="true">&#9733;</span>'; $html .= str_repeat('<span class="star empty" aria-hidden="true">&#9734;</span>', $emptyStars); $html .= '</span> <span class="rating-value">('.number_format($rating,1).')</span>'; return $html;
}
function renderAdCard(array $ad): string {
    ob_start(); ?>
    <div class="product-card ad-card"> 
        <a href="<?= sanitize_output($ad['target_url'] ?? '#') ?>" target="_blank" rel="noopener sponsored" class="ad-card-link">
             <img src="<?= sanitize_output($ad['image_url'] ?? '') ?>" alt="<?= sanitize_output($ad['title'] ?? 'Advertisement') ?>" class="product-image ad-image" loading="lazy" onerror="this.src='https://via.placeholder.com/300x160/cccccc/999999?text=Ad+Error'; this.onerror=null;">
             <div class="product-content ad-content">
                 <span class="ad-label"><?= _t('Advertisement') ?></span>
                 <h3 class="ad-title-card"><?= sanitize_output($ad['title'] ?? '') ?></h3>
             </div>
        </a>
    </div>
    <?php return ob_get_clean();
}
function renderProductGrid(array $results, string $searchTerm, array $activeAds): string {
    global $adInjectionInterval;
    ob_start();
    $adIndex = 0;
    $productCount = 0;
    if (!empty($results) || !empty($activeAds)): ?>
        <div id="product-grid-items" class="product-grid grid-view"> 
            <?php foreach ($results as $index => $product):
                $productCount++;
            ?>
                <div class="product-card">
                     <?php $imagePath = !empty($product['image']) && filter_var($product['image'], FILTER_VALIDATE_URL) === false ? sanitize_output($product['image']) : 'https://via.placeholder.com/300x160/1f4068/e0e0e0?text=No+Image'; ?>
                     <img src="<?= $imagePath ?>" alt="<?= sanitize_output($product['name']) ?>" class="product-image" loading="lazy" onerror="this.src='https://via.placeholder.com/300x160/1f4068/e0e0e0?text=Img+Error'; this.onerror=null;">
                     <div class="product-content">
                         <h2 class="product-name" data-original="<?= sanitize_output($product['name']) ?>"> <?= highlightTerm(sanitize_output($product['name']), $searchTerm) ?> </h2>
                         <div class="product-rating" title="<?= number_format($product['fake_rating'] ?? 0.0, 1) ?> / 5.0 Stars"> <?= renderStarRating($product['fake_rating'] ?? 0.0) ?> </div>
                         <p class="product-description" data-original="<?= sanitize_output($product['description']) ?>"> <?= highlightTerm(sanitize_output($product['description']), $searchTerm) ?> </p>
                         <div class="product-tags"> <?php $tags = !empty($product['tags']) ? explode(',', $product['tags']) : []; if (!empty($tags)): echo '<span class="tags-label">Tags:</span> '; foreach ($tags as $tag): $trimmedTag = trim($tag); if(empty($trimmedTag)) continue; ?> <span class="tag"><?= sanitize_output($trimmedTag) ?></span> <?php endforeach; endif; ?> </div>
                         <div class="product-footer"> <span class="product-price">Rs.<?= number_format($product['price'] ?? 0.0, 2) ?></span> <?php $searchUrl = getStoreSearchUrl($product['online_store'], $product['name']); $storeLabel = ($product['online_store'] === 'Various Shopify Stores') ? _t('Search Online') : sprintf(_t('On %s'), sanitize_output($product['online_store'])); ?> <button class="product-store-link" data-url="<?= sanitize_output($searchUrl) ?>" onclick="window.open(this.getAttribute('data-url'), '_blank');"> <?= $storeLabel ?> &raquo; </button> </div>
                     </div>
                 </div>
                <?php
                if (!empty($activeAds) && ($productCount % $adInjectionInterval === 0)) {
                    if ($adIndex >= count($activeAds)) { $adIndex = 0; } 
                    echo renderAdCard($activeAds[$adIndex]);
                    $adIndex++;
                }
            endforeach; ?>
        </div>
    <?php elseif (empty($GLOBALS['didYouMeanSuggestions'])): 
        <p class="no-results"><?= _t('No products found matching your criteria.') ?></p>
    <?php endif;
    return ob_get_clean();
}
function renderPagination(int $currentPage, int $totalPages, array $currentParams): string { 
     ob_start(); ?> <nav class="pagination" aria-label="Product pagination"> <?php if ($totalPages <= 1) return ''; function getPageLinkQuery(array $params, int $page): string { $params['page'] = $page; unset($params['ajax']); unset($params['action']); unset($params[$GLOBALS['adminAccessParameter']]); return http_build_query($params); } $queryStringPrev = $currentPage > 1 ? getPageLinkQuery($currentParams, $currentPage - 1) : '#'; $queryStringNext = $currentPage < $totalPages ? getPageLinkQuery($currentParams, $currentPage + 1) : '#'; ?> <a href="?<?= $queryStringPrev ?>" class="page-link prev <?= $currentPage <= 1 ? 'disabled' : '' ?>" data-page="<?= $currentPage - 1 ?>" aria-disabled="<?= $currentPage <= 1 ? 'true' : 'false' ?>">&laquo; <?= _t('Prev') ?></a> <?php $range = 1; $start = max(1, $currentPage - $range); $end = min($totalPages, $currentPage + $range); if ($start > 1) echo '<a href="?'.getPageLinkQuery($currentParams, 1).'" class="page-link" data-page="1">1</a>'; if ($start > 2) echo '<span class="page-link disabled">...</span>'; for ($i = $start; $i <= $end; $i++): $isCurrent = ($i == $currentPage); $queryStringPage = getPageLinkQuery($currentParams, $i); ?> <a href="?<?= $queryStringPage ?>" class="page-link <?= $isCurrent ? 'current-page' : '' ?>" data-page="<?= $i ?>" <?= $isCurrent ? 'aria-current="page"' : '' ?>><?= $i ?></a> <?php endfor; if ($end < $totalPages - 1) echo '<span class="page-link disabled">...</span>'; if ($end < $totalPages) echo '<a href="?'.getPageLinkQuery($currentParams, $totalPages).'" class="page-link" data-page="'.$totalPages.'">'.$totalPages.'</a>'; ?> <a href="?<?= $queryStringNext ?>" class="page-link next <?= $currentPage >= $totalPages ? 'disabled' : '' ?>" data-page="<?= $currentPage + 1 ?>" aria-disabled="<?= $currentPage >= $totalPages ? 'true' : 'false' ?>"><?= _t('Next') ?> &raquo;</a> </nav> <?php return ob_get_clean();
}
function renderRelatedProducts(array $relatedProducts): string { 
     if (empty($relatedProducts)) return ''; ob_start(); ?> <section class="related-products-section"> <h2><?= _t('Related Products') ?></h2> <div class="related-products-grid"> <?php foreach($relatedProducts as $product): ?> <div class="related-product-card"> <a href="?search=<?= urlencode($product['name']) ?>" class="related-link" title="<?= sanitize_output($product['name']) ?>"> <?php $imagePath = !empty($product['image']) && filter_var($product['image'], FILTER_VALIDATE_URL) === false ? sanitize_output($product['image']) : 'https://via.placeholder.com/150x100/1f4068/e0e0e0?text=No+Image'; ?> <img src="<?= $imagePath ?>" alt="" class="related-image" loading="lazy" onerror="this.src='https://via.placeholder.com/150x100/1f4068/e0e0e0?text=Img+Error'; this.onerror=null;"> <span class="related-name"><?= sanitize_output($product['name']) ?></span> <span class="related-price">Rs.<?= number_format($product['price'] ?? 0.0, 2) ?></span> </a> </div> <?php endforeach; ?> </div> </section> <?php return ob_get_clean();
}
function renderAdminArea(array $adminData): string { 
    $message = $adminData['message']; $error = $adminData['error']; $ads = $adminData['ads']; ob_start(); ?> <section id="admin-area" class="admin-section"> <div class="admin-header"><h2>Admin: Manage Ads</h2> <a href="?action=logout" class="logout-btn" title="Logout Admin"><?= _t('Logout') ?> &times;</a> </div> <?php if ($message): ?> <div class="admin-message <?= $error ? 'error' : 'success' ?>"><?= sanitize_output($message) ?></div> <?php endif; ?> <div class="admin-form-container"> <h3>Add/Edit Ad</h3> <form method="POST" action="?<?= $GLOBALS['adminAccessParameter'] ?>=true"> <input type="hidden" name="action" value="save_ad"> <input type="hidden" id="edit-ad-id" name="ad_id" value=""> <div class="form-group"> <label for="ad-title">Title:</label> <input type="text" id="ad-title" name="title" required> </div> <div class="form-group"> <label for="ad-image-url">Image URL:</label> <input type="url" id="ad-image-url" name="image_url" required placeholder="https://..."> </div> <div class="form-group"> <label for="ad-target-url">Target URL (Link):</label> <input type="url" id="ad-target-url" name="target_url" required placeholder="https://..."> </div> <div class="form-group checkbox-group"> <input type="checkbox" id="ad-is-active" name="is_active" value="1" checked> <label for="ad-is-active">Active?</label> </div> <div class="form-actions"> <button type="submit" id="save-ad-btn" class="admin-button primary">Save Ad</button> <button type="button" id="cancel-edit-btn" class="admin-button secondary" style="display: none;">Cancel Edit</button> </div> </form> </div> <div class="admin-list-container"> <h3>Existing Ads</h3> <?php if (empty($ads)): ?> <p>No ads created yet.</p> <?php else: ?> <div class="table-wrapper"><table> <thead> <tr> <th>Preview</th> <th>Title</th> <th>Status</th> <th>Actions</th> </tr> </thead> <tbody> <?php foreach ($ads as $ad): ?> <tr data-ad-id="<?= $ad['id'] ?>" data-title="<?= sanitize_output($ad['title']) ?>" data-image="<?= sanitize_output($ad['image_url']) ?>" data-target="<?= sanitize_output($ad['target_url']) ?>" data-active="<?= $ad['is_active'] ?>"> <td data-label="Preview"><img src="<?= sanitize_output($ad['image_url']) ?>" alt="Preview" class="ad-preview-img"></td> <td data-label="Title"><?= sanitize_output($ad['title']) ?></td> <td data-label="Status"> <form method="POST" action="?<?= $GLOBALS['adminAccessParameter'] ?>=true" style="display: inline;"> <input type="hidden" name="action" value="toggle_ad_status"> <input type="hidden" name="ad_id" value="<?= $ad['id'] ?>"> <button type="submit" class="status-toggle-btn <?= $ad['is_active'] ? 'active' : 'inactive' ?>" title="Click to toggle status"> <?= $ad['is_active'] ? 'Active' : 'Inactive' ?> </button> </form> </td> <td data-label="Actions" class="action-buttons"> <button type="button" class="edit-ad-btn admin-button secondary small">Edit</button> <form method="POST" action="?<?= $GLOBALS['adminAccessParameter'] ?>=true" style="display: inline;" onsubmit="return confirm('<?= _t('Are you sure you want to delete this ad?') ?>');"> <input type="hidden" name="action" value="delete_ad"> <input type="hidden" name="ad_id" value="<?= $ad['id'] ?>"> <button type="submit" class="delete-ad-btn admin-button danger small">Delete</button> </form> </td> </tr> <?php endforeach; ?> </tbody> </table></div> <?php endif; ?> </div> </section> <?php return ob_get_clean();
}
if ($isAjax && !$showAdminArea && $action !== 'autocomplete') { 
    header('Content-Type: application/json');
    echo json_encode([
        'html_grid' => renderProductGrid($results, $searchTerm, $activeAds), 
        'html_pagination' => renderPagination($currentPage, $totalPages, $params),
        'html_related' => renderRelatedProducts($relatedProducts),
        'total_results' => $totalResults,
        'current_page' => $currentPage,
        'total_pages' => $totalPages,
        'did_you_mean' => $didYouMeanSuggestions
    ]);
    exit;
}
$availableTags = getAllTags($pdo);
$allStores = $pdo->query("SELECT DISTINCT online_store FROM products WHERE online_store != '' ORDER BY online_store")->fetchAll(PDO::FETCH_COLUMN);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= _t('Advanced Product Discovery') ?></title>
    <style>
        :root {  --star-color: #ffc107; --danger-color: #dc3545; --success-color: #28a745; --warning-color: #ffc107;}
        body {  transition: background-color 0.3s ease, color 0.3s ease; }
        .ad-card { border: 1px solid var(--border-color); background-color: var(--primary-color); position: relative; overflow: hidden;}
        .ad-card::before { content: '<?= _t('Ad') ?>'; position: absolute; top: 5px; right: 5px; background: rgba(0,0,0,0.5); color: white; padding: 1px 5px; font-size: 0.65rem; border-radius: 3px; z-index: 1; }
        .ad-card:hover { transform: none; box-shadow: 0 3px 8px rgba(0, 0, 0, 0.06); }
        body.dark-theme .ad-card:hover { box-shadow: 0 3px 8px rgba(0, 0, 0, 0.15); }
        .ad-card .ad-card-link { display: block; text-decoration: none; color: inherit; height: 100%; display: flex; flex-direction: column; }
        .ad-card .ad-image { border-bottom: 1px solid var(--border-color); }
        .ad-card .ad-content { padding: 10px 12px; text-align: center; flex-grow: 1; display: flex; flex-direction: column; justify-content: center; }
        .ad-card .ad-label { display: none;  }
        .ad-card .ad-title-card { font-size: 0.95em; font-weight: 600; margin: 0; }
        .login-modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.6); backdrop-filter: blur(3px); }
        .login-modal-content { background-color: var(--card-bg); margin: 10% auto; padding: 25px 30px; border: 1px solid var(--border-color); width: 90%; max-width: 400px; border-radius: 8px; position: relative; box-shadow: 0 5px 15px rgba(0,0,0,0.2); }
        .login-modal h2 { margin-top: 0; margin-bottom: 20px; color: var(--secondary-color); text-align: center; }
        .login-modal .close-btn { color: #aaa; position: absolute; top: 10px; right: 15px; font-size: 28px; font-weight: bold; line-height: 1; cursor: pointer; transition: color 0.2s ease; }
        .login-modal .close-btn:hover, .login-modal .close-btn:focus { color: var(--text-color); text-decoration: none; }
        .login-modal .form-group { margin-bottom: 15px; }
        .login-modal label { display: block; margin-bottom: 5px; font-weight: 500; }
        .login-modal input[type="text"], .login-modal input[type="password"] { width: 100%; padding: 10px; border: 1px solid var(--input-border); border-radius: 4px; background: var(--input-bg); color: var(--text-color); }
        .login-modal button[type="submit"] { width: 100%; padding: 12px; background-color: var(--button-bg); color: white; border: none; border-radius: 4px; font-size: 1rem; font-weight: 500; cursor: pointer; transition: background-color 0.2s ease; }
        .login-modal button[type="submit"]:hover { background-color: var(--button-hover-bg); }
        .login-modal .login-message { margin-top: 15px; text-align: center; color: var(--danger-color); font-size: 0.9em; }
        .admin-section { display: none; background-color: var(--bg-color); border: 1px solid var(--border-color); padding: clamp(15px, 3vw, 30px); margin-top: 30px; border-radius: 8px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
        body.dark-theme .admin-section { box-shadow: 0 4px 15px rgba(0,0,0,0.3); }
        .admin-section.visible { display: block; }
        .admin-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 1px solid var(--border-color); }
        .admin-header h2 { color: var(--secondary-color); margin: 0; font-size: 1.5rem; }
        .admin-header .logout-btn { padding: 6px 12px; background: var(--danger-color); color: white; border-radius: 5px; text-decoration: none; font-size: 0.9em; transition: background-color 0.2s; }
        .admin-header .logout-btn:hover { background-color: #c82333; }
        .admin-message { padding: 12px 15px; margin-bottom: 20px; border-radius: 4px; font-size: 0.95em; }
        .admin-message.success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; } body.dark-theme .admin-message.success { background-color: #155724; color: #d4edda; border-color: #28a745; }
        .admin-message.error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; } body.dark-theme .admin-message.error { background-color: #721c24; color: #f8d7da; border-color: #dc3545; }
        .admin-form-container, .admin-list-container { margin-bottom: 25px; background: var(--card-bg); padding: 20px; border-radius: 6px; border: 1px solid var(--border-color); }
        .admin-form-container h3, .admin-list-container h3 { margin-top: 0; margin-bottom: 15px; font-size: 1.2rem; color: var(--text-color); border-bottom: 1px solid var(--primary-color); padding-bottom: 8px; }
        .admin-form-container .form-group { margin-bottom: 15px; }
        .admin-form-container label { display: block; margin-bottom: 6px; font-weight: 500; font-size: 0.9em; }
        .admin-form-container input[type="text"], .admin-form-container input[type="url"] { width: 100%; padding: 10px; border: 1px solid var(--input-border); border-radius: 4px; background: var(--input-bg); color: var(--text-color); font-size: 0.95rem; }
        .admin-form-container .checkbox-group { display: flex; align-items: center; gap: 8px; margin-top: 10px;}
        .admin-form-container .checkbox-group input { width: auto; height: 16px; width: 16px; accent-color: var(--secondary-color);}
        .admin-form-container .checkbox-group label { margin-bottom: 0; font-weight: normal; }
        .admin-form-container .form-actions { margin-top: 20px; display: flex; gap: 10px; }
        .admin-button { padding: 9px 18px; border: none; border-radius: 4px; cursor: pointer; font-size: 0.9rem; font-weight: 500; transition: background-color 0.2s ease, transform 0.1s ease; }
        .admin-button.primary { background-color: var(--button-bg); color: white; } .admin-button.primary:hover { background-color: var(--button-hover-bg); }
        .admin-button.secondary { background-color: #6c757d; color: white; } .admin-button.secondary:hover { background-color: #5a6268; }
        .admin-button.danger { background-color: var(--danger-color); color: white; } .admin-button.danger:hover { background-color: #c82333; }
        .admin-button.small { padding: 5px 10px; font-size: 0.8rem; }
        .admin-list-container .table-wrapper { overflow-x: auto; } 
        .admin-list-container table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .admin-list-container th, .admin-list-container td { text-align: left; padding: 10px 12px; border-bottom: 1px solid var(--border-color); font-size: 0.9em; vertical-align: middle; }
        .admin-list-container th { font-weight: 600; background-color: var(--primary-color); }
        .admin-list-container tr:hover { background-color: var(--primary-color); }
        .ad-preview-img { max-width: 70px; height: auto; vertical-align: middle; border-radius: 3px; background: var(--primary-color); }
        .admin-list-container .action-buttons button, .admin-list-container .status-toggle-btn { font-size: 0.85em; padding: 5px 9px; margin-right: 5px; cursor: pointer; border-radius: 3px; }
        .admin-list-container .status-toggle-btn { border: 1px solid; }
        .admin-list-container .status-toggle-btn.active { background-color: var(--success-color); color: white; border-color: var(--success-color);}
        .admin-list-container .status-toggle-btn.inactive { background-color: #6c757d; color: white; border-color: #6c757d;}
        .admin-list-container .edit-ad-btn { background-color: var(--secondary-color-light); color: white; border: none; } body.dark-theme .admin-list-container .edit-ad-btn { background-color: var(--secondary-color-dark); }
        .admin-list-container .delete-ad-btn { background-color: var(--danger-color); color: white; border: none; }
         :root {
            --font-main: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, Cantarell, 'Open Sans', 'Helvetica Neue', sans-serif;
            --bg-color-light: #f8f9fa; --card-bg-light: #ffffff; --text-color-light: #212529;
            --primary-color-light: #e9ecef; --secondary-color-light: #007bff; --accent-glow-light: rgba(0, 123, 255, 0.2);
            --border-color-light: #dee2e6; --input-bg-light: #fff; --input-border-light: #ced4da;
            --button-bg-light: var(--secondary-color-light); --button-hover-bg-light: #0056b3;
            --link-color-light: #0056b3; --link-hover-color-light: #003d80; --highlight-bg-light: #ffe082; --highlight-text-light: #333;
            --bg-color-dark: #1a1d24; --card-bg-dark: #23272f; --text-color-dark: #e4e7eb;
            --primary-color-dark: #2c313a; --secondary-color-dark: #4dabf7; --accent-glow-dark: rgba(77, 171, 247, 0.3);
            --border-color-dark: #495057; --input-bg-dark: #343a40; --input-border-dark: #495057;
            --button-bg-dark: var(--secondary-color-dark); --button-hover-bg-dark: #1c7ed6;
            --link-color-dark: #74c0fc; --link-hover-color-dark: #a5d8ff; --highlight-bg-dark: #ffe066; --highlight-text-dark: #111;
             --star-color: #ffc107; --danger-color: #dc3545; --success-color: #28a745; --warning-color: #ffc107;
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
        html { scroll-behavior: smooth; font-size: 16px; } 
        body { font-family: var(--font-main); background-color: var(--bg-color); color: var(--text-color); line-height: 1.6; transition: background-color 0.3s ease, color 0.3s ease; }
        .container { max-width: 1600px; margin: 20px auto; padding: clamp(15px, 3vw, 30px); }
        header { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 15px; margin-bottom: 30px; padding-bottom: 15px; border-bottom: 1px solid var(--border-color); }
        header h1 { color: var(--secondary-color); text-shadow: 0 0 8px var(--accent-glow); font-weight: 600; font-size: clamp(1.5rem, 4vw, 2rem); margin: 0; flex-grow: 1; }
        .header-controls { display: flex; gap: 10px; align-items: center; }
        .theme-toggle, .view-toggle button { background: none; border: 1px solid var(--border-color); color: var(--text-color); padding: 6px 10px; border-radius: 5px; cursor: pointer; transition: background-color 0.2s ease, border-color 0.2s ease; font-size: 1rem; } 
        .view-toggle button.active { background-color: var(--secondary-color); color: white; border-color: var(--secondary-color); }
        .theme-toggle:hover, .view-toggle button:hover:not(.active) { background-color: var(--primary-color); border-color: var(--secondary-color); }
        .filter-section { background-color: var(--card-bg); border: 1px solid var(--border-color); padding: clamp(15px, 2vw, 25px); border-radius: 8px; margin-bottom: 30px; box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05); }
        body.dark-theme .filter-section { box-shadow: 0 2px 10px rgba(0, 0, 0, 0.15); }
        .filter-grid, .tags-filter-grid { display: grid; gap: 15px 20px; }
        .filter-grid { grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); align-items: end; }
        .filter-item label { display: block; margin-bottom: 6px; font-size: 0.85em; font-weight: 500; color: var(--text-color); opacity: 0.9; }
        .filter-item input, .filter-item select { width: 100%; padding: 10px 12px; border: 1px solid var(--input-border); border-radius: 4px; background-color: var(--input-bg); color: var(--text-color); font-size: 0.9rem; outline: none; transition: border-color 0.2s ease, box-shadow 0.2s ease; }
        .filter-item input::placeholder { color: #999; } body.dark-theme .filter-item input::placeholder { color: #777; }
        .filter-item input:focus, .filter-item select:focus { border-color: var(--secondary-color); box-shadow: 0 0 0 3px var(--accent-glow); }
        .autocomplete-wrapper { position: relative; grid-column: 1 / -1; } 
        .autocomplete-suggestions { position: absolute; top: 100%; left: 0; right: 0; background: var(--card-bg); border: 1px solid var(--border-color); border-top: none; border-radius: 0 0 5px 5px; max-height: 200px; overflow-y: auto; z-index: 100; box-shadow: 0 4px 8px rgba(0,0,0,0.1); list-style: none; padding: 0; margin: 0; }
        .autocomplete-suggestions li { padding: 8px 12px; cursor: pointer; transition: background-color 0.1s ease; border-bottom: 1px solid var(--border-color);}
        .autocomplete-suggestions li:last-child { border-bottom: none; }
        .autocomplete-suggestions li:hover, .autocomplete-suggestions li.active { background-color: var(--primary-color); color: var(--link-color); }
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
        #saved-searches-list .delete-search-btn { color: #e43f5a; } 
        #saved-searches-list .delete-search-btn:hover { background: #e43f5a; color: white; }
        #did-you-mean-section { margin: 15px 0; text-align: center; font-size: 0.95em; color: var(--text-color); opacity: 0.9; min-height: 1.5em;  }
        #did-you-mean-section a { color: var(--link-color); text-decoration: underline; cursor: pointer; margin: 0 5px; font-weight: 500;}
        #did-you-mean-section a:hover { color: var(--link-hover-color); }
        .results-info { margin: 25px 0 20px; font-size: 0.9rem; color: var(--text-color); text-align: center; opacity: 0.8; }
        #results-container { position: relative; min-height: 300px; }
        .loading-overlay { position: absolute; inset: 0; background: rgba(0,0,0, 0.3); display: flex; justify-content: center; align-items: center; z-index: 10; backdrop-filter: blur(2px); opacity: 0; visibility: hidden; transition: opacity 0.3s ease, visibility 0.3s ease; border-radius: 8px;}
        .loading-overlay.visible { opacity: 1; visibility: visible; }
        .spinner { width: 36px; height: 36px; border: 4px solid var(--primary-color); border-top-color: var(--secondary-color); border-radius: 50%; animation: spin 1s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        .product-grid { display: grid; gap: clamp(15px, 2.5vw, 25px); }
        .product-grid.grid-view { grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); }
        .product-grid.list-view { grid-template-columns: 1fr; }
        .product-card { background-color: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; overflow: hidden; display: flex; flex-direction: column;  transition: transform 0.2s ease, box-shadow 0.2s ease; box-shadow: 0 3px 8px rgba(0, 0, 0, 0.06); }
        body.dark-theme .product-card { box-shadow: 0 3px 8px rgba(0, 0, 0, 0.15); }
        .product-card:hover { transform: translateY(-3px); box-shadow: 0 6px 15px rgba(0, 0, 0, 0.1); }
        body.dark-theme .product-card:hover { box-shadow: 0 6px 15px rgba(0, 0, 0, 0.25); }
        .product-image { display: block; background-color: var(--primary-color); border-bottom: 1px solid var(--border-color); aspect-ratio: 16 / 10; object-fit: cover; width: 100%; }
        .product-content { padding: 12px 15px; flex-grow: 1; display: flex; flex-direction: column; }
        .product-name { font-size: 1.05rem; font-weight: 600; color: var(--text-color); margin-bottom: 6px; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; text-overflow: ellipsis; min-height: 2.6em; }
        .product-rating { margin-bottom: 8px; font-size: 0.85em; display: flex; align-items: center; gap: 4px; }
        .star-rating { line-height: 1; display: inline-block; }
        .star-rating .star { color: var(--star-color); font-style: normal; font-size: 1.1em; }
        .star-rating .empty { color: var(--border-color); }
        .rating-value { font-size: 0.9em; opacity: 0.8; }
        .product-description { font-size: 0.85rem; margin-bottom: 10px; color: var(--text-color); opacity: 0.85; flex-grow: 1; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; text-overflow: ellipsis; min-height: 2.5em;}
        .product-tags { margin-bottom: 12px; line-height: 1.6; font-size: 0.8rem; }
        .tags-label { font-size: 0.9em; opacity: 0.7; margin-right: 4px; }
        .product-tags .tag { display: inline-block; background-color: var(--primary-color); color: var(--link-color); padding: 2px 7px; border-radius: 4px; margin: 2px; font-size: 0.7rem; text-decoration: none; white-space: nowrap; }
        .product-footer { margin-top: auto; display: flex; justify-content: space-between; align-items: center; padding-top: 10px; border-top: 1px solid var(--border-color); flex-wrap: wrap; gap: 8px;}
        .product-price { font-size: 1.15rem; font-weight: bold; color: var(--secondary-color); white-space: nowrap; }
        .product-store-link { padding: 6px 10px; background-color: var(--input-bg); color: var(--text-color); text-decoration: none; border-radius: 4px; font-size: 0.8rem; border: 1px solid var(--border-color); text-align: center; cursor: pointer; transition: background-color 0.2s, border-color 0.2s; }
        .product-store-link:hover { background-color: var(--primary-color); border-color: var(--secondary-color); }
        .list-view .product-card { flex-direction: row; align-items: flex-start; }
        .list-view .product-image { width: 100px; height: auto; aspect-ratio: 1 / 1; flex-shrink: 0; border-bottom: none; border-right: 1px solid var(--border-color); }
        .list-view .product-content { padding: 15px 20px; }
        .list-view .product-description { -webkit-line-clamp: 3; min-height: 3.8em; }
        mark.highlight { background-color: var(--highlight-bg); color: var(--highlight-text); padding: 0.1em 0; border-radius: 2px; font-weight: 600;}
        .pagination { text-align: center; margin-top: 35px; padding-top: 20px; border-top: 1px solid var(--border-color); }
        .pagination .page-link { display: inline-block; padding: 7px 12px; margin: 0 3px; background-color: var(--card-bg); color: var(--text-color); text-decoration: none; border-radius: 4px; transition: background-color 0.2s ease, color 0.2s ease; border: 1px solid var(--border-color); font-size: 0.9rem;}
        .pagination .page-link:hover:not(.disabled):not(.current-page) { background-color: var(--primary-color); border-color: var(--secondary-color); }
        .pagination .page-link.current-page { background-color: var(--secondary-color); color: white; border-color: var(--secondary-color); font-weight: bold; cursor: default; }
        .pagination .page-link.disabled { opacity: 0.5; cursor: default; pointer-events: none; }
        .related-products-section { margin-top: 40px; padding-top: 25px; border-top: 1px solid var(--border-color); }
        .related-products-section h2 { font-size: 1.2rem; }
        .related-products-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 15px; }
        .related-product-card { background: var(--card-bg); border-radius: 6px; overflow: hidden; border: 1px solid var(--border-color); transition: box-shadow 0.2s ease;}
        .related-product-card:hover { box-shadow: 0 4px 10px rgba(0,0,0,0.1); } body.dark-theme .related-product-card:hover { box-shadow: 0 4px 10px rgba(0,0,0,0.2); }
        .related-product-card .related-link { text-decoration: none; color: var(--text-color); display: block; }
        .related-product-card .related-image { display: block; width: 100%; height: 90px; object-fit: cover; background-color: var(--primary-color); }
        .related-product-card .related-name { font-size: 0.8rem; padding: 6px 8px 2px; display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-weight: 500; }
        .related-product-card .related-price { font-size: 0.85rem; padding: 0px 8px 6px; display: block; color: var(--secondary-color); font-weight: bold; }
        .no-results { text-align: center; padding: 40px 20px; font-size: 1.05rem; color: var(--text-color); opacity: 0.7; }
        footer { text-align: center; margin-top: 40px; padding: 25px 15px; border-top: 1px solid var(--border-color); font-size: 0.85em; color: var(--text-color); opacity: 0.7; }
        .visually-hidden { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0; }
        @media (max-width: 992px) { .filter-grid { grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); } }
        @media (max-width: 768px) {
             header { flex-direction: column; gap: 10px; align-items: stretch; text-align: center;}
             .header-controls { justify-content: center; }
            .list-view .product-card { flex-direction: column; }
            .list-view .product-image { width: 100%; height: 180px; aspect-ratio: unset; border-right: none; border-bottom: 1px solid var(--border-color); }
            .admin-list-container table, .admin-list-container thead, .admin-list-container tbody, .admin-list-container th, .admin-list-container td, .admin-list-container tr { display: block; }
            .admin-list-container thead tr { position: absolute; top: -9999px; left: -9999px; }
            .admin-list-container tr { border: 1px solid var(--border-color); margin-bottom: 10px; background: var(--card-bg); border-radius: 4px; } 
            .admin-list-container td { border: none; border-bottom: 1px solid var(--primary-color); position: relative; padding-left: 45% !important;  text-align: right; min-height: 40px; display: flex; align-items: center; justify-content: flex-end; }
            .admin-list-container td:last-child { border-bottom: none; } 
            .admin-list-container td:before { position: absolute; top: 50%; transform: translateY(-50%); left: 10px; width: 40%; padding-right: 10px; white-space: nowrap; content: attr(data-label); font-weight: bold; text-align: left; font-size: 0.85em; opacity: 0.8;}
            .admin-list-container td.action-buttons { display: flex; justify-content: flex-end; gap: 5px; padding-top: 8px; padding-bottom: 8px; } 
             .admin-list-container td[data-label="Preview"] img { max-width: 50px; } 
        }
        @media (max-width: 480px) {
             .filter-grid { grid-template-columns: 1fr; }
             .tags-filter-grid { grid-template-columns: repeat(auto-fit, minmax(110px, 1fr)); }
             .product-grid.grid-view { grid-template-columns: 1fr; } 
             .product-name { font-size: 1rem; }
             .product-price { font-size: 1.1rem; }
             .related-products-grid { grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); }
             .login-modal-content { width: 95%; margin: 8% auto; }
        }
    </style>
</head>
<body class="<?= isset($_COOKIE['theme']) && $_COOKIE['theme'] === 'dark' ? 'dark-theme' : '' ?>">
    <div id="adminLoginModal" class="login-modal">
        <div class="login-modal-content">
            <span class="close-btn" id="closeLoginModal" title="Close">&times;</span>
            <h2><?= _t('Admin Login') ?></h2>
            <form method="POST" action="">
                <input type="hidden" name="action" value="login">
                <div class="form-group">
                    <label for="username"><?= _t('Username') ?>:</label>
                    <input type="text" id="username" name="username" required>
                </div>
                <div class="form-group">
                    <label for="password"><?= _t('Password') ?>:</label>
                    <input type="password" id="password" name="password" required>
                </div>
                 <?php if (isset($loginMessage)): ?>
                    <p class="login-message"><?= sanitize_output($loginMessage) ?></p>
                 <?php endif; ?>
                <button type="submit"><?= _t('Login') ?></button>
            </form>
        </div>
    </div>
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
                 <?php if ($isAdminLoggedIn): ?>
                     <a href="?action=logout" class="logout-btn" title="Logout Admin"><?= _t('Logout') ?></a>
                     <style>.logout-btn{padding: 6px 10px; background: var(--danger-color); color: white; border-radius: 5px; text-decoration: none; font-size: 0.9em; border: none;}</style>
                 <?php endif; ?>
             </div>
        </header>
        <?php if (!$showAdminArea): 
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
                            <label for="min_price"><?= _t('Min Price (Rs.)') ?></label>
                            <input type="number" id="min_price" name="min_price" min="0" step="0.01" placeholder="<?= _t('Any') ?>" value="<?= sanitize_output($minPrice) ?>" title="Minimum price">
                        </div>
                        <div class="filter-item">
                            <label for="max_price"><?= _t('Max Price (Rs.)') ?></label>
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
                                        <input type="checkbox" id="<?= $tagId ?>" name="tags[]" value="<?= sanitize_output($tag) ?>" <?= in_array($tag, $filterTags) ? 'checked' : '' ?>>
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
            <div id="results-info" class="results-info" aria-live="polite"></div>
            <main id="results-container" aria-live="polite" aria-busy="false">
                <div id="loading-overlay" class="loading-overlay" role="status" aria-hidden="true"><div class="spinner"></div><span class="visually-hidden"><?= _t('Loading...') ?></span></div>
                <div id="product-grid-content">
                    <?= renderProductGrid($results, $searchTerm, $activeAds) 
                </div>
                <div id="pagination-content">
                    <?= renderPagination($currentPage, $totalPages, $params) ?>
                </div>
            </main>
            <div id="related-products-content">
                <?= renderRelatedProducts($relatedProducts) ?>
            </div>
        <?php else: 
            <?= renderAdminArea($adminData) ?>
        <?php endif; ?>
        <footer>
             <?= _t('Product Discovery Engine | Data sourced locally.') ?>
             <span id="click-counter-debug" style="opacity: 0.1; margin-left: 10px;"></span> 
        </footer>
    </div>
    <div class="visually-hidden">
        <span id="translation-loading"><?= _t('Loading...') ?></span>
        <span id="translation-no-results"><?= _t('No products found matching your criteria.') ?></span>
        <span id="translation-error-loading"><?= _t('Error loading results. Please try again.') ?></span>
        <span id="translation-results-info-template"><?= _t('Showing page {currentPage} of {totalPages} ({totalResults} total products found).') ?></span>
        <span id="translation-delete-confirm"><?= _t('Are you sure you want to delete this ad?') ?></span>
        <span id="translation-save-prompt"><?= _t('Enter a name for this filter set:') ?></span>
        <span id="translation-delete-saved-confirm"><?= _t('Delete saved filter "{searchName}"?') ?></span>
        <span id="translation-no-saved-filters"><?= _t('No saved filters yet.') ?></span>
         <span id="translation-did-you-mean"><?= _t('Did you mean:') ?></span>
         <span id="translation-or"><?= _t(' or') ?></span>
         <span id="translation-login-invalid"><?= _t('Invalid credentials.') ?></span>
    </div>
<script>
document.addEventListener('DOMContentLoaded', () => {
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
    const adminArea = document.getElementById('admin-area');
    const adminLoginModal = document.getElementById('adminLoginModal');
    const closeLoginModalBtn = document.getElementById('closeLoginModal');
    const adminAccessParam = '<?= $adminAccessParameter ?>';
    const loginMessageElement = adminLoginModal?.querySelector('.login-message');
    let currentSearchTerm = searchInput?.value || '';
    let autocompleteTimeout;
    let clickCount = 0;
    let clickTimer = null;
    const CLICK_THRESHOLD = 4;
    const CLICK_TIMEOUT = 500;
    const getTranslatedString = (id, replacements = {}) => { const element = document.getElementById(`translation-${id}`); let text = element ? element.textContent : id; for (const key in replacements) { text = text.replace(`{${key}}`, replacements[key]); } return text; };
    const sanitize_output = (str) => { if (str === null || str === undefined) return ''; const temp = document.createElement('div'); temp.textContent = str; return temp.innerHTML; };
    const applyTheme = (theme) => { const isDark = theme === 'dark'; document.body.classList.toggle('dark-theme', isDark); if (themeIcon) themeIcon.textContent = isDark ? '🌙' : '☀️'; document.cookie = `theme=${theme};path=/;max-age=31536000;samesite=lax`; themeToggleButton?.setAttribute('aria-label', isDark ? 'Switch to Light Theme' : 'Switch to Dark Theme'); };
    let currentViewMode = localStorage.getItem('viewMode') || 'grid';
    const applyViewMode = () => { const productGridContainer = gridContent?.querySelector('.product-grid'); if (!productGridContainer) return; const isList = currentViewMode === 'list'; productGridContainer.classList.toggle('list-view', isList); productGridContainer.classList.toggle('grid-view', !isList); if (listViewBtn) listViewBtn.classList.toggle('active', isList); if (listViewBtn) listViewBtn.setAttribute('aria-pressed', String(isList)); if (gridViewBtn) gridViewBtn.classList.toggle('active', !isList); if (gridViewBtn) gridViewBtn.setAttribute('aria-pressed', String(!isList)); };
    const loadSavedSearches = () => { if (!savedSearchesList || !noSavedSearchesMsg) return; const searches = JSON.parse(localStorage.getItem('productDiscoverySavedSearches') || '{}'); savedSearchesList.innerHTML = ''; if (Object.keys(searches).length === 0) { noSavedSearchesMsg.style.display = 'block'; return; } noSavedSearchesMsg.style.display = 'none'; for (const name in searches) { const params = searches[name]; const li = document.createElement('li'); li.innerHTML = `<span class="search-name">${sanitize_output(name)}</span><span><button type="button" class="load-search-btn" data-params='${sanitize_output(JSON.stringify(params))}' title="Load this filter set">Load</button><button type="button" class="delete-search-btn" data-name="${sanitize_output(name)}" title="Delete this filter set">Delete</button></span>`; savedSearchesList.appendChild(li); } };
    const updateFormFromUrlParams = (urlParams) => { if(!filterForm) return; filterForm.querySelector('#search').value = urlParams.get('search') || ''; filterForm.querySelector('#store').value = urlParams.get('store') || ''; filterForm.querySelector('#min_price').value = urlParams.get('min_price') || ''; filterForm.querySelector('#max_price').value = urlParams.get('max_price') || ''; filterForm.querySelector('#sort').value = urlParams.get('sort') || 'price_asc'; const tagCheckboxes = filterForm.querySelectorAll('input[name="tags[]"]'); const activeTags = urlParams.getAll('tags[]'); tagCheckboxes.forEach(cb => { cb.checked = activeTags.includes(cb.value); }); };
    const fetchAndUpdateResults = async (page = 1, pushState = true, isSavedSearchLoad = false) => {
        if (!resultsContainer || !loadingOverlay || !gridContent || !paginationContent || !relatedContent || !resultsInfo) return;
        loadingOverlay.classList.add('visible'); resultsContainer.setAttribute('aria-busy', 'true');
        const currentParams = isSavedSearchLoad ? new URLSearchParams(window.location.search) : new URLSearchParams(new FormData(filterForm));
        currentParams.set('page', page); currentParams.append('ajax', '1');
        const urlQuery = currentParams.toString();
        const currentCleanUrl = `?${urlQuery.replace(/&?ajax=1/,'').replace(/&?action=[^&]*/,'')}`;
        try {
            const response = await fetch(`?${urlQuery}`, { method: 'GET', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error(`HTTP error! status: ${response.status}`);
            const data = await response.json();
            gridContent.innerHTML = data.html_grid || `<p class="no-results">${getTranslatedString('no-results')}</p>`;
            paginationContent.innerHTML = data.html_pagination || '';
            relatedContent.innerHTML = data.html_related || '';
            resultsInfo.textContent = getTranslatedString('results-info-template', { currentPage: data.current_page || 1, totalPages: data.total_pages || 1, totalResults: data.total_results || 0 });
            didYouMeanSection.innerHTML = '';
            if (data.did_you_mean && data.did_you_mean.length > 0) { let suggestionsHTML = `${getTranslatedString('did-you-mean')} `; suggestionsHTML += data.did_you_mean.map((s, i) => `<a href="#" class="did-you-mean-link" data-suggestion="${sanitize_output(s)}">${sanitize_output(s)}</a>` + (i < data.did_you_mean.length - 1 ? ` ${getTranslatedString('or')}` : '')).join(''); suggestionsHTML += '?'; didYouMeanSection.innerHTML = suggestionsHTML; }
            currentSearchTerm = currentParams.get('search') || '';
            applyViewMode();
            if (pushState) { history.pushState({}, '', currentCleanUrl); }
            if (isSavedSearchLoad) { updateFormFromUrlParams(new URLSearchParams(window.location.search)); }
        } catch (error) {
            console.error('Fetch error:', error);
            if(gridContent) gridContent.innerHTML = `<p class="no-results error">${getTranslatedString('error-loading')}</p>`;
            if(paginationContent) paginationContent.innerHTML = ''; if(relatedContent) relatedContent.innerHTML = ''; if(resultsInfo) resultsInfo.textContent = 'Could not load results.';
        } finally {
            loadingOverlay.classList.remove('visible'); resultsContainer.setAttribute('aria-busy', 'false');
            if (pushState) { resultsContainer.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
        }
    };
    const fetchAutocomplete = async (query) => {  if (!searchInput || !suggestionsList) return; if (query.length < 2) { suggestionsList.innerHTML = ''; suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); return; } try { const response = await fetch(`?action=autocomplete&ajax=1&query=${encodeURIComponent(query)}`); if (!response.ok) return; const suggestions = await response.json(); suggestionsList.innerHTML = ''; if (suggestions.length > 0) { suggestions.forEach((s, index) => { const li = document.createElement('li'); li.textContent = s; li.setAttribute('role', 'option'); li.id = `suggestion-${index}`; li.addEventListener('click', () => { searchInput.value = s; suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); filterForm.requestSubmit(); }); suggestionsList.appendChild(li); }); suggestionsList.style.display = 'block'; searchInput.setAttribute('aria-expanded', 'true'); searchInput.setAttribute('aria-activedescendant', 'suggestion-0'); } else { suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); } } catch (error) { console.error("Autocomplete error:", error); } };
    const setupAdminArea = () => {  if (!adminArea) return; const editButtons = adminArea.querySelectorAll('.edit-ad-btn'); const adForm = adminArea.querySelector('form[action*="save_ad"]'); const adIdInput = adminArea.querySelector('#edit-ad-id'); const titleInput = adminArea.querySelector('#ad-title'); const imageUrlInput = adminArea.querySelector('#ad-image-url'); const targetUrlInput = adminArea.querySelector('#ad-target-url'); const isActiveCheckbox = adminArea.querySelector('#ad-is-active'); const saveBtn = adminArea.querySelector('#save-ad-btn'); const cancelBtn = adminArea.querySelector('#cancel-edit-btn'); const resetAdminForm = () => { if (!adForm || !adIdInput || !saveBtn || !cancelBtn) return; adForm.reset(); adIdInput.value = ''; saveBtn.textContent = 'Save Ad'; cancelBtn.style.display = 'none'; }; editButtons.forEach(button => { button.addEventListener('click', () => { if (!adForm || !adIdInput || !titleInput || !imageUrlInput || !targetUrlInput || !isActiveCheckbox || !saveBtn || !cancelBtn) return; const row = button.closest('tr'); if (!row || !row.dataset) return; adIdInput.value = row.dataset.adId || ''; titleInput.value = row.dataset.title || ''; imageUrlInput.value = row.dataset.image || ''; targetUrlInput.value = row.dataset.target || ''; isActiveCheckbox.checked = row.dataset.active == '1'; saveBtn.textContent = 'Update Ad'; cancelBtn.style.display = 'inline-block'; adForm.scrollIntoView({ behavior: 'smooth', block: 'start' }); }); }); if (cancelBtn) { cancelBtn.addEventListener('click', resetAdminForm); } };
    document.body.addEventListener('click', (e) => {
         const isAdminLoggedInJS = <?= json_encode($isAdminLoggedIn) ?>; 
         if (isAdminLoggedInJS || e.target.closest('a, button, input, select, textarea, .admin-section, .autocomplete-suggestions, .login-modal')) {
             clickCount = 0; return;
         }
         clickCount++;
         const counterDebug = document.getElementById('click-counter-debug');
         if(counterDebug) counterDebug.textContent = `C: ${clickCount}`;
         clearTimeout(clickTimer);
         if (clickCount >= CLICK_THRESHOLD) {
             clickCount = 0; if(counterDebug) counterDebug.textContent = '';
             if (adminLoginModal) {
                 adminLoginModal.style.display = 'block';
                 if(loginMessageElement) loginMessageElement.textContent = ''; 
                 adminLoginModal.querySelector('#username')?.focus();
             }
         } else {
             clickTimer = setTimeout(() => { clickCount = 0; if(counterDebug) counterDebug.textContent = ''; }, CLICK_TIMEOUT);
         }
     });
     if (closeLoginModalBtn) { closeLoginModalBtn.addEventListener('click', () => { if (adminLoginModal) adminLoginModal.style.display = 'none'; }); }
     if (adminLoginModal) { adminLoginModal.addEventListener('click', (e) => { if (e.target === adminLoginModal) { adminLoginModal.style.display = 'none'; } }); }
    if (filterForm) { filterForm.addEventListener('submit', (e) => { e.preventDefault(); fetchAndUpdateResults(1, true); }); }
    if (paginationContent) { paginationContent.addEventListener('click', (e) => { const targetLink = e.target.closest('.page-link'); if (targetLink && !targetLink.classList.contains('disabled') && !targetLink.classList.contains('current-page')) { e.preventDefault(); const page = parseInt(targetLink.dataset.page, 10); if (!isNaN(page)) fetchAndUpdateResults(page, true); } }); }
    window.addEventListener('popstate', (e) => { fetchAndUpdateResults(new URLSearchParams(window.location.search).get('page') || 1, false, true); });
    if (themeToggleButton) { themeToggleButton.addEventListener('click', () => { const isDark = document.body.classList.contains('dark-theme'); applyTheme(isDark ? 'light' : 'dark'); }); }
    if (gridViewBtn) { gridViewBtn.addEventListener('click', () => { if (currentViewMode !== 'grid') { currentViewMode = 'grid'; localStorage.setItem('viewMode', 'grid'); applyViewMode(); } }); }
    if (listViewBtn) { listViewBtn.addEventListener('click', () => { if (currentViewMode !== 'list') { currentViewMode = 'list'; localStorage.setItem('viewMode', 'list'); applyViewMode(); } }); }
    if (searchInput && suggestionsList) { searchInput.addEventListener('input', () => { clearTimeout(autocompleteTimeout); const query = searchInput.value; if (query.length < 2) { suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); } autocompleteTimeout = setTimeout(() => fetchAutocomplete(query), 300); }); searchInput.addEventListener('keydown', (e) => { if (suggestionsList.style.display !== 'none' && suggestionsList.children.length > 0) { let currentActive = suggestionsList.querySelector('.active'); let newActive; if (e.key === 'ArrowDown') { e.preventDefault(); newActive = currentActive ? (currentActive.nextElementSibling || suggestionsList.firstElementChild) : suggestionsList.firstElementChild; } else if (e.key === 'ArrowUp') { e.preventDefault(); newActive = currentActive ? (currentActive.previousElementSibling || suggestionsList.lastElementChild) : suggestionsList.lastElementChild; } else if (e.key === 'Enter' && currentActive) { e.preventDefault(); currentActive.click(); } else if (e.key === 'Escape') { suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); } if (newActive) { if(currentActive) currentActive.classList.remove('active'); newActive.classList.add('active'); searchInput.setAttribute('aria-activedescendant', newActive.id); } } }); document.addEventListener('click', (e) => { if (!searchInput.contains(e.target) && !suggestionsList.contains(e.target)) { suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); } }); }
    if (didYouMeanSection) { didYouMeanSection.addEventListener('click', (e) => { if (e.target.matches('.did-you-mean-link')) { e.preventDefault(); const suggestion = e.target.dataset.suggestion; if (suggestion && searchInput) { searchInput.value = suggestion; fetchAndUpdateResults(1, true); } } }); }
    if (saveSearchBtn) { saveSearchBtn.addEventListener('click', () => { const currentParams = Object.fromEntries(new URLSearchParams(window.location.search)); delete currentParams.ajax; delete currentParams.action; delete currentParams[adminAccessParam]; const searchName = prompt(getTranslatedString('save-prompt'), currentParams.search || 'New Search'); if (searchName) { let searches = JSON.parse(localStorage.getItem('productDiscoverySavedSearches') || '{}'); searches[searchName] = currentParams; localStorage.setItem('productDiscoverySavedSearches', JSON.stringify(searches)); loadSavedSearches(); } }); }
    if (savedSearchesList) { savedSearchesList.addEventListener('click', (e) => { if (e.target.matches('.load-search-btn')) { const paramsToLoad = JSON.parse(e.target.dataset.params || '{}'); const newQueryString = new URLSearchParams(paramsToLoad).toString(); history.pushState({}, '', `?${newQueryString}`); fetchAndUpdateResults(paramsToLoad.page || 1, false, true); } else if (e.target.matches('.delete-search-btn')) { const searchName = e.target.dataset.name; if (searchName && confirm(getTranslatedString('delete-saved-confirm', { searchName: searchName }))) { let searches = JSON.parse(localStorage.getItem('productDiscoverySavedSearches') || '{}'); delete searches[searchName]; localStorage.setItem('productDiscoverySavedSearches', JSON.stringify(searches)); loadSavedSearches(); } } }); }
    const currentTheme = document.cookie.split('; ').find(row => row.startsWith('theme='))?.split('=')[1] || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    applyTheme(currentTheme);
    applyViewMode();
    loadSavedSearches();
    const showAdminAreaInitial = <?= json_encode($showAdminArea) ?>;
    if (!showAdminAreaInitial) {
        const initialTotalResults = <?= $totalResults ?>;
        const initialCurrentPage = <?= $currentPage ?>;
        const initialTotalPages = <?= $totalPages ?>;
        if(resultsInfo) resultsInfo.textContent = getTranslatedString('results-info-template', { currentPage: initialCurrentPage, totalPages: initialTotalPages, totalResults: initialTotalResults });
        const initialDidYouMean = <?= json_encode($didYouMeanSuggestions) ?>;
        if (didYouMeanSection && initialDidYouMean && initialDidYouMean.length > 0) {
            let suggestionsHTML = `${getTranslatedString('did-you-mean')} `;
            suggestionsHTML += initialDidYouMean.map((s, i) => `<a href="#" class="did-you-mean-link" data-suggestion="${sanitize_output(s)}">${sanitize_output(s)}</a>` + (i < initialDidYouMean.length - 1 ? ` ${getTranslatedString('or')}` : '')).join('');
            suggestionsHTML += '?';
            didYouMeanSection.innerHTML = suggestionsHTML;
        }
    } else {
        setupAdminArea();
        if(adminArea) adminArea.style.display = 'block'; 
    }
     <?php if (isset($loginMessage)): ?>
     if (adminLoginModal && loginMessageElement) {
         loginMessageElement.textContent = '<?= sanitize_output($loginMessage) ?>';
         adminLoginModal.style.display = 'block'; 
     }
     <?php endif; ?>
});
</script>
</body>
</html>
