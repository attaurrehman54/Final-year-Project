<?php
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}
define('DB_HOST', 'localhost');
define('DB_NAME', 'product_catalog');
define('DB_USER', 'root');
define('DB_PASS', 'root');
define('PRODUCTS_PER_PAGE', 12);
define('RELATED_PRODUCTS_LIMIT', 5);
define('ADMIN_ACCESS_PARAMETER', 'admin_mode');
define('AD_INJECTION_INTERVAL', 6);
define('UPLOAD_DIR', 'uploads/');
define('DEFAULT_ADMIN_USERNAME', 'admin');
define('DEFAULT_ADMIN_PASSWORD', 'password123');
if (!is_dir(UPLOAD_DIR)) {
    mkdir(UPLOAD_DIR, 0755, true);
}
function _t(string $text): string
{
    return $text;
}
function getDbConnection(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $host = DB_HOST;
    $db_name = DB_NAME;
    $user = DB_USER;
    $pass = DB_PASS;
    $charset = 'utf8mb4';
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    try {
        $pdo_temp = new PDO("mysql:host=$host;charset=$charset", $user, $pass, $options);
        $pdo_temp->exec("CREATE DATABASE IF NOT EXISTS `$db_name`");
        $dsn = "mysql:host=$host;dbname=$db_name;charset=$charset";
        $pdo = new PDO($dsn, $user, $pass, $options);
        setupDatabase($pdo);
        return $pdo;
    } catch (PDOException $e) {
        log_to_file("CRITICAL DB CONNECTION/SETUP ERROR: " . $e->getMessage());
        die(_t('DB Connection Error:') . ' ' . $e->getMessage());
    }
}
function setupDatabase(PDO $pdo): void
{
    try {
        log_to_file("Attempting to set up database tables...");
        $pdo->exec("CREATE TABLE IF NOT EXISTS products (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            description TEXT,
            tags VARCHAR(255),
            image VARCHAR(255),
            price DECIMAL(10, 2),
            online_store VARCHAR(255),
            fake_rating DECIMAL(2, 1) DEFAULT 0.0
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ads (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            image_url VARCHAR(255) NOT NULL,
            target_url VARCHAR(255) NOT NULL,
            is_active TINYINT(1) DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(50) DEFAULT 'user',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS saved_filters (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            filter_name VARCHAR(255) NOT NULL,
            filter_params JSON NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            UNIQUE (user_id, filter_name)
        )");
        log_to_file("Tables 'products', 'ads', 'users', 'saved_filters' created or already exist.");
        $stmt = $pdo->query("SELECT COUNT(*) FROM users");
        if ($stmt->fetchColumn() == 0) {
            log_to_file("Users table is empty. Creating default admin user.");
            $adminPasswordHash = password_hash(DEFAULT_ADMIN_PASSWORD, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO users (username, password_hash, role) VALUES (:username, :password_hash, 'admin')");
            $stmt->bindValue(':username', DEFAULT_ADMIN_USERNAME);
            $stmt->bindValue(':password_hash', $adminPasswordHash);
            $stmt->execute();
            log_to_file("Default admin user created.");
        }
    } catch (PDOException $e) {
        $errorMessage = "FATAL: Database table setup failed: " . $e->getMessage();
        log_to_file($errorMessage);
        die($errorMessage);
    }
}
function importDataIfNeeded(PDO $pdo, string $jsonFile): void
{
    try {
        $checkStmt = $pdo->query("SELECT COUNT(*) FROM products");
        $needsImport = ($checkStmt->fetchColumn() == 0);
        if ($needsImport && file_exists($jsonFile)) {
            $jsonData = file_get_contents($jsonFile);
            $products = json_decode($jsonData, true);
            if (is_array($products)) {
                $pdo->beginTransaction();
                $insertSql = "INSERT INTO products (id, name, description, tags, image, price, online_store, fake_rating) VALUES (:id, :name, :description, :tags, :image, :price, :online_store, :fake_rating) ON DUPLICATE KEY UPDATE name=VALUES(name), description=VALUES(description), tags=VALUES(tags), image=VALUES(image), price=VALUES(price), online_store=VALUES(online_store), fake_rating=VALUES(fake_rating)";
                $stmt = $pdo->prepare($insertSql);
                foreach ($products as $product) {
                    $id = $product['id'] ?? null;
                    if ($id === null) continue;
                    $price = isset($product['price']) ? (float)str_replace(['$', ','], '', $product['price']) : 0.0;
                    $tags = isset($product['tags']) && is_array($product['tags']) ? implode(',', array_map('trim', array_filter($product['tags']))) : '';
                    $fakeRating = round(
                        (
                            (($id % 15) / 14.0 * 2.0) +
                            ($price > 100 ? 1.5 : ($price > 50 ? 1.0 : 0.5)) +
                            1.5
                        ),
                        1
                    );
                    $fakeRating = max(1.0, min(5.0, $fakeRating));
                    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
                    $stmt->bindValue(':name', $product['name'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':description', $product['description'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':tags', $tags, PDO::PARAM_STR);
                    $stmt->bindValue(':image', $product['image'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':price', $price);
                    $stmt->bindValue(':online_store', $product['online_store'] ?? '', PDO::PARAM_STR);
                    $stmt->bindValue(':fake_rating', $fakeRating);
                    $stmt->execute();
                }
                $pdo->commit();
            } else {
                error_log(_t('Error decoding JSON:') . ' ' . $jsonFile);
            }
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log(_t('Data Import/Migration Error:') . ' ' . $e->getMessage());
    }
}
function getStoreSearchUrl(string $storeName, string $productName): string
{
    $encodedProductName = urlencode($productName);
    switch ($storeName) {
        case 'Daraz.pk':
            return "https://www.daraz.pk/catalog/?q={$encodedProductName}&sort=priceasc";
        case 'Temu':
            return "https://www.temu.com/search_result.html?search_key={$encodedProductName}&sort=p_asc";
        case 'Various Shopify Stores':
            return "https://www.google.com/search?tbm=shop&q={$encodedProductName}";
        default:
            return "https://www.google.com/search?q={$encodedProductName}+" . urlencode($storeName);
    }
}
function sanitize_output(?string $string): string
{
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}
function getAllTags(PDO $pdo): array
{
    try {
        $stmt = $pdo->query("SELECT tags FROM products WHERE tags IS NOT NULL AND tags != ''");
        $allTags = [];
        while ($tagString = $stmt->fetch(PDO::FETCH_COLUMN)) {
            if ($tagString) {
                $tags = explode(',', $tagString);
                foreach ($tags as $tag) {
                    $trimmedTag = trim($tag);
                    if (!empty($trimmedTag)) {
                        $allTags[$trimmedTag] = true;
                    }
                }
            }
        }
        ksort($allTags);
        return array_keys($allTags);
    } catch (PDOException $e) {
        error_log(_t('Error fetching tags:') . ' ' . $e->getMessage());
        return [];
    }
}
function highlightTerm(?string $text, ?string $term): string
{
    if (empty($term) || empty($text)) {
        return $text ?? '';
    }
    return preg_replace('/(' . preg_quote($term, '/') . ')/i', '<mark class="highlight">$1</mark>', $text);
}
function levenshtein_distance(string $s1, string $s2): int
{
    return function_exists('levenshtein') ? levenshtein($s1, $s2) : 999;
}
function generate_csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}
function validate_csrf_token(string $token): bool
{
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}
function log_to_file(string $message): void
{
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents('error.txt', "[$timestamp] " . $message . "\n", FILE_APPEND);
}
function handleLoginLogout(PDO $pdo): ?string
{
    $loginMessage = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $csrf_token = $_POST['csrf_token'] ?? '';
        log_to_file("Login attempt for user: '$username'");
        if (!validate_csrf_token($csrf_token)) {
            $loginMessage = _t('Invalid credentials.');
            log_to_file("Login failed: CSRF token mismatch.");
            return $loginMessage;
        }
        try {
            $stmt = $pdo->prepare("SELECT id, password_hash, role FROM users WHERE username = :username");
            $stmt->bindValue(':username', $username);
            $stmt->execute();
            $user = $stmt->fetch();
            if ($user) {
                log_to_file("User '$username' found in DB. DB Hash: " . $user['password_hash']);
                if (password_verify($password, $user['password_hash'])) {
                    log_to_file("Password verification successful for '$username'.");
                    $_SESSION['is_admin'] = ($user['role'] === 'admin');
                    $_SESSION['user_id'] = $user['id'];
                    session_regenerate_id(true);
                    header("Location: ?" . ADMIN_ACCESS_PARAMETER . "=true");
                    exit;
                } else {
                    log_to_file("Password verification FAILED for '$username'. Submitted password: '$password'");
                    $loginMessage = _t('Invalid credentials.');
                }
            } else {
                log_to_file("Login failed: User '$username' not found in the database.");
                $loginMessage = _t('Invalid credentials.');
            }
        } catch (PDOException $e) {
            log_to_file("Login DB Error: " . $e->getMessage());
            $loginMessage = _t('Invalid credentials.');
        }
    }
    if (isset($_GET['action']) && $_GET['action'] === 'logout') {
        session_destroy();
        header("Location: ?");
        exit;
    }
    return $loginMessage;
}
function handleAdminActions(PDO $pdo, string $uploadDir): array
{
    $message = '';
    $error = false;
    $csrf_token = generate_csrf_token();
    $userId = $_SESSION['user_id'] ?? null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
        if (!isset($_POST['csrf_token']) || !validate_csrf_token($_POST['csrf_token'])) {
            $message = 'Security error: Invalid request token.';
            $error = true;
            error_log("CSRF token mismatch on admin action: " . $_POST['action']);
        } else {
            switch ($_POST['action']) {
                case 'save_ad':
                    $adId = isset($_POST['ad_id']) && $_POST['ad_id'] !== '' ? filter_var($_POST['ad_id'], FILTER_VALIDATE_INT) : null;
                    $title = trim($_POST['title'] ?? '');
                    $imageUrl = trim($_POST['image_url'] ?? '');
                    $targetUrl = filter_var(trim($_POST['target_url'] ?? ''), FILTER_VALIDATE_URL);
                    $isActive = isset($_POST['is_active']) ? 1 : 0;
                    if (empty($title) || empty($imageUrl) || $targetUrl === false) {
                        $message = _t('Error: Title, valid Image URL, and valid Target URL are required.');
                        $error = true;
                    } else {
                        try {
                            if ($adId) {
                                $sql = "UPDATE ads SET title = :title, image_url = :image_url, target_url = :target_url, is_active = :is_active WHERE id = :id";
                                $stmt = $pdo->prepare($sql);
                                $stmt->bindParam(':id', $adId, PDO::PARAM_INT);
                                $message = _t('Ad updated successfully.');
                            } else {
                                $sql = "INSERT INTO ads (title, image_url, target_url, is_active) VALUES (:title, :image_url, :target_url, :is_active)";
                                $stmt = $pdo->prepare($sql);
                                $message = _t('Ad added successfully.');
                            }
                            $stmt->bindParam(':title', $title, PDO::PARAM_STR);
                            $stmt->bindParam(':image_url', $imageUrl, PDO::PARAM_STR);
                            $stmt->bindParam(':target_url', $targetUrl, PDO::PARAM_STR);
                            $stmt->bindParam(':is_active', $isActive, PDO::PARAM_INT);
                            $stmt->execute();
                        } catch (PDOException $e) {
                            $message = _t('Database error saving ad:') . ' ' . $e->getMessage();
                            $error = true;
                        }
                    }
                    break;
                case 'delete_ad':
                    $adId = filter_var($_POST['ad_id'] ?? 0, FILTER_VALIDATE_INT);
                    if ($adId > 0) {
                        try {
                            $stmt = $pdo->prepare("DELETE FROM ads WHERE id = :id");
                            $stmt->bindParam(':id', $adId, PDO::PARAM_INT);
                            $stmt->execute();
                            $message = _t('Ad deleted successfully.');
                        } catch (PDOException $e) {
                            $message = _t('Database error deleting ad:') . ' ' . $e->getMessage();
                            $error = true;
                        }
                    } else {
                        $message = _t('Invalid Ad ID for deletion.');
                        $error = true;
                    }
                    break;
                case 'toggle_ad_status':
                    $adId = filter_var($_POST['ad_id'] ?? 0, FILTER_VALIDATE_INT);
                    if ($adId > 0) {
                        try {
                            $fetchStmt = $pdo->prepare("SELECT is_active FROM ads WHERE id = :id");
                            $fetchStmt->bindParam(':id', $adId, PDO::PARAM_INT);
                            $fetchStmt->execute();
                            $currentStatus = $fetchStmt->fetchColumn();
                            if ($currentStatus !== false) {
                                $newStatus = $currentStatus == 1 ? 0 : 1;
                                $updateStmt = $pdo->prepare("UPDATE ads SET is_active = :status WHERE id = :id");
                                $updateStmt->bindParam(':status', $newStatus, PDO::PARAM_INT);
                                $updateStmt->bindParam(':id', $adId, PDO::PARAM_INT);
                                $updateStmt->execute();
                                $message = _t('Ad status updated successfully.');
                            } else {
                                $message = _t('Ad not found.');
                                $error = true;
                            }
                        } catch (PDOException $e) {
                            $message = _t('Database error updating ad status:') . ' ' . $e->getMessage();
                            $error = true;
                        }
                    } else {
                        $message = _t('Invalid Ad ID for toggling status.');
                        $error = true;
                    }
                    break;
                case 'save_product':
                    $productId = isset($_POST['product_id']) && $_POST['product_id'] !== '' ? filter_var($_POST['product_id'], FILTER_VALIDATE_INT) : null;
                    $name = trim($_POST['name'] ?? '');
                    $description = trim($_POST['description'] ?? '');
                    $tags = trim($_POST['tags'] ?? '');
                    $price = filter_var($_POST['price'] ?? '', FILTER_VALIDATE_FLOAT);
                    $onlineStore = trim($_POST['online_store'] ?? '');
                    $fakeRating = filter_var($_POST['fake_rating'] ?? '', FILTER_VALIDATE_FLOAT);
                    $imagePath = $_POST['current_image'] ?? '';
                    if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] === UPLOAD_ERR_OK) {
                        $file = $_FILES['image_file'];
                        $fileName = basename($file['name']);
                        $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                        $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];
                        $maxFileSize = 2 * 1024 * 1024;
                        if ($file['size'] > $maxFileSize) {
                            $message = _t('File size exceeds limit (2MB).');
                            $error = true;
                        } elseif (!in_array($fileExtension, $allowedExtensions)) {
                            $message = _t('Invalid file type.');
                            $error = true;
                        } else {
                            $newFileName = uniqid('prod_') . '.' . $fileExtension;
                            $destination = $uploadDir . $newFileName;
                            if (move_uploaded_file($file['tmp_name'], $destination)) {
                                if ($imagePath && strpos($imagePath, 'placeholder.com') === false && file_exists($imagePath)) {
                                    unlink($imagePath);
                                }
                                $imagePath = $destination;
                            } else {
                                $message = _t('Failed to move uploaded file.');
                                $error = true;
                            }
                        }
                    } elseif (isset($_POST['remove_image']) && $_POST['remove_image'] === '1') {
                        if ($imagePath && strpos($imagePath, 'placeholder.com') === false && file_exists($imagePath)) {
                            unlink($imagePath);
                        }
                        $imagePath = '';
                    }
                    if (empty($name) || $price === false || $onlineStore === '') {
                        $message = _t('Error: Name, Price, and Store are required.');
                        $error = true;
                    } else {
                        try {
                            if ($productId) {
                                $sql = "UPDATE products SET name = :name, description = :description, tags = :tags, image = :image, price = :price, online_store = :online_store, fake_rating = :fake_rating WHERE id = :id";
                                $stmt = $pdo->prepare($sql);
                                $stmt->bindParam(':id', $productId, PDO::PARAM_INT);
                                $message = _t('Product updated successfully.');
                            } else {
                                $sql = "INSERT INTO products (name, description, tags, image, price, online_store, fake_rating) VALUES (:name, :description, :tags, :image, :price, :online_store, :fake_rating)";
                                $stmt = $pdo->prepare($sql);
                                $message = _t('Product added successfully.');
                            }
                            $stmt->bindParam(':name', $name, PDO::PARAM_STR);
                            $stmt->bindParam(':description', $description, PDO::PARAM_STR);
                            $stmt->bindParam(':tags', $tags, PDO::PARAM_STR);
                            $stmt->bindParam(':image', $imagePath, PDO::PARAM_STR);
                            $stmt->bindParam(':price', $price);
                            $stmt->bindParam(':online_store', $onlineStore, PDO::PARAM_STR);
                            $stmt->bindParam(':fake_rating', $fakeRating);
                            $stmt->execute();
                        } catch (PDOException $e) {
                            $message = _t('Database error saving product:') . ' ' . $e->getMessage();
                            $error = true;
                        }
                    }
                    break;
                case 'delete_product':
                    $productId = filter_var($_POST['product_id'] ?? 0, FILTER_VALIDATE_INT);
                    if ($productId > 0) {
                        try {
                            $stmt = $pdo->prepare("SELECT image FROM products WHERE id = :id");
                            $stmt->bindParam(':id', $productId, PDO::PARAM_INT);
                            $stmt->execute();
                            $imageToDelete = $stmt->fetchColumn();
                            $stmt = $pdo->prepare("DELETE FROM products WHERE id = :id");
                            $stmt->bindParam(':id', $productId, PDO::PARAM_INT);
                            $stmt->execute();
                            $message = _t('Product deleted successfully.');
                            if ($imageToDelete && strpos($imageToDelete, 'placeholder.com') === false && file_exists($imageToDelete)) {
                                unlink($imageToDelete);
                            }
                        } catch (PDOException $e) {
                            $message = _t('Database error deleting product:') . ' ' . $e->getMessage();
                            $error = true;
                        }
                    } else {
                        $message = _t('Invalid Product ID for deletion.');
                        $error = true;
                    }
                    break;
                case 'backup_db':
                    try {
                        $backupFileName = 'product_catalog_backup_' . date('Ymd_His') . '.sql';
                        $command = sprintf(
                            'mysqldump -h%s -u%s -p%s %s > %s',
                            escapeshellarg(DB_HOST),
                            escapeshellarg(DB_USER),
                            escapeshellarg(DB_PASS),
                            escapeshellarg(DB_NAME),
                            escapeshellarg($backupFileName)
                        );
                        exec($command, $output, $return_var);
                        if ($return_var === 0) {
                            $message = _t('Database backup created successfully.');
                            header('Content-Type: application/octet-stream');
                            header('Content-Disposition: attachment; filename="' . $backupFileName . '"');
                            header('Content-Length: ' . filesize($backupFileName));
                            readfile($backupFileName);
                            unlink($backupFileName);
                            exit;
                        } else {
                            $message = _t('Error during backup:') . ' ' . implode("\n", $output);
                            $error = true;
                        }
                    } catch (Exception $e) {
                        $message = _t('Error during backup:') . ' ' . $e->getMessage();
                        $error = true;
                    }
                    break;
                case 'restore_db':
                    if (isset($_FILES['restore_file']) && $_FILES['restore_file']['error'] === UPLOAD_ERR_OK) {
                        $file = $_FILES['restore_file'];
                        $fileExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                        if ($fileExtension !== 'sql') {
                            $message = _t('Invalid file type. Please upload a .sql file.');
                            $error = true;
                        } else {
                            $tempFilePath = $file['tmp_name'];
                            $command = sprintf(
                                'mysql -h%s -u%s -p%s %s < %s',
                                escapeshellarg(DB_HOST),
                                escapeshellarg(DB_USER),
                                escapeshellarg(DB_PASS),
                                escapeshellarg(DB_NAME),
                                escapeshellarg($tempFilePath)
                            );
                            exec($command, $output, $return_var);
                            if ($return_var === 0) {
                                $message = _t('Database restore successful.');
                            } else {
                                $message = _t('Error during restore:') . ' ' . implode("\n", $output);
                                $error = true;
                            }
                            unlink($tempFilePath);
                        }
                    } else {
                        $message = _t('File upload error.');
                        $error = true;
                    }
                    break;
                case 'save_filter':
                    $filterName = trim($_POST['filter_name'] ?? '');
                    $filterParams = json_decode($_POST['filter_params'] ?? '{}', true);
                    if (empty($filterName) || !is_array($filterParams) || $userId === null) {
                        $message = _t('Error: Invalid filter name or parameters.');
                        $error = true;
                        break;
                    }
                    try {
                        $stmt = $pdo->prepare("INSERT INTO saved_filters (user_id, filter_name, filter_params) VALUES (:user_id, :filter_name, :filter_params) ON DUPLICATE KEY UPDATE filter_params = VALUES(filter_params)");
                        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
                        $stmt->bindValue(':filter_name', $filterName, PDO::PARAM_STR);
                        $stmt->bindValue(':filter_params', json_encode($filterParams), PDO::PARAM_STR);
                        $stmt->execute();
                        $message = _t('Filter saved successfully.');
                    } catch (PDOException $e) {
                        $message = _t('Database error saving filter:') . ' ' . $e->getMessage();
                        $error = true;
                    }
                    break;
                case 'delete_filter':
                    $filterId = filter_var($_POST['filter_id'] ?? 0, FILTER_VALIDATE_INT);
                    if ($filterId <= 0 || $userId === null) {
                        $message = _t('Error: Invalid filter ID.');
                        $error = true;
                        break;
                    }
                    try {
                        $stmt = $pdo->prepare("DELETE FROM saved_filters WHERE id = :id AND user_id = :user_id");
                        $stmt->bindValue(':id', $filterId, PDO::PARAM_INT);
                        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
                        $stmt->execute();
                        if ($stmt->rowCount() > 0) {
                            $message = _t('Filter deleted successfully.');
                        } else {
                            $message = _t('Filter not found or unauthorized.');
                            $error = true;
                        }
                    } catch (PDOException $e) {
                        $message = _t('Database error deleting filter:') . ' ' . $e->getMessage();
                        $error = true;
                    }
                    break;
                case 'change_password':
                    $currentPassword = $_POST['current_password'] ?? '';
                    $newPassword = $_POST['new_password'] ?? '';
                    $confirmPassword = $_POST['confirm_password'] ?? '';
                    if (empty($currentPassword) || empty($newPassword) || empty($confirmPassword)) {
                        $message = _t('All password fields are required.');
                        $error = true;
                        break;
                    }
                    if ($newPassword !== $confirmPassword) {
                        $message = _t('New password and confirmation do not match.');
                        $error = true;
                        break;
                    }
                    if (strlen($newPassword) < 8) {
                        $message = _t('New password must be at least 8 characters long.');
                        $error = true;
                        break;
                    }
                    try {
                        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = :user_id");
                        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
                        $stmt->execute();
                        $user = $stmt->fetch();
                        if ($user && password_verify($currentPassword, $user['password_hash'])) {
                            $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);
                            $updateStmt = $pdo->prepare("UPDATE users SET password_hash = :new_hash WHERE id = :user_id");
                            $updateStmt->bindValue(':new_hash', $newPasswordHash);
                            $updateStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
                            $updateStmt->execute();
                            $message = _t('Password changed successfully.');
                        } else {
                            $message = _t('Invalid current password.');
                            $error = true;
                        }
                    } catch (PDOException $e) {
                        $message = _t('Database error changing password:') . ' ' . $e->getMessage();
                        $error = true;
                    }
                    break;
            }
        }
    }
    $ads = [];
    try {
        $ads = $pdo->query("SELECT * FROM ads ORDER BY created_at DESC")->fetchAll();
    } catch (PDOException $e) {
        $message = ($message ? $message . ' ' : '') . _t('Error fetching ads:') . ' ' . $e->getMessage();
        $error = true;
    }
    $products = [];
    try {
        $products = $pdo->query("SELECT * FROM products ORDER BY id DESC")->fetchAll();
    } catch (PDOException $e) {
        $message = ($message ? $message . ' ' : '') . _t('Error fetching products:') . ' ' . $e->getMessage();
        $error = true;
    }
    $savedFilters = [];
    if ($userId !== null) {
        try {
            $stmt = $pdo->prepare("SELECT id, filter_name, filter_params FROM saved_filters WHERE user_id = :user_id ORDER BY filter_name ASC");
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->execute();
            $savedFilters = $stmt->fetchAll();
        } catch (PDOException $e) {
            $message = ($message ? $message . ' ' : '') . _t('Error fetching saved filters:') . ' ' . $e->getMessage();
            $error = true;
        }
    }
    return ['message' => $message, 'error' => $error, 'ads' => $ads, 'products' => $products, 'saved_filters' => $savedFilters, 'csrf_token' => $csrf_token];
}
$action = $_REQUEST['action'] ?? null;
$pdo = getDbConnection();
importDataIfNeeded($pdo, 'sample.json');
$loginMessage = handleLoginLogout($pdo);
$isAdminLoggedIn = isset($_SESSION['is_admin']) && $_SESSION['is_admin'] === true;
$showAdminArea = $isAdminLoggedIn && isset($_GET[ADMIN_ACCESS_PARAMETER]) && $_GET[ADMIN_ACCESS_PARAMETER] === 'true';
$isAjax = isset($_REQUEST['ajax']) && $_REQUEST['ajax'] == '1';
$adminData = ['message' => $loginMessage ?? '', 'error' => !empty($loginMessage), 'ads' => [], 'products' => [], 'saved_filters' => [], 'csrf_token' => generate_csrf_token()];
if ($showAdminArea) {
    $adminData = handleAdminActions($pdo, UPLOAD_DIR);
    if (empty($adminData['message']) && !empty($loginMessage)) {
        $adminData['message'] = $loginMessage;
        $adminData['error'] = true;
    }
}
if ($isAjax && $action === 'autocomplete') {
    header('Content-Type: application/json');
    $query = isset($_GET['query']) ? trim($_GET['query']) : '';
    $suggestions = [];
    if (strlen($query) >= 2) {
        $sql = "SELECT name FROM products WHERE LOWER(name) LIKE :query LIMIT 10";
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':query', strtolower($query) . '%', PDO::PARAM_STR);
        $stmt->execute();
        $suggestions = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
    echo json_encode($suggestions);
    exit;
}
$params = $_GET;
$searchTerm = isset($params['search']) ? trim($params['search']) : '';
$filterStore = isset($params['store']) ? $params['store'] : '';
$filterTags = isset($params['tags']) && is_array($params['tags']) ? array_filter(array_map('trim', $params['tags'])) : [];
$minPrice = isset($params['min_price']) && $params['min_price'] !== '' ? filter_var($params['min_price'], FILTER_VALIDATE_FLOAT) : null;
$maxPrice = isset($params['max_price']) && $params['max_price'] !== '' ? filter_var($params['max_price'], FILTER_VALIDATE_FLOAT) : null;
$sortOrder = isset($params['sort']) ? $params['sort'] : 'price_asc';
$currentPage = isset($params['page']) && filter_var($params['page'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ? (int)$params['page'] : 1;
$results = [];
$totalResults = 0;
$totalPages = 1;
$relatedProducts = [];
$didYouMeanSuggestions = [];
$errorMessage = '';
$activeAds = [];
if (!$showAdminArea) {
    $baseSql = "FROM products WHERE 1=1";
    $queryParams = [];
    $whereClauses = [];
    if (!empty($searchTerm)) {
        $whereClauses[] = "(LOWER(name) LIKE :search_name OR LOWER(description) LIKE :search_desc)";
        $searchPattern = '%' . strtolower($searchTerm) . '%';
        $queryParams[':search_name'] = $searchPattern;
        $queryParams[':search_desc'] = $searchPattern;
    }
    if (!empty($filterStore)) {
        $whereClauses[] = "online_store = :store";
        $queryParams[':store'] = $filterStore;
    }
    if ($minPrice !== null && $minPrice !== false) {
        $whereClauses[] = "price >= :min_price";
        $queryParams[':min_price'] = $minPrice;
    }
    if ($maxPrice !== null && $maxPrice !== false) {
        $whereClauses[] = "price <= :max_price";
        $queryParams[':max_price'] = $maxPrice;
    }
    if (!empty($filterTags)) {
        $tagConditions = [];
        foreach ($filterTags as $index => $tag) {
            $placeholder = ':tag' . $index;
            $tagConditions[] = "FIND_IN_SET(:tag" . $index . ", tags)";
            $queryParams[$placeholder] = $tag;
        }
        if (!empty($tagConditions)) {
            $whereClauses[] = "(" . implode(' AND ', $tagConditions) . ")";
        }
    }
    $whereSql = !empty($whereClauses) ? " AND " . implode(" AND ", $whereClauses) : "";
    $countSql = "SELECT COUNT(*) " . $baseSql . $whereSql;
    try {
        $countStmt = $pdo->prepare($countSql);
        foreach ($queryParams as $key => $val) {
            $type = (strpos($key, 'price') !== false) ? PDO::PARAM_STR : PDO::PARAM_STR;
            $countStmt->bindValue($key, $val, $type);
        }
        $countStmt->execute();
        $totalResults = (int)$countStmt->fetchColumn();
        if ($totalResults === 0 && !empty($searchTerm)) {
            if (function_exists('levenshtein')) {
                $potentialSql = "SELECT name FROM products WHERE LOWER(name) LIKE :first_letter_wildcard LIMIT 500";
                $potentialStmt = $pdo->prepare($potentialSql);
                $potentialStmt->bindValue(':first_letter_wildcard', strtolower(substr($searchTerm, 0, 1)) . '%', PDO::PARAM_STR);
                $potentialStmt->execute();
                $potentialNames = $potentialStmt->fetchAll(PDO::FETCH_COLUMN);
                $threshold = 3;
                $closestMatches = [];
                foreach ($potentialNames as $name) {
                    $distance = levenshtein(strtolower($searchTerm), strtolower($name));
                    if ($distance > 0 && $distance <= $threshold) {
                        $closestMatches[$name] = $distance;
                    }
                }
                asort($closestMatches);
                $didYouMeanSuggestions = array_slice(array_keys($closestMatches), 0, 3);
            }
        }
    } catch (PDOException $e) {
        $totalResults = 0;
        $errorMessage = _t('Error counting results:') . ' ' . $e->getMessage();
        error_log($errorMessage);
    }
    $totalPages = $totalResults > 0 ? ceil($totalResults / PRODUCTS_PER_PAGE) : 1;
    $currentPage = max(1, min($currentPage, $totalPages));
    $offset = ($currentPage - 1) * PRODUCTS_PER_PAGE;
    $orderBy = match ($sortOrder) {
        'price_desc' => "ORDER BY price DESC",
        'name_asc' => "ORDER BY LOWER(name) ASC",
        'name_desc' => "ORDER BY LOWER(name) DESC",
        default => "ORDER BY price ASC",
    };
    $selectSql = "SELECT * " . $baseSql . $whereSql . " " . $orderBy . " LIMIT :limit OFFSET :offset";
    $queryParams[':limit'] = PRODUCTS_PER_PAGE;
    $queryParams[':offset'] = $offset;
    try {
        $stmt = $pdo->prepare($selectSql);
        foreach ($queryParams as $key => $val) {
            if ($key === ':limit' || $key === ':offset') {
                $stmt->bindValue($key, (int)$val, PDO::PARAM_INT);
            } else {
                $stmt->bindValue($key, $val, PDO::PARAM_STR);
            }
        }
        log_to_file("Executing search query. SQL: $selectSql");
        log_to_file("Parameters: " . json_encode($queryParams));
        $stmt->execute();
        $results = $stmt->fetchAll();
    } catch (PDOException $e) {
        $results = [];
        $errorMessage = _t('Error fetching results:') . ' ' . $e->getMessage();
        log_to_file("FATAL: " . $errorMessage);
        log_to_file("Failing SQL: " . $selectSql);
        log_to_file("Failing Params: " . json_encode($queryParams));
    }
    if (!empty($results)) {
        $currentResultTags = [];
        $currentResultIds = [];
        foreach (array_slice($results, 0, 3) as $res) {
            $currentResultIds[] = $res['id'];
            if (!empty($res['tags'])) {
                $tags = explode(',', $res['tags']);
                foreach ($tags as $tag) {
                    $trimmedTag = trim($tag);
                    if (!empty($trimmedTag)) {
                        $currentResultTags[$trimmedTag] = true;
                    }
                }
            }
        }
        $currentResultTags = array_keys(array_filter($currentResultTags));
        if (!empty($currentResultTags) && !empty($currentResultIds)) {
            $relatedParams = [];
            $idPlaceholders = [];
            foreach ($currentResultIds as $i => $id) {
                $key = ':id' . $i;
                $idPlaceholders[] = $key;
                $relatedParams[$key] = $id;
            }
            $idInClause = implode(',', $idPlaceholders);
            $tagConditions = [];
            foreach ($currentResultTags as $index => $tag) {
                $placeholder = ':related_tag' . $index;
                $tagConditions[] = "FIND_IN_SET({$placeholder}, tags)";
                $relatedParams[$placeholder] = $tag;
            }
            $relatedSql = "SELECT * FROM products WHERE id NOT IN ({$idInClause}) AND (" . implode(' OR ', $tagConditions) . ") ORDER BY RAND() LIMIT :limit";
            $relatedParams[':limit'] = RELATED_PRODUCTS_LIMIT;
            try {
                $relatedStmt = $pdo->prepare($relatedSql);
                $relatedStmt->execute($relatedParams);
                $relatedProducts = $relatedStmt->fetchAll();
            } catch (PDOException $e) {
                error_log(_t('Error fetching related products:') . ' ' . $e->getMessage());
                $relatedProducts = [];
            }
        }
    }
    try {
        $adStmt = $pdo->query("SELECT * FROM ads WHERE is_active = 1 ORDER BY RAND()");
        $activeAds = $adStmt->fetchAll();
    } catch (PDOException $e) {
        error_log(_t('Error fetching ads:') . ' ' . $e->getMessage());
        $activeAds = [];
    }
}
function renderStarRating(float $rating): string
{
    $fullStars = floor($rating);
    $halfStar = ($rating - $fullStars) >= 0.5;
    $emptyStars = 5 - $fullStars - ($halfStar ? 1 : 0);
    $html = '<span class="star-rating" aria-label="Rating: ' . number_format($rating, 1) . ' out of 5 stars">';
    $html .= str_repeat('<span class="star full" aria-hidden="true">&#9733;</span>', $fullStars);
    if ($halfStar) {
        $html .= '<span class="star half" aria-hidden="true">&#9733;</span>';
    }
    $html .= str_repeat('<span class="star empty" aria-hidden="true">&#9734;</span>', $emptyStars);
    $html .= '</span> <span class="rating-value">(' . number_format($rating, 1) . ')</span>';
    return $html;
}
function renderAdCard(array $ad): string
{
    ob_start(); ?>
    <div class="product-card ad-card" style="background-image: url('<?= sanitize_output($ad['image_url'] ?? '') ?>');">
        <span class="ad-label"><?= _t('Ad') ?></span>
        <a href="<?= sanitize_output($ad['target_url'] ?? '#') ?>" target="_blank" rel="noopener sponsored" class="ad-card-link" aria-label="Advertisement: <?= sanitize_output($ad['title'] ?? '') ?>">
            <div class="product-content ad-content">
                <h3 class="ad-title-card"><?= sanitize_output($ad['title'] ?? '') ?></h3>
            </div>
        </a>
    </div>
    <?php return ob_get_clean();
}
function renderProductGrid(array $results, string $searchTerm, array $activeAds): string
{
    ob_start();
    $adIndex = 0;
    $productCount = 0;
    if (!empty($results) || !empty($activeAds)): ?>
        <div id="product-grid-items" class="product-grid grid-view">
            <?php foreach ($results as $index => $product):
                $productCount++;
            ?>
                <div class="product-card" role="article" aria-labelledby="product-name-<?= $product['id'] ?>">
                    <?php
                    $imagePath = !empty($product['image']) && (filter_var($product['image'], FILTER_VALIDATE_URL) === false) && file_exists($product['image'])
                        ? sanitize_output($product['image'])
                        : 'https://via.placeholder.com/300x160/1f4068/e0e0e0?text=' . urlencode(_t('No Image'));
                    ?>
                    <img src="<?= $imagePath ?>" alt="<?= sanitize_output($product['name']) ?>" class="product-image" loading="lazy" onerror="this.src='https://via.placeholder.com/300x160/1f4068/e0e0e0?text=<?= urlencode(_t('Img Error')) ?>'; this.onerror=null;">
                    <div class="product-content">
                        <h2 class="product-name" id="product-name-<?= $product['id'] ?>" data-original="<?= sanitize_output($product['name']) ?>">
                            <?= highlightTerm(sanitize_output($product['name']), $searchTerm) ?>
                        </h2>
                        <div class="product-rating" title="<?= number_format($product['fake_rating'] ?? 0.0, 1) ?> / 5.0 Stars" aria-label="Rating: <?= number_format($product['fake_rating'] ?? 0.0, 1) ?> out of 5 stars">
                            <?= renderStarRating($product['fake_rating'] ?? 0.0) ?>
                        </div>
                        <p class="product-description" data-original="<?= sanitize_output($product['description']) ?>">
                            <?= highlightTerm(sanitize_output($product['description']), $searchTerm) ?>
                        </p>
                        <div class="product-tags">
                            <?php $tags = !empty($product['tags']) ? explode(',', $product['tags']) : [];
                            if (!empty($tags)): ?>
                                <span class="tags-label">Tags:</span>
                                <?php foreach ($tags as $tag): $trimmedTag = trim($tag);
                                    if (empty($trimmedTag)) continue; ?>
                                    <span class="tag"><?= sanitize_output($trimmedTag) ?></span>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        <div class="product-footer">
                            <span class="product-price">Rs.<?= number_format($product['price'] ?? 0.0, 2) ?></span>
                            <?php
                            $searchUrl = getStoreSearchUrl($product['online_store'], $product['name']);
                            $storeLabel = ($product['online_store'] === 'Various Shopify Stores') ? _t('Search Online') : sprintf(_t('On %s'), sanitize_output($product['online_store']));
                            ?>
                            <button class="product-store-link" data-url="<?= sanitize_output($searchUrl) ?>" onclick="window.open(this.getAttribute('data-url'), '_blank');" aria-label="Search for <?= sanitize_output($product['name']) ?> on <?= sanitize_output($product['online_store']) ?>">
                                <?= $storeLabel ?> &raquo;
                            </button>
                        </div>
                    </div>
                </div>
            <?php
                if (!empty($activeAds) && ($productCount % AD_INJECTION_INTERVAL === 0)) {
                    if ($adIndex >= count($activeAds)) {
                        $adIndex = 0;
                    }
                    echo renderAdCard($activeAds[$adIndex]);
                    $adIndex++;
                }
            endforeach; ?>
        </div>
    <?php elseif (empty($GLOBALS['didYouMeanSuggestions'])): ?>
        <p class="no-results"><?= _t('No products found matching your criteria.') ?></p>
    <?php endif;
    return ob_get_clean();
}
function renderPagination(int $currentPage, int $totalPages, array $currentParams): string
{
    ob_start();
    if ($totalPages <= 1) {
        return '';
    }
    function getPageLinkQuery(array $params, int $page): string
    {
        $params['page'] = $page;
        unset($params['ajax']);
        unset($params['action']);
        unset($params[ADMIN_ACCESS_PARAMETER]);
        return http_build_query($params);
    }
    $queryStringPrev = $currentPage > 1 ? getPageLinkQuery($currentParams, $currentPage - 1) : '#';
    $queryStringNext = $currentPage < $totalPages ? getPageLinkQuery($currentParams, $currentPage + 1) : '#';
    ?>
    <nav class="pagination" aria-label="Product pagination">
        <a href="?<?= $queryStringPrev ?>" class="page-link prev <?= $currentPage <= 1 ? 'disabled' : '' ?>" data-page="<?= $currentPage - 1 ?>" aria-disabled="<?= $currentPage <= 1 ? 'true' : 'false' ?>">&laquo; <?= _t('Prev') ?></a>
        <?php
        $range = 1;
        $start = max(1, $currentPage - $range);
        $end = min($totalPages, $currentPage + $range);
        if ($start > 1) {
            echo '<a href="?' . getPageLinkQuery($currentParams, 1) . '" class="page-link" data-page="1">1</a>';
        }
        if ($start > 2) {
            echo '<span class="page-link disabled" aria-hidden="true">...</span>';
        }
        for ($i = $start; $i <= $end; $i++):
            $isCurrent = ($i == $currentPage);
            $queryStringPage = getPageLinkQuery($currentParams, $i);
        ?>
            <a href="?<?= $queryStringPage ?>" class="page-link <?= $isCurrent ? 'current-page' : '' ?>" data-page="<?= $i ?>" <?= $isCurrent ? 'aria-current="page"' : '' ?>><?= $i ?></a>
        <?php endfor;
        if ($end < $totalPages - 1) {
            echo '<span class="page-link disabled" aria-hidden="true">...</span>';
        }
        if ($end < $totalPages) {
            echo '<a href="?' . getPageLinkQuery($currentParams, $totalPages) . '" class="page-link" data-page="' . $totalPages . '">' . $totalPages . '</a>';
        }
        ?>
        <a href="?<?= $queryStringNext ?>" class="page-link next <?= $currentPage >= $totalPages ? 'disabled' : '' ?>" data-page="<?= $currentPage + 1 ?>" aria-disabled="<?= $currentPage >= $totalPages ? 'true' : 'false' ?>"><?= _t('Next') ?> &raquo;</a>
    </nav>
<?php return ob_get_clean();
}
function renderRelatedProducts(array $relatedProducts): string
{
    if (empty($relatedProducts)) {
        return '';
    }
    ob_start(); ?>
    <section class="related-products-section" aria-labelledby="related-products-heading">
        <h2 id="related-products-heading"><?= _t('Related Products') ?></h2>
        <div class="related-products-grid">
            <?php foreach ($relatedProducts as $product): ?>
                <div class="related-product-card">
                    <a href="?search=<?= urlencode($product['name']) ?>" class="related-link" title="<?= sanitize_output($product['name']) ?>">
                        <?php
                        $imagePath = !empty($product['image']) && (filter_var($product['image'], FILTER_VALIDATE_URL) === false) && file_exists($product['image'])
                            ? sanitize_output($product['image'])
                            : 'https://via.placeholder.com/150x100/1f4068/e0e0e0?text=' . urlencode(_t('No Image'));
                        ?>
                        <img src="<?= $imagePath ?>" alt="" class="related-image" loading="lazy" onerror="this.src='https://via.placeholder.com/150x100/1f4068/e0e0e0?text=<?= urlencode(_t('Img Error')) ?>'; this.onerror=null;">
                        <span class="related-name"><?= sanitize_output($product['name']) ?></span>
                        <span class="related-price">Rs.<?= number_format($product['price'] ?? 0.0, 2) ?></span>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php return ob_get_clean();
}
function renderAdminArea(array $adminData, string $uploadDir): string
{
    $message = $adminData['message'];
    $error = $adminData['error'];
    $ads = $adminData['ads'];
    $products = $adminData['products'];
    $savedFilters = $adminData['saved_filters'];
    $csrf_token = $adminData['csrf_token'];
    ob_start(); ?>
    <section id="admin-area" class="admin-section visible" aria-labelledby="admin-heading">
        <div class="admin-header">
            <h2 id="admin-heading">Admin: Manage Content</h2>
            <a href="?action=logout" class="logout-btn" title="Logout Admin"><?= _t('Logout') ?> &times;</a>
        </div>
        <?php if ($message): ?>
            <div class="admin-message <?= $error ? 'error' : 'success' ?>" role="alert">
                <?= sanitize_output($message) ?>
            </div>
        <?php endif; ?>
        <div class="admin-tabs" role="tablist">
            <button type="button" role="tab" id="tab-ads" aria-selected="true" aria-controls="panel-ads" class="admin-tab-button active"><?= _t('Admin: Manage Ads') ?></button>
            <button type="button" role="tab" id="tab-products" aria-selected="false" aria-controls="panel-products" class="admin-tab-button"><?= _t('Product Management') ?></button>
            <button type="button" role="tab" id="tab-filters" aria-selected="false" aria-controls="panel-filters" class="admin-tab-button"><?= _t('Saved Filters') ?></button>
            <button type="button" role="tab" id="tab-password" aria-selected="false" aria-controls="panel-password" class="admin-tab-button"><?= _t('Change Password') ?></button>
            <button type="button" role="tab" id="tab-backup" aria-selected="false" aria-controls="panel-backup" class="admin-tab-button"><?= _t('Backup & Restore') ?></button>
        </div>
        <div id="panel-ads" role="tabpanel" aria-labelledby="tab-ads" class="admin-tab-panel active">
            <div class="admin-form-container">
                <h3><?= _t('Add/Edit Ad') ?></h3>
                <form method="POST" action="?<?= ADMIN_ACCESS_PARAMETER ?>=true" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="save_ad">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                    <input type="hidden" id="edit-ad-id" name="ad_id" value="">
                    <div class="form-group">
                        <label for="ad-title"><?= _t('Title:') ?></label>
                        <input type="text" id="ad-title" name="title" required>
                    </div>
                    <div class="form-group">
                        <label for="ad-image-url"><?= _t('Image URL:') ?></label>
                        <input type="text" id="ad-image-url" name="image_url" required placeholder="https://... or uploads/ad.png">
                    </div>
                    <div class="form-group">
                        <label for="ad-target-url"><?= _t('Target URL (Link):') ?></label>
                        <input type="url" id="ad-target-url" name="target_url" required placeholder="https://...">
                    </div>
                    <div class="form-group checkbox-group">
                        <input type="checkbox" id="ad-is-active" name="is_active" value="1" checked>
                        <label for="ad-is-active"><?= _t('Active?') ?></label>
                    </div>
                    <div class="form-actions">
                        <button type="submit" id="save-ad-btn" class="admin-button primary"><?= _t('Save Ad') ?></button>
                        <button type="button" id="cancel-ad-edit-btn" class="admin-button secondary" style="display: none;"><?= _t('Cancel Edit') ?></button>
                    </div>
                </form>
            </div>
            <div class="admin-list-container">
                <h3><?= _t('Existing Ads') ?></h3>
                <?php if (empty($ads)): ?>
                    <p><?= _t('No ads created yet.') ?></p>
                <?php else: ?>
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th><?= _t('Preview') ?></th>
                                    <th><?= _t('Title') ?></th>
                                    <th><?= _t('Status') ?></th>
                                    <th><?= _t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($ads as $ad): ?>
                                    <tr data-ad-id="<?= $ad['id'] ?>"
                                        data-title="<?= sanitize_output($ad['title']) ?>"
                                        data-image="<?= sanitize_output($ad['image_url']) ?>"
                                        data-target="<?= sanitize_output($ad['target_url']) ?>"
                                        data-active="<?= $ad['is_active'] ?>">
                                        <td data-label="<?= _t('Preview') ?>"><img src="<?= sanitize_output($ad['image_url']) ?>" alt="Preview" class="ad-preview-img" onerror="this.src='https://via.placeholder.com/70x40/cccccc/999999?text=<?= urlencode(_t('Ad Error')) ?>'; this.onerror=null;"></td>
                                        <td data-label="<?= _t('Title') ?>"><?= sanitize_output($ad['title']) ?></td>
                                        <td data-label="<?= _t('Status') ?>">
                                            <form method="POST" action="?<?= ADMIN_ACCESS_PARAMETER ?>=true" style="display: inline;">
                                                <input type="hidden" name="action" value="toggle_ad_status">
                                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                <input type="hidden" name="ad_id" value="<?= $ad['id'] ?>">
                                                <button type="submit" class="status-toggle-btn <?= $ad['is_active'] ? 'active' : 'inactive' ?>" title="<?= _t('Click to toggle status') ?>">
                                                    <?= $ad['is_active'] ? _t('Active') : _t('Inactive') ?>
                                                </button>
                                            </form>
                                        </td>
                                        <td data-label="<?= _t('Actions') ?>" class="action-buttons">
                                            <button type="button" class="edit-ad-btn admin-button secondary small"><?= _t('Edit') ?></button>
                                            <form method="POST" action="?<?= ADMIN_ACCESS_PARAMETER ?>=true" style="display: inline;" onsubmit="return confirm('<?= _t('Are you sure you want to delete this ad?') ?>');">
                                                <input type="hidden" name="action" value="delete_ad">
                                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                <input type="hidden" name="ad_id" value="<?= $ad['id'] ?>">
                                                <button type="submit" class="delete-ad-btn admin-button danger small"><?= _t('Delete') ?></button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div id="panel-products" role="tabpanel" aria-labelledby="tab-products" class="admin-tab-panel">
            <div class="admin-form-container">
                <h3><?= _t('Add/Edit Product') ?></h3>
                <form method="POST" action="?<?= ADMIN_ACCESS_PARAMETER ?>=true" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="save_product">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                    <input type="hidden" id="edit-product-id" name="product_id" value="">
                    <input type="hidden" id="current-product-image" name="current_image" value="">
                    <div class="form-group">
                        <label for="product-name"><?= _t('Name') ?>:</label>
                        <input type="text" id="product-name" name="name" required>
                    </div>
                    <div class="form-group">
                        <label for="product-description"><?= _t('Description') ?>:</label>
                        <textarea id="product-description" name="description" rows="3"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="product-tags"><?= _t('Tags (comma-separated)') ?>:</label>
                        <input type="text" id="product-tags" name="tags">
                    </div>
                    <div class="form-group">
                        <label for="product-price"><?= _t('Price') ?>:</label>
                        <input type="number" id="product-price" name="price" step="0.01" min="0" required>
                    </div>
                    <div class="form-group">
                        <label for="product-store"><?= _t('Store') ?>:</label>
                        <input type="text" id="product-store" name="online_store" required>
                    </div>
                    <div class="form-group">
                        <label for="product-rating"><?= _t('Rating (1.0-5.0)') ?>:</label>
                        <input type="number" id="product-rating" name="fake_rating" step="0.1" min="1.0" max="5.0">
                    </div>
                    <div class="form-group">
                        <label><?= _t('Image') ?>:</label>
                        <div id="product-image-preview-container" style="display: none; margin-bottom: 10px;">
                            <p><?= _t('Current Image:') ?></p>
                            <img id="product-image-preview" src="" alt="Product Image Preview" style="max-width: 150px; height: auto; border: 1px solid var(--border-color); border-radius: 4px;">
                            <div class="checkbox-group" style="margin-top: 5px;">
                                <input type="checkbox" id="remove-product-image" name="remove_image" value="1">
                                <label for="remove-product-image"><?= _t('Remove Image') ?></label>
                            </div>
                        </div>
                        <input type="file" id="product-image-file" name="image_file" accept="image/jpeg, image/png, image/gif">
                        <small class="form-text-hint"><?= _t('Max file size 2MB, allowed types: jpg, jpeg, png, gif.') ?></small>
                    </div>
                    <div class="form-actions">
                        <button type="submit" id="save-product-btn" class="admin-button primary"><?= _t('Save Product') ?></button>
                        <button type="button" id="cancel-product-edit-btn" class="admin-button secondary" style="display: none;"><?= _t('Cancel Edit') ?></button>
                    </div>
                </form>
            </div>
            <div class="admin-list-container">
                <h3><?= _t('Existing Products') ?></h3>
                <?php if (empty($products)): ?>
                    <p><?= _t('No products created yet.') ?></p>
                <?php else: ?>
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th><?= _t('ID') ?></th>
                                    <th><?= _t('Name') ?></th>
                                    <th><?= _t('Price') ?></th>
                                    <th><?= _t('Store') ?></th>
                                    <th><?= _t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($products as $product): ?>
                                    <tr data-product-id="<?= $product['id'] ?>"
                                        data-name="<?= sanitize_output($product['name']) ?>"
                                        data-description="<?= sanitize_output($product['description']) ?>"
                                        data-tags="<?= sanitize_output($product['tags']) ?>"
                                        data-image="<?= sanitize_output($product['image']) ?>"
                                        data-price="<?= sanitize_output($product['price']) ?>"
                                        data-store="<?= sanitize_output($product['online_store']) ?>"
                                        data-rating="<?= sanitize_output($product['fake_rating']) ?>">
                                        <td data-label="<?= _t('ID') ?>"><?= $product['id'] ?></td>
                                        <td data-label="<?= _t('Name') ?>"><?= sanitize_output($product['name']) ?></td>
                                        <td data-label="<?= _t('Price') ?>">Rs.<?= number_format($product['price'], 2) ?></td>
                                        <td data-label="<?= _t('Store') ?>"><?= sanitize_output($product['online_store']) ?></td>
                                        <td data-label="<?= _t('Actions') ?>" class="action-buttons">
                                            <button type="button" class="edit-product-btn admin-button secondary small"><?= _t('Edit') ?></button>
                                            <form method="POST" action="?<?= ADMIN_ACCESS_PARAMETER ?>=true" style="display: inline;" onsubmit="return confirm('<?= _t('Are you sure you want to delete this product?') ?>');">
                                                <input type="hidden" name="action" value="delete_product">
                                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                <input type="hidden" name="product_id" value="<?= $product['id'] ?>">
                                                <button type="submit" class="delete-product-btn admin-button danger small"><?= _t('Delete') ?></button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div id="panel-filters" role="tabpanel" aria-labelledby="tab-filters" class="admin-tab-panel">
            <div class="admin-list-container">
                <h3><?= _t('Saved Filters') ?></h3>
                <?php if (empty($savedFilters)): ?>
                    <p><?= _t('No saved filters yet.') ?></p>
                <?php else: ?>
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th><?= _t('Filter Name') ?></th>
                                    <th><?= _t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($savedFilters as $filter): ?>
                                    <tr data-filter-id="<?= $filter['id'] ?>" data-filter-name="<?= sanitize_output($filter['filter_name']) ?>" data-filter-params='<?= sanitize_output($filter['filter_params']) ?>'>
                                        <td data-label="<?= _t('Filter Name') ?>"><?= sanitize_output($filter['filter_name']) ?></td>
                                        <td data-label="<?= _t('Actions') ?>" class="action-buttons">
                                            <button type="button" class="load-saved-filter-btn admin-button secondary small"><?= _t('Load') ?></button>
                                            <form method="POST" action="?<?= ADMIN_ACCESS_PARAMETER ?>=true" style="display: inline;" onsubmit="return confirm('<?= _t('Delete saved filter "{searchName}"?') ?>'.replace('{searchName}', '<?= sanitize_output($filter['filter_name']) ?>'));">
                                                <input type="hidden" name="action" value="delete_filter">
                                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                <input type="hidden" name="filter_id" value="<?= $filter['id'] ?>">
                                                <button type="submit" class="delete-saved-filter-btn admin-button danger small"><?= _t('Delete') ?></button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div id="panel-password" role="tabpanel" aria-labelledby="tab-password" class="admin-tab-panel">
            <div class="admin-form-container">
                <h3><?= _t('Change Password') ?></h3>
                <form method="POST" action="?<?= ADMIN_ACCESS_PARAMETER ?>=true">
                    <input type="hidden" name="action" value="change_password">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                    <div class="form-group">
                        <label for="current-password"><?= _t('Current Password') ?>:</label>
                        <input type="password" id="current-password" name="current_password" required autocomplete="current-password">
                    </div>
                    <div class="form-group">
                        <label for="new-password"><?= _t('New Password') ?>:</label>
                        <input type="password" id="new-password" name="new_password" required autocomplete="new-password">
                    </div>
                    <div class="form-group">
                        <label for="confirm-password"><?= _t('Confirm New Password') ?>:</label>
                        <input type="password" id="confirm-password" name="confirm_password" required autocomplete="new-password">
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="admin-button primary"><?= _t('Change Password') ?></button>
                    </div>
                </form>
            </div>
        </div>
        <div id="panel-backup" role="tabpanel" aria-labelledby="tab-backup" class="admin-tab-panel">
            <div class="admin-form-container">
                <h3><?= _t('Backup & Restore') ?></h3>
                <div class="form-group">
                    <p><strong><?= _t('Backup Database') ?>:</strong></p>
                    <form method="POST" action="?<?= ADMIN_ACCESS_PARAMETER ?>=true" style="display: inline-block;">
                        <input type="hidden" name="action" value="backup_db">
                        <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                        <button type="submit" class="admin-button primary"><?= _t('Backup Database') ?></button>
                    </form>
                </div>
                <div class="form-group" style="margin-top: 20px;">
                    <p><strong><?= _t('Restore Database') ?>:</strong></p>
                    <form method="POST" action="?<?= ADMIN_ACCESS_PARAMETER ?>=true" enctype="multipart/form-data" onsubmit="return confirm('<?= _t('Are you sure you want to restore the database? This will overwrite existing data.') ?>');">
                        <input type="hidden" name="action" value="restore_db">
                        <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                        <label for="restore-file" class="file-upload-label">
                            <input type="file" id="restore-file" name="restore_file" accept=".sql" required class="visually-hidden">
                            <span class="file-upload-button admin-button secondary"><?= _t('Browse...') ?></span>
                            <span id="restore-file-name" class="file-name"><?= _t('No file chosen') ?></span>
                        </label>
                        <button type="submit" class="admin-button primary" style="margin-left: 10px;"><?= _t('Restore') ?></button>
                    </form>
                </div>
            </div>
        </div>
    </section>
<?php return ob_get_clean();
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
        'did_you_mean' => $didYouMeanSuggestions,
        'error_message' => $errorMessage,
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
    <title>
        <?php
        $pageTitle = _t('Product Discovery Engine | Advanced Search & Product Management');
        if (!empty($searchTerm) && !$showAdminArea) {
            $pageTitle = sanitize_output($searchTerm) . ' - ' . $pageTitle;
        } elseif ($showAdminArea) {
            $pageTitle = 'Admin - ' . $pageTitle;
        }
        echo $pageTitle;
        ?>
    </title>
    <meta name="description" content="Discover products with advanced search, filters, and manage inventory.">
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Ctext x='50%25' y='50%25' font-size='80' text-anchor='middle' dominant-baseline='central'%3E🔎%3C/text%3E%3C/svg%3E">
    <style>
        :root {
            --font-main: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, Cantarell, 'Open Sans', 'Helvetica Neue', sans-serif;
            --bg-color-light: #f8f9fa;
            --card-bg-light: #ffffff;
            --text-color-light: #212529;
            --primary-color-light: #e9ecef;
            --secondary-color-light: #007bff;
            --accent-glow-light: rgba(0, 123, 255, 0.2);
            --border-color-light: #dee2e6;
            --input-bg-light: #fff;
            --input-border-light: #ced4da;
            --button-bg-light: var(--secondary-color-light);
            --button-hover-bg-light: #0056b3;
            --link-color-light: #0056b3;
            --link-hover-color-light: #003d80;
            --highlight-bg-light: #ffe082;
            --highlight-text-light: #333;
            --bg-color-dark: #1a1d24;
            --card-bg-dark: #23272f;
            --text-color-dark: #e4e7eb;
            --primary-color-dark: #2c313a;
            --secondary-color-dark: #4dabf7;
            --accent-glow-dark: rgba(77, 171, 247, 0.3);
            --border-color-dark: #495057;
            --input-bg-dark: #343a40;
            --input-border-dark: #495057;
            --button-bg-dark: var(--secondary-color-dark);
            --button-hover-bg-dark: #1c7ed6;
            --link-color-dark: #74c0fc;
            --link-hover-color-dark: #a5d8ff;
            --highlight-bg-dark: #ffe066;
            --highlight-text-dark: #111;
            --star-color: #ffc107;
            --danger-color: #dc3545;
            --success-color: #28a745;
            --warning-color: #ffc107;
            --bg-color: var(--bg-color-light);
            --card-bg: var(--card-bg-light);
            --text-color: var(--text-color-light);
            --primary-color: var(--primary-color-light);
            --secondary-color: var(--secondary-color-light);
            --accent-glow: var(--accent-glow-light);
            --border-color: var(--border-color-light);
            --input-bg: var(--input-bg-light);
            --input-border: var(--input-border-light);
            --button-bg: var(--button-bg-light);
            --button-hover-bg: var(--button-hover-bg-light);
            --link-color: var(--link-color-light);
            --link-hover-color: var(--link-hover-color-light);
            --highlight-bg: var(--highlight-bg-light);
            --highlight-text: var(--highlight-text-light);
        }

        body.dark-theme {
            --bg-color: var(--bg-color-dark);
            --card-bg: var(--card-bg-dark);
            --text-color: var(--text-color-dark);
            --primary-color: var(--primary-color-dark);
            --secondary-color: var(--secondary-color-dark);
            --accent-glow: var(--accent-glow-dark);
            --border-color: var(--border-color-dark);
            --input-bg: var(--input-bg-dark);
            --input-border: var(--input-border-dark);
            --button-bg: var(--button-bg-dark);
            --button-hover-bg: var(--button-hover-bg-dark);
            --link-color: var(--link-color-dark);
            --link-hover-color: var(--link-hover-color-dark);
            --highlight-bg: var(--highlight-bg-dark);
            --highlight-text: var(--highlight-text-dark);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html {
            scroll-behavior: smooth;
            font-size: 16px;
        }

        body {
            font-family: var(--font-main);
            background-color: var(--bg-color);
            color: var(--text-color);
            line-height: 1.6;
            transition: background-color 0.3s ease, color 0.3s ease;
        }

        .container {
            max-width: 1600px;
            margin: 20px auto;
            padding: clamp(15px, 3vw, 30px);
        }

        header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 30px;
            padding-bottom: 15px;
            border-bottom: 1px solid var(--border-color);
        }

        header h1 {
            color: var(--secondary-color);
            text-shadow: 0 0 8px var(--accent-glow);
            font-weight: 600;
            font-size: clamp(1.5rem, 4vw, 2rem);
            margin: 0;
            flex-grow: 1;
        }

        .header-controls {
            display: flex;
            gap: 10px;
            align-items: center;
        }

        .theme-toggle,
        .view-toggle button,
        .logout-btn {
            background: none;
            border: 1px solid var(--border-color);
            color: var(--text-color);
            padding: 6px 10px;
            border-radius: 5px;
            cursor: pointer;
            transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease;
            font-size: 1rem;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
        }

        .view-toggle button.active {
            background-color: var(--secondary-color);
            color: white;
            border-color: var(--secondary-color);
        }

        .theme-toggle:hover,
        .view-toggle button:hover:not(.active) {
            background-color: var(--primary-color);
            border-color: var(--secondary-color);
        }

        .logout-btn {
            background: var(--danger-color);
            color: white;
            border: none;
        }

        .logout-btn:hover {
            background-color: #c82333;
        }

        .filter-section {
            background-color: var(--card-bg);
            border: 1px solid var(--border-color);
            padding: clamp(15px, 2vw, 25px);
            border-radius: 8px;
            margin-bottom: 30px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05);
        }

        body.dark-theme .filter-section {
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.15);
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 15px 20px;
            align-items: end;
        }

        .filter-item label {
            display: block;
            margin-bottom: 6px;
            font-size: 0.85em;
            font-weight: 500;
            color: var(--text-color);
            opacity: 0.9;
        }

        .filter-item input,
        .filter-item select,
        .filter-item textarea {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid var(--input-border);
            border-radius: 4px;
            background-color: var(--input-bg);
            color: var(--text-color);
            font-size: 0.9rem;
            outline: none;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .filter-item input::placeholder {
            color: #999;
        }

        body.dark-theme .filter-item input::placeholder {
            color: #777;
        }

        .filter-item input:focus,
        .filter-item select:focus,
        .filter-item textarea:focus {
            border-color: var(--secondary-color);
            box-shadow: 0 0 0 3px var(--accent-glow);
        }

        .autocomplete-wrapper {
            position: relative;
            grid-column: 1 / -1;
        }

        .autocomplete-suggestions {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-top: none;
            border-radius: 0 0 5px 5px;
            max-height: 200px;
            overflow-y: auto;
            z-index: 100;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
            list-style: none;
            padding: 0;
            margin: 0;
        }

        .autocomplete-suggestions li {
            padding: 8px 12px;
            cursor: pointer;
            transition: background-color 0.1s ease;
            border-bottom: 1px solid var(--border-color);
        }

        .autocomplete-suggestions li:last-child {
            border-bottom: none;
        }

        .autocomplete-suggestions li:hover,
        .autocomplete-suggestions li.active {
            background-color: var(--primary-color);
            color: var(--link-color);
        }

        .tags-filter {
            margin-top: 20px;
            padding-top: 15px;
            border-top: 1px dashed var(--border-color);
            grid-column: 1 / -1;
        }

        .tags-filter legend {
            font-weight: 500;
            padding: 0 10px;
            margin-left: -10px;
            font-size: 0.9em;
            color: var(--text-color);
            opacity: 0.9;
        }

        .tags-filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
            max-height: 150px;
            overflow-y: auto;
            background: rgba(0, 0, 0, 0.05);
            padding: 10px;
            border-radius: 4px;
            border: 1px solid var(--border-color);
        }

        body.dark-theme .tags-filter-grid {
            background: rgba(255, 255, 255, 0.05);
        }

        .tags-filter-item {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.8rem;
        }

        .tags-filter-item input[type="checkbox"] {
            width: 14px;
            height: 14px;
            accent-color: var(--secondary-color);
            cursor: pointer;
            flex-shrink: 0;
        }

        .tags-filter-item label {
            margin-bottom: 0;
            cursor: pointer;
            font-weight: normal;
            opacity: 1;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .filter-buttons {
            grid-column: 1 / -1;
            display: flex;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 20px;
        }

        .filter-buttons button {
            padding: 9px 18px;
            background-color: var(--button-bg);
            color: #fff;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.9rem;
            font-weight: 500;
            transition: background-color 0.2s ease, transform 0.1s ease;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
        }

        .filter-buttons button:hover {
            background-color: var(--button-hover-bg);
            transform: translateY(-1px);
        }

        .filter-buttons button.clear-btn {
            background-color: #6c757d;
        }

        .filter-buttons button.clear-btn:hover {
            background-color: #5a6268;
        }

        .saved-searches-section {
            margin-bottom: 20px;
            background: var(--primary-color);
            padding: 15px;
            border-radius: 6px;
            display: none;
        }

        .saved-searches-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
        }

        .saved-searches-header h3 {
            margin: 0;
            font-size: 1rem;
            font-weight: 600;
        }

        .save-search-btn {
            padding: 5px 10px;
            font-size: 0.8em;
            background-color: #28a745;
            color: white;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            transition: background-color 0.2s;
        }

        .save-search-btn:hover {
            background-color: #218838;
        }

        #saved-searches-list {
            list-style: none;
            padding: 0;
            max-height: 100px;
            overflow-y: auto;
            margin: 0;
        }

        #saved-searches-list li {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 6px 0;
            border-bottom: 1px dashed var(--border-color);
            font-size: 0.85em;
        }

        #saved-searches-list li:last-child {
            border-bottom: none;
        }

        #saved-searches-list .search-name {
            flex-grow: 1;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            margin-right: 10px;
        }

        #saved-searches-list button {
            background: none;
            border: none;
            cursor: pointer;
            padding: 2px 5px;
            font-size: 0.85em;
            border-radius: 3px;
            margin-left: 5px;
            transition: background-color 0.2s, color 0.2s;
        }

        #saved-searches-list .load-search-btn {
            color: var(--link-color);
        }

        #saved-searches-list .load-search-btn:hover {
            background: var(--card-bg);
        }

        #saved-searches-list .delete-search-btn {
            color: #e43f5a;
        }

        #saved-searches-list .delete-search-btn:hover {
            background: #e43f5a;
            color: white;
        }

        #did-you-mean-section {
            margin: 15px 0;
            text-align: center;
            font-size: 0.95em;
            color: var(--text-color);
            opacity: 0.9;
            min-height: 1.5em;
        }

        #did-you-mean-section a {
            color: var(--link-color);
            text-decoration: underline;
            cursor: pointer;
            margin: 0 5px;
            font-weight: 500;
        }

        #did-you-mean-section a:hover {
            color: var(--link-hover-color);
        }

        .results-info {
            margin: 25px 0 20px;
            font-size: 0.9rem;
            color: var(--text-color);
            text-align: center;
            opacity: 0.8;
        }

        #results-container {
            position: relative;
            min-height: 300px;
        }

        .loading-overlay {
            position: absolute;
            inset: 0;
            background: rgba(0, 0, 0, 0.3);
            display: flex;
            justify-content: center;
            align-items: center;
            z-index: 10;
            backdrop-filter: blur(2px);
            opacity: 0;
            visibility: hidden;
            transition: opacity 0.3s ease, visibility 0.3s ease;
            border-radius: 8px;
        }

        .loading-overlay.visible {
            opacity: 1;
            visibility: visible;
        }

        .spinner {
            width: 36px;
            height: 36px;
            border: 4px solid var(--primary-color);
            border-top-color: var(--secondary-color);
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }

        .product-grid {
            display: grid;
            gap: clamp(15px, 2.5vw, 25px);
        }

        .product-grid.grid-view {
            grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
        }

        .product-grid.list-view {
            grid-template-columns: 1fr;
        }

        .product-card {
            background-color: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
            box-shadow: 0 3px 8px rgba(0, 0, 0, 0.06);
        }

        body.dark-theme .product-card {
            box-shadow: 0 3px 8px rgba(0, 0, 0, 0.15);
        }

        .product-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 6px 15px rgba(0, 0, 0, 0.1);
        }

        body.dark-theme .product-card:hover {
            box-shadow: 0 6px 15px rgba(0, 0, 0, 0.25);
        }

        .product-image {
            display: block;
            background-color: var(--primary-color);
            border-bottom: 1px solid var(--border-color);
            aspect-ratio: 16 / 10;
            object-fit: cover;
            width: 100%;
        }

        .product-content {
            padding: 12px 15px;
            flex-grow: 1;
            display: flex;
            flex-direction: column;
        }

        .product-name {
            font-size: 1.05rem;
            font-weight: 600;
            color: var(--text-color);
            margin-bottom: 6px;
            line-height: 1.3;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            text-overflow: ellipsis;
            min-height: 2.6em;
        }

        .product-rating {
            margin-bottom: 8px;
            font-size: 0.85em;
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .star-rating {
            line-height: 1;
            display: inline-block;
        }

        .star-rating .star {
            color: var(--star-color);
            font-style: normal;
            font-size: 1.1em;
        }

        .star-rating .empty {
            color: var(--border-color);
        }

        .rating-value {
            font-size: 0.9em;
            opacity: 0.8;
        }

        .product-description {
            font-size: 0.85rem;
            margin-bottom: 10px;
            color: var(--text-color);
            opacity: 0.85;
            flex-grow: 1;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            text-overflow: ellipsis;
            min-height: 2.5em;
        }

        .product-tags {
            margin-bottom: 12px;
            line-height: 1.6;
            font-size: 0.8rem;
        }

        .tags-label {
            font-size: 0.9em;
            opacity: 0.7;
            margin-right: 4px;
        }

        .product-tags .tag {
            display: inline-block;
            background-color: var(--primary-color);
            color: var(--link-color);
            padding: 2px 7px;
            border-radius: 4px;
            margin: 2px;
            font-size: 0.7rem;
            text-decoration: none;
            white-space: nowrap;
        }

        .product-footer {
            margin-top: auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-top: 10px;
            border-top: 1px solid var(--border-color);
            flex-wrap: wrap;
            gap: 8px;
        }

        .product-price {
            font-size: 1.15rem;
            font-weight: bold;
            color: var(--secondary-color);
            white-space: nowrap;
        }

        .product-store-link {
            padding: 6px 10px;
            background-color: var(--input-bg);
            color: var(--text-color);
            text-decoration: none;
            border-radius: 4px;
            font-size: 0.8rem;
            border: 1px solid var(--border-color);
            text-align: center;
            cursor: pointer;
            transition: background-color 0.2s, border-color 0.2s;
        }

        .product-store-link:hover {
            background-color: var(--primary-color);
            border-color: var(--secondary-color);
        }

        .list-view .product-card {
            flex-direction: row;
            align-items: flex-start;
        }

        .list-view .product-image {
            width: 100px;
            height: auto;
            aspect-ratio: 1 / 1;
            flex-shrink: 0;
            border-bottom: none;
            border-right: 1px solid var(--border-color);
        }

        .list-view .product-content {
            padding: 15px 20px;
        }

        .list-view .product-description {
            -webkit-line-clamp: 3;
            min-height: 3.8em;
        }

        .ad-card {
            border: 1px solid var(--border-color);
            background-color: var(--primary-color);
            position: relative;
            overflow: hidden;
        }

        .ad-card::before {
            content: '<?= _t('Ad') ?>';
            position: absolute;
            top: 5px;
            right: 5px;
            background: rgba(0, 0, 0, 0.5);
            color: white;
            padding: 1px 5px;
            font-size: 0.65rem;
            border-radius: 3px;
            z-index: 1;
        }

        .ad-card:hover {
            transform: none;
            box-shadow: 0 3px 8px rgba(0, 0, 0, 0.06);
        }

        body.dark-theme .ad-card:hover {
            box-shadow: 0 3px 8px rgba(0, 0, 0, 0.15);
        }

        .ad-card .ad-card-link {
            display: block;
            text-decoration: none;
            color: inherit;
            height: 100%;
            display: flex;
            flex-direction: column;
        }

        .ad-card .ad-image {
            border-bottom: 1px solid var(--border-color);
        }

        .ad-card .ad-content {
            padding: 10px 12px;
            text-align: center;
            flex-grow: 1;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }



        .ad-card .ad-title-card {
            font-size: 0.95em;
            font-weight: 600;
            margin: 0;
        }

        mark.highlight {
            background-color: var(--highlight-bg);
            color: var(--highlight-text);
            padding: 0.1em 0;
            border-radius: 2px;
            font-weight: 600;
        }

        .pagination {
            text-align: center;
            margin-top: 35px;
            padding-top: 20px;
            border-top: 1px solid var(--border-color);
        }

        .pagination .page-link {
            display: inline-block;
            padding: 7px 12px;
            margin: 0 3px;
            background-color: var(--card-bg);
            color: var(--text-color);
            text-decoration: none;
            border-radius: 4px;
            transition: background-color 0.2s ease, color 0.2s ease;
            border: 1px solid var(--border-color);
            font-size: 0.9rem;
        }

        .pagination .page-link:hover:not(.disabled):not(.current-page) {
            background-color: var(--primary-color);
            border-color: var(--secondary-color);
        }

        .pagination .page-link.current-page {
            background-color: var(--secondary-color);
            color: white;
            border-color: var(--secondary-color);
            font-weight: bold;
            cursor: default;
        }

        .pagination .page-link.disabled {
            opacity: 0.5;
            cursor: default;
            pointer-events: none;
        }

        .related-products-section {
            margin-top: 40px;
            padding-top: 25px;
            border-top: 1px solid var(--border-color);
        }

        .related-products-section h2 {
            font-size: 1.2rem;
            margin-bottom: 15px;
            color: var(--secondary-color);
        }

        .related-products-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
            gap: 15px;
        }

        .related-product-card {
            background: var(--card-bg);
            border-radius: 6px;
            overflow: hidden;
            border: 1px solid var(--border-color);
            transition: box-shadow 0.2s ease;
        }

        .related-product-card:hover {
            box-shadow: 0 4px 10px rgba(0, 0, 0, 0.1);
        }

        body.dark-theme .related-product-card:hover {
            box-shadow: 0 4px 10px rgba(0, 0, 0, 0.2);
        }

        .related-product-card .related-link {
            text-decoration: none;
            color: var(--text-color);
            display: block;
        }

        .related-product-card .related-image {
            display: block;
            width: 100%;
            height: 90px;
            object-fit: cover;
            background-color: var(--primary-color);
        }

        .related-product-card .related-name {
            font-size: 0.8rem;
            padding: 6px 8px 2px;
            display: block;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            font-weight: 500;
        }

        .related-product-card .related-price {
            font-size: 0.85rem;
            padding: 0px 8px 6px;
            display: block;
            color: var(--secondary-color);
            font-weight: bold;
        }

        .no-results {
            text-align: center;
            padding: 40px 20px;
            font-size: 1.05rem;
            color: var(--text-color);
            opacity: 0.7;
        }

        footer {
            text-align: center;
            margin-top: 40px;
            padding: 25px 15px;
            border-top: 1px solid var(--border-color);
            font-size: 0.85em;
            color: var(--text-color);
            opacity: 0.7;
        }

        .visually-hidden {
            position: absolute;
            width: 1px;
            height: 1px;
            margin: -1px;
            padding: 0;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            border: 0;
        }

        .login-modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            overflow: auto;
            background-color: rgba(0, 0, 0, 0.6);
            backdrop-filter: blur(3px);
        }

        .login-modal-content {
            background-color: var(--card-bg);
            margin: 10% auto;
            padding: 25px 30px;
            border: 1px solid var(--border-color);
            width: 90%;
            max-width: 400px;
            border-radius: 8px;
            position: relative;
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.2);
        }

        .login-modal h2 {
            margin-top: 0;
            margin-bottom: 20px;
            color: var(--secondary-color);
            text-align: center;
        }

        .login-modal .close-btn {
            color: #aaa;
            position: absolute;
            top: 10px;
            right: 15px;
            font-size: 28px;
            font-weight: bold;
            line-height: 1;
            cursor: pointer;
            transition: color 0.2s ease;
        }

        .login-modal .close-btn:hover,
        .login-modal .close-btn:focus {
            color: var(--text-color);
            text-decoration: none;
        }

        .login-modal .form-group {
            margin-bottom: 15px;
        }

        .login-modal label {
            display: block;
            margin-bottom: 5px;
            font-weight: 500;
        }

        .login-modal input[type="text"],
        .login-modal input[type="password"] {
            width: 100%;
            padding: 10px;
            border: 1px solid var(--input-border);
            border-radius: 4px;
            background: var(--input-bg);
            color: var(--text-color);
        }

        .login-modal button[type="submit"] {
            width: 100%;
            padding: 12px;
            background-color: var(--button-bg);
            color: white;
            border: none;
            border-radius: 4px;
            font-size: 1rem;
            font-weight: 500;
            cursor: pointer;
            transition: background-color 0.2s ease;
        }

        .login-modal button[type="submit"]:hover {
            background-color: var(--button-hover-bg);
        }

        .login-modal .login-message {
            margin-top: 15px;
            text-align: center;
            color: var(--danger-color);
            font-size: 0.9em;
        }

        .admin-section {
            display: none;
            background-color: var(--bg-color);
            border: 1px solid var(--border-color);
            padding: clamp(15px, 3vw, 30px);
            margin-top: 30px;
            border-radius: 8px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
        }

        body.dark-theme .admin-section {
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.3);
        }

        .admin-section.visible {
            display: block;
        }

        .admin-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 1px solid var(--border-color);
        }

        .admin-header h2 {
            color: var(--secondary-color);
            margin: 0;
            font-size: 1.5rem;
        }

        .admin-message {
            padding: 12px 15px;
            margin-bottom: 20px;
            border-radius: 4px;
            font-size: 0.95em;
        }

        .admin-message.success {
            background-color: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }

        body.dark-theme .admin-message.success {
            background-color: #155724;
            color: #d4edda;
            border-color: #28a745;
        }

        .admin-message.error {
            background-color: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }

        body.dark-theme .admin-message.error {
            background-color: #721c24;
            color: #f8d7da;
            border-color: #dc3545;
        }

        .admin-tabs {
            display: flex;
            margin-bottom: 20px;
            border-bottom: 1px solid var(--border-color);
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        .admin-tab-button {
            background: none;
            border: none;
            padding: 10px 15px;
            cursor: pointer;
            font-size: 1rem;
            color: var(--text-color);
            border-bottom: 2px solid transparent;
            transition: border-color 0.2s, color 0.2s;
            white-space: nowrap;
        }

        .admin-tab-button:hover:not(.active) {
            color: var(--secondary-color);
        }

        .admin-tab-button.active {
            color: var(--secondary-color);
            border-bottom-color: var(--secondary-color);
            font-weight: 600;
        }

        .admin-tab-panel {
            display: none;
        }

        .admin-tab-panel.active {
            display: block;
        }

        .admin-form-container,
        .admin-list-container {
            margin-bottom: 25px;
            background: var(--card-bg);
            padding: 20px;
            border-radius: 6px;
            border: 1px solid var(--border-color);
        }

        .admin-form-container h3,
        .admin-list-container h3 {
            margin-top: 0;
            margin-bottom: 15px;
            font-size: 1.2rem;
            color: var(--text-color);
            border-bottom: 1px solid var(--primary-color);
            padding-bottom: 8px;
        }

        .admin-form-container .form-group {
            margin-bottom: 15px;
        }

        .admin-form-container label {
            display: block;
            margin-bottom: 6px;
            font-weight: 500;
            font-size: 0.9em;
        }

        .admin-form-container input[type="text"],
        .admin-form-container input[type="url"],
        .admin-form-container input[type="number"],
        .admin-form-container textarea,
        .admin-form-container input[type="password"] {
            width: 100%;
            padding: 10px;
            border: 1px solid var(--input-border);
            border-radius: 4px;
            background: var(--input-bg);
            color: var(--text-color);
            font-size: 0.95rem;
        }

        .admin-form-container input[type="file"] {
            padding: 8px 0;
            font-size: 0.9rem;
        }

        .admin-form-container .form-text-hint {
            font-size: 0.8em;
            color: #888;
            margin-top: 5px;
            display: block;
        }

        .admin-form-container .checkbox-group {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 10px;
        }

        .admin-form-container .checkbox-group input {
            width: auto;
            height: 16px;
            width: 16px;
            accent-color: var(--secondary-color);
        }

        .admin-form-container .checkbox-group label {
            margin-bottom: 0;
            font-weight: normal;
        }

        .admin-form-container .form-actions {
            margin-top: 20px;
            display: flex;
            gap: 10px;
        }

        .admin-button {
            padding: 9px 18px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 0.9rem;
            font-weight: 500;
            transition: background-color 0.2s ease, transform 0.1s ease;
        }

        .admin-button.primary {
            background-color: var(--button-bg);
            color: white;
        }

        .admin-button.primary:hover {
            background-color: var(--button-hover-bg);
        }

        .admin-button.secondary {
            background-color: #6c757d;
            color: white;
        }

        .admin-button.secondary:hover {
            background-color: #5a6268;
        }

        .admin-button.danger {
            background-color: var(--danger-color);
            color: white;
        }

        .admin-button.danger:hover {
            background-color: #c82333;
        }

        .admin-button.small {
            padding: 5px 10px;
            font-size: 0.8rem;
        }

        .admin-list-container .table-wrapper {
            overflow-x: auto;
        }

        .admin-list-container table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
        }

        .admin-list-container th,
        .admin-list-container td {
            text-align: left;
            padding: 10px 12px;
            border-bottom: 1px solid var(--border-color);
            font-size: 0.9em;
            vertical-align: middle;
        }

        .admin-list-container th {
            font-weight: 600;
            background-color: var(--primary-color);
        }

        .admin-list-container tr:hover {
            background-color: var(--primary-color);
        }

        .ad-preview-img,
        .product-preview-img {
            max-width: 70px;
            height: auto;
            vertical-align: middle;
            border-radius: 3px;
            background: var(--primary-color);
        }

        .admin-list-container .action-buttons button,
        .admin-list-container .status-toggle-btn {
            font-size: 0.85em;
            padding: 5px 9px;
            margin-right: 5px;
            cursor: pointer;
            border-radius: 3px;
        }

        .admin-list-container .status-toggle-btn {
            border: 1px solid;
        }

        .admin-list-container .status-toggle-btn.active {
            background-color: var(--success-color);
            color: white;
            border-color: var(--success-color);
        }

        .admin-list-container .status-toggle-btn.inactive {
            background-color: #6c757d;
            color: white;
            border-color: #6c757d;
        }

        .admin-list-container .edit-ad-btn,
        .admin-list-container .edit-product-btn {
            background-color: var(--secondary-color-light);
            color: white;
            border: none;
        }

        body.dark-theme .admin-list-container .edit-ad-btn,
        body.dark-theme .admin-list-container .edit-product-btn {
            background-color: var(--secondary-color-dark);
        }

        .admin-list-container .delete-ad-btn,
        .admin-list-container .delete-product-btn {
            background-color: var(--danger-color);
            color: white;
            border: none;
        }

        .file-upload-label {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            cursor: pointer;
            font-size: 0.9rem;
        }

        .file-upload-button {
            padding: 8px 15px;
            background-color: var(--secondary-color);
            color: white;
            border-radius: 4px;
            transition: background-color 0.2s;
        }

        .file-upload-button:hover {
            background-color: var(--button-hover-bg);
        }

        .file-name {
            color: var(--text-color);
            opacity: 0.8;
        }

        .toast-container {
            position: fixed;
            bottom: 20px;
            right: 20px;
            z-index: 1050;
            display: flex;
            flex-direction: column;
            gap: 10px;
            pointer-events: none;
        }

        .toast {
            background-color: var(--card-bg);
            color: var(--text-color);
            padding: 12px 20px;
            border-radius: 8px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
            opacity: 0;
            transform: translateY(20px);
            transition: opacity 0.3s ease-out, transform 0.3s ease-out;
            min-width: 250px;
            max-width: 350px;
            pointer-events: auto;
            border: 1px solid var(--border-color);
        }

        .toast.show {
            opacity: 1;
            transform: translateY(0);
        }

        .toast.hide {
            opacity: 0;
            transform: translateY(20px);
        }

        .toast.success {
            border-left: 5px solid var(--success-color);
        }

        .toast.error {
            border-left: 5px solid var(--danger-color);
        }

        .toast.info {
            border-left: 5px solid var(--secondary-color);
        }

        @media (max-width: 992px) {
            .filter-grid {
                grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            }
        }

        @media (max-width: 768px) {
            header {
                flex-direction: column;
                gap: 10px;
                align-items: stretch;
                text-align: center;
            }

            .header-controls {
                justify-content: center;
            }

            .list-view .product-card {
                flex-direction: column;
            }

            .list-view .product-image {
                width: 100%;
                height: 180px;
                aspect-ratio: unset;
                border-right: none;
                border-bottom: 1px solid var(--border-color);
            }

            .admin-list-container table,
            .admin-list-container thead,
            .admin-list-container tbody,
            .admin-list-container th,
            .admin-list-container td,
            .admin-list-container tr {
                display: block;
            }

            .admin-list-container thead tr {
                position: absolute;
                top: -9999px;
                left: -9999px;
            }

            .admin-list-container tr {
                border: 1px solid var(--border-color);
                margin-bottom: 10px;
                background: var(--card-bg);
                border-radius: 4px;
            }

            .admin-list-container td {
                border: none;
                border-bottom: 1px solid var(--primary-color);
                position: relative;
                padding-left: 45% !important;
                text-align: right;
                min-height: 40px;
                display: flex;
                align-items: center;
                justify-content: flex-end;
            }

            .admin-list-container td:last-child {
                border-bottom: none;
            }

            .admin-list-container td:before {
                position: absolute;
                top: 50%;
                transform: translateY(-50%);
                left: 10px;
                width: 40%;
                padding-right: 10px;
                white-space: nowrap;
                content: attr(data-label);
                font-weight: bold;
                text-align: left;
                font-size: 0.85em;
                opacity: 0.8;
            }

            .admin-list-container td.action-buttons {
                display: flex;
                justify-content: flex-end;
                gap: 5px;
                padding-top: 8px;
                padding-bottom: 8px;
            }

            .admin-list-container td[data-label="Preview"] img {
                max-width: 50px;
            }

            .admin-tabs {
                justify-content: center;
            }
        }

        @media (max-width: 480px) {
            .filter-grid {
                grid-template-columns: 1fr;
            }

            .tags-filter-grid {
                grid-template-columns: repeat(auto-fit, minmax(110px, 1fr));
            }

            .product-grid.grid-view {
                grid-template-columns: 1fr;
            }

            .product-name {
                font-size: 1rem;
            }

            .product-price {
                font-size: 1.1rem;
            }

            .related-products-grid {
                grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
            }

            .login-modal-content {
                width: 95%;
                margin: 8% auto;
            }

            .admin-button {
                padding: 7px 12px;
                font-size: 0.85rem;
            }

            .admin-form-container .form-actions {
                flex-direction: column;
            }

            .admin-tabs {
                flex-wrap: wrap;
                justify-content: center;
            }
        }

        .custom-context-menu {
            position: absolute;
            display: none;
            background-color: var(--card-bg);
            border: 1px solid var(--border-color);
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.2);
            border-radius: 5px;
            padding: 5px 0;
            list-style: none;
            z-index: 1001;
        }

        .custom-context-menu li {
            padding: 8px 15px;
            cursor: pointer;
            white-space: nowrap;
        }

        .custom-context-menu li:hover {
            background-color: var(--primary-color);
            color: var(--link-color);
        }

        .product-card.ad-card {
            background-size: cover;
            background-position: center;
            position: relative;
            display: flex;
            color: #fff;
        }

        .product-card.ad-card::before {
            content: '';
            position: absolute;
            inset: 0;
            background: linear-gradient(to top, rgba(0, 0, 0, 0.8) 0%, rgba(0, 0, 0, 0) 60%);
            z-index: 1;
        }

        .ad-card .ad-image {
            display: none;
        }

        .ad-card .ad-card-link {
            display: flex;
            flex-direction: column;
            justify-content: flex-end;
            width: 100%;
            height: 100%;
            padding: 1rem;
            position: relative;
            z-index: 2;
            text-decoration: none;
            color: inherit;
        }

        .ad-card .ad-label {
            position: absolute;
            top: 10px;
            right: 10px;
            background: rgba(0, 0, 0, 0.5);
            padding: 2px 6px;
            font-size: 0.7rem;
            border-radius: 4px;
        }

        .ad-card .ad-title-card {
            margin: 0;
            text-shadow: 1px 1px 4px rgba(0, 0, 0, 0.8);
        }

        .ad-card .ad-title-card {
            margin: 0;
            text-shadow: 1px 1px 4px rgba(0, 0, 0, 0.8);
            background: #51393966;
            width: fit-content;
            padding: 8px;
            position: relative;
            margin: 0 auto;
        }

        .ad-card .ad-label {
            position: absolute;
            top: 10px;
            right: 10px;
            background: rgba(0, 0, 0, 0.5);
            padding: 4px 7px;
            font-size: 0.7rem;
            border-radius: 4px;
            color: #fff;
            z-index: 2;
            width: fit-content;
        }
    </style>
