<?php
declare(strict_types=1);

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$_GET['route'] = 'admin/users/' . ($id ?: 0);
require dirname(__DIR__) . '/router.php';
