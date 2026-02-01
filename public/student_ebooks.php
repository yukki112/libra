<?php
// student_ebooks.php - Complete eBook Portal for Students
// Redesigned to match my_borrowed_books.php styling

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_login();

$pdo = DB::conn();
$user = current_user();

// Ensure only students can access
if (!in_array($user['role'], ['student', 'non_staff'])) {
    header('Location: ../admin/dashboard.php');
    exit;
}

// Check for messages
$message = '';
if (isset($_GET['request_sent'])) {
    $message = '<div class="alert alert-success">Access request submitted successfully!</div>';
}
if (isset($_GET['error'])) {
    $error_msg = htmlspecialchars($_GET['error']);
    if ($error_msg == 'already_requested') {
        $message = '<div class="alert alert-warning">You have already requested access to this eBook!</div>';
    } elseif ($error_msg == 'free_ebook') {
        $message = '<div class="alert alert-info">Free eBooks don\'t require access requests!</div>';
    } else {
        $message = '<div class="alert alert-danger">' . $error_msg . '</div>';
    }
}

// Get student's current eBook access
$currentAccess = [];
$expiredAccess = [];

$accessStmt = $pdo->prepare('
    SELECT er.*, e.title, e.author, e.category_id, ec.name as category_name,
           e.access_type, e.cover_image, e.file_format, e.allow_download,
           e.description, e.isbn, e.publisher, e.year_published,
           CASE 
               WHEN er.access_expiry_date < CURDATE() THEN "expired"
               WHEN er.access_expiry_date = CURDATE() THEN "expiring_today"
               WHEN DATEDIFF(er.access_expiry_date, CURDATE()) <= 3 THEN "expiring_soon"
               ELSE "active"
           END as access_status,
           DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining
    FROM ebook_requests er
    JOIN ebooks e ON er.ebook_id = e.id
    LEFT JOIN ebook_categories ec ON e.category_id = ec.id
    WHERE er.username = ? AND er.status = "approved"
    ORDER BY er.access_expiry_date ASC
');
$accessStmt->execute([$user['username']]);
$allAccess = $accessStmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($allAccess as $access) {
    if ($access['access_status'] === 'expired') {
        $expiredAccess[] = $access;
    } else {
        $currentAccess[] = $access;
    }
}

// Handle access request from BROWSE tab
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_access'])) {
    $ebook_id = intval($_POST['ebook_id']);
    
    // Get ebook details
    $ebookStmt = $pdo->prepare('SELECT * FROM ebooks WHERE id = ? AND is_active = 1');
    $ebookStmt->execute([$ebook_id]);
    $ebook = $ebookStmt->fetch();
    
    if (!$ebook) {
        header('Location: student_ebooks.php?tab=browse&error=ebook_not_found');
        exit;
    }
    
    if ($ebook['access_type'] == 'free') {
        header('Location: student_ebooks.php?tab=browse&error=free_ebook');
        exit;
    }
    
    // Check if already requested
    $checkStmt = $pdo->prepare('
        SELECT id FROM ebook_requests 
        WHERE ebook_id = ? AND username = ? AND status IN ("pending", "approved")
    ');
    $checkStmt->execute([$ebook_id, $user['username']]);
    
    if ($checkStmt->fetch()) {
        header('Location: student_ebooks.php?tab=browse&error=already_requested');
        exit;
    }
    
    // Get patron ID from users table first
    $userStmt = $pdo->prepare('SELECT patron_id FROM users WHERE id = ?');
    $userStmt->execute([$user['id']]);
    $userData = $userStmt->fetch();
    $patron_id = $userData['patron_id'] ?? null;
    
    // If still null, try to get from patrons table
    if (!$patron_id && !empty($user['student_id'])) {
        $patronStmt = $pdo->prepare('SELECT id FROM patrons WHERE library_id = ?');
        $patronStmt->execute([$user['student_id']]);
        $patron = $patronStmt->fetch();
        $patron_id = $patron['id'] ?? null;
    }
    
    // Insert request with patron_id or NULL
    $stmt = $pdo->prepare('
        INSERT INTO ebook_requests (ebook_id, patron_id, username, request_date, status)
        VALUES (?, ?, ?, NOW(), "pending")
    ');
    $stmt->execute([
        $ebook_id, 
        $patron_id, // Can be NULL
        $user['username']
    ]);
    
    $request_id = $pdo->lastInsertId();
    
    // Send notification to admins
    $notifStmt = $pdo->prepare('
        INSERT INTO notifications (role_target, type, message, meta, created_at)
        VALUES ("admin", "ebook_request", 
               CONCAT("New ebook access request from ", ?),
               ?, NOW())
    ');
    $notifStmt->execute([
        $user['name'] ?? $user['username'],
        json_encode([
            'request_id' => $request_id,
            'patron_id' => $patron_id,
            'ebook_id' => $ebook_id,
            'ebook_title' => $ebook['title']
        ])
    ]);
    
    // Log the request
    $auditStmt = $pdo->prepare('
        INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
        VALUES (?, "create", "ebook_requests", ?, ?, NOW())
    ');
    $auditStmt->execute([
        $user['id'],
        $request_id,
        json_encode([
            'ebook_title' => $ebook['title'],
            'access_type' => $ebook['access_type']
        ])
    ]);
    
    header('Location: student_ebooks.php?tab=browse&request_sent=1');
    exit;
}

// Search and filter ebooks
$search = $_GET['search'] ?? '';
$category = $_GET['category'] ?? '';
$access_type = $_GET['access_type'] ?? '';

$query = '
    SELECT e.*, ec.name as category_name,
           (SELECT COUNT(*) FROM ebook_requests er 
            WHERE er.ebook_id = e.id AND er.username = ? AND er.status = "approved" 
            AND er.access_expiry_date >= CURDATE()) as has_access,
           (SELECT status FROM ebook_requests er 
            WHERE er.ebook_id = e.id AND er.username = ? 
            ORDER BY er.id DESC LIMIT 1) as last_request_status
    FROM ebooks e
    LEFT JOIN ebook_categories ec ON e.category_id = ec.id
    WHERE e.is_active = 1
';
$params = [$user['username'], $user['username']];

if ($search) {
    $query .= ' AND (e.title LIKE ? OR e.author LIKE ? OR e.isbn LIKE ? OR e.description LIKE ?)';
    $search_term = "%$search%";
    array_push($params, $search_term, $search_term, $search_term, $search_term);
}

if ($category) {
    $query .= ' AND e.category_id = ?';
    $params[] = $category;
}

if ($access_type) {
    $query .= ' AND e.access_type = ?';
    $params[] = $access_type;
}

$query .= ' ORDER BY e.title ASC';

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$ebooks = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get categories for filter
$categories = $pdo->query('SELECT id, name FROM ebook_categories WHERE is_active = 1 ORDER BY name')->fetchAll();

// Get pending requests
$pendingStmt = $pdo->prepare('
    SELECT er.*, e.title, e.author
    FROM ebook_requests er
    JOIN ebooks e ON er.ebook_id = e.id
    WHERE er.username = ? AND er.status = "pending"
    ORDER BY er.request_date DESC
');
$pendingStmt->execute([$user['username']]);
$pendingRequests = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);

// Get current tab from URL, default to 'browse'
$current_tab = $_GET['tab'] ?? 'browse';

include __DIR__ . '/_header.php';
?>

<div class="page-container">
    <div class="page-header">
        <div class="header-content">
            <div class="header-title-row">
                <div>
                    <h1 class="page-title">My eBooks Library</h1>
                    <p class="page-subtitle">Access and manage your digital books collection</p>
                </div>
                <div class="header-stats">
                    <div class="stat-card">
                        <div class="stat-value"><?php echo count($currentAccess); ?></div>
                        <div class="stat-label">Active eBooks</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value"><?php echo count($pendingRequests); ?></div>
                        <div class="stat-label">Pending Requests</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php echo $message; ?>

    <div class="ebooks-container">
        <!-- Tabs Navigation -->
        <div class="tabs-section card">
            <div class="tabs-header">
                <div class="tabs-navigation">
                     <button class="tab-btn <?php echo $current_tab == 'browse' ? 'active' : ''; ?>" data-tab="browse">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="11" cy="11" r="8"/>
                            <path d="m21 21-4.35-4.35"/>
                        </svg>
                        Browse eBooks
                    </button>
                    <button class="tab-btn <?php echo $current_tab == 'my-access' ? 'active' : ''; ?>" data-tab="my-access">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                            <path d="M9 10h6"/>
                            <path d="M9 14h4"/>
                        </svg>
                        My Access
                    </button>
                   
                    <button class="tab-btn <?php echo $current_tab == 'requests' ? 'active' : ''; ?>" data-tab="requests">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                        My Requests
                    </button>
                    <button class="tab-btn <?php echo $current_tab == 'history' ? 'active' : ''; ?>" data-tab="history">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                            <line x1="16" y1="2" x2="16" y2="6"/>
                            <line x1="8" y1="2" x2="8" y2="6"/>
                            <line x1="3" y1="10" x2="21" y2="10"/>
                        </svg>
                        History
                    </button>
                </div>
                <div class="tabs-actions">
                    <?php if (!empty($currentAccess) && $current_tab == 'my-access'): ?>
                        <div class="view-toggle">
                            <button class="view-toggle-btn active" data-view="grid">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <rect x="3" y="3" width="7" height="7"/>
                                    <rect x="14" y="3" width="7" height="7"/>
                                    <rect x="14" y="14" width="7" height="7"/>
                                    <rect x="3" y="14" width="7" height="7"/>
                                </svg>
                                Grid
                            </button>
                            <button class="view-toggle-btn" data-view="table">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <rect x="3" y="3" width="18" height="18" rx="2" ry="2"/>
                                    <line x1="3" y1="9" x2="21" y2="9"/>
                                    <line x1="9" y1="21" x2="9" y2="9"/>
                                </svg>
                                Table
                            </button>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Tab 1: My Access -->
        <div id="my-access" class="tab-content <?php echo $current_tab == 'my-access' ? 'active' : ''; ?>">
            <?php if (empty($currentAccess)): ?>
                <div class="empty-state card">
                    <div class="empty-icon">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                        </svg>
                    </div>
                    <h3>No Active eBook Access</h3>
                    <p>You don't have any active eBook access. Browse the library to request access to digital books.</p>
                    <button class="btn-primary" onclick="switchTab('browse')">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="11" cy="11" r="8"/>
                            <path d="m21 21-4.35-4.35"/>
                        </svg>
                        Browse eBooks
                    </button>
                </div>
            <?php else: ?>
                <!-- Grid View -->
                <div id="gridView" class="ebooks-grid-view">
                    <div class="grid-container" id="ebooksGrid">
                        <?php foreach ($currentAccess as $access): ?>
                            <?php
                            $badgeClass = 'status-borrowed';
                            $badgeText = 'Active';
                            if ($access['access_status'] === 'expiring_today') {
                                $badgeClass = 'status-overdue';
                                $badgeText = 'Expires Today';
                            } elseif ($access['access_status'] === 'expiring_soon') {
                                $badgeClass = 'status-due-soon';
                                $badgeText = 'Expiring Soon';
                            }
                            
                            // Get cover image URL
                            $coverImage = '';
                            if ($access['cover_image']) {
                                $coverImage = '../uploads/ebook_covers/' . htmlspecialchars($access['cover_image']);
                            }
                            
                            // Calculate days remaining for display
                            $daysText = '';
                            if ($access['days_remaining'] > 0) {
                                $daysText = $access['days_remaining'] . ' day' . ($access['days_remaining'] > 1 ? 's' : '') . ' left';
                            } else {
                                $daysText = 'Expires today';
                            }
                            ?>
                            
                            <div class="ebook-card-grid" 
                                 data-ebook-id="<?php echo $access['id']; ?>"
                                 data-status="<?php echo $access['access_status']; ?>"
                                 data-category="<?php echo htmlspecialchars($access['category_id'] ?? ''); ?>">
                                <div class="ebook-card-header">
                                    <div class="ebook-status <?php echo $badgeClass; ?>">
                                        <?php echo $badgeText; ?>
                                    </div>
                                </div>
                                
                                <div class="ebook-card-image">
                                    <?php if ($coverImage): ?>
                                        <img src="<?php echo $coverImage; ?>" 
                                             alt="<?php echo htmlspecialchars($access['title']); ?>"
                                             onerror="this.src='../assets/default-book-cover.png'">
                                    <?php else: ?>
                                        <div class="ebook-cover-placeholder">
                                            <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                                            </svg>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="ebook-card-content">
                                    <h4 class="ebook-title"><?php echo htmlspecialchars($access['title'] ?? 'Unknown Title'); ?></h4>
                                    <p class="ebook-author"><?php echo htmlspecialchars($access['author'] ?? 'Unknown Author'); ?></p>
                                    
                                    <div class="ebook-meta">
                                        <div class="meta-item">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <rect x="3" y="5" width="18" height="14" rx="2" ry="2"/>
                                                <path d="M7 10h10"/>
                                                <path d="M7 14h4"/>
                                            </svg>
                                            <?php echo strtoupper(htmlspecialchars($access['file_format'] ?? 'PDF')); ?>
                                        </div>
                                        <div class="meta-item">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                                                <circle cx="12" cy="10" r="3"/>
                                            </svg>
                                            <?php echo htmlspecialchars($access['category_name'] ?? 'General'); ?>
                                        </div>
                                    </div>
                                    
                                    <div class="access-dates">
                                        <div class="date-item">
                                            <div class="date-label">Access Granted</div>
                                            <div class="date-value"><?php echo date('M d, Y', strtotime($access['access_start_date'])); ?></div>
                                        </div>
                                        <div class="date-item">
                                            <div class="date-label">Expires</div>
                                            <div class="date-value <?php echo in_array($access['access_status'], ['expiring_today', 'expiring_soon']) ? 'text-danger' : ''; ?>">
                                                <?php echo date('M d, Y', strtotime($access['access_expiry_date'])); ?>
                                                <?php if ($access['access_status'] === 'expiring_today'): ?>
                                                    <br><small class="text-danger">⚠️ Expires today!</small>
                                                <?php elseif ($access['access_status'] === 'expiring_soon'): ?>
                                                    <br><small class="text-warning">⚠️ Expiring soon!</small>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="ebook-footer">
                                        <div class="days-remaining">
                                            <?php if ($access['access_status'] === 'expiring_today'): ?>
                                                <span class="text-danger">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <circle cx="12" cy="12" r="10"/>
                                                        <line x1="12" y1="8" x2="12" y2="12"/>
                                                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                                                    </svg>
                                                    <?php echo $daysText; ?>
                                                </span>
                                            <?php elseif ($access['access_status'] === 'expiring_soon'): ?>
                                                <span class="text-warning">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <circle cx="12" cy="12" r="10"/>
                                                        <line x1="12" y1="8" x2="12" y2="12"/>
                                                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                                                    </svg>
                                                    <?php echo $daysText; ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="text-success">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                                        <polyline points="22 4 12 14.01 9 11.01"/>
                                                    </svg>
                                                    <?php echo $daysText; ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        
                                        <div class="ebook-actions">
                                            <a href="read_ebook.php?id=<?php echo $access['ebook_id']; ?>" 
                                               class="btn-details">
                                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/>
                                                    <circle cx="12" cy="12" r="3"/>
                                                </svg>
                                                Read
                                            </a>
                                            
                                            <?php if ($access['allow_download']): ?>
                                                <a href="read_ebook.php?id=<?php echo $access['ebook_id']; ?>&download=1" 
                                                   class="btn-extend"
                                                   onclick="return confirm('Download this eBook?')">
                                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                                        <polyline points="7 10 12 15 17 10"/>
                                                        <line x1="12" y1="15" x2="12" y2="3"/>
                                                    </svg>
                                                    Download
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Table View -->
                <div id="tableView" class="ebooks-table-view" style="display: none;">
                    <div class="table-responsive">
                        <table class="ebooks-table" id="ebooksTable">
                            <thead>
                                <tr>
                                    <th>eBook Title</th>
                                    <th>Author</th>
                                    <th>Format</th>
                                    <th>Category</th>
                                    <th>Access Start</th>
                                    <th>Access Expiry</th>
                                    <th>Status</th>
                                    <th>Days Left</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($currentAccess as $access): ?>
                                    <?php
                                    $badgeClass = 'status-borrowed';
                                    $badgeText = 'Active';
                                    if ($access['access_status'] === 'expiring_today') {
                                        $badgeClass = 'status-overdue';
                                        $badgeText = 'Expires Today';
                                    } elseif ($access['access_status'] === 'expiring_soon') {
                                        $badgeClass = 'status-due-soon';
                                        $badgeText = 'Expiring Soon';
                                    }
                                    
                                    // Get cover image URL
                                    $coverImage = '';
                                    if ($access['cover_image']) {
                                        $coverImage = '../uploads/ebook_covers/' . htmlspecialchars($access['cover_image']);
                                    }
                                    
                                    $daysText = '';
                                    if ($access['days_remaining'] > 0) {
                                        $daysText = $access['days_remaining'] . ' day' . ($access['days_remaining'] > 1 ? 's' : '') . ' left';
                                    } else {
                                        $daysText = 'Expires today';
                                    }
                                    ?>
                                    <tr data-ebook-id="<?php echo $access['id']; ?>"
                                        data-status="<?php echo $access['access_status']; ?>"
                                        data-category="<?php echo htmlspecialchars($access['category_id'] ?? ''); ?>">
                                        <td>
                                            <div class="ebook-title-cell">
                                                <div class="ebook-cover-small">
                                                    <?php if ($coverImage): ?>
                                                        <img src="<?php echo $coverImage; ?>" 
                                                             alt="<?php echo htmlspecialchars($access['title'] ?? 'Unknown'); ?>"
                                                             onerror="this.src='../assets/default-book-cover.png'">
                                                    <?php else: ?>
                                                        <div class="ebook-cover-placeholder-sm">
                                                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                                <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                                                            </svg>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                                <span><?php echo htmlspecialchars($access['title'] ?? 'Unknown Title'); ?></span>
                                            </div>
                                        </td>
                                        <td><?php echo htmlspecialchars($access['author'] ?? 'Unknown Author'); ?></td>
                                        <td><?php echo strtoupper(htmlspecialchars($access['file_format'] ?? 'PDF')); ?></td>
                                        <td><?php echo htmlspecialchars($access['category_name'] ?? 'General'); ?></td>
                                        <td><?php echo date('M d, Y', strtotime($access['access_start_date'])); ?></td>
                                        <td class="<?php echo in_array($access['access_status'], ['expiring_today', 'expiring_soon']) ? 'text-danger' : ''; ?>">
                                            <?php echo date('M d, Y', strtotime($access['access_expiry_date'])); ?>
                                        </td>
                                        <td>
                                            <span class="status-badge <?php echo $badgeClass; ?>">
                                                <?php echo $badgeText; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($access['access_status'] === 'expiring_today'): ?>
                                                <span class="text-danger">
                                                    <?php echo $daysText; ?>
                                                </span>
                                            <?php elseif ($access['access_status'] === 'expiring_soon'): ?>
                                                <span class="text-warning">
                                                    <?php echo $daysText; ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="text-success">
                                                    <?php echo $daysText; ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="table-actions">
                                                <a href="read_ebook.php?id=<?php echo $access['ebook_id']; ?>" 
                                                   class="btn-details-sm">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/>
                                                        <circle cx="12" cy="12" r="3"/>
                                                    </svg>
                                                    Read
                                                </a>
                                                
                                                <?php if ($access['allow_download']): ?>
                                                    <a href="read_ebook.php?id=<?php echo $access['ebook_id']; ?>&download=1" 
                                                       class="btn-extend-sm"
                                                       onclick="return confirm('Download this eBook?')">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                                            <polyline points="7 10 12 15 17 10"/>
                                                            <line x1="12" y1="15" x2="12" y2="3"/>
                                                        </svg>
                                                        Download
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Tab 2: Browse eBooks -->
        <div id="browse" class="tab-content <?php echo $current_tab == 'browse' ? 'active' : ''; ?>">
            <div class="filters-section card">
                <div class="filters-header">
                    <h3>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M3 6h18M7 12h10M10 18h4"/>
                        </svg>
                        Browse & Filter eBooks
                    </h3>
                </div>
                
                <div class="filters-grid">
                    <form method="GET" class="filter-form">
                        <input type="hidden" name="tab" value="browse">
                        
                        <div class="filter-group">
                            <label for="searchFilter" class="filter-label">Search</label>
                            <div class="search-input-group">
                                <div class="search-icon">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="11" cy="11" r="8"/>
                                        <path d="m21 21-4.35-4.35"/>
                                    </svg>
                                </div>
                                <input type="text" 
                                       name="search" 
                                       id="searchFilter" 
                                       placeholder="Search by title, author, or ISBN..." 
                                       class="search-input"
                                       value="<?php echo htmlspecialchars($search); ?>">
                            </div>
                        </div>
                        
                        <div class="filter-group">
                            <label for="categoryFilter" class="filter-label">Category</label>
                            <select name="category" id="categoryFilter" class="form-select">
                                <option value="">All Categories</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo $cat['id']; ?>" 
                                        <?php echo $category == $cat['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($cat['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="filter-group">
                            <label for="accessTypeFilter" class="filter-label">Access Type</label>
                            <select name="access_type" id="accessTypeFilter" class="form-select">
                                <option value="">All Access Types</option>
                                <option value="free" <?php echo $access_type == 'free' ? 'selected' : ''; ?>>Free Access</option>
                                <option value="restricted" <?php echo $access_type == 'restricted' ? 'selected' : ''; ?>>Restricted Access</option>
                            </select>
                        </div>
                        
                        <div class="filter-group">
                            <label class="filter-label" style="visibility: hidden;">Actions</label>
                            <div class="filter-actions">
                                <button type="submit" class="btn-primary">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="11" cy="11" r="8"/>
                                        <path d="m21 21-4.35-4.35"/>
                                    </svg>
                                    Search
                                </button>
                                <a href="student_ebooks.php?tab=browse" class="btn-secondary">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M3 6h18M3 12h18M3 18h18"/>
                                    </svg>
                                    Reset
                                </a>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
            
            <div class="browse-ebooks-grid">
                <?php if (empty($ebooks)): ?>
                    <div class="empty-state card">
                        <div class="empty-icon">
                            <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="11" cy="11" r="8"/>
                                <path d="m21 21-4.35-4.35"/>
                            </svg>
                        </div>
                        <h3>No eBooks Found</h3>
                        <p>Try adjusting your search criteria or reset the filters.</p>
                        <a href="student_ebooks.php?tab=browse" class="btn-secondary">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M3 6h18M3 12h18M3 18h18"/>
                            </svg>
                            Reset Filters
                        </a>
                    </div>
                <?php else: ?>
                    <div class="grid-container" id="browseEbooksGrid">
                        <?php foreach ($ebooks as $ebook): ?>
                            <?php
                            // Get cover image URL
                            $coverImage = '';
                            if ($ebook['cover_image']) {
                                $coverImage = '../uploads/ebook_covers/' . htmlspecialchars($ebook['cover_image']);
                            }
                            
                            // Determine access status
                            $accessStatus = '';
                            $accessBadge = '';
                            $actionBtn = '';
                            $requestDisabled = false;
                            
                            if ($ebook['has_access'] || $ebook['access_type'] == 'free') {
                                $accessStatus = 'accessible';
                                $accessBadge = '<div class="ebook-access-badge status-returned">Available</div>';
                                $actionBtn = '
                                    <a href="read_ebook.php?id=' . $ebook['id'] . '" 
                                       class="btn-details btn-block">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/>
                                            <circle cx="12" cy="12" r="3"/>
                                        </svg>
                                        ' . ($ebook['access_type'] == 'free' ? 'Read Free' : 'Read Now') . '
                                    </a>';
                                
                                if ($ebook['allow_download'] && ($ebook['has_access'] || $ebook['access_type'] == 'free')) {
                                    $actionBtn .= '
                                        <a href="read_ebook.php?id=' . $ebook['id'] . '&download=1" 
                                           class="btn-extend btn-block mt-2"
                                           onclick="return confirm(\'Download this eBook?\')">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                                <polyline points="7 10 12 15 17 10"/>
                                                <line x1="12" y1="15" x2="12" y2="3"/>
                                            </svg>
                                            Download
                                        </a>';
                                }
                            } else {
                                if ($ebook['last_request_status'] == 'pending') {
                                    $accessStatus = 'pending';
                                    $accessBadge = '<div class="ebook-access-badge status-pending">Request Pending</div>';
                                    $actionBtn = '
                                        <button class="btn-secondary btn-block" disabled style="cursor: not-allowed;">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M12 2v6m0 4.01V12m0 8a8 8 0 1 1 0-16 8 8 0 0 1 0 16Z"/>
                                            </svg>
                                            Pending Approval
                                        </button>';
                                    $requestDisabled = true;
                                } elseif ($ebook['last_request_status'] == 'rejected') {
                                    $accessStatus = 'rejected';
                                    $accessBadge = '<div class="ebook-access-badge status-overdue">Request Rejected</div>';
                                    $actionBtn = '
                                        <form method="POST" class="w-100 request-access-form" data-ebook-id="' . $ebook['id'] . '">
                                            <input type="hidden" name="ebook_id" value="' . $ebook['id'] . '">
                                            <button type="submit" name="request_access" 
                                                    class="btn-warning btn-block request-access-btn">
                                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <path d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2Zm10-10V7a4 4 0 0 0-8 0v4h8Z"/>
                                                </svg>
                                                Request Again
                                            </button>
                                        </form>';
                                } else {
                                    $accessStatus = 'restricted';
                                    $accessBadge = '<div class="ebook-access-badge status-due-soon">Restricted Access</div>';
                                    $actionBtn = '
                                        <form method="POST" class="w-100 request-access-form" data-ebook-id="' . $ebook['id'] . '">
                                            <input type="hidden" name="ebook_id" value="' . $ebook['id'] . '">
                                            <button type="submit" name="request_access" 
                                                    class="btn-warning btn-block request-access-btn">
                                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <path d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2Zm10-10V7a4 4 0 0 0-8 0v4h8Z"/>
                                                </svg>
                                                Request Access
                                            </button>
                                        </form>';
                                }
                            }
                            ?>
                            
                            <div class="ebook-browse-card" 
                                 data-ebook-id="<?php echo $ebook['id']; ?>"
                                 data-category="<?php echo htmlspecialchars($ebook['category_id'] ?? ''); ?>"
                                 data-access-type="<?php echo htmlspecialchars($ebook['access_type']); ?>"
                                 data-access-status="<?php echo $accessStatus; ?>"
                                 data-request-disabled="<?php echo $requestDisabled ? 'true' : 'false'; ?>">
                                <div class="ebook-browse-header">
                                    <?php echo $accessBadge; ?>
                                </div>
                                
                                <div class="ebook-browse-image" onclick="showEbookDetails(<?php echo htmlspecialchars(json_encode($ebook)); ?>)">
                                    <?php if ($coverImage): ?>
                                        <img src="<?php echo $coverImage; ?>" 
                                             alt="<?php echo htmlspecialchars($ebook['title']); ?>"
                                             onerror="this.src='../assets/default-book-cover.png'">
                                    <?php else: ?>
                                        <div class="ebook-cover-placeholder">
                                            <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                                            </svg>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="ebook-browse-content">
                                    <h4 class="ebook-browse-title" onclick="showEbookDetails(<?php echo htmlspecialchars(json_encode($ebook)); ?>)">
                                        <?php echo htmlspecialchars($ebook['title'] ?? 'Unknown Title'); ?>
                                    </h4>
                                    <p class="ebook-browse-author" onclick="showEbookDetails(<?php echo htmlspecialchars(json_encode($ebook)); ?>)">
                                        <?php echo htmlspecialchars($ebook['author'] ?? 'Unknown Author'); ?>
                                    </p>
                                    
                                    <div class="ebook-browse-meta">
                                        <div class="meta-item">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <rect x="3" y="5" width="18" height="14" rx="2" ry="2"/>
                                                <path d="M7 10h10"/>
                                                <path d="M7 14h4"/>
                                            </svg>
                                            <?php echo strtoupper(htmlspecialchars($ebook['file_format'] ?? 'PDF')); ?>
                                        </div>
                                        <div class="meta-item">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                                                <circle cx="12" cy="10" r="3"/>
                                            </svg>
                                            <?php echo htmlspecialchars($ebook['category_name'] ?? 'General'); ?>
                                        </div>
                                    </div>
                                    
                                    <div class="ebook-browse-stats">
                                        <div class="stat-item">
                                            <div class="stat-label">
                                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                                    <circle cx="12" cy="12" r="3"/>
                                                </svg>
                                                Views
                                            </div>
                                            <div class="stat-value"><?php echo number_format($ebook['view_count']); ?></div>
                                        </div>
                                        <div class="stat-item">
                                            <div class="stat-label">
                                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                                    <polyline points="7 10 12 15 17 10"/>
                                                    <line x1="12" y1="15" x2="12" y2="3"/>
                                                </svg>
                                                Downloads
                                            </div>
                                            <div class="stat-value"><?php echo number_format($ebook['download_count']); ?></div>
                                        </div>
                                    </div>
                                    
                                    <div class="ebook-browse-actions">
                                        <?php echo $actionBtn; ?>
                                        
                                        <button class="btn-secondary btn-block mt-2" 
                                                onclick="showEbookDetails(<?php echo htmlspecialchars(json_encode($ebook)); ?>)">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <circle cx="12" cy="12" r="10"/>
                                                <line x1="12" y1="16" x2="12" y2="12"/>
                                                <line x1="12" y1="8" x2="12.01" y2="8"/>
                                            </svg>
                                            Details
                                        </button>
                                        
                                        <?php if (!$ebook['has_access'] && $ebook['access_type'] == 'restricted' && !in_array($ebook['last_request_status'], ['pending', 'rejected'])): ?>
                                            <small class="text-muted mt-2" style="display: block; text-align: center;">
                                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                                                    <line x1="16" y1="2" x2="16" y2="6"/>
                                                    <line x1="8" y1="2" x2="8" y2="6"/>
                                                    <line x1="3" y1="10" x2="21" y2="10"/>
                                                </svg>
                                                Access duration: <?php echo $ebook['access_duration_days']; ?> days upon approval
                                            </small>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Tab 3: My Requests -->
        <div id="requests" class="tab-content <?php echo $current_tab == 'requests' ? 'active' : ''; ?>">
            <?php if (empty($pendingRequests)): ?>
                <div class="empty-state card">
                    <div class="empty-icon">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 8v4l3 3"/>
                            <circle cx="12" cy="12" r="10"/>
                        </svg>
                    </div>
                    <h3>No Pending Requests</h3>
                    <p>You don't have any pending eBook access requests.</p>
                    <button class="btn-primary" onclick="switchTab('browse')">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="11" cy="11" r="8"/>
                            <path d="m21 21-4.35-4.35"/>
                        </svg>
                        Browse eBooks
                    </button>
                </div>
            <?php else: ?>
                <div class="requests-grid">
                    <?php foreach ($pendingRequests as $request): ?>
                        <div class="request-card card">
                            <div class="request-header">
                                <h4><?php echo htmlspecialchars($request['title']); ?></h4>
                                <span class="status-badge status-pending">Pending</span>
                            </div>
                            <div class="request-content">
                                <div class="request-details">
                                    <div class="detail-item">
                                        <div class="detail-label">Author:</div>
                                        <div class="detail-value"><?php echo htmlspecialchars($request['author']); ?></div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Requested:</div>
                                        <div class="detail-value"><?php echo date('M d, Y h:i A', strtotime($request['request_date'])); ?></div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Status:</div>
                                        <div class="detail-value">Awaiting librarian approval</div>
                                    </div>
                                </div>
                                <div class="request-message">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M12 8v4l3 3"/>
                                        <circle cx="12" cy="12" r="10"/>
                                    </svg>
                                    Your request is being processed. You'll be notified when it's approved.
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Tab 4: History -->
        <div id="history" class="tab-content <?php echo $current_tab == 'history' ? 'active' : ''; ?>">
            <?php if (empty($expiredAccess)): ?>
                <div class="empty-state card">
                    <div class="empty-icon">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 8v4l3 3"/>
                            <circle cx="12" cy="12" r="10"/>
                        </svg>
                    </div>
                    <h3>No Expired Access</h3>
                    <p>You don't have any expired eBook access.</p>
                    <button class="btn-primary" onclick="switchTab('browse')">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="11" cy="11" r="8"/>
                            <path d="m21 21-4.35-4.35"/>
                        </svg>
                        Browse eBooks
                    </button>
                </div>
            <?php else: ?>
                <div class="history-grid">
                    <?php foreach ($expiredAccess as $access): ?>
                        <?php
                        // Get cover image URL
                        $coverImage = '';
                        if ($access['cover_image']) {
                            $coverImage = '../uploads/ebook_covers/' . htmlspecialchars($access['cover_image']);
                        }
                        
                        // Calculate access duration
                        $start = strtotime($access['access_start_date']);
                        $end = strtotime($access['access_expiry_date']);
                        $days = ($end - $start) / (60 * 60 * 24);
                        ?>
                        
                        <div class="history-card card">
                            <div class="history-header">
                                <h4><?php echo htmlspecialchars($access['title']); ?></h4>
                                <span class="status-badge status-expired">Expired</span>
                            </div>
                            
                            <div class="history-content">
                                <div class="history-cover" onclick="showEbookDetails(<?php echo htmlspecialchars(json_encode($access)); ?>)">
                                    <?php if ($coverImage): ?>
                                        <img src="<?php echo $coverImage; ?>" 
                                             alt="<?php echo htmlspecialchars($access['title']); ?>"
                                             onerror="this.src='../assets/default-book-cover.png'">
                                    <?php else: ?>
                                        <div class="ebook-cover-placeholder-sm">
                                            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                                            </svg>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="history-details">
                                    <div class="detail-item">
                                        <div class="detail-label">Author:</div>
                                        <div class="detail-value"><?php echo htmlspecialchars($access['author']); ?></div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Access Duration:</div>
                                        <div class="detail-value"><?php echo $days; ?> day<?php echo $days > 1 ? 's' : ''; ?></div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Access Period:</div>
                                        <div class="detail-value">
                                            <?php echo date('M d, Y', strtotime($access['access_start_date'])); ?> - 
                                            <?php echo date('M d, Y', strtotime($access['access_expiry_date'])); ?>
                                        </div>
                                    </div>
                                    <div class="detail-item">
                                        <div class="detail-label">Expired:</div>
                                        <div class="detail-value text-danger">
                                            <?php echo date('M d, Y', strtotime($access['access_expiry_date'])); ?>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="history-actions">
                                    <?php if ($access['access_type'] == 'restricted'): ?>
                                        <form method="POST" style="width: 100%;" class="request-access-form" data-ebook-id="<?php echo $access['ebook_id']; ?>">
                                            <input type="hidden" name="ebook_id" value="<?php echo $access['ebook_id']; ?>">
                                            <button type="submit" name="request_access" 
                                                    class="btn-warning btn-block request-access-btn">
                                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <path d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2Zm10-10V7a4 4 0 0 0-8 0v4h8Z"/>
                                                </svg>
                                                Request Again
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <a href="read_ebook.php?id=<?php echo $access['ebook_id']; ?>" 
                                           class="btn-primary btn-block">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/>
                                                <circle cx="12" cy="12" r="3"/>
                                            </svg>
                                            Read Again
                                        </a>
                                    <?php endif; ?>
                                    
                                    <button class="btn-secondary btn-block mt-2" 
                                            onclick="showEbookDetails(<?php echo htmlspecialchars(json_encode($access)); ?>)">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                            <circle cx="12" cy="12" r="10"/>
                                            <line x1="12" y1="16" x2="12" y2="12"/>
                                            <line x1="12" y1="8" x2="12.01" y2="8"/>
                                        </svg>
                                        Details
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- eBook Details Modal -->
<div id="ebookDetailsModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 class="modal-title">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                </svg>
                eBook Details
            </h2>
            <button class="modal-close" onclick="closeEbookDetailsModal()">&times;</button>
        </div>
        <div class="modal-body">
            <div id="ebookDetailsContent" class="details-content">
                <!-- Details will be loaded here -->
                <div class="loading-spinner">
                    <div class="spinner"></div>
                    <p>Loading eBook details...</p>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeEbookDetailsModal()">Close</button>
        </div>
    </div>
</div>

<script>
// Global variables
let currentTab = '<?php echo $current_tab; ?>';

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
            month: 'short',
            day: 'numeric'
        });
    } catch (e) {
        return dateString;
    }
}

// Tab switching
function switchTab(tabName, event) {
    // Remove active class from all tabs
    document.querySelectorAll('.tab-btn').forEach(tab => {
        tab.classList.remove('active');
    });
    
    // Remove active class from all tab contents
    document.querySelectorAll('.tab-content').forEach(tab => {
        tab.classList.remove('active');
    });
    
    // Add active class to clicked tab
    if (event) {
        event.target.classList.add('active');
    } else {
        // Find the tab button and activate it
        document.querySelector(`.tab-btn[data-tab="${tabName}"]`).classList.add('active');
    }
    
    // Show selected tab content
    document.getElementById(tabName).classList.add('active');
    
    // Update URL without reloading
    history.pushState(null, '', `?tab=${tabName}`);
    
    currentTab = tabName;
}

// View toggle for My Access tab
document.querySelectorAll('.view-toggle-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        const view = this.getAttribute('data-view');
        
        document.querySelectorAll('.view-toggle-btn').forEach(b => b.classList.remove('active'));
        this.classList.add('active');
        
        if (view === 'grid') {
            document.getElementById('gridView').style.display = 'block';
            document.getElementById('tableView').style.display = 'none';
        } else {
            document.getElementById('gridView').style.display = 'none';
            document.getElementById('tableView').style.display = 'block';
        }
    });
});

