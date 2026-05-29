<?php
session_start();
require 'db.php';
require 'inc/functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_code'] !== 'manager') {
    header('Location: index.php'); exit;
}

// В новой логике назначение происходит автоматически
// Отмена заказа
if (isset($_GET['cancel_oid'])) {
    $pdo->prepare("UPDATE orders SET status = 'отменён' WHERE id = ?")->execute([(int)$_GET['cancel_oid']]);
    header('Location: manager.php'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'assign_order') {
    $order_id = (int)($_POST['order_id'] ?? 0);
    $courier_id = (int)($_POST['courier_id'] ?? 0);

    if ($order_id && $courier_id) {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE orders SET courier_id = ?, status = 'назначен' WHERE id = ? AND status NOT IN ('доставлен','отменён')")
                ->execute([$courier_id, $order_id]);
            $pdo->prepare("UPDATE couriers SET status = 'на маршруте' WHERE user_id = ?")
                ->execute([$courier_id]);
            $pdo->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)")
                ->execute([$courier_id, "Диспетчер назначил вам заказ №{$order_id}"]);
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
        }
    }

    header('Location: manager.php'); exit;
}

// Фильтры
$st = $_GET['status'] ?? '';
$ds_filter = $_GET['ds_id'] ?? '';

$sql = "SELECT o.*, cl.name AS client_name, u.fio AS courier_name, d.name as ds_name
        FROM orders o 
        JOIN clients cl ON cl.id = o.client_id 
        JOIN darkstores d ON d.id = o.darkstore_id
        LEFT JOIN users u ON u.id = o.courier_id 
        WHERE 1=1";
$params = [];
if ($st) { $sql .= " AND o.status = ?"; $params[] = $st; }
if ($ds_filter) { $sql .= " AND o.darkstore_id = ?"; $params[] = $ds_filter; }
$sql .= " ORDER BY o.id DESC";

$orders = $pdo->prepare($sql);
$orders->execute($params);
$orders = $orders->fetchAll();

