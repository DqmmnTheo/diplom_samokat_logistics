<?php
$curPage = basename($_SERVER['PHP_SELF']);
$fio = $_SESSION['fio'] ?? 'Пользователь';
$roleCode = $_SESSION['role_code'] ?? '';
?>
<header>
    <div class="nav-container">
        <div class="navbar-brand">
            <div class="logo">САМОКАТ</div>
            <div style="font-size: 10px; color: #999; margin-left: 10px;">Ярославль | Логистика</div>
        </div>
        
        <div class="nav-links">
            <?php if ($roleCode === 'admin'): ?>
                <a href="admin.php" class="<?= $curPage === 'admin.php' ? 'active' : '' ?>">Админ-панель</a>
            <?php elseif ($roleCode === 'manager'): ?>
                <a href="manager.php" class="<?= $curPage === 'manager.php' ? 'active' : '' ?>">Диспетчерская</a>
            <?php elseif ($roleCode === 'courier'): ?>
                <a href="courier.php" class="<?= $curPage === 'courier.php' ? 'active' : '' ?>">Мои заказы</a>
            <?php elseif ($roleCode === 'client'): ?>
                <a href="client.php" class="<?= $curPage === 'client.php' ? 'active' : '' ?>">Заказ</a>
            <?php endif; ?>
            <span style="color:#eee; margin:0 10px;">|</span>
            <span style="font-weight:700; font-size:12px;"><?= htmlspecialchars($fio) ?></span>
            <a href="logout.php" class="logout-link">Выход</a>
        </div>
    </div>
</header>
