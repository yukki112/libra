<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_login();

$pdo = DB::conn();
$user = current_user();

$ebook_id = intval($_GET['id'] ?? 0);

if (!$ebook_id) {
    header('Location: student_ebooks.php');
    exit;
}

// Get ebook details
$stmt = $pdo->prepare('
    SELECT e.*, er.access_expiry_date,
           DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining
    FROM ebooks e
    LEFT JOIN ebook_requests er ON e.id = er.ebook_id AND er.username = ? AND er.status = "approved"
    WHERE e.id = ? AND e.is_active = 1
');
$stmt->execute([$user['username'], $ebook_id]);
$ebook = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$ebook) {
    header('Location: student_ebooks.php?error=ebook_not_found');
    exit;
}

// Check if user has access
$has_access = false;
if ($ebook['access_type'] == 'free') {
    $has_access = true;
} elseif ($ebook['access_expiry_date'] && $ebook['days_remaining'] >= 0) {
    $has_access = true;
}

if (!$has_access) {
    header('Location: student_ebooks.php?error=no_access');
    exit;
}

if (!$ebook['allow_download']) {
    header('Location: read_ebook.php?id=' . $ebook_id . '&error=no_download');
    exit;
}

// Get patron ID
$patronStmt = $pdo->prepare('SELECT id FROM patrons WHERE library_id = ?');
$patronStmt->execute([$user['student_id'] ?? '']);
$patron = $patronStmt->fetch();

// Log download
$logStmt = $pdo->prepare('
    INSERT INTO ebook_access_logs 
    (ebook_id, patron_id, access_type, access_date, ip_address, user_agent, session_id)
    VALUES (?, ?, "download", NOW(), ?, ?, ?)
');
$logStmt->execute([
    $ebook_id,
    $patron ? $patron['id'] : null,
    $_SERVER['REMOTE_ADDR'],
    $_SERVER['HTTP_USER_AGENT'],
    session_id()
]);

// Serve file for download
$file_path = __DIR__ . '/../uploads/ebooks/' . $ebook['file_path'];
$file_name = preg_replace('/[^a-zA-Z0-9._-]/', '_', $ebook['title']) . '.' . $ebook['file_format'];

if (!file_exists($file_path)) {
    header('Location: read_ebook.php?id=' . $ebook_id . '&error=file_not_found');
    exit;
}

// Force download
header('Content-Description: File Transfer');
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $file_name . '"');
header('Expires: 0');
header('Cache-Control: must-revalidate');
header('Pragma: public');
header('Content-Length: ' . filesize($file_path));

// Clear output buffer
ob_clean();
flush();
readfile($file_path);
exit;