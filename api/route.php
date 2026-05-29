<?php
header('Content-Type: application/json; charset=utf-8');
session_start();
require '../db.php';
require '../inc/RouteHelper.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(array('error' => 'Не авторизован'));
    exit;
}

$courier_id = ($_SESSION['role_code'] === 'courier')
    ? (int)$_SESSION['user_id']
    : (isset($_GET['courier_id']) ? (int)$_GET['courier_id'] : 0);

if (!$courier_id) {
    echo json_encode(array('error' => 'Не указан курьер'));
    exit;
}

$cStmt = $pdo->prepare("
    SELECT c.lat, c.lng, c.transport_type, d.lat AS ds_lat, d.lng AS ds_lng
    FROM couriers c
    LEFT JOIN darkstores d ON d.id = c.darkstore_id
    WHERE c.user_id = ?
");
$cStmt->execute(array($courier_id));
$cur = $cStmt->fetch();

$startLat = $cur && $cur['lat'] ? (float)$cur['lat'] : ($cur && $cur['ds_lat'] ? (float)$cur['ds_lat'] : 57.626559);
$startLng = $cur && $cur['lng'] ? (float)$cur['lng'] : ($cur && $cur['ds_lng'] ? (float)$cur['ds_lng'] : 39.893813);
$finishLat = $cur && $cur['ds_lat'] ? (float)$cur['ds_lat'] : null;
$finishLng = $cur && $cur['ds_lng'] ? (float)$cur['ds_lng'] : null;
$transportType = $cur && $cur['transport_type'] ? $cur['transport_type'] : 'велосипед';

$stmt = $pdo->prepare("
    SELECT o.id, o.city, o.street, o.house, o.building, o.entrance, o.floor, o.apartment,
           o.lat, o.lng, o.status, o.total_weight,
           cl.name AS client_name, cl.phone AS client_phone
    FROM orders o
    JOIN clients cl ON cl.id = o.client_id
    WHERE o.courier_id = ? AND o.status NOT IN ('доставлен','отменён')
    ORDER BY o.id ASC
");
$stmt->execute(array($courier_id));
$orders = $stmt->fetchAll();
$route = RouteHelper::optimizeOrderSequence($orders, $startLat, $startLng, $finishLat, $finishLng);

foreach ($route as $index => $order) {
    $route[$index]['address'] = RouteHelper::formatOrderAddress($order);
}

$distanceKm = RouteHelper::routeDistance($route, $startLat, $startLng, $finishLat, $finishLng);

echo json_encode(array(
    'courier_lat' => $startLat,
    'courier_lng' => $startLng,
    'darkstore_lat' => $finishLat,
    'darkstore_lng' => $finishLng,
    'transport_type' => $transportType,
    'route' => array_values($route),
    'total' => count($route),
    'distance_km' => $distanceKm,
    'eta_minutes' => RouteHelper::estimateMinutes($distanceKm, $transportType, count($route))
), JSON_UNESCAPED_UNICODE);