// Filter books in My Access tab
function filterEbooks() {
    if (currentTab !== 'my-access') return;
    
    const statusFilter = document.getElementById('statusFilter')?.value || 'all';
    const categoryFilter = document.getElementById('categoryFilter')?.value || '';
    const searchFilter = document.getElementById('searchFilter')?.value.toLowerCase() || '';
    
    // Filter grid view
    const gridCards = document.querySelectorAll('.ebook-card-grid');
    gridCards.forEach(card => {
        let show = true;
        const status = card.getAttribute('data-status');
        const category = card.getAttribute('data-category');
        const title = card.querySelector('.ebook-title').textContent.toLowerCase();
        const author = card.querySelector('.ebook-author').textContent.toLowerCase();
        
        // Status filter
        if (statusFilter !== 'all' && status !== statusFilter) {
            show = false;
        }
        
        // Category filter
        if (categoryFilter && category !== categoryFilter) {
            show = false;
        }
        
        // Search filter
        if (searchFilter && !title.includes(searchFilter) && !author.includes(searchFilter)) {
            show = false;
        }
        
        card.style.display = show ? 'block' : 'none';
    });
    
    // Filter table view
    const tableRows = document.querySelectorAll('#ebooksTable tbody tr');
    tableRows.forEach(row => {
        let show = true;
        const status = row.getAttribute('data-status');
        const category = row.getAttribute('data-category');
        const title = row.querySelector('td:nth-child(1)').textContent.toLowerCase();
        const author = row.querySelector('td:nth-child(2)').textContent.toLowerCase();
        
        // Status filter
        if (statusFilter !== 'all' && status !== statusFilter) {
            show = false;
        }
        
        // Category filter
        if (categoryFilter && category !== categoryFilter) {
            show = false;
        }
        
        // Search filter
        if (searchFilter && !title.includes(searchFilter) && !author.includes(searchFilter)) {
            show = false;
        }
        
        row.style.display = show ? '' : 'none';
    });
}

