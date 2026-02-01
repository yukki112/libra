<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];
$pdo = DB::conn();
$user = current_user();

if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'Authentication required']);
    exit;
}

switch ($method) {
    case 'POST':
        // Request access to eBook
        $data = json_decode(file_get_contents('php://input'), true);
        $ebook_id = intval($data['ebook_id'] ?? 0);
        
        if (!$ebook_id) {
            http_response_code(400);
            echo json_encode(['error' => 'eBook ID required']);
            exit;
        }
        
        // Check if already requested
        $checkStmt = $pdo->prepare('
            SELECT id FROM ebook_requests 
            WHERE ebook_id = ? AND username = ? AND status IN ("pending", "approved")
        ');
        $checkStmt->execute([$ebook_id, $user['username']]);
        
        if ($checkStmt->fetch()) {
            http_response_code(409);
            echo json_encode(['error' => 'Access already requested or granted']);
            exit;
        }
        
        // Get patron ID
        $patronStmt = $pdo->prepare('SELECT id FROM patrons WHERE library_id = ?');
        $patronStmt->execute([$user['student_id'] ?? '']);
        $patron = $patronStmt->fetch();
        
        // Insert request
        $stmt = $pdo->prepare('
            INSERT INTO ebook_requests (ebook_id, patron_id, username, request_date, status)
            VALUES (?, ?, ?, NOW(), "pending")
        ');
        
        try {
            $stmt->execute([
                $ebook_id, 
                $patron ? $patron['id'] : null, 
                $user['username']
            ]);
            
            $request_id = $pdo->lastInsertId();
            
            // Send notification to admins
            $notifStmt = $pdo->prepare('
                INSERT INTO notifications (user_id, type, message, meta, created_at)
                SELECT id, "ebook_request", 
                       CONCAT("New ebook access request from ", ?),
                       ?, NOW()
                FROM users WHERE role IN ("admin", "librarian")
            ');
            $notifStmt->execute([
                $user['name'] ?? $user['username'],
                json_encode(['request_id' => $request_id, 'patron_id' => $patron ? $patron['id'] : null])
            ]);
            
            echo json_encode([
                'success' => true,
                'request_id' => $request_id,
                'message' => 'Access request submitted successfully'
            ]);
            
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
        }
        break;
        
    case 'GET':
        // Get user's access requests
        $status = $_GET['status'] ?? '';
        
        $query = '
            SELECT er.*, e.title, e.author, e.cover_image,
                   DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining
            FROM ebook_requests er
            JOIN ebooks e ON er.ebook_id = e.id
            WHERE er.username = ?
        ';
        $params = [$user['username']];
        
        if ($status) {
            $query .= ' AND er.status = ?';
            $params[] = $status;
        }
        
        $query .= ' ORDER BY er.request_date DESC';
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode([
            'success' => true,
            'data' => $requests
        ]);
        break;
        
    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
}