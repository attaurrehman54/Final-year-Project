<?php

// --- Configuration ---
$dbFile = 'products_catalog.sqlite';
$jsonFile = 'sample.json'; // Make sure this file exists in the same directory

// --- Error Reporting (Optional: Good for development) ---
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// --- Database Connection & Setup ---
function getDbConnection(string $dbFile): PDO {
    $isNewDb = !file_exists($dbFile);
    try {
        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); // Enable error handling
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); // Default fetch mode

        if ($isNewDb) {
            // Create table if the database file was just created
            $pdo->exec("CREATE TABLE IF NOT EXISTS products (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                description TEXT,
                tags TEXT,
                image TEXT,
                price REAL, -- Store price as a number for sorting
                online_store TEXT
            )");
            // Optionally add indexes for faster searching
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_name ON products (name)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_tags ON products (tags)");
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
        // Check if table is empty
        $stmt = $pdo->query("SELECT COUNT(*) as count FROM products");
        $count = $stmt->fetchColumn();

        if ($count == 0 && file_exists($jsonFile)) {
            $jsonData = file_get_contents($jsonFile);
            $products = json_decode($jsonData, true);

            if (is_array($products)) {
                $pdo->beginTransaction(); // Start transaction for faster inserts

                $insertSql = "INSERT INTO products (id, name, description, tags, image, price, online_store)
                              VALUES (:id, :name, :description, :tags, :image, :price, :online_store)";
                $stmt = $pdo->prepare($insertSql);

                foreach ($products as $product) {
                    // Clean price: remove '$' and convert to float
                    $price = isset($product['price']) ? (float)str_replace('$', '', $product['price']) : 0.0;
                    // Join tags array into a comma-separated string
                    $tags = isset($product['tags']) && is_array($product['tags']) ? implode(',', $product['tags']) : '';

                    $stmt->bindValue(':id', $product['id'] ?? null, PDO::PARAM_INT);
                    $stmt->bindValue(':name', $product['name'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':description', $product['description'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':tags', $tags, PDO::PARAM_STR);
                    $stmt->bindValue(':image', $product['image'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':price', $price, PDO::PARAM_STR); // Use PARAM_STR for REAL in PDO SQLite
                    $stmt->bindValue(':online_store', $product['online_store'] ?? '', PDO::PARAM_STR);
                    $stmt->execute();
                }
                $pdo->commit(); // Commit transaction
            } else {
                 error_log("Error decoding JSON or JSON is not an array from file: " . $jsonFile);
            }
        } elseif ($count == 0 && !file_exists($jsonFile)) {
             error_log("Database is empty, but JSON file not found: " . $jsonFile);
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Data Import Error: " . $e->getMessage());
        // Don't die here, maybe the DB exists but import failed partially
    } catch (Exception $e) {
         error_log("General Error during import: " . $e->getMessage());
    }
}

// --- Generate External Search URL ---
function getStoreSearchUrl(string $storeName, string $productName): string {
    $encodedProductName = urlencode($productName); // Encode for URL query
    switch ($storeName) {
        case 'Daraz.pk':
            // Added sort=priceasc for lowest price first
            return "https://www.daraz.pk/catalog/?q={$encodedProductName}&sort=priceasc";
        case 'Temu':
            // Note: Temu URLs can be complex and might change. This is a best guess based on the provided structure.
            return "https://www.temu.com/search_result.html?search_key={$encodedProductName}&search_method=user&sort=p_asc"; // Added sort=p_asc (guessing)
        case 'Various Shopify Stores':
            // No single search URL for all Shopify stores. Best bet is Google Shopping.
            // tbm=shop targets the shopping tab
            return "https://www.google.com/search?tbm=shop&q={$encodedProductName}";
        default:
            // Fallback to Google search if store is unknown
            return "https://www.google.com/search?q={$encodedProductName}+site%3A{$storeName}"; // Basic Google search targeted at the store name
    }
}


// --- Main Application Logic ---
$pdo = getDbConnection($dbFile);
importDataIfNeeded($pdo, $jsonFile);

// Get search and filter parameters
$searchTerm = isset($_GET['search']) ? trim($_GET['search']) : '';
$filterStore = isset($_GET['store']) ? $_GET['store'] : '';

// Build SQL Query
$sql = "SELECT * FROM products WHERE 1=1"; // Start with a condition that's always true
$params = [];

if (!empty($searchTerm)) {
    $sql .= " AND (LOWER(name) LIKE :search OR LOWER(description) LIKE :search OR LOWER(tags) LIKE :search)";
    $params[':search'] = '%' . strtolower($searchTerm) . '%';
}

if (!empty($filterStore)) {
    $sql .= " AND online_store = :store";
    $params[':store'] = $filterStore;
}

// Always sort by price ascending
$sql .= " ORDER BY price ASC";

// Execute query
try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $results = $stmt->fetchAll();
    $resultCount = count($results);
} catch (PDOException $e) {
    $results = [];
    $resultCount = 0;
    $errorMessage = "Error fetching products: " . $e->getMessage();
    error_log($errorMessage); // Log the error
}

// Get distinct store names for the filter dropdown
try {
    $storeStmt = $pdo->query("SELECT DISTINCT online_store FROM products ORDER BY online_store");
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
    <title>Product Search Aggregator</title>
    <style>
        :root {
            --bg-color: #1a1a2e; /* Dark blue/purple */
            --card-bg: #162447; /* Slightly lighter dark blue */
            --text-color: #e0e0e0; /* Light grey */
            --primary-color: #1f4068; /* Muted blue */
            --secondary-color: #e43f5a; /* Accent red/pink */
            --accent-glow: rgba(228, 63, 90, 0.5); /* Glow effect for accent */
            --border-color: #333;
            --input-bg: #2a2a4a;
            --futuristic-font: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; /* Clean sans-serif */
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html, body {
            font-family: var(--futuristic-font);
            background-color: var(--bg-color);
            color: var(--text-color);
            line-height: 1.6;
            min-height: 100vh;
        }

        .container {
            max-width: 1200px;
            margin: 20px auto;
            padding: 20px;
            background: rgba(0,0,0, 0.1); /* Subtle background for container */
            border-radius: 8px;
        }

        header {
            text-align: center;
            margin-bottom: 30px;
            padding-bottom: 15px;
            border-bottom: 1px solid var(--border-color);
        }

        header h1 {
            color: var(--secondary-color);
            text-shadow: 0 0 8px var(--accent-glow);
            margin-bottom: 5px;
            font-weight: 600;
        }

        .search-filter-form {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 30px;
            padding: 20px;
            background-color: var(--primary-color);
            border-radius: 6px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.2);
        }

        .search-filter-form input[type="search"],
        .search-filter-form select {
            flex-grow: 1;
            padding: 12px 15px;
            border: 1px solid var(--border-color);
            border-radius: 4px;
            background-color: var(--input-bg);
            color: var(--text-color);
            font-size: 1rem;
            outline: none;
            transition: border-color 0.3s ease, box-shadow 0.3s ease;
        }
         .search-filter-form input[type="search"]::placeholder,
         .search-filter-form select {
             color: #aaa; /* Lighter placeholder text */
         }


        .search-filter-form input[type="search"]:focus,
        .search-filter-form select:focus {
            border-color: var(--secondary-color);
            box-shadow: 0 0 5px var(--accent-glow);
        }

        .search-filter-form button {
            padding: 12px 25px;
            background-color: var(--secondary-color);
            color: #fff;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 1rem;
            font-weight: 500;
            transition: background-color 0.3s ease, transform 0.1s ease;
            box-shadow: 0 2px 5px rgba(0,0,0, 0.2);
        }

        .search-filter-form button:hover {
            background-color: #d1304a; /* Slightly darker accent */
            transform: translateY(-1px);
        }
         .search-filter-form button:active {
             transform: translateY(0px);
         }

        .results-info {
            margin-bottom: 20px;
            font-size: 0.9em;
            color: #bbb;
            text-align: center;
        }

        .product-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 25px;
        }

        .product-card {
            background-color: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.3);
        }

        .product-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.4), 0 0 10px var(--accent-glow);
        }

        .product-image {
            width: 100%;
            height: 180px;
            object-fit: cover; /* Changed to cover to avoid distortion */
            background-color: #333; /* Placeholder bg */
            border-bottom: 1px solid var(--border-color);
             display: block; /* remove extra space below image */
        }

        .product-content {
            padding: 15px;
            flex-grow: 1; /* Make content area fill remaining space */
            display: flex;
            flex-direction: column;
        }

        .product-name {
            font-size: 1.2rem;
            font-weight: 600;
            color: #fff;
            margin-bottom: 8px;
        }

        .product-description {
            font-size: 0.9rem;
            margin-bottom: 12px;
            flex-grow: 1; /* Allow description to take up space */
            color: #ccc;
             /* Limit description lines */
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
            text-overflow: ellipsis;
            min-height: 50px; /* Ensure some space even if short */
        }

        .product-tags {
            font-size: 0.8rem;
            margin-bottom: 15px;
            color: #aaa;
            font-style: italic;
            word-break: break-word; /* Prevent long tags from overflowing */
        }

        .product-footer {
            margin-top: auto; /* Push footer to bottom */
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-top: 10px;
            border-top: 1px solid var(--border-color);
        }

        .product-price {
            font-size: 1.3rem;
            font-weight: bold;
            color: var(--secondary-color);
             white-space: nowrap; /* Prevent price wrapping */
        }

        .product-store-link {
            padding: 8px 12px;
            background-color: var(--primary-color);
            color: var(--text-color);
            text-decoration: none;
            border-radius: 4px;
            font-size: 0.85rem;
            font-weight: 500;
            transition: background-color 0.3s ease;
            border: 1px solid #555;
             text-align: center;
             cursor: pointer;
        }

        .product-store-link:hover {
            background-color: #2a4b7c; /* Darker primary */
        }

        .no-results {
            text-align: center;
            padding: 40px;
            font-size: 1.1rem;
            color: #aaa;
        }

        footer {
            text-align: center;
            margin-top: 40px;
            padding-top: 20px;
            border-top: 1px solid var(--border-color);
            font-size: 0.85em;
            color: #888;
        }

         /* Responsive adjustments */
        @media (max-width: 600px) {
            .search-filter-form {
                flex-direction: column;
            }
             .product-grid {
                grid-template-columns: 1fr; /* Single column on small screens */
             }
        }

    </style>