// Filter browse ebooks
function filterBrowseEbooks() {
    if (currentTab !== 'browse') return;
    
    const categoryFilter = document.getElementById('categoryFilter')?.value || '';
    const accessTypeFilter = document.getElementById('accessTypeFilter')?.value || '';
    const searchFilter = document.getElementById('searchFilter')?.value.toLowerCase() || '';
    
    const browseCards = document.querySelectorAll('.ebook-browse-card');
    browseCards.forEach(card => {
        let show = true;
        const category = card.getAttribute('data-category');
        const accessType = card.getAttribute('data-access-type');
        const accessStatus = card.getAttribute('data-access-status');
        const title = card.querySelector('.ebook-browse-title').textContent.toLowerCase();
        const author = card.querySelector('.ebook-browse-author').textContent.toLowerCase();
        
        // Category filter
        if (categoryFilter && category !== categoryFilter) {
            show = false;
        }
        
        // Access type filter
        if (accessTypeFilter) {
            if (accessTypeFilter === 'free' && accessType !== 'free') {
                show = false;
            } else if (accessTypeFilter === 'restricted' && accessType !== 'restricted') {
                show = false;
            }
        }
        
        // Search filter
        if (searchFilter && !title.includes(searchFilter) && !author.includes(searchFilter)) {
            show = false;
        }
        
        card.style.display = show ? 'block' : 'none';
    });
}

