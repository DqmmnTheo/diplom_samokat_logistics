<?php
session_start();
require 'db.php';
require 'inc/functions.php';
require 'inc/RouteHelper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_code'] !== 'courier') {
    header('Location: index.php'); exit;
}

$uid = (int)$_SESSION['user_id'];

// Данные курьера
$stmtC = $pdo->prepare("SELECT c.*, u.fio, d.name as ds_name, d.lat as ds_lat, d.lng as ds_lng 
                        FROM couriers c 
                        JOIN users u ON u.id = c.user_id 
                        JOIN darkstores d ON d.id = c.darkstore_id
                        WHERE c.user_id = ?");
$stmtC->execute([$uid]);
$courier = $stmtC->fetch();

if (!$courier) {
    die("Профиль курьера не найден. Обратитесь к администратору.");
}

$capacity_limit_kg = ($courier['transport_type'] === 'велосипед')
    ? 25.0
    : (float)$courier['max_weight_kg'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'arrive_base') {
    $pdo->prepare("UPDATE couriers SET status = 'в смене', lat = ?, lng = ? WHERE user_id = ?")
        ->execute([$courier['ds_lat'], $courier['ds_lng'], $uid]);
    $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)")
        ->execute([$uid, "Курьер отметил прибытие на склад"]);
    header('Location: courier.php?ok=at_base'); exit;
}

// Изменение статуса заказа
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'change_status') {
    $oid    = (int)$_POST['order_id'];
    $status = $_POST['status'];

    if ($status === 'в пути') {
        $otherInProgressStmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE courier_id = ? AND status = 'в пути' AND id <> ?");
        $otherInProgressStmt->execute([$uid, $oid]);
        if ((int)$otherInProgressStmt->fetchColumn() > 0) {
            header('Location: courier.php?err=other_in_progress'); exit;
        }
    }

    $pdo->prepare("UPDATE orders SET status = ?, delivered_at = ".($status=='доставлен'?'NOW()':'NULL')." WHERE id = ? AND courier_id = ?")
        ->execute([$status, $oid, $uid]);

    if ($status === 'доставлен') {
        $pointStmt = $pdo->prepare("SELECT lat, lng FROM orders WHERE id = ? AND courier_id = ?");
        $pointStmt->execute([$oid, $uid]);
        $deliveryPoint = $pointStmt->fetch();

        if ($deliveryPoint && $deliveryPoint['lat'] && $deliveryPoint['lng']) {
            $pdo->prepare("UPDATE couriers SET lat = ?, lng = ? WHERE user_id = ?")
                ->execute([$deliveryPoint['lat'], $deliveryPoint['lng'], $uid]);
        }

        $activeLeftStmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE courier_id = ? AND status NOT IN ('доставлен','отменён')");
        $activeLeftStmt->execute([$uid]);
        $activeLeft = (int)$activeLeftStmt->fetchColumn();

        if ($activeLeft === 0) {
            $pdo->prepare("UPDATE couriers SET status = 'в смене' WHERE user_id = ?")
                ->execute([$uid]);
        } else {
            $pdo->prepare("UPDATE couriers SET status = 'на маршруте' WHERE user_id = ?")
                ->execute([$uid]);
        }

        $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)")
            ->execute([$uid, "Заказ №{$oid} доставлен"]);
    } elseif ($status === 'в пути') {
        $pdo->prepare("UPDATE couriers SET status = 'на маршруте' WHERE user_id = ?")
            ->execute([$uid]);
    }

    header('Location: courier.php'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'accept_order') {
    $orderId = (int)($_POST['order_id'] ?? 0);
    $confirmOverload = (int)($_POST['confirm_overload'] ?? 0) === 1;
    $pdo->beginTransaction();
    try {
        $activeWeightStmt = $pdo->prepare("SELECT COALESCE(SUM(total_weight), 0) FROM orders WHERE courier_id = ? AND status NOT IN (5,6)");
        $activeWeightStmt->execute([$uid]);
        $activeWeight = (float)$activeWeightStmt->fetchColumn();

        $orderStmt = $pdo->prepare("
            SELECT id, total_weight
            FROM orders
            WHERE id = ?
              AND darkstore_id = ?
              AND status = 1
              AND courier_id IS NULL
            FOR UPDATE
        "
        );
        $orderStmt->execute([$orderId, $courier['darkstore_id']]);
        $order = $orderStmt->fetch();

        if (!$order) {
            $pdo->rollBack();
            header('Location: courier.php?err=order_unavailable'); exit;
        }

        $projectedWeight = $activeWeight + (float)$order['total_weight'];
        $isBikeCourier = ((float)$capacity_limit_kg <= 25.0);
        if (!$isBikeCourier && ($projectedWeight > $capacity_limit_kg)) {
            $pdo->rollBack();
            header('Location: courier.php?err=weight_limit'); exit;
        }
        $wouldOverload = $isBikeCourier && ($projectedWeight > $capacity_limit_kg);

        if ($wouldOverload && !$confirmOverload) {
            $pdo->rollBack();
            header('Location: courier.php?err=overload_confirm&order_id=' . $orderId); exit;
        }

        $bonusPercent = $wouldOverload ? 10 : 0;

        $pdo->prepare("UPDATE orders SET courier_id = ?, status = 3, overload_bonus_pct = ?, overload_confirmed = ? WHERE id = ?")
            ->execute([$uid, $bonusPercent, $wouldOverload ? 1 : 0, $orderId]);
        $pdo->prepare("UPDATE couriers SET status = 3 WHERE user_id = ?")
            ->execute([$uid]);

        $notificationMessage = $wouldOverload
            ? "Overload accepted for order #{$orderId}. Bonus: +10%."
            : "Order #{$orderId} accepted (remaining capacity: " . number_format(max(0, $capacity_limit_kg - $projectedWeight), 2, '.', '') . " kg)";
        $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)")
            ->execute([$uid, $notificationMessage]);

        $pdo->commit();
        header('Location: courier.php?ok=' . ($wouldOverload ? 'order_overload_accepted' : 'order_accepted')); exit;
    } catch (Exception $e) {
        $pdo->rollBack();
        header('Location: courier.php?err=order_unavailable'); exit;
    }
}

