<?php
// api/keepalive.php
session_start();
echo json_encode(['status' => 'ok', 'timestamp' => time()]);