// eBook Details Modal
function showEbookDetails(ebookData) {
    const modal = document.getElementById('ebookDetailsModal');
    const content = document.getElementById('ebookDetailsContent');
    
    // Prepare cover image HTML
    let coverHtml = '';
    if (ebookData.cover_image) {
        const coverPath = '../uploads/ebook_covers/' + ebookData.cover_image;
        coverHtml = `
            <div class="ebook-cover-large">
                <img src="${coverPath}" alt="${escapeHtml(ebookData.title)}">
            </div>
        `;
    } else {
        coverHtml = `
            <div class="ebook-cover-large">
                <div class="ebook-cover-placeholder-large">
                    <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                    </svg>
                </div>
            </div>
        `;
    }
    
    // Prepare access status
    let accessStatusHtml = '';
    if (ebookData.has_access || ebookData.access_type === 'free') {
        accessStatusHtml = `
            <div class="detail-item">
                <span class="detail-label">Access Status:</span>
                <span class="detail-value status-badge status-returned">Available</span>
            </div>
        `;
    } else if (ebookData.last_request_status === 'pending') {
        accessStatusHtml = `
            <div class="detail-item">
                <span class="detail-label">Access Status:</span>
                <span class="detail-value status-badge status-pending">Request Pending</span>
            </div>
        `;
    } else if (ebookData.last_request_status === 'rejected') {
        accessStatusHtml = `
            <div class="detail-item">
                <span class="detail-label">Access Status:</span>
                <span class="detail-value status-badge status-overdue">Request Rejected</span>
            </div>
        `;
    } else {
        accessStatusHtml = `
            <div class="detail-item">
                <span class="detail-label">Access Status:</span>
                <span class="detail-value status-badge status-due-soon">Restricted</span>
            </div>
            ${ebookData.access_duration_days ? `
            <div class="detail-item">
                <span class="detail-label">Access Duration:</span>
                <span class="detail-value">${ebookData.access_duration_days} days upon approval</span>
            </div>
            ` : ''}
        `;
    }
    
    // Prepare days remaining if available
    let daysRemainingHtml = '';
    if (ebookData.days_remaining !== undefined) {
        daysRemainingHtml = `
            <div class="detail-item">
                <span class="detail-label">Days Remaining:</span>
                <span class="detail-value ${ebookData.days_remaining <= 0 ? 'text-danger' : (ebookData.days_remaining <= 3 ? 'text-warning' : 'text-success')}">
                    ${ebookData.days_remaining > 0 ? ebookData.days_remaining + ' days' : 'Access expired'}
                </span>
            </div>
        `;
    }
    
    // Prepare access period if available
    let accessPeriodHtml = '';
    if (ebookData.access_start_date && ebookData.access_expiry_date) {
        accessPeriodHtml = `
            <div class="detail-item">
                <span class="detail-label">Access Period:</span>
                <span class="detail-value">
                    ${formatDate(ebookData.access_start_date)} - ${formatDate(ebookData.access_expiry_date)}
                </span>
            </div>
        `;
    }
    
    // Determine action buttons
    let actionButtons = '';
    
    if (ebookData.has_access || ebookData.access_type === 'free') {
        actionButtons = `
            <a href="read_ebook.php?id=${ebookData.id || ebookData.ebook_id}" class="btn-primary">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/>
                    <circle cx="12" cy="12" r="3"/>
                </svg>
                ${ebookData.access_type === 'free' ? 'Read Free eBook' : 'Read eBook'}
            </a>
            ${ebookData.allow_download && (ebookData.has_access || ebookData.access_type === 'free') ? `
            <a href="read_ebook.php?id=${ebookData.id || ebookData.ebook_id}&download=1" 
               class="btn-extend"
               onclick="return confirm('Download this eBook?')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                    <polyline points="7 10 12 15 17 10"/>
                    <line x1="12" y1="15" x2="12" y2="3"/>
                </svg>
                Download eBook
            </a>
            ` : ''}
        `;
    } else if (!ebookData.has_access && ebookData.access_type === 'restricted' && !ebookData.last_request_status) {
        actionButtons = `
            <button type="button" onclick="requestAccessFromModal(${ebookData.id})" class="btn-warning">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2Zm10-10V7a4 4 0 0 0-8 0v4h8Z"/>
                </svg>
                Request Access
            </button>
        `;
    } else if (!ebookData.has_access && ebookData.access_type === 'restricted' && ebookData.last_request_status === 'rejected') {
        actionButtons = `
            <button type="button" onclick="requestAccessFromModal(${ebookData.id})" class="btn-warning">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2Zm10-10V7a4 4 0 0 0-8 0v4h8Z"/>
                </svg>
                Request Again
            </button>
        `;
    }
    
    const detailsHtml = `
        <div class="details-grid">
            <div class="detail-section">
                <h4>eBook Information</h4>
                ${coverHtml}
            </div>
            
            <div class="detail-section">
                <h4>Details</h4>
                <div class="detail-item">
                    <span class="detail-label">Title:</span>
                    <span class="detail-value">${escapeHtml(ebookData.title || 'N/A')}</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Author:</span>
                    <span class="detail-value">${escapeHtml(ebookData.author || 'N/A')}</span>
                </div>
                ${ebookData.isbn ? `
                <div class="detail-item">
                    <span class="detail-label">ISBN:</span>
                    <span class="detail-value">${escapeHtml(ebookData.isbn)}</span>
                </div>
                ` : ''}
                ${ebookData.category_name ? `
                <div class="detail-item">
                    <span class="detail-label">Category:</span>
                    <span class="detail-value">${escapeHtml(ebookData.category_name)}</span>
                </div>
                ` : ''}
                ${ebookData.publisher ? `
                <div class="detail-item">
                    <span class="detail-label">Publisher:</span>
                    <span class="detail-value">${escapeHtml(ebookData.publisher)}</span>
                </div>
                ` : ''}
                ${ebookData.year_published ? `
                <div class="detail-item">
                    <span class="detail-label">Year Published:</span>
                    <span class="detail-value">${ebookData.year_published}</span>
                </div>
                ` : ''}
                ${ebookData.file_format ? `
                <div class="detail-item">
                    <span class="detail-label">Format:</span>
                    <span class="detail-value">${ebookData.file_format.toUpperCase()}</span>
                </div>
                ` : ''}
                <div class="detail-item">
                    <span class="detail-label">Access Type:</span>
                    <span class="detail-value">${ebookData.access_type === 'free' ? 'Free Access' : 'Restricted Access'}</span>
                </div>
                ${accessStatusHtml}
                ${daysRemainingHtml}
                ${accessPeriodHtml}
                <div class="detail-item">
                    <span class="detail-label">Downloads Allowed:</span>
                    <span class="detail-value">${ebookData.allow_download ? 'Yes' : 'No'}</span>
                </div>
                ${ebookData.view_count !== undefined ? `
                <div class="detail-item">
                    <span class="detail-label">Total Views:</span>
                    <span class="detail-value">${ebookData.view_count.toLocaleString()}</span>
                </div>
                ` : ''}
                ${ebookData.download_count !== undefined ? `
                <div class="detail-item">
                    <span class="detail-label">Total Downloads:</span>
                    <span class="detail-value">${ebookData.download_count.toLocaleString()}</span>
                </div>
                ` : ''}
            </div>
            
            ${ebookData.description ? `
            <div class="detail-section full-width">
                <h4>Description</h4>
                <div class="description-box">
                    ${escapeHtml(ebookData.description)}
                </div>
            </div>
            ` : ''}
        </div>
        
        ${actionButtons ? `
        <div class="modal-actions" style="margin-top: 20px; padding-top: 20px; border-top: 1px solid var(--gray-200);">
            ${actionButtons}
        </div>
        ` : ''}
    `;
    
    content.innerHTML = detailsHtml;
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
}

