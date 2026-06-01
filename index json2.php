<?php
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

// --- Configuration ---
$jsonFile = 'sample.json'; // Source data file
$productsPerPage = 12;
$relatedProductsLimit = 5;
$simulatedLoadDelay = 6; // Seconds (Used client-side now)

// --- Error Reporting (Development) ---
// ini_set('display_errors', 1); error_reporting(E_ALL);

// --- Utility & Core Functions ---

/** Basic Translation Function */
function _t(string $text): string {
    static $translations = [ /* ... Add translations ... */
        'Searching Daraz.pk...' => 'Searching Daraz.pk...',
        'Searching Temu...' => 'Searching Temu...',
        'Searching Online Stores...' => 'Searching Online Stores...',
        'Compiling Results...' => 'Compiling Results...',
        'Login' => 'Login', 'Username' => 'Username', 'Password' => 'Password', 'Invalid credentials.' => 'Invalid credentials.', 'Logout' => 'Logout', 'Admin Login' => 'Admin Login', 'Advertisement' => 'Advertisement', 'Exit Admin' => 'Exit Admin', 'Search Term' => 'Search Term', 'Store' => 'Store', 'Min Price ($)' => 'Min Price ($)', 'Max Price ($)' => 'Max Price ($)', 'Sort By' => 'Sort By', 'Filter by Tags' => 'Filter by Tags', 'Apply Filters' => 'Apply Filters', 'Clear All' => 'Clear All', 'Product Discovery Engine' => 'Product Discovery Engine', 'Saved Filters' => 'Saved Filters', 'Save Current' => 'Save Current', 'No saved filters yet.' => 'No saved filters yet.', 'Product Filters' => 'Product Filters', 'Product name, description...' => 'Product name, description...', 'All Stores' => 'All Stores', 'Any' => 'Any', 'Price: Low to High' => 'Price: Low to High', 'Price: High to Low' => 'Price: High to Low', 'Name: A to Z' => 'Name: A to Z', 'Name: Z to A' => 'Name: Z to A', 'Did you mean:' => 'Did you mean:', ' or' => ' or', 'Loading...' => 'Loading...', 'No products found matching your criteria.' => 'No products found matching your criteria.', 'Error loading results. Please try again.' => 'Error loading results. Please try again.', 'Showing page {currentPage} of {totalPages} ({totalResults} total products found).' => 'Showing page {currentPage} of {totalPages} ({totalResults} total products found).', 'Prev' => 'Prev', 'Next' => 'Next', 'Related Products' => 'Related Products', 'Search Online' => 'Search Online', 'On %s' => 'On %s', 'Product Discovery Engine | Data sourced locally.' => 'Product Discovery Engine | Data sourced locally.', 'Are you sure you want to delete this ad?' => 'Are you sure you want to delete this ad?', 'Enter a name for this filter set:' => 'Enter a name for this filter set:', 'Delete saved filter "{searchName}"?' => 'Delete saved filter "{searchName}"?',
    ];
    return $translations[$text] ?? $text;
}

/** Load Products from JSON */
function loadProductsFromJson(string $jsonFile): array {
    if (!file_exists($jsonFile)) { error_log("Error: JSON file not found at $jsonFile"); return []; }
    $jsonData = file_get_contents($jsonFile);
    if ($jsonData === false) { error_log("Error: Could not read JSON file at $jsonFile"); return []; }
    $products = json_decode($jsonData, true);
    if (!is_array($products)) { error_log("Error: Failed to decode JSON or JSON is not an array in $jsonFile. JSON Error: " . json_last_error_msg()); return []; }

    $processedProducts = [];
    foreach ($products as $product) {
        $id = $product['id'] ?? null; if ($id === null) continue;
        $product['price_float'] = isset($product['price']) ? (float)str_replace(['$', ','], '', $product['price']) : 0.0;
        $product['tags_array'] = isset($product['tags']) && is_array($product['tags']) ? array_map('trim', array_filter($product['tags'])) : [];
        $price = $product['price_float'];
        $fakeRating = round( ( ($id % 15) / 14.0 * 2.0 + ($price > 100 ? 1.5 : ($price > 50 ? 1.0 : 0.5)) + 1.5) , 1);
        $product['fake_rating'] = max(1.0, min(5.0, $fakeRating));
        $processedProducts[] = $product;
    }
    return $processedProducts;
}

