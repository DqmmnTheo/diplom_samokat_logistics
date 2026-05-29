<?php
session_start();
require 'db.php';

if (isset($_SESSION['user_id'])) {
    $rc = $_SESSION['role_code'];
    if ($rc === 'admin')        { header('Location: admin.php');   exit; }
    elseif ($rc === 'manager')  { header('Location: manager.php'); exit; }
    elseif ($rc === 'client')   { header('Location: client.php');  exit; }
    else                        { header('Location: courier.php'); exit; }
}

$error   = '';
$l_login = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login    = trim($_POST['login'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $l_login  = htmlspecialchars($login);

    $stmt = $pdo->prepare("
        SELECT u.*, r.code AS role_code, r.name AS role_name
        FROM users u
        JOIN roles r ON r.id = u.role_id
        WHERE u.login = ?
    ");
    $stmt->execute([$login]);
    $user = $stmt->fetch();

    if ($user && $user['password'] === $password) {
        $_SESSION['user_id']   = $user['id'];
        $_SESSION['role_code'] = $user['role_code'];
        $_SESSION['role_name'] = $user['role_name'];
        $_SESSION['fio']       = $user['fio'];

        if ($user['role_code'] === 'admin')       { header('Location: admin.php');   exit; }
        elseif ($user['role_code'] === 'manager') { header('Location: manager.php'); exit; }
        elseif ($user['role_code'] === 'client')  { header('Location: client.php');  exit; }
        else                                      { header('Location: courier.php'); exit; }
    } else {
        $error = 'Неверный логин или пароль.';
    }
}

?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Вход — Самокат</title>
    <link rel="stylesheet" href="css/style.css">
    <style>
        body { background: #f0f2f5; }
    </style>
</head>
<body>

<div class="login-screen">
    <div class="login-card card">
        <div style="text-align:center; margin-bottom:30px;">
            <div style="font-weight:900; color:var(--samokat-pink); font-size:24px; letter-spacing:2px;">САМОКАТ</div>
            <div style="font-size:12px; color:var(--slate); margin-top:5px;">Система управления доставкой</div>
        </div>

        <?php if ($error): ?>
            <div style="background:var(--samokat-pink-light); color:var(--samokat-pink); padding:10px; border-radius:4px; font-size:12px; margin-bottom:20px; text-align:center; border:1px solid #ffccd5;">
                <?= $error ?>
            </div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <label>Логин</label>
                <input type="text" name="login" value="<?= $l_login ?>" required placeholder="courier_bragino_velo">
            </div>
            <div class="form-group">
                <label>Пароль</label>
                <input type="password" name="password" required placeholder="••••••••">
            </div>
            <button type="submit" class="btn btn-primary btn-full" style="margin-top:10px; padding:12px;">Войти в систему</button>
        </form>

    </div>
</div>

</body>
</html>