function requestAccessFromModal(ebookId) {
    if (!confirm('Are you sure you want to request access to this eBook?')) {
        return;
    }
    
    // Create a form and submit it
    const form = document.createElement('form');
    form.method = 'POST';
    form.style.display = 'none';
    
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'ebook_id';
    input.value = ebookId;
    
    const submitInput = document.createElement('input');
    submitInput.type = 'hidden';
    submitInput.name = 'request_access';
    submitInput.value = '1';
    
    form.appendChild(input);
    form.appendChild(submitInput);
    document.body.appendChild(form);
    
    // Show loading state
    const modalContent = document.getElementById('ebookDetailsContent');
    modalContent.innerHTML = `
        <div class="loading-spinner">
            <div class="spinner"></div>
            <p>Submitting access request...</p>
        </div>
    `;
    
    form.submit();
}

function closeEbookDetailsModal() {
    const modal = document.getElementById('ebookDetailsModal');
    modal.style.display = 'none';
    document.body.style.overflow = 'auto';
}

// Handle form submission for request access buttons
function handleRequestAccess(event) {
    event.preventDefault();
    
    const form = event.target;
    const ebookId = form.querySelector('input[name="ebook_id"]').value;
    const button = form.querySelector('.request-access-btn');
    
    // Check if request is already pending
    const card = form.closest('.ebook-browse-card');
    if (card && card.getAttribute('data-request-disabled') === 'true') {
        return false;
    }
    
    if (!confirm('Are you sure you want to request access to this eBook?')) {
        return false;
    }
    
    // Disable button and show loading
    button.disabled = true;
    const originalHtml = button.innerHTML;
    button.innerHTML = `
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M12 2v6m0 4.01V12m0 8a8 8 0 1 1 0-16 8 8 0 0 1 0 16Z"/>
        </svg>
        Processing...
    `;
    
    // Submit the form
    form.submit();
    
    return false;
}