// Активные заказы текущего курьера
$stmtO = $pdo->prepare("SELECT o.*, cl.name as client_name, cl.phone as client_phone 
                        FROM orders o 
                        JOIN clients cl ON cl.id = o.client_id 
                        WHERE o.courier_id = ? AND o.status NOT IN ('доставлен','отменён')
                        ORDER BY o.id ASC");
$stmtO->execute([$uid]);
$active_orders = $stmtO->fetchAll();
$active_orders = RouteHelper::optimizeOrderSequence(
    $active_orders,
    $courier['ds_lat'],
    $courier['ds_lng'],
    $courier['ds_lat'],
    $courier['ds_lng']
);
$route_distance_km = RouteHelper::routeDistance(
    $active_orders,
    $courier['ds_lat'],
    $courier['ds_lng'],
    $courier['ds_lat'],
    $courier['ds_lng']
);
$route_eta_minutes = RouteHelper::estimateMinutes($route_distance_km, $courier['transport_type'], count($active_orders));
$active_weight = array_sum(array_map(function($order) {
    return (float)$order['total_weight'];
}, $active_orders));
$remaining_capacity_kg = max(0, $capacity_limit_kg - $active_weight);
$distance_to_warehouse_km = RouteHelper::distance(
    (float)($courier['lat'] ?: $courier['ds_lat']),
    (float)($courier['lng'] ?: $courier['ds_lng']),
    (float)$courier['ds_lat'],
    (float)$courier['ds_lng']
);

$stmtAvailable = $pdo->prepare("SELECT o.*, cl.name as client_name, cl.phone as client_phone
                                FROM orders o
                                JOIN clients cl ON cl.id = o.client_id
                                WHERE o.darkstore_id = ?
                                  AND o.status = 'новый'
                                  AND o.courier_id IS NULL
                                ORDER BY o.created_at ASC, o.id ASC
                                LIMIT 30");
$stmtAvailable->execute([$courier['darkstore_id']]);
$available_orders = $stmtAvailable->fetchAll();

?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Самокат — Доставка</title>
    <link rel="stylesheet" href="css/style.css">
    <style>
        .take-order-btn {
            background: #fff3f7;
            color: #3d3d4f;
            border-radius: 12px;
            padding: 16px;
            display: block;
            cursor: default;
            text-decoration: none;
            margin-bottom: 16px;
            border: 1px solid #ffd4e3;
            width: 100%;
            text-align: left;
            transition: 0.2s;
        }
        .take-order-btn:hover { background: #ffeaf2; }
        .take-order-icon {
            display: none;
        }

        /* Светлая карточка точки маршрута */
        .app-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 20px;
            margin-bottom: 20px;
            color: var(--charcoal);
            box-shadow: 0 8px 24px rgba(20, 32, 56, 0.06);
        }
        .app-card-title {
            color: var(--samokat-pink); font-size: 13px; font-weight: bold; margin-bottom: 10px;
        }
        .app-address {
            font-size: 20px; font-weight: bold; margin-bottom: 5px; line-height: 1.2;
        }
        .app-flex-row {
            display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; margin-top: 15px;
        }
        .app-box-num {
            background: #eef4ff; color: #174ea6; padding: 8px 16px; border-radius: 8px; font-weight: bold; font-size: 14px;
        }
        .app-time { color: #667085; font-size: 14px; }
        
        .btn-map {
            width: 100%; background: transparent; border: 1px solid #d7e3f4; color: var(--samokat-blue);
            padding: 12px; border-radius: 12px; font-size: 14px; font-weight: 600;
            display: flex; justify-content: center; align-items: center; gap: 8px;
            margin-bottom: 15px; cursor: pointer; text-decoration: none;
            transition: 0.2s;
        }
        .btn-map:hover { background: #eef6ff; }
        
        .btn-action {
            width: 100%; background: #0066ff; color: #fff; border: none;
            padding: 16px; border-radius: 12px; font-size: 15px; font-weight: bold;
            cursor: pointer; transition: 0.2s;
        }
        .btn-action:hover { background: #0052cc; }
        .btn-action.success { background: #00b894; }
        .btn-action.success:hover { background: #009688; }
        
        .main-grid {
            display: grid; 
            grid-template-columns: 1fr 380px; 
            gap: 25px;
        }

        /* Адаптив для телефонов и свернутого окна */
        @media (max-width: 900px) {
            .main-grid {
                grid-template-columns: 1fr !important;
                display: flex !important;
                flex-direction: column-reverse !important;
            }
        }
    </style>
</head>
<body style="background-color: var(--bg-light);">
<?php include 'inc/navbar.php'; ?>

<div class="container">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
        <div class="card-title" style="margin:0; border:none; padding:0;">Мой маршрут</div>
        <div style="font-size:12px; color:#777;">Склад: <b><?= htmlspecialchars($courier['ds_name']) ?></b> | Транспорт: <b><?= htmlspecialchars($courier['transport_type']) ?></b> | Лимит подбора: <b><?= number_format($capacity_limit_kg, 2) ?> кг</b></div>
    </div>

    <div class="main-grid">
        <!-- Левая колонка: Карта и текущие заказы -->
        <div>
            <div id="map" style="height:350px; margin-bottom:20px; border-radius:16px; overflow:hidden; border:1px solid var(--border);"></div>

            <div class="card" style="background: transparent; border: none; padding: 0;">
                <div class="card-title" style="border:none;">Текущие задания (Ожидают доставки)</div>
                
                <?php if (empty($active_orders)): ?>
                    <div class="card" style="text-align:center; padding:40px; color:#888;">
                        <p>У вас нет активных заказов.</p>
                        <p style="font-size:12px;">Используйте панель справа, чтобы взять заказы.</p>
                    </div>
                <?php else: ?>
                    <div class="card" style="background:#eef6ff; border-color:#cfe6ff; color:#234; margin-bottom:16px;">
                        Оптимальный порядок уже пересчитан: <b><?= count($active_orders) ?></b> точк.,
                        общий путь с возвратом на склад — <b><?= $route_distance_km ?> км</b>,
                        расчетное время — <b>~<?= $route_eta_minutes ?> мин</b>.
                    </div>
                    <?php
                        $routeStepLat = $courier['lat'] ?: $courier['ds_lat'];
                        $routeStepLng = $courier['lng'] ?: $courier['ds_lng'];
                    ?>
                    <?php foreach ($active_orders as $idx => $o): ?>
                        <div class="app-card">
                            <div class="app-card-title">Точка маршрута №<?= $idx + 1 ?></div>
                            
                            <div class="app-address">
                                <?= htmlspecialchars(RouteHelper::formatStreetName($o['street'])) ?>, <?= htmlspecialchars($o['house']) ?> 
                                <?php if ($o['entrance'] || $o['floor']): ?>
                                    (п <?= htmlspecialchars($o['entrance']?:'-') ?>, э <?= htmlspecialchars($o['floor']?:'-') ?>)
                                <?php endif; ?>
                            </div>
                            
                            <div style="font-size:12px; color:#697386; margin-top:5px;">
                                Заказ №<?= $o['id'] ?> · Вес: <b><?= $o['total_weight'] ?> кг</b>
                            </div>

                            <div class="app-flex-row">
                                <div class="app-box-num">Кв <?= htmlspecialchars($o['apartment']?:'-') ?></div>
                                <?php 
                                    $distToPoint = RouteHelper::distance($routeStepLat, $routeStepLng, $o['lat'], $o['lng']);
                                    $realTimeMins = RouteHelper::estimateMinutes($distToPoint, $courier['transport_type'], 1);
                                    $routeStepLat = $o['lat'];
                                    $routeStepLng = $o['lng'];
                                ?>
                                <div class="app-time"><?= number_format($distToPoint, 2) ?> км · ~<?= $realTimeMins ?> мин</div>
                            </div>

                            <!-- Кнопка карты открывает Яндекс.Карты в новой вкладке -->
                            <?php $map_query = urlencode(RouteHelper::formatOrderAddress($o)); ?>
                            <a href="https://yandex.ru/maps/?text=<?= $map_query ?>" target="_blank" class="btn-map" style="color:var(--samokat-blue); text-decoration:none;">
                                Открыть в Яндекс.Картах
                            </a>

                            <?php if ($o['status'] === 'назначен'): ?>
                                <form method="post">
                                    <input type="hidden" name="action" value="change_status">
                                    <input type="hidden" name="order_id" value="<?= $o['id'] ?>">
                                    <input type="hidden" name="status" value="в пути">
                                    <button type="submit" class="btn-action">Начать доставку</button>
                                </form>
                            <?php elseif ($o['status'] === 'в пути'): ?>
                                <form method="post">
                                    <input type="hidden" name="action" value="change_status">
                                    <input type="hidden" name="order_id" value="<?= $o['id'] ?>">
                                    <input type="hidden" name="status" value="доставлен">
                                    <button type="submit" class="btn-action success">Завершить: Доставлен</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Правая колонка: Взятие заказа (Алгоритм оптимизации) -->
        <div>
            <div class="card" style="position: sticky; top: 20px;">
                <div class="card-title">Оптимизатор маршрута</div>
                <div style="font-size:12px; color:#666; margin-bottom:15px;">
                    Маршрут подбирается внутренним алгоритмом: учитываются текущая загрузка курьера,
                    доступные заказы в районе, допустимый вес и последовательность точек. Яндекс.Карты используются только для визуализации выбранного пути.
                </div>

                <?php if (empty($active_orders) && $distance_to_warehouse_km > 0.05): ?>
                    <form method="post" style="margin-bottom:15px;">
                        <input type="hidden" name="action" value="arrive_base">
                        <button type="submit" class="btn btn-outline btn-full">На складе</button>
                    </form>
                <?php endif; ?>
                <div style="background:#f8fafc; border:1px solid var(--border); border-radius:10px; padding:12px; font-size:12px; color:#475467; margin-bottom:15px;">
                    Загружено: <b><?= number_format($active_weight, 2) ?> / <?= number_format($capacity_limit_kg, 2) ?> кг</b><br>
                    Остаток: <b><?= number_format($remaining_capacity_kg, 2) ?> кг</b><br>
                    Доступно к взятию: <b><?= count($available_orders) ?></b> заказ(ов)
                </div>
                <div style="margin-bottom:15px;">
                    <?php if (count($available_orders) > 0): ?>
                        <div class="take-order-btn" style="cursor:default;">
                            <div class="take-order-icon">✓</div>
                            <div>
                                <div style="font-size: 16px; font-weight: 600; margin-bottom: 3px;">Заказы есть</div>
                                <div style="font-size: 13px; color: #b3d1ff;">Выберите один или несколько до лимита веса</div>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="take-order-btn" style="cursor:default; opacity:.65;">
                            <div class="take-order-icon">0</div>
                            <div>
                                <div style="font-size: 16px; font-weight: 600; margin-bottom: 3px;">Заказов нет</div>
                                <div style="font-size: 13px; color: #b3d1ff;">Свободных заказов в вашем районе сейчас нет</div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($available_orders)): ?>
                    <div style="font-size:12px; color:#667085; margin-bottom:8px; font-weight:700;">Свободные заказы района</div>
                    <div style="display:flex; flex-direction:column; gap:8px; max-height:180px; overflow:auto; margin-bottom:15px;">
                        <?php foreach ($available_orders as $freeOrder): ?>
                            <?php
                                $projectedTakeWeight = $active_weight + (float)$freeOrder['total_weight'];
                                $isBikeMode = ((float)$capacity_limit_kg <= 25.0);
                                $isOverloadTake = $isBikeMode && ($projectedTakeWeight > $capacity_limit_kg);
                            ?>
                            <div style="border:1px solid var(--border); border-radius:10px; padding:10px; font-size:12px;">
                                <b>№<?= $freeOrder['id'] ?></b> · <?= htmlspecialchars(RouteHelper::formatOrderAddress($freeOrder)) ?><br>
                                <span style="color:#667085;">Вес: <?= number_format($freeOrder['total_weight'], 2) ?> кг · до <?= $freeOrder['delivery_deadline_at'] ? date('H:i', strtotime($freeOrder['delivery_deadline_at'])) : '≈ 60 мин' ?></span>
                                <?php if ($isOverloadTake): ?>
                                    <div style="margin-top:8px; font-size:11px; color:#b54708; background:#fff4e5; border:1px solid #fed7aa; border-radius:8px; padding:6px 8px;">
                                        Перегруз для вело-курьера: после принятия будет +10% к выплате.
                                    </div>
                                <?php endif; ?>
                                <form method="post" style="margin-top:8px;" data-overload="<?= $isOverloadTake ? '1' : '0' ?>" onsubmit="return confirmOverloadTake(this);">
                                    <input type="hidden" name="action" value="accept_order">
                                    <input type="hidden" name="order_id" value="<?= (int)$freeOrder['id'] ?>">
                                    <input type="hidden" name="confirm_overload" value="0">
                                    <button type="submit" class="btn btn-primary btn-full" style="padding:10px;">Взять этот заказ</button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if (isset($_GET['err']) && $_GET['err'] == 'no_orders'): ?>
                    <div style="background:#fff0f3; color:#d63031; padding:10px; border-radius:8px; font-size:12px; text-align:center; border:1px solid #ffccd5;">
                        Новых заказов на складе пока нет.
                    </div>
                <?php endif; ?>
                <?php if (isset($_GET['err']) && $_GET['err'] == 'route_failed'): ?>
                    <div style="background:#fff0f3; color:#d63031; padding:10px; border-radius:8px; font-size:12px; text-align:center; border:1px solid #ffccd5;">
                        Не удалось назначить маршрут. Попробуйте еще раз.
                    </div>
                <?php endif; ?>
                <?php if (isset($_GET['err']) && $_GET['err'] == 'weight_limit'): ?>
                    <div style="background:#fff0f3; color:#d63031; padding:10px; border-radius:8px; font-size:12px; text-align:center; border:1px solid #ffccd5;">
                        Превышен лимит веса. Для вело-курьера максимум 25 кг. Снизьте вес и продолжите доставку.
                    </div>
                <?php endif; ?>
                <?php if (isset($_GET['err']) && $_GET['err'] == 'overload_confirm'): ?>
                    <div style="background:#fff4e5; color:#b54708; padding:10px; border-radius:8px; font-size:12px; text-align:center; border:1px solid #fed7aa;">
                        Заказ превышает лимит вело-курьера. Подтвердите перегруз — будет начислено +10% к выплате.
                    </div>
                <?php endif; ?>
                <?php if (isset($_GET['err']) && $_GET['err'] == 'other_in_progress'): ?>
                    <div style="background:#fff0f3; color:#d63031; padding:10px; border-radius:8px; font-size:12px; text-align:center; border:1px solid #ffccd5;">
                        Уже есть заказ в пути. Завершите его или выберите другой как следующий.
                    </div>
                <?php endif; ?>
                <?php if (isset($_GET['ok']) && $_GET['ok'] == 'order_accepted'): ?>
                    <div style="background:#e8f5e9; color:#2e7d32; padding:10px; border-radius:8px; font-size:12px; text-align:center; border:1px solid #c8e6c9;">
                        Заказ добавлен. Маршрут пересчитан.
                    </div>
                <?php endif; ?>
                <?php if (isset($_GET['ok']) && $_GET['ok'] == 'order_overload_accepted'): ?>
                    <div style="background:#e8f5e9; color:#2e7d32; padding:10px; border-radius:8px; font-size:12px; text-align:center; border:1px solid #c8e6c9;">
                        Перегруженный заказ принят. Компенсация +10% учтена.
                    </div>
                <?php endif; ?>
                <?php if (isset($_GET['ok']) && $_GET['ok'] == 'at_base'): ?>
                    <div style="background:#e8f5e9; color:#2e7d32; padding:10px; border-radius:8px; font-size:12px; text-align:center; border:1px solid #c8e6c9;">
                        Прибытие на склад зафиксировано.
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php
// Готовим массивы точек: доставка и отдельный обратный путь на склад
$delivery_route_points = [];
$return_route_points = [];
$route_map_orders = [];
$route_map_available_orders = [];
$startPointLat = $courier['ds_lat'];
$startPointLng = $courier['ds_lng'];
$in_progress_order = null;
foreach ($active_orders as $activeOrder) {
    if ($activeOrder['status'] === 'в пути') {
        $in_progress_order = $activeOrder;
        break;
    }
}

if ($in_progress_order && $in_progress_order['lat'] && $in_progress_order['lng']) {
    $startPointLat = $courier['lat'] ?: $courier['ds_lat'];
    $startPointLng = $courier['lng'] ?: $courier['ds_lng'];
    $delivery_route_points[] = [(float)$startPointLat, (float)$startPointLng];
    $delivery_route_points[] = [(float)$in_progress_order['lat'], (float)$in_progress_order['lng']];
}

foreach ($active_orders as $o) {
    if (!$o['lat'] || !$o['lng']) continue;
    $route_map_orders[] = [
        'id' => (int)$o['id'],
        'lat' => (float)$o['lat'],
        'lng' => (float)$o['lng'],
        'status' => $o['status'],
        'address' => RouteHelper::formatOrderAddress($o)
    ];
}
foreach ($available_orders as $order) {
    if ($order['lat'] && $order['lng']) {
        $route_map_available_orders[] = [
            'id' => (int)$order['id'],
            'lat' => (float)$order['lat'],
            'lng' => (float)$order['lng'],
            'weight' => (float)$order['total_weight'],
            'address' => RouteHelper::formatOrderAddress($order)
        ];
    }
}
if (empty($active_orders) && $courier['ds_lat'] && $courier['ds_lng']) {
    $currentLat = (float)($courier['lat'] ?: $courier['ds_lat']);
    $currentLng = (float)($courier['lng'] ?: $courier['ds_lng']);
    $warehouseLat = (float)$courier['ds_lat'];
    $warehouseLng = (float)$courier['ds_lng'];
    if (RouteHelper::distance($currentLat, $currentLng, $warehouseLat, $warehouseLng) > 0.05) {
        $return_route_points[] = [$currentLat, $currentLng];
        $return_route_points[] = [$warehouseLat, $warehouseLng];
    }
}

$routingMode = 'pedestrian';
if ($courier['transport_type'] === 'велосипед') $routingMode = 'bicycle';
if ($courier['transport_type'] === 'автомобиль') $routingMode = 'auto';
?>

<script src="https://api-maps.yandex.ru/2.1/?apikey=35d50e66-60a0-4a3f-a274-5b93b931f849&lang=ru_RU"></script>
<script>
function confirmOverloadTake(form) {
    if (!form || form.dataset.overload !== '1') {
        return true;
    }
    var accepted = window.confirm('У вас перегруз по весу для вело-курьера. Принять заказ с компенсацией +10% к выплате?');
    var input = form.querySelector('input[name=\"confirm_overload\"]');
    if (input) {
        input.value = accepted ? '1' : '0';
    }
    return accepted;
}

function initCourierMap() {
    try {
    var deliveryRoutePoints = <?= json_encode($delivery_route_points) ?>;
    var returnRoutePoints = <?= json_encode($return_route_points) ?>;
    var routeOrders = <?= json_encode($route_map_orders, JSON_UNESCAPED_UNICODE) ?>;
    var availableOrders = <?= json_encode($route_map_available_orders, JSON_UNESCAPED_UNICODE) ?>;
    var courierPoint = {
        lat: <?= json_encode((float)$startPointLat) ?>,
        lng: <?= json_encode((float)$startPointLng) ?>,
        name: <?= json_encode($courier['fio'], JSON_UNESCAPED_UNICODE) ?>
    };
    var warehousePoint = {
        lat: <?= json_encode((float)$courier['ds_lat']) ?>,
        lng: <?= json_encode((float)$courier['ds_lng']) ?>,
        name: <?= json_encode($courier['ds_name'], JSON_UNESCAPED_UNICODE) ?>
    };
    
    var mapCenter = deliveryRoutePoints.length > 0
        ? deliveryRoutePoints[0]
        : [warehousePoint.lat, warehousePoint.lng];

    var myMap = new ymaps.Map('map', {
        center: mapCenter,
        zoom: 14,
        controls: ['zoomControl', 'fullscreenControl']
    });

        if (deliveryRoutePoints.length > 1) {
            var deliveryRoute = new ymaps.multiRouter.MultiRoute({
                referencePoints: deliveryRoutePoints,
                params: {
                    routingMode: '<?= $routingMode ?>',
                    results: 1
                }
            }, {
                boundsAutoApply: true,
                wayPointVisible: false,
                viaPointVisible: false,
                wayPointStartIconFillColor: "#111827",
                wayPointFinishIconFillColor: "#0066ff",
                routeActiveStrokeWidth: 6,
                routeActiveStrokeColor: "#0066ff",
                routeStrokeColor: "#8fbfff",
                routeStrokeWidth: 4
            });
            myMap.geoObjects.add(deliveryRoute);

            if (returnRoutePoints.length > 1) {
                var returnRoute = new ymaps.multiRouter.MultiRoute({
                    referencePoints: returnRoutePoints,
                    params: {
                        routingMode: '<?= $routingMode ?>',
                        results: 1
                    }
                }, {
                    boundsAutoApply: false,
                    wayPointVisible: false,
                    viaPointVisible: false,
                    wayPointStartVisible: false,
                    wayPointFinishIconFillColor: "#00b894",
                    routeActiveStrokeWidth: 5,
                    routeActiveStrokeColor: "#00b894",
                    routeStrokeColor: "#99e6d4",
                    routeStrokeWidth: 3
                });
                myMap.geoObjects.add(returnRoute);
            }

            myMap.geoObjects.add(new ymaps.Placemark([courierPoint.lat, courierPoint.lng], {
                balloonContent: '<b>Курьер</b><br>' + courierPoint.name
            }, { preset: 'islands#blackStretchyIcon' }));

            routeOrders.forEach(function(order, index) {
                myMap.geoObjects.add(new ymaps.Placemark([order.lat, order.lng], {
                    balloonContent: '<b>Клиент / заказ №' + order.id + '</b><br>Статус: ' + order.status + '<br>' + order.address
                }, { preset: order.status === 'в пути' ? 'islands#redStretchyIcon' : 'islands#blueStretchyIcon' }));
            });

            myMap.geoObjects.add(new ymaps.Placemark([warehousePoint.lat, warehousePoint.lng], {
                balloonContent: '<b>Склад</b><br>' + warehousePoint.name
            }, { preset: 'islands#greenStretchyIcon' }));

        } else if (returnRoutePoints.length > 1) {
            var returnOnlyRoute = new ymaps.multiRouter.MultiRoute({
                referencePoints: returnRoutePoints,
                params: {
                    routingMode: '<?= $routingMode ?>',
                    results: 1
                }
            }, {
                boundsAutoApply: true,
                wayPointVisible: false,
                viaPointVisible: false,
                routeActiveStrokeWidth: 5,
                routeActiveStrokeColor: "#00b894",
                routeStrokeColor: "#99e6d4",
                routeStrokeWidth: 3
            });
            myMap.geoObjects.add(returnOnlyRoute);

            myMap.geoObjects.add(new ymaps.Placemark([courierPoint.lat, courierPoint.lng], {
                balloonContent: '<b>Курьер</b><br>' + courierPoint.name
            }, { preset: 'islands#blackStretchyIcon' }));

            myMap.geoObjects.add(new ymaps.Placemark([warehousePoint.lat, warehousePoint.lng], {
                balloonContent: '<b>Склад</b><br>' + warehousePoint.name
            }, { preset: 'islands#greenStretchyIcon' }));

            availableOrders.forEach(function(order) {
                myMap.geoObjects.add(new ymaps.Placemark([order.lat, order.lng], {
                    balloonContent: '<b>Свободный заказ №' + order.id + '</b><br>' + order.address + '<br>Вес: ' + order.weight.toFixed(2) + ' кг'
                }, { preset: 'islands#orangeStretchyIcon' }));
            });
        } else {
            myMap.geoObjects.add(new ymaps.Placemark([courierPoint.lat, courierPoint.lng], {
                balloonContent: '<b>Курьер</b><br>' + courierPoint.name
            }, { preset: 'islands#blackStretchyIcon' }));

            myMap.geoObjects.add(new ymaps.Placemark([warehousePoint.lat, warehousePoint.lng], {
                balloonContent: '<b>Склад</b><br>' + warehousePoint.name
            }, { preset: 'islands#greenStretchyIcon' }));

            routeOrders.forEach(function(order, index) {
                myMap.geoObjects.add(new ymaps.Placemark([order.lat, order.lng], {
                    balloonContent: '<b>Клиент / заказ №' + order.id + '</b><br>Статус: ' + order.status + '<br>' + order.address
                }, { preset: order.status === 'в пути' ? 'islands#redStretchyIcon' : 'islands#blueStretchyIcon' }));
            });

            availableOrders.forEach(function(order) {
                myMap.geoObjects.add(new ymaps.Placemark([order.lat, order.lng], {
                    balloonContent: '<b>Свободный заказ №' + order.id + '</b><br>' + order.address + '<br>Вес: ' + order.weight.toFixed(2) + ' кг'
                }, { preset: 'islands#orangeStretchyIcon' }));
            });
        }
    } catch (e) {
        var mapNode = document.getElementById('map');
        if (mapNode) {
            mapNode.style.display = 'flex';
            mapNode.style.alignItems = 'center';
            mapNode.style.justifyContent = 'center';
            mapNode.style.color = '#64748b';
            mapNode.textContent = 'Карта временно недоступна. Обновите страницу.';
        }
        console.error(e);
    }
}

if (window.ymaps && typeof window.ymaps.ready === 'function') {
    window.ymaps.ready(initCourierMap);
} else {
    var mapNode = document.getElementById('map');
    if (mapNode) {
        mapNode.style.display = 'flex';
        mapNode.style.alignItems = 'center';
        mapNode.style.justifyContent = 'center';
        mapNode.style.color = '#64748b';
        mapNode.textContent = 'Не удалось загрузить API Яндекс.Карт.';
    }
}
</script>

</body>
</html>
