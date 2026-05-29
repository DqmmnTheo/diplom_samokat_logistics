<?php
header('Content-Type: application/json; charset=utf-8');
session_start();
require '../db.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(array('error' => 'Не авторизован'));
    exit;
}

$status     = isset($_GET['status'])     ? $_GET['status']       : '';
$courier_id = isset($_GET['courier_id']) ? (int)$_GET['courier_id'] : 0;
$role       = $_SESSION['role_code'];

$sql    = "SELECT o.*, cl.name AS client_name, cl.phone AS client_phone, u.fio AS courier_name
           FROM orders o JOIN clients cl ON cl.id = o.client_id
           LEFT JOIN users u ON u.id = o.courier_id WHERE 1=1";
$params = array();

if ($role === 'courier') {
    $sql .= " AND o.courier_id = ?";
    $params[] = (int)$_SESSION['user_id'];
} else {
    if ($status)     { $sql .= " AND o.status = ?";    $params[] = $status; }
    if ($courier_id) { $sql .= " AND o.courier_id = ?"; $params[] = $courier_id; }
}

$sql .= " ORDER BY o.id DESC LIMIT 200";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
echo json_encode($stmt->fetchAll(), JSON_UNESCAPED_UNICODE);
