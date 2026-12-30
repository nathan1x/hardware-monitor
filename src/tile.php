<?php // the readings, for the tile and the settings page to load again
require_once __DIR__ . '/view.php';
header('Content-Type: text/html; charset=utf-8');
echo hm_html(), isset($_GET['history']) ? hm_history() : '';
