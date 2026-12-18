<?php
ob_start();
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require_once __DIR__ . '/../Class/RentalSystem.php';

$system = new RentalSystem();
$op = $_POST['op'] ?? $_GET['op'] ?? '';

switch ($op) {
    case 'login':
        echo $system->login($_POST['username'] ?? '', $_POST['pw'] ?? '');
        break;

    case 'register':
        echo $system->register(
            $_POST['full_name'] ?? $_POST['FullName'] ?? '',
            $_POST['username'] ?? '',
            $_POST['pw'] ?? $_POST['password'] ?? '',
            $_POST['role'] ?? 'customer',
            $_FILES
        );
        break;

    case 'dashboard_stats':
        echo $system->getDashboardStats();
        break;

    case 'display_items':
        echo $system->displayItems();
        break;

    case 'add_item':
        echo $system->addItemWithImage(
            $_POST['category_id'] ?? 1,
            $_POST['name'] ?? '',
            $_POST['size'] ?? 'M',
            $_POST['color'] ?? 'Black',
            $_POST['price'] ?? 0,
            $_FILES,
            $_POST['quantity'] ?? 10,
            $_POST['image_base64'] ?? ''
        );
        break;

    case 'delete_item':
        echo $system->deleteItem($_POST['id'] ?? 0);
        break;

    case 'update_stock':
        echo $system->updateItemStock($_POST['id'] ?? 0, $_POST['quantity'] ?? 0);
        break;

    case 'update_item':
        echo $system->updateItem(
            $_POST['id'] ?? 0,
            $_POST['category_id'] ?? 1,
            $_POST['name'] ?? '',
            $_POST['size'] ?? 'M',
            $_POST['color'] ?? 'Black',
            $_POST['price'] ?? $_POST['price_per_day'] ?? 0,
            $_POST['quantity'] ?? 0,
            $_FILES,
            $_POST['image_base64'] ?? ''
        );
        break;

    case 'place_order':
        echo $system->placeOrder(
            $_POST['username'] ?? '',
            $_POST['item_id'] ?? 0,
            $_POST['rental_days'] ?? 1,
            $_POST['total_price'] ?? 0
        );
        break;

    case 'display_orders':
        echo $system->displayOrders($_POST['username'] ?? $_GET['username'] ?? null);
        break;

    case 'update_order_status':
        echo $system->updateOrderStatus($_POST['order_id'] ?? 0, $_POST['status'] ?? 'New');
        break;

    case 'image':
        $file = basename($_GET['file'] ?? $_POST['file'] ?? '');
        $subDir = (($_GET['dir'] ?? $_POST['dir'] ?? '') === 'avatars') ? 'avatars/' : '';
        $baseUploads = realpath(__DIR__ . '/../uploads');
        $targetPath = $baseUploads ? realpath($baseUploads . '/' . $subDir . $file) : false;

        if (
            $file === '' ||
            $baseUploads === false ||
            $targetPath === false ||
            strpos($targetPath, $baseUploads . DIRECTORY_SEPARATOR) !== 0 ||
            !is_file($targetPath)
        ) {
            http_response_code(404);
            exit;
        }

        $ext = strtolower(pathinfo($targetPath, PATHINFO_EXTENSION));
        $mimes = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
        ];

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Access-Control-Allow-Origin: *');
        header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
        readfile($targetPath);
        exit;

    default:
        echo json_encode(['success' => false, 'message' => 'Unknown operation: ' . $op]);
        break;
}