// Event Listeners
document.addEventListener('DOMContentLoaded', () => {
    // Check URL for tab parameter on load
    const urlParams = new URLSearchParams(window.location.search);
    const tabParam = urlParams.get('tab');
    if (tabParam && document.getElementById(tabParam)) {
        // Remove active class from all tabs
        document.querySelectorAll('.tab-btn').forEach(tab => {
            tab.classList.remove('active');
            if (tab.getAttribute('data-tab') === tabParam) {
                tab.classList.add('active');
            }
        });
        
        // Remove active class from all tab contents
        document.querySelectorAll('.tab-content').forEach(tab => {
            tab.classList.remove('active');
        });
        
        // Show selected tab content
        document.getElementById(tabParam).classList.add('active');
        currentTab = tabParam;
    }
    
    // Add click handlers for tab buttons
    document.querySelectorAll('.tab-btn').forEach(btn => {
        btn.addEventListener('click', function(event) {
            const tabName = this.getAttribute('data-tab');
            switchTab(tabName, event);
        });
    });
    
    // Add submit handlers for request access forms
    document.querySelectorAll('.request-access-form').forEach(form => {
        form.addEventListener('submit', handleRequestAccess);
    });
    
    // Close modal when clicking outside
    const modals = document.querySelectorAll('.modal');
    modals.forEach(modal => {
        window.addEventListener('click', function(event) {
            if (event.target === modal) {
                if (modal.id === 'ebookDetailsModal') {
                    closeEbookDetailsModal();
                }
            }
        });
    });
    
    // Close with Escape key
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            if (document.getElementById('ebookDetailsModal').style.display === 'block') {
                closeEbookDetailsModal();
            }
        }
    });
    
    // Add real-time filter for browse tab
    const browseSearch = document.getElementById('searchFilter');
    const browseCategory = document.getElementById('categoryFilter');
    const browseAccessType = document.getElementById('accessTypeFilter');
    
    if (browseSearch) {
        browseSearch.addEventListener('input', filterBrowseEbooks);
    }
    if (browseCategory) {
        browseCategory.addEventListener('change', filterBrowseEbooks);
    }
    if (browseAccessType) {
        browseAccessType.addEventListener('change', filterBrowseEbooks);
    }
    
    // Auto-refresh access status every minute
    setInterval(function() {
        if (currentTab === 'my-access') {
            // Update days remaining badges
            document.querySelectorAll('.days-remaining').forEach(element => {
                const text = element.textContent;
                const match = text.match(/(\d+)\s+day/);
                if (match) {
                    const days = parseInt(match[1]);
                    if (days > 0) {
                        // In a real app, this would fetch updated data from server
                        // For now, just update the display
                        if (days === 1) {
                            element.innerHTML = `
                                <span class="text-danger">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10"/>
                                        <line x1="12" y1="8" x2="12" y2="12"/>
                                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                                    </svg>
                                    Expires today
                                </span>
                            `;
                        } else if (days <= 3) {
                            element.innerHTML = `
                                <span class="text-warning">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="12" cy="12" r="10"/>
                                        <line x1="12" y1="8" x2="12" y2="12"/>
                                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                                    </svg>
                                    ${days - 1} day${days - 1 > 1 ? 's' : ''} left
                                </span>
                            `;
                        }
                    }
                }
            });
        }
    }, 60000); // Check every minute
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
    margin-bottom: 40px;
}

