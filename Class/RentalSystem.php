<?php
require_once 'Database.php';

class RentalSystem extends Database {

    private function jsonResponse($payload) {
        if (ob_get_level() > 0) {
            ob_clean();
        }
        return json_encode($payload);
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

        $avatarName = '';
        if (isset($file['avatar']) && $file['avatar']['error'] == 0) {
            $targetDir = __DIR__ . "/../uploads/avatars/";
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0775, true);
            }
            $ext = strtolower(pathinfo($file['avatar']['name'], PATHINFO_EXTENSION)) ?: 'jpg';
            $avatarName = "avatar_" . time() . "_" . uniqid() . "." . $ext;
            move_uploaded_file($file['avatar']['tmp_name'], $targetDir . $avatarName);
        }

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
                'avatar_url' => $avatarName !== '' ? $this->getUploadsBaseUrl() . "avatars/" . $avatarName : ''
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
        $new = $this->conn->query("SELECT COUNT(*) as count FROM orders WHERE status='New'")->fetch_assoc()['count'] ?? 0;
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
        $baseUrl = $this->getUploadsBaseUrl();

        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $catId = (int)($row['category_id'] ?? 1);
                $row['category_name'] = $categoryMap[$catId] ?? 'Casual Tee';
                $img = trim($row['image'] ?? '');
                $row['image_url'] = ($img !== '' && $img !== 'default.png')
                    ? $baseUrl . rawurlencode($img)
                    : '';
                $items[] = $row;
            }
        }
        return $this->jsonResponse($items);
    }

    // 4. Add Item with Image Upload
    public function addItemWithImage($category_id, $name, $size, $color, $price, $file, $quantity = 10) {
        $imageName = "default.png";

        if (isset($file['image']) && $file['image']['error'] == 0) {
            $targetDir = __DIR__ . "/../uploads/";
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0775, true);
            }
            $ext = strtolower(pathinfo($file['image']['name'], PATHINFO_EXTENSION)) ?: 'jpg';
            $imageName = time() . "_" . uniqid() . "." . $ext;
            $targetFilePath = $targetDir . $imageName;

            move_uploaded_file($file['image']['tmp_name'], $targetFilePath);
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

        $imageUrl = ($imageName !== '' && $imageName !== 'default.png')
            ? $this->getUploadsBaseUrl() . rawurlencode($imageName)
            : '';

        return $this->jsonResponse([
            'success' => $success,
            'message' => $success ? 'T-shirt published!' : 'Failed to save item.',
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
    public function updateItem($id, $category_id, $name, $size, $color, $price, $quantity, $file = []) {
        $id = (int)$id;
        $category_id = (int)$category_id;
        $name = trim($name);
        $size = trim($size);
        $color = trim($color);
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

        $imageName = $existing['image'] ?: 'default.png';

        if (isset($file['image']) && $file['image']['error'] == 0) {
            $targetDir = __DIR__ . "/../uploads/";
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0775, true);
            }
            $ext = strtolower(pathinfo($file['image']['name'], PATHINFO_EXTENSION)) ?: 'jpg';
            $newImageName = time() . "_" . uniqid() . "." . $ext;
            if (move_uploaded_file($file['image']['tmp_name'], $targetDir . $newImageName)) {
                if ($imageName !== '' && $imageName !== 'default.png' && file_exists($targetDir . $imageName)) {
                    @unlink($targetDir . $imageName);
                }
                $imageName = $newImageName;
            }
        }

        $sql = "UPDATE items
                SET category_id = ?, name = ?, size = ?, color = ?, price_per_day = ?, quantity = ?, image = ?
                WHERE id = ?";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("isssdisi", $category_id, $name, $size, $color, $price, $quantity, $imageName, $id);
        $success = $stmt->execute();
        $stmt->close();

        $imageUrl = ($imageName !== '' && $imageName !== 'default.png')
            ? $this->getUploadsBaseUrl() . rawurlencode($imageName)
            : '';

        return $this->jsonResponse([
            'success' => $success,
            'message' => $success ? 'T-shirt updated!' : 'Failed to update t-shirt.',
            'image' => $imageName,
            'image_url' => $imageUrl
        ]);
    }

    // 6. Place Order (Customer)
    public function placeOrder($username, $item_id, $rental_days, $total_price) {
        $username = trim($username);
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

        $this->conn->begin_transaction();
        try {
            $deductSql = "UPDATE items SET quantity = quantity - 1 WHERE id = ? AND quantity > 0";
            $deductStmt = $this->conn->prepare($deductSql);
            $deductStmt->bind_param("i", $item_id);
            $deductStmt->execute();
            $affectedStock = $deductStmt->affected_rows;
            $deductStmt->close();

            if ($affectedStock <= 0) {
                $this->conn->rollback();
                return $this->jsonResponse([
                    'success' => false,
                    'message' => 'This t-shirt just ran out of stock.'
                ]);
            }

            $sql = "INSERT INTO orders (username, item_id, rental_days, total_price, status)
                    VALUES (?, ?, ?, ?, 'New')";
            $stmt = $this->conn->prepare($sql);
            $stmt->bind_param("siid", $username, $item_id, $rental_days, $computedTotal);
            $success = $stmt->execute();
            $stmt->close();

            if (!$success) {
                $this->conn->rollback();
                return $this->jsonResponse([
                    'success' => false,
                    'message' => 'Failed to place order.'
                ]);
            }

            $this->conn->commit();
            return $this->jsonResponse([
                'success' => true,
                'message' => 'Rental order placed!',
                'total_price' => $computedTotal,
                'remaining_stock' => $currentStock - 1
            ]);
        } catch (Throwable $e) {
            $this->conn->rollback();
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Failed to place order.'
            ]);
        }
    }

    // 7. Display Orders (All for Admin or filtered by username for Customer)
    public function displayOrders($username = null) {
        $baseUrl = $this->getUploadsBaseUrl();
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
        while ($row = $res->fetch_assoc()) {
            $img = trim($row['item_image'] ?? '');
            $row['item_image_url'] = ($img !== '' && $img !== 'default.png')
                ? $baseUrl . rawurlencode($img)
                : '';
            $orders[] = $row;
        }
        return $this->jsonResponse($orders);
    }

    // 8. Update Order Status (Admin)
    public function updateOrderStatus($order_id, $status) {
        $order_id = (int)$order_id;
        $status = trim($status);

        $getSql = "SELECT item_id, status FROM orders WHERE id = ? LIMIT 1";
        $getStmt = $this->conn->prepare($getSql);
        $getStmt->bind_param("i", $order_id);
        $getStmt->execute();
        $orderRow = $getStmt->get_result()->fetch_assoc();
        $getStmt->close();

        if (!$orderRow) {
            return $this->jsonResponse(['success' => false, 'message' => 'Order not found.']);
        }

        $prevStatus = $orderRow['status'] ?? '';
        $itemId = (int)($orderRow['item_id'] ?? 0);

        $this->conn->begin_transaction();
        try {
            $sql = "UPDATE orders SET status = ? WHERE id = ?";
            $stmt = $this->conn->prepare($sql);
            $stmt->bind_param("si", $status, $order_id);
            $success = $stmt->execute();
            $stmt->close();

            $restoredStatuses = ['Returned', 'Cancelled'];
            if ($success && $itemId > 0 && in_array($status, $restoredStatuses, true) && !in_array($prevStatus, $restoredStatuses, true)) {
                $restoreSql = "UPDATE items SET quantity = quantity + 1 WHERE id = ?";
                $restoreStmt = $this->conn->prepare($restoreSql);
                $restoreStmt->bind_param("i", $itemId);
                $restoreStmt->execute();
                $restoreStmt->close();
            }

            $this->conn->commit();
            return $this->jsonResponse([
                'success' => $success,
                'status' => $status
            ]);
        } catch (Throwable $e) {
            $this->conn->rollback();
            return $this->jsonResponse(['success' => false]);
        }
    }
}
?>