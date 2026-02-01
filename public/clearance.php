<?php
// clearance.php - Library Clearance Management System
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_login();

$pdo = DB::conn();

// Generate CSRF token
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$csrf_token = $_SESSION['csrf_token'] ?? '';
if (empty($csrf_token)) {
    $csrf_token = bin2hex(random_bytes(32));
    $_SESSION['csrf_token'] = $csrf_token;
}

// Process actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    $clearanceId = isset($_POST['clearance_id']) ? (int)$_POST['clearance_id'] : 0;
    $patronId = isset($_POST['patron_id']) ? (int)$_POST['patron_id'] : 0;
    
    // Verify CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $csrf_token) {
        error_log("CSRF token mismatch: " . ($_POST['csrf_token'] ?? 'empty') . " vs " . $csrf_token);
        echo json_encode(['success' => false, 'message' => 'CSRF token validation failed']);
        exit;
    }
    
    switch ($action) {
        case 'review':
            try {
                $sql = "SELECT 
                            c.id AS clearance_id,
                            c.clearance_date,
                            c.status,
                            c.notes,
                            c.created_at,
                            p.id AS patron_id,
                            p.name AS patron_name,
                            p.library_id,
                            p.email,
                            p.phone,
                            p.department,
                            p.semester,
                            u.username,
                            u.role,
                            -- Check for borrowed books
                            (SELECT COUNT(*) FROM borrow_logs bl 
                             WHERE bl.patron_id = p.id 
                             AND bl.status IN ('borrowed', 'overdue')) as borrowed_count,
                            -- Check for overdue books
                            (SELECT COUNT(*) FROM borrow_logs bl 
                             WHERE bl.patron_id = p.id 
                             AND bl.status = 'overdue') as overdue_count,
                            -- Check for unpaid fines
                            (SELECT COALESCE(SUM(total_amount), 0) FROM receipts r 
                             WHERE r.patron_id = p.id 
                             AND r.status = 'pending') as unpaid_fines,
                            -- Check for lost/damaged books
                            (SELECT COUNT(*) FROM lost_damaged_reports ldr 
                             WHERE ldr.patron_id = p.id 
                             AND ldr.status = 'pending') as pending_reports,
                            -- Check for extension requests
                            (SELECT COUNT(*) FROM extension_requests er 
                             WHERE er.patron_id = p.id 
                             AND er.status = 'pending') as pending_extensions
                        FROM clearances c
                        JOIN patrons p ON c.patron_id = p.id
                        LEFT JOIN users u ON u.patron_id = p.id
                        WHERE c.id = ?";
                
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$clearanceId]);
                $studentDetails = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($studentDetails) {
                    header('Content-Type: application/json');
                    echo json_encode([
                        'success' => true,
                        'data' => $studentDetails
                    ]);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Clearance not found']);
                }
            } catch (PDOException $e) {
                error_log("Review error: " . $e->getMessage());
                echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
            }
            exit;
            
        case 'approve':
            try {
                // First check if clearance exists
                $checkSql = "SELECT c.*, p.library_id, p.name FROM clearances c 
                            JOIN patrons p ON c.patron_id = p.id 
                            WHERE c.id = ?";
                $checkStmt = $pdo->prepare($checkSql);
                $checkStmt->execute([$clearanceId]);
                $clearanceData = $checkStmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$clearanceData) {
                    echo json_encode(['success' => false, 'message' => 'Clearance not found in database']);
                    exit;
                }
                
                // Update clearance status
                $sql = "UPDATE clearances 
                        SET status = 'cleared', 
                            clearance_date = CURDATE(),
                            notes = CONCAT(IFNULL(notes, ''), ?)
                        WHERE id = ?";
                $notes = $_POST['notes'] ?? 'Clearance approved';
                $notesText = " | Approved on " . date('Y-m-d H:i:s') . ": " . $notes;
                $stmt = $pdo->prepare($sql);
                $result = $stmt->execute([$notesText, $clearanceId]);
                
                if (!$result || $stmt->rowCount() === 0) {
                    echo json_encode(['success' => false, 'message' => 'Failed to update clearance status']);
                    exit;
                }
                
                // Log the action
                $auditSql = "INSERT INTO audit_logs (user_id, action, entity, entity_id, details) 
                             VALUES (?, ?, ?, ?, ?)";
                $auditStmt = $pdo->prepare($auditSql);
                $auditStmt->execute([
                    $_SESSION['user_id'] ?? NULL,
                    'approve',
                    'clearances',
                    $clearanceId,
                    'Clearance approved by admin'
                ]);
                
                // Generate clearance certificate
                require_once __DIR__ . '/../vendor/setasign/fpdf/fpdf.php';
                
                class ClearancePDF extends FPDF {
                    function Header() {
                        $this->SetFont('Arial', 'B', 16);
                        $this->Cell(0, 10, 'LIBRARY CLEARANCE CERTIFICATE', 0, 1, 'C');
                        $this->SetFont('Arial', '', 12);
                        $this->Cell(0, 10, 'OFFICE OF THE UNIVERSITY LIBRARIAN', 0, 1, 'C');
                        $this->Ln(10);
                    }
                    
                    function Footer() {
                        $this->SetY(-15);
                        $this->SetFont('Arial', 'I', 8);
                        $this->Cell(0, 10, 'Page ' . $this->PageNo() . '/{nb}', 0, 0, 'C');
                    }
                }
                
                // Get updated student information
                $studentSql = "SELECT p.*, u.username, c.clearance_date, c.created_at 
                              FROM patrons p 
                              JOIN clearances c ON p.id = c.patron_id 
                              LEFT JOIN users u ON u.patron_id = p.id 
                              WHERE c.id = ?";
                $studentStmt = $pdo->prepare($studentSql);
                $studentStmt->execute([$clearanceId]);
                $student = $studentStmt->fetch(PDO::FETCH_ASSOC);
                
                if ($student) {
                    // Create PDF
                    $pdf = new ClearancePDF();
                    $pdf->AliasNbPages();
                    $pdf->AddPage();
                    
                    // Certificate number
                    $pdf->SetFont('Arial', 'B', 12);
                    $pdf->Cell(0, 10, 'CERTIFICATE NO: CLR-' . strtoupper(date('Ymd')) . '-' . $clearanceId, 0, 1, 'R');
                    $pdf->Ln(10);
                    
                    // Certificate content
                    $pdf->SetFont('Arial', '', 12);
                    $pdf->MultiCell(0, 8, 'This is to certify that:', 0, 'L');
                    $pdf->Ln(5);
                    
                    // Student information
                    $pdf->SetFont('Arial', 'B', 12);
                    $pdf->Cell(40, 10, 'STUDENT NAME:', 0, 0);
                    $pdf->SetFont('Arial', '', 12);
                    $pdf->Cell(0, 10, $student['name'], 0, 1);
                    
                    $pdf->SetFont('Arial', 'B', 12);
                    $pdf->Cell(40, 10, 'LIBRARY ID:', 0, 0);
                    $pdf->SetFont('Arial', '', 12);
                    $pdf->Cell(0, 10, $student['library_id'], 0, 1);
                    
                    $pdf->SetFont('Arial', 'B', 12);
                    $pdf->Cell(40, 10, 'DEPARTMENT:', 0, 0);
                    $pdf->SetFont('Arial', '', 12);
                    $pdf->Cell(0, 10, $student['department'] ?? 'N/A', 0, 1);
                    
                    $pdf->Ln(15);
                    
                    // Clearance statement
                    $statement = "has been granted CLEARANCE from the BestLink College Of The Philippines. All library obligations have been settled as of " . date('F d, Y') . ".";
                    $pdf->MultiCell(0, 8, $statement, 0, 'L');
                    $pdf->Ln(15);
                    
                    // Signatures section
                    $pdf->SetFont('Arial', 'B', 12);
                    $pdf->Cell(0, 10, 'AUTHORIZED SIGNATURES:', 0, 1, 'C');
                    $pdf->Ln(10);
                    
                    $pdf->SetFont('Arial', '', 11);
                    $pdf->Cell(95, 10, '______________________________', 0, 0, 'C');
                    $pdf->Cell(95, 10, '______________________________', 0, 1, 'C');
                    
                    $pdf->SetFont('Arial', 'B', 11);
                    $pdf->Cell(95, 10, 'Head Librarian', 0, 0, 'C');
                    $pdf->Cell(95, 10, 'Library Administrator', 0, 1, 'C');
                    
                    $pdf->Ln(15);
                    
                    // Issue date
                    $pdf->SetFont('Arial', '', 11);
                    $pdf->Cell(0, 10, 'Date Issued: ' . date('F d, Y'), 0, 1, 'L');
                    
                    // Save PDF to server
                    $filename = 'clearance_certificate_' . $student['library_id'] . '_' . date('Ymd_His') . '.pdf';
                    $directory = __DIR__ . '/../clearance_certificates/';
                    $filepath = $directory . $filename;
                    
                    // Ensure directory exists
                    if (!is_dir($directory)) {
                        mkdir($directory, 0777, true);
                    }
                    
                    // Save PDF
                    $pdfSaved = $pdf->Output('F', $filepath);
                    
                    if ($pdfSaved === false) {
                        throw new Exception('Failed to save PDF file');
                    }
                    
                    // Update clearance with certificate path
                    $updateCertSql = "UPDATE clearances SET certificate_path = ?, certificate_generated_at = NOW() WHERE id = ?";
                    $updateStmt = $pdo->prepare($updateCertSql);
                    $updateStmt->execute(['clearance_certificates/' . $filename, $clearanceId]);
                    
                    echo json_encode([
                        'success' => true, 
                        'message' => 'Clearance approved and certificate generated',
                        'certificate_url' => '/../clearance_certificates/' . $filename
                    ]);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Student not found after approval']);
                }
            } catch (PDOException $e) {
                error_log("Approve error: " . $e->getMessage());
                echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
            } catch (Exception $e) {
                error_log("PDF generation error: " . $e->getMessage());
                echo json_encode(['success' => false, 'message' => 'PDF generation error: ' . $e->getMessage()]);
            }
            exit;
            
        case 'reject':
            $reason = $_POST['reason'] ?? 'Clearance request rejected';
            
            try {
                // Update clearance status
                $sql = "UPDATE clearances 
                        SET status = 'blocked', 
                            notes = CONCAT(IFNULL(notes, ''), ?)
                        WHERE id = ?";
                $notesText = " | Rejected on " . date('Y-m-d H:i:s') . ": " . $reason;
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$notesText, $clearanceId]);
                
                // Log the action
                $auditSql = "INSERT INTO audit_logs (user_id, action, entity, entity_id, details) 
                             VALUES (?, ?, ?, ?, ?)";
                $auditStmt = $pdo->prepare($auditSql);
                $auditStmt->execute([
                    $_SESSION['user_id'] ?? NULL,
                    'reject',
                    'clearances',
                    $clearanceId,
                    'Clearance rejected: ' . $reason
                ]);
                
                echo json_encode(['success' => true, 'message' => 'Clearance rejected']);
            } catch (PDOException $e) {
                error_log("Reject error: " . $e->getMessage());
                echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
            }
            exit;
    }
}