function getStoreSearchUrl(string $storeName, string $productName): string { $encodedProductName = urlencode($productName); switch ($storeName) { case 'Daraz.pk': return "https://www.daraz.pk/catalog/?q={$encodedProductName}&sort=priceasc"; case 'Temu': return "https://www.temu.com/search_result.html?search_key={$encodedProductName}&sort=p_asc"; case 'Various Shopify Stores': return "https://www.google.com/search?tbm=shop&q={$encodedProductName}"; default: return "https://www.google.com/search?q={$encodedProductName}+" . urlencode($storeName); } }
function sanitize_output(?string $string): string { return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8'); }
function highlightTerm(?string $text, ?string $term): string { if (empty($term) || empty($text)) { return $text ?? ''; } return preg_replace('/(' . preg_quote($term, '/') . ')/i', '<mark class="highlight">$1</mark>', $text); }
function levenshtein_distance(string $s1, string $s2): int { return function_exists('levenshtein') ? levenshtein($s1, $s2) : 999; }

// --- Action Handling & Page State ---
$action = $_REQUEST['action'] ?? null;
$isAjax = isset($_REQUEST['ajax']) && $_REQUEST['ajax'] == '1';

// Load all products from JSON - needed for both initial filter setup and AJAX
$allProducts = loadProductsFromJson($jsonFile);
$errorMessage = empty($allProducts) && file_exists($jsonFile) ? "Error loading or processing product data." : "";

// Handle Autocomplete AJAX
if ($isAjax && $action === 'autocomplete') {
    header('Content-Type: application/json');
    $query = isset($_GET['query']) ? trim(strtolower($_GET['query'])) : '';
    $suggestions = [];
    if (strlen($query) >= 2 && !empty($allProducts)) {
        $count = 0;
        foreach ($allProducts as $product) {
            if (isset($product['name']) && str_starts_with(strtolower($product['name']), $query)) {
                $suggestions[] = $product['name'];
                $count++;
                if ($count >= 10) break;
            }
        }
    }
    echo json_encode($suggestions);
    exit;
}

// --- Parameter Processing ---
$params = $_GET;
$searchTerm = isset($params['search']) ? trim($params['search']) : '';
$filterStore = isset($params['store']) ? $params['store'] : '';
$filterTags = isset($params['tags']) && is_array($params['tags']) ? array_filter(array_map('trim', $params['tags'])) : [];
$minPrice = isset($params['min_price']) && $params['min_price'] !== '' ? filter_var($params['min_price'], FILTER_VALIDATE_FLOAT) : null;
$maxPrice = isset($params['max_price']) && $params['max_price'] !== '' ? filter_var($params['max_price'], FILTER_VALIDATE_FLOAT) : null;
$sortOrder = isset($params['sort']) ? $params['sort'] : 'price_asc';
$currentPage = isset($params['page']) && filter_var($params['page'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ? (int)$params['page'] : 1;

// --- Filtering, Sorting, Pagination (Only needed for AJAX response now) ---
if ($isAjax) {
    $filteredProducts = $allProducts;

    // Apply Filters
    if (!empty($searchTerm)) { $searchTermLower = strtolower($searchTerm); $filteredProducts = array_filter($filteredProducts, function($product) use ($searchTermLower) { return (isset($product['name']) && str_contains(strtolower($product['name']), $searchTermLower)) || (isset($product['description']) && str_contains(strtolower($product['description']), $searchTermLower)); }); }
    if (!empty($filterStore)) { $filteredProducts = array_filter($filteredProducts, function($product) use ($filterStore) { return isset($product['online_store']) && $product['online_store'] === $filterStore; }); }
    if ($minPrice !== null && $minPrice !== false) { $filteredProducts = array_filter($filteredProducts, function($product) use ($minPrice) { return isset($product['price_float']) && $product['price_float'] >= $minPrice; }); }
    if ($maxPrice !== null && $maxPrice !== false) { $filteredProducts = array_filter($filteredProducts, function($product) use ($maxPrice) { return isset($product['price_float']) && $product['price_float'] <= $maxPrice; }); }
    if (!empty($filterTags)) { $filteredProducts = array_filter($filteredProducts, function($product) use ($filterTags) { $productTags = $product['tags_array'] ?? []; foreach ($filterTags as $filterTag) { if (!in_array($filterTag, $productTags)) { return false; } } return true; }); }

    // "Did You Mean?"
    $didYouMeanSuggestions = [];
    if (count($filteredProducts) === 0 && !empty($searchTerm) && function_exists('levenshtein')) { $threshold = 3; $closestMatches = []; foreach ($allProducts as $product) { if (!isset($product['name'])) continue; $distance = levenshtein(strtolower($searchTerm), strtolower($product['name'])); if ($distance > 0 && $distance <= $threshold) { $closestMatches[$product['name']] = $distance; } } asort($closestMatches); $didYouMeanSuggestions = array_slice(array_keys($closestMatches), 0, 3); }

    // Sorting
    usort($filteredProducts, function($a, $b) use ($sortOrder) { switch ($sortOrder) { case 'price_desc': return ($b['price_float'] ?? 0) <=> ($a['price_float'] ?? 0); case 'name_asc': return strcasecmp($a['name'] ?? '', $b['name'] ?? ''); case 'name_desc': return strcasecmp($b['name'] ?? '', $a['name'] ?? ''); default: return ($a['price_float'] ?? 0) <=> ($b['price_float'] ?? 0); } });

    // Pagination
    $totalResults = count($filteredProducts);
    $totalPages = $totalResults > 0 ? ceil($totalResults / $productsPerPage) : 1;
    $currentPage = max(1, min($currentPage, $totalPages));
    $offset = ($currentPage - 1) * $productsPerPage;
    $paginatedResults = array_slice($filteredProducts, $offset, $productsPerPage);

    // Related Products
    $relatedProducts = [];
    if (!empty($paginatedResults)) { $currentResultTags = []; $currentResultIds = []; foreach (array_slice($paginatedResults, 0, 3) as $res) { $currentResultIds[] = $res['id']; $currentResultTags = array_merge($currentResultTags, $res['tags_array'] ?? []); } $currentResultTags = array_unique(array_filter($currentResultTags)); if (!empty($currentResultTags)) { $potentialRelated = []; foreach ($allProducts as $product) { if (in_array($product['id'], $currentResultIds)) continue; if (!empty(array_intersect($currentResultTags, $product['tags_array'] ?? []))) { $potentialRelated[] = $product; } } shuffle($potentialRelated); $relatedProducts = array_slice($potentialRelated, 0, $relatedProductsLimit); } }

    // --- AJAX Response ---
    // Removed sleep() - delay handled client-side
    header('Content-Type: application/json');
    echo json_encode([
        'products' => $paginatedResults,
        'related_products' => $relatedProducts,
        'pagination' => [ 'currentPage' => $currentPage, 'totalPages' => $totalPages, 'totalResults' => $totalResults, ],
        'did_you_mean' => $didYouMeanSuggestions,
        'search_term' => $searchTerm,
        'error_message' => $errorMessage
    ]);
    exit;
}

// --- Prepare data for Initial Page Load (Filters only) ---
$availableTags = [];
$allStores = [];
if(!empty($allProducts)){
    $tagSet = []; $storeSet = [];
    foreach ($allProducts as $product) {
        foreach ($product['tags_array'] ?? [] as $tag) { if(!empty($tag)) $tagSet[$tag] = true; }
        if (!empty($product['online_store'])) { $storeSet[$product['online_store']] = true; }
    }
    $availableTags = array_keys($tagSet); ksort($availableTags);
    $allStores = array_keys($storeSet); ksort($allStores);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= _t('Advanced Product Discovery') ?> (JSON Source)</title>
    <style>
        /* ... (Include ALL CSS from previous version, REMOVING admin/ad styles) ... */
        :root { /* ... existing vars ... */ --star-color: #ffc107; }
        body { /* ... existing ... */ transition: background-color 0.3s ease, color 0.3s ease; }
        /* Remove Ad Card Styles */
        /*.ad-card, .ad-area { display: none; } */

        /* Remove Admin Area Styles */
        /*.admin-section, .login-modal { display: none; } */

        /* Include all other previous styles (theme, grid, cards, filters, etc.) */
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
             --star-color: #ffc107; --danger-color: #dc3545; --success-color: #28a745; --warning-color: #ffc107;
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
         /* Did You Mean */
        #did-you-mean-section { margin: 15px 0; text-align: center; font-size: 0.95em; color: var(--text-color); opacity: 0.9; min-height: 1.5em; /* Reserve space */ }
        #did-you-mean-section a { color: var(--link-color); text-decoration: underline; cursor: pointer; margin: 0 5px; font-weight: 500;}
        #did-you-mean-section a:hover { color: var(--link-hover-color); }
        /* Results Area */
        .results-info { margin: 25px 0 20px; font-size: 0.9rem; color: var(--text-color); text-align: center; opacity: 0.8; min-height: 1.4em; /* Reserve space */ }
        #results-container { position: relative; min-height: 300px; }
        .loading-overlay { position: absolute; inset: 0; background: rgba(0,0,0, 0.3); display: flex; flex-direction:column; justify-content: center; align-items: center; z-index: 10; backdrop-filter: blur(2px); opacity: 0; visibility: hidden; transition: opacity 0.3s ease, visibility 0.3s ease; border-radius: 8px;}
        .loading-overlay.visible { opacity: 1; visibility: visible; }
        .spinner { width: 36px; height: 36px; border: 4px solid var(--primary-color); border-top-color: var(--secondary-color); border-radius: 50%; animation: spin 1s linear infinite; margin-bottom: 10px; }
        .loading-message { color: var(--text-color); font-size: 0.9em; text-shadow: 1px 1px 2px rgba(0,0,0,0.5); }
        @keyframes spin { to { transform: rotate(360deg); } }
        /* Product Grid/List */
        .product-grid { display: grid; gap: clamp(15px, 2.5vw, 25px); }
        .product-grid.grid-view { grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); }
        .product-grid.list-view { grid-template-columns: 1fr; }
        .product-card { background-color: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; overflow: hidden; display: flex; flex-direction: column; /* Ensure cards are column flex */ transition: transform 0.2s ease, box-shadow 0.2s ease; box-shadow: 0 3px 8px rgba(0, 0, 0, 0.06); }
        body.dark-theme .product-card { box-shadow: 0 3px 8px rgba(0, 0, 0, 0.15); }
        .product-card:hover { transform: translateY(-3px); box-shadow: 0 6px 15px rgba(0, 0, 0, 0.1); }
        body.dark-theme .product-card:hover { box-shadow: 0 6px 15px rgba(0, 0, 0, 0.25); }
        .product-image { display: block; background-color: var(--primary-color); border-bottom: 1px solid var(--border-color); aspect-ratio: 16 / 10; object-fit: cover; width: 100%; /* Ensure image takes width */}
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
        /* List View */
        .list-view .product-card { flex-direction: row; align-items: flex-start; }
        .list-view .product-image { width: 100px; height: auto; aspect-ratio: 1 / 1; flex-shrink: 0; border-bottom: none; border-right: 1px solid var(--border-color); }
        .list-view .product-content { padding: 15px 20px; }
        .list-view .product-description { -webkit-line-clamp: 3; min-height: 3.8em; }
        /* Highlight */
        mark.highlight { background-color: var(--highlight-bg); color: var(--highlight-text); padding: 0.1em 0; border-radius: 2px; font-weight: 600;}
        /* Pagination */
        .pagination { text-align: center; margin-top: 35px; padding-top: 20px; border-top: 1px solid var(--border-color); min-height: 38px; /* Reserve space */}
        .pagination .page-link { display: inline-block; padding: 7px 12px; margin: 0 3px; background-color: var(--card-bg); color: var(--text-color); text-decoration: none; border-radius: 4px; transition: background-color 0.2s ease, color 0.2s ease; border: 1px solid var(--border-color); font-size: 0.9rem;}
        .pagination .page-link:hover:not(.disabled):not(.current-page) { background-color: var(--primary-color); border-color: var(--secondary-color); }
        .pagination .page-link.current-page { background-color: var(--secondary-color); color: white; border-color: var(--secondary-color); font-weight: bold; cursor: default; }
        .pagination .page-link.disabled { opacity: 0.5; cursor: default; pointer-events: none; }
        /* Related Products Specific */
        .related-products-section { margin-top: 40px; padding-top: 25px; border-top: 1px solid var(--border-color); min-height: 100px; /* Reserve space */}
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
        /* Visually Hidden */
        .visually-hidden { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0; }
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
             .product-grid.grid-view { grid-template-columns: 1fr; } /* Single column on smallest */
             .product-name { font-size: 1rem; }
             .product-price { font-size: 1.1rem; }
             .related-products-grid { grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); }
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
             <?php /* Rendered by JS */ ?>
        </div>

        <div id="results-info" class="results-info" aria-live="polite">
            <?php /* Rendered by JS */ ?>
        </div>

        <main id="results-container" aria-live="polite" aria-busy="true"> 
            <div id="loading-overlay" class="loading-overlay visible" role="status" aria-hidden="false"> 
                <div class="spinner"></div>
                <span class="loading-message"><?= _t('Loading...') ?></span>
            </div>
            <div id="product-grid-content">
                <?php /* Initially empty, rendered by JS */ ?>
            </div>
            <div id="pagination-content">
                 <?php /* Initially empty, rendered by JS */ ?>
            </div>
        </main>

        <div id="related-products-content">
             <?php /* Initially empty, rendered by JS */ ?>
        </div>

        <footer>
             <?= _t('Product Discovery Engine | Data sourced locally.') ?>
             
        </footer>
    </div>

    <div class="visually-hidden">
        
        <span id="translation-loading"><?= _t('Loading...') ?></span>
        <span id="translation-searching-daraz"><?= _t('Searching Daraz.pk...') ?></span>
        <span id="translation-searching-temu"><?= _t('Searching Temu...') ?></span>
        <span id="translation-searching-online"><?= _t('Searching Online Stores...') ?></span>
        <span id="translation-compiling"><?= _t('Compiling Results...') ?></span>
        <span id="translation-no-results"><?= _t('No products found matching your criteria.') ?></span>
        <span id="translation-error-loading"><?= _t('Error loading results. Please try again.') ?></span>
        <span id="translation-results-info-template"><?= _t('Showing page {currentPage} of {totalPages} ({totalResults} total products found).') ?></span>
        <span id="translation-save-prompt"><?= _t('Enter a name for this filter set:') ?></span>
        <span id="translation-delete-saved-confirm"><?= _t('Delete saved filter "{searchName}"?') ?></span>
        <span id="translation-no-saved-filters"><?= _t('No saved filters yet.') ?></span>
         <span id="translation-did-you-mean"><?= _t('Did you mean:') ?></span>
         <span id="translation-or"><?= _t(' or') ?></span>
         <span id="translation-advertisement"><?= _t('Advertisement') ?></span>
         <span id="translation-search-online"><?= _t('Search Online') ?></span>
         <span id="translation-on-store"><?= _t('On %s') ?></span>
    </div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    // --- Element References ---
    const filterForm = document.getElementById('filterForm');
    const resultsContainer = document.getElementById('results-container');
    const gridContent = document.getElementById('product-grid-content');
    const paginationContent = document.getElementById('pagination-content');
    const relatedContent = document.getElementById('related-products-content');
    const resultsInfo = document.getElementById('results-info');
    const loadingOverlay = document.getElementById('loading-overlay');
    const loadingMessage = loadingOverlay?.querySelector('.loading-message');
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
    let currentViewMode = localStorage.getItem('viewMode') || 'grid';
    const SIMULATED_DELAY_MS = <?= $simulatedLoadDelay * 1000 ?>; // Get from PHP config

    // --- Translation Helper ---
    const getTranslatedString = (id, replacements = {}) => { const element = document.getElementById(`translation-${id}`); let text = element ? element.textContent : id; for (const key in replacements) { text = text.replace(`{${key}}`, replacements[key]); } return text; };

    // --- Helper Function Definitions ---
    const sanitize_output = (str) => { if (str === null || str === undefined) return ''; const temp = document.createElement('div'); temp.textContent = str; return temp.innerHTML; };
    const applyTheme = (theme) => { const isDark = theme === 'dark'; document.body.classList.toggle('dark-theme', isDark); if (themeIcon) themeIcon.textContent = isDark ? '🌙' : '☀️'; document.cookie = `theme=${theme};path=/;max-age=31536000;samesite=lax`; themeToggleButton?.setAttribute('aria-label', isDark ? 'Switch to Light Theme' : 'Switch to Dark Theme'); };
    const applyViewMode = () => { const productGridContainer = gridContent?.querySelector('.product-grid'); if (!productGridContainer) return; const isList = currentViewMode === 'list'; productGridContainer.classList.toggle('list-view', isList); productGridContainer.classList.toggle('grid-view', !isList); if (listViewBtn) listViewBtn.classList.toggle('active', isList); if (listViewBtn) listViewBtn.setAttribute('aria-pressed', String(isList)); if (gridViewBtn) gridViewBtn.classList.toggle('active', !isList); if (gridViewBtn) gridViewBtn.setAttribute('aria-pressed', String(!isList)); };
    const loadSavedSearches = () => { if (!savedSearchesList || !noSavedSearchesMsg) return; const searches = JSON.parse(localStorage.getItem('productDiscoverySavedSearches') || '{}'); savedSearchesList.innerHTML = ''; if (Object.keys(searches).length === 0) { noSavedSearchesMsg.style.display = 'block'; return; } noSavedSearchesMsg.style.display = 'none'; for (const name in searches) { const params = searches[name]; const li = document.createElement('li'); li.innerHTML = `<span class="search-name">${sanitize_output(name)}</span><span><button type="button" class="load-search-btn" data-params='${sanitize_output(JSON.stringify(params))}' title="Load this filter set">Load</button><button type="button" class="delete-search-btn" data-name="${sanitize_output(name)}" title="Delete this filter set">Delete</button></span>`; savedSearchesList.appendChild(li); } };
    const updateFormFromUrlParams = (urlParams) => { if(!filterForm) return; filterForm.querySelector('#search').value = urlParams.get('search') || ''; filterForm.querySelector('#store').value = urlParams.get('store') || ''; filterForm.querySelector('#min_price').value = urlParams.get('min_price') || ''; filterForm.querySelector('#max_price').value = urlParams.get('max_price') || ''; filterForm.querySelector('#sort').value = urlParams.get('sort') || 'price_asc'; const tagCheckboxes = filterForm.querySelectorAll('input[name="tags[]"]'); const activeTags = urlParams.getAll('tags[]'); tagCheckboxes.forEach(cb => { cb.checked = activeTags.includes(cb.value); }); };
    const highlightTermJS = (text, term) => { if (!term || !text) { return sanitize_output(text); } const escapedTerm = term.replace(/[-\/\\^$*+?.()|[\]{}]/g, '\\$&'); const regex = new RegExp(`(${escapedTerm})`, 'gi'); return sanitize_output(text).replace(regex, '<mark class="highlight">$1</mark>'); };
    const renderStarRatingJS = (rating) => { rating = parseFloat(rating) || 0.0; const fullStars = Math.floor(rating); const halfStar = (rating - fullStars) >= 0.5; const emptyStars = 5 - fullStars - (halfStar ? 1 : 0); let html = `<span class="star-rating" aria-label="Rating: ${rating.toFixed(1)} out of 5 stars">`; html += '<span class="star full" aria-hidden="true">⭐</span>'.repeat(fullStars); if (halfStar) html += '<span class="star half" aria-hidden="true">⭐</span>'; html += '<span class="star empty" aria-hidden="true">☆</span>'.repeat(emptyStars); html += `</span> <span class="rating-value">(${rating.toFixed(1)})</span>`; return html; };
    const getStoreSearchUrlJS = (storeName, productName) => { const encodedName = encodeURIComponent(productName); switch (storeName) { case 'Daraz.pk': return `https://www.daraz.pk/catalog/?q=${encodedName}&sort=priceasc`; case 'Temu': return `https://www.temu.com/search_result.html?search_key=${encodedName}&sort=p_asc`; case 'Various Shopify Stores': return `https://www.google.com/search?tbm=shop&q=${encodedName}`; default: return `https://www.google.com/search?q=${encodedName}+${encodeURIComponent(storeName)}`; } };

    // --- Client-Side Rendering Functions ---
    const renderProductGridJS = (products, searchTerm) => {
        if (!products || products.length === 0) { return didYouMeanSection.innerHTML.trim() === '' ? `<p class="no-results">${getTranslatedString('no-results')}</p>` : ''; }
        let gridHtml = `<div id="product-grid-items" class="product-grid ${currentViewMode}-view">`;
        products.forEach(product => {
            const imagePath = product.image && !product.image.startsWith('http') ? sanitize_output(product.image) : 'https://via.placeholder.com/300x160/1f4068/e0e0e0?text=No+Image';
            const priceFormatted = `$${(product.price_float || 0.0).toFixed(2)}`;
            const storeLabel = product.online_store === 'Various Shopify Stores' ? getTranslatedString('search-online') : getTranslatedString('on-store').replace('%s', sanitize_output(product.online_store));
            const searchUrl = getStoreSearchUrlJS(product.online_store, product.name);
            let tagsHtml = ''; if (product.tags_array && product.tags_array.length > 0) { tagsHtml = `<span class="tags-label">Tags:</span> ${product.tags_array.map(tag => `<span class="tag">${sanitize_output(tag)}</span>`).join(' ')}`; }
            gridHtml += `<div class="product-card"><img src="${imagePath}" alt="${sanitize_output(product.name)}" class="product-image" loading="lazy" onerror="this.src='https://via.placeholder.com/300x160/1f4068/e0e0e0?text=Img+Error'; this.onerror=null;"><div class="product-content"><h2 class="product-name" data-original="${sanitize_output(product.name)}">${highlightTermJS(product.name, searchTerm)}</h2><div class="product-rating" title="${(product.fake_rating || 0.0).toFixed(1)} / 5.0 Stars">${renderStarRatingJS(product.fake_rating)}</div><p class="product-description" data-original="${sanitize_output(product.description)}">${highlightTermJS(product.description, searchTerm)}</p><div class="product-tags">${tagsHtml}</div><div class="product-footer"><span class="product-price">${priceFormatted}</span><button class="product-store-link" data-url="${sanitize_output(searchUrl)}" onclick="window.open(this.getAttribute('data-url'), '_blank');">${storeLabel} &raquo;</button></div></div></div>`;
        });
        gridHtml += `</div>`;
        return gridHtml;
    };
    const renderPaginationJS = (paginationData, currentParams) => { /* ... same as before ... */ const { currentPage, totalPages } = paginationData; if (totalPages <= 1) return ''; const getPageLinkQueryJS = (params, page) => { const queryParams = new URLSearchParams(params); queryParams.set('page', page); queryParams.delete('ajax'); queryParams.delete('action'); return queryParams.toString(); }; let html = '<nav class="pagination" aria-label="Product pagination">'; const prevDisabled = currentPage <= 1 ? 'disabled' : ''; const queryStringPrev = currentPage > 1 ? getPageLinkQueryJS(currentParams, currentPage - 1) : '#'; html += `<a href="?${queryStringPrev}" class="page-link prev ${prevDisabled}" data-page="${currentPage - 1}" aria-disabled="${currentPage <= 1 ? 'true' : 'false'}">&laquo; ${getTranslatedString('Prev')}</a>`; const range = 1; const start = Math.max(1, currentPage - range); const end = Math.min(totalPages, currentPage + range); if (start > 1) html += `<a href="?${getPageLinkQueryJS(currentParams, 1)}" class="page-link" data-page="1">1</a>`; if (start > 2) html += '<span class="page-link disabled">...</span>'; for (let i = start; i <= end; i++) { const isCurrent = (i == currentPage); const queryStringPage = getPageLinkQueryJS(currentParams, i); html += `<a href="?${queryStringPage}" class="page-link ${isCurrent ? 'current-page' : ''}" data-page="${i}" ${isCurrent ? 'aria-current="page"' : ''}>${i}</a>`; } if (end < totalPages - 1) html += '<span class="page-link disabled">...</span>'; if (end < totalPages) html += `<a href="?${getPageLinkQueryJS(currentParams, totalPages)}" class="page-link" data-page="${totalPages}">${totalPages}</a>`; const nextDisabled = currentPage >= totalPages ? 'disabled' : ''; const queryStringNext = currentPage < totalPages ? getPageLinkQueryJS(currentParams, currentPage + 1) : '#'; html += `<a href="?${queryStringNext}" class="page-link next ${nextDisabled}" data-page="${currentPage + 1}" aria-disabled="${currentPage >= totalPages ? 'true' : 'false'}">${getTranslatedString('Next')} &raquo;</a>`; html += '</nav>'; return html; };
    const renderRelatedProductsJS = (relatedProducts) => { /* ... same as before ... */ if (!relatedProducts || relatedProducts.length === 0) return ''; let html = `<section class="related-products-section"><h2>${getTranslatedString('Related Products')}</h2><div class="related-products-grid">`; relatedProducts.forEach(product => { const imagePath = product.image && !product.image.startsWith('http') ? sanitize_output(product.image) : 'https://via.placeholder.com/150x100/1f4068/e0e0e0?text=No+Image'; const priceFormatted = `$${(product.price_float || 0.0).toFixed(2)}`; html += `<div class="related-product-card"><a href="?search=${encodeURIComponent(product.name)}" class="related-link" title="${sanitize_output(product.name)}"><img src="${imagePath}" alt="" class="related-image" loading="lazy" onerror="this.src='https://via.placeholder.com/150x100/1f4068/e0e0e0?text=Img+Error'; this.onerror=null;"><span class="related-name">${sanitize_output(product.name)}</span><span class="related-price">${priceFormatted}</span></a></div>`; }); html += `</div></section>`; return html; };

    // --- Enhanced Loading Simulation Function ---
    const simulateLoading = async (callback) => {
        if (!loadingOverlay || !loadingMessage) {
            callback(); // Execute immediately if overlay elements don't exist
            return;
        }

        loadingOverlay.classList.add('visible');
        resultsContainer.setAttribute('aria-busy', 'true');
        gridContent.innerHTML = ''; // Clear previous results immediately
        paginationContent.innerHTML = '';
        relatedContent.innerHTML = '';
        resultsInfo.textContent = ''; // Clear previous info
        didYouMeanSection.innerHTML = '';

        const messages = [
            getTranslatedString('Searching Daraz.pk...'),
            getTranslatedString('Searching Temu...'),
            getTranslatedString('Searching Online Stores...'),
            getTranslatedString('Compiling Results...')
        ];
        const delayPerMessage = SIMULATED_DELAY_MS / messages.length;

        // Helper function for delay
        const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

        for (const msg of messages) {
            loadingMessage.textContent = msg;
            await wait(delayPerMessage);
        }

        // Execute the actual rendering callback after the total delay
        callback();

        loadingOverlay.classList.remove('visible');
        resultsContainer.setAttribute('aria-busy', 'false');
    };


    // --- Core AJAX Function (Using Client-Side Rendering & Simulated Loading) ---
    const fetchAndUpdateResults = async (page = 1, pushState = true, isSavedSearchLoad = false) => {
        if (!resultsContainer || !loadingOverlay || !gridContent || !paginationContent || !relatedContent || !resultsInfo) return;

        // Show initial loading state immediately
        loadingOverlay.classList.add('visible');
        resultsContainer.setAttribute('aria-busy', 'true');
        if(loadingMessage) loadingMessage.textContent = getTranslatedString('Loading...');
        gridContent.innerHTML = ''; // Clear grid for loading state
        paginationContent.innerHTML = '';
        relatedContent.innerHTML = '';
        resultsInfo.textContent = '';
        didYouMeanSection.innerHTML = '';


        const currentParams = isSavedSearchLoad ? new URLSearchParams(window.location.search) : new URLSearchParams(new FormData(filterForm));
        currentParams.set('page', page);
        currentParams.append('ajax', '1');

        const urlQuery = currentParams.toString();
        const currentCleanUrl = `?${urlQuery.replace(/&?ajax=1/,'').replace(/&?action=[^&]*/,'')}`;

        try {
            const response = await fetch(`?${urlQuery}`, { method: 'GET', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error(`HTTP error! status: ${response.status}`);
            const data = await response.json(); // Fetch data first

            // Now start the simulated loading sequence *before* rendering
            await simulateLoading(() => {
                // This code runs *after* the simulated delay and messages
                if (data.error_message) {
                     gridContent.innerHTML = `<p class="no-results error">${sanitize_output(data.error_message)}</p>`;
                     resultsInfo.textContent = 'Could not load results.';
                } else {
                    // Render content using JS functions
                    gridContent.innerHTML = renderProductGridJS(data.products || [], data.search_term || '');
                    paginationContent.innerHTML = renderPaginationJS(data.pagination || { currentPage: 1, totalPages: 1 }, currentParams);
                    relatedContent.innerHTML = renderRelatedProductsJS(data.related_products || []);
                    resultsInfo.textContent = getTranslatedString('results-info-template', { currentPage: data.pagination?.currentPage || 1, totalPages: data.pagination?.totalPages || 1, totalResults: data.pagination?.totalResults || 0 });

                    // Update "Did You Mean"
                    didYouMeanSection.innerHTML = '';
                    if (data.did_you_mean && data.did_you_mean.length > 0) {
                        let suggestionsHTML = `${getTranslatedString('did-you-mean')} `;
                        suggestionsHTML += data.did_you_mean.map((s, i) => `<a href="#" class="did-you-mean-link" data-suggestion="${sanitize_output(s)}">${sanitize_output(s)}</a>` + (i < data.did_you_mean.length - 1 ? ` ${getTranslatedString('or')}` : '')).join('');
                        suggestionsHTML += '?';
                        didYouMeanSection.innerHTML = suggestionsHTML;
                    }
                }
                currentSearchTerm = data.search_term || '';
                applyViewMode(); // Apply view mode to the newly rendered grid
            }); // End simulateLoading callback

            if (pushState) { history.pushState({}, '', currentCleanUrl); }
            if (isSavedSearchLoad) { updateFormFromUrlParams(new URLSearchParams(window.location.search)); }

        } catch (error) {
            console.error('Fetch error:', error);
            // Ensure loading overlay is hidden even on error after potential simulation attempt
            loadingOverlay.classList.remove('visible');
            resultsContainer.setAttribute('aria-busy', 'false');
            if(gridContent) gridContent.innerHTML = `<p class="no-results error">${getTranslatedString('error-loading')}</p>`;
            if(paginationContent) paginationContent.innerHTML = ''; if(relatedContent) relatedContent.innerHTML = ''; if(resultsInfo) resultsInfo.textContent = 'Could not load results.';
        }
        // Note: 'finally' block removed as loading overlay hiding is handled within simulateLoading or catch
    };

    // --- Autocomplete Function ---
    const fetchAutocomplete = async (query) => { /* ... same as before ... */ if (!searchInput || !suggestionsList) return; if (query.length < 2) { suggestionsList.innerHTML = ''; suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); return; } try { const response = await fetch(`?action=autocomplete&ajax=1&query=${encodeURIComponent(query)}`); if (!response.ok) return; const suggestions = await response.json(); suggestionsList.innerHTML = ''; if (suggestions.length > 0) { suggestions.forEach((s, index) => { const li = document.createElement('li'); li.textContent = s; li.setAttribute('role', 'option'); li.id = `suggestion-${index}`; li.addEventListener('click', () => { searchInput.value = s; suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); filterForm.requestSubmit(); }); suggestionsList.appendChild(li); }); suggestionsList.style.display = 'block'; searchInput.setAttribute('aria-expanded', 'true'); searchInput.setAttribute('aria-activedescendant', 'suggestion-0'); } else { suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); } } catch (error) { console.error("Autocomplete error:", error); } };

    // --- Event Listeners ---
    if (filterForm) { filterForm.addEventListener('submit', (e) => { e.preventDefault(); fetchAndUpdateResults(1, true); }); }
    if (paginationContent) { paginationContent.addEventListener('click', (e) => { const targetLink = e.target.closest('.page-link'); if (targetLink && !targetLink.classList.contains('disabled') && !targetLink.classList.contains('current-page')) { e.preventDefault(); const page = parseInt(targetLink.dataset.page, 10); if (!isNaN(page)) fetchAndUpdateResults(page, true); } }); }
    window.addEventListener('popstate', (e) => { fetchAndUpdateResults(new URLSearchParams(window.location.search).get('page') || 1, false, true); });
    if (themeToggleButton) { themeToggleButton.addEventListener('click', () => { const isDark = document.body.classList.contains('dark-theme'); applyTheme(isDark ? 'light' : 'dark'); }); }
    if (gridViewBtn) { gridViewBtn.addEventListener('click', () => { if (currentViewMode !== 'grid') { currentViewMode = 'grid'; localStorage.setItem('viewMode', 'grid'); applyViewMode(); } }); }
    if (listViewBtn) { listViewBtn.addEventListener('click', () => { if (currentViewMode !== 'list') { currentViewMode = 'list'; localStorage.setItem('viewMode', 'list'); applyViewMode(); } }); }
    if (searchInput && suggestionsList) { searchInput.addEventListener('input', () => { clearTimeout(autocompleteTimeout); const query = searchInput.value; if (query.length < 2) { suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); } autocompleteTimeout = setTimeout(() => fetchAutocomplete(query), 300); }); searchInput.addEventListener('keydown', (e) => { if (suggestionsList.style.display !== 'none' && suggestionsList.children.length > 0) { let currentActive = suggestionsList.querySelector('.active'); let newActive; if (e.key === 'ArrowDown') { e.preventDefault(); newActive = currentActive ? (currentActive.nextElementSibling || suggestionsList.firstElementChild) : suggestionsList.firstElementChild; } else if (e.key === 'ArrowUp') { e.preventDefault(); newActive = currentActive ? (currentActive.previousElementSibling || suggestionsList.lastElementChild) : suggestionsList.lastElementChild; } else if (e.key === 'Enter' && currentActive) { e.preventDefault(); currentActive.click(); } else if (e.key === 'Escape') { suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); } if (newActive) { if(currentActive) currentActive.classList.remove('active'); newActive.classList.add('active'); searchInput.setAttribute('aria-activedescendant', newActive.id); } } }); document.addEventListener('click', (e) => { if (!searchInput.contains(e.target) && !suggestionsList.contains(e.target)) { suggestionsList.style.display = 'none'; searchInput.setAttribute('aria-expanded', 'false'); } }); }
    if (didYouMeanSection) { didYouMeanSection.addEventListener('click', (e) => { if (e.target.matches('.did-you-mean-link')) { e.preventDefault(); const suggestion = e.target.dataset.suggestion; if (suggestion && searchInput) { searchInput.value = suggestion; fetchAndUpdateResults(1, true); } } }); }
    if (saveSearchBtn) { saveSearchBtn.addEventListener('click', () => { const currentParams = Object.fromEntries(new URLSearchParams(window.location.search)); delete currentParams.ajax; delete currentParams.action; const searchName = prompt(getTranslatedString('save-prompt'), currentParams.search || 'New Search'); if (searchName) { let searches = JSON.parse(localStorage.getItem('productDiscoverySavedSearches') || '{}'); searches[searchName] = currentParams; localStorage.setItem('productDiscoverySavedSearches', JSON.stringify(searches)); loadSavedSearches(); } }); }
    if (savedSearchesList) { savedSearchesList.addEventListener('click', (e) => { if (e.target.matches('.load-search-btn')) { const paramsToLoad = JSON.parse(e.target.dataset.params || '{}'); const newQueryString = new URLSearchParams(paramsToLoad).toString(); history.pushState({}, '', `?${newQueryString}`); fetchAndUpdateResults(paramsToLoad.page || 1, false, true); } else if (e.target.matches('.delete-search-btn')) { const searchName = e.target.dataset.name; if (searchName && confirm(getTranslatedString('delete-saved-confirm', { searchName: searchName }))) { let searches = JSON.parse(localStorage.getItem('productDiscoverySavedSearches') || '{}'); delete searches[searchName]; localStorage.setItem('productDiscoverySavedSearches', JSON.stringify(searches)); loadSavedSearches(); } } }); }

    // --- Initializations & Calls ---
    const currentTheme = document.cookie.split('; ').find(row => row.startsWith('theme='))?.split('=')[1] || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    applyTheme(currentTheme);
    applyViewMode();
    loadSavedSearches();

    // Initial load of content via AJAX on page load
    // Ensure the initial loading overlay is visible until the first fetch completes
    if(loadingOverlay) loadingOverlay.classList.add('visible');
    if(resultsContainer) resultsContainer.setAttribute('aria-busy', 'true');
    fetchAndUpdateResults(<?= $currentPage ?>, false);

});
</script>

</body>
</html>
