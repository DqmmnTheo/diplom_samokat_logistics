<?php
session_start();
require 'db.php';
require_once 'inc/RouteHelper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_code'] !== 'client') {
    header('Location: index.php'); exit;
}

$uid = (int)$_SESSION['user_id'];

// Получаем или создаем профиль клиента
$stmt = $pdo->prepare("SELECT id FROM clients WHERE user_id = ?");
$stmt->execute([$uid]);
$client_id = $stmt->fetchColumn();

if (!$client_id) {
    $stmtU = $pdo->prepare("SELECT fio, phone FROM users WHERE id = ?");
    $stmtU->execute([$uid]);
    $u = $stmtU->fetch();
    $pdo->prepare("INSERT INTO clients (user_id, name, phone) VALUES (?, ?, ?)")
        ->execute([$uid, $u['fio'], $u['phone']]);
    $client_id = $pdo->lastInsertId();
}

// Оформление заказа
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'checkout') {
    $city      = "Ярославль";
    $street    = trim($_POST['street']);
    $house     = trim($_POST['house']);
    $building  = trim($_POST['building']);
    $entrance  = trim($_POST['entrance']);
    $floor     = trim($_POST['floor']);
    $apartment = trim($_POST['apartment']);

    $lat = isset($_POST['lat']) && $_POST['lat'] ? (float)$_POST['lat'] : null;
    $lng = isset($_POST['lng']) && $_POST['lng'] ? (float)$_POST['lng'] : null;

    // Если JS-геокодер не успел отработать, делаем запрос через PHP (чтобы координаты всегда были точными)
    if (!$lat || !$lng) {
        $addr_string = urlencode("Россия, Ярославль, " . RouteHelper::formatStreetName($street) . ", $house");
        // Используем рабочий ключ для геокодирования
        $apikey = '35d50e66-60a0-4a3f-a274-5b93b931f849'; 
        $geocode_url = "https://geocode-maps.yandex.ru/1.x/?apikey=$apikey&format=json&geocode=$addr_string";
        
        $ctx = stream_context_create(['http' => ['timeout' => 3]]);
        $response = @file_get_contents($geocode_url, false, $ctx);
        if ($response) {
            $data = json_decode($response, true);
            $pos = $data['response']['GeoObjectCollection']['featureMember'][0]['GeoObject']['Point']['pos'] ?? '';
            if ($pos) {
                list($lng_str, $lat_str) = explode(' ', $pos);
                $lat = (float)$lat_str;
                $lng = (float)$lng_str;
            }
        }
        
        // Фолбэк на дефолтные координаты, если Яндекс совсем не ответил
        if (!$lat || !$lng) {
            $lat = 57.6265;
            $lng = 39.8938;
        }
    }
    
    // Автоматическое назначение ближайшего даркстора по реальному расстоянию
    $all_ds = $pdo->query("SELECT id, lat, lng FROM darkstores")->fetchAll();
    $ds_id = 1;
    $min_dist = 999999;
    foreach ($all_ds as $ds) {
        if ($ds['lat'] && $ds['lng']) {
            $dist = RouteHelper::distance($lat, $lng, $ds['lat'], $ds['lng']);
            if ($dist < $min_dist) {
                $min_dist = $dist;
                $ds_id = $ds['id'];
            }
        }
    }

    $items = $_POST['items'] ?? [];
    
    if ($street && $house && !empty($items)) {
        $pdo->beginTransaction();
        try {
            // Заказ просто попадает в пул новых заказов даркстора. Курьер заберет его через алгоритм оптимального маршрута.
            $pdo->prepare("INSERT INTO orders (client_id, darkstore_id, city, street, house, building, entrance, floor, apartment, lat, lng, status, delivery_deadline_at) 
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'новый', DATE_ADD(NOW(), INTERVAL 60 MINUTE))")
                ->execute([$client_id, $ds_id, $city, $street, $house, $building, $entrance, $floor, $apartment, $lat, $lng]);
            $order_id = $pdo->lastInsertId();
            
            $total_weight = 0;
            foreach ($items as $pid => $qty) {
                $qty = (int)$qty; if ($qty <= 0) continue;
                $p = $pdo->prepare("SELECT price, weight_kg FROM products WHERE id = ?");
                $p->execute([$pid]);
                $prod = $p->fetch();
                if ($prod) {
                    $pdo->prepare("INSERT INTO order_items (order_id, product_id, qty, price) VALUES (?, ?, ?, ?)")
                        ->execute([$order_id, $pid, $qty, $prod['price']]);
                    $total_weight += $prod['weight_kg'] * $qty;
                }
            }
            $pdo->prepare("UPDATE orders SET total_weight = ? WHERE id = ?")->execute([$total_weight, $order_id]);
            $pdo->commit();
            header('Location: client.php?ok=1'); exit;
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = "Ошибка при создании заказа.";
        }
    } else {
        $error = "Пожалуйста, заполните адрес и выберите товары.";
    }
}