// Process filters
$allowedStatuses = ['pending', 'cleared', 'blocked', 'all'];
$currentFilter = isset($_GET['status']) && in_array(strtolower($_GET['status']), $allowedStatuses, true) 
    ? strtolower($_GET['status']) 
    : 'pending';

$searchTerm = isset($_GET['search']) ? trim($_GET['search']) : '';
$dateFrom = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
$dateTo = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';

// Pagination settings
$itemsPerPage = 10;
$currentPage = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($currentPage - 1) * $itemsPerPage;

// Build WHERE clause
$whereConditions = [];
$params = [];

if ($currentFilter !== 'all') {
    $whereConditions[] = 'c.status = ?';
    $params[] = $currentFilter;
}

if (!empty($searchTerm)) {
    $whereConditions[] = '(p.name LIKE ? OR p.library_id LIKE ? OR p.email LIKE ? OR p.department LIKE ?)';
    $searchPattern = '%' . $searchTerm . '%';
    for ($i = 0; $i < 4; $i++) {
        $params[] = $searchPattern;
    }
}

if (!empty($dateFrom) && !empty($dateTo)) {
    $whereConditions[] = 'DATE(c.created_at) BETWEEN ? AND ?';
    $params[] = $dateFrom;
    $params[] = $dateTo;
} elseif (!empty($dateFrom)) {
    $whereConditions[] = 'DATE(c.created_at) >= ?';
    $params[] = $dateFrom;
} elseif (!empty($dateTo)) {
    $whereConditions[] = 'DATE(c.created_at) <= ?';
    $params[] = $dateTo;
}

$whereClause = !empty($whereConditions) ? 'WHERE ' . implode(' AND ', $whereConditions) : '';

// Get counts for filter badges
$countSql = "SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN c.status = 'pending' THEN 1 ELSE 0 END) as pending,
    SUM(CASE WHEN c.status = 'cleared' THEN 1 ELSE 0 END) as cleared,
    SUM(CASE WHEN c.status = 'blocked' THEN 1 ELSE 0 END) as blocked
    FROM clearances c
    JOIN patrons p ON c.patron_id = p.id
    $whereClause";
    
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$counts = $countStmt->fetch(PDO::FETCH_ASSOC);

// Fetch clearance requests
try {
    $totalSql = "SELECT COUNT(*) as total FROM clearances c
                JOIN patrons p ON c.patron_id = p.id
                $whereClause";
    
    $totalStmt = $pdo->prepare($totalSql);
    $totalStmt->execute($params);
    $totalResult = $totalStmt->fetch(PDO::FETCH_ASSOC);
    $totalItems = $totalResult['total'] ?? 0;
    $totalPages = ceil($totalItems / $itemsPerPage);
    
    if ($currentPage > $totalPages && $totalPages > 0) {
        $currentPage = $totalPages;
        $offset = ($currentPage - 1) * $itemsPerPage;
    }
    
    $sql = "SELECT 
            c.id as clearance_id,
            c.clearance_date,
            c.status,
            c.notes,
            c.certificate_path,
            c.certificate_generated_at,
            c.created_at,
            p.id as patron_id,
            p.name as patron_name,
            p.library_id,
            p.email,
            p.phone,
            p.department,
            p.semester,
            u.username,
            u.role,
            -- Check various clearance criteria
            (SELECT COUNT(*) FROM borrow_logs bl 
             WHERE bl.patron_id = p.id 
             AND bl.status IN ('borrowed', 'overdue')) as borrowed_books,
            (SELECT COUNT(*) FROM borrow_logs bl 
             WHERE bl.patron_id = p.id 
             AND bl.status = 'overdue') as overdue_books,
            (SELECT COALESCE(SUM(total_amount), 0) FROM receipts r 
             WHERE r.patron_id = p.id 
             AND r.status = 'pending') as unpaid_fines,
            (SELECT COUNT(*) FROM lost_damaged_reports ldr 
             WHERE ldr.patron_id = p.id 
             AND ldr.status = 'pending') as pending_reports
        FROM clearances c
        JOIN patrons p ON c.patron_id = p.id
        LEFT JOIN users u ON u.patron_id = p.id
        $whereClause
        ORDER BY 
            CASE 
                WHEN c.status = 'pending' THEN 1
                WHEN c.status = 'blocked' THEN 2
                ELSE 3
            END,
            c.created_at DESC
        LIMIT $itemsPerPage OFFSET $offset";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $clearances = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $ex) {
    die("Database error: " . $ex->getMessage());
}

include __DIR__ . '/_header.php';
?>