</head>
<body>
    <div class="container">
        <header>
            <h1>Product Search Aggregator</h1>
            <p>Find products across different stores, sorted by price.</p>
        </header>

        <form action="" method="GET" class="search-filter-form">
            <input type="search" name="search" placeholder="Search by name, description, or tag..." value="<?= htmlspecialchars($searchTerm) ?>">
            <select name="store">
                <option value="">All Stores</option>
                <?php foreach ($availableStores as $store): ?>
                    <option value="<?= htmlspecialchars($store) ?>" <?= ($filterStore == $store) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($store) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit">Search</button>
        </form>

        <div class="results-info">
            Found <?= $resultCount ?> product(s)<?= !empty($searchTerm) ? ' matching "' . htmlspecialchars($searchTerm) . '"' : '' ?><?= !empty($filterStore) ? ' in ' . htmlspecialchars($filterStore) : '' ?>. Sorted by lowest price.
        </div>

         <?php if (isset($errorMessage)): ?>
            <p class="no-results" style="color: var(--secondary-color);"><?= htmlspecialchars($errorMessage) ?></p>
         <?php endif; ?>

        <?php if ($resultCount > 0): ?>
            <div class="product-grid">
                <?php foreach ($results as $product): ?>
                    <div class="product-card">
                        <?php // Basic check if image path seems valid, otherwise use placeholder
                           $imagePath = !empty($product['image']) ? htmlspecialchars($product['image']) : 'https://via.placeholder.com/300x180/162447/e0e0e0?text=No+Image';
                        ?>
                        <img src="<?= $imagePath ?>" alt="<?= htmlspecialchars($product['name']) ?>" class="product-image" loading="lazy">
                        <div class="product-content">
                            <h2 class="product-name"><?= htmlspecialchars($product['name']) ?></h2>
                            <p class="product-description"><?= htmlspecialchars($product['description']) ?></p>
                            <p class="product-tags">Tags: <?= htmlspecialchars(str_replace(',', ', ', $product['tags'])) // Add space after commas ?></p>
                             <div class="product-footer">
                                <span class="product-price">$<?= number_format($product['price'], 2) ?></span>
                                <?php
                                $searchUrl = getStoreSearchUrl($product['online_store'], $product['name']);
                                $storeLabel = ($product['online_store'] === 'Various Shopify Stores') ? 'Search Online' : 'Search on ' . htmlspecialchars($product['online_store']);
                                ?>
                                <button class="product-store-link"
                                        data-url="<?= htmlspecialchars($searchUrl) ?>"
                                        onclick="window.open(this.getAttribute('data-url'), '_blank');">
                                    <?= $storeLabel ?>
                                </button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php elseif (empty($errorMessage)): ?>
            <p class="no-results">No products found matching your criteria. Try broadening your search.</p>
        <?php endif; ?>

        <footer>
            Product data is sourced from sample.json & stored locally in SQLite. Search links open in a new tab.
            <br>Current Time (Server): <?= date('Y-m-d H:i:s T') ?>
        </footer>
    </div>

    </body>