</head>

<body class="<?= isset($_COOKIE['theme']) && $_COOKIE['theme'] === 'dark' ? 'dark-theme' : '' ?>">
    <ul id="customContextMenu" class="custom-context-menu">
        <li id="contextMenuLogin"><?= _t('Admin Login') ?></li>
    </ul>
    <div id="adminLoginModal" class="login-modal" role="dialog" aria-modal="true" aria-labelledby="login-heading">
        <div class="login-modal-content">
            <span class="close-btn" id="closeLoginModal" title="Close" aria-label="Close login dialog">&times;</span>
            <h2 id="login-heading"><?= _t('Admin Login') ?></h2>
            <form method="POST" action="">
                <input type="hidden" name="action" value="login">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                <div class="form-group">
                    <label for="username"><?= _t('Username') ?>:</label>
                    <input type="text" id="username" name="username" required autocomplete="username">
                </div>
                <div class="form-group">
                    <label for="password"><?= _t('Password') ?>:</label>
                    <input type="password" id="password" name="password" required autocomplete="current-password">
                </div>
                <?php if (isset($loginMessage)): ?>
                    <p class="login-message" role="alert"><?= sanitize_output($loginMessage) ?></p>
                <?php endif; ?>
                <button type="submit"><?= _t('Login') ?></button>
            </form>
        </div>
    </div>
    <div class="container">
        <header>
            <a href="index.php">
                <h1><?= _t('Product Discovery Engine') ?></h1>
            </a>
            <div class="header-controls">
                <div class="view-toggle" role="group" aria-label="View mode toggle">
                    <button type="button" id="grid-view-btn" title="<?= _t('Grid View') ?>" aria-pressed="true">&#x25A3;</button>
                    <button type="button" id="list-view-btn" title="<?= _t('List View') ?>" aria-pressed="false">&#x2630;</button>
                </div>
                <button type="button" id="theme-toggle" class="theme-toggle" title="<?= _t('Toggle Theme') ?>" aria-live="polite">
                    <span class="theme-icon">☀️</span>
                </button>
                <?php if ($isAdminLoggedIn): ?>
                    <a href="?action=logout" class="logout-btn" title="<?= _t('Logout') ?> Admin"><?= _t('Logout') ?></a>
                <?php endif; ?>
            </div>
        </header>
        <?php if (!$showAdminArea): ?>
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
                            <legend id="tags-legend"><?= _t('Filter by Tags') ?></legend>
                            <div class="tags-filter-grid" role="group" aria-labelledby="tags-legend">
                                <?php foreach ($availableTags as $tag): $tagId = 'tag_' . md5($tag); ?>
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
                <div id="loading-overlay" class="loading-overlay" role="status" aria-hidden="true">
                    <div class="spinner"></div>
                    <span class="visually-hidden"><?= _t('Loading...') ?></span>
                </div>
                <div id="product-grid-content">
                    <?= renderProductGrid($results, $searchTerm, $activeAds) ?>
                </div>
                <div id="pagination-content">
                    <?= renderPagination($currentPage, $totalPages, $params) ?>
                </div>
            </main>
            <div id="related-products-content">
                <?= renderRelatedProducts($relatedProducts) ?>
            </div>
        <?php else: ?>
            <?= renderAdminArea($adminData, UPLOAD_DIR) ?>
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
        <span id="translation-ad-added"><?= _t('Ad added successfully.') ?></span>
        <span id="translation-ad-updated"><?= _t('Ad updated successfully.') ?></span>
        <span id="translation-ad-deleted"><?= _t('Ad deleted successfully.') ?></span>
        <span id="translation-product-added"><?= _t('Product added successfully.') ?></span>
        <span id="translation-product-updated"><?= _t('Product updated successfully.') ?></span>
        <span id="translation-product-deleted"><?= _t('Product deleted successfully.') ?></span>
        <span id="translation-backup-success"><?= _t('Database backup created successfully.') ?></span>
        <span id="translation-restore-success"><?= _t('Database restore successful.') ?></span>
        <span id="translation-restore-confirm"><?= _t('Are you sure you want to restore the database? This will overwrite existing data.') ?></span>
        <span id="translation-remove-image-confirm"><?= _t('Are you sure you want to remove the image for this product?') ?></span>
        <span id="translation-file-chosen"><?= _t('No file chosen') ?></span>
        <span id="translation-file-size-exceeds"><?= _t('File size exceeds limit (2MB).') ?></span>
        <span id="translation-invalid-file-type"><?= _t('Invalid file type.') ?></span>
        <span id="translation-filter-saved"><?= _t('Filter saved successfully.') ?></span>
        <span id="translation-filter-deleted"><?= _t('Filter deleted successfully.') ?></span>
        <span id="translation-all-password-required"><?= _t('All password fields are required.') ?></span>
        <span id="translation-password-mismatch"><?= _t('New password and confirmation do not match.') ?></span>
        <span id="translation-password-length"><?= _t('New password must be at least 8 characters long.') ?></span>
        <span id="translation-password-changed"><?= _t('Password changed successfully.') ?></span>
        <span id="translation-invalid-current-password"><?= _t('Invalid current password.') ?></span>
        <span id="translation-switch-light-theme"><?= _t('Switch to Light Theme') ?></span>
        <span id="translation-switch-dark-theme"><?= _t('Switch to Dark Theme') ?></span>
        <span id="translation-grid-view"><?= _t('Grid View') ?></span>
        <span id="translation-list-view"><?= _t('List View') ?></span>
        <span id="translation-load"><?= _t('Load') ?></span>
        <span id="translation-delete"><?= _t('Delete') ?></span>
    </div>
    <script>
        const getCookie = (name) => {
            const value = `; ${document.cookie}`;
            const parts = value.split(`; ${name}=`);
            if (parts.length === 2) return parts.pop().split(';').shift();
        };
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
            const loginMessageElement = adminLoginModal?.querySelector('.login-message');
            const adminTabs = adminArea?.querySelector('.admin-tabs');
            const adForm = adminArea?.querySelector('form[action*="save_ad"]');
            const adIdInput = adminArea?.querySelector('#edit-ad-id');
            const titleInput = adminArea?.querySelector('#ad-title');
            const imageUrlInput = adminArea?.querySelector('#ad-image-url');
            const targetUrlInput = adminArea?.querySelector('#ad-target-url');
            const isActiveCheckbox = adminArea?.querySelector('#ad-is-active');
            const saveAdBtn = adminArea?.querySelector('#save-ad-btn');
            const cancelAdEditBtn = adminArea?.querySelector('#cancel-ad-edit-btn');
            const adsTableBody = adminArea?.querySelector('#panel-ads tbody');
            const productForm = adminArea?.querySelector('form[action*="save_product"]');
            const productIdInput = adminArea?.querySelector('#edit-product-id');
            const productNameInput = adminArea?.querySelector('#product-name');
            const productDescriptionInput = adminArea?.querySelector('#product-description');
            const productTagsInput = adminArea?.querySelector('#product-tags');
            const productPriceInput = adminArea?.querySelector('#product-price');
            const productStoreInput = adminArea?.querySelector('#product-store');
            const productRatingInput = adminArea?.querySelector('#product-rating');
            const productImageFile = adminArea?.querySelector('#product-image-file');
            const productImagePreviewContainer = adminArea?.querySelector('#product-image-preview-container');
            const productImagePreview = adminArea?.querySelector('#product-image-preview');
            const currentProductImageInput = adminArea?.querySelector('#current-product-image');
            const removeProductImageCheckbox = adminArea?.querySelector('#remove-product-image');
            const saveProductBtn = adminArea?.querySelector('#save-product-btn');
            const cancelProductEditBtn = adminArea?.querySelector('#cancel-product-edit-btn');
            const productsTableBody = adminArea?.querySelector('#panel-products tbody');
            const restoreFileInput = adminArea?.querySelector('#restore-file');
            const restoreFileNameSpan = adminArea?.querySelector('#restore-file-name');
            const mainTitle = document.querySelector('header h1');
            const contextMenu = document.getElementById('customContextMenu');
            const contextMenuLogin = document.getElementById('contextMenuLogin');
            const getTranslatedString = (id, replacements = {}) => {
                const element = document.getElementById(`translation-${id}`);
                let text = element ? element.textContent : id;
                for (const key in replacements) {
                    text = text.replace(`{${key}}`, replacements[key]);
                }
                return text;
            };
            const sanitize_output = (str) => {
                if (str === null || str === undefined) return '';
                const temp = document.createElement('div');
                temp.textContent = str;
                return temp.innerHTML;
            };
            const showToast = (message, type = 'info', duration = 3000) => {
                let toastContainer = document.querySelector('.toast-container');
                if (!toastContainer) {
                    toastContainer = document.createElement('div');
                    toastContainer.className = 'toast-container';
                    document.body.appendChild(toastContainer);
                }
                const toast = document.createElement('div');
                toast.className = `toast ${type}`;
                toast.textContent = message;
                toastContainer.appendChild(toast);
                setTimeout(() => toast.classList.add('show'), 10);
                setTimeout(() => {
                    toast.classList.remove('show');
                    toast.classList.add('hide');
                    toast.addEventListener('transitionend', () => toast.remove());
                }, duration);
            };
            if (mainTitle && contextMenu && contextMenuLogin) {
                mainTitle.addEventListener('contextmenu', (e) => {
                    e.preventDefault();
                    contextMenu.style.top = `${e.clientY}px`;
                    contextMenu.style.left = `${e.clientX}px`;
                    contextMenu.style.display = 'block';
                });
                contextMenuLogin.addEventListener('click', () => {
                    contextMenu.style.display = 'none';
                    if (adminLoginModal) {
                        adminLoginModal.style.display = 'block';
                        if (loginMessageElement) loginMessageElement.textContent = '';
                        adminLoginModal.querySelector('#username')?.focus();
                    }
                });
                document.addEventListener('click', (e) => {
                    if (!contextMenu.contains(e.target)) {
                        contextMenu.style.display = 'none';
                    }
                });
            }
            const adminAccessParam = '<?= ADMIN_ACCESS_PARAMETER ?>';
            let currentSearchTerm = searchInput?.value || '';
            let autocompleteTimeout;
            let clickCount = 0;
            let clickTimer = null;
            const CLICK_THRESHOLD = 4;
            const CLICK_TIMEOUT = 500;
            let currentTheme = getCookie('theme') || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
            const applyTheme = (theme) => {
                const isDark = theme === 'dark';
                document.body.classList.toggle('dark-theme', isDark);
                if (themeIcon) {
                    themeIcon.textContent = isDark ? '🌙' : '☀️';
                }
                document.cookie = `theme=${theme};path=/;max-age=31536000;samesite=lax`;
                themeToggleButton?.setAttribute('title', isDark ? getTranslatedString('switch-light-theme') : getTranslatedString('switch-dark-theme'));
                currentTheme = theme;
            };
            let currentViewMode = localStorage.getItem('viewMode') || 'grid';
            const applyViewMode = () => {
                const productGridContainer = gridContent?.querySelector('.product-grid');
                if (!productGridContainer) return;
                const isList = currentViewMode === 'list';
                productGridContainer.classList.toggle('list-view', isList);
                productGridContainer.classList.toggle('grid-view', !isList);
                if (listViewBtn) {
                    listViewBtn.classList.toggle('active', isList);
                    listViewBtn.setAttribute('aria-pressed', String(isList));
                    listViewBtn.title = getTranslatedString('list-view');
                }
                if (gridViewBtn) {
                    gridViewBtn.classList.toggle('active', !isList);
                    gridViewBtn.setAttribute('aria-pressed', String(!isList));
                    gridViewBtn.title = getTranslatedString('grid-view');
                }
            };
            const loadSavedSearches = async () => {
                if (!savedSearchesList || !noSavedSearchesMsg) return;
                const savedFilters = <?= json_encode($adminData['saved_filters']) ?>;
                savedSearchesList.innerHTML = '';
                if (Object.keys(savedFilters).length === 0) {
                    noSavedSearchesMsg.style.display = 'block';
                    return;
                }
                noSavedSearchesMsg.style.display = 'none';
                savedFilters.forEach(filter => {
                    const li = document.createElement('li');
                    li.innerHTML = `
                        <span class="search-name">${sanitize_output(filter.filter_name)}</span>
                        <span>
                            <button type="button" class="load-search-btn" data-params='${sanitize_output(filter.filter_params)}' title="${getTranslatedString('Load')}">${getTranslatedString('Load')}</button>
                            <button type="button" class="delete-search-btn" data-id="${filter.id}" data-name="${sanitize_output(filter.filter_name)}" title="${getTranslatedString('Delete')}">${getTranslatedString('Delete')}</button>
                        </span>
                    `;
                    savedSearchesList.appendChild(li);
                });
            };
            const updateFormFromUrlParams = (urlParams) => {
                if (!filterForm) return;
                filterForm.querySelector('#search').value = urlParams.get('search') || '';
                filterForm.querySelector('#store').value = urlParams.get('store') || '';
                filterForm.querySelector('#min_price').value = urlParams.get('min_price') || '';
                filterForm.querySelector('#max_price').value = urlParams.get('max_price') || '';
                filterForm.querySelector('#sort').value = urlParams.get('sort') || 'price_asc';
                const tagCheckboxes = filterForm.querySelectorAll('input[name="tags[]"]');
                const activeTags = urlParams.getAll('tags[]');
                tagCheckboxes.forEach(cb => {
                    cb.checked = activeTags.includes(cb.value);
                });
            };
            const fetchAndUpdateResults = async (page = 1, pushState = true, isSavedSearchLoad = false) => {
                if (!resultsContainer || !loadingOverlay || !gridContent || !paginationContent || !relatedContent || !resultsInfo) {
                    console.error("Missing critical DOM elements for results display.");
                    return;
                }
                loadingOverlay.classList.add('visible');
                resultsContainer.setAttribute('aria-busy', 'true');
                const formData = new FormData(filterForm);
                const currentParams = new URLSearchParams(formData);
                currentParams.set('page', page);
                currentParams.append('ajax', '1');
                const currentCleanUrl = new URL(window.location.href);
                currentCleanUrl.search = currentParams.toString();
                currentCleanUrl.searchParams.delete('ajax');
                currentCleanUrl.searchParams.delete('action');
                currentCleanUrl.searchParams.delete(adminAccessParam);
                try {
                    const response = await fetch(`?${currentParams.toString()}`, {
                        method: 'GET',
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    });
                    if (!response.ok) {
                        throw new Error(`HTTP error! status: ${response.status}`);
                    }
                    const data = await response.json();
                    gridContent.innerHTML = data.html_grid || `<p class="no-results">${getTranslatedString('no-results')}</p>`;
                    paginationContent.innerHTML = data.html_pagination || '';
                    relatedContent.innerHTML = data.html_related || '';
                    resultsInfo.textContent = getTranslatedString('results-info-template', {
                        currentPage: data.current_page || 1,
                        totalPages: data.total_pages || 1,
                        totalResults: data.total_results || 0
                    });
                    didYouMeanSection.innerHTML = '';
                    if (data.did_you_mean && data.did_you_mean.length > 0) {
                        let suggestionsHTML = `${getTranslatedString('did-you-mean')} `;
                        suggestionsHTML += data.did_you_mean.map((s, i) =>
                            `<a href="#" class="did-you-mean-link" data-suggestion="${sanitize_output(s)}">${sanitize_output(s)}</a>` +
                            (i < data.did_you_mean.length - 1 ? ` ${getTranslatedString('or')}` : '')
                        ).join('');
                        suggestionsHTML += '?';
                        didYouMeanSection.innerHTML = suggestionsHTML;
                    }
                    currentSearchTerm = currentParams.get('search') || '';
                    applyViewMode();
                    if (pushState) {
                        history.pushState({}, '', currentCleanUrl.href);
                    }
                    if (isSavedSearchLoad) {
                        updateFormFromUrlParams(new URLSearchParams(currentCleanUrl.search));
                    }
                    if (data.error_message) {
                        showToast(data.error_message, 'error');
                    }
                } catch (error) {
                    console.error('Fetch error:', error);
                    if (gridContent) gridContent.innerHTML = `<p class="no-results error">${getTranslatedString('error-loading')}</p>`;
                    if (paginationContent) paginationContent.innerHTML = '';
                    if (relatedContent) relatedContent.innerHTML = '';
                    if (resultsInfo) resultsInfo.textContent = getTranslatedString('error-loading');
                    showToast(getTranslatedString('error-loading'), 'error');
                } finally {
                    loadingOverlay.classList.remove('visible');
                    resultsContainer.setAttribute('aria-busy', 'false');
                    if (pushState) {
                        resultsContainer.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start'
                        });
                    }
                }
            };
            const fetchAutocomplete = async (query) => {
                if (!searchInput || !suggestionsList) return;
                if (query.length < 2) {
                    suggestionsList.innerHTML = '';
                    suggestionsList.style.display = 'none';
                    searchInput.setAttribute('aria-expanded', 'false');
                    return;
                }
                try {
                    const response = await fetch(`?action=autocomplete&ajax=1&query=${encodeURIComponent(query)}`);
                    if (!response.ok) {
                        console.error("Autocomplete fetch failed:", response.statusText);
                        return;
                    }
                    const suggestions = await response.json();
                    suggestionsList.innerHTML = '';
                    if (suggestions.length > 0) {
                        suggestions.forEach((s, index) => {
                            const li = document.createElement('li');
                            li.textContent = s;
                            li.setAttribute('role', 'option');
                            li.id = `suggestion-${index}`;
                            li.addEventListener('click', () => {
                                searchInput.value = s;
                                suggestionsList.style.display = 'none';
                                searchInput.setAttribute('aria-expanded', 'false');
                                filterForm.requestSubmit();
                            });
                            suggestionsList.appendChild(li);
                        });
                        suggestionsList.style.display = 'block';
                        searchInput.setAttribute('aria-expanded', 'true');
                        searchInput.setAttribute('aria-activedescendant', 'suggestion-0');
                    } else {
                        suggestionsList.style.display = 'none';
                        searchInput.setAttribute('aria-expanded', 'false');
                    }
                } catch (error) {
                    console.error("Autocomplete error:", error);
                }
            };
            const setupAdminArea = () => {
                if (!adminArea) return;
                const resetAdForm = () => {
                    if (!adForm || !adIdInput || !saveAdBtn || !cancelAdEditBtn) return;
                    adForm.reset();
                    adIdInput.value = '';
                    saveAdBtn.textContent = getTranslatedString('Save Ad');
                    cancelAdEditBtn.style.display = 'none';
                    titleInput.focus();
                };
                adminArea.querySelectorAll('.edit-ad-btn').forEach(button => {
                    button.addEventListener('click', () => {
                        const adForm = adminArea.querySelector('form[action*="save_ad"]');
                        const adIdInput = adminArea.querySelector('#edit-ad-id');
                        const titleInput = adminArea.querySelector('#ad-title');
                        const imageUrlInput = adminArea.querySelector('#ad-image-url');
                        const targetUrlInput = adminArea.querySelector('#ad-target-url');
                        const isActiveCheckbox = adminArea.querySelector('#ad-is-active');
                        const saveAdBtn = adminArea.querySelector('#save-ad-btn');
                        const cancelAdEditBtn = adminArea.querySelector('#cancel-ad-edit-btn');
                        const row = button.closest('tr');
                        if (!row || !row.dataset) return;
                        adIdInput.value = row.dataset.adId || '';
                        titleInput.value = row.dataset.title || '';
                        imageUrlInput.value = row.dataset.image || '';
                        targetUrlInput.value = row.dataset.target || '';
                        isActiveCheckbox.checked = row.dataset.active == '1';
                        saveAdBtn.textContent = 'Update Ad';
                        cancelAdEditBtn.style.display = 'inline-block';
                        adForm.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start'
                        });
                        titleInput.focus();
                    });
                });
                if (cancelAdEditBtn) {
                    cancelAdEditBtn.addEventListener('click', resetAdForm);
                }
                const resetProductForm = () => {
                    if (!productForm || !productIdInput || !saveProductBtn || !cancelProductEditBtn) return;
                    productForm.reset();
                    productIdInput.value = '';
                    currentProductImageInput.value = '';
                    productImagePreview.src = '';
                    productImagePreviewContainer.style.display = 'none';
                    removeProductImageCheckbox.checked = false;
                    saveProductBtn.textContent = getTranslatedString('Save Product');
                    cancelProductEditBtn.style.display = 'none';
                    productNameInput.focus();
                };
                adminArea.querySelectorAll('.edit-product-btn').forEach(button => {
                    button.addEventListener('click', () => {
                        if (!productForm || !productIdInput || !productNameInput || !productDescriptionInput || !productTagsInput || !productPriceInput || !productStoreInput || !productRatingInput || !productImagePreview || !productImagePreviewContainer || !currentProductImageInput || !removeProductImageCheckbox || !saveProductBtn || !cancelProductEditBtn) return;
                        const row = button.closest('tr');
                        if (!row || !row.dataset) return;
                        productIdInput.value = row.dataset.productId || '';
                        productNameInput.value = row.dataset.name || '';
                        productDescriptionInput.value = row.dataset.description || '';
                        productTagsInput.value = row.dataset.tags || '';
                        productPriceInput.value = row.dataset.price || '';
                        productStoreInput.value = row.dataset.store || '';
                        productRatingInput.value = row.dataset.rating || '';
                        const imagePath = row.dataset.image || '';
                        if (imagePath && imagePath.indexOf('placeholder.com') === -1) {
                            productImagePreview.src = imagePath;
                            productImagePreviewContainer.style.display = 'block';
                            currentProductImageInput.value = imagePath;
                            removeProductImageCheckbox.checked = false;
                        } else {
                            productImagePreview.src = '';
                            productImagePreviewContainer.style.display = 'none';
                            currentProductImageInput.value = '';
                        }
                        saveProductBtn.textContent = getTranslatedString('Update Product');
                        cancelProductEditBtn.style.display = 'inline-block';
                        productForm.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start'
                        });
                        productNameInput.focus();
                    });
                });
                if (cancelProductEditBtn) {
                    cancelProductEditBtn.addEventListener('click', resetProductForm);
                }
                if (productImageFile) {
                    productImageFile.addEventListener('change', () => {
                        if (productImageFile.files.length > 0) {
                            const file = productImageFile.files[0];
                            if (file.size > 2 * 1024 * 1024) {
                                showToast(getTranslatedString('file-size-exceeds'), 'error');
                                productImageFile.value = '';
                                return;
                            }
                            const allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
                            if (!allowedTypes.includes(file.type)) {
                                showToast(getTranslatedString('invalid-file-type'), 'error');
                                productImageFile.value = '';
                                return;
                            }
                            const reader = new FileReader();
                            reader.onload = (e) => {
                                productImagePreview.src = e.target.result;
                                productImagePreviewContainer.style.display = 'block';
                                removeProductImageCheckbox.checked = false;
                            };
                            reader.readAsDataURL(file);
                        } else {
                            if (currentProductImageInput.value) {
                                productImagePreview.src = currentProductImageInput.value;
                                productImagePreviewContainer.style.display = 'block';
                            } else {
                                productImagePreview.src = '';
                                productImagePreviewContainer.style.display = 'none';
                            }
                        }
                    });
                }
                if (removeProductImageCheckbox) {
                    removeProductImageCheckbox.addEventListener('change', () => {
                        if (removeProductImageCheckbox.checked) {
                            const confirmRemove = confirm(getTranslatedString('remove-image-confirm'));
                            if (confirmRemove) {
                                productImagePreview.src = '';
                                productImagePreviewContainer.style.display = 'none';
                                productImageFile.value = '';
                            } else {
                                removeProductImageCheckbox.checked = false;
                            }
                        } else {
                            if (currentProductImageInput.value) {
                                productImagePreview.src = currentProductImageInput.value;
                                productImagePreviewContainer.style.display = 'block';
                            }
                        }
                    });
                }
                if (restoreFileInput && restoreFileNameSpan) {
                    restoreFileInput.addEventListener('change', () => {
                        if (restoreFileInput.files.length > 0) {
                            restoreFileNameSpan.textContent = restoreFileInput.files[0].name;
                        } else {
                            restoreFileNameSpan.textContent = getTranslatedString('file-chosen');
                        }
                    });
                }
                if (adminTabs) {
                    adminTabs.addEventListener('click', (e) => {
                        const targetButton = e.target.closest('.admin-tab-button');
                        if (!targetButton) return;
                        adminTabs.querySelectorAll('.admin-tab-button').forEach(btn => {
                            btn.classList.remove('active');
                            btn.setAttribute('aria-selected', 'false');
                        });
                        adminArea.querySelectorAll('.admin-tab-panel').forEach(panel => {
                            panel.classList.remove('active');
                        });
                        targetButton.classList.add('active');
                        targetButton.setAttribute('aria-selected', 'true');
                        const targetPanelId = targetButton.getAttribute('aria-controls');
                        const targetPanel = document.getElementById(targetPanelId);
                        if (targetPanel) {
                            targetPanel.classList.add('active');
                        }
                    });
                }
                if (savedSearchesList) {
                    savedSearchesList.addEventListener('click', async (e) => {
                        if (e.target.matches('.load-saved-filter-btn')) {
                            const paramsToLoad = JSON.parse(e.target.dataset.params || '{}');
                            const newQueryString = new URLSearchParams(paramsToLoad).toString();
                            history.pushState({}, '', `?${newQueryString}`);
                            await fetchAndUpdateResults(paramsToLoad.page || 1, false, true);
                            showToast(`${getTranslatedString('Filter')} "${e.target.closest('tr').dataset.filterName}" ${getTranslatedString('loaded')}.`, 'info');
                            window.location.href = `?${newQueryString}`;
                        }
                    });
                }
            };
            document.body.addEventListener('click', (e) => {
                const isAdminLoggedInJS = <?= json_encode($isAdminLoggedIn) ?>;
                if (isAdminLoggedInJS || e.target.closest('a, button, input, select, textarea, .admin-section, .autocomplete-suggestions, .login-modal, .toast, .custom-context-menu')) {
                    clickCount = 0;
                    return;
                }
                clickCount++;
                const counterDebug = document.getElementById('click-counter-debug');
                if (counterDebug) counterDebug.textContent = `C: ${clickCount}`;
                clearTimeout(clickTimer);
                if (clickCount >= CLICK_THRESHOLD) {
                    clickCount = 0;
                    if (counterDebug) counterDebug.textContent = '';
                    if (adminLoginModal) {
                        adminLoginModal.style.display = 'block';
                        if (loginMessageElement) loginMessageElement.textContent = '';
                        adminLoginModal.querySelector('#username')?.focus();
                    }
                } else {
                    clickTimer = setTimeout(() => {
                        clickCount = 0;
                        if (counterDebug) counterDebug.textContent = '';
                    }, CLICK_TIMEOUT);
                }
            });
            if (closeLoginModalBtn) {
                closeLoginModalBtn.addEventListener('click', () => {
                    if (adminLoginModal) adminLoginModal.style.display = 'none';
                });
            }
            if (adminLoginModal) {
                adminLoginModal.addEventListener('click', (e) => {
                    if (e.target === adminLoginModal) {
                        adminLoginModal.style.display = 'none';
                    }
                });
            }
            if (filterForm) {
                filterForm.addEventListener('submit', (e) => {
                    e.preventDefault();
                    fetchAndUpdateResults(1, true);
                });
            }
            if (paginationContent) {
                paginationContent.addEventListener('click', (e) => {
                    const targetLink = e.target.closest('.page-link');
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
                fetchAndUpdateResults(new URLSearchParams(window.location.search).get('page') || 1, false, true);
            });
            if (themeToggleButton) {
                themeToggleButton.addEventListener('click', () => {
                    const newTheme = currentTheme === 'dark' ? 'light' : 'dark';
                    applyTheme(newTheme);
                });
            }
            if (gridViewBtn) {
                gridViewBtn.addEventListener('click', () => {
                    if (currentViewMode !== 'grid') {
                        currentViewMode = 'grid';
                        localStorage.setItem('viewMode', 'grid');
                        applyViewMode();
                    }
                });
            }
            if (listViewBtn) {
                listViewBtn.addEventListener('click', () => {
                    if (currentViewMode !== 'list') {
                        currentViewMode = 'list';
                        localStorage.setItem('viewMode', 'list');
                        applyViewMode();
                    }
                });
            }
            if (searchInput && suggestionsList) {
                searchInput.addEventListener('input', () => {
                    clearTimeout(autocompleteTimeout);
                    const query = searchInput.value;
                    if (query.length < 2) {
                        suggestionsList.style.display = 'none';
                        searchInput.setAttribute('aria-expanded', 'false');
                    }
                    autocompleteTimeout = setTimeout(() => fetchAutocomplete(query), 300);
                });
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
                            currentActive.click();
                        } else if (e.key === 'Escape') {
                            suggestionsList.style.display = 'none';
                            searchInput.setAttribute('aria-expanded', 'false');
                        }
                        if (newActive) {
                            if (currentActive) currentActive.classList.remove('active');
                            newActive.classList.add('active');
                            searchInput.setAttribute('aria-activedescendant', newActive.id);
                            newActive.scrollIntoView({
                                block: 'nearest'
                            });
                        }
                    }
                });
                document.addEventListener('click', (e) => {
                    if (!searchInput.contains(e.target) && !suggestionsList.contains(e.target)) {
                        suggestionsList.style.display = 'none';
                        searchInput.setAttribute('aria-expanded', 'false');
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
                            fetchAndUpdateResults(1, true);
                        }
                    }
                });
            }
            if (saveSearchBtn) {
                saveSearchBtn.addEventListener('click', async () => {
                    const currentParams = Object.fromEntries(new URLSearchParams(window.location.search));
                    delete currentParams.ajax;
                    delete currentParams.action;
                    delete currentParams[adminAccessParam];
                    const searchName = prompt(getTranslatedString('save-prompt'), currentParams.search || 'New Search');
                    if (searchName) {
                        const formData = new FormData();
                        formData.append('action', 'save_filter');
                        formData.append('csrf_token', '<?= generate_csrf_token() ?>');
                        formData.append('filter_name', searchName);
                        formData.append('filter_params', JSON.stringify(currentParams));
                        try {
                            const response = await fetch(`?${adminAccessParam}=true`, {
                                method: 'POST',
                                body: formData
                            });
                            const result = await response.text();
                            if (result.includes(getTranslatedString('Filter saved successfully.'))) {
                                showToast(`${getTranslatedString('Filter')} "${sanitize_output(searchName)}" ${getTranslatedString('saved')}.`, 'success');
                                loadSavedSearches();
                            } else {
                                showToast(`${getTranslatedString('Error saving filter')}: ${result}`, 'error');
                            }
                        } catch (error) {
                            console.error('Error saving filter:', error);
                            showToast(getTranslatedString('Error saving filter.'), 'error');
                        }
                    }
                });
            }
            if (savedSearchesList) {
                savedSearchesList.addEventListener('click', async (e) => {
                    if (e.target.matches('.load-search-btn')) {
                        const paramsToLoad = JSON.parse(e.target.dataset.params || '{}');
                        const newQueryString = new URLSearchParams(paramsToLoad).toString();
                        history.pushState({}, '', `?${newQueryString}`);
                        fetchAndUpdateResults(paramsToLoad.page || 1, false, true);
                        showToast(`${getTranslatedString('Filter')} "${e.target.closest('li').querySelector('.search-name').textContent}" ${getTranslatedString('loaded')}.`, 'info');
                    } else if (e.target.matches('.delete-search-btn')) {
                        const filterId = e.target.dataset.id;
                        const filterName = e.target.dataset.name;
                        if (filterId && confirm(getTranslatedString('delete-saved-confirm', {
                                searchName: filterName
                            }))) {
                            const formData = new FormData();
                            formData.append('action', 'delete_filter');
                            formData.append('csrf_token', '<?= generate_csrf_token() ?>');
                            formData.append('filter_id', filterId);
                            try {
                                const response = await fetch(`?${adminAccessParam}=true`, {
                                    method: 'POST',
                                    body: formData
                                });
                                const result = await response.text();
                                if (result.includes(getTranslatedString('Filter deleted successfully.'))) {
                                    showToast(`${getTranslatedString('Filter')} "${sanitize_output(filterName)}" ${getTranslatedString('deleted')}.`, 'success');
                                    loadSavedSearches();
                                } else {
                                    showToast(`${getTranslatedString('Error deleting filter')}: ${result}`, 'error');
                                }
                            } catch (error) {
                                console.error('Error deleting filter:', error);
                                showToast(getTranslatedString('Error deleting filter.'), 'error');
                            }
                        }
                    }
                });
            }
            applyTheme(currentTheme);
            applyViewMode();
            loadSavedSearches();
            const showAdminAreaInitial = <?= json_encode($showAdminArea) ?>;
            if (!showAdminAreaInitial) {
                const initialTotalResults = <?= $totalResults ?>;
                const initialCurrentPage = <?= $currentPage ?>;
                const initialTotalPages = <?= $totalPages ?>;
                if (resultsInfo) {
                    resultsInfo.textContent = getTranslatedString('results-info-template', {
                        currentPage: initialCurrentPage,
                        totalPages: initialTotalPages,
                        totalResults: initialTotalResults
                    });
                }
                const initialDidYouMean = <?= json_encode($didYouMeanSuggestions) ?>;
                if (didYouMeanSection && initialDidYouMean && initialDidYouMean.length > 0) {
                    let suggestionsHTML = `${getTranslatedString('did-you-mean')} `;
                    suggestionsHTML += initialDidYouMean.map((s, i) =>
                        `<a href="#" class="did-you-mean-link" data-suggestion="${sanitize_output(s)}">${sanitize_output(s)}</a>` +
                        (i < initialDidYouMean.length - 1 ? ` ${getTranslatedString('or')}` : '')
                    ).join('');
                    suggestionsHTML += '?';
                    didYouMeanSection.innerHTML = suggestionsHTML;
                }
            } else {
                setupAdminArea();
                if (adminArea) adminArea.style.display = 'block';
                const adminMessageElement = adminArea?.querySelector('.admin-message');
                if (adminMessageElement && adminMessageElement.textContent.trim() !== '') {
                    const messageText = adminMessageElement.textContent.trim();
                    const messageType = adminMessageElement.classList.contains('error') ? 'error' : 'success';
                    showToast(messageText, messageType);
                    adminMessageElement.remove();
                }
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