<div class="page-container">
    <div class="page-header">
        <div class="header-content">
            <div class="header-title-row">
                <div>
                    <h1 class="page-title">Library Clearance Management</h1>
                    <p class="page-subtitle">Review and process student library clearance requests</p>
                </div>
                <div class="header-actions">
                    <button class="btn-refresh" onclick="window.location.reload()">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M23 4v6h-6"/>
                            <path d="M1 20v-6h6"/>
                            <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>
                        </svg>
                        Refresh
                    </button>
                </div>
            </div>
        </div>
    </div>

    <div class="clearance-container">
        <!-- Filters Card -->
        <div class="filters-section card">
            <div class="filters-header">
                <h3>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>
                    </svg>
                    Filters & Search
                </h3>
                <button class="btn-clear-filters" onclick="clearFilters()">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M18 6 6 18"/>
                        <path d="m6 6 12 12"/>
                    </svg>
                    Clear All
                </button>
            </div>
            
            <form id="filterForm" method="GET" class="filters-grid compact-grid">
                <!-- Search Input -->
                <div class="filter-group">
                    <label for="searchInput" class="filter-label">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="11" cy="11" r="8"/>
                            <path d="m21 21-4.35-4.35"/>
                        </svg>
                        Search
                    </label>
                    <input type="text" 
                           id="searchInput" 
                           name="search" 
                           placeholder="Search students, ID, department..." 
                           value="<?php echo htmlspecialchars($searchTerm); ?>"
                           class="search-input">
                </div>
                
                <!-- Status Filter -->
                <div class="filter-group">
                    <label for="statusFilter" class="filter-label">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                            <polyline points="22 4 12 14.01 9 11.01"/>
                        </svg>
                        Status
                    </label>
                    <select id="statusFilter" name="status" class="form-select">
                        <option value="pending" <?php echo $currentFilter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="cleared" <?php echo $currentFilter === 'cleared' ? 'selected' : ''; ?>>Cleared</option>
                        <option value="blocked" <?php echo $currentFilter === 'blocked' ? 'selected' : ''; ?>>Blocked</option>
                        <option value="all" <?php echo $currentFilter === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                    </select>
                </div>
                
                <!-- Date Range -->
                <div class="filter-group">
                    <label class="filter-label">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                            <line x1="16" y1="2" x2="16" y2="6"/>
                            <line x1="8" y1="2" x2="8" y2="6"/>
                            <line x1="3" y1="10" x2="21" y2="10"/>
                        </svg>
                        Date Range
                    </label>
                    <div class="date-range-group compact">
                        <input type="date" 
                               id="dateFrom" 
                               name="date_from" 
                               value="<?php echo htmlspecialchars($dateFrom); ?>"
                               class="form-input date-input"
                               placeholder="From">
                        <span class="date-separator">to</span>
                        <input type="date" 
                               id="dateTo" 
                               name="date_to" 
                               value="<?php echo htmlspecialchars($dateTo); ?>"
                               class="form-input date-input"
                               placeholder="To">
                    </div>
                </div>
                
                <!-- Quick Stats -->
                <div class="filter-group">
                    <label class="filter-label">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 20h9"/>
                            <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                        </svg>
                        Quick Stats
                    </label>
                    <div class="stats-badges compact">
                        <a href="?status=pending" class="stat-badge pending <?php echo $currentFilter === 'pending' ? 'active' : ''; ?>" title="Pending">
                            <span class="stat-count"><?php echo $counts['pending'] ?? 0; ?></span>
                        </a>
                        <a href="?status=cleared" class="stat-badge approved <?php echo $currentFilter === 'cleared' ? 'active' : ''; ?>" title="Cleared">
                            <span class="stat-count"><?php echo $counts['cleared'] ?? 0; ?></span>
                        </a>
                        <a href="?status=blocked" class="stat-badge declined <?php echo $currentFilter === 'blocked' ? 'active' : ''; ?>" title="Blocked">
                            <span class="stat-count"><?php echo $counts['blocked'] ?? 0; ?></span>
                        </a>
                    </div>
                </div>
                
                <!-- Apply Button -->
                <div class="filter-group filter-actions">
                    <button type="submit" class="btn-apply-filters">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="11" cy="11" r="8"/>
                            <path d="m21 21-4.35-4.35"/>
                        </svg>
                        Apply Filters
                    </button>
                </div>
            </form>
        </div>

        <!-- Results Card -->
        <div class="results-section card">
            <div class="results-header">
                <h3>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                        <polyline points="17 21 17 13 7 13 7 21"/>
                        <polyline points="7 3 7 8 15 8"/>
                    </svg>
                    Clearance Requests
                    <span class="results-count"><?php echo $totalItems ?? 0; ?> total • Page <?php echo $currentPage; ?> of <?php echo max(1, $totalPages); ?></span>
                </h3>
                <div class="results-actions">
                    <button class="btn-export" onclick="exportToCSV()">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                            <polyline points="7 10 12 15 17 10"/>
                            <line x1="12" y1="15" x2="12" y2="3"/>
                        </svg>
                        Export CSV
                    </button>
                </div>
            </div>

            <?php if (empty($clearances)): ?>
                <div class="empty-state">
                    <div class="empty-icon">
                        <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                            <polyline points="17 21 17 13 7 13 7 21"/>
                            <polyline points="7 3 7 8 15 8"/>
                            <line x1="9" y1="15" x2="15" y2="15"/>
                        </svg>
                    </div>
                    <h3>No Clearance Requests Found</h3>
                    <p><?php echo $currentFilter !== 'all' || !empty($searchTerm) || !empty($dateFrom) || !empty($dateTo) ? "No clearance requests match your current filters." : "There are currently no clearance requests."; ?></p>
                    <?php if ($currentFilter !== 'all' || !empty($searchTerm) || !empty($dateFrom) || !empty($dateTo)): ?>
                        <button onclick="clearFilters()" class="btn-primary">Clear All Filters</button>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="clearance-grid">
                    <?php foreach ($clearances as $row): 
                        $clearanceId = (int)$row['clearance_id'];
                        $patronId = (int)$row['patron_id'];
                        $status = strtolower($row['status'] ?? '');
                        $createdDate = date('M d, Y', strtotime($row['created_at']));
                        $hasCertificate = !empty($row['certificate_path']);
                        
                        // Check clearance issues
                        $borrowedBooks = (int)$row['borrowed_books'] ?? 0;
                        $overdueBooks = (int)$row['overdue_books'] ?? 0;
                        $unpaidFines = (float)$row['unpaid_fines'] ?? 0;
                        $pendingReports = (int)$row['pending_reports'] ?? 0;
                        
                        $hasIssues = $borrowedBooks > 0 || $overdueBooks > 0 || $unpaidFines > 0 || $pendingReports > 0;
                        $issuesCount = $borrowedBooks + $overdueBooks + ($unpaidFines > 0 ? 1 : 0) + $pendingReports;
                        
                        $statusColors = [
                            'pending' => '#f59e0b',
                            'cleared' => '#10b981',
                            'blocked' => '#ef4444'
                        ];
                        $statusColor = $statusColors[$status] ?? '#6b7280';
                    ?>
                    <div class="clearance-card" data-status="<?php echo $status; ?>" data-id="<?php echo $clearanceId; ?>">
                        <!-- Card Header -->
                        <div class="clearance-card-header">
                            <div class="clearance-info">
                                <span class="clearance-id">Clearance #<?php echo $clearanceId; ?></span>
                                <span class="clearance-date">Requested: <?php echo $createdDate; ?></span>
                                <?php if ($hasIssues && $status === 'pending'): ?>
                                <span class="issues-count" style="background: #fee2e2; color: #991b1b; padding: 2px 8px; border-radius: 12px; font-size: 0.75rem;">
                                    <?php echo $issuesCount; ?> issue(s)
                                </span>
                                <?php endif; ?>
                                <?php if ($hasCertificate): ?>
                                <span class="certificate-badge" style="background: #d1fae5; color: #065f46; padding: 2px 8px; border-radius: 12px; font-size: 0.75rem;">
                                    ✓ Certificate
                                </span>
                                <?php endif; ?>
                            </div>
                            <span class="clearance-status" style="background: <?php echo $statusColor; ?>20; color: <?php echo $statusColor; ?>; border-color: <?php echo $statusColor; ?>;">
                                <?php echo ucfirst($status); ?>
                            </span>
                        </div>
                        
                        <!-- Student Info -->
                        <div class="student-info">
                            <div class="student-avatar">
                                <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                                    <circle cx="12" cy="7" r="4"/>
                                </svg>
                            </div>
                            <div class="student-details">
                                <h4 class="student-name"><?php echo htmlspecialchars($row['patron_name']); ?></h4>
                                <div class="student-meta">
                                    <span class="meta-item">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                                            <circle cx="12" cy="7" r="4"/>
                                        </svg>
                                        <?php echo htmlspecialchars($row['library_id']); ?>
                                    </span>
                                    <?php if ($row['department']): ?>
                                    <span class="meta-item">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <path d="M12 19l7-7 3 3-7 7-3-3z"/>
                                            <path d="M18 13l-1.5-7.5L2 2l3.5 14.5L13 18l5-5z"/>
                                        </svg>
                                        <?php echo htmlspecialchars($row['department']); ?>
                                    </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Clearance Issues -->
                        <?php if ($hasIssues && $status === 'pending'): ?>
                        <div class="clearance-issues">
                            <h5>Clearance Issues:</h5>
                            <div class="issues-list">
                                <?php if ($borrowedBooks > 0): ?>
                                <div class="issue-item borrowed">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/>
                                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
                                    </svg>
                                    <span><?php echo $borrowedBooks; ?> borrowed book(s)</span>
                                </div>
                                <?php endif; ?>
                                
                                <?php if ($overdueBooks > 0): ?>
                                <div class="issue-item overdue">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10"/>
                                        <polyline points="12 6 12 12 16 14"/>
                                    </svg>
                                    <span><?php echo $overdueBooks; ?> overdue book(s)</span>
                                </div>
                                <?php endif; ?>
                                
                                <?php if ($unpaidFines > 0): ?>
                                <div class="issue-item fines">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <line x1="12" y1="1" x2="12" y2="23"/>
                                        <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>
                                    </svg>
                                    <span>Unpaid fines: ₱<?php echo number_format($unpaidFines, 2); ?></span>
                                </div>
                                <?php endif; ?>
                                
                                <?php if ($pendingReports > 0): ?>
                                <div class="issue-item reports">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                                        <line x1="12" y1="9" x2="12" y2="13"/>
                                        <line x1="12" y1="17" x2="12.01" y2="17"/>
                                    </svg>
                                    <span><?php echo $pendingReports; ?> pending report(s)</span>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                        
                        <?php if (!empty($row['notes'])): ?>
                        <div class="clearance-notes">
                            <strong>Notes:</strong> <?php echo htmlspecialchars($row['notes']); ?>
                        </div>
                        <?php endif; ?>
                        
                        <!-- Actions -->
                        <div class="clearance-actions">
                            <?php if ($status === 'pending'): ?>
                                <button class="btn-action btn-review" 
                                        data-clearance-id="<?php echo $clearanceId; ?>"
                                        data-patron-id="<?php echo $patronId; ?>">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="11" cy="11" r="8"/>
                                        <path d="m21 21-4.35-4.35"/>
                                    </svg>
                                    Review
                                </button>
                                
                                <?php if (!$hasIssues): ?>
                                <button class="btn-action btn-approve" 
                                        data-clearance-id="<?php echo $clearanceId; ?>"
                                        data-patron-id="<?php echo $patronId; ?>">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                        <polyline points="22 4 12 14.01 9 11.01"/>
                                    </svg>
                                    Approve
                                </button>
                                <?php endif; ?>
                                
                                <button class="btn-action btn-reject" 
                                        data-clearance-id="<?php echo $clearanceId; ?>"
                                        data-patron-id="<?php echo $patronId; ?>">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10"/>
                                        <line x1="15" y1="9" x2="9" y2="15"/>
                                        <line x1="9" y1="9" x2="15" y2="15"/>
                                    </svg>
                                    Reject
                                </button>
                            <?php elseif ($status === 'cleared'): ?>
                                <span class="no-action">
                                    Cleared on <?php echo date('M d, Y', strtotime($row['clearance_date'])); ?>
                                    <?php if ($hasCertificate): ?>
                                    <button class="btn-action btn-view-cert" 
                                            onclick="window.open('<?php echo htmlspecialchars($row['certificate_path']); ?>', '_blank')">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                                            <polyline points="14 2 14 8 20 8"/>
                                            <line x1="16" y1="13" x2="8" y2="13"/>
                                            <line x1="16" y1="17" x2="8" y2="17"/>
                                            <polyline points="10 9 9 9 8 9"/>
                                        </svg>
                                        View Certificate
                                    </button>
                                    <?php endif; ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                
                <!-- Pagination -->
                <?php if ($totalPages > 1): ?>
                <div class="pagination-container">
                    <div class="pagination-info">
                        Showing <?php echo count($clearances); ?> of <?php echo $totalItems; ?> requests
                    </div>
                    <div class="pagination">
                        <?php if ($currentPage > 1): ?>
                            <a href="?<?php echo buildPaginationUrl($currentPage - 1); ?>" class="pagination-btn prev">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M15 18l-6-6 6-6"/>
                                </svg>
                                Previous
                            </a>
                        <?php else: ?>
                            <span class="pagination-btn prev disabled">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M15 18l-6-6 6-6"/>
                                </svg>
                                Previous
                            </span>
                        <?php endif; ?>
                        
                        <div class="pagination-pages">
                            <?php
                            $startPage = max(1, $currentPage - 2);
                            $endPage = min($totalPages, $currentPage + 2);
                            
                            if ($startPage > 1) {
                                echo '<a href="?' . buildPaginationUrl(1) . '" class="page-number">1</a>';
                                if ($startPage > 2) echo '<span class="page-dots">...</span>';
                            }
                            
                            for ($i = $startPage; $i <= $endPage; $i++) {
                                if ($i == $currentPage) {
                                    echo '<span class="page-number active">' . $i . '</span>';
                                } else {
                                    echo '<a href="?' . buildPaginationUrl($i) . '" class="page-number">' . $i . '</a>';
                                }
                            }
                            
                            if ($endPage < $totalPages) {
                                if ($endPage < $totalPages - 1) echo '<span class="page-dots">...</span>';
                                echo '<a href="?' . buildPaginationUrl($totalPages) . '" class="page-number">' . $totalPages . '</a>';
                            }
                            ?>
                        </div>
                        
                        <?php if ($currentPage < $totalPages): ?>
                            <a href="?<?php echo buildPaginationUrl($currentPage + 1); ?>" class="pagination-btn next">
                                Next
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M9 18l6-6-6-6"/>
                                </svg>
                            </a>
                        <?php else: ?>
                            <span class="pagination-btn next disabled">
                                Next
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M9 18l6-6-6-6"/>
                                </svg>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Review Modal -->
