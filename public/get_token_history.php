<?php
require_once __DIR__ . '/../includes/db.php';
$pdo = DB::conn();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['library_id'])) {
    $library_id = trim($_POST['library_id']);
    
    // Get patron info
    $stmt = $pdo->prepare("SELECT id FROM patrons WHERE library_id = ?");
    $stmt->execute([$library_id]);
    $patron_id = $stmt->fetchColumn();
    
    if ($patron_id) {
        // Get token stats
        $stmt = $pdo->prepare("
            SELECT 
                COALESCE(tokens, 0) as current_balance,
                (SELECT COALESCE(SUM(amount), 0) FROM token_transactions WHERE patron_id = ? AND transaction_type IN ('earn', 'bonus')) as total_earned,
                (SELECT COALESCE(SUM(amount), 0) FROM token_transactions WHERE patron_id = ? AND transaction_type IN ('spend', 'penalty')) as total_spent,
                (SELECT COUNT(*) FROM token_extension_requests WHERE patron_id = ?) as total_extensions
            FROM student_tokens 
            WHERE patron_id = ?
        ");
        $stmt->execute([$patron_id, $patron_id, $patron_id, $patron_id]);
        $stats = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // Get recent transactions
        $stmt = $pdo->prepare("
            SELECT 
                DATE_FORMAT(created_at, '%Y-%m-%d %H:%i') as date,
                transaction_type as type,
                amount,
                description,
                balance_after as balance
            FROM token_transactions 
            WHERE patron_id = ?
            ORDER BY created_at DESC
            LIMIT 20
        ");
        $stmt->execute([$patron_id]);
        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode([
            'success' => true,
            'stats' => $stats,
            'history' => $history
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Student not found']);
    }
}