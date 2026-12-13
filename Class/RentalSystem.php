<?php
require_once 'Database.php';

class RentalSystem extends Database {

    private function jsonResponse($payload) {
        if (ob_get_level() > 0) {
            ob_clean();
        }
        return json_encode($payload);
    }

    private function getUploadsDir() {
        return __DIR__ . '/../uploads/';
    }

    private function getUploadsBaseUrl() {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $scheme = $isHttps ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        $projectRoot = preg_replace('#/API$#', '', $scriptDir);

        return "{$scheme}://{$host}{$projectRoot}/uploads/";
    }

    private function resolveImageUrl($filename, $subDir = '') {
        $cleanName = basename(trim((string)$filename));
        if ($cleanName === '' || $cleanName === 'default.png') {
            return '';
        }

        $relPath = $subDir !== '' ? rtrim($subDir, '/') . '/' . $cleanName : $cleanName;
        $diskPath = $this->getUploadsDir() . $relPath;
        if (!is_file($diskPath)) {
            return '';
        }

        $encodedPath = ($subDir !== '' ? rawurlencode(trim($subDir, '/')) . '/' : '') . rawurlencode($cleanName);
        return $this->getUploadsBaseUrl() . $encodedPath;
    }

    private function saveUploadedImage($file, $fieldName = 'image', $subDir = '', $prefix = '', &$errorReason = '') {
        $errorReason = '';
        $targetDir = $this->getUploadsDir() . ($subDir !== '' ? rtrim($subDir, '/') . '/' : '');

        if (!is_dir($targetDir) && !@mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            $errorReason = 'Failed to create upload directory.';
            return null;
        }

        if (!is_writable($targetDir)) {
            @chmod($targetDir, 0775);
        }

        if (!isset($file[$fieldName]) || !is_array($file[$fieldName])) {
            return null;
        }

        $uploadErr = (int)($file[$fieldName]['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadErr === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        if ($uploadErr !== UPLOAD_ERR_OK) {
            $errorReason = "Upload error code: {$uploadErr}";
            return null;
        }

        $tmpName = $file[$fieldName]['tmp_name'] ?? '';
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            $errorReason = 'Invalid uploaded temporary file.';
            return null;
        }

        $origName = $file[$fieldName]['name'] ?? 'image.jpg';
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (!in_array($ext, $allowedExt, true)) {
            $ext = 'jpg';
        }

        $fileName = ($prefix !== '' ? $prefix . '_' : '') . time() . '_' . uniqid() . '.' . $ext;
        $destination = $targetDir . $fileName;

        if (!@move_uploaded_file($tmpName, $destination)) {
            $errorReason = 'Failed to move uploaded file to destination.';
            return null;
        }

        return $fileName;
    }

    private function saveBase64Image($base64Data, $subDir = '', $prefix = '') {
        $raw = trim((string)$base64Data);
        if ($raw === '') {
            return null;
        }

        $ext = 'jpg';
        if (preg_match('/^data:image\/([a-zA-Z0-9+]+);base64,(.+)$/s', $raw, $matches)) {
            $mimeExt = strtolower($matches[1]);
            $ext = $mimeExt === 'jpeg' ? 'jpg' : (in_array($mimeExt, ['jpg', 'png', 'webp', 'gif'], true) ? $mimeExt : 'jpg');
            $raw = $matches[2];
        }

        $decoded = base64_decode($raw, true);
        if ($decoded === false || strlen($decoded) === 0) {
            return null;
        }

        $targetDir = $this->getUploadsDir() . ($subDir !== '' ? rtrim($subDir, '/') . '/' : '');
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            return null;
        }

        $fileName = ($prefix !== '' ? $prefix . '_' : '') . time() . '_' . uniqid() . '.' . $ext;
        $destination = $targetDir . $fileName;

        if (@file_put_contents($destination, $decoded) === false) {
            return null;
        }