<div id="reviewModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="11" cy="11" r="8"/>
                    <path d="m21 21-4.35-4.35"/>
                </svg>
                Review Clearance Request
            </h2>
            <button class="modal-close" onclick="closeReviewModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div id="reviewLoading" class="loading-state">
                <div class="spinner"></div>
                <p>Loading clearance details...</p>
            </div>
            <div id="reviewContent" class="review-content" style="display: none;">
                <!-- Details will be loaded here -->
            </div>
        </div>
    </div>
</div>

<!-- Approve Modal -->
<div id="approveModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
                Approve Clearance
            </h2>
            <button class="modal-close" onclick="closeApproveModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label for="approveNotes" class="form-label">Approval Notes (Optional)</label>
                <textarea id="approveNotes" 
                          class="form-textarea" 
                          placeholder="Add any notes about this approval..."
                          rows="3"></textarea>
            </div>
            <div class="modal-actions">
                <button class="btn-secondary" onclick="closeApproveModal()">Cancel</button>
                <button class="btn-primary" onclick="submitApprove()">Approve & Generate Certificate</button>
            </div>
        </div>
    </div>
</div>

<!-- Reject Modal -->
<div id="rejectModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="15" y1="9" x2="9" y2="15"/>
                    <line x1="9" y1="9" x2="15" y2="15"/>
                </svg>
                Reject Clearance
            </h2>
            <button class="modal-close" onclick="closeRejectModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div class="form-group">
                <label for="rejectReason" class="form-label">Reason for Rejection</label>
                <select id="rejectReason" class="form-select">
                    <option value="">Select a reason...</option>
                    <option value="Unpaid library fines">Unpaid Fines</option>
                    <option value="Borrowed books not returned">Borrowed Books Not Returned</option>
                    <option value="Overdue books pending return">Overdue Books</option>
                    <option value="Pending lost/damaged book reports">Pending Lost/Damaged Reports</option>
                    <option value="Other">Other (specify below)</option>
                </select>
            </div>
            <div class="form-group">
                <label for="customRejectReason" class="form-label">Custom Reason</label>
                <textarea id="customRejectReason" 
                          class="form-textarea" 
                          placeholder="Enter your custom reason here..."
                          rows="3"
                          style="display: none;"></textarea>
            </div>
            <div class="modal-actions">
                <button class="btn-secondary" onclick="closeRejectModal()">Cancel</button>
                <button class="btn-primary" onclick="submitReject()">Reject Clearance</button>
            </div>
        </div>
    </div>
