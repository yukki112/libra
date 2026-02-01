<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

header('Content-Type: application/json');

$user = current_user();
if (!$user || !in_array($user['role'], ['admin', 'librarian'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied']);
    exit;
}

$pdo = DB::conn();
$period = $_GET['period'] ?? 'month'; // day, week, month, year
$ebook_id = $_GET['ebook_id'] ?? 0;

// Calculate date range
$dateFormat = '';
$groupBy = '';

switch ($period) {
    case 'day':
        $startDate = date('Y-m-d 00:00:00', strtotime('-1 day'));
        $dateFormat = '%Y-%m-%d %H:00';
        $groupBy = 'HOUR';
        break;
    case 'week':
        $startDate = date('Y-m-d 00:00:00', strtotime('-1 week'));
        $dateFormat = '%Y-%m-%d';
        $groupBy = 'DAY';
        break;
    case 'year':
        $startDate = date('Y-m-d 00:00:00', strtotime('-1 year'));
        $dateFormat = '%Y-%m';
        $groupBy = 'MONTH';
        break;
    case 'month':
    default:
        $startDate = date('Y-m-d 00:00:00', strtotime('-1 month'));
        $dateFormat = '%Y-%m-%d';
        $groupBy = 'DAY';
}

// Get access statistics
$query = '
    SELECT 
        DATE_FORMAT(access_date, ?) as period,
        COUNT(CASE WHEN access_type = "view" THEN 1 END) as views,
        COUNT(CASE WHEN access_type = "download" THEN 1 END) as downloads,
        COUNT(CASE WHEN access_type = "access_expired" THEN 1 END) as expired
    FROM ebook_access_logs
    WHERE access_date >= ?
';
$params = [$dateFormat, $startDate];

if ($ebook_id) {
    $query .= ' AND ebook_id = ?';
    $params[] = $ebook_id;
}

$query .= ' GROUP BY period ORDER BY period';

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$stats = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get top ebooks
$topQuery = '
    SELECT e.id, e.title, e.author,
           COUNT(CASE WHEN al.access_type = "view" THEN 1 END) as total_views,
           COUNT(CASE WHEN al.access_type = "download" THEN 1 END) as total_downloads
    FROM ebooks e
    LEFT JOIN ebook_access_logs al ON e.id = al.ebook_id
    WHERE e.is_active = 1
    GROUP BY e.id
    ORDER BY total_views DESC
    LIMIT 10
';
$topEbooks = $pdo->query($topQuery)->fetchAll(PDO::FETCH_ASSOC);

// Get user activity
$userQuery = '
    SELECT p.library_id, p.name,
           COUNT(DISTINCT er.ebook_id) as ebooks_accessed,
           COUNT(al.id) as total_accesses,
           MAX(al.access_date) as last_access
    FROM patrons p
    LEFT JOIN ebook_requests er ON p.id = er.patron_id AND er.status = "approved"
    LEFT JOIN ebook_access_logs al ON p.id = al.patron_id
    WHERE er.patron_id IS NOT NULL
    GROUP BY p.id
    ORDER BY total_accesses DESC
    LIMIT 20
';
$userActivity = $pdo->query($userQuery)->fetchAll(PDO::FETCH_ASSOC);

// Get pending requests count
$pendingCount = $pdo->query('SELECT COUNT(*) as count FROM ebook_requests WHERE status = "pending"')->fetchColumn();

// Get expiring soon count
$expiringCount = $pdo->query('
    SELECT COUNT(*) as count FROM ebook_requests 
    WHERE status = "approved" 
    AND access_expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)
')->fetchColumn();

echo json_encode([
    'success' => true,
    'period' => $period,
    'start_date' => $startDate,
    'access_stats' => $stats,
    'top_ebooks' => $topEbooks,
    'user_activity' => $userActivity,
    'pending_requests' => $pendingCount,
    'expiring_soon' => $expiringCount,
    'summary' => [
        'total_views' => array_sum(array_column($stats, 'views')),
        'total_downloads' => array_sum(array_column($stats, 'downloads')),
        'total_expired' => array_sum(array_column($stats, 'expired'))
    ]
]);