$products = $pdo->query("SELECT p.*, c.name as category_name FROM products p JOIN categories c ON c.id = p.category_id ORDER BY c.name, p.name")->fetchAll();
$darkstores = $pdo->query("SELECT * FROM darkstores")->fetchAll();
$my_orders = $pdo->prepare("SELECT o.*, d.name as ds_name FROM orders o JOIN darkstores d ON d.id = o.darkstore_id WHERE o.client_id = ? ORDER BY o.id DESC LIMIT 10");
$my_orders->execute([$client_id]);
$my_orders = $my_orders->fetchAll();

function formatAddr($o) {
    $a = "г. " . $o['city'] . ", " . RouteHelper::formatStreetName($o['street']) . ", д. " . $o['house'];
    if ($o['building']) $a .= ", корп. " . $o['building'];
    if ($o['entrance']) $a .= ", под. " . $o['entrance'];
    if ($o['floor']) $a .= ", эт. " . $o['floor'];
    if ($o['apartment']) $a .= ", кв. " . $o['apartment'];
    return $a;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Самокат — Оформить заказ</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
<?php include 'inc/navbar.php'; ?>

<div class="container">
    <div class="card-title" style="border:none;">Оформление нового заказа</div>
    
    <?php if (isset($error)): ?>
        <div style="background:#fff0f3; color:#d63031; padding:15px; margin-bottom:20px; border-radius:8px; border:1px solid #ffccd5;"><?= $error ?></div>
    <?php endif; ?>
    <?php if (isset($_GET['ok'])): ?>
        <div style="background:#e8f5e9; color:#2e7d32; padding:15px; margin-bottom:20px; border-radius:8px; border:1px solid #c8e6c9;">Заказ успешно создан!</div>
    <?php endif; ?>

    <div style="display:grid; grid-template-columns: 1fr 400px; gap:30px;">
        <div class="card">
            <form method="POST" id="orderForm">
                <input type="hidden" name="action" value="checkout">
                <input type="hidden" name="lat" id="lat">
                <input type="hidden" name="lng" id="lng">

                <div class="card-title" style="border:none; margin-bottom:10px;">Детали адреса</div>
                <div class="form-group">
                    <label>Улица</label>
                    <input type="text" name="street" id="street" required placeholder="Например: Свободы">
                </div>
                
                <div class="grid-fields">
                    <div class="form-group">
                        <label>Дом</label>
                        <input type="text" name="house" id="house" required placeholder="10">
                    </div>
                    <div class="form-group">
                        <label>Корпус</label>
                        <input type="text" name="building" id="building" placeholder="-">
                    </div>
                </div>

                <div class="grid-fields">
                    <div class="form-group">
                        <label>Подъезд</label>
                        <input type="text" name="entrance" id="entrance" placeholder="1">
                    </div>
                    <div class="form-group">
                        <label>Этаж</label>
                        <input type="text" name="floor" id="floor" placeholder="3">
                    </div>
                    <div class="form-group">
                        <label>Квартира</label>
                        <input type="text" name="apartment" id="apartment" placeholder="45">
                    </div>
                </div>

                <!-- Выбор даркстора убран, система назначит его автоматически -->

                <div class="card-title" style="border:none; margin-top:30px; margin-bottom:10px;">Выбор товаров</div>
                <div style="max-height:300px; overflow-y:auto; border:1px solid var(--border); border-radius:12px; padding:10px;">
                    <?php foreach ($products as $p): ?>
                        <div style="display:flex; justify-content:space-between; align-items:center; padding:8px 0; border-bottom:1px solid #eef1f4;">
                            <div>
                                <div style="font-weight:600;"><?= htmlspecialchars($p['name']) ?></div>
                                <div style="font-size:11px; color:#888;"><?= number_format($p['price'], 0) ?> ₽ · <?= number_format($p['weight_kg'], 2) ?> кг</div>
                            </div>
                            <input type="number" name="items[<?= $p['id'] ?>]" value="0" min="0" style="width:60px;" class="qty-calc" data-p="<?= $p['price'] ?>" data-w="<?= $p['weight_kg'] ?>">
                        </div>
                    <?php endforeach; ?>
                </div>

                <div style="background:#f8fafc; border:1px solid var(--border); border-radius:12px; padding:20px; margin-top:20px; text-align:right;">
                    <div style="font-size:18px; font-weight:800; color:var(--samokat-pink);">Итого: <span id="totalP">0</span> ₽</div>
                    <div style="font-size:12px; color:#888;">Общий вес: <span id="totalW">0</span> кг</div>
                </div>

                <button type="submit" class="btn btn-primary" style="width:100%; margin-top:20px; padding:15px;">Заказать в Самокате</button>
            </form>
        </div>

        <div>
        <div class="card">
                <div class="card-title">Мои последние заказы</div>
                <?php if (empty($my_orders)): ?>
                    <p style="color:#999; text-align:center;">У вас пока нет заказов.</p>
                <?php else: ?>
                    <?php foreach ($my_orders as $o): ?>
                        <div class="order-row-app">
                            <div style="display:flex; justify-content:space-between; margin-bottom:5px;">
                                <span style="font-weight:700;">№<?= $o['id'] ?></span>
                                <span class="badge badge-<?= ($o['status']=='новый'?'new':($o['status']=='доставлен'?'done':'working')) ?>"><?= $o['status'] ?></span>
                            </div>
                            <div class="address-title" style="font-size:13px;"><?= htmlspecialchars(formatAddr($o)) ?></div>
                            <div class="address-meta">Система определила склад: <?= htmlspecialchars($o['ds_name']) ?> <br> <?= date('d.m H:i', strtotime($o['created_at'])) ?></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script src="https://api-maps.yandex.ru/2.1/?apikey=35d50e66-60a0-4a3f-a274-5b93b931f849&lang=ru_RU"></script>
<script>
const inputs = document.querySelectorAll('.qty-calc');
function calc() {
    let tp = 0, tw = 0;
    inputs.forEach(i => {
        let v = parseInt(i.value) || 0;
        tp += v * parseFloat(i.dataset.p);
        tw += v * parseFloat(i.dataset.w);
    });
    document.getElementById('totalP').innerText = tp.toFixed(0);
    document.getElementById('totalW').innerText = tw.toFixed(2);
}
inputs.forEach(i => { i.addEventListener('input', calc); });

// Простая симуляция геокодирования
ymaps.ready(function() {
    const streetIn = document.getElementById('street');
    const houseIn = document.getElementById('house');
    const buildingIn = document.getElementById('building');
    let t;
    
    function geocode() {
        clearTimeout(t);
        t = setTimeout(function() {
            let rawStreet = streetIn.value.trim();
            let streetLower = rawStreet.toLowerCase();
            let hasStreetType = /(проспект|пр-т|шоссе|площадь|бульвар|проезд|переулок|набережная|тракт|аллея)/i.test(streetLower);
            let addr = 'Россия, Ярославль, ' + (hasStreetType ? rawStreet : 'улица ' + rawStreet);
            if (houseIn.value) addr += ', ' + houseIn.value;
            if (buildingIn.value && buildingIn.value !== '-') addr += ' корпус ' + buildingIn.value;

            if (streetIn.value.length >= 3 && houseIn.value.length > 0) {
                ymaps.geocode(addr, {results:1}).then(function(r) {
                    const obj = r.geoObjects.get(0);
                    if (obj) {
                        const co = obj.geometry.getCoordinates();
                        document.getElementById('lat').value = co[0];
                        document.getElementById('lng').value = co[1];
                    }
                });
            }
        }, 800);
    }
    
    [streetIn, houseIn, buildingIn].forEach(el => el.addEventListener('input', geocode));
});
</script>
</body>
</html>