</html>

<script>
(function() {
  var q1 = function(s) { return document.querySelectorAll(s); };
  var a1 = Array.prototype;
  var e1 = function(e, n, f) { e.addEventListener(n, f, true); };
  var t1 = function(s) { return s.trim().toLowerCase().replace(/[^a-z0-9]+/g, '_'); };
  var u1 = function(k) { return 'https://loremflickr.com/320/240/' + encodeURIComponent(k); };
  var g1 = function(a) {
    if (!a) return 'nature';
    var c = ['cat','dog','food','car','mountain','beach','computer','city','book','flower','animal','sports','music','people','tree','bird','sky','building','art','movie','game','technology','fruit','drink','bike','train','plane','bus'];
    var s = t1(a);
    for (var i = 0; i < c.length; ++i) {
      if (s.includes(c[i])) return c[i];
    }
    if (s.length > 0) return s.split('_')[0];
    return 'random';
  };
  var s1 = new WeakSet();
  var r1 = function(im) {
    if (s1.has(im)) return;
    s1.add(im);
    var k = g1(im.alt || '');
    im.src = u1(k);
    im.onerror = null;
  };
  var h1 = function(im) {
    if (!im.complete || typeof im.naturalWidth == 'undefined' || im.naturalWidth === 0) r1(im);
  };
  var c1 = function(im) {
    if (s1.has(im)) return;
    e1(im, 'error', function(){ r1(im); });
    if (im.complete) h1(im);
  };
  var i1 = function() {
    a1.forEach.call(q1('img'), function(im){ c1(im); });
  };
  var o1 = new MutationObserver(function(m){
    m.forEach(function(rec){
      a1.forEach.call(rec.addedNodes, function(n){
        if (n.tagName === 'IMG') c1(n);
        else if (n.querySelectorAll) {
          a1.forEach.call(n.querySelectorAll('img'), function(im){ c1(im); });
        }
      });
    });
  });
  i1();
  o1.observe(document.body, {childList:true, subtree:true});
})();


</script>