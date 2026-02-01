<?php
require_once __DIR__ . '/../includes/db.php';
$pdo = DB::conn();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['library_id'])) {
    $library_id = trim($_POST['library_id']);
    
    $stmt = $pdo->prepare("
        SELECT p.*, COALESCE(st.tokens, 0) as token_balance
        FROM patrons p
        LEFT JOIN student_tokens st ON p.id = st.patron_id
        WHERE p.library_id = ?
    ");
    $stmt->execute([$library_id]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($student) {
        // Check if student is in library
        $stmt = $pdo->prepare("SELECT COUNT(*) as in_library FROM library_attendance WHERE patron_id = ? AND status = 'in_library'");
        $stmt->execute([$student['id']]);
        $in_library = $stmt->fetchColumn() > 0;
        
        // Check active borrows
        $stmt = $pdo->prepare("SELECT COUNT(*) as active_borrows FROM borrow_logs WHERE patron_id = ? AND status IN ('borrowed', 'overdue')");
        $stmt->execute([$student['id']]);
        $active_borrows = $stmt->fetchColumn();
        
        // Check overdue count
        $stmt = $pdo->prepare("SELECT COUNT(*) as overdue_count FROM borrow_logs WHERE patron_id = ? AND status = 'overdue'");
        $stmt->execute([$student['id']]);
        $overdue_count = $stmt->fetchColumn();
        
        echo json_encode([
            'success' => true,
            'student' => $student,
            'is_in_library' => $in_library,
            'active_borrows' => $active_borrows,
            'overdue_count' => $overdue_count,
            'token_balance' => $student['token_balance']
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Student not found']);
    }
}