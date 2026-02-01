<?php
// Library Clearance Request System for Students
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_login();
$u = current_user();

// Restrict access to students and non‑staff
if (!in_array($u['role'], ['student','non_staff'], true)) {
    header('Location: dashboard.php');
    exit;
}

$patron_id = $u['patron_id'] ?? 0;
$username = $u['username'] ?? '';
$user_id = $u['id'] ?? 0;
$library_id = $u['student_id'] ?? '';

// Database connection
$pdo = DB::conn();

// Get student details
$student_details = [];
try {
    $stmt = $pdo->prepare("
        SELECT p.*, u.email, st.tokens
        FROM patrons p
        LEFT JOIN users u ON p.id = u.patron_id
        LEFT JOIN student_tokens st ON p.id = st.patron_id
        WHERE p.id = ?
    ");
    $stmt->execute([$patron_id]);
    $student_details = $stmt->fetch(PDO::FETCH_ASSOC) ?? [];
} catch (Exception $e) {
    error_log("Error fetching student details: " . $e->getMessage());
}

// Check existing clearance status
$existing_clearance = null;
try {
    $stmt = $pdo->prepare("
        SELECT * FROM clearances 
        WHERE patron_id = ? 
        ORDER BY created_at DESC 
        LIMIT 1
    ");
    $stmt->execute([$patron_id]);
    $existing_clearance = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("Error fetching existing clearance: " . $e->getMessage());
}

// Get all clearance history with certificates
$clearance_history = [];
try {
    $stmt = $pdo->prepare("
        SELECT * FROM clearances 
        WHERE patron_id = ? 
        ORDER BY created_at DESC 
        LIMIT 10
    ");
    $stmt->execute([$patron_id]);
    $clearance_history = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("Error fetching clearance history: " . $e->getMessage());
}

// System automatic checking - COMPREHENSIVE FEE CHECKING
$clearance_issues = [
    'borrowed_books' => [],
    'overdue_books' => [],
    'unpaid_fines' => [
        'total' => 0,
        'breakdown' => []
    ],
    'lost_damaged_books' => [],
    'pending_requests' => [],
    'unpaid_extension_fees' => []
];

$can_request_clearance = true;
$clearance_message = '';

// Check 1: Borrowed books
try {
    $stmt = $pdo->prepare("
        SELECT bl.*, b.title, b.author, bc.copy_number
        FROM borrow_logs bl
        JOIN books b ON bl.book_id = b.id
        LEFT JOIN book_copies bc ON bl.book_copy_id = bc.id
        WHERE bl.patron_id = ? AND bl.status IN ('borrowed', 'overdue')
    ");
    $stmt->execute([$patron_id]);
    $borrowed_books = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($borrowed_books as $book) {
        if ($book['status'] === 'borrowed') {
            $clearance_issues['borrowed_books'][] = $book;
        } else {
            $clearance_issues['overdue_books'][] = $book;
        }
    }
} catch (Exception $e) {
    error_log("Error checking borrowed books: " . $e->getMessage());
}

// Check 2: COMPREHENSIVE UNPAID FEES CHECK - ALL SOURCES
try {
    // 2A: Unpaid fees from borrow_logs (late_fee, penalty_fee, damage_types)
    $stmt = $pdo->prepare("
        SELECT 
            SUM(late_fee) as total_late_fee,
            SUM(penalty_fee) as total_penalty_fee
        FROM borrow_logs 
        WHERE patron_id = ? AND fee_paid = 0
    ");
    $stmt->execute([$patron_id]);
    $borrow_fees = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $clearance_issues['unpaid_fines']['breakdown']['borrow_late_fees'] = $borrow_fees['total_late_fee'] ?? 0;
    $clearance_issues['unpaid_fines']['breakdown']['borrow_penalty_fees'] = $borrow_fees['total_penalty_fee'] ?? 0;
    
    // 2B: Unpaid extension fees from extension_requests
    $stmt = $pdo->prepare("
        SELECT SUM(extension_fee) as total_extension_fees
        FROM extension_requests 
        WHERE patron_id = ? AND status = 'approved' 
        AND NOT EXISTS (
            SELECT 1 FROM receipts 
            WHERE extension_request_id = extension_requests.id AND status = 'paid'
        )
    ");
    $stmt->execute([$patron_id]);
    $extension_fees = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $clearance_issues['unpaid_fines']['breakdown']['extension_fees'] = $extension_fees['total_extension_fees'] ?? 0;
    
    // 2C: Unpaid lost/damaged book fees
    $stmt = $pdo->prepare("
        SELECT SUM(fee_charged) as total_damage_fees
        FROM lost_damaged_reports 
        WHERE patron_id = ? AND status = 'resolved'
        AND NOT EXISTS (
            SELECT 1 FROM receipts 
            WHERE patron_id = ? AND damage_fee > 0 AND status = 'paid'
        )
    ");
    $stmt->execute([$patron_id, $patron_id]);
    $damage_fees = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $clearance_issues['unpaid_fines']['breakdown']['damage_fees'] = $damage_fees['total_damage_fees'] ?? 0;
    
    // 2D: Unpaid consolidated cash receipts
    $stmt = $pdo->prepare("
        SELECT SUM(total_amount) as total_cash_fees
        FROM receipts 
        WHERE patron_id = ? AND payment_method = 'cash' AND status = 'pending'
    ");
    $stmt->execute([$patron_id]);
    $cash_fees = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $clearance_issues['unpaid_fines']['breakdown']['cash_receipts'] = $cash_fees['total_cash_fees'] ?? 0;
    
    // 2E: Unpaid regular receipts
    $stmt = $pdo->prepare("
        SELECT SUM(total_amount) as total_regular_fees
        FROM receipts 
        WHERE patron_id = ? AND payment_method IS NULL AND status = 'pending'
        AND total_amount > 0
    ");
    $stmt->execute([$patron_id]);
    $regular_fees = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $clearance_issues['unpaid_fines']['breakdown']['regular_receipts'] = $regular_fees['total_regular_fees'] ?? 0;
    
    // Calculate total unpaid fees from ALL sources
    $total_unpaid_fines = 
        ($clearance_issues['unpaid_fines']['breakdown']['borrow_late_fees'] ?? 0) +
        ($clearance_issues['unpaid_fines']['breakdown']['borrow_penalty_fees'] ?? 0) +
        ($clearance_issues['unpaid_fines']['breakdown']['extension_fees'] ?? 0) +
        ($clearance_issues['unpaid_fines']['breakdown']['damage_fees'] ?? 0) +
        ($clearance_issues['unpaid_fines']['breakdown']['cash_receipts'] ?? 0) +
        ($clearance_issues['unpaid_fines']['breakdown']['regular_receipts'] ?? 0);
    
    $clearance_issues['unpaid_fines']['total'] = $total_unpaid_fines;
    
    // Get detailed list of unpaid fees for display
    $stmt = $pdo->prepare("
        SELECT 
            'borrow_late' as fee_type,
            bl.id as reference_id,
            b.title,
            'Late Fee' as fee_description,
            bl.late_fee as amount
        FROM borrow_logs bl
        JOIN books b ON bl.book_id = b.id
        WHERE bl.patron_id = ? AND bl.fee_paid = 0 AND bl.late_fee > 0
        
        UNION ALL
        
        SELECT 
            'borrow_penalty' as fee_type,
            bl.id as reference_id,
            b.title,
            'Penalty Fee' as fee_description,
            bl.penalty_fee as amount
        FROM borrow_logs bl
        JOIN books b ON bl.book_id = b.id
        WHERE bl.patron_id = ? AND bl.fee_paid = 0 AND bl.penalty_fee > 0
        
        UNION ALL
        
        SELECT 
            'extension' as fee_type,
            er.id as reference_id,
            b.title,
            CONCAT('Extension Fee (', er.extension_days, ' days)') as fee_description,
            er.extension_fee as amount
        FROM extension_requests er
        JOIN borrow_logs bl ON er.borrow_log_id = bl.id
        JOIN books b ON bl.book_id = b.id
        WHERE er.patron_id = ? AND er.status = 'approved'
        AND NOT EXISTS (
            SELECT 1 FROM receipts 
            WHERE extension_request_id = er.id AND status = 'paid'
        )
        
        UNION ALL
        
        SELECT 
            'damage' as fee_type,
            ldr.id as reference_id,
            b.title,
            CONCAT(ldr.report_type, ' Fee (', ldr.severity, ')') as fee_description,
            ldr.fee_charged as amount
        FROM lost_damaged_reports ldr
        JOIN books b ON ldr.book_id = b.id
        WHERE ldr.patron_id = ? AND ldr.status = 'resolved'
        AND NOT EXISTS (
            SELECT 1 FROM receipts 
            WHERE patron_id = ? AND damage_fee > 0 AND status = 'paid'
        )
        
        UNION ALL
        
        SELECT 
            'cash_receipt' as fee_type,
            r.id as reference_id,
            'Various Fees' as title,
            'Consolidated Cash Payment' as fee_description,
            r.total_amount as amount
        FROM receipts r
        WHERE r.patron_id = ? AND r.payment_method = 'cash' AND r.status = 'pending'
        
        UNION ALL
        
        SELECT 
            'regular_receipt' as fee_type,
            r.id as reference_id,
            'Various Fees' as title,
            CONCAT('Receipt ', r.receipt_number) as fee_description,
            r.total_amount as amount
        FROM receipts r
        WHERE r.patron_id = ? AND r.payment_method IS NULL AND r.status = 'pending' AND r.total_amount > 0
    ");
    $stmt->execute([$patron_id, $patron_id, $patron_id, $patron_id, $patron_id, $patron_id, $patron_id]);
    $clearance_issues['unpaid_fines']['detailed_list'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (Exception $e) {
    error_log("Error checking unpaid fees: " . $e->getMessage());
}

// Check 3: Lost/Damaged books (from lost_damaged_reports)
try {
    $stmt = $pdo->prepare("
        SELECT ldr.*, b.title, b.author, bc.copy_number
        FROM lost_damaged_reports ldr
        JOIN books b ON ldr.book_id = b.id
        LEFT JOIN book_copies bc ON ldr.book_copy_id = bc.id
        WHERE ldr.patron_id = ? AND ldr.status = 'pending'
    ");
    $stmt->execute([$patron_id]);
    $lost_damaged = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($lost_damaged as $report) {
        $clearance_issues['lost_damaged_books'][] = $report;
    }
} catch (Exception $e) {
    error_log("Error checking lost/damaged books: " . $e->getMessage());
}

// Check 4: Pending extension requests
try {
    $stmt = $pdo->prepare("
        SELECT er.*, b.title, b.author
        FROM extension_requests er
        JOIN borrow_logs bl ON er.borrow_log_id = bl.id
        JOIN books b ON bl.book_id = b.id
        WHERE er.patron_id = ? AND er.status = 'pending'
    ");
    $stmt->execute([$patron_id]);
    $pending_extensions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($pending_extensions as $extension) {
        $clearance_issues['pending_requests'][] = $extension;
    }
} catch (Exception $e) {
    error_log("Error checking pending extensions: " . $e->getMessage());
}

// Check 5: Unpaid extension fees (now handled in comprehensive check above)
// This is now included in the comprehensive fee check

// Determine if student can request clearance
$total_issues = 0;
foreach ($clearance_issues as $issue_type => $issues) {
    if ($issue_type === 'unpaid_fines') {
        if ($issues['total'] > 0) {
            $total_issues++;
        }
    } elseif (is_array($issues)) {
        $total_issues += count($issues);
    } elseif (!empty($issues)) {
        $total_issues++;
    }
}

if ($total_issues > 0) {
    $can_request_clearance = false;
    $clearance_message = "You have $total_issues issue" . ($total_issues > 1 ? 's' : '') . " that must be resolved before requesting library clearance.";
}

// Handle clearance request submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'request_clearance') {
    if (!$can_request_clearance) {
        $_SESSION['error'] = "Cannot request clearance. Please resolve all issues first.";
        header('Location: request_clearance.php');
        exit;
    }
    
    if ($existing_clearance && $existing_clearance['status'] === 'pending') {
        $_SESSION['error'] = "You already have a pending clearance request.";
        header('Location: request_clearance.php');
        exit;
    }
    
    try {
        // Insert clearance request
        $stmt = $pdo->prepare("
            INSERT INTO clearances 
            (patron_id, clearance_date, status, notes, created_at)
            VALUES (?, CURDATE(), 'pending', 'Student requested library clearance', NOW())
        ");
        $stmt->execute([$patron_id]);
        $clearance_id = $pdo->lastInsertId();
        
        // Create notification for admin
        $notifyAdmin = $pdo->prepare("
            INSERT INTO notifications 
            (role_target, type, message, meta, created_at)
            VALUES ('admin', 'clearance_request', 'New library clearance request submitted', ?, NOW())
        ");
        $notifyAdmin->execute([json_encode([
            'patron_id' => $patron_id,
            'library_id' => $library_id,
            'student_name' => $student_details['name'] ?? '',
            'clearance_id' => $clearance_id
        ])]);
        
        // Create notification for student
        $notifyStudent = $pdo->prepare("
            INSERT INTO notifications 
            (user_id, type, message, meta, created_at)
            VALUES (?, 'clearance_submitted', 'Your library clearance request has been submitted', ?, NOW())
        ");
        $notifyStudent->execute([
            $user_id,
            json_encode(['clearance_id' => $clearance_id])
        ]);
        
        // Log the action
        $auditLog = $pdo->prepare("
            INSERT INTO audit_logs 
            (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, 'create', 'clearances', ?, ?, NOW())
        ");
        $auditLog->execute([
            $user_id,
            $clearance_id,
            json_encode(['library_id' => $library_id, 'action' => 'student_submitted'])
        ]);
        
        $_SESSION['success'] = "Clearance request submitted successfully! It will be reviewed by the library staff.";
        header('Location: request_clearance.php');
        exit;
        
    } catch (Exception $e) {
        error_log("Error submitting clearance request: " . $e->getMessage());
        $_SESSION['error'] = "Failed to submit clearance request. Please try again.";
        header('Location: request_clearance.php');
        exit;
    }
}

// Handle AJAX requests
if (isset($_GET['ajax']) && $_GET['ajax'] == '1' && isset($_POST['action'])) {
    if ($_POST['action'] == 'check_clearance_status') {
        try {
            $stmt = $pdo->prepare("
                SELECT * FROM clearances 
                WHERE patron_id = ? 
                ORDER BY created_at DESC 
                LIMIT 1
            ");
            $stmt->execute([$patron_id]);
            $clearance = $stmt->fetch(PDO::FETCH_ASSOC);
            
            echo json_encode([
                'success' => true,
                'clearance' => $clearance,
                'has_pending' => ($clearance && $clearance['status'] === 'pending')
            ]);
        } catch (Exception $e) {
            echo json_encode(['error' => true, 'message' => $e->getMessage()]);
        }
        exit;
    }
    
    if ($_POST['action'] == 'get_clearance_details') {
        try {
            $clearance_id = (int)$_POST['clearance_id'];
            
            $stmt = $pdo->prepare("
                SELECT c.*, p.name, p.library_id, p.email, p.phone, 
                       p.department, p.semester, u.username
                FROM clearances c
                JOIN patrons p ON c.patron_id = p.id
                LEFT JOIN users u ON p.id = u.patron_id
                WHERE c.id = ? AND c.patron_id = ?
            ");
            $stmt->execute([$clearance_id, $patron_id]);
            $clearance = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($clearance) {
                echo json_encode([
                    'success' => true,
                    'clearance' => $clearance
                ]);
            } else {
                echo json_encode(['error' => 'Clearance record not found']);
            }
        } catch (Exception $e) {
            echo json_encode(['error' => $e->getMessage()]);
        }
        exit;
    }
    
    // Handle certificate download/view
    if ($_POST['action'] == 'get_certificate') {
        try {
            $clearance_id = (int)$_POST['clearance_id'];
            
            $stmt = $pdo->prepare("
                SELECT c.*, p.name, p.library_id, u.username
                FROM clearances c
                JOIN patrons p ON c.patron_id = p.id
                LEFT JOIN users u ON p.id = u.patron_id
                WHERE c.id = ? AND c.patron_id = ? AND c.status = 'cleared'
            ");
            $stmt->execute([$clearance_id, $patron_id]);
            $clearance = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($clearance) {
                if (!empty($clearance['certificate_path'])) {
                    echo json_encode([
                        'success' => true,
                        'certificate_path' => $clearance['certificate_path'],
                        'certificate_generated_at' => $clearance['certificate_generated_at'],
                        'clearance' => $clearance
                    ]);
                } else {
                    echo json_encode(['error' => 'Certificate not generated yet']);
                }
            } else {
                echo json_encode(['error' => 'Clearance record not found or not approved']);
            }
        } catch (Exception $e) {
            echo json_encode(['error' => $e->getMessage()]);
        }
        exit;
    }
}

// Handle direct certificate download
if (isset($_GET['download_certificate']) && isset($_GET['id'])) {
    $clearance_id = (int)$_GET['id'];
    
    try {
        $stmt = $pdo->prepare("
            SELECT c.*, p.name, p.library_id
            FROM clearances c
            JOIN patrons p ON c.patron_id = p.id
            WHERE c.id = ? AND c.patron_id = ? AND c.status = 'cleared'
        ");
        $stmt->execute([$clearance_id, $patron_id]);
        $clearance = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($clearance && !empty($clearance['certificate_path'])) {
            $file_path = __DIR__ . '/../' . $clearance['certificate_path'];
            
            if (file_exists($file_path)) {
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="library_clearance_' . $clearance['library_id'] . '_' . date('Ymd', strtotime($clearance['clearance_date'])) . '.pdf"');
                header('Content-Length: ' . filesize($file_path));
                readfile($file_path);
                exit;
            } else {
                $_SESSION['error'] = "Certificate file not found.";
                header('Location: request_clearance.php');
                exit;
            }
        } else {
            $_SESSION['error'] = "Certificate not available.";
            header('Location: request_clearance.php');
            exit;
        }
    } catch (Exception $e) {
        $_SESSION['error'] = "Error downloading certificate.";
        header('Location: request_clearance.php');
        exit;
    }
}

// Handle certificate view in browser
if (isset($_GET['view_certificate']) && isset($_GET['id'])) {
    $clearance_id = (int)$_GET['id'];
    
    try {
        $stmt = $pdo->prepare("
            SELECT c.*, p.name, p.library_id
            FROM clearances c
            JOIN patrons p ON c.patron_id = p.id
            WHERE c.id = ? AND c.patron_id = ? AND c.status = 'cleared'
        ");
        $stmt->execute([$clearance_id, $patron_id]);
        $clearance = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($clearance && !empty($clearance['certificate_path'])) {
            $file_path = __DIR__ . '/../' . $clearance['certificate_path'];
            
            if (file_exists($file_path)) {
                header('Content-Type: application/pdf');
                header('Content-Disposition: inline; filename="library_clearance_' . $clearance['library_id'] . '_' . date('Ymd', strtotime($clearance['clearance_date'])) . '.pdf"');
                header('Content-Length: ' . filesize($file_path));
                readfile($file_path);
                exit;
            } else {
                $_SESSION['error'] = "Certificate file not found.";
                header('Location: request_clearance.php');
                exit;
            }
        } else {
            $_SESSION['error'] = "Certificate not available.";
            header('Location: request_clearance.php');
            exit;
        }
    } catch (Exception $e) {
        $_SESSION['error'] = "Error viewing certificate.";
        header('Location: request_clearance.php');
        exit;
    }
}

include __DIR__ . '/_header.php';
?>

<div class="page-container">
    <div class="page-header">
        <div class="header-content">
            <div class="header-title-row">
                <div>
                    <h1 class="page-title">Library Clearance Request</h1>
                    <p class="page-subtitle">Request library clearance certificate for graduation or other purposes</p>
                </div>
                <div class="header-stats">
                    <div class="stat-card">
                        <div class="stat-value"><?php echo $student_details['library_id'] ?? 'N/A'; ?></div>
                        <div class="stat-label">Library ID</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value"><?php echo $student_details['tokens'] ?? 0; ?></div>
                        <div class="stat-label">Available Tokens</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value <?php echo $total_issues > 0 ? 'text-danger' : 'text-success'; ?>">
                            <?php echo $total_issues; ?>
                        </div>
                        <div class="stat-label">Issues to Resolve</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="clearance-container">
        <?php if (isset($_SESSION['success'])): ?>
            <div class="alert alert-success">
                <?php echo htmlspecialchars($_SESSION['success']); unset($_SESSION['success']); ?>
            </div>
        <?php endif; ?>
        
        <?php if (isset($_SESSION['error'])): ?>
            <div class="alert alert-error">
                <?php echo htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?>
            </div>
        <?php endif; ?>

        <!-- Current Clearance Status -->
        <div class="status-card card">
            <div class="status-header">
                <h3>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                        <polyline points="22 4 12 14.01 9 11.01"/>
                    </svg>
                    Current Clearance Status
                </h3>
            </div>
            <div class="status-body">
                <?php if ($existing_clearance): ?>
                    <?php
                    $status_class = '';
                    $status_icon = '';
                    $status_text = '';
                    
                    switch ($existing_clearance['status']) {
                        case 'pending':
                            $status_class = 'status-pending';
                            $status_icon = '⏳';
                            $status_text = 'Pending Review';
                            break;
                        case 'cleared':
                            $status_class = 'status-cleared';
                            $status_icon = '✅';
                            $status_text = 'Cleared';
                            break;
                        case 'blocked':
                            $status_class = 'status-blocked';
                            $status_icon = '❌';
                            $status_text = 'Blocked';
                            break;
                        default:
                            $status_class = 'status-unknown';
                            $status_icon = '❓';
                            $status_text = 'Unknown';
                    }
                    ?>
                    <div class="clearance-details">
                        <div class="clearance-status-badge <?php echo $status_class; ?>">
                            <span class="status-icon"><?php echo $status_icon; ?></span>
                            <span class="status-text"><?php echo $status_text; ?></span>
                        </div>
                        
                        <div class="clearance-info">
                            <div class="info-item">
                                <span class="info-label">Request Date:</span>
                                <span class="info-value">
                                    <?php echo date('M d, Y', strtotime($existing_clearance['created_at'])); ?>
                                </span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Clearance Date:</span>
                                <span class="info-value">
                                    <?php echo date('M d, Y', strtotime($existing_clearance['clearance_date'])); ?>
                                </span>
                            </div>
                            
                            <?php if ($existing_clearance['certificate_generated_at']): ?>
                            <div class="info-item">
                                <span class="info-label">Certificate Generated:</span>
                                <span class="info-value">
                                    <?php echo date('M d, Y h:i A', strtotime($existing_clearance['certificate_generated_at'])); ?>
                                </span>
                            </div>
                            <?php endif; ?>
                            
                            <?php if ($existing_clearance['notes']): ?>
                            <div class="info-item">
                                <span class="info-label">Notes:</span>
                                <span class="info-value"><?php echo htmlspecialchars($existing_clearance['notes']); ?></span>
                            </div>
                            <?php endif; ?>
                            
                            <?php if ($existing_clearance['status'] === 'cleared' && !empty($existing_clearance['certificate_path'])): ?>
                            <div class="info-item">
                                <span class="info-label">Certificate:</span>
                                <span class="info-value">
                                    <div class="certificate-actions-small">
                                        <a href="request_clearance.php?view_certificate=1&id=<?php echo $existing_clearance['id']; ?>" 
                                           target="_blank" class="btn-view-certificate">
                                            <svg width="3" height="5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                                <circle cx="12" cy="12" r="3"/>
                                            </svg>
                                            View Certificate
                                        </a>
                                        <a href="request_clearance.php?download_certificate=1&id=<?php echo $existing_clearance['id']; ?>" 
                                           class="btn-download-certificate">
                                            <svg width="3" height="5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                                <polyline points="7 10 12 15 17 10"/>
                                                <line x1="12" y1="15" x2="12" y2="3"/>
                                            </svg>
                                            Download PDF
                                        </a>
                                    </div>
                                </span>
                            </div>
                            <?php elseif ($existing_clearance['status'] === 'cleared'): ?>
                            <div class="info-item">
                                <span class="info-label">Certificate:</span>
                                <span class="info-value">
                                    <span class="text-warning">Awaiting certificate generation</span>
                                </span>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="no-clearance">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                            <polyline points="14 2 14 8 20 8"/>
                            <line x1="16" y1="13" x2="8" y2="13"/>
                            <line x1="16" y1="17" x2="8" y2="17"/>
                            <polyline points="10 9 9 9 8 9"/>
                        </svg>
                        <p>You haven't requested library clearance yet.</p>
                        <p class="text-muted">Submit a request to get your library clearance certificate.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- System Automatic Checking -->
        <div class="checking-card card">
            <div class="checking-header">
                <h3>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <path d="M12 16v-4"/>
                        <path d="M12 8h.01"/>
                    </svg>
                    System Automatic Checking
                </h3>
                <div class="checking-status <?php echo $total_issues > 0 ? 'status-failed' : 'status-passed'; ?>">
                    <?php if ($total_issues > 0): ?>
                        ❌ <?php echo $total_issues; ?> issue<?php echo $total_issues > 1 ? 's' : ''; ?> found
                    <?php else: ?>
                        ✅ All checks passed
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="checking-body">
                <!-- Check 1: Borrowed Books -->
                <div class="check-item <?php echo !empty($clearance_issues['borrowed_books']) ? 'check-failed' : 'check-passed'; ?>">
                    <div class="check-header">
                        <div class="check-title">
                            <span class="check-icon">
                                <?php echo !empty($clearance_issues['borrowed_books']) ? '❌' : '✅'; ?>
                            </span>
                            Borrowed Books
                        </div>
                        <div class="check-count">
                            <?php echo count($clearance_issues['borrowed_books']); ?> book<?php echo count($clearance_issues['borrowed_books']) != 1 ? 's' : ''; ?>
                        </div>
                    </div>
                    
                    <?php if (!empty($clearance_issues['borrowed_books'])): ?>
                    <div class="check-details">
                        <div class="check-warning">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                            Return all borrowed books before requesting clearance
                        </div>
                        <div class="books-list">
                            <?php foreach ($clearance_issues['borrowed_books'] as $book): ?>
                            <div class="book-item">
                                <strong><?php echo htmlspecialchars($book['title']); ?></strong>
                                <?php if ($book['copy_number']): ?>
                                    <span class="text-muted">(Copy: <?php echo htmlspecialchars($book['copy_number']); ?>)</span>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Check 2: Overdue Books -->
                <div class="check-item <?php echo !empty($clearance_issues['overdue_books']) ? 'check-failed' : 'check-passed'; ?>">
                    <div class="check-header">
                        <div class="check-title">
                            <span class="check-icon">
                                <?php echo !empty($clearance_issues['overdue_books']) ? '❌' : '✅'; ?>
                            </span>
                            Overdue Books
                        </div>
                        <div class="check-count">
                            <?php echo count($clearance_issues['overdue_books']); ?> book<?php echo count($clearance_issues['overdue_books']) != 1 ? 's' : ''; ?>
                        </div>
                    </div>
                    
                    <?php if (!empty($clearance_issues['overdue_books'])): ?>
                    <div class="check-details">
                        <div class="check-warning">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                            Return all overdue books and pay late fees
                        </div>
                        <div class="books-list">
                            <?php foreach ($clearance_issues['overdue_books'] as $book): ?>
                            <div class="book-item">
                                <strong><?php echo htmlspecialchars($book['title']); ?></strong>
                                <span class="text-danger">(Overdue)</span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Check 3: Unpaid Fines (COMPREHENSIVE) -->
                <div class="check-item <?php echo $clearance_issues['unpaid_fines']['total'] > 0 ? 'check-failed' : 'check-passed'; ?>">
                    <div class="check-header">
                        <div class="check-title">
                            <span class="check-icon">
                                <?php echo $clearance_issues['unpaid_fines']['total'] > 0 ? '❌' : '✅'; ?>
                            </span>
                            Unpaid Fines & Fees
                        </div>
                        <div class="check-count">
                            ₱<?php echo number_format($clearance_issues['unpaid_fines']['total'], 2); ?>
                        </div>
                    </div>
                    
                    <?php if ($clearance_issues['unpaid_fines']['total'] > 0): ?>
                    <div class="check-details">
                        <div class="check-warning">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                            Pay all outstanding fines and fees before requesting clearance
                        </div>
                        
                        <div class="fines-breakdown">
                            <?php if ($clearance_issues['unpaid_fines']['breakdown']['borrow_late_fees'] > 0): ?>
                            <div class="fine-item">
                                <span>Borrow Late Fees:</span>
                                <span class="text-danger">₱<?php echo number_format($clearance_issues['unpaid_fines']['breakdown']['borrow_late_fees'], 2); ?></span>
                            </div>
                            <?php endif; ?>
                            
                            <?php if ($clearance_issues['unpaid_fines']['breakdown']['borrow_penalty_fees'] > 0): ?>
                            <div class="fine-item">
                                <span>Borrow Penalty Fees:</span>
                                <span class="text-danger">₱<?php echo number_format($clearance_issues['unpaid_fines']['breakdown']['borrow_penalty_fees'], 2); ?></span>
                            </div>
                            <?php endif; ?>
                            
                            <?php if ($clearance_issues['unpaid_fines']['breakdown']['extension_fees'] > 0): ?>
                            <div class="fine-item">
                                <span>Extension Fees:</span>
                                <span class="text-danger">₱<?php echo number_format($clearance_issues['unpaid_fines']['breakdown']['extension_fees'], 2); ?></span>
                            </div>
                            <?php endif; ?>
                            
                            <?php if ($clearance_issues['unpaid_fines']['breakdown']['damage_fees'] > 0): ?>
                            <div class="fine-item">
                                <span>Lost/Damage Fees:</span>
                                <span class="text-danger">₱<?php echo number_format($clearance_issues['unpaid_fines']['breakdown']['damage_fees'], 2); ?></span>
                            </div>
                            <?php endif; ?>
                            
                            <?php if ($clearance_issues['unpaid_fines']['breakdown']['cash_receipts'] > 0): ?>
                            <div class="fine-item">
                                <span>Pending Cash Payments:</span>
                                <span class="text-danger">₱<?php echo number_format($clearance_issues['unpaid_fines']['breakdown']['cash_receipts'], 2); ?></span>
                            </div>
                            <?php endif; ?>
                            
                            <?php if ($clearance_issues['unpaid_fines']['breakdown']['regular_receipts'] > 0): ?>
                            <div class="fine-item">
                                <span>Pending Regular Receipts:</span>
                                <span class="text-danger">₱<?php echo number_format($clearance_issues['unpaid_fines']['breakdown']['regular_receipts'], 2); ?></span>
                            </div>
                            <?php endif; ?>
                            
                            <div class="fine-item total-fine">
                                <span><strong>Total Unpaid Fees:</strong></span>
                                <span class="text-danger"><strong>₱<?php echo number_format($clearance_issues['unpaid_fines']['total'], 2); ?></strong></span>
                            </div>
                        </div>
                        
                        <?php if (!empty($clearance_issues['unpaid_fines']['detailed_list'])): ?>
                        <div class="detailed-fees-list">
                            <h5>Detailed Fee List:</h5>
                            <div class="fees-table">
                                <?php foreach ($clearance_issues['unpaid_fines']['detailed_list'] as $fee): ?>
                                <div class="fee-item">
                                    <div class="fee-description"><?php echo htmlspecialchars($fee['fee_description']); ?></div>
                                    <div class="fee-title"><?php echo htmlspecialchars($fee['title']); ?></div>
                                    <div class="fee-amount">₱<?php echo number_format($fee['amount'], 2); ?></div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Check 4: Lost/Damaged Books -->
                <div class="check-item <?php echo !empty($clearance_issues['lost_damaged_books']) ? 'check-failed' : 'check-passed'; ?>">
                    <div class="check-header">
                        <div class="check-title">
                            <span class="check-icon">
                                <?php echo !empty($clearance_issues['lost_damaged_books']) ? '❌' : '✅'; ?>
                            </span>
                            Lost/Damaged Books
                        </div>
                        <div class="check-count">
                            <?php echo count($clearance_issues['lost_damaged_books']); ?> report<?php echo count($clearance_issues['lost_damaged_books']) != 1 ? 's' : ''; ?>
                        </div>
                    </div>
                    
                    <?php if (!empty($clearance_issues['lost_damaged_books'])): ?>
                    <div class="check-details">
                        <div class="check-warning">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                            Resolve all lost/damaged book reports
                        </div>
                        <div class="reports-list">
                            <?php foreach ($clearance_issues['lost_damaged_books'] as $report): ?>
                            <div class="report-item">
                                <strong><?php echo htmlspecialchars($report['title']); ?></strong>
                                <span class="text-warning">(<?php echo ucfirst($report['report_type']); ?> - <?php echo ucfirst($report['severity']); ?>)</span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Check 5: Pending Extension Requests -->
                <div class="check-item <?php echo !empty($clearance_issues['pending_requests']) ? 'check-failed' : 'check-passed'; ?>">
                    <div class="check-header">
                        <div class="check-title">
                            <span class="check-icon">
                                <?php echo !empty($clearance_issues['pending_requests']) ? '❌' : '✅'; ?>
                            </span>
                            Pending Extension Requests
                        </div>
                        <div class="check-count">
                            <?php echo count($clearance_issues['pending_requests']); ?> request<?php echo count($clearance_issues['pending_requests']) != 1 ? 's' : ''; ?>
                        </div>
                    </div>
                    
                    <?php if (!empty($clearance_issues['pending_requests'])): ?>
                    <div class="check-details">
                        <div class="check-warning">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                            Wait for pending extension requests to be processed
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Clearance Request Form -->
        <div class="request-card card">
            <div class="request-header">
                <h3>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                        <polyline points="14 2 14 8 20 8"/>
                        <line x1="16" y1="13" x2="8" y2="13"/>
                        <line x1="16" y1="17" x2="8" y2="17"/>
                        <polyline points="10 9 9 9 8 9"/>
                    </svg>
                    Request Library Clearance
                </h3>
            </div>
            
            <div class="request-body">
                <?php if ($existing_clearance && $existing_clearance['status'] === 'pending'): ?>
                    <div class="pending-request">
                        <div class="pending-icon">
                            <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <path d="M12 6v6l4 2"/>
                            </svg>
                        </div>
                        <h4>Clearance Request Pending</h4>
                        <p>Your library clearance request is currently being reviewed by the library staff.</p>
                        <p class="text-muted">You will be notified once your request has been processed.</p>
                        <button class="btn-secondary" onclick="checkClearanceStatus()">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M23 4v6h-6"/>
                                <path d="M1 20v-6h6"/>
                                <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>
                            </svg>
                            Check Status
                        </button>
                    </div>
                <?php elseif ($existing_clearance && $existing_clearance['status'] === 'cleared'): ?>
                    <div class="cleared-status">
                        <div class="cleared-icon">
                            <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                <polyline points="22 4 12 14.01 9 11.01"/>
                            </svg>
                        </div>
                        <h4>Clearance Approved!</h4>
                        <p>Your library clearance has been approved. You can now download your clearance certificate.</p>
                        <div class="certificate-actions">
                            <?php if (!empty($existing_clearance['certificate_path'])): ?>
                                <a href="request_clearance.php?view_certificate=1&id=<?php echo $existing_clearance['id']; ?>" 
                                   target="_blank" class="btn-primary">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                        <circle cx="12" cy="12" r="3"/>
                                    </svg>
                                    View Certificate
                                </a>
                                <a href="request_clearance.php?download_certificate=1&id=<?php echo $existing_clearance['id']; ?>" 
                                   class="btn-success">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                        <polyline points="7 10 12 15 17 10"/>
                                        <line x1="12" y1="15" x2="12" y2="3"/>
                                    </svg>
                                    Download PDF
                                </a>
                            <?php else: ?>
                                <p class="text-warning">Certificate is being generated. Please check back later.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php elseif ($existing_clearance && $existing_clearance['status'] === 'blocked'): ?>
                    <div class="blocked-status">
                        <div class="blocked-icon">
                            <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>
                            </svg>
                        </div>
                        <h4>Clearance Blocked</h4>
                        <p>Your library clearance request has been blocked.</p>
                        <?php if ($existing_clearance['notes']): ?>
                            <div class="blocked-reason">
                                <strong>Reason:</strong> <?php echo htmlspecialchars($existing_clearance['notes']); ?>
                            </div>
                        <?php endif; ?>
                        <p class="text-muted">Please resolve the issues mentioned above and submit a new request.</p>
                        <button class="btn-secondary" onclick="location.reload()">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M23 4v6h-6"/>
                                <path d="M1 20v-6h6"/>
                                <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>
                            </svg>
                            Refresh Status
                        </button>
                    </div>
                <?php else: ?>
                    <div class="request-instructions">
                        <h4>Before You Request Clearance:</h4>
                        <ul class="instructions-list">
                            <li>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <circle cx="12" cy="12" r="10"/>
                                    <line x1="12" y1="8" x2="12" y2="12"/>
                                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                                </svg>
                                Ensure all borrowed books are returned
                            </li>
                            <li>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <circle cx="12" cy="12" r="10"/>
                                    <line x1="12" y1="8" x2="12" y2="12"/>
                                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                                </svg>
                                Pay all outstanding fines and fees
                            </li>
                            <li>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <circle cx="12" cy="12" r="10"/>
                                    <line x1="12" y1="8" x2="12" y2="12"/>
                                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                                </svg>
                                Resolve any lost or damaged book reports
                            </li>
                            <li>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <circle cx="12" cy="12" r="10"/>
                                    <line x1="12" y1="8" x2="12" y2="12"/>
                                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                                </svg>
                                The system will automatically verify your eligibility
                            </li>
                        </ul>
                        
                        <div class="eligibility-status">
                            <?php if ($can_request_clearance): ?>
                                <div class="eligibility-passed">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                        <polyline points="22 4 12 14.01 9 11.01"/>
                                    </svg>
                                    You are eligible to request library clearance
                                </div>
                            <?php else: ?>
                                <div class="eligibility-failed">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10"/>
                                        <line x1="12" y1="8" x2="12" y2="12"/>
                                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                                    </svg>
                                    You must resolve all issues before requesting clearance
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <form method="POST" action="" class="clearance-form">
                        <input type="hidden" name="action" value="request_clearance">
                        
                        <div class="form-group">
                            <label for="clearancePurpose">Purpose of Clearance (Optional):</label>
                            <textarea 
                                id="clearancePurpose" 
                                name="clearance_purpose" 
                                class="form-textarea" 
                                rows="3" 
                                placeholder="e.g., For graduation requirements, transfer to another school, employment requirements..."></textarea>
                        </div>
                        
                        <div class="form-checkbox">
                            <input type="checkbox" id="agreeTerms" name="agree_terms" required>
                            <label for="agreeTerms">
                                I confirm that I have returned all borrowed books, paid all fines, and resolved all outstanding library matters. I understand that providing false information may result in disciplinary action.
                            </label>
                        </div>
                        
                        <div class="form-actions">
                            <button type="button" class="btn-secondary" onclick="window.history.back()">
                                Cancel
                            </button>
                            <button type="submit" 
                                    class="btn-primary <?php echo !$can_request_clearance ? 'disabled' : ''; ?>" 
                                    <?php echo !$can_request_clearance ? 'disabled' : ''; ?>>
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                                    <polyline points="14 2 14 8 20 8"/>
                                    <line x1="16" y1="13" x2="8" y2="13"/>
                                    <line x1="16" y1="17" x2="8" y2="17"/>
                                    <polyline points="10 9 9 9 8 9"/>
                                </svg>
                                Submit Clearance Request
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <!-- Clearance History -->
        <div class="history-card card">
            <div class="history-header">
                <h3>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                        <line x1="16" y1="2" x2="16" y2="6"/>
                        <line x1="8" y1="2" x2="8" y2="6"/>
                        <line x1="3" y1="10" x2="21" y2="10"/>
                    </svg>
                    Clearance History
                </h3>
            </div>
            
            <div class="history-body">
                <?php if (empty($clearance_history)): ?>
                    <div class="empty-history">
                        <p class="text-muted">No clearance history found.</p>
                    </div>
                <?php else: ?>
                    <div class="history-table">
                        <table class="clearance-history-table">
                            <thead>
                                <tr>
                                    <th>Request Date</th>
                                    <th>Clearance Date</th>
                                    <th>Status</th>
                                    <th>Certificate</th>
                                    <th>Notes</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($clearance_history as $history): ?>
                                    <?php
                                    $status_class = '';
                                    switch ($history['status']) {
                                        case 'pending': $status_class = 'status-pending'; break;
                                        case 'cleared': $status_class = 'status-cleared'; break;
                                        case 'blocked': $status_class = 'status-blocked'; break;
                                        default: $status_class = 'status-unknown';
                                    }
                                    ?>
                                    <tr>
                                        <td><?php echo date('M d, Y', strtotime($history['created_at'])); ?></td>
                                        <td><?php echo date('M d, Y', strtotime($history['clearance_date'])); ?></td>
                                        <td>
                                            <span class="status-badge <?php echo $status_class; ?>">
                                                <?php echo ucfirst($history['status']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($history['status'] === 'cleared' && !empty($history['certificate_path'])): ?>
                                                <span class="certificate-available">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                                        <polyline points="22 4 12 14.01 9 11.01"/>
                                                    </svg>
                                                    Generated
                                                </span>
                                            <?php elseif ($history['status'] === 'cleared'): ?>
                                                <span class="text-warning">Pending</span>
                                            <?php else: ?>
                                                <span class="text-muted">N/A</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($history['notes']): ?>
                                                <div class="notes-truncate" title="<?php echo htmlspecialchars($history['notes']); ?>">
                                                    <?php echo strlen($history['notes']) > 50 ? substr($history['notes'], 0, 50) . '...' : $history['notes']; ?>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted">No notes</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <button class="btn-view-details" 
                                                    onclick="viewClearanceDetails(<?php echo $history['id']; ?>)">
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <circle cx="12" cy="12" r="10"/>
                                                    <line x1="12" y1="16" x2="12" y2="12"/>
                                                    <line x1="12" y1="8" x2="12.01" y2="8"/>
                                                </svg>
                                                Details
                                            </button>
                                            <?php if ($history['status'] === 'cleared' && !empty($history['certificate_path'])): ?>
                                                <a href="request_clearance.php?download_certificate=1&id=<?php echo $history['id']; ?>" 
                                                   class="btn-view-certificate-sm">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                                        <polyline points="7 10 12 15 17 10"/>
                                                        <line x1="12" y1="15" x2="12" y2="3"/>
                                                    </svg>
                                                    PDF
                                                </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Clearance Details Modal -->
<div id="clearanceDetailsModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="12" y1="16" x2="12" y2="12"/>
                    <line x1="12" y1="8" x2="12.01" y2="8"/>
                </svg>
                Clearance Details
            </h2>
            <button class="modal-close" onclick="closeClearanceDetailsModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div id="clearanceDetailsContent" class="details-content">
                <!-- Details will be loaded here via AJAX -->
                <div class="loading-spinner">
                    <div class="spinner"></div>
                    <p>Loading details...</p>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeClearanceDetailsModal()">Close</button>
        </div>
    </div>
</div>

<script>
// Global variables
let currentCertificateData = null;

// Utility functions
function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

function formatDate(dateString) {
    if (!dateString) return 'N/A';
    try {
        const date = new Date(dateString);
        if (isNaN(date.getTime())) return dateString;
        return date.toLocaleDateString('en-US', {
            year: 'numeric',
            month: 'long',
            day: 'numeric'
        });
    } catch (e) {
        return dateString;
    }
}

function formatDateTime(dateString) {
    if (!dateString) return 'N/A';
    try {
        const date = new Date(dateString);
        if (isNaN(date.getTime())) return dateString;
        return date.toLocaleDateString('en-US', {
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    } catch (e) {
        return dateString;
    }
}

// Check clearance status via AJAX
async function checkClearanceStatus() {
    try {
        const formData = new FormData();
        formData.append('action', 'check_clearance_status');
        
        const response = await fetch('request_clearance.php?ajax=1', {
            method: 'POST',
            body: formData
        });
        
        const result = await response.json();
        
        if (result.success) {
            if (result.has_pending) {
                alert('Your clearance request is still pending review.');
            } else {
                location.reload();
            }
        }
    } catch (error) {
        console.error('Error checking clearance status:', error);
        alert('Failed to check status. Please refresh the page.');
    }
}

// View clearance details
async function viewClearanceDetails(clearanceId) {
    const modal = document.getElementById('clearanceDetailsModal');
    const content = document.getElementById('clearanceDetailsContent');
    
    content.innerHTML = `
        <div class="loading-spinner">
            <div class="spinner"></div>
            <p>Loading details...</p>
        </div>
    `;
    
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    try {
        const formData = new FormData();
        formData.append('action', 'get_clearance_details');
        formData.append('clearance_id', clearanceId);
        
        const response = await fetch('request_clearance.php?ajax=1', {
            method: 'POST',
            body: formData
        });
        
        const result = await response.json();
        
        if (result.success && result.clearance) {
            const clearance = result.clearance;
            let statusClass = '';
            let statusIcon = '';
            let statusText = '';
            
            switch (clearance.status) {
                case 'pending':
                    statusClass = 'status-pending';
                    statusIcon = '⏳';
                    statusText = 'Pending Review';
                    break;
                case 'cleared':
                    statusClass = 'status-cleared';
                    statusIcon = '✅';
                    statusText = 'Cleared';
                    break;
                case 'blocked':
                    statusClass = 'status-blocked';
                    statusIcon = '❌';
                    statusText = 'Blocked';
                    break;
                default:
                    statusClass = 'status-unknown';
                    statusIcon = '❓';
                    statusText = 'Unknown';
            }
            
            content.innerHTML = `
                <div class="clearance-details-full">
                    <div class="details-header">
                        <div class="clearance-status-badge ${statusClass}">
                            <span class="status-icon">${statusIcon}</span>
                            <span class="status-text">${statusText}</span>
                        </div>
                        <div class="clearance-id">Clearance ID: ${clearance.id}</div>
                    </div>
                    
                    <div class="details-grid">
                        <div class="detail-section">
                            <h4>Student Information</h4>
                            <div class="detail-item">
                                <span class="detail-label">Name:</span>
                                <span class="detail-value">${escapeHtml(clearance.name || 'N/A')}</span>
                            </div>
                            <div class="detail-item">
                                <span class="detail-label">Library ID:</span>
                                <span class="detail-value">${escapeHtml(clearance.library_id || 'N/A')}</span>
                            </div>
                            <div class="detail-item">
                                <span class="detail-label">Student ID:</span>
                                <span class="detail-value">${escapeHtml(clearance.username || 'N/A')}</span>
                            </div>
                            <div class="detail-item">
                                <span class="detail-label">Department:</span>
                                <span class="detail-value">${escapeHtml(clearance.department || 'N/A')}</span>
                            </div>
                            <div class="detail-item">
                                <span class="detail-label">Semester:</span>
                                <span class="detail-value">${escapeHtml(clearance.semester || 'N/A')}</span>
                            </div>
                        </div>
                        
                        <div class="detail-section">
                            <h4>Clearance Information</h4>
                            <div class="detail-item">
                                <span class="detail-label">Request Date:</span>
                                <span class="detail-value">${formatDate(clearance.created_at)}</span>
                            </div>
                            <div class="detail-item">
                                <span class="detail-label">Clearance Date:</span>
                                <span class="detail-value">${formatDate(clearance.clearance_date)}</span>
                            </div>
                            <div class="detail-item">
                                <span class="detail-label">Status:</span>
                                <span class="detail-value">
                                    <span class="status-badge ${statusClass}">
                                        ${escapeHtml(clearance.status.toUpperCase())}
                                    </span>
                                </span>
                            </div>
                            ${clearance.certificate_generated_at ? `
                            <div class="detail-item">
                                <span class="detail-label">Certificate Generated:</span>
                                <span class="detail-value">${formatDateTime(clearance.certificate_generated_at)}</span>
                            </div>
                            ` : ''}
                        </div>
                    </div>
                    
                    ${clearance.notes ? `
                    <div class="detail-section full-width">
                        <h4>Notes</h4>
                        <div class="notes-box">
                            ${escapeHtml(clearance.notes)}
                        </div>
                    </div>
                    ` : ''}
                    
                    ${clearance.status === 'cleared' && clearance.certificate_path ? `
                    <div class="detail-section full-width certificate-section">
                        <h4>Certificate</h4>
                        <div class="certificate-info">
                            <div class="certificate-path">
                                <strong>File:</strong> ${escapeHtml(clearance.certificate_path)}
                            </div>
                            <div class="certificate-actions">
                                <a href="request_clearance.php?view_certificate=1&id=${clearance.id}" 
                                   target="_blank" class="btn-primary">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                        <circle cx="12" cy="12" r="3"/>
                                    </svg>
                                    View Certificate
                                </a>
                                <a href="request_clearance.php?download_certificate=1&id=${clearance.id}" 
                                   class="btn-success">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                        <polyline points="7 10 12 15 17 10"/>
                                        <line x1="12" y1="15" x2="12" y2="3"/>
                                    </svg>
                                    Download PDF
                                </a>
                            </div>
                        </div>
                    </div>
                    ` : ''}
                </div>
            `;
        } else {
            content.innerHTML = `
                <div class="error-state">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="12" y1="8" x2="12" y2="12"/>
                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                    </svg>
                    <h4>Unable to Load Details</h4>
                    <p>${result.error || 'An error occurred while loading the details.'}</p>
                </div>
            `;
        }
    } catch (error) {
        console.error('Error loading details:', error);
        content.innerHTML = `
            <div class="error-state">
                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="12" y1="8" x2="12" y2="12"/>
                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
                <h4>Error Loading Details</h4>
                <p>Failed to load clearance details. Please try again.</p>
            </div>
        `;
    }
}

function closeClearanceDetailsModal() {
    const modal = document.getElementById('clearanceDetailsModal');
    modal.style.display = 'none';
    document.body.style.overflow = 'auto';
}

// Event Listeners
document.addEventListener('DOMContentLoaded', () => {
    // Close modals when clicking outside
    const modals = document.querySelectorAll('.modal');
    modals.forEach(modal => {
        window.addEventListener('click', function(event) {
            if (event.target === modal) {
                if (modal.id === 'clearanceDetailsModal') closeClearanceDetailsModal();
            }
        });
    });
    
    // Close with Escape key
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            if (document.getElementById('clearanceDetailsModal').style.display === 'block') {
                closeClearanceDetailsModal();
            }
        }
    });
    
    // Form validation
    const clearanceForm = document.querySelector('.clearance-form');
    if (clearanceForm) {
        clearanceForm.addEventListener('submit', function(e) {
            const agreeCheckbox = document.getElementById('agreeTerms');
            if (!agreeCheckbox.checked) {
                e.preventDefault();
                alert('You must agree to the terms before submitting.');
                agreeCheckbox.focus();
            }
        });
    }
});
</script>


<style>
:root {
    --primary: #4f46e5;
    --primary-dark: #4338ca;
    --primary-light: #eef2ff;
    --secondary: #10b981;
    --secondary-dark: #059669;
    --danger: #ef4444;
    --warning: #f59e0b;
    --success: #10b981;
    --info: #3b82f6;
    
    --gray-50: #f9fafb;
    --gray-100: #f3f4f6;
    --gray-200: #e5e7eb;
    --gray-300: #d1d5db;
    --gray-400: #9ca3af;
    --gray-500: #6b7280;
    --gray-600: #4b5563;
    --gray-700: #374151;
    --gray-800: #1f2937;
    --gray-900: #111827;
    
    --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
    --shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px -1px rgba(0, 0, 0, 0.1);
    --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -2px rgba(0, 0, 0, 0.1);
    --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -4px rgba(0, 0, 0, 0.1);
    --shadow-xl: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
    
    --radius-sm: 0.375rem;
    --radius: 0.5rem;
    --radius-md: 0.75rem;
    --radius-lg: 1rem;
    --radius-xl: 1.5rem;
    
    --transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
}

/* Certificate specific styles */
.certificate-available {
    display: flex;
    align-items: center;
    gap: 4px;
    color: var(--success);
    font-size: 0.875rem;
    font-weight: 500;
}

.certificate-section {
    border-top: 2px solid var(--gray-200);
    padding-top: 20px;
    margin-top: 20px;
}

.certificate-info {
    background: var(--gray-50);
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 16px;
}

.certificate-path {
    margin-bottom: 12px;
    padding: 8px;
    background: white;
    border-radius: var(--radius-sm);
    border: 1px solid var(--gray-300);
    font-size: 0.875rem;
    word-break: break-all;
}

.certificate-actions {
    display: flex;
    gap: 12px;
}

.certificate-actions-small {
    display: flex;
    gap: 8px;
}

.btn-download-certificate {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    background: linear-gradient(135deg, #10b981, #059669);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.btn-download-certificate:hover {
    background: linear-gradient(135deg, #059669, #047857);
    transform: translateY(-1px);
}

/* Update existing styles for better certificate display */
.clearance-info {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 16px;
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 20px;
}

.info-item {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.info-item .certificate-actions-small {
    margin-top: 4px;
}

/* Add these styles to existing CSS */
.certificate-loading {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 100px 20px;
}

.spinner {
    width: 40px;
    height: 40px;
    border: 4px solid var(--gray-200);
    border-top: 4px solid var(--primary);
    border-radius: 50%;
    animation: spin 1s linear infinite;
    margin-bottom: 20px;
}

@keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
}

/* Modal certificate styles */
.details-content .certificate-section {
    margin-top: 24px;
    padding-top: 24px;
}

.details-content .certificate-actions {
    margin-top: 12px;
}

.details-content .certificate-actions a {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    text-decoration: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
}

/* Responsive adjustments */
@media (max-width: 768px) {
    .certificate-actions-small {
        flex-direction: column;
    }
    
    .certificate-actions {
        flex-direction: column;
    }
    
    .details-content .certificate-actions {
        flex-direction: column;
        align-items: stretch;
    }
    
    .details-content .certificate-actions a {
        width: 100%;
        justify-content: center;
    }
}

.page-container {
    max-width: 1400px;
    margin: 0 auto;
    padding: 20px;
}

.page-header {
    margin-bottom: 40px;
}

.header-title-row {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 20px;
    margin-bottom: 16px;
}

.page-title {
    font-size: 2.5rem;
    font-weight: 700;
    color: var(--gray-900);
    margin-bottom: 8px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
}

.page-subtitle {
    font-size: 1.125rem;
    color: var(--gray-600);
    margin-bottom: 0;
}

.header-stats {
    display: flex;
    gap: 16px;
}

.stat-card {
    background: white;
    border-radius: var(--radius-lg);
    padding: 20px;
    min-width: 150px;
    text-align: center;
    box-shadow: var(--shadow-md);
    border: 1px solid var(--gray-200);
}

.stat-value {
    font-size: 2rem;
    font-weight: 700;
    color: var(--primary);
    line-height: 1;
}

.stat-label {
    font-size: 0.875rem;
    color: var(--gray-600);
    margin-top: 4px;
}

.text-danger { color: var(--danger); }
.text-warning { color: var(--warning); }
.text-success { color: var(--success); }
.text-muted { color: var(--gray-500); }

/* Clearance specific styles */
.clearance-container {
    max-width: 1200px;
    margin: 0 auto;
}

.card {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    margin-bottom: 24px;
    overflow: hidden;
}

.status-card {
    background: linear-gradient(135deg, #f0f9ff, white);
    border: 2px solid #bae6fd;
}

.status-header {
    padding: 20px 24px;
    border-bottom: 1px solid #e0f2fe;
    background: linear-gradient(135deg, #e0f2fe, #f0f9ff);
}

.status-header h3 {
    margin: 0;
    font-size: 1.25rem;
    color: #0369a1;
    display: flex;
    align-items: center;
    gap: 10px;
}

.status-body {
    padding: 24px;
}

.clearance-details {
    display: flex;
    flex-direction: column;
    gap: 20px;
}

.clearance-status-badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 8px 16px;
    border-radius: 20px;
    font-weight: 600;
    font-size: 0.875rem;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.status-pending {
    background: #fef3c7;
    color: #92400e;
    border: 2px solid #fde68a;
}

.status-cleared {
    background: #d1fae5;
    color: #065f46;
    border: 2px solid #a7f3d0;
}

.status-blocked {
    background: #fee2e2;
    color: #991b1b;
    border: 2px solid #fecaca;
}

.status-icon {
    font-size: 1.125rem;
}

.clearance-info {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 16px;
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 20px;
}

.info-item {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.info-label {
    font-size: 0.875rem;
    color: var(--gray-600);
    font-weight: 500;
}

.info-value {
    color: var(--gray-800);
    font-size: 0.95rem;
}

.btn-view-certificate {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    background: linear-gradient(135deg, #10b981, #059669);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-view-certificate:hover {
    background: linear-gradient(135deg, #059669, #047857);
    transform: translateY(-1px);
}

.no-clearance {
    text-align: center;
    padding: 40px 20px;
}

.no-clearance svg {
    margin-bottom: 20px;
    color: var(--gray-300);
}

.no-clearance p {
    margin: 0 0 10px 0;
    color: var(--gray-700);
}

.no-clearance .text-muted {
    color: var(--gray-500);
    font-size: 0.95rem;
}

/* Checking Card */
.checking-card {
    background: linear-gradient(135deg, #f8fafc, white);
}

.checking-header {
    padding: 20px 24px;
    border-bottom: 1px solid var(--gray-200);
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: linear-gradient(135deg, var(--gray-50), white);
}

.checking-header h3 {
    margin: 0;
    font-size: 1.25rem;
    color: var(--gray-800);
    display: flex;
    align-items: center;
    gap: 10px;
}

.checking-status {
    padding: 6px 12px;
    border-radius: 20px;
    font-weight: 600;
    font-size: 0.875rem;
}

.status-passed {
    background: #d1fae5;
    color: #065f46;
    border: 1px solid #a7f3d0;
}

.status-failed {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
}

.checking-body {
    padding: 24px;
}

.check-item {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    margin-bottom: 16px;
    overflow: hidden;
}

.check-item:last-child {
    margin-bottom: 0;
}

.check-passed {
    border-left: 4px solid #10b981;
}

.check-failed {
    border-left: 4px solid #ef4444;
}

.check-header {
    padding: 16px 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: var(--gray-50);
}

.check-title {
    display: flex;
    align-items: center;
    gap: 10px;
    font-weight: 600;
    color: var(--gray-800);
}

.check-icon {
    font-size: 1.125rem;
}

.check-count {
    font-size: 0.875rem;
    color: var(--gray-600);
    font-weight: 500;
}

.check-details {
    padding: 20px;
    border-top: 1px solid var(--gray-200);
}

.check-warning {
    display: flex;
    align-items: center;
    gap: 8px;
    color: #92400e;
    background: #fef3c7;
    padding: 12px 16px;
    border-radius: var(--radius);
    margin-bottom: 16px;
    border: 1px solid #fde68a;
}

.books-list, .reports-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.book-item, .report-item {
    padding: 10px;
    background: var(--gray-50);
    border-radius: var(--radius-sm);
    border: 1px solid var(--gray-200);
}

.fines-breakdown {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 12px;
    margin-bottom: 16px;
}

.fine-item {
    display: flex;
    justify-content: space-between;
    padding: 8px 0;
    border-bottom: 1px solid var(--gray-200);
}

.fine-item:last-child {
    border-bottom: none;
}

.total-fine {
    font-weight: 600;
    margin-top: 8px;
    padding-top: 12px;
    border-top: 2px solid var(--gray-300);
}

.detailed-fees-list {
    margin-top: 24px;
    border-top: 1px solid var(--gray-200);
    padding-top: 16px;
}

.detailed-fees-list h5 {
    margin: 0 0 12px 0;
    color: var(--gray-700);
    font-size: 1rem;
}

.fees-table {
    display: flex;
    flex-direction: column;
    gap: 8px;
    max-height: 200px;
    overflow-y: auto;
}

.fee-item {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 10px;
    background: var(--gray-50);
    border-radius: var(--radius-sm);
    border: 1px solid var(--gray-200);
}

.fee-description {
    flex: 2;
    font-weight: 500;
    color: var(--gray-700);
}

.fee-title {
    flex: 1;
    color: var(--gray-600);
    font-size: 0.9rem;
}

.fee-amount {
    flex: 1;
    text-align: right;
    color: var(--danger);
    font-weight: 600;
}

/* Request Card */
.request-card {
    background: linear-gradient(135deg, #f0fdf4, white);
    border: 2px solid #bbf7d0;
}

.request-header {
    padding: 20px 24px;
    border-bottom: 1px solid #bbf7d0;
    background: linear-gradient(135deg, #dcfce7, #f0fdf4);
}

.request-header h3 {
    margin: 0;
    font-size: 1.25rem;
    color: #065f46;
    display: flex;
    align-items: center;
    gap: 10px;
}

.request-body {
    padding: 24px;
}

.pending-request, .cleared-status, .blocked-status {
    text-align: center;
    padding: 40px 20px;
}

.pending-icon, .cleared-icon, .blocked-icon {
    margin-bottom: 24px;
}

.pending-icon svg {
    color: #f59e0b;
}

.cleared-icon svg {
    color: #10b981;
}

.blocked-icon svg {
    color: #ef4444;
}

.pending-request h4, .cleared-status h4, .blocked-status h4 {
    margin: 0 0 12px 0;
    color: var(--gray-800);
    font-size: 1.5rem;
}

.pending-request p, .cleared-status p, .blocked-status p {
    margin: 0 0 16px 0;
    color: var(--gray-600);
    max-width: 500px;
    margin-left: auto;
    margin-right: auto;
    line-height: 1.6;
}

.certificate-actions {
    display: flex;
    gap: 12px;
    justify-content: center;
    margin-top: 24px;
}

.blocked-reason {
    background: #fef2f2;
    border: 1px solid #fecaca;
    border-radius: var(--radius);
    padding: 16px;
    margin: 20px auto;
    max-width: 500px;
    text-align: left;
}

.request-instructions {
    margin-bottom: 32px;
}

.request-instructions h4 {
    margin: 0 0 16px 0;
    color: var(--gray-800);
    font-size: 1.125rem;
}

.instructions-list {
    list-style: none;
    padding: 0;
    margin: 0 0 24px 0;
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.instructions-list li {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    color: var(--gray-700);
}

.instructions-list svg {
    flex-shrink: 0;
    margin-top: 2px;
    color: #3b82f6;
}

.eligibility-status {
    padding: 20px;
    border-radius: var(--radius);
    margin: 24px 0;
}

.eligibility-passed {
    display: flex;
    align-items: center;
    gap: 12px;
    color: #065f46;
    background: #d1fae5;
    padding: 16px;
    border-radius: var(--radius);
    border: 2px solid #a7f3d0;
    font-weight: 600;
}

.eligibility-failed {
    display: flex;
    align-items: center;
    gap: 12px;
    color: #991b1b;
    background: #fee2e2;
    padding: 16px;
    border-radius: var(--radius);
    border: 2px solid #fecaca;
    font-weight: 600;
}

.clearance-form {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 24px;
}

.form-group {
    margin-bottom: 20px;
}

.form-group label {
    display: block;
    margin-bottom: 8px;
    font-weight: 500;
    color: var(--gray-700);
    font-size: 0.95rem;
}

.form-textarea {
    width: 100%;
    padding: 12px 16px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    background: white;
    color: var(--gray-800);
    font-size: 1rem;
    font-family: inherit;
    resize: vertical;
    min-height: 100px;
    transition: var(--transition);
}

.form-textarea:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.form-checkbox {
    display: flex;
    gap: 12px;
    margin: 24px 0;
    align-items: flex-start;
}

.form-checkbox input[type="checkbox"] {
    margin-top: 4px;
}

.form-checkbox label {
    color: var(--gray-700);
    font-size: 0.95rem;
    line-height: 1.5;
}

.form-actions {
    display: flex;
    gap: 12px;
    justify-content: flex-end;
    padding-top: 24px;
    border-top: 1px solid var(--gray-200);
}

.btn-primary {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 12px 24px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 1rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-primary:hover:not(:disabled) {
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

.btn-primary:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

.btn-secondary {
    padding: 12px 24px;
    background: var(--gray-200);
    color: var(--gray-700);
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 1rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-secondary:hover {
    background: var(--gray-300);
}

.btn-success {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 12px 24px;
    background: linear-gradient(135deg, #10b981, #059669);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 1rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-success:hover {
    background: linear-gradient(135deg, #059669, #047857);
    transform: translateY(-2px);
}

/* History Card */
.history-card {
    background: linear-gradient(135deg, #fafaf9, white);
}

.history-header {
    padding: 20px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, #f5f5f4, #fafaf9);
}

.history-header h3 {
    margin: 0;
    font-size: 1.25rem;
    color: var(--gray-800);
    display: flex;
    align-items: center;
    gap: 10px;
}

.history-body {
    padding: 24px;
}

.empty-history {
    text-align: center;
    padding: 40px 20px;
    color: var(--gray-500);
}

.history-table {
    overflow-x: auto;
}

.clearance-history-table {
    width: 100%;
    border-collapse: collapse;
}

.clearance-history-table thead {
    background: var(--gray-50);
}

.clearance-history-table th {
    padding: 12px 16px;
    text-align: left;
    font-weight: 600;
    color: var(--gray-700);
    border-bottom: 2px solid var(--gray-200);
    font-size: 0.875rem;
    white-space: nowrap;
}

.clearance-history-table td {
    padding: 12px 16px;
    border-bottom: 1px solid var(--gray-200);
    vertical-align: middle;
    font-size: 0.875rem;
}

.clearance-history-table tbody tr:hover {
    background: var(--gray-50);
}

.notes-truncate {
    max-width: 200px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.status-badge {
    display: inline-block;
    padding: 4px 12px;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.status-pending {
    background: #fef3c7;
    color: #92400e;
}

.status-cleared {
    background: #d1fae5;
    color: #065f46;
}

.status-blocked {
    background: #fee2e2;
    color: #991b1b;
}

.status-unknown {
    background: #f3f4f6;
    color: #6b7280;
}

.btn-view-details {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 6px 12px;
    background: var(--gray-200);
    color: var(--gray-700);
    border: none;
    border-radius: var(--radius-sm);
    font-size: 0.75rem;
    font-weight: 500;
    cursor: pointer;
    transition: var(--transition);
}

.btn-view-details:hover {
    background: var(--gray-300);
}

.btn-view-certificate-sm {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 6px 12px;
    background: #10b981;
    color: white;
    border: none;
    border-radius: var(--radius-sm);
    font-size: 0.75rem;
    font-weight: 500;
    cursor: pointer;
    text-decoration: none;
    transition: var(--transition);
    margin-left: 8px;
}

.btn-view-certificate-sm:hover {
    background: #059669;
    transform: translateY(-1px);
}

/* Modal Styles */
.modal {
    display: none;
    position: fixed;
    z-index: 1000;
    left: 0;
    top: 0;
    width: 100%;
    height: 100%;
    background-color: rgba(0, 0, 0, 0.5);
    animation: fadeIn 0.3s ease;
}

@keyframes fadeIn {
    from { opacity: 0; }
    to { opacity: 1; }
}

.modal-content {
    position: relative;
    background-color: white;
    margin: 5% auto;
    padding: 0;
    width: 90%;
    max-width: 500px;
    border-radius: var(--radius-xl);
    box-shadow: var(--shadow-xl);
    animation: slideIn 0.3s ease;
    max-height: 90vh;
    display: flex;
    flex-direction: column;
}

@keyframes slideIn {
    from {
        transform: translateY(-50px);
        opacity: 0;
    }
    to {
        transform: translateY(0);
        opacity: 1;
    }
}

.modal-header {
    padding: 24px 32px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: white;
    border-radius: var(--radius-xl) var(--radius-xl) 0 0;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.modal-title {
    margin: 0;
    font-size: 1.5rem;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 12px;
}

.modal-close {
    background: none;
    border: none;
    color: white;
    font-size: 2rem;
    cursor: pointer;
    padding: 0;
    width: 40px;
    height: 40px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    transition: var(--transition);
}

.modal-close:hover {
    background: rgba(255, 255, 255, 0.1);
}

.modal-body {
    padding: 32px;
    overflow-y: auto;
    flex: 1;
}

.modal-footer {
    padding: 24px 32px;
    border-top: 1px solid var(--gray-200);
    display: flex;
    justify-content: flex-end;
    gap: 12px;
}

.certificate-modal .modal-content {
    max-width: 800px;
}

.certificate-actions {
    display: flex;
    gap: 12px;
    justify-content: flex-end;
}

/* Certificate Content */
.certificate-content {
    min-height: 400px;
    background: white;
}

.certificate-loading {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 100px 20px;
}

.spinner {
    width: 40px;
    height: 40px;
    border: 4px solid var(--gray-200);
    border-top: 4px solid var(--primary);
    border-radius: 50%;
    animation: spin 1s linear infinite;
    margin-bottom: 20px;
}

@keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
}

.certificate-template {
    background: white;
    border: 3px solid #000;
    padding: 40px;
    position: relative;
}

.certificate-header {
    text-align: center;
    border-bottom: 2px solid #000;
    padding-bottom: 20px;
    margin-bottom: 30px;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 20px;
}

.library-logo {
    color: #1e40af;
}

.library-title h2 {
    margin: 10px 0 5px 0;
    font-size: 28px;
    color: #1e40af;
}

.library-title p {
    margin: 0;
    font-size: 18px;
    color: #666;
    font-weight: 500;
}

.certificate-body {
    text-align: center;
}

.certificate-number {
    margin-bottom: 30px;
    font-size: 1rem;
    color: #666;
}

.student-name h3 {
    font-size: 32px;
    margin: 20px 0;
    color: #1e40af;
    padding: 10px 0;
    border-top: 2px solid #1e40af;
    border-bottom: 2px solid #1e40af;
}

.clearance-date h4 {
    font-size: 24px;
    margin: 20px 0;
    color: #059669;
    padding: 8px 16px;
    background: #f0fdf4;
    border-radius: var(--radius);
    display: inline-block;
}

.certificate-verification {
    text-align: left;
    max-width: 600px;
    margin: 30px auto;
    padding: 20px;
    background: #f8fafc;
    border-radius: var(--radius);
    border: 1px solid var(--gray-200);
}

.certificate-verification ul {
    margin: 10px 0 0 20px;
    padding: 0;
}

.certificate-verification li {
    margin-bottom: 8px;
    color: var(--gray-700);
}

.certificate-footer {
    margin-top: 60px;
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
}

.signature-section {
    text-align: center;
}

.signature-line {
    width: 200px;
    border-bottom: 2px solid #000;
    margin: 40px auto 10px;
}

.signature-name {
    font-weight: bold;
    font-size: 16px;
}

.signature-title {
    font-size: 14px;
    color: #666;
}

.issue-date p {
    margin: 0;
    color: var(--gray-600);
    font-size: 0.95rem;
}

.certificate-seal {
    position: absolute;
    top: 20px;
    right: 20px;
}

.seal-circle {
    width: 100px;
    height: 100px;
    border: 3px solid #dc2626;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    transform: rotate(15deg);
}

.seal-circle span {
    font-weight: bold;
    color: #dc2626;
    font-size: 14px;
    text-transform: uppercase;
    letter-spacing: 1px;
}

/* Alerts */
.alert {
    padding: 16px;
    border-radius: var(--radius);
    margin-bottom: 20px;
    display: flex;
    align-items: flex-start;
    gap: 12px;
}

.alert-error {
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: #991b1b;
}

.alert-success {
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    color: #166534;
}

/* Responsive Design */
@media (max-width: 768px) {
    .header-title-row {
        flex-direction: column;
        gap: 16px;
    }
    
    .header-stats {
        justify-content: center;
    }
    
    .stat-card {
        min-width: 100px;
    }
    
    .check-header {
        flex-direction: column;
        align-items: flex-start;
        gap: 8px;
    }
    
    .check-count {
        align-self: flex-start;
    }
    
    .fines-breakdown {
        grid-template-columns: 1fr;
    }
    
    .clearance-info {
        grid-template-columns: 1fr;
    }
    
    .certificate-actions {
        flex-direction: column;
    }
    
    .certificate-footer {
        flex-direction: column;
        gap: 30px;
        align-items: center;
    }
    
    .form-actions {
        flex-direction: column;
    }
    
    .form-actions .btn-primary,
    .form-actions .btn-secondary {
        width: 100%;
    }
    
    .certificate-modal .modal-content {
        width: 95%;
        margin: 20px auto;
    }
    
    .certificate-template {
        padding: 20px;
    }
    
    .student-name h3 {
        font-size: 24px;
    }
    
    .clearance-date h4 {
        font-size: 20px;
    }
    
    .seal-circle {
        width: 70px;
        height: 70px;
    }
    
    .fee-item {
        flex-direction: column;
        align-items: flex-start;
        gap: 4px;
    }
    
    .fee-amount {
        align-self: flex-end;
    }
}
</style>

<?php include __DIR__ . '/_footer.php'; ?>