        return $fileName;
    }

    // 1. User Login
    public function login($username, $pass) {
        $sql = "SELECT * FROM users WHERE username=? AND Password=?";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("ss", $username, $pass);
        $stmt->execute();
        $data = $stmt->get_result();

        if ($row = $data->fetch_assoc()) {
            return $this->jsonResponse([
                'success' => true,
                'message' => 'Login Successful!',
                'username' => $row['username'],
                'Role' => $row['Role'],
                'FullName' => $row['FullName']
            ]);
        } else {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Invalid Credentials'
            ]);
        }
    }

    // 1b. Create New User Account (Client / Customer)
    public function register($fullName, $username, $pass, $role = 'customer', $file = []) {
        $fullName = trim($fullName);
        $username = trim($username);
        $role = strtolower(trim($role)) === 'admin' ? 'customer' : (trim($role) ?: 'customer');

        if ($fullName === '' || $username === '' || $pass === '') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Full name, username, and password are required.'
            ]);
        }

        $checkSql = "SELECT username FROM users WHERE username = ? LIMIT 1";
        $checkStmt = $this->conn->prepare($checkSql);
        $checkStmt->bind_param("s", $username);
        $checkStmt->execute();
        $checkStmt->store_result();

        if ($checkStmt->num_rows > 0) {
            $checkStmt->close();
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Username is already taken.'
            ]);
        }
        $checkStmt->close();

        $uploadErr = '';
        $avatarName = $this->saveUploadedImage($file, 'avatar', 'avatars', 'avatar', $uploadErr) ?? '';

        $sql = "INSERT INTO users (username, Password, Role, FullName) VALUES (?, ?, ?, ?)";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("ssss", $username, $pass, $role, $fullName);
        $ok = $stmt->execute();
        $stmt->close();

        if ($ok) {
            return $this->jsonResponse([
                'success' => true,
                'message' => 'Account created! You can now log in.',
                'username' => $username,
                'Role' => $role,
                'FullName' => $fullName,
                'avatar_url' => $avatarName !== '' ? $this->resolveImageUrl($avatarName, 'avatars') : ''
            ]);
        }

        return $this->jsonResponse([
            'success' => false,
            'message' => 'Failed to create account.'
        ]);
    }

    // 2. Admin Dashboard Stats
    public function getDashboardStats() {
        $total = $this->conn->query("SELECT COUNT(*) as count FROM orders")->fetch_assoc()['count'] ?? 0;
        $new = $this->conn->query("SELECT COUNT(*) as count FROM orders WHERE status IN ('Pending', 'New')")->fetch_assoc()['count'] ?? 0;
        $packed = $this->conn->query("SELECT COUNT(*) as count FROM orders WHERE status='Packed'")->fetch_assoc()['count'] ?? 0;
        $dispatched = $this->conn->query("SELECT COUNT(*) as count FROM orders WHERE status='Dispatched'")->fetch_assoc()['count'] ?? 0;

        return $this->jsonResponse([
            'total_orders' => (int)$total,
            'new_orders' => (int)$new,
            'packed_orders' => (int)$packed,
            'dispatched_orders' => (int)$dispatched
        ]);
    }

    // 3. Display All Items (Includes full image URL for Flutter)
    public function displayItems() {
        $categoryMap = [
            1 => 'Casual Tee',
            2 => 'Oversized',
            3 => 'Graphic',
            4 => 'Streetwear',
            5 => 'Polo',
            6 => 'Vintage',
        ];
        $sql = "SELECT * FROM items ORDER BY id DESC";
        $res = $this->conn->query($sql);
        $items = [];

        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $catId = (int)($row['category_id'] ?? 1);
                $row['category_name'] = $categoryMap[$catId] ?? 'Casual Tee';
                $img = trim($row['image'] ?? '');
                $row['image_url'] = $this->resolveImageUrl($img);
                $items[] = $row;
            }
        }
        return $this->jsonResponse($items);
    }

    // 4. Add Item with Image Upload
    public function addItemWithImage($category_id, $name, $size, $color, $price, $file, $quantity = 10, $imageBase64 = '') {
        $name = trim((string)$name);
        $size = trim((string)$size) ?: 'M';
        $color = trim((string)$color) ?: 'Black';

        if ($name === '') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'T-shirt name is required.'
            ]);
        }

        $imageName = 'default.png';
        $uploadWarning = '';

        $uploadErr = '';
        $savedFile = $this->saveUploadedImage($file, 'image', '', 'tee', $uploadErr);
        if ($savedFile !== null) {
            $imageName = $savedFile;
        } else {
            if ($uploadErr !== '') {
                $uploadWarning = $uploadErr;
            }
            $savedB64 = $this->saveBase64Image($imageBase64, '', 'tee');
            if ($savedB64 !== null) {
                $imageName = $savedB64;
                $uploadWarning = '';
            }
        }

        $category_id = (int)$category_id;
        $price = max(0, (float)$price);
        $quantity = max(0, (int)$quantity);

        $sql = "INSERT INTO items (category_id, name, size, color, price_per_day, quantity, image)
                VALUES (?, ?, ?, ?, ?, ?, ?)";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("isssdis", $category_id, $name, $size, $color, $price, $quantity, $imageName);
        $success = $stmt->execute();
        $stmt->close();

        $imageUrl = $this->resolveImageUrl($imageName);
        $message = $success
            ? ($uploadWarning !== '' ? "T-shirt published (no image saved: {$uploadWarning})." : 'T-shirt published!')
            : 'Failed to save item.';

        return $this->jsonResponse([
            'success' => $success,
            'message' => $message,
            'image' => $imageName,
            'image_url' => $imageUrl
        ]);
    }

    // 5. Delete Item (Admin)
    public function deleteItem($id) {
        $id = (int)$id;
        $sql = "DELETE FROM items WHERE id=?";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("i", $id);
        $success = $stmt->execute();
        $stmt->close();
        return $this->jsonResponse(['success' => $success]);
    }

    // 5b. Update Item Stock (Admin)
    public function updateItemStock($id, $quantity) {
        $id = (int)$id;
        $quantity = max(0, (int)$quantity);

        $sql = "UPDATE items SET quantity = ? WHERE id = ?";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("ii", $quantity, $id);
        $success = $stmt->execute();
        $stmt->close();

        return $this->jsonResponse([
            'success' => $success,
            'message' => $success ? 'Stock updated!' : 'Failed to update stock.',
            'quantity' => $quantity
        ]);
    }

    // 5c. Edit / Update Full Item Details (Admin)
    public function updateItem($id, $category_id, $name, $size, $color, $price, $quantity, $file = [], $imageBase64 = '') {
        $id = (int)$id;
        $category_id = (int)$category_id;
        $name = trim((string)$name);
        $size = trim((string)$size);
        $color = trim((string)$color);
        $price = max(0, (float)$price);
        $quantity = max(0, (int)$quantity);

        if ($id <= 0 || $name === '') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Valid item ID and name are required.'
            ]);
        }

        $getSql = "SELECT image FROM items WHERE id = ? LIMIT 1";
        $getStmt = $this->conn->prepare($getSql);
        $getStmt->bind_param("i", $id);
        $getStmt->execute();
        $existing = $getStmt->get_result()->fetch_assoc();
        $getStmt->close();

        if (!$existing) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'T-shirt item not found.'
            ]);
        }

        $oldImageName = basename(trim((string)($existing['image'] ?? 'default.png'))) ?: 'default.png';
        $imageName = $oldImageName;
        $uploadWarning = '';

        $uploadErr = '';
        $newImageName = $this->saveUploadedImage($file, 'image', '', 'tee', $uploadErr);
        if ($newImageName === null && trim((string)$imageBase64) !== '') {
            $newImageName = $this->saveBase64Image($imageBase64, '', 'tee');
        }

        if ($newImageName !== null) {
            if ($oldImageName !== '' && $oldImageName !== 'default.png') {
                $oldPath = $this->getUploadsDir() . $oldImageName;
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }
            $imageName = $newImageName;
        } elseif ($uploadErr !== '') {
            $uploadWarning = $uploadErr;
        }

        $sql = "UPDATE items
                SET category_id = ?, name = ?, size = ?, color = ?, price_per_day = ?, quantity = ?, image = ?
                WHERE id = ?";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("isssdisi", $category_id, $name, $size, $color, $price, $quantity, $imageName, $id);
        $success = $stmt->execute();
        $stmt->close();

        $imageUrl = $this->resolveImageUrl($imageName);
        $message = $success
            ? ($uploadWarning !== '' ? "T-shirt updated (image not changed: {$uploadWarning})." : 'T-shirt updated!')
            : 'Failed to update t-shirt.';

        return $this->jsonResponse([
            'success' => $success,
            'message' => $message,
            'image' => $imageName,
            'image_url' => $imageUrl
        ]);
    }

    // 6. Place Order (Customer) - Creates a 'Pending' order without deducting stock yet
    public function placeOrder($username, $item_id, $rental_days, $total_price) {
        $username = trim((string)$username);
        $item_id = (int)$item_id;
        $rental_days = max(1, (int)$rental_days);

        if ($username === '' || $item_id <= 0) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Invalid user or t-shirt selection.'
            ]);
        }

        $checkSql = "SELECT quantity, price_per_day FROM items WHERE id = ? LIMIT 1";
        $checkStmt = $this->conn->prepare($checkSql);
        $checkStmt->bind_param("i", $item_id);
        $checkStmt->execute();
        $itemRow = $checkStmt->get_result()->fetch_assoc();
        $checkStmt->close();

        if (!$itemRow) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'T-shirt item not found.'
            ]);
        }

        $currentStock = (int)($itemRow['quantity'] ?? 0);
        if ($currentStock <= 0) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'This t-shirt is currently out of stock.'
            ]);
        }

        $rate = (float)($itemRow['price_per_day'] ?? 0);
        $computedTotal = $rate > 0 ? round($rate * $rental_days, 2) : max(0, (float)$total_price);

        $sql = "INSERT INTO orders (username, item_id, rental_days, total_price, status)
                VALUES (?, ?, ?, ?, 'Pending')";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("siid", $username, $item_id, $rental_days, $computedTotal);
        $success = $stmt->execute();
        $stmt->close();

        if (!$success) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Failed to submit rental request.'
            ]);
        }

        return $this->jsonResponse([
            'success' => true,
            'message' => 'Rental request sent! Status: Pending admin confirmation.',
            'status' => 'Pending',
            'total_price' => $computedTotal,
            'remaining_stock' => $currentStock
        ]);
    }

    // 7. Display Orders (All for Admin or filtered by username for Customer)
    public function displayOrders($username = null) {
        if ($username !== null && trim($username) !== '') {
            $u = trim($username);
            $sql = "SELECT o.*, i.name AS item_name, i.image AS item_image, i.size AS item_size, i.color AS item_color, i.price_per_day
                    FROM orders o
                    LEFT JOIN items i ON o.item_id = i.id
                    WHERE o.username = ?
                    ORDER BY o.id DESC";
            $stmt = $this->conn->prepare($sql);
            $stmt->bind_param("s", $u);
            $stmt->execute();
            $res = $stmt->get_result();
        } else {
            $sql = "SELECT o.*, i.name AS item_name, i.image AS item_image, i.size AS item_size, i.color AS item_color, i.price_per_day
                    FROM orders o
                    LEFT JOIN items i ON o.item_id = i.id
                    ORDER BY o.id DESC";
            $res = $this->conn->query($sql);
        }

        $orders = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $img = trim($row['item_image'] ?? '');
                $row['item_image_url'] = $this->resolveImageUrl($img);
                $orders[] = $row;
            }
        }
        return $this->jsonResponse($orders);
    }

    // 8. Update Order Status (Admin / Cancel) - Deducts stock on confirmation; restores if returned/cancelled after deduction
    public function updateOrderStatus($order_id, $status) {
        $order_id = (int)$order_id;
        $status = trim((string)$status);

        $getSql = "SELECT item_id, status FROM orders WHERE id = ? LIMIT 1";
        $getStmt = $this->conn->prepare($getSql);
        $getStmt->bind_param("i", $order_id);
        $getStmt->execute();
        $orderRow = $getStmt->get_result()->fetch_assoc();
        $getStmt->close();

        if (!$orderRow) {
            return $this->jsonResponse(['success' => false, 'message' => 'Order not found.']);
        }

        $prevStatus = trim((string)($orderRow['status'] ?? 'Pending'));
        $itemId = (int)($orderRow['item_id'] ?? 0);

        $deductedStatuses = ['Confirmed', 'Accepted', 'Packed', 'Dispatched', 'Rented', 'Returned'];
        $restoredStatuses = ['Returned', 'Cancelled', 'Rejected'];

        $wasDeducted = in_array($prevStatus, $deductedStatuses, true);
        $willBeDeducted = in_array($status, $deductedStatuses, true);
        $willBeRestored = in_array($status, $restoredStatuses, true);

        $this->conn->begin_transaction();
        try {
            if (!$wasDeducted && $willBeDeducted && $itemId > 0) {
                $deductSql = "UPDATE items SET quantity = quantity - 1 WHERE id = ? AND quantity > 0";
                $deductStmt = $this->conn->prepare($deductSql);
                $deductStmt->bind_param("i", $itemId);
                $deductStmt->execute();
                $affected = $deductStmt->affected_rows;
                $deductStmt->close();

                if ($affected <= 0) {
                    $this->conn->rollback();
                    return $this->jsonResponse([
                        'success' => false,
                        'message' => 'Cannot confirm: item is out of stock.'
                    ]);
                }
            }

            $sql = "UPDATE orders SET status = ? WHERE id = ?";
            $stmt = $this->conn->prepare($sql);
            $stmt->bind_param("si", $status, $order_id);
            $success = $stmt->execute();
            $stmt->close();

            if ($success && $itemId > 0 && $wasDeducted && $willBeRestored && !in_array($prevStatus, $restoredStatuses, true)) {
                $restoreSql = "UPDATE items SET quantity = quantity + 1 WHERE id = ?";
                $restoreStmt = $this->conn->prepare($restoreSql);
                $restoreStmt->bind_param("i", $itemId);
                $restoreStmt->execute();
                $restoreStmt->close();
            }

            $this->conn->commit();
            return $this->jsonResponse([
                'success' => $success,
                'status' => $status,
                'message' => 'Order status updated to ' . $status
            ]);
        } catch (Throwable $e) {
            $this->conn->rollback();
            return $this->jsonResponse(['success' => false, 'message' => 'Failed to update status.']);
        }
    }
}