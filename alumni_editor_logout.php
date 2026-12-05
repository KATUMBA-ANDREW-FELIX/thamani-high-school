<?php
require_once __DIR__ . '/conn.php';
require_once __DIR__ . '/auth_session.php';
thamani_end_authenticated_session($GLOBALS['conn']);

header('Location: login.php');
exit;