$darkstores = $pdo->query("SELECT * FROM darkstores")->fetchAll();
$couriers = $pdo->query("SELECT u.id, u.fio, cr.transport_type, cr.max_weight_kg, d.name as ds_name 
                         FROM users u 
                         JOIN couriers cr ON cr.user_id = u.id 
                         JOIN darkstores d ON d.id = cr.darkstore_id
                         WHERE cr.status IN ('в смене','на маршруте')
                         ORDER BY d.name, u.fio")->fetchAll();

$map_couriers = $pdo->query("SELECT u.fio, c.lat, c.lng, c.transport_type, c.status FROM couriers c JOIN users u ON u.id = c.user_id WHERE c.lat IS NOT NULL")->fetchAll();
$map_orders = $pdo->prepare("SELECT id, lat, lng, status FROM orders WHERE status NOT IN ('доставлен','отменён')");
$map_orders->execute();
$map_orders = $map_orders->fetchAll();

$status_summary = $pdo->query("SELECT status, COUNT(*) AS cnt FROM orders GROUP BY status ORDER BY status")->fetchAll();
$courier_loads = $pdo->query("
    SELECT u.fio, c.transport_type, c.max_weight_kg, d.name AS ds_name,
           COUNT(o.id) AS active_orders,
           COALESCE(SUM(o.total_weight), 0) AS active_weight
    FROM couriers c
    JOIN users u ON u.id = c.user_id
    JOIN darkstores d ON d.id = c.darkstore_id
    LEFT JOIN orders o ON o.courier_id = u.id AND o.status NOT IN ('доставлен','отменён')
    GROUP BY u.id, u.fio, c.transport_type, c.max_weight_kg, d.name
    ORDER BY d.name, u.fio
")->fetchAll();

?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Самокат — Диспетчерская</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
<?php include 'inc/navbar.php'; ?>

<div class="container">
    <div class="card-title">Панель управления логистикой</div>

    <div style="display:grid; grid-template-columns: 280px 1fr; gap:20px;">
        <div>
            <div class="card">
                <div class="card-title">Фильтры</div>
                <form method="GET">
                    <div class="form-group">
                        <label>Статус</label>
                        <select name="status">
                            <option value="">Все статусы</option>
                            <option value="новый" <?= $st=='новый'?'selected':'' ?>>Новые</option>
                            <option value="назначен" <?= $st=='назначен'?'selected':'' ?>>Назначены</option>
                            <option value="в пути" <?= $st=='в пути'?'selected':'' ?>>В пути</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Даркстор</label>
                        <select name="ds_id">
                            <option value="">Все склады</option>
                            <?php foreach ($darkstores as $ds): ?>
                                <option value="<?= $ds['id'] ?>" <?= $ds_filter==$ds['id']?'selected':'' ?>><?= htmlspecialchars($ds['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:100%">Применить</button>
                    <a href="manager.php" class="btn btn-outline" style="width:100%; margin-top:10px;">Сбросить</a>
                </form>
            </div>

            <div class="card">
                <div class="card-title">Курьеры в смене</div>
                <?php foreach ($couriers as $c): ?>
                    <div style="font-size:12px; margin-bottom:8px; border-bottom:1px solid #eee; padding-bottom:5px;">
                        <b><?= htmlspecialchars($c['fio']) ?></b><br>
                        <span style="color:#888;"><?= $c['transport_type'] ?> · <?= htmlspecialchars($c['ds_name']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div>
            <div class="card">
                <div class="card-title">Сводка диспетчера</div>
                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap:10px; margin-bottom:15px;">
                    <?php foreach ($status_summary as $summary): ?>
                        <div style="background:#f8fafc; border:1px solid var(--border); border-radius:10px; padding:12px;">
                            <div style="font-size:20px; font-weight:800; color:var(--samokat-pink);"><?= $summary['cnt'] ?></div>
                            <div style="font-size:11px; color:var(--slate); text-transform:uppercase;"><?= htmlspecialchars($summary['status']) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:10px;">
                    <?php foreach ($courier_loads as $load): ?>
                        <?php $loadPercent = $load['max_weight_kg'] > 0 ? min(100, round(((float)$load['active_weight'] / (float)$load['max_weight_kg']) * 100)) : 0; ?>
                        <div style="border:1px solid var(--border); border-radius:10px; padding:12px; font-size:12px;">
                            <b><?= htmlspecialchars($load['fio']) ?></b><br>
                            <span style="color:#667085;"><?= htmlspecialchars($load['ds_name']) ?> · <?= htmlspecialchars($load['transport_type']) ?></span>
                            <div style="margin-top:8px; height:8px; background:#eef2f7; border-radius:99px; overflow:hidden;">
                                <div style="width:<?= $loadPercent ?>%; height:8px; background:var(--samokat-blue);"></div>
                            </div>
                            <div style="display:flex; justify-content:space-between; color:#667085; margin-top:6px;">
                                <span><?= $load['active_orders'] ?> заказ(ов)</span>
                                <span><?= number_format((float)$load['active_weight'], 2) ?> / <?= number_format((float)$load['max_weight_kg'], 2) ?> кг</span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div id="map" style="height:350px; margin-bottom:20px;"></div>

            <div class="card">
                <div class="card-title">Список заказов</div>
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Клиент</th>
                            <th>Адрес доставки</th>
                            <th>Склад</th>
                            <th>Статус</th>
                            <th>Курьер / Действие</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orders as $o): ?>
                        <tr>
                            <td><?= $o['id'] ?></td>
                            <td><b><?= htmlspecialchars($o['client_name']) ?></b></td>
                            <td style="font-size:12px; max-width:250px;"><?= htmlspecialchars(formatAddr($o)) ?></td>
                            <td style="font-size:11px;"><?= htmlspecialchars($o['ds_name']) ?></td>
                            <td><span class="badge badge-<?= ($o['status']=='новый'?'new':($o['status']=='доставлен'?'done':'working')) ?>"><?= $o['status'] ?></span></td>
                            <td>
                                <?php if ($o['status'] !== 'доставлен' && $o['status'] !== 'отменён'): ?>
                                    <form method="post" style="display:grid; grid-template-columns: 1fr auto; gap:6px; align-items:center; min-width:220px;">
                                        <input type="hidden" name="action" value="assign_order">
                                        <input type="hidden" name="order_id" value="<?= $o['id'] ?>">
                                        <select name="courier_id" style="font-size:11px; padding:6px;">
                                            <?php foreach ($couriers as $c): ?>
                                                <option value="<?= $c['id'] ?>" <?= (int)$o['courier_id']===(int)$c['id']?'selected':'' ?>>
                                                    <?= htmlspecialchars($c['fio']) ?> · <?= htmlspecialchars($c['transport_type']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-sm btn-outline">Назначить</button>
                                    </form>
                                    <?php if ($o['courier_name']): ?>
                                        <div style="font-size:11px; color:var(--samokat-pink); margin-top:5px;">Сейчас: <?= htmlspecialchars($o['courier_name']) ?></div>
                                    <?php endif; ?>
                                    <a href="manager.php?cancel_oid=<?= $o['id'] ?>" style="color:red; font-size:10px; display:inline-block; margin-top:4px;" onclick="return confirm('Отменить заказ?')">Отмена</a>
                                <?php else: ?>
                                    <span style="font-size:12px; font-weight:bold; color:var(--samokat-pink);"><?= htmlspecialchars($o['courier_name'] ?? '—') ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($orders)): ?>
                            <tr><td colspan="6" style="text-align:center; color:#999;">Заказов не найдено.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script src="https://api-maps.yandex.ru/2.1/?apikey=35d50e66-60a0-4a3f-a274-5b93b931f849&lang=ru_RU"></script>
<script>
function initMap() {
    var map = new ymaps.Map('map', { center: [57.6265, 39.8938], zoom: 12, controls: ['zoomControl'] });
    var couriers = <?= json_encode($map_couriers, JSON_UNESCAPED_UNICODE) ?>;
    var ords = <?= json_encode($map_orders, JSON_UNESCAPED_UNICODE) ?>;
    var warehouses = <?= json_encode($darkstores, JSON_UNESCAPED_UNICODE) ?>;

    warehouses.forEach(function(w){
        if (!w.lat || !w.lng) return;
        map.geoObjects.add(new ymaps.Placemark([w.lat, w.lng], {
            iconContent: 'Склад',
            balloonContent: '<b>Склад</b><br>' + w.name + '<br>' + w.address
        }, {preset: 'islands#greenStretchyIcon'}));
    });

    couriers.forEach(function(c){
        if (!c.lat || !c.lng) return;
        map.geoObjects.add(new ymaps.Placemark([c.lat, c.lng], {
            iconContent: 'Курьер',
            balloonContent: '<b>Курьер</b><br>' + c.fio + '<br>Транспорт: ' + c.transport_type + '<br>Статус: ' + c.status
        }, {preset: 'islands#blackStretchyIcon'}));
    });

    ords.forEach(function(o){
        if (!o.lat || !o.lng) return;
        map.geoObjects.add(new ymaps.Placemark([o.lat, o.lng], {
            iconContent: 'Клиент',
            balloonContent: '<b>Клиент / заказ №' + o.id + '</b><br>Статус: ' + o.status
        }, {preset: o.status === 'новый' ? 'islands#redStretchyIcon' : 'islands#blueStretchyIcon'}));
    });
} ymaps.ready(initMap);
</script>
</body>
</html>
