<?php
header('Content-Type: application/json; charset=utf-8');
session_start();
require '../db.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(array('error' => 'Не авторизован')); exit;
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!$data) $data = $_POST;

$order_id = isset($data['order_id']) ? (int)$data['order_id'] : 0;
$status   = isset($data['status'])   ? $data['status']        : '';
$allowed  = array('новый','назначен','в пути','доставлен','отменён');
$role     = $_SESSION['role_code'];

if (!$order_id || !in_array($status, $allowed)) {
    echo json_encode(array('error' => 'Неверные параметры')); exit;
}

if ($role === 'courier') {
    $stmt = $pdo->prepare("UPDATE orders SET status = ?, delivered_at = ".($status === 'доставлен' ? 'NOW()' : 'NULL')." WHERE id = ? AND courier_id = ?");
    $stmt->execute(array($status, $order_id, $_SESSION['user_id']));

    if ($status === 'доставлен' && $stmt->rowCount() > 0) {
        $pointStmt = $pdo->prepare("SELECT lat, lng FROM orders WHERE id = ? AND courier_id = ?");
        $pointStmt->execute(array($order_id, $_SESSION['user_id']));
        $deliveryPoint = $pointStmt->fetch();

        if ($deliveryPoint && $deliveryPoint['lat'] && $deliveryPoint['lng']) {
            $updateCourier = $pdo->prepare("UPDATE couriers SET lat = ?, lng = ? WHERE user_id = ?");
            $updateCourier->execute(array($deliveryPoint['lat'], $deliveryPoint['lng'], $_SESSION['user_id']));
        }
    }
} else {
    $stmt = $pdo->prepare("UPDATE orders SET status = ?, delivered_at = ".($status === 'доставлен' ? 'NOW()' : 'NULL')." WHERE id = ?");
    $stmt->execute(array($status, $order_id));
}

echo json_encode(array('ok' => true, 'affected' => $stmt->rowCount()));
