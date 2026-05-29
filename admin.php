<?php
session_start();
require 'db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_code'] !== 'admin') {
    header('Location: index.php'); exit;
}

if (isset($_GET['export']) && $_GET['export'] === 'orders_csv') {
    $dateFrom = $_GET['date_from'] ?? date('Y-m-d', strtotime('-7 days'));
    $dateTo = $_GET['date_to'] ?? date('Y-m-d');

    $stmt = $pdo->prepare("
        SELECT o.id, o.status, o.created_at, o.delivery_deadline_at, o.delivered_at,
               o.total_weight, o.overload_bonus_pct, o.overload_confirmed, d.name AS darkstore_name, cl.name AS client_name,
               COALESCE(u.fio, 'Не назначен') AS courier_name,
               COALESCE(SUM(oi.qty * oi.price), 0) AS amount,
               CASE
                   WHEN o.overload_confirmed = 1 THEN COALESCE(SUM(oi.qty * oi.price), 0) * 1.10
                   ELSE COALESCE(SUM(oi.qty * oi.price), 0)
               END AS amount_with_bonus,
               COALESCE(SUM(oi.qty), 0) AS items_count
        FROM orders o
        JOIN clients cl ON cl.id = o.client_id
        JOIN darkstores d ON d.id = o.darkstore_id
        LEFT JOIN users u ON u.id = o.courier_id
        LEFT JOIN order_items oi ON oi.order_id = o.id
        WHERE DATE(o.created_at) BETWEEN ? AND ?
        GROUP BY o.id
        ORDER BY o.created_at DESC
    ");
    $stmt->execute([$dateFrom, $dateTo]);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="samokat_orders_' . $dateFrom . '_' . $dateTo . '.csv"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['ID', 'Статус', 'Дата создания', 'Дедлайн', 'Дата доставки', 'Склад', 'Клиент', 'Курьер', 'Вес, кг', 'Товаров', 'Перегруз, %', 'Выручка, руб.', 'С учетом бонуса, руб.'], ';');

    foreach ($stmt->fetchAll() as $row) {
        fputcsv($out, [
            $row['id'],
            $row['status'],
            $row['created_at'],
            $row['delivery_deadline_at'],
            $row['delivered_at'],
            $row['darkstore_name'],
            $row['client_name'],
            $row['courier_name'],
            number_format((float)$row['total_weight'], 2, ',', ''),
            $row['items_count'],
            (int)$row['overload_bonus_pct'],
            number_format((float)$row['amount'], 2, ',', ''),
            number_format((float)$row['amount_with_bonus'], 2, ',', ''),
        ], ';');
    }
    fclose($out);
    exit;
}

// Добавить пользователя (Только менеджеры и курьеры)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_user') {
    $fio      = trim($_POST['fio']);
    $login    = trim($_POST['login']);
    $password = trim($_POST['password']);
    $role_id  = (int)$_POST['role_id'];
    $phone    = trim($_POST['phone']);

    // Админ может создавать только менеджеров и курьеров
    if (in_array($role_id, [2, 3], true)) {
        $stmt = $pdo->prepare("INSERT INTO users (fio, login, password, role_id, phone) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute(array($fio, $login, $password, $role_id, $phone));

        if ($role_id == 3) {
            $uid = $pdo->lastInsertId();
            $transport = isset($_POST['transport_type']) ? $_POST['transport_type'] : 'пеший';
            // Измененно по требованию: вес заказа ограничен, курьерам ставим тоже реальные
            $maxw      = isset($_POST['max_weight'])     ? (float)$_POST['max_weight'] : 10;
            $ds_id     = isset($_POST['darkstore_id']) ? (int)$_POST['darkstore_id'] : 0;
            $dsStmt = $pdo->prepare("SELECT id, lat, lng FROM darkstores WHERE id = ?");
            $dsStmt->execute([$ds_id]);
            $ds = $dsStmt->fetch();
            if (!$ds) {
                $ds = $pdo->query("SELECT id, lat, lng FROM darkstores ORDER BY id LIMIT 1")->fetch();
            }

            $pdo->prepare("INSERT INTO couriers (user_id, transport_type, max_weight_kg, darkstore_id, status, lat, lng) VALUES (?, ?, ?, ?, 'в смене', ?, ?)")
                ->execute(array($uid, $transport, $maxw, $ds['id'], $ds['lat'], $ds['lng']));
        }
    }
    header('Location: admin.php?ok=1'); exit;
}

// Удалить пользователя
if (isset($_GET['delete']) && (int)$_GET['delete'] > 0) {
    $did = (int)$_GET['delete'];
    if ($did !== (int)$_SESSION['user_id']) {
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute(array($did));
    }
    header('Location: admin.php'); exit;
}

