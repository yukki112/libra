<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';

start_app_session();
$user = current_user();

if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

// Reuse the same function from the main file
function getModuleNotificationCounts($user_id, $role) {
    global $pdo;
    $counts = [
        'view_requested_books' => 0,
        'request_book' => 0,
        'my_borrowed_books' => 0,
        'ebook_requests' => 0,
        'clearance' => 0,
        'lost_damaged_report' => 0,
        'student_report' => 0,
        'extension_requests' => 0,
        'notifications' => 0
    ];
    
    try {
        // Get pending reservations
        $sql = "SELECT COUNT(*) as count FROM reservations WHERE status = 'pending'";
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $counts['view_requested_books'] = $result['count'] ?? 0;
        
        // Get pending extension requests
        $sql = "SELECT COUNT(*) as count FROM extension_requests WHERE status = 'pending'";
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $counts['extension_requests'] = $result['count'] ?? 0;
        
        // Get pending lost/damaged reports (admin view)
        $sql = "SELECT COUNT(*) as count FROM lost_damaged_reports WHERE status = 'pending'";
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $counts['lost_damaged_report'] = $result['count'] ?? 0;
        
        // Get pending clearance requests
        $sql = "SELECT COUNT(*) as count FROM clearances WHERE status = 'pending'";
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $counts['clearance'] = $result['count'] ?? 0;
        
        // Get pending ebook requests
        $sql = "SELECT COUNT(*) as count FROM ebook_requests WHERE status = 'pending'";
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $counts['ebook_requests'] = $result['count'] ?? 0;
        
        // Get overdue books for current user
        if ($user_id) {
            $sql = "SELECT COUNT(*) as count FROM borrow_logs 
                    WHERE patron_id = ? AND status = 'overdue'";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$user_id]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['my_borrowed_books'] = $result['count'] ?? 0;
        }
        
        // Get unread notifications
        if ($user_id) {
            $sql = "SELECT COUNT(*) as count FROM notifications 
                    WHERE user_id = ? AND is_read = 0";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$user_id]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['notifications'] = $result['count'] ?? 0;
        }
        
        // Get pending reports for student
        if ($user_id && in_array($role, ['student', 'non_staff'])) {
            $sql = "SELECT COUNT(*) as count FROM lost_damaged_reports 
                    WHERE patron_id = ? AND status = 'pending'";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$user_id]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['student_report'] = $result['count'] ?? 0;
        }
        
    } catch (PDOException $e) {
        // Return empty counts on error
    }
    
    return $counts;
}

$counts = getModuleNotificationCounts($user['id'], $user['role']);
header('Content-Type: application/json');
echo json_encode($counts);