</div>

<script>
const csrfToken = '<?php echo $csrf_token; ?>';
let currentClearanceId = 0;
let currentPatronId = 0;

// Helper functions
function buildPaginationUrl(page) {
    const params = new URLSearchParams(window.location.search);
    params.set('page', page);
    return params.toString();
}

function clearFilters() {
    window.location.href = window.location.pathname;
}

function exportToCSV() {
    const params = new URLSearchParams(window.location.search);
    params.set('export', 'csv');
    const exportUrl = window.location.pathname + '?' + params.toString();
    window.open(exportUrl, '_blank');
}

// Review clearance
function reviewClearance(clearanceId, patronId) {
    currentClearanceId = clearanceId;
    currentPatronId = patronId;
    
    const modal = document.getElementById('reviewModal');
    const loading = document.getElementById('reviewLoading');
    const content = document.getElementById('reviewContent');
    
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    loading.style.display = 'flex';
    content.style.display = 'none';
    
    const formData = new FormData();
    formData.append('action', 'review');
    formData.append('clearance_id', clearanceId);
    formData.append('patron_id', patronId);
    formData.append('csrf_token', csrfToken);
    
    fetch('', {
        method: 'POST',
        body: formData
    })
    .then(response => {
        if (!response.ok) {
            throw new Error('Network response was not ok');
        }
        return response.json();
    })
    .then(data => {
        if (data.success) {
            const student = data.data;
            const issues = [];
            
            if (student.borrowed_count > 0) {
                issues.push(`Has ${student.borrowed_count} borrowed book(s)`);
            }
            if (student.overdue_count > 0) {
                issues.push(`Has ${student.overdue_count} overdue book(s)`);
            }
            if (student.unpaid_fines > 0) {
                issues.push(`Has unpaid fines: ₱${parseFloat(student.unpaid_fines).toFixed(2)}`);
            }
            if (student.pending_reports > 0) {
                issues.push(`Has ${student.pending_reports} pending lost/damaged report(s)`);
            }
            if (student.pending_extensions > 0) {
                issues.push(`Has ${student.pending_extensions} pending extension request(s)`);
            }
            
            const hasIssues = issues.length > 0;
            
            let contentHTML = `
                <div class="student-review-header">
                    <div class="student-avatar-large">
                        <svg width="60" height="60" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                            <circle cx="12" cy="7" r="4"/>
                        </svg>
                    </div>
                    <div class="student-review-info">
                        <h3 class="student-name-large">${escapeHtml(student.patron_name)}</h3>
                        <p class="student-id">Library ID: ${escapeHtml(student.library_id)}</p>
                        ${student.department ? `<p class="student-dept">Department: ${escapeHtml(student.department)}</p>` : ''}
                        ${student.semester ? `<p class="student-sem">Semester: ${escapeHtml(student.semester)}</p>` : ''}
                        ${student.email ? `<p class="student-email">Email: ${escapeHtml(student.email)}</p>` : ''}
                        ${student.phone ? `<p class="student-phone">Phone: ${escapeHtml(student.phone)}</p>` : ''}
                    </div>
                </div>
                
                <div class="review-sections">
                    <div class="review-section">
                        <h4>Clearance Status</h4>
                        <div class="review-item">
                            <span class="review-label">Request Date:</span>
                            <span class="review-value">${new Date(student.created_at).toLocaleDateString()}</span>
                        </div>
                        <div class="review-item">
                            <span class="review-label">Status:</span>
                            <span class="review-value status-${student.status}">${student.status.charAt(0).toUpperCase() + student.status.slice(1)}</span>
                        </div>
                    </div>
                    
                    <div class="review-section">
                        <h4>Clearance Checklist</h4>
                        <div class="checklist-item ${student.borrowed_count === 0 ? 'passed' : 'failed'}">
                            <span class="checklist-icon">${student.borrowed_count === 0 ? '✓' : '✗'}</span>
                            <span class="checklist-text">No borrowed books</span>
                            <span class="checklist-detail">${student.borrowed_count} borrowed</span>
                        </div>
                        <div class="checklist-item ${student.overdue_count === 0 ? 'passed' : 'failed'}">
                            <span class="checklist-icon">${student.overdue_count === 0 ? '✓' : '✗'}</span>
                            <span class="checklist-text">No overdue books</span>
                            <span class="checklist-detail">${student.overdue_count} overdue</span>
                        </div>
                        <div class="checklist-item ${student.unpaid_fines === 0 ? 'passed' : 'failed'}">
                            <span class="checklist-icon">${student.unpaid_fines === 0 ? '✓' : '✗'}</span>
                            <span class="checklist-text">All fines paid</span>
                            <span class="checklist-detail">₱${parseFloat(student.unpaid_fines).toFixed(2)} unpaid</span>
                        </div>
                        <div class="checklist-item ${student.pending_reports === 0 ? 'passed' : 'failed'}">
                            <span class="checklist-icon">${student.pending_reports === 0 ? '✓' : '✗'}</span>
                            <span class="checklist-text">No pending reports</span>
                            <span class="checklist-detail">${student.pending_reports} pending</span>
                        </div>
                    </div>
                </div>
                
                ${issues.length > 0 ? `
                <div class="review-section issues-section">
                    <h4 style="color: #ef4444;">Clearance Issues Found</h4>
                    <div class="issues-list-detailed">
                        ${issues.map(issue => `<div class="issue-detailed">• ${issue}</div>`).join('')}
                    </div>
                    <p class="issues-note">These issues must be resolved before clearance can be approved.</p>
                </div>
                ` : `
                <div class="review-section passed-section">
                    <h4 style="color: #10b981;">Clearance Ready for Approval</h4>
                    <p>All clearance requirements have been met. You can approve this clearance request.</p>
                </div>
                `}
                
                <div class="review-actions">
                    ${hasIssues ? `
                    <button class="btn-danger" onclick="openRejectModal(${clearanceId}, ${patronId})">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="15" y1="9" x2="9" y2="15"/>
                            <line x1="9" y1="9" x2="15" y2="15"/>
                        </svg>
                        Reject Clearance
                    </button>
                    ` : `
                    <button class="btn-success" onclick="openApproveModal(${clearanceId}, ${patronId})">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                            <polyline points="22 4 12 14.01 9 11.01"/>
                        </svg>
                        Approve Clearance
                    </button>
                    `}
                </div>
            `;
            
            content.innerHTML = contentHTML;
        } else {
            content.innerHTML = `
                <div class="empty-state error">
                    <div class="empty-icon">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <h3>Unable to Load Details</h3>
                    <p>${data.message || 'There was an error loading the clearance details.'}</p>
                </div>
            `;
        }
        
        loading.style.display = 'none';
        content.style.display = 'block';
    })
    .catch(error => {
        console.error('Error:', error);
        content.innerHTML = `
            <div class="empty-state error">
                <div class="empty-icon">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="12" y1="8" x2="12" y2="12"/>
                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                    </svg>
                </div>
                <h3>Network Error</h3>
                <p>Failed to load clearance details. Please check your connection and try again.</p>
            </div>
        `;
        loading.style.display = 'none';
        content.style.display = 'block';
    });
}