// Данные
$users  = $pdo->query("SELECT u.*, r.name AS role_name FROM users u JOIN roles r ON r.id=u.role_id ORDER BY u.role_id, u.id")->fetchAll();
$roles  = $pdo->query("SELECT * FROM roles WHERE code IN ('manager','courier')")->fetchAll();
$darkstores = $pdo->query("SELECT * FROM darkstores ORDER BY id")->fetchAll();
$stats  = $pdo->query("SELECT status, COUNT(*) AS cnt FROM orders GROUP BY status")->fetchAll();
$reportDefaults = [
    'date_from' => date('Y-m-d', strtotime('-7 days')),
    'date_to' => date('Y-m-d')
];
$notifs = $pdo->query("SELECT n.*, u.fio FROM notifications n JOIN users u ON u.id=n.user_id ORDER BY n.created_at DESC LIMIT 10")->fetchAll();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Админ-панель — Самокат</title>
    <link rel="stylesheet" href="css/style.css">
    <style>
        .stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .stat-item { background: #fff; padding: 20px; border-radius: 8px; border: 1px solid var(--border); text-align: center; }
        .stat-num { font-size: 24px; font-weight: 800; color: var(--samokat-pink); margin-bottom: 5px; }
        .stat-label { font-size: 11px; color: var(--slate); text-transform: uppercase; letter-spacing: 0.5px; }
    </style>
</head>
<body>
<?php include 'inc/navbar.php'; ?>

<div class="container">
    <div class="card-title">Управление персоналом</div>

    <div class="stat-grid">
        <?php foreach ($stats as $s): ?>
        <div class="stat-item">
            <div class="stat-num"><?= $s['cnt'] ?></div>
            <div class="stat-label"><?= $s['status'] ?></div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <div class="card-title">Отчетность и аналитика</div>
        <form method="get" style="display:grid; grid-template-columns: 1fr 1fr auto; gap:12px; align-items:end;">
            <input type="hidden" name="export" value="orders_csv">
            <div class="form-group" style="margin:0;">
                <label>Начало периода</label>
                <input type="date" name="date_from" value="<?= htmlspecialchars($reportDefaults['date_from']) ?>">
            </div>
            <div class="form-group" style="margin:0;">
                <label>Конец периода</label>
                <input type="date" name="date_to" value="<?= htmlspecialchars($reportDefaults['date_to']) ?>">
            </div>
            <button type="submit" class="btn btn-primary">Экспорт заказов CSV</button>
        </form>
        <div style="font-size:12px; color:var(--slate); margin-top:10px;">
            Файл содержит статусы заказов, курьеров, склады, вес, сроки доставки и сумму по товарам.
        </div>
    </div>

    <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 20px;">
        <div class="card" style="padding:0; overflow:hidden;">
            <div class="card-title" style="margin:20px; margin-bottom:0; border:none;">Сотрудники системы</div>
            <table>
                <thead style="background:#f9f9fb;">
                    <tr><th>ФИО</th><th>Логин</th><th>Роль</th><th></th></tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u): ?>
                <tr>
                    <td><b><?= htmlspecialchars($u['fio']) ?></b></td>
                    <td style="font-size:12px; color:#666;"><?= htmlspecialchars($u['login']) ?></td>
                    <td><span class="badge badge-working"><?= htmlspecialchars($u['role_name']) ?></span></td>
                    <td style="text-align:right">
                        <?php if ($u['id'] != $_SESSION['user_id']): ?>
                        <a href="admin.php?delete=<?= $u['id'] ?>" style="color:var(--error); font-size:12px; font-weight:bold; text-decoration:none;" onclick="return confirm('Удалить?')">Удалить</a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div>
            <div class="card">
                <div class="card-title">Новый сотрудник</div>
                <form method="post">
                    <input type="hidden" name="action" value="add_user">
                    
                    <div class="form-group">
                        <label>ФИО</label>
                        <input type="text" name="fio" required placeholder="Иванов И. И.">
                    </div>
                    
                    <div class="grid-fields">
                        <div class="form-group">
                            <label>Логин</label>
                            <input type="text" name="login" required>
                        </div>
                        <div class="form-group">
                            <label>Пароль</label>
                            <input type="password" name="password" required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Должность</label>
                        <select name="role_id" id="roleSelect" onchange="toggleCourierFields(this.value)">
                            <?php foreach ($roles as $r): ?>
                            <option value="<?= $r['id'] ?>"><?= htmlspecialchars($r['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div id="cFields" style="display:none; background:#f9f9fb; padding:15px; border-radius:8px; margin-bottom:15px; border:1px solid #eee;">
                        <div class="form-group" style="margin-bottom:10px;">
                            <label>Транспорт</label>
                            <select name="transport_type">
                                <option value="пеший">Пеший</option>
                                <option value="велосипед">Велосипед</option>
                                <option value="автомобиль">Автомобиль</option>
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom:10px;">
                            <label>Район / склад</label>
                            <select name="darkstore_id">
                                <?php foreach ($darkstores as $darkstore): ?>
                                    <option value="<?= $darkstore['id'] ?>"><?= htmlspecialchars($darkstore['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Макс. вес (кг)</label>
                            <input type="number" name="max_weight" value="12" max="30" step="0.5">
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-full">Создать аккаунт</button>
                </form>
            </div>

            <div class="card">
                <div class="card-title">Системные логи</div>
                <div style="font-size:12px; max-height:200px; overflow-y:auto;">
                <?php if(empty($notifs)): ?>
                    <div style="color:#aaa; text-align:center;">Логов пока нет.</div>
                <?php endif; ?>
                <?php foreach ($notifs as $n): ?>
                    <div style="margin-bottom:10px; border-bottom:1px solid #eee; padding-bottom:10px;">
                        <div style="color:#222; margin-bottom:4px;"><?= htmlspecialchars($n['message']) ?></div>
                        <div style="color:#888; font-size:10px; display:flex; justify-content:space-between;">
                            <span><?= htmlspecialchars($n['fio']) ?></span>
                            <span><?= date('H:i', strtotime($n['created_at'])) ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function toggleCourierFields(val) {
    document.getElementById('cFields').style.display = (val == 3) ? 'block' : 'none';
}
// Trigger on startup
toggleCourierFields(document.getElementById('roleSelect').value);
</script>
</body>
</html>
