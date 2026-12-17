<?php
require_once __DIR__ . '/auth_portal.php';
$_SESSION = [];
session_destroy();
header('Location: login.php');
exit;