.header-content {
    margin-bottom: 20px;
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

/* Card Styles */
.card {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    margin-bottom: 24px;
    overflow: hidden;
}

/* Tabs Section */
.tabs-section {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    margin-bottom: 24px;
    overflow: hidden;
}

.tabs-header {
    padding: 20px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.tabs-navigation {
    display: flex;
    gap: 4px;
    background: var(--gray-100);
    padding: 4px;
    border-radius: var(--radius);
}

.tab-btn {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    background: transparent;
    border: none;
    border-radius: var(--radius-sm);
    font-size: 0.875rem;
    font-weight: 500;
    color: var(--gray-600);
    cursor: pointer;
    transition: var(--transition);
    white-space: nowrap;
}

.tab-btn:hover {
    color: var(--gray-800);
}

.tab-btn.active {
    background: white;
    color: var(--primary);
    box-shadow: var(--shadow-sm);
}

.tabs-actions {
    display: flex;
    align-items: center;
    gap: 16px;
}

.view-toggle {
    display: flex;
    gap: 4px;
    background: var(--gray-100);
    padding: 4px;
    border-radius: var(--radius);
}

.view-toggle-btn {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    background: transparent;
    border: none;
    border-radius: var(--radius-sm);
    font-size: 0.75rem;
    font-weight: 500;
    color: var(--gray-600);
    cursor: pointer;
    transition: var(--transition);
}

.view-toggle-btn.active {
    background: white;
    color: var(--primary);
    box-shadow: var(--shadow-sm);
}

.view-toggle-btn:hover:not(.active) {
    color: var(--gray-800);
}

/* Filters Section */
.filters-section {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    margin-bottom: 24px;
    overflow: hidden;
}

.filters-header {
    padding: 20px 24px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
}

.filters-header h3 {
    margin: 0;
    font-size: 1.25rem;
    color: var(--gray-800);
    display: flex;
    align-items: center;
    gap: 10px;
}

.filters-grid {
    padding: 24px;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 20px;
}

.filter-group {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.filter-label {
    font-weight: 500;
    color: var(--gray-700);
    font-size: 0.95rem;
}

.form-select {
    padding: 10px 16px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    background: white;
    color: var(--gray-800);
    font-size: 1rem;
    transition: var(--transition);
    width: 100%;
}

.form-select:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.search-input-group {
    position: relative;
}

.search-icon {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--gray-400);
}

.search-input {
    padding: 10px 16px 10px 40px;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    background: white;
    color: var(--gray-800);
    font-size: 1rem;
    transition: var(--transition);
    width: 100%;
}

.search-input:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.filter-actions {
    display: flex;
    gap: 8px;
    margin-top: 24px;
}

/* Tab Content */
.tab-content {
    display: none;
}

.tab-content.active {
    display: block;
}

/* Grid View for My Access */
.ebooks-grid-view {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    overflow: hidden;
}

.grid-container {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 24px;
    padding: 24px;
}

/* eBook Card Grid */
.ebook-card-grid {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    overflow: hidden;
    transition: var(--transition);
    display: flex;
    flex-direction: column;
}

.ebook-card-grid:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
    border-color: var(--primary);
}

.ebook-card-header {
    padding: 12px 16px;
    background: var(--gray-50);
    border-bottom: 1px solid var(--gray-200);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.ebook-status {
    padding: 4px 12px;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 600;
    color: white;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.ebook-card-image {
    height: 200px;
    background: var(--gray-100);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
}

.ebook-card-image img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
}

.ebook-cover-placeholder {
    width: 100%;
    height: 200px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--gray-100);
    color: var(--gray-400);
}

.ebook-card-content {
    padding: 20px;
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.ebook-title {
    margin: 0;
    font-size: 1.125rem;
    font-weight: 600;
    color: var(--gray-900);
    line-height: 1.3;
}

.ebook-author {
    margin: 0;
    color: var(--gray-600);
    font-size: 0.95rem;
}

.ebook-meta {
    display: flex;
    gap: 12px;
    margin-top: 8px;
}

.meta-item {
    display: flex;
    align-items: center;
    gap: 4px;
    font-size: 0.85rem;
    color: var(--gray-500);
    background: var(--gray-100);
    padding: 3px 8px;
    border-radius: 12px;
}

.access-dates {
    margin-top: 12px;
    padding-top: 12px;
    border-top: 1px solid var(--gray-200);
    display: grid;
    gap: 8px;
}

.date-item {
    display: flex;
    justify-content: space-between;
}

.date-label {
    font-size: 0.75rem;
    color: var(--gray-500);
}

.date-value {
    font-weight: 500;
    color: var(--gray-800);
    font-size: 0.875rem;
}

.ebook-footer {
    margin-top: auto;
    padding-top: 16px;
    border-top: 1px solid var(--gray-200);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.days-remaining {
    font-size: 0.875rem;
    font-weight: 500;
}

.ebook-actions {
    display: flex;
    gap: 8px;
    align-items: center;
}

/* Button Styles */
.btn-details {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    background: var(--gray-200);
    color: var(--gray-700);
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.btn-details:hover {
    background: var(--gray-300);
    transform: translateY(-1px);
}

.btn-extend {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    background: var(--primary);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.btn-extend:hover {
    background: var(--primary-dark);
    transform: translateY(-1px);
}

.btn-primary {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    background: var(--primary);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.btn-primary:hover {
    background: var(--primary-dark);
    transform: translateY(-1px);
}

.btn-secondary {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    background: var(--gray-200);
    color: var(--gray-700);
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.btn-secondary:hover {
    background: var(--gray-300);
    transform: translateY(-1px);
}

.btn-warning {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    background: var(--warning);
    color: white;
    border: none;
    border-radius: var(--radius);
    font-weight: 600;
    font-size: 0.875rem;
    cursor: pointer;
    transition: var(--transition);
}

.btn-warning:hover {
    background: #e0780a;
    transform: translateY(-1px);
}

.btn-block {
    display: block;
    width: 100%;
    text-align: center;
}

/* Table View */
.ebooks-table-view {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    overflow: hidden;
}

.table-responsive {
    overflow-x: auto;
}

.ebooks-table {
    width: 100%;
    border-collapse: collapse;
}

.ebooks-table thead {
    background: linear-gradient(135deg, var(--gray-50), white);
}

.ebooks-table th {
    padding: 16px;
    text-align: left;
    font-weight: 600;
    color: var(--gray-700);
    border-bottom: 2px solid var(--gray-200);
    white-space: nowrap;
}

.ebooks-table td {
    padding: 16px;
    border-bottom: 1px solid var(--gray-200);
    vertical-align: middle;
}

.ebooks-table tbody tr:hover {
    background: var(--gray-50);
}

.ebook-title-cell {
    display: flex;
    align-items: center;
    gap: 12px;
}

.ebook-cover-small {
    width: 40px;
    height: 60px;
    flex-shrink: 0;
    background: var(--gray-100);
    border-radius: 4px;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
}

.ebook-cover-small img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.ebook-cover-placeholder-sm {
    width: 40px;
    height: 60px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--gray-100);
    color: var(--gray-400);
    border-radius: 4px;
}

/* Status Badges */
.status-badge {
    display: inline-block;
    padding: 4px 12px;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.status-borrowed {
    background: #dbeafe;
    color: #1e40af;
}

.status-overdue {
    background: #fee2e2;
    color: #991b1b;
}

.status-due-soon {
    background: #fef3c7;
    color: #92400e;
}

.status-returned {
    background: #d1fae5;
    color: #065f46;
}

.status-pending {
    background: #fef3c7;
    color: #92400e;
}

.status-expired {
    background: #f3f4f6;
    color: #6b7280;
}

.ebook-access-badge {
    display: inline-block;
    padding: 4px 12px;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.table-actions {
    display: flex;
    gap: 8px;
    align-items: center;
}

.btn-details-sm {
    display: flex;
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
    text-decoration: none;
}

.btn-details-sm:hover {
    background: var(--gray-300);
}

.btn-extend-sm {
    padding: 6px 12px;
    background: var(--primary);
    color: white;
    border: none;
    border-radius: var(--radius-sm);
    font-size: 0.75rem;
    font-weight: 500;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.btn-extend-sm:hover {
    background: var(--primary-dark);
}

/* Text Colors */
.text-danger { color: var(--danger); }
.text-warning { color: var(--warning); }
.text-success { color: var(--success); }
.text-muted { color: var(--gray-500); }

/* Browse eBooks Grid */
.browse-ebooks-grid .grid-container {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 24px;
    padding: 20px 0;
}

.ebook-browse-card {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    overflow: hidden;
    transition: var(--transition);
    display: flex;
    flex-direction: column;
}

.ebook-browse-card:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
    border-color: var(--primary);
}

.ebook-browse-header {
    padding: 12px 16px;
    background: var(--gray-50);
    border-bottom: 1px solid var(--gray-200);
}

.ebook-browse-image {
    height: 180px;
    background: var(--gray-100);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    cursor: pointer;
}

.ebook-browse-image img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
}

.ebook-browse-content {
    padding: 20px;
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.ebook-browse-title {
    margin: 0;
    font-size: 1.125rem;
    font-weight: 600;
    color: var(--gray-900);
    line-height: 1.3;
    cursor: pointer;
    transition: var(--transition);
}

.ebook-browse-title:hover {
    color: var(--primary);
}

.ebook-browse-author {
    margin: 0;
    color: var(--gray-600);
    font-size: 0.95rem;
    cursor: pointer;
    transition: var(--transition);
}

.ebook-browse-author:hover {
    color: var(--gray-800);
}

.ebook-browse-meta {
    display: flex;
    gap: 12px;
    margin-top: 8px;
}

.ebook-browse-stats {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    margin-top: 12px;
    padding-top: 12px;
    border-top: 1px solid var(--gray-200);
}

.stat-item {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.stat-label {
    font-size: 0.75rem;
    color: var(--gray-500);
    display: flex;
    align-items: center;
    gap: 4px;
}

.stat-value {
    font-weight: 600;
    color: var(--gray-900);
    font-size: 0.875rem;
}

.ebook-browse-actions {
    margin-top: auto;
    padding-top: 16px;
    border-top: 1px solid var(--gray-200);
}

/* Requests Grid */
.requests-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));
    gap: 16px;
    margin-top: 20px;
}

.request-card {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    overflow: hidden;
}

.request-header {
    padding: 16px;
    border-bottom: 1px solid var(--gray-200);
    background: var(--gray-50);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.request-header h4 {
    margin: 0;
    font-size: 1.125rem;
    color: var(--gray-900);
    flex: 1;
}

.request-content {
    padding: 20px;
}

.request-details {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-bottom: 16px;
}

.detail-item {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
}

.detail-label {
    font-weight: 500;
    color: var(--gray-700);
    font-size: 0.9rem;
    flex: 1;
}

.detail-value {
    color: var(--gray-800);
    font-size: 0.9rem;
    flex: 2;
    text-align: right;
}

.request-message {
    padding: 12px;
    background: var(--gray-50);
    border-radius: var(--radius);
    font-size: 0.875rem;
    color: var(--gray-700);
    display: flex;
    align-items: center;
    gap: 8px;
    border: 1px solid var(--gray-200);
}

/* History Grid */
.history-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));
    gap: 16px;
    margin-top: 20px;
}

.history-card {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    overflow: hidden;
}

.history-header {
    padding: 16px;
    border-bottom: 1px solid var(--gray-200);
    background: var(--gray-50);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.history-header h4 {
    margin: 0;
    font-size: 1.125rem;
    color: var(--gray-900);
    flex: 1;
}

.history-content {
    padding: 20px;
    display: grid;
    grid-template-columns: 100px 1fr;
    gap: 20px;
}

.history-cover {
    width: 100px;
    height: 140px;
    border-radius: var(--radius-sm);
    overflow: hidden;
    background: var(--gray-100);
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
}

.history-cover img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.history-actions {
    grid-column: 1 / -1;
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid var(--gray-200);
}

/* Empty State */
.empty-state {
    padding: 80px 40px;
    text-align: center;
    background: white;
    border-radius: var(--radius-lg);
}

.empty-icon {
    color: var(--gray-300);
    margin-bottom: 24px;
}

.empty-state h3 {
    margin: 0 0 12px 0;
    color: var(--gray-700);
    font-size: 1.5rem;
}

.empty-state p {
    margin: 0 0 32px 0;
    color: var(--gray-500);
    max-width: 400px;
    margin-left: auto;
    margin-right: auto;
    line-height: 1.6;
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
    max-width: 800px;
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

/* Details Content */
.details-content {
    min-height: 200px;
}

.loading-spinner {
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

.details-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 24px;
}

.detail-section {
    background: var(--gray-50);
    border-radius: var(--radius);
    padding: 20px;
    border: 1px solid var(--gray-200);
}

.detail-section.full-width {
    grid-column: 1 / -1;
}

.detail-section h4 {
    margin: 0 0 16px 0;
    color: var(--gray-800);
    font-size: 1.125rem;
    border-bottom: 2px solid var(--gray-300);
    padding-bottom: 8px;
}

.detail-item {
    display: flex;
    justify-content: space-between;
    margin-bottom: 12px;
    align-items: flex-start;
}

.detail-item:last-child {
    margin-bottom: 0;
}

.description-box {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    padding: 16px;
    margin-top: 8px;
    font-size: 0.9rem;
    line-height: 1.6;
}

.ebook-cover-large {
    width: 100%;
    height: 280px;
    border-radius: var(--radius);
    overflow: hidden;
    background: var(--gray-100);
    margin-bottom: 20px;
}

.ebook-cover-large img {
    width: 100%;
    height: 100%;
    object-fit: contain;
}

.ebook-cover-placeholder-large {
    width: 100%;
    height: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--gray-300);
}

.modal-actions {
    margin-top: 20px;
    padding-top: 20px;
    border-top: 1px solid var(--gray-200);
}

/* Alert Styles */
.alert {
    padding: 12px 16px;
    border-radius: var(--radius);
    margin-bottom: 20px;
    border: 1px solid transparent;
    display: flex;
    align-items: center;
    gap: 8px;
}

.alert-success {
    background-color: #d1fae5;
    border-color: #a7f3d0;
    color: #065f46;
}

.alert-warning {
    background-color: #fef3c7;
    border-color: #fde68a;
    color: #92400e;
}

.alert-danger {
    background-color: #fee2e2;
    border-color: #fecaca;
    color: #991b1b;
}

.alert-info {
    background-color: #e0f2fe;
    border-color: #bae6fd;
    color: #0c4a6e;
}

/* Utility Classes */
.mt-2 { margin-top: 8px; }
.w-100 { width: 100%; }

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
    
    .header-stats {
        justify-content: center;
    }
    
    .stat-card {
        min-width: 120px;
    }
    
    .details-grid {
        grid-template-columns: 1fr;
    }
    
    .browse-ebooks-grid .grid-container {
        grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
    }
    
    .requests-grid,
    .history-grid {
        grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
    }
    
    .history-content {
        grid-template-columns: 1fr;
    }
    
    .history-cover {
        width: 100%;
        height: 200px;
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
    
    .filters-grid {
        grid-template-columns: 1fr;
    }
    
    .tabs-header {
        flex-direction: column;
        gap: 16px;
    }
    
    .tabs-actions {
        align-self: flex-start;
    }
    
    .grid-container {
        grid-template-columns: 1fr;
    }
    
    .browse-ebooks-grid .grid-container {
        grid-template-columns: 1fr;
    }
    
    .requests-grid,
    .history-grid {
        grid-template-columns: 1fr;
    }
    
    .history-content {
        grid-template-columns: 1fr;
    }
    
    .ebooks-table,
    .return-history-table {
        font-size: 0.875rem;
    }
    
    .ebooks-table th,
    .ebooks-table td,
    .return-history-table th,
    .return-history-table td {
        padding: 12px 8px;
    }
    
    .modal-content {
        width: 95%;
        margin: 20px auto;
        max-width: 95%;
    }
    
    .modal-header {
        padding: 20px 24px;
    }
    
    .modal-body {
        padding: 24px;
    }
    
    .modal-footer,
    .modal-actions {
        flex-direction: column;
    }
    
    .modal-footer .btn-secondary,
    .modal-actions .btn-primary,
    .modal-actions .btn-secondary {
        width: 100%;
    }
    
    .detail-item {
        flex-direction: column;
        gap: 4px;
    }
    
    .detail-label,
    .detail-value {
        text-align: left;
        width: 100%;
    }
    
    .ebook-actions,
    .history-actions,
    .table-actions,
    .ebook-browse-actions {
        flex-direction: column;
        gap: 8px;
    }
    
    .filter-actions {
        flex-direction: column;
    }
    
    .filter-actions .btn-primary,
    .filter-actions .btn-secondary {
        width: 100%;
    }
}

@media (max-width: 480px) {
    .header-title-row {
        flex-direction: column;
        gap: 16px;
    }
    
    .header-stats {
        justify-content: center;
    }
    
    .tabs-navigation {
        flex-direction: column;
    }
    
    .tab-btn {
        width: 100%;
        justify-content: center;
    }
    
    .btn-details,
    .btn-extend,
    .btn-details-sm,
    .btn-extend-sm {
        width: 100%;
        justify-content: center;
    }
}
</style>

<?php include __DIR__ . '/_footer.php'; ?>