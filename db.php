<?php
// Параметры подключения к базе данных
$host    = '127.0.0.1';
$db      = 'diplom';
$user    = 'root';
$pass    = '';          // Укажите пароль, если задан в MySQL
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$opt = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $opt);
} catch (\PDOException $e) {
    die("Ошибка подключения к базе данных. Проверьте, запущен ли MySQL и правильно ли указаны данные в db.php.<br>Текст ошибки: " . $e->getMessage());
}