function closeReviewModal() {
    document.getElementById('reviewModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

// Approve clearance
function openApproveModal(clearanceId, patronId) {
    currentClearanceId = clearanceId;
    currentPatronId = patronId;
    
    closeReviewModal();
    document.getElementById('approveModal').style.display = 'block';
    document.body.style.overflow = 'hidden';
    document.getElementById('approveNotes').value = '';
}

function closeApproveModal() {
    document.getElementById('approveModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

async function submitApprove() {
    const notes = document.getElementById('approveNotes').value;
    
    if (!confirm('Approve this clearance and generate certificate?')) return;
    
    const formData = new FormData();
    formData.append('action', 'approve');
    formData.append('clearance_id', currentClearanceId);
    formData.append('patron_id', currentPatronId);
    formData.append('notes', notes);
    formData.append('csrf_token', csrfToken);
    
    try {
        const response = await fetch('', {
            method: 'POST',
            body: formData
        });
        
        if (!response.ok) {
            throw new Error('Network response was not ok');
        }
        
        const data = await response.json();
        
        if (data.success) {
            showToast('Clearance approved successfully! Certificate generated.', 'success');
            
            if (data.certificate_url) {
                setTimeout(() => {
                    window.open(data.certificate_url, '_blank');
                }, 1000);
            }
            
            closeApproveModal();
            setTimeout(() => window.location.reload(), 1500);
        } else {
            showToast(data.message || 'Failed to approve clearance', 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast('Network error. Please check your connection and try again.', 'error');
    }
}

// Reject clearance
function openRejectModal(clearanceId, patronId) {
    currentClearanceId = clearanceId;
    currentPatronId = patronId;
    
    const modal = document.getElementById('rejectModal');
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    document.getElementById('rejectReason').value = '';
    document.getElementById('customRejectReason').value = '';
    document.getElementById('customRejectReason').style.display = 'none';
}

function closeRejectModal() {
    document.getElementById('rejectModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

function toggleCustomRejectReason() {
    const reason = document.getElementById('rejectReason').value;
    const customReason = document.getElementById('customRejectReason');
    
    if (reason === 'Other') {
        customReason.style.display = 'block';
        customReason.focus();
    } else {
        customReason.style.display = 'none';
        customReason.value = '';
    }
}

async function submitReject() {
    const reasonSelect = document.getElementById('rejectReason').value;
    const customReason = document.getElementById('customRejectReason').value.trim();
    
    let finalReason = '';
    
    if (reasonSelect === 'Other') {
        if (!customReason) {
            alert('Please enter a custom reason.');
            return;
        }
        finalReason = customReason;
    } else if (reasonSelect) {
        finalReason = reasonSelect;
    } else {
        alert('Please select a reason for rejection.');
        return;
    }
    
    if (!confirm(`Reject this clearance?\nReason: ${finalReason}`)) {
        return;
    }
    
    const formData = new FormData();
    formData.append('action', 'reject');
    formData.append('clearance_id', currentClearanceId);
    formData.append('patron_id', currentPatronId);
    formData.append('reason', finalReason);
    formData.append('csrf_token', csrfToken);
    
    try {
        const response = await fetch('', {
            method: 'POST',
            body: formData
        });
        
        if (!response.ok) {
            throw new Error('Network response was not ok');
        }
        
        const data = await response.json();
        
        if (data.success) {
            showToast('Clearance rejected successfully!', 'success');
            closeRejectModal();
            setTimeout(() => window.location.reload(), 1000);
        } else {
            showToast(data.message || 'Failed to reject clearance', 'error');
        }
    } catch (error) {
        console.error('Error:', error);
        showToast('Network error. Please check your connection and try again.', 'error');
    }
}

// Show toast message
function showToast(message, type = 'info') {
    const existingToasts = document.querySelectorAll('.toast');
    existingToasts.forEach(toast => toast.remove());
    
    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    toast.innerHTML = `
        <div class="toast-icon">
            ${type === 'success' ? '✓' : type === 'error' ? '✗' : 'ℹ'}
        </div>
        <div class="toast-message">${escapeHtml(message)}</div>
        <button class="toast-close" onclick="this.parentElement.remove()">&times;</button>
    `;
    
    document.body.appendChild(toast);
    
    setTimeout(() => {
        if (toast.parentElement) {
            toast.remove();
        }
    }, 5000);
}

// Escape HTML
function escapeHtml(s) {
    const div = document.createElement('div');
    div.textContent = s;
    return div.innerHTML;
}

// Event listeners
document.addEventListener('DOMContentLoaded', () => {
    // Review buttons
    document.querySelectorAll('.btn-review').forEach(btn => {
        btn.addEventListener('click', () => {
            const clearanceId = btn.getAttribute('data-clearance-id');
            const patronId = btn.getAttribute('data-patron-id');
            reviewClearance(clearanceId, patronId);
        });
    });
    
    // Approve buttons
    document.querySelectorAll('.btn-approve').forEach(btn => {
        btn.addEventListener('click', () => {
            const clearanceId = btn.getAttribute('data-clearance-id');
            const patronId = btn.getAttribute('data-patron-id');
            openApproveModal(clearanceId, patronId);
        });
    });
    
    // Reject buttons
    document.querySelectorAll('.btn-reject').forEach(btn => {
        btn.addEventListener('click', () => {
            const clearanceId = btn.getAttribute('data-clearance-id');
            const patronId = btn.getAttribute('data-patron-id');
            openRejectModal(clearanceId, patronId);
        });
    });
    
    // Reject reason change
    document.getElementById('rejectReason').addEventListener('change', function() {
        const customReason = document.getElementById('customRejectReason');
        if (this.value === 'Other') {
            customReason.style.display = 'block';
            customReason.focus();
        } else {
            customReason.style.display = 'none';
            customReason.value = '';
        }
    });
    
    // Close modals when clicking outside
    window.onclick = function(event) {
        const modals = ['reviewModal', 'approveModal', 'rejectModal'];
        modals.forEach(modalId => {
            const modal = document.getElementById(modalId);
            if (event.target === modal) {
                switch (modalId) {
                    case 'reviewModal': closeReviewModal(); break;
                    case 'approveModal': closeApproveModal(); break;
                    case 'rejectModal': closeRejectModal(); break;
                }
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

/* Base Styles */
.page-container {
    max-width: 1400px;
    margin: 0 auto;
    padding: 20px;
}

.page-header {
    margin-bottom: 30px;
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

.header-title-row {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 20px;
}

.header-actions {
    display: flex;
    gap: 12px;
    align-items: center;
}

.btn-refresh {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    background: var(--primary);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-refresh:hover {
    background: var(--primary-dark);
    transform: translateY(-2px);
}

/* Card Styles */
.card {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    overflow: hidden;
    margin-bottom: 24px;
}

/* Compact Filters Section */
.filters-section {
    margin-bottom: 24px;
}

.filters-header {
    padding: 16px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.filters-header h3 {
    margin: 0;
    font-size: 1.125rem;
    color: var(--gray-800);
    display: flex;
    align-items: center;
    gap: 8px;
}

.btn-clear-filters {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    background: var(--gray-100);
    color: var(--gray-700);
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    font-size: 0.875rem;
    font-weight: 500;
    cursor: pointer;
    transition: var(--transition);
}

.btn-clear-filters:hover {
    background: var(--gray-200);
    border-color: var(--gray-400);
}

/* Compact Filters Grid */
.compact-grid {
    padding: 20px 24px;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 20px;
    align-items: start;
}

.filter-group {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.filter-label {
    font-weight: 500;
    color: var(--gray-700);
    font-size: 0.875rem;
    display: flex;
    align-items: center;
    gap: 6px;
}

.search-input {
    padding: 8px 12px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    font-size: 0.95rem;
    color: var(--gray-800);
    background: white;
    width: 100%;
    transition: var(--transition);
}

.search-input:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.form-select {
    padding: 8px 12px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    background: white;
    color: var(--gray-800);
    font-size: 0.95rem;
    transition: var(--transition);
    width: 100%;
}

.form-select:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.date-range-group.compact {
    display: flex;
    align-items: center;
    gap: 8px;
}

.date-range-group.compact .date-input {
    flex: 1;
    padding: 8px 12px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    font-size: 0.95rem;
    color: var(--gray-800);
    background: white;
    transition: var(--transition);
    min-width: 120px;
}

.date-range-group.compact .date-input:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.date-range-group.compact .date-separator {
    color: var(--gray-500);
    font-weight: 500;
    font-size: 0.875rem;
    min-width: 24px;
    text-align: center;
}

/* Compact Stats Badges */
.stats-badges.compact {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}

.stats-badges.compact .stat-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 4px 10px;
    background: var(--gray-100);
    color: var(--gray-700);
    border: 1px solid var(--gray-300);
    border-radius: 16px;
    font-size: 0.875rem;
    text-decoration: none;
    transition: var(--transition);
    min-width: 40px;
    justify-content: center;
}

.stats-badges.compact .stat-badge:hover {
    transform: translateY(-2px);
    text-decoration: none;
}

.stats-badges.compact .stat-badge.active {
    font-weight: 600;
}

.stats-badges.compact .stat-badge.pending.active,
.stats-badges.compact .stat-badge.pending:hover {
    background: #fef3c7;
    border-color: #fbbf24;
    color: #92400e;
}

.stats-badges.compact .stat-badge.approved.active,
.stats-badges.compact .stat-badge.approved:hover {
    background: #d1fae5;
    border-color: #10b981;
    color: #065f46;
}

.stats-badges.compact .stat-badge.declined.active,
.stats-badges.compact .stat-badge.declined:hover {
    background: #fee2e2;
    border-color: #ef4444;
    color: #991b1b;
}

.filter-actions {
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
    height: 100%;
}

.btn-apply-filters {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: var(--transition);
    width: 100%;
    justify-content: center;
    margin-top: 16px;
}

.btn-apply-filters:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-md);
}

/* Results Section */
.results-section {
    margin-bottom: 24px;
}

.results-header {
    padding: 16px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.results-header h3 {
    margin: 0;
    font-size: 1.125rem;
    color: var(--gray-800);
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.results-count {
    font-size: 0.875rem;
    color: var(--gray-600);
    background: var(--gray-100);
    padding: 4px 10px;
    border-radius: 16px;
    font-weight: 500;
    margin-left: 10px;
}

.results-actions {
    display: flex;
    gap: 10px;
}

.btn-export {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    background: var(--success);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-export:hover {
    background: var(--secondary-dark);
    transform: translateY(-2px);
}

/* Clearance Grid */
.clearance-grid {
    padding: 20px 24px;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));
    gap: 20px;
    min-height: 400px;
}

.clearance-card {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius-lg);
    padding: 16px;
    transition: var(--transition);
    display: flex;
    flex-direction: column;
    gap: 12px;
    height: 100%;
}

.clearance-card:hover {
    border-color: var(--gray-300);
    box-shadow: var(--shadow-md);
    transform: translateY(-2px);
}

.clearance-card-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--gray-200);
}

.clearance-info {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.clearance-id {
    font-family: monospace;
    font-size: 0.875rem;
    color: var(--gray-500);
    font-weight: 500;
}

.clearance-date {
    font-size: 0.875rem;
    color: var(--gray-600);
}

.clearance-status {
    padding: 4px 10px;
    border-radius: 16px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    border: 1px solid;
    white-space: nowrap;
    text-align: center;
    line-height: 1.2;
}

/* Student Info */
.student-info {
    display: flex;
    align-items: center;
    gap: 12px;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--gray-200);
}

.student-avatar {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background: var(--gray-100);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--gray-600);
    flex-shrink: 0;
}

.student-details {
    flex: 1;
}

.student-name {
    margin: 0 0 4px 0;
    font-size: 1rem;
    color: var(--gray-900);
    font-weight: 600;
}

.student-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}

.student-meta .meta-item {
    display: flex;
    align-items: center;
    gap: 4px;
    font-size: 0.75rem;
    color: var(--gray-500);
}

/* Clearance Issues */
.clearance-issues {
    background: var(--gray-50);
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 12px;
}

.clearance-issues h5 {
    margin: 0 0 8px 0;
    font-size: 0.875rem;
    color: var(--gray-700);
    font-weight: 600;
}

.issues-list {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.issue-item {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 0.8rem;
    padding: 4px 8px;
    border-radius: 4px;
}

.issue-item.borrowed {
    color: #92400e;
    background: #fef3c7;
}

.issue-item.overdue {
    color: #991b1b;
    background: #fee2e2;
}

.issue-item.fines {
    color: #065f46;
    background: #d1fae5;
}

.issue-item.reports {
    color: #7c3aed;
    background: #f3e8ff;
}

.clearance-notes {
    font-size: 0.875rem;
    color: var(--gray-600);
    background: var(--gray-50);
    padding: 8px 12px;
    border-radius: var(--radius-sm);
    border-left: 3px solid var(--info);
}

/* Clearance Actions */
.clearance-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    margin-top: auto;
    padding-top: 12px;
    border-top: 1px solid var(--gray-200);
}

.btn-action {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.btn-action:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-sm);
}

.btn-review {
    background: var(--info);
    color: white;
}

.btn-review:hover {
    background: #2563eb;
}

.btn-approve {
    background: var(--success);
    color: white;
}

.btn-approve:hover {
    background: var(--secondary-dark);
}

.btn-reject {
    background: var(--danger);
    color: white;
}

.btn-reject:hover {
    background: #dc2626;
}

.btn-view-cert {
    background: var(--secondary);
    color: white;
    margin-left: 8px;
}

.btn-view-cert:hover {
    background: var(--secondary-dark);
}

.no-action {
    font-size: 0.875rem;
    color: var(--gray-500);
    font-style: italic;
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

/* Pagination */
.pagination-container {
    padding: 20px 24px;
    border-top: 1px solid var(--gray-200);
    background: var(--gray-50);
    display: flex;
    flex-direction: column;
    gap: 16px;
    align-items: center;
}

.pagination-info {
    font-size: 0.875rem;
    color: var(--gray-600);
    font-weight: 500;
}

.pagination {
    display: flex;
    align-items: center;
    gap: 12px;
}

.pagination-btn {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    background: white;
    color: var(--gray-700);
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.pagination-btn:hover:not(.disabled) {
    background: var(--gray-50);
    border-color: var(--gray-400);
    text-decoration: none;
}

.pagination-btn.disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

.pagination-pages {
    display: flex;
    gap: 4px;
}

.page-number {
    width: 32px;
    height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: var(--radius);
    border: 1px solid var(--gray-300);
    background: white;
    color: var(--gray-700);
    cursor: pointer;
    font-weight: 500;
    font-size: 0.875rem;
    transition: var(--transition);
    text-decoration: none;
}

.page-number:hover:not(.active) {
    background: var(--gray-50);
    border-color: var(--gray-400);
    text-decoration: none;
}

.page-number.active {
    background: var(--primary);
    color: white;
    border-color: var(--primary);
}

.page-dots {
    display: flex;
    align-items: center;
    padding: 0 6px;
    color: var(--gray-400);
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
    max-width: 600px;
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
    padding: 20px 24px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: white;
    border-radius: var(--radius-xl) var(--radius-xl) 0 0;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.modal-title {
    margin: 0;
    font-size: 1.25rem;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 10px;
}

.modal-close {
    background: none;
    border: none;
    color: white;
    font-size: 1.75rem;
    cursor: pointer;
    padding: 0;
    width: 36px;
    height: 36px;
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
    padding: 24px;
    overflow-y: auto;
    flex: 1;
}

/* Form Elements */
.form-group {
    margin-bottom: 20px;
}

.form-label {
    display: block;
    font-weight: 500;
    color: var(--gray-700);
    margin-bottom: 8px;
    font-size: 0.95rem;
}

.form-textarea {
    padding: 10px 12px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    background: white;
    color: var(--gray-800);
    font-size: 0.95rem;
    transition: var(--transition);
    width: 100%;
    font-family: inherit;
    resize: vertical;
    min-height: 80px;
}

.form-textarea:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.modal-actions {
    display: flex;
    gap: 12px;
    justify-content: flex-end;
    margin-top: 20px;
}

.btn-primary {
    padding: 10px 20px;
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-primary:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-md);
}

.btn-secondary {
    padding: 10px 20px;
    background: var(--gray-200);
    color: var(--gray-700);
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-secondary:hover {
    background: var(--gray-300);
}

/* Loading and Empty States */
.loading-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 60px 20px;
    text-align: center;
}

.spinner {
    width: 40px;
    height: 40px;
    border: 3px solid var(--gray-200);
    border-top: 3px solid var(--primary);
    border-radius: 50%;
    animation: spin 1s linear infinite;
    margin-bottom: 16px;
}

.empty-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 60px 20px;
    text-align: center;
    min-height: 400px;
}

.empty-icon {
    color: var(--gray-300);
    margin-bottom: 20px;
}

.empty-state h3 {
    margin: 0 0 12px 0;
    color: var(--gray-700);
    font-size: 1.25rem;
}

.empty-state p {
    margin: 0 0 20px 0;
    color: var(--gray-500);
    max-width: 400px;
    line-height: 1.6;
}

/* Review Content */
.review-content {
    padding: 10px 0;
}

.student-review-header {
    display: flex;
    gap: 20px;
    margin-bottom: 20px;
    padding-bottom: 20px;
    border-bottom: 1px solid var(--gray-200);
}

.student-avatar-large {
    width: 60px;
    height: 60px;
    border-radius: 50%;
    background: var(--gray-100);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--gray-600);
    flex-shrink: 0;
}

.student-review-info {
    flex: 1;
}

.student-name-large {
    margin: 0 0 4px 0;
    font-size: 1.5rem;
    color: var(--gray-900);
    font-weight: 600;
}

.student-id,
.student-dept,
.student-sem,
.student-email,
.student-phone {
    margin: 0;
    font-size: 0.95rem;
    color: var(--gray-600);
    margin-bottom: 2px;
}

.review-sections {
    display: grid;
    grid-template-columns: 1fr;
    gap: 20px;
}

.review-section {
    background: var(--gray-50);
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 16px;
}

.review-section h4 {
    margin: 0 0 12px 0;
    color: var(--gray-800);
    font-size: 1.125rem;
    padding-bottom: 10px;
    border-bottom: 1px solid var(--gray-200);
}

.review-item {
    margin-bottom: 10px;
}

.review-item:last-child {
    margin-bottom: 0;
}

.review-label {
    display: block;
    font-size: 0.75rem;
    color: var(--gray-500);
    text-transform: uppercase;
    letter-spacing: 0.5px;
    margin-bottom: 4px;
}

.review-value {
    font-weight: 600;
    color: var(--gray-800);
    font-size: 0.95rem;
    word-break: break-word;
}

.status-pending { color: #f59e0b; }
.status-cleared { color: #10b981; }
.status-blocked { color: #ef4444; }

/* Checklist in Review */
.checklist-item {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px;
    border-radius: var(--radius-sm);
    margin-bottom: 8px;
    border-left: 4px solid;
}

.checklist-item.passed {
    background: #d1fae5;
    border-left-color: #10b981;
    color: #065f46;
}

.checklist-item.failed {
    background: #fee2e2;
    border-left-color: #ef4444;
    color: #991b1b;
}

.checklist-icon {
    font-weight: bold;
    font-size: 1.2rem;
    width: 20px;
    text-align: center;
}

.checklist-text {
    flex: 1;
    font-weight: 500;
}

.checklist-detail {
    font-size: 0.875rem;
    opacity: 0.8;
}

/* Issues in Review */
.issues-section {
    background: #fef2f2;
    border-color: #fecaca;
}

.issues-list-detailed {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.issue-detailed {
    padding: 8px 12px;
    background: white;
    border-radius: var(--radius-sm);
    border-left: 4px solid #ef4444;
    font-size: 0.95rem;
    color: #991b1b;
}

.issues-note {
    margin: 12px 0 0 0;
    font-size: 0.875rem;
    color: #991b1b;
    font-style: italic;
}

.passed-section {
    background: #d1fae5;
    border-color: #a7f3d0;
}

/* Review Actions */
.review-actions {
    display: flex;
    gap: 12px;
    justify-content: flex-end;
    margin-top: 20px;
    padding-top: 20px;
    border-top: 1px solid var(--gray-200);
}

.btn-success {
    padding: 10px 20px;
    background: linear-gradient(135deg, #10b981, #059669);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: var(--transition);
    display: flex;
    align-items: center;
    gap: 8px;
}

.btn-success:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-md);
}

.btn-danger {
    padding: 10px 20px;
    background: linear-gradient(135deg, #ef4444, #dc2626);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: var(--transition);
    display: flex;
    align-items: center;
    gap: 8px;
}

.btn-danger:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-md);
}

/* Toast Notifications */
.toast {
    position: fixed;
    top: 20px;
    right: 20px;
    z-index: 1001;
    min-width: 300px;
    max-width: 400px;
    background: white;
    border-radius: var(--radius);
    box-shadow: var(--shadow-xl);
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px;
    animation: slideInRight 0.3s ease;
    border-left: 4px solid;
}

@keyframes slideInRight {
    from {
        transform: translateX(100%);
        opacity: 0;
    }
    to {
        transform: translateX(0);
        opacity: 1;
    }
}

.toast-success {
    border-left-color: var(--success);
    background: #f0fdf4;
}

.toast-error {
    border-left-color: var(--danger);
    background: #fef2f2;
}

.toast-info {
    border-left-color: var(--info);
    background: #eff6ff;
}

.toast-icon {
    font-weight: bold;
    font-size: 1.2rem;
    width: 24px;
    height: 24px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.toast-message {
    flex: 1;
    font-size: 0.95rem;
    color: var(--gray-700);
}

.toast-close {
    background: none;
    border: none;
    color: var(--gray-400);
    font-size: 1.5rem;
    cursor: pointer;
    padding: 0;
    width: 24px;
    height: 24px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.toast-close:hover {
    color: var(--gray-600);
}

@keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
}

/* Responsive Design */
@media (max-width: 1024px) {
    .page-title {
        font-size: 2rem;
    }
    
    .header-title-row {
        flex-direction: column;
        align-items: stretch;
        gap: 16px;
    }
    
    .header-actions {
        justify-content: flex-start;
    }
    
    .compact-grid {
        grid-template-columns: 1fr;
    }
    
    .date-range-group.compact {
        flex-direction: column;
        align-items: stretch;
    }
    
    .date-range-group.compact .date-separator {
        text-align: center;
        padding: 4px 0;
    }
}

@media (max-width: 768px) {
    .page-container {
        padding: 16px;
    }
    
    .page-title {
        font-size: 1.75rem;
    }
    
    .page-subtitle {
        font-size: 1rem;
    }
    
    .clearance-grid {
        padding: 16px;
        grid-template-columns: 1fr;
    }
    
    .clearance-actions {
        flex-direction: column;
        align-items: stretch;
    }
    
    .student-review-header {
        flex-direction: column;
        align-items: center;
        text-align: center;
    }
    
    .modal-content {
        width: 95%;
        margin: 2% auto;
    }
    
    .modal-actions {
        flex-direction: column;
    }
    
    .modal-actions .btn-primary,
    .modal-actions .btn-secondary {
        width: 100%;
    }
    
    .pagination {
        flex-direction: column;
        gap: 12px;
    }
    
    .pagination-pages {
        order: -1;
    }
    
    .review-actions {
        flex-direction: column;
    }
    
    .review-actions button {
        width: 100%;
        justify-content: center;
    }
}
</style>

<?php 
function buildPaginationUrl($page) {
    $params = $_GET;
    $params['page'] = $page;
    return http_build_query($params);
}

include __DIR__ . '/_footer.php'; 
?>