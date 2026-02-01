<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_login();
require_role(['admin', 'librarian']);

$pdo = DB::conn();
$user = current_user();

// Generate CSRF token for the page
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$csrf_token = $_SESSION['csrf_token'] ?? '';
if (empty($csrf_token)) {
    $csrf_token = bin2hex(random_bytes(32));
    $_SESSION['csrf_token'] = $csrf_token;
}

// ========== Handle Access Request Actions ==========
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_type'])) {
    try {
        $action_type = $_POST['action_type'];
        $request_id = intval($_POST['request_id'] ?? 0);
        
        if (!$request_id) {
            throw new Exception('Invalid request ID');
        }
        
        // Get request details
        $stmt = $pdo->prepare('
            SELECT er.*, e.title as ebook_title, e.access_duration_days, 
                   p.name as patron_name, p.library_id
            FROM ebook_requests er
            JOIN ebooks e ON er.ebook_id = e.id
            JOIN patrons p ON er.patron_id = p.id
            WHERE er.id = ?
        ');
        $stmt->execute([$request_id]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$request) {
            throw new Exception('Access request not found');
        }
        
        if ($request['status'] !== 'pending') {
            throw new Exception('This request has already been processed');
        }
        
        switch ($action_type) {
            case 'approve':
                // Calculate access period
                $access_start_date = date('Y-m-d');
                $access_expiry_date = date('Y-m-d', strtotime("+{$request['access_duration_days']} days"));
                
                // Update request
                $update_stmt = $pdo->prepare('
                    UPDATE ebook_requests 
                    SET status = "approved",
                        approved_by = ?,
                        approved_at = NOW(),
                        access_start_date = ?,
                        access_expiry_date = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ');
                $update_stmt->execute([
                    $user['id'],
                    $access_start_date,
                    $access_expiry_date,
                    $request_id
                ]);
                
                // Create notification for patron
                $notification_stmt = $pdo->prepare('
                    INSERT INTO notifications (user_id, type, message, meta, is_read, created_at)
                    VALUES ((SELECT id FROM users WHERE patron_id = ?), "ebook_request_approved", ?, ?, 0, NOW())
                ');
                $notification_stmt->execute([
                    $request['patron_id'],
                    'Your ebook access request has been approved',
                    json_encode([
                        'request_id' => $request_id,
                        'ebook_id' => $request['ebook_id'],
                        'ebook_title' => $request['ebook_title'],
                        'access_start_date' => $access_start_date,
                        'access_expiry_date' => $access_expiry_date,
                        'duration_days' => $request['access_duration_days']
                    ])
                ]);
                
                // Log the action
                $logStmt = $pdo->prepare('
                    INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
                    VALUES (?, "approve", "ebook_requests", ?, ?, NOW())
                ');
                $logStmt->execute([
                    $user['id'],
                    $request_id,
                    json_encode([
                        'ebook_id' => $request['ebook_id'],
                        'ebook_title' => $request['ebook_title'],
                        'patron_id' => $request['patron_id']
                    ])
                ]);
                
                $message = "Access request approved successfully! The patron now has access for {$request['access_duration_days']} days.";
                break;
                
            case 'reject':
                $rejection_reason = trim($_POST['rejection_reason'] ?? '');
                
                if (empty($rejection_reason)) {
                    throw new Exception('Please provide a reason for rejection');
                }
                
                // Update request
                $update_stmt = $pdo->prepare('
                    UPDATE ebook_requests 
                    SET status = "rejected",
                        approved_by = ?,
                        approved_at = NOW(),
                        rejection_reason = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ');
                $update_stmt->execute([
                    $user['id'],
                    $rejection_reason,
                    $request_id
                ]);
                
                // Create notification for patron
                $notification_stmt = $pdo->prepare('
                    INSERT INTO notifications (user_id, type, message, meta, is_read, created_at)
                    VALUES ((SELECT id FROM users WHERE patron_id = ?), "ebook_request_rejected", ?, ?, 0, NOW())
                ');
                $notification_stmt->execute([
                    $request['patron_id'],
                    'Your ebook access request has been rejected',
                    json_encode([
                        'request_id' => $request_id,
                        'ebook_id' => $request['ebook_id'],
                        'ebook_title' => $request['ebook_title'],
                        'rejection_reason' => $rejection_reason
                    ])
                ]);
                
                // Log the action
                $logStmt = $pdo->prepare('
                    INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
                    VALUES (?, "reject", "ebook_requests", ?, ?, NOW())
                ');
                $logStmt->execute([
                    $user['id'],
                    $request_id,
                    json_encode([
                        'ebook_id' => $request['ebook_id'],
                        'ebook_title' => $request['ebook_title'],
                        'patron_id' => $request['patron_id'],
                        'rejection_reason' => $rejection_reason
                    ])
                ]);
                
                $message = "Access request rejected successfully.";
                break;
                
            default:
                throw new Exception('Invalid action');
        }
        
        // Return success response
        echo json_encode([
            'success' => true,
            'message' => $message,
            'action' => $action_type
        ]);
        exit;
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
        exit;
    }
}
// ========== END: Handle Access Request Actions ==========

// Handle modal data requests via AJAX
if (isset($_GET['modal']) && isset($_GET['ebook_id'])) {
    $ebook_id = intval($_GET['ebook_id']);
    $modal_type = $_GET['modal'];
    
    if ($modal_type === 'view') {
        // Get eBook details for view modal
        $stmt = $pdo->prepare('
            SELECT e.*, c.name as category_name, u.name as uploader_name 
            FROM ebooks e 
            LEFT JOIN ebook_categories c ON e.category_id = c.id 
            LEFT JOIN users u ON e.uploaded_by = u.id 
            WHERE e.id = ?
        ');
        $stmt->execute([$ebook_id]);
        $ebook = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($ebook) {
            echo json_encode([
                'success' => true,
                'data' => $ebook
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'eBook not found']);
        }
        exit;
    }
    
    if ($modal_type === 'edit') {
        // Get eBook details for edit modal
        $stmt = $pdo->prepare('
            SELECT e.*, c.name as category_name, u.name as uploader_name 
            FROM ebooks e 
            LEFT JOIN ebook_categories c ON e.category_id = c.id 
            LEFT JOIN users u ON e.uploaded_by = u.id 
            WHERE e.id = ?
        ');
        $stmt->execute([$ebook_id]);
        $ebook = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($ebook) {
            echo json_encode([
                'success' => true,
                'data' => $ebook
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'eBook not found']);
        }
        exit;
    }
}

// ========== Get Access Request Details for Modal ==========
if (isset($_GET['get_request']) && isset($_GET['request_id'])) {
    $request_id = intval($_GET['request_id']);
    
    $stmt = $pdo->prepare('
        SELECT er.*, 
               e.title as ebook_title, e.author, e.access_type, e.access_duration_days,
               e.view_only, e.allow_download, e.file_format,
               p.name as patron_name, p.library_id, p.email, p.department,
               u2.name as approver_name,
               DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining
        FROM ebook_requests er
        JOIN ebooks e ON er.ebook_id = e.id
        LEFT JOIN patrons p ON er.patron_id = p.id
        LEFT JOIN users u2 ON er.approved_by = u2.id
        WHERE er.id = ?
    ');
    $stmt->execute([$request_id]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($request) {
        // Get request history
        $history_stmt = $pdo->prepare('
            SELECT * FROM ebook_access_logs 
            WHERE ebook_id = ? AND patron_id = ?
            ORDER BY access_date DESC
            LIMIT 10
        ');
        $history_stmt->execute([$request['ebook_id'], $request['patron_id']]);
        $access_history = $history_stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $request['access_history'] = $access_history;
        
        echo json_encode([
            'success' => true,
            'data' => $request
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Request not found']);
    }
    exit;
}
// ========== END: Get Access Request Details ==========

// Handle update action via AJAX (for modal)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_ebook_modal'])) {
    try {
        $ebook_id = intval($_POST['ebook_id']);
        
        // Validate input
        $title = trim($_POST['title'] ?? '');
        $author = trim($_POST['author'] ?? '');
        $isbn = trim($_POST['isbn'] ?? '');
        $category_id = intval($_POST['category_id'] ?? 0);
        $publisher = trim($_POST['publisher'] ?? '');
        $year = intval($_POST['year_published'] ?? date('Y'));
        $description = trim($_POST['description'] ?? '');
        $access_type = $_POST['access_type'] ?? 'restricted';
        $access_duration = intval($_POST['access_duration_days'] ?? 7);
        $view_only = isset($_POST['view_only']) ? 1 : 0;
        $allow_download = isset($_POST['allow_download']) ? 1 : 0;
        $is_active = isset($_POST['is_active']) ? 1 : 0;
        
        if (empty($title) || empty($author)) {
            throw new Exception('Title and Author are required');
        }
        
        // Handle cover image update
        $cover_image = null;
        $stmt = $pdo->prepare('SELECT cover_image FROM ebooks WHERE id = ?');
        $stmt->execute([$ebook_id]);
        $current_ebook = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($current_ebook && !empty($current_ebook['cover_image'])) {
            $cover_image = $current_ebook['cover_image'];
        }
        
        // Handle file update
        $file_path = null;
        $file_format = null;
        $file_size = null;
        
        // Get current file info
        $file_stmt = $pdo->prepare('SELECT file_path, file_format, file_size FROM ebooks WHERE id = ?');
        $file_stmt->execute([$ebook_id]);
        $current_file = $file_stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($current_file) {
            $file_path = $current_file['file_path'];
            $file_format = $current_file['file_format'];
            $file_size = $current_file['file_size'];
        }
        
        // Update database
        $update_fields = [
            'title = ?', 'author = ?', 'isbn = ?', 'category_id = ?', 
            'publisher = ?', 'year_published = ?', 'description = ?',
            'access_type = ?', 'access_duration_days = ?', 'view_only = ?',
            'allow_download = ?', 'is_active = ?', 'updated_at = NOW()'
        ];
        
        $update_values = [
            $title, $author, $isbn ?: null, $category_id ?: null, 
            $publisher ?: null, $year ?: null, $description ?: null,
            $access_type, $access_duration, $view_only, $allow_download, $is_active
        ];
        
        if ($cover_image !== null) {
            $update_fields[] = 'cover_image = ?';
            $update_values[] = $cover_image ?: null;
        }
        
        $update_values[] = $ebook_id;
        
        $stmt = $pdo->prepare('
            UPDATE ebooks 
            SET ' . implode(', ', $update_fields) . '
            WHERE id = ?
        ');
        
        $stmt->execute($update_values);
        
        // Log the action
        $logStmt = $pdo->prepare('
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, "update", "ebooks", ?, ?, NOW())
        ');
        $logStmt->execute([$user['id'], $ebook_id, json_encode(['title' => $title])]);
        
        echo json_encode([
            'success' => true,
            'message' => 'eBook updated successfully!'
        ]);
        exit;
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
        exit;
    }
}

// Handle file upload (original functionality)
$uploadError = '';
$uploadSuccess = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_ebook']) && !isset($_POST['update_ebook'])) {
    try {
        // Validate input
        $title = trim($_POST['title'] ?? '');
        $author = trim($_POST['author'] ?? '');
        $isbn = trim($_POST['isbn'] ?? '');
        $category_id = intval($_POST['category_id'] ?? 0);
        $publisher = trim($_POST['publisher'] ?? '');
        $year = intval($_POST['year_published'] ?? date('Y'));
        $description = trim($_POST['description'] ?? '');
        $access_type = $_POST['access_type'] ?? 'restricted';
        $access_duration = intval($_POST['access_duration_days'] ?? 7);
        $view_only = isset($_POST['view_only']) ? 1 : 0;
        $allow_download = isset($_POST['allow_download']) ? 1 : 0;
        
        if (empty($title) || empty($author)) {
            throw new Exception('Title and Author are required');
        }
        
        // Handle file upload
        if (!isset($_FILES['ebook_file']) || $_FILES['ebook_file']['error'] !== UPLOAD_ERR_OK) {
            throw new Exception('Please select an eBook file to upload');
        }
        
        $file = $_FILES['ebook_file'];
        $allowed_types = ['pdf', 'epub', 'mobi', 'doc', 'docx', 'txt'];
        $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        if (!in_array($file_ext, $allowed_types)) {
            throw new Exception('Invalid file type. Allowed: ' . implode(', ', $allowed_types));
        }
        
        // CHANGED: Increased file size limit to 100MB
        if ($file['size'] > 100 * 1024 * 1024) { // 100MB limit
            throw new Exception('File size exceeds 100MB limit');
        }
        
        // Create uploads directory if not exists
        $upload_dir = '../uploads/ebooks/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }
        
        // Generate unique filename
        $unique_name = uniqid() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $file['name']);
        $target_file = $upload_dir . $unique_name;
        
        if (!move_uploaded_file($file['tmp_name'], $target_file)) {
            throw new Exception('Failed to upload file');
        }
        
        // Handle cover image
        $cover_image = '';
        if (isset($_FILES['cover_image']) && $_FILES['cover_image']['error'] === UPLOAD_ERR_OK) {
            $cover_dir = '../uploads/ebook_covers/';
            if (!is_dir($cover_dir)) {
                mkdir($cover_dir, 0777, true);
            }
            
            $cover_info = $_FILES['cover_image'];
            $cover_ext = strtolower(pathinfo($cover_info['name'], PATHINFO_EXTENSION));
            $allowed_cover_types = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            
            if (in_array($cover_ext, $allowed_cover_types)) {
                $cover_name = uniqid() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $cover_info['name']);
                $cover_target = $cover_dir . $cover_name;
                
                if (move_uploaded_file($cover_info['tmp_name'], $cover_target)) {
                    $cover_image = $cover_name;
                }
            }
        }
        
        // Insert into database
        $stmt = $pdo->prepare('
            INSERT INTO ebooks 
            (title, author, isbn, category_id, publisher, year_published, description, 
             cover_image, file_path, file_format, file_size, access_type, access_duration_days, 
             view_only, allow_download, uploaded_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ');
        
        $file_format = in_array($file_ext, ['pdf', 'epub', 'mobi', 'txt']) ? $file_ext : 'doc';
        
        $stmt->execute([
            $title, $author, $isbn ?: null, $category_id ?: null, $publisher ?: null, $year ?: null,
            $description ?: null, $cover_image ?: null, $unique_name, $file_format, $file['size'],
            $access_type, $access_duration, $view_only, $allow_download, $user['id']
        ]);
        
        $uploadSuccess = 'eBook uploaded successfully!';
        
        // Log the action
        $logStmt = $pdo->prepare('
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, "upload", "ebooks", ?, ?, NOW())
        ');
        $logStmt->execute([$user['id'], $pdo->lastInsertId(), json_encode(['title' => $title, 'author' => $author])]);
        
        // Clear form fields after successful upload
        $_POST = [];
        $_FILES = [];
        
        // Redirect to clear the form
        header('Location: ebooks.php?action=uploaded&tab=upload');
        exit;
        
    } catch (Exception $e) {
        $uploadError = $e->getMessage();
    }
}

// Handle bulk actions
if (isset($_POST['bulk_action']) && isset($_POST['selected_ebooks'])) {
    $selected_ids = array_map('intval', $_POST['selected_ebooks']);
    $action_type = $_POST['bulk_action'];
    
    switch ($action_type) {
        case 'activate':
            $stmt = $pdo->prepare('UPDATE ebooks SET is_active = 1 WHERE id IN (' . implode(',', $selected_ids) . ')');
            $stmt->execute();
            break;
            
        case 'deactivate':
            $stmt = $pdo->prepare('UPDATE ebooks SET is_active = 0 WHERE id IN (' . implode(',', $selected_ids) . ')');
            $stmt->execute();
            break;
            
        case 'delete':
            // Get file paths before deletion
            $stmt = $pdo->prepare('SELECT file_path, cover_image FROM ebooks WHERE id IN (' . implode(',', $selected_ids) . ')');
            $stmt->execute();
            $files = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Delete files
            foreach ($files as $file) {
                if (!empty($file['file_path']) && file_exists('../uploads/ebooks/' . $file['file_path'])) {
                    unlink('../uploads/ebooks/' . $file['file_path']);
                }
                if (!empty($file['cover_image']) && file_exists('../uploads/ebook_covers/' . $file['cover_image'])) {
                    unlink('../uploads/ebook_covers/' . $file['cover_image']);
                }
            }
            
            // Delete from database
            $stmt = $pdo->prepare('DELETE FROM ebooks WHERE id IN (' . implode(',', $selected_ids) . ')');
            $stmt->execute();
            break;
    }
    
    header('Location: ebooks.php?action=' . $action_type);
    exit;
}

// Handle single delete
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    
    // Get file info before deletion
    $stmt = $pdo->prepare('SELECT file_path, cover_image, title FROM ebooks WHERE id = ?');
    $stmt->execute([$delete_id]);
    $ebook = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($ebook) {
        // Delete files
        if (!empty($ebook['file_path']) && file_exists('../uploads/ebooks/' . $ebook['file_path'])) {
            unlink('../uploads/ebooks/' . $ebook['file_path']);
        }
        if (!empty($ebook['cover_image']) && file_exists('../uploads/ebook_covers/' . $ebook['cover_image'])) {
            unlink('../uploads/ebook_covers/' . $ebook['cover_image']);
        }
        
        // Delete from database
        $deleteStmt = $pdo->prepare('DELETE FROM ebooks WHERE id = ?');
        $deleteStmt->execute([$delete_id]);
        
        // Log the action
        $logStmt = $pdo->prepare('
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, "delete", "ebooks", ?, ?, NOW())
        ');
        $logStmt->execute([$user['id'], $delete_id, json_encode(['title' => $ebook['title']])]);
        
        header('Location: ebooks.php?action=deleted');
        exit;
    }
}

// Get categories for dropdown
$categories = $pdo->query('SELECT id, name FROM ebook_categories WHERE is_active = 1 ORDER BY name')->fetchAll();

// Get filter parameters
$search = $_GET['search'] ?? '';
$category_filter = $_GET['category'] ?? '';
$status_filter = $_GET['status'] ?? '';
$access_filter = $_GET['access_type'] ?? '';

// Get all ebooks with filters
$query = 'SELECT e.*, c.name as category_name, u.name as uploader_name 
          FROM ebooks e 
          LEFT JOIN ebook_categories c ON e.category_id = c.id 
          LEFT JOIN users u ON e.uploaded_by = u.id 
          WHERE 1=1';
$params = [];

if ($search) {
    $query .= ' AND (e.title LIKE ? OR e.author LIKE ? OR e.isbn LIKE ?)';
    $search_term = "%$search%";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
}

if ($category_filter) {
    $query .= ' AND e.category_id = ?';
    $params[] = $category_filter;
}

if ($status_filter === 'active') {
    $query .= ' AND e.is_active = 1';
} elseif ($status_filter === 'inactive') {
    $query .= ' AND e.is_active = 0';
}

if ($access_filter) {
    $query .= ' AND e.access_type = ?';
    $params[] = $access_filter;
}

$query .= ' ORDER BY e.created_at DESC';
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$ebooks = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ========== Get Access Requests ==========
$request_status_filter = $_GET['request_status'] ?? 'pending';
$request_ebook_filter = $_GET['request_ebook'] ?? '';

$requests_query = '
    SELECT er.*, 
           e.title as ebook_title, e.author, e.access_type,
           e.access_duration_days,
           p.name as patron_name, p.library_id, p.email,
           u2.name as approver_name,
           DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining
    FROM ebook_requests er
    JOIN ebooks e ON er.ebook_id = e.id
    LEFT JOIN patrons p ON er.patron_id = p.id
    LEFT JOIN users u2 ON er.approved_by = u2.id
    WHERE 1=1
';

$requests_params = [];

if ($request_status_filter) {
    $requests_query .= ' AND er.status = ?';
    $requests_params[] = $request_status_filter;
}

if ($request_ebook_filter) {
    $requests_query .= ' AND er.ebook_id = ?';
    $requests_params[] = $request_ebook_filter;
}

$requests_query .= ' ORDER BY er.request_date DESC';
$requests_stmt = $pdo->prepare($requests_query);
$requests_stmt->execute($requests_params);
$all_requests = $requests_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get pending requests count for notification
$pending_count_stmt = $pdo->query('SELECT COUNT(*) as count FROM ebook_requests WHERE status = "pending"');
$pending_count = $pending_count_stmt->fetch(PDO::FETCH_ASSOC)['count'];
// ========== END: Get Access Requests ==========

// Get statistics
$stats = $pdo->query('
    SELECT 
        COUNT(*) as total_ebooks,
        SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_ebooks,
        SUM(download_count) as total_downloads,
        SUM(view_count) as total_views,
        COUNT(DISTINCT category_id) as categories_count
    FROM ebooks
')->fetch(PDO::FETCH_ASSOC);

// Function to format file size
function formatFileSize($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } elseif ($bytes > 1) {
        return $bytes . ' bytes';
    } elseif ($bytes == 1) {
        return '1 byte';
    } else {
        return '0 bytes';
    }
}

// Function to get file icon
function getFileIcon($format) {
    $icons = [
        'pdf' => '📕',
        'epub' => '📘',
        'mobi' => '📗',
        'doc' => '📄',
        'docx' => '📄',
        'txt' => '📝'
    ];
    return $icons[strtolower($format)] ?? '📁';
}

// Include header
include __DIR__ . '/_header.php';
?>

<div class="page-container">
    <!-- Success Messages -->
    <?php if (isset($_GET['action']) && $_GET['action'] === 'updated'): ?>
        <div class="alert alert-success">
            <div class="alert-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
            <div class="alert-content">eBook updated successfully!</div>
        </div>
    <?php endif; ?>
    
    <?php if (isset($_GET['action']) && $_GET['action'] === 'deleted'): ?>
        <div class="alert alert-success">
            <div class="alert-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
            <div class="alert-content">eBook deleted successfully!</div>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['action']) && $_GET['action'] === 'uploaded'): ?>
        <div class="alert alert-success">
            <div class="alert-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
            <div class="alert-content">eBook uploaded successfully! Form has been cleared.</div>
        </div>
    <?php endif; ?>

    <!-- Main Management Mode -->
    <div class="page-header">
        <div class="header-content">
            <div class="header-title-row">
                <div>
                    <h1 class="page-title">eBook Management</h1>
                    <p class="page-subtitle">Upload, manage, and track eBook access</p>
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
    
    <!-- Statistics Cards -->
    <div class="stats-bar">
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Total eBooks</span>
                <span class="stat-value"><?php echo $stats['total_ebooks'] ?? 0; ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                    <polyline points="17 21 17 13 7 13 7 21"/>
                    <polyline points="7 3 7 8 15 8"/>
                </svg>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Active eBooks</span>
                <span class="stat-value"><?php echo $stats['active_ebooks'] ?? 0; ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Total Downloads</span>
                <span class="stat-value"><?php echo $stats['total_downloads'] ?? 0; ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                    <polyline points="7 10 12 15 17 10"/>
                    <line x1="12" y1="15" x2="12" y2="3"/>
                </svg>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Total Views</span>
                <span class="stat-value"><?php echo $stats['total_views'] ?? 0; ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="4"/>
                    <path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>
                </svg>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-content">
                <span class="stat-label">Pending Requests</span>
                <span class="stat-value"><?php echo $pending_count; ?></span>
            </div>
            <div class="stat-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M12 16v-4"/>
                    <path d="M12 8h.01"/>
                </svg>
            </div>
        </div>
    </div>
    
    <!-- Tabs -->
    <div class="tabs-container card">
        <div class="tabs-header">
            <div class="tabs">
                <button class="tab-btn <?php echo (!isset($_GET['tab']) || $_GET['tab'] === 'upload') ? 'active' : ''; ?>" onclick="openTab('tab-upload', this)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                        <polyline points="17 10 12 15 7 10"/>
                        <line x1="12" y1="15" x2="12" y2="3"/>
                    </svg>
                    Upload eBook
                </button>
                <button class="tab-btn <?php echo (isset($_GET['tab']) && $_GET['tab'] === 'manage') ? 'active' : ''; ?>" onclick="openTab('tab-manage', this)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                        <polyline points="17 21 17 13 7 13 7 21"/>
                        <polyline points="7 3 7 8 15 8"/>
                    </svg>
                    Manage eBooks
                </button>
                <button class="tab-btn <?php echo (isset($_GET['tab']) && $_GET['tab'] === 'requests') ? 'active' : ''; ?>" onclick="openTab('tab-requests', this)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <path d="M12 16v-4"/>
                        <path d="M12 8h.01"/>
                    </svg>
                    Access Requests
                    <?php if ($pending_count > 0): ?>
                        <span class="badge badge-danger" style="margin-left: 6px; font-size: 0.7rem;"><?php echo $pending_count; ?></span>
                    <?php endif; ?>
                </button>
                <button class="tab-btn <?php echo (isset($_GET['tab']) && $_GET['tab'] === 'reports') ? 'active' : ''; ?>" onclick="openTab('tab-reports', this)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M3 3v18h18"/>
                        <path d="M18 17V9"/>
                        <path d="M13 17V5"/>
                        <path d="M8 17v-3"/>
                    </svg>
                    Reports
                </button>
            </div>
        </div>
        
        <!-- Upload Tab -->
        <div id="tab-upload" class="tab-content <?php echo (!isset($_GET['tab']) || $_GET['tab'] === 'upload') ? 'active' : ''; ?>">
            <div class="card-inner">
                <div class="card-header">
                    <h2 class="card-title">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                            <polyline points="17 10 12 15 7 10"/>
                            <line x1="12" y1="15" x2="12" y2="3"/>
                        </svg>
                        Upload New eBook
                    </h2>
                </div>
                
                <?php if ($uploadError): ?>
                    <div class="alert alert-error">
                        <div class="alert-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                        </div>
                        <div class="alert-content"><?php echo htmlspecialchars($uploadError); ?></div>
                    </div>
                <?php endif; ?>
                
                <?php if ($uploadSuccess): ?>
                    <div class="alert alert-success">
                        <div class="alert-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                <polyline points="22 4 12 14.01 9 11.01"/>
                            </svg>
                        </div>
                        <div class="alert-content"><?php echo htmlspecialchars($uploadSuccess); ?></div>
                    </div>
                <?php endif; ?>
                
                <form method="POST" enctype="multipart/form-data" class="form-grid" id="uploadForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    
                    <div class="form-group">
                        <label for="title" class="form-label required">Title</label>
                        <input type="text" id="title" name="title" class="form-input" 
                               value="" 
                               placeholder="Enter eBook title" required>
                    </div>
                    
                    <div class="form-group">
                        <label for="author" class="form-label required">Author</label>
                        <input type="text" id="author" name="author" class="form-input" 
                               value="" 
                               placeholder="Enter author name" required>
                    </div>
                    
                    <div class="form-group">
                        <label for="isbn" class="form-label">ISBN</label>
                        <input type="text" id="isbn" name="isbn" class="form-input" 
                               value=""
                               placeholder="Enter ISBN number">
                    </div>
                    
                    <div class="form-group">
                        <label for="category_id" class="form-label">Category</label>
                        <select id="category_id" name="category_id" class="form-select">
                            <option value="">Select Category</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo $cat['id']; ?>">
                                    <?php echo htmlspecialchars($cat['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="publisher" class="form-label">Publisher</label>
                        <input type="text" id="publisher" name="publisher" class="form-input" 
                               value=""
                               placeholder="Enter publisher name">
                    </div>
                    
                    <div class="form-group">
                        <label for="year_published" class="form-label">Year Published</label>
                        <input type="number" id="year_published" name="year_published" class="form-input" 
                               value="<?php echo date('Y'); ?>" 
                               min="1900" max="<?php echo date('Y'); ?>"
                               placeholder="Year">
                    </div>
                    
                    <div class="form-group full-width">
                        <label for="description" class="form-label">Description</label>
                        <textarea id="description" name="description" class="form-textarea" rows="4" 
                                  placeholder="Enter eBook description"></textarea>
                    </div>
                    
                    <div class="form-group">
                        <label for="cover_image" class="form-label">Cover Image</label>
                        <input type="file" id="cover_image" name="cover_image" class="form-input-file" 
                               accept=".jpg,.jpeg,.png,.gif,.webp">
                        <small class="form-hint">Optional. Max 5MB. Allowed: JPG, PNG, GIF, WebP</small>
                    </div>
                    
                    <div class="form-group">
                        <label for="ebook_file" class="form-label required">eBook File</label>
                        <input type="file" id="ebook_file" name="ebook_file" class="form-input-file" required
                               accept=".pdf,.epub,.mobi,.doc,.docx,.txt">
                        <small class="form-hint">Max 100MB. Allowed: PDF, EPUB, MOBI, DOC, TXT</small>
                    </div>
                    
                    <div class="form-group">
                        <label for="access_type" class="form-label required">Access Type</label>
                        <select id="access_type" name="access_type" class="form-select" required>
                            <option value="free">Free Access</option>
                            <option value="restricted" selected>Restricted Access (Requires Approval)</option>
                        </select>
                    </div>
                    
                    <div class="form-group">
                        <label for="access_duration_days" class="form-label">Access Duration (Days)</label>
                        <input type="number" id="access_duration_days" name="access_duration_days" 
                               class="form-input" value="7" 
                               min="1" max="365" required
                               placeholder="Number of days">
                        <small class="form-hint">How long students can access after approval</small>
                    </div>
                    
                    <div class="form-group">
                        <div class="checkbox-group">
                            <input type="checkbox" id="view_only" name="view_only" value="1" 
                                   class="checkbox-input">
                            <label for="view_only" class="checkbox-label">
                                <span class="checkbox-custom"></span>
                                View Only (No Download)
                            </label>
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <div class="checkbox-group">
                            <input type="checkbox" id="allow_download" name="allow_download" value="1" 
                                   checked
                                   class="checkbox-input">
                            <label for="allow_download" class="checkbox-label">
                                <span class="checkbox-custom"></span>
                                Allow Download
                            </label>
                        </div>
                    </div>
                    
                    <div class="form-actions">
                        <button type="button" class="btn-secondary" onclick="clearUploadForm()">Reset Form</button>
                        <button type="submit" name="upload_ebook" class="btn-primary">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                                <polyline points="17 10 12 15 7 10"/>
                                <line x1="12" y1="15" x2="12" y2="3"/>
                            </svg>
                            Upload eBook
                        </button>
                    </div>
                </form>
            </div>
        </div>
        
        <!-- Manage eBooks Tab -->
        <div id="tab-manage" class="tab-content <?php echo (isset($_GET['tab']) && $_GET['tab'] === 'manage') ? 'active' : ''; ?>">
            <div class="card-inner">
                <div class="card-header">
                    <div class="header-content">
                        <h2 class="card-title">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                                <polyline points="17 21 17 13 7 13 7 21"/>
                                <polyline points="7 3 7 8 15 8"/>
                            </svg>
                            Manage eBooks
                        </h2>
                        <div class="header-actions">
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
                    
                    <!-- Search and Filter -->
                    <div class="filters-section compact">
                        <form method="GET" class="filters-grid compact-grid">
                            <input type="hidden" name="tab" value="manage">
                            <div class="filter-group">
                                <input type="text" name="search" placeholder="Search by title, author, ISBN..." 
                                       class="search-input" value="<?php echo htmlspecialchars($search ?? ''); ?>">
                            </div>
                            
                            <div class="filter-group">
                                <select name="category" class="form-select">
                                    <option value="">All Categories</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?php echo $cat['id']; ?>" 
                                            <?php echo ($category_filter ?? '') == $cat['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($cat['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="filter-group">
                                <select name="status" class="form-select">
                                    <option value="">All Status</option>
                                    <option value="active" <?php echo ($status_filter ?? '') == 'active' ? 'selected' : ''; ?>>Active</option>
                                    <option value="inactive" <?php echo ($status_filter ?? '') == 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                                </select>
                            </div>
                            
                            <div class="filter-group">
                                <select name="access_type" class="form-select">
                                    <option value="">All Access Types</option>
                                    <option value="free" <?php echo ($access_filter ?? '') == 'free' ? 'selected' : ''; ?>>Free Access</option>
                                    <option value="restricted" <?php echo ($access_filter ?? '') == 'restricted' ? 'selected' : ''; ?>>Restricted</option>
                                </select>
                            </div>
                            
                            <div class="filter-group filter-actions">
                                <button type="submit" class="btn-apply-filters">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <circle cx="11" cy="11" r="8"/>
                                        <path d="m21 21-4.35-4.35"/>
                                    </svg>
                                    Apply Filters
                                </button>
                                <a href="ebooks.php?tab=manage" class="btn-secondary" style="padding: 8px 12px;">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/>
                                        <path d="M3 3v5h5"/>
                                    </svg>
                                    Reset
                                </a>
                            </div>
                        </form>
                    </div>
                </div>
                
                <!-- Bulk Actions -->
                <form method="POST" id="bulkForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    <div class="bulk-actions-bar">
                        <div class="bulk-controls">
                            <select name="bulk_action" class="form-select" style="width: 200px;">
                                <option value="">Bulk Actions</option>
                                <option value="activate">Activate</option>
                                <option value="deactivate">Deactivate</option>
                                <option value="delete">Delete</option>
                            </select>
                            <button type="submit" class="btn-secondary" onclick="return confirmBulkAction()">
                                Apply
                            </button>
                        </div>
                        <div class="results-count">
                            <?php echo count($ebooks ?? []); ?> eBooks
                        </div>
                    </div>
                    
                    <!-- eBooks Table -->
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th style="width: 40px;">
                                        <input type="checkbox" id="selectAll" onchange="toggleSelectAll()" class="checkbox-input">
                                    </th>
                                    <th>Title & Details</th>
                                    <th>Author</th>
                                    <th>Category</th>
                                    <th>Access Type</th>
                                    <th>Downloads</th>
                                    <th>Views</th>
                                    <th>Status</th>
                                    <th>Uploaded</th>
                                    <th style="width: 140px;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($ebooks)): ?>
                                    <tr>
                                        <td colspan="10">
                                            <div class="empty-state compact">
                                                <div class="empty-icon">
                                                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                                                        <polyline points="17 21 17 13 7 13 7 21"/>
                                                        <polyline points="7 3 7 8 15 8"/>
                                                        <line x1="9" y1="15" x2="15" y2="15"/>
                                                    </svg>
                                                </div>
                                                <h3>No eBooks Found</h3>
                                                <p>No eBooks match your current filters.</p>
                                                <?php if ($search || $category_filter || $status_filter || $access_filter): ?>
                                                    <a href="ebooks.php?tab=manage" class="btn-primary">Clear All Filters</a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($ebooks as $ebook): ?>
                                        <tr>
                                            <td>
                                                <input type="checkbox" name="selected_ebooks[]" 
                                                       value="<?php echo $ebook['id']; ?>" class="ebook-checkbox checkbox-input">
                                            </td>
                                            <td>
                                                <div class="ebook-info">
                                                    <?php if ($ebook['cover_image']): ?>
                                                        <img src="../uploads/ebook_covers/<?php echo htmlspecialchars($ebook['cover_image']); ?>" 
                                                             alt="Cover" class="ebook-thumb">
                                                    <?php else: ?>
                                                        <div class="ebook-thumb placeholder">
                                                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                                <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                                                                <polyline points="17 21 17 13 7 13 7 21"/>
                                                                <polyline points="7 3 7 8 15 8"/>
                                                            </svg>
                                                        </div>
                                                    <?php endif; ?>
                                                    <div class="ebook-details">
                                                        <strong class="ebook-title"><?php echo htmlspecialchars($ebook['title']); ?></strong>
                                                        <div class="ebook-meta">
                                                            <?php if ($ebook['isbn']): ?>
                                                                <span class="meta-item">ISBN: <?php echo htmlspecialchars($ebook['isbn']); ?></span>
                                                            <?php endif; ?>
                                                            <span class="meta-item">Format: <?php echo strtoupper($ebook['file_format']); ?></span>
                                                            <span class="meta-item">Size: <?php echo formatFileSize($ebook['file_size']); ?></span>
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td><?php echo htmlspecialchars($ebook['author']); ?></td>
                                            <td><?php echo htmlspecialchars($ebook['category_name'] ?? 'Uncategorized'); ?></td>
                                            <td>
                                                <span class="badge <?php echo $ebook['access_type'] == 'free' ? 'badge-success' : 'badge-warning'; ?>">
                                                    <?php echo $ebook['access_type'] == 'free' ? 'Free' : 'Restricted'; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="stat-number"><?php echo number_format($ebook['download_count']); ?></div>
                                            </td>
                                            <td>
                                                <div class="stat-number"><?php echo number_format($ebook['view_count']); ?></div>
                                            </td>
                                            <td>
                                                <span class="badge <?php echo $ebook['is_active'] ? 'badge-success' : 'badge-secondary'; ?>">
                                                    <?php echo $ebook['is_active'] ? 'Active' : 'Inactive'; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="date-value"><?php echo date('M d, Y', strtotime($ebook['created_at'])); ?></div>
                                                <small class="text-muted">by <?php echo htmlspecialchars($ebook['uploader_name'] ?? 'System'); ?></small>
                                            </td>
                                            <td>
                                                <div class="action-buttons">
                                                    <button type="button" class="btn-action btn-view" 
                                                            onclick="showViewModal(<?php echo $ebook['id']; ?>)" 
                                                            title="View">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <circle cx="11" cy="11" r="4"/>
                                                            <path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>
                                                        </svg>
                                                    </button>
                                                    <button type="button" class="btn-action btn-edit" 
                                                            onclick="showEditModal(<?php echo $ebook['id']; ?>)" 
                                                            title="Edit">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M12 20h9"/>
                                                            <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                                                        </svg>
                                                    </button>
                                                    <a href="../uploads/ebooks/<?php echo htmlspecialchars($ebook['file_path']); ?>" 
                                                       target="_blank" class="btn-action btn-download" title="Download">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                                                            <polyline points="7 10 12 15 17 10"/>
                                                            <line x1="12" y1="15" x2="12" y2="3"/>
                                                        </svg>
                                                    </a>
                                                    <button type="button" class="btn-action btn-delete" 
                                                            onclick="showDeleteModal(<?php echo $ebook['id']; ?>, '<?php echo htmlspecialchars(addslashes($ebook['title'])); ?>')"
                                                            title="Delete">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M3 6h18"/>
                                                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/>
                                                            <path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>
                                                        </svg>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </form>
            </div>
        </div>
        
        <!-- Access Requests Tab -->
        <div id="tab-requests" class="tab-content <?php echo (isset($_GET['tab']) && $_GET['tab'] === 'requests') ? 'active' : ''; ?>">
            <div class="card-inner">
                <div class="card-header">
                    <h2 class="card-title">eBook Access Requests Management</h2>
                    
                    <!-- Request Filters -->
                    <div class="filters-section compact">
                        <form method="GET" class="filters-grid compact-grid">
                            <input type="hidden" name="tab" value="requests">
                            <div class="filter-group">
                                <select name="request_status" class="form-select" onchange="this.form.submit()">
                                    <option value="">All Status</option>
                                    <option value="pending" <?php echo ($request_status_filter ?? '') == 'pending' ? 'selected' : ''; ?>>Pending</option>
                                    <option value="approved" <?php echo ($request_status_filter ?? '') == 'approved' ? 'selected' : ''; ?>>Approved</option>
                                    <option value="rejected" <?php echo ($request_status_filter ?? '') == 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                                    <option value="expired" <?php echo ($request_status_filter ?? '') == 'expired' ? 'selected' : ''; ?>>Expired</option>
                                </select>
                            </div>
                            
                            <div class="filter-group">
                                <select name="request_ebook" class="form-select" onchange="this.form.submit()">
                                    <option value="">All eBooks</option>
                                    <?php foreach ($ebooks as $ebook): ?>
                                        <?php if ($ebook['access_type'] == 'restricted'): ?>
                                            <option value="<?php echo $ebook['id']; ?>" 
                                                <?php echo ($request_ebook_filter ?? '') == $ebook['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($ebook['title']); ?>
                                            </option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="filter-group filter-actions">
                                <a href="ebooks.php?tab=requests" class="btn-secondary" style="padding: 8px 12px;">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/>
                                        <path d="M3 3v5h5"/>
                                    </svg>
                                    Reset
                                </a>
                            </div>
                        </form>
                    </div>
                </div>
                
                <!-- Requests Table -->
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Request ID</th>
                                <th>eBook</th>
                                <th>Student</th>
                                <th>Request Date</th>
                                <th>Status</th>
                                <th>Access Period</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($all_requests)): ?>
                                <tr>
                                    <td colspan="7">
                                        <div class="empty-state compact">
                                            <div class="empty-icon">
                                                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                    <circle cx="12" cy="12" r="10"/>
                                                    <path d="M12 16v-4"/>
                                                    <path d="M12 8h.01"/>
                                                </svg>
                                            </div>
                                            <h3>No Access Requests Found</h3>
                                            <p>No access requests match your current filters.</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($all_requests as $request): ?>
                                    <tr>
                                        <td>#<?php echo $request['id']; ?></td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($request['ebook_title']); ?></strong><br>
                                            <small class="text-muted">by <?php echo htmlspecialchars($request['author']); ?></small>
                                        </td>
                                        <td>
                                            <div><?php echo htmlspecialchars($request['patron_name']); ?></div>
                                            <small class="text-muted">
                                                ID: <?php echo htmlspecialchars($request['library_id']); ?><br>
                                                Email: <?php echo htmlspecialchars($request['email']); ?>
                                            </small>
                                        </td>
                                        <td><?php echo date('M d, Y H:i', strtotime($request['request_date'])); ?></td>
                                        <td>
                                            <?php
                                            $status_class = [
                                                'pending' => 'warning',
                                                'approved' => 'success',
                                                'rejected' => 'danger',
                                                'expired' => 'secondary'
                                            ][$request['status']] ?? 'secondary';
                                            ?>
                                            <span class="badge badge-<?php echo $status_class; ?>">
                                                <?php echo ucfirst($request['status']); ?>
                                                <?php if ($request['status'] == 'approved' && $request['days_remaining'] !== null): ?>
                                                    (<?php echo $request['days_remaining']; ?>d left)
                                                <?php endif; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($request['status'] == 'approved'): ?>
                                                <?php echo date('M d', strtotime($request['access_start_date'])); ?> 
                                                to 
                                                <?php echo date('M d, Y', strtotime($request['access_expiry_date'])); ?>
                                            <?php else: ?>
                                                <em>Not granted</em>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="action-buttons">
                                                <button type="button" class="btn-action btn-view" 
                                                        onclick="showRequestModal(<?php echo $request['id']; ?>)" 
                                                        title="View Details">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <circle cx="11" cy="11" r="4"/>
                                                        <path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>
                                                    </svg>
                                                </button>
                                                
                                                <?php if ($request['status'] == 'pending'): ?>
                                                    <button type="button" class="btn-action btn-success" 
                                                            onclick="approveRequest(<?php echo $request['id']; ?>)" 
                                                            title="Approve">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                                            <polyline points="22 4 12 14.01 9 11.01"/>
                                                        </svg>
                                                    </button>
                                                    <button type="button" class="btn-action btn-danger" 
                                                            onclick="rejectRequest(<?php echo $request['id']; ?>)" 
                                                            title="Reject">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <circle cx="12" cy="12" r="10"/>
                                                            <line x1="15" y1="9" x2="9" y2="15"/>
                                                            <line x1="9" y1="9" x2="15" y2="15"/>
                                                        </svg>
                                                    </button>
                                                <?php elseif ($request['status'] == 'approved'): ?>
                                                    <button type="button" class="btn-action btn-secondary" 
                                                            onclick="revokeAccess(<?php echo $request['id']; ?>)" 
                                                            title="Revoke Access">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <circle cx="12" cy="12" r="10"/>
                                                            <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>
                                                        </svg>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                
                <!-- Request Statistics -->
                <?php
                $requestStats = $pdo->query('
                    SELECT 
                        COUNT(*) as total_requests,
                        SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) as pending_requests,
                        SUM(CASE WHEN status = "approved" THEN 1 ELSE 0 END) as approved_requests,
                        SUM(CASE WHEN status = "rejected" THEN 1 ELSE 0 END) as rejected_requests,
                        SUM(CASE WHEN status = "expired" THEN 1 ELSE 0 END) as expired_requests
                    FROM ebook_requests
                ')->fetch(PDO::FETCH_ASSOC);
                ?>
                
                <div class="card-footer">
                    <div class="stats-row">
                        <div class="stat-box">
                            <div class="stat-number"><?php echo $requestStats['total_requests']; ?></div>
                            <div class="stat-label">Total Requests</div>
                        </div>
                        <div class="stat-box warning">
                            <div class="stat-number"><?php echo $requestStats['pending_requests']; ?></div>
                            <div class="stat-label">Pending</div>
                        </div>
                        <div class="stat-box success">
                            <div class="stat-number"><?php echo $requestStats['approved_requests']; ?></div>
                            <div class="stat-label">Approved</div>
                        </div>
                        <div class="stat-box danger">
                            <div class="stat-number"><?php echo $requestStats['rejected_requests']; ?></div>
                            <div class="stat-label">Rejected</div>
                        </div>
                        <div class="stat-box secondary">
                            <div class="stat-number"><?php echo $requestStats['expired_requests']; ?></div>
                            <div class="stat-label">Expired</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Reports Tab -->
        <div id="tab-reports" class="tab-content <?php echo (isset($_GET['tab']) && $_GET['tab'] === 'reports') ? 'active' : ''; ?>">
            <div class="card-inner">
                <div class="card-header">
                    <h2 class="card-title">eBook Reports & Analytics</h2>
                </div>
                <div class="reports-grid">
                    <div class="report-card full-width">
                        <h3>Access Request Trends</h3>
                        <div class="report-chart">
                            <?php
                            $trends = $pdo->query('
                                SELECT 
                                    DATE(request_date) as request_day,
                                    COUNT(*) as total_requests,
                                    SUM(CASE WHEN status = "approved" THEN 1 ELSE 0 END) as approved,
                                    SUM(CASE WHEN status = "rejected" THEN 1 ELSE 0 END) as rejected
                                FROM ebook_requests
                                WHERE request_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                                GROUP BY DATE(request_date)
                                ORDER BY request_day DESC
                                LIMIT 10
                            ')->fetchAll(PDO::FETCH_ASSOC);
                            ?>
                            
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Total Requests</th>
                                        <th>Approved</th>
                                        <th>Rejected</th>
                                        <th>Approval Rate</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($trends)): ?>
                                        <tr>
                                            <td colspan="5" class="text-center">No data available for the last 30 days</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($trends as $trend): ?>
                                            <tr>
                                                <td><?php echo date('M d, Y', strtotime($trend['request_day'])); ?></td>
                                                <td><?php echo $trend['total_requests']; ?></td>
                                                <td><?php echo $trend['approved']; ?></td>
                                                <td><?php echo $trend['rejected']; ?></td>
                                                <td>
                                                    <?php 
                                                    $rate = $trend['total_requests'] > 0 ? ($trend['approved'] / $trend['total_requests'] * 100) : 0;
                                                    echo number_format($rate, 1) . '%';
                                                    ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    
                    <div class="report-card">
                        <h3>Most Requested eBooks</h3>
                        <div class="report-chart">
                            <?php
                            $popularRequests = $pdo->query('
                                SELECT e.title, e.author, 
                                       COUNT(er.id) as request_count,
                                       SUM(CASE WHEN er.status = "approved" THEN 1 ELSE 0 END) as approved_count
                                FROM ebook_requests er
                                JOIN ebooks e ON er.ebook_id = e.id
                                WHERE e.access_type = "restricted"
                                GROUP BY e.id
                                ORDER BY request_count DESC
                                LIMIT 5
                            ')->fetchAll(PDO::FETCH_ASSOC);
                            ?>
                            
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Title</th>
                                        <th>Requests</th>
                                        <th>Approved</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($popularRequests)): ?>
                                        <tr>
                                            <td colspan="3" class="text-center">No data available</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($popularRequests as $ebook): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($ebook['title']); ?></td>
                                                <td><?php echo $ebook['request_count']; ?></td>
                                                <td><?php echo $ebook['approved_count']; ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    
                    <div class="report-card">
                        <h3>Active Access Periods</h3>
                        <div class="report-chart">
                            <?php
                            $activeAccess = $pdo->query('
                                SELECT 
                                    COUNT(*) as active_access,
                                    SUM(CASE WHEN DATEDIFF(access_expiry_date, CURDATE()) <= 3 THEN 1 ELSE 0 END) as expiring_soon,
                                    AVG(DATEDIFF(access_expiry_date, access_start_date)) as avg_duration
                                FROM ebook_requests
                                WHERE status = "approved" 
                                AND access_expiry_date >= CURDATE()
                            ')->fetch(PDO::FETCH_ASSOC);
                            ?>
                            
                            <div class="stats-grid">
                                <div class="quick-stat">
                                    <div class="stat-value"><?php echo $activeAccess['active_access'] ?? 0; ?></div>
                                    <div class="stat-label">Active Access</div>
                                </div>
                                <div class="quick-stat warning">
                                    <div class="stat-value"><?php echo $activeAccess['expiring_soon'] ?? 0; ?></div>
                                    <div class="stat-label">Expiring Soon (≤3 days)</div>
                                </div>
                                <div class="quick-stat">
                                    <div class="stat-value"><?php echo number_format($activeAccess['avg_duration'] ?? 0, 1); ?></div>
                                    <div class="stat-label">Avg. Duration (days)</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- View Modal -->
<div id="viewModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>eBook Details</h2>
            <button class="modal-close" onclick="closeModal('viewModal')">&times;</button>
        </div>
        <div class="modal-body" id="viewModalContent">
            <div class="modal-loading">
                <div class="spinner"></div>
                <p>Loading eBook details...</p>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeModal('viewModal')">Close</button>
            <button class="btn-primary" id="viewModalEditBtn" onclick="">Edit eBook</button>
        </div>
    </div>
</div>

<!-- Edit Modal -->
<div id="editModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Edit eBook</h2>
            <button class="modal-close" onclick="closeModal('editModal')">&times;</button>
        </div>
        <form id="editEbookForm" method="POST">
            <div class="modal-body" id="editModalContent">
                <div class="modal-loading">
                    <div class="spinner"></div>
                    <p>Loading eBook details...</p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeModal('editModal')">Cancel</button>
                <button type="submit" class="btn-primary">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                        <path d="M17 21v-8H7v8"/>
                        <path d="M7 3v5h5"/>
                    </svg>
                    Update eBook
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div id="deleteModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Delete eBook</h2>
            <button class="modal-close" onclick="closeModal('deleteModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div class="alert alert-warning">
                <div class="alert-icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="12" y1="8" x2="12" y2="12"/>
                        <line x1="12" y1="16" x2="12.01" y2="16"/>
                    </svg>
                </div>
                <div class="alert-content">
                    <p>Are you sure you want to delete <strong id="deleteEbookTitle"></strong>?</p>
                    <p class="text-danger">⚠️ This will permanently delete the eBook file and cannot be undone!</p>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-secondary" onclick="closeModal('deleteModal')">Cancel</button>
            <a href="#" id="deleteEbookLink" class="btn-danger">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M3 6h18"/>
                    <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/>
                    <path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>
                </svg>
                Delete eBook
            </a>
        </div>
    </div>
</div>

<!-- Request Details Modal -->
<div id="requestModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Access Request Details</h2>
            <button class="modal-close" onclick="closeModal('requestModal')">&times;</button>
        </div>
        <div class="modal-body" id="requestModalContent">
            <div class="modal-loading">
                <div class="spinner"></div>
                <p>Loading request details...</p>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-secondary" onclick="closeModal('requestModal')">Close</button>
            <div id="requestActions" style="display: none;">
                <button type="button" class="btn-success" onclick="approveRequest(currentRequestId)">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                        <polyline points="22 4 12 14.01 9 11.01"/>
                    </svg>
                    Approve Request
                </button>
                <button type="button" class="btn-danger" onclick="showRejectForm(currentRequestId)">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="15" y1="9" x2="9" y2="15"/>
                        <line x1="9" y1="9" x2="15" y2="15"/>
                    </svg>
                    Reject Request
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Reject Reason Modal -->
<div id="rejectModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Reject Access Request</h2>
            <button class="modal-close" onclick="closeModal('rejectModal')">&times;</button>
        </div>
        <form id="rejectRequestForm">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="action_type" value="reject">
                <input type="hidden" name="request_id" id="rejectRequestId" value="">
                
                <div class="alert alert-warning">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div class="alert-content">
                        <p>Please provide a reason for rejecting this access request:</p>
                    </div>
                </div>
                
                <div class="form-group">
                    <label for="rejection_reason" class="form-label required">Rejection Reason</label>
                    <textarea id="rejection_reason" name="rejection_reason" class="form-textarea" 
                              rows="4" placeholder="Explain why this request is being rejected..." required></textarea>
                    <small class="form-hint">This reason will be shown to the student</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeModal('rejectModal')">Cancel</button>
                <button type="submit" class="btn-danger">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"/>
                        <line x1="15" y1="9" x2="9" y2="15"/>
                        <line x1="9" y1="9" x2="15" y2="15"/>
                    </svg>
                    Reject Request
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Toast Notification -->
<div id="toastContainer"></div>

<script>
const csrfToken = '<?php echo $csrf_token; ?>';
let currentEbookId = null;
let currentEbookTitle = null;
let currentRequestId = null;

function openTab(tabId, element) {
    // Hide all tab content
    document.querySelectorAll('.tab-content').forEach(tab => {
        tab.classList.remove('active');
    });
    
    // Remove active class from all tab buttons
    document.querySelectorAll('.tab-btn').forEach(btn => {
        btn.classList.remove('active');
    });
    
    // Show selected tab content
    const tabContent = document.getElementById(tabId);
    if (tabContent) {
        tabContent.classList.add('active');
    }
    
    // Add active class to clicked button
    element.classList.add('active');
    
    // Update URL with tab parameter
    const url = new URL(window.location);
    url.searchParams.set('tab', tabId.replace('tab-', ''));
    window.history.pushState({}, '', url);
}

function toggleSelectAll() {
    const selectAll = document.getElementById('selectAll');
    const checkboxes = document.querySelectorAll('.ebook-checkbox');
    
    checkboxes.forEach(checkbox => {
        checkbox.checked = selectAll.checked;
    });
}

function confirmBulkAction() {
    const action = document.querySelector('[name="bulk_action"]').value;
    const selected = document.querySelectorAll('.ebook-checkbox:checked');
    
    if (!action) {
        showToast('Please select a bulk action', 'error');
        return false;
    }
    
    if (selected.length === 0) {
        showToast('Please select at least one eBook', 'error');
        return false;
    }
    
    let message = `Are you sure you want to ${action} ${selected.length} eBook(s)?`;
    
    if (action === 'delete') {
        message += '\n\n⚠️ This will permanently delete the eBook files and cannot be undone!';
    }
    
    return confirm(message);
}

function showViewModal(ebookId) {
    currentEbookId = ebookId;
    const modal = document.getElementById('viewModal');
    const content = document.getElementById('viewModalContent');
    
    // Show loading state
    content.innerHTML = `
        <div class="modal-loading">
            <div class="spinner"></div>
            <p>Loading eBook details...</p>
        </div>
    `;
    
    // Show modal
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    // Load eBook data via AJAX
    fetch(`?modal=view&ebook_id=${ebookId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                renderViewModal(data.data);
            } else {
                content.innerHTML = `
                    <div class="alert alert-error">
                        <div class="alert-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                        </div>
                        <div class="alert-content">${data.message || 'Failed to load eBook details'}</div>
                    </div>
                `;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            content.innerHTML = `
                <div class="alert alert-error">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div class="alert-content">Failed to load eBook details. Please try again.</div>
                </div>
            `;
        });
}

function renderViewModal(ebook) {
    const content = document.getElementById('viewModalContent');
    const editBtn = document.getElementById('viewModalEditBtn');
    
    // Format file size
    function formatFileSize(bytes) {
        if (bytes >= 1073741824) {
            return (bytes / 1073741824).toFixed(2) + ' GB';
        } else if (bytes >= 1048576) {
            return (bytes / 1048576).toFixed(2) + ' MB';
        } else if (bytes >= 1024) {
            return (bytes / 1024).toFixed(2) + ' KB';
        } else {
            return bytes + ' bytes';
        }
    }
    
    // Get file icon
    function getFileIcon(format) {
        const icons = {
            'pdf': '📕',
            'epub': '📘',
            'mobi': '📗',
            'doc': '📄',
            'docx': '📄',
            'txt': '📝'
        };
        return icons[format.toLowerCase()] || '📁';
    }
    
    // Format date
    function formatDate(dateString) {
        const date = new Date(dateString);
        return date.toLocaleDateString('en-US', { 
            year: 'numeric', 
            month: 'long', 
            day: 'numeric' 
        });
    }
    
    editBtn.onclick = () => {
        closeModal('viewModal');
        showEditModal(ebook.id);
    };
    
    content.innerHTML = `
        <div class="ebook-detail-view">
            <div class="ebook-detail-header">
                ${ebook.cover_image ? `
                    <img src="../uploads/ebook_covers/${escapeHtml(ebook.cover_image)}" 
                         alt="Cover" class="ebook-detail-cover">
                ` : `
                    <div class="ebook-detail-cover placeholder">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/>
                            <polyline points="17 21 17 13 7 13 7 21"/>
                            <polyline points="7 3 7 8 15 8"/>
                        </svg>
                    </div>
                `}
                <div class="ebook-detail-title">
                    <h1>${escapeHtml(ebook.title)}</h1>
                    <h2>by ${escapeHtml(ebook.author)}</h2>
                    <div class="ebook-detail-meta">
                        ${ebook.isbn ? `
                            <span class="meta-item">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <rect x="3" y="3" width="18" height="18" rx="2" ry="2"/>
                                    <path d="M7 7h10"/>
                                    <path d="M7 12h10"/>
                                    <path d="M7 17h4"/>
                                </svg>
                                ISBN: ${escapeHtml(ebook.isbn)}
                            </span>
                        ` : ''}
                        <span class="meta-item">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="3" width="7" height="7"/>
                                <rect x="14" y="3" width="7" height="7"/>
                                <rect x="14" y="14" width="7" height="7"/>
                                <rect x="3" y="14" width="7" height="7"/>
                            </svg>
                            Category: ${escapeHtml(ebook.category_name || 'Uncategorized')}
                        </span>
                        <span class="meta-item">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                                <line x1="16" y1="2" x2="16" y2="6"/>
                                <line x1="8" y1="2" x2="8" y2="6"/>
                                <line x1="3" y1="10" x2="21" y2="10"/>
                            </svg>
                            Year: ${escapeHtml(ebook.year_published)}
                        </span>
                    </div>
                </div>
            </div>
            
            <div class="ebook-detail-stats">
                <div class="stat-box">
                    <div class="stat-value">${getFileIcon(ebook.file_format)}</div>
                    <div class="stat-label">${ebook.file_format.toUpperCase()} Format</div>
                </div>
                <div class="stat-box">
                    <div class="stat-value">${formatFileSize(ebook.file_size)}</div>
                    <div class="stat-label">File Size</div>
                </div>
                <div class="stat-box">
                    <div class="stat-value">${parseInt(ebook.download_count).toLocaleString()}</div>
                    <div class="stat-label">Downloads</div>
                </div>
                <div class="stat-box">
                    <div class="stat-value">${parseInt(ebook.view_count).toLocaleString()}</div>
                    <div class="stat-label">Views</div>
                </div>
            </div>
            
            <div class="ebook-detail-info">
                <div class="info-section">
                    <h3>Description</h3>
                    <p>${ebook.description ? nl2br(escapeHtml(ebook.description)) : 'No description available.'}</p>
                </div>
                
                <div class="info-grid">
                    <div class="info-item">
                        <label>Publisher</label>
                        <span>${escapeHtml(ebook.publisher || 'Not specified')}</span>
                    </div>
                    <div class="info-item">
                        <label>Access Type</label>
                        <span class="badge ${ebook.access_type == 'free' ? 'badge-success' : 'badge-warning'}">
                            ${ebook.access_type == 'free' ? 'Free Access' : 'Restricted Access'}
                        </span>
                    </div>
                    <div class="info-item">
                        <label>Access Duration</label>
                        <span>${ebook.access_duration_days} days</span>
                    </div>
                    <div class="info-item">
                        <label>Permissions</label>
                        <span>
                            ${ebook.view_only ? 'View Only' : `View ${ebook.allow_download ? '& Download' : ''}`}
                        </span>
                    </div>
                    <div class="info-item">
                        <label>Status</label>
                        <span class="badge ${ebook.is_active ? 'badge-success' : 'badge-secondary'}">
                            ${ebook.is_active ? 'Active' : 'Inactive'}
                        </span>
                    </div>
                    <div class="info-item">
                        <label>Uploaded By</label>
                        <span>${escapeHtml(ebook.uploader_name || 'System')}</span>
                    </div>
                    <div class="info-item">
                        <label>Upload Date</label>
                        <span>${formatDate(ebook.created_at)}</span>
                    </div>
                </div>
                
                <div class="info-section">
                    <h3>File Information</h3>
                    <div class="file-info">
                        <div class="file-icon">${getFileIcon(ebook.file_format)}</div>
                        <div class="file-details">
                            <strong>${escapeHtml(ebook.file_path)}</strong>
                            <div class="file-meta">
                                <span>Format: ${ebook.file_format.toUpperCase()}</span>
                                <span>Size: ${formatFileSize(ebook.file_size)}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="ebook-detail-actions">
                <a href="../uploads/ebooks/${escapeHtml(ebook.file_path)}" 
                   class="btn-primary" target="_blank" download>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2 2v-4"/>
                        <polyline points="17 10 12 15 7 10"/>
                        <line x1="12" y1="15" x2="12" y2="3"/>
                    </svg>
                    Download eBook
                </a>
                <a href="../uploads/ebooks/${escapeHtml(ebook.file_path)}" 
                   class="btn-secondary" target="_blank">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="4"/>
                        <path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>
                    </svg>
                    Preview in Browser
                </a>
            </div>
        </div>
    `;
}

function showEditModal(ebookId) {
    currentEbookId = ebookId;
    const modal = document.getElementById('editModal');
    const content = document.getElementById('editModalContent');
    
    // Show loading state
    content.innerHTML = `
        <div class="modal-loading">
            <div class="spinner"></div>
            <p>Loading eBook details...</p>
        </div>
    `;
    
    // Show modal
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    // Load eBook data via AJAX
    fetch(`?modal=edit&ebook_id=${ebookId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                renderEditModal(data.data);
            } else {
                content.innerHTML = `
                    <div class="alert alert-error">
                        <div class="alert-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                        </div>
                        <div class="alert-content">${data.message || 'Failed to load eBook details'}</div>
                    </div>
                `;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            content.innerHTML = `
                <div class="alert alert-error">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div class="alert-content">Failed to load eBook details. Please try again.</div>
                </div>
            `;
        });
}

function renderEditModal(ebook) {
    const content = document.getElementById('editModalContent');
    
    content.innerHTML = `
        <input type="hidden" name="csrf_token" value="${csrfToken}">
        <input type="hidden" name="update_ebook_modal" value="1">
        <input type="hidden" name="ebook_id" value="${ebook.id}">
        
        <div class="form-grid">
            <div class="form-group">
                <label for="edit_title" class="form-label required">Title</label>
                <input type="text" id="edit_title" name="title" class="form-input" 
                       value="${escapeHtml(ebook.title)}" 
                       placeholder="Enter eBook title" required>
            </div>
            
            <div class="form-group">
                <label for="edit_author" class="form-label required">Author</label>
                <input type="text" id="edit_author" name="author" class="form-input" 
                       value="${escapeHtml(ebook.author)}" 
                       placeholder="Enter author name" required>
            </div>
            
            <div class="form-group">
                <label for="edit_isbn" class="form-label">ISBN</label>
                <input type="text" id="edit_isbn" name="isbn" class="form-input" 
                       value="${escapeHtml(ebook.isbn || '')}"
                       placeholder="Enter ISBN number">
            </div>
            
            <div class="form-group">
                <label for="edit_category_id" class="form-label">Category</label>
                <select id="edit_category_id" name="category_id" class="form-select">
                    <option value="">Select Category</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo $cat['id']; ?>" 
                            ${ebook.category_id == <?php echo $cat['id']; ?> ? 'selected' : ''}>
                            <?php echo htmlspecialchars($cat['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="form-group">
                <label for="edit_publisher" class="form-label">Publisher</label>
                <input type="text" id="edit_publisher" name="publisher" class="form-input" 
                       value="${escapeHtml(ebook.publisher || '')}"
                       placeholder="Enter publisher name">
            </div>
            
            <div class="form-group">
                <label for="edit_year_published" class="form-label">Year Published</label>
                <input type="number" id="edit_year_published" name="year_published" class="form-input" 
                       value="${escapeHtml(ebook.year_published || new Date().getFullYear())}" 
                       min="1900" max="${new Date().getFullYear()}"
                       placeholder="Year">
            </div>
            
            <div class="form-group full-width">
                <label for="edit_description" class="form-label">Description</label>
                <textarea id="edit_description" name="description" class="form-textarea" rows="4" 
                          placeholder="Enter eBook description">${escapeHtml(ebook.description || '')}</textarea>
            </div>
            
            <div class="form-group">
                <label for="edit_access_type" class="form-label required">Access Type</label>
                <select id="edit_access_type" name="access_type" class="form-select" required>
                    <option value="free" ${ebook.access_type == 'free' ? 'selected' : ''}>Free Access</option>
                    <option value="restricted" ${ebook.access_type == 'restricted' ? 'selected' : ''}>Restricted Access (Requires Approval)</option>
                </select>
            </div>
            
            <div class="form-group">
                <label for="edit_access_duration_days" class="form-label">Access Duration (Days)</label>
                <input type="number" id="edit_access_duration_days" name="access_duration_days" 
                       class="form-input" value="${ebook.access_duration_days || 7}" 
                       min="1" max="365" required
                       placeholder="Number of days">
                <small class="form-hint">How long students can access after approval</small>
            </div>
            
            <div class="form-group">
                <div class="checkbox-group">
                    <input type="checkbox" id="edit_view_only" name="view_only" value="1" 
                           ${ebook.view_only ? 'checked' : ''}
                           class="checkbox-input">
                    <label for="edit_view_only" class="checkbox-label">
                        <span class="checkbox-custom"></span>
                        View Only (No Download)
                    </label>
                </div>
            </div>
            
            <div class="form-group">
                <div class="checkbox-group">
                    <input type="checkbox" id="edit_allow_download" name="allow_download" value="1" 
                           ${ebook.allow_download ? 'checked' : ''}
                           class="checkbox-input">
                    <label for="edit_allow_download" class="checkbox-label">
                        <span class="checkbox-custom"></span>
                        Allow Download
                    </label>
                </div>
            </div>
            
            <div class="form-group">
                <div class="checkbox-group">
                    <input type="checkbox" id="edit_is_active" name="is_active" value="1" 
                           ${ebook.is_active ? 'checked' : ''}
                           class="checkbox-input">
                    <label for="edit_is_active" class="checkbox-label">
                        <span class="checkbox-custom"></span>
                        Active (Available to users)
                    </label>
                </div>
            </div>
        </div>
    `;
}

function showDeleteModal(ebookId, ebookTitle) {
    currentEbookId = ebookId;
    currentEbookTitle = ebookTitle;
    
    document.getElementById('deleteEbookTitle').textContent = ebookTitle;
    document.getElementById('deleteEbookLink').href = `ebooks.php?delete_id=${ebookId}&csrf_token=${csrfToken}`;
    
    const modal = document.getElementById('deleteModal');
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
}

// Clear Upload Form Function
function clearUploadForm() {
    const form = document.getElementById('uploadForm');
    if (form) {
        form.reset();
        // Reset checkboxes to default state
        document.getElementById('view_only').checked = false;
        document.getElementById('allow_download').checked = true;
        document.getElementById('access_type').value = 'restricted';
        document.getElementById('access_duration_days').value = 7;
        document.getElementById('year_published').value = new Date().getFullYear();
        document.getElementById('category_id').value = '';
        
        showToast('Form has been cleared', 'success');
    }
}

// Access Request Functions
function showRequestModal(requestId) {
    currentRequestId = requestId;
    const modal = document.getElementById('requestModal');
    const content = document.getElementById('requestModalContent');
    const actions = document.getElementById('requestActions');
    
    // Show loading state
    content.innerHTML = `
        <div class="modal-loading">
            <div class="spinner"></div>
            <p>Loading request details...</p>
        </div>
    `;
    actions.style.display = 'none';
    
    // Show modal
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    // Load request data via AJAX
    fetch(`?get_request=1&request_id=${requestId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                renderRequestModal(data.data);
                if (data.data.status === 'pending') {
                    actions.style.display = 'flex';
                    actions.style.gap = '10px';
                }
            } else {
                content.innerHTML = `
                    <div class="alert alert-error">
                        <div class="alert-icon">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="12" y1="8" x2="12" y2="12"/>
                                <line x1="12" y1="16" x2="12.01" y2="16"/>
                            </svg>
                        </div>
                        <div class="alert-content">${data.message || 'Failed to load request details'}</div>
                    </div>
                `;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            content.innerHTML = `
                <div class="alert alert-error">
                    <div class="alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10"/>
                            <line x1="12" y1="8" x2="12" y2="12"/>
                            <line x1="12" y1="16" x2="12.01" y2="16"/>
                        </svg>
                    </div>
                    <div class="alert-content">Failed to load request details. Please try again.</div>
                </div>
            `;
        });
}

function renderRequestModal(request) {
    const content = document.getElementById('requestModalContent');
    
    // Format date
    function formatDate(dateString) {
        if (!dateString) return 'Not set';
        const date = new Date(dateString);
        return date.toLocaleDateString('en-US', { 
            year: 'numeric', 
            month: 'long', 
            day: 'numeric' 
        });
    }
    
    // Format date time
    function formatDateTime(dateString) {
        if (!dateString) return 'Not set';
        const date = new Date(dateString);
        return date.toLocaleDateString('en-US', { 
            year: 'numeric', 
            month: 'long', 
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    }
    
    // Get status badge
    function getStatusBadge(status) {
        const badges = {
            'pending': '<span class="badge badge-warning">Pending</span>',
            'approved': '<span class="badge badge-success">Approved</span>',
            'rejected': '<span class="badge badge-danger">Rejected</span>',
            'expired': '<span class="badge badge-secondary">Expired</span>'
        };
        return badges[status] || '<span class="badge badge-secondary">' + status + '</span>';
    }
    
    // Render access history
    let accessHistoryHTML = '';
    if (request.access_history && request.access_history.length > 0) {
        accessHistoryHTML = `
            <div class="info-section">
                <h3>Access History</h3>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Type</th>
                                <th>IP Address</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${request.access_history.map(access => `
                                <tr>
                                    <td>${formatDateTime(access.access_date)}</td>
                                    <td>
                                        <span class="badge ${access.access_type === 'view' ? 'badge-info' : 'badge-success'}">
                                            ${access.access_type === 'view' ? 'View' : 'Download'}
                                        </span>
                                    </td>
                                    <td>${access.ip_address || 'N/A'}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
        `;
    }
    
    content.innerHTML = `
        <div class="request-detail-view">
            <div class="request-detail-header">
                <h2>Access Request #${request.id}</h2>
                <div class="request-status">
                    ${getStatusBadge(request.status)}
                    ${request.status === 'approved' && request.days_remaining ? 
                        `<span class="badge ${request.days_remaining <= 3 ? 'badge-warning' : 'badge-info'}" style="margin-left: 8px;">
                            ${request.days_remaining} days remaining
                        </span>` : ''
                    }
                </div>
            </div>
            
            <div class="info-grid">
                <div class="info-section">
                    <h3>eBook Information</h3>
                    <div class="info-grid">
                        <div class="info-item">
                            <label>Title</label>
                            <span>${escapeHtml(request.ebook_title)}</span>
                        </div>
                        <div class="info-item">
                            <label>Author</label>
                            <span>${escapeHtml(request.author)}</span>
                        </div>
                        <div class="info-item">
                            <label>Access Type</label>
                            <span class="badge badge-warning">Restricted</span>
                        </div>
                        <div class="info-item">
                            <label>Access Duration</label>
                            <span>${request.access_duration_days} days</span>
                        </div>
                    </div>
                </div>
                
                <div class="info-section">
                    <h3>Student Information</h3>
                    <div class="info-grid">
                        <div class="info-item">
                            <label>Name</label>
                            <span>${escapeHtml(request.patron_name)}</span>
                        </div>
                        <div class="info-item">
                            <label>Library ID</label>
                            <span>${escapeHtml(request.library_id)}</span>
                        </div>
                        <div class="info-item">
                            <label>Email</label>
                            <span>${escapeHtml(request.email)}</span>
                        </div>
                        <div class="info-item">
                            <label>Department</label>
                            <span>${escapeHtml(request.department || 'Not specified')}</span>
                        </div>
                    </div>
                </div>
                
                <div class="info-section">
                    <h3>Request Details</h3>
                    <div class="info-grid">
                        <div class="info-item">
                            <label>Request Date</label>
                            <span>${formatDateTime(request.request_date)}</span>
                        </div>
                        <div class="info-item">
                            <label>Request Status</label>
                            ${getStatusBadge(request.status)}
                        </div>
                        ${request.approved_by ? `
                            <div class="info-item">
                                <label>Approved By</label>
                                <span>${escapeHtml(request.approver_name)}</span>
                            </div>
                            <div class="info-item">
                                <label>Approval Date</label>
                                <span>${formatDateTime(request.approved_at)}</span>
                            </div>
                        ` : ''}
                        ${request.access_start_date ? `
                            <div class="info-item">
                                <label>Access Start Date</label>
                                <span>${formatDate(request.access_start_date)}</span>
                            </div>
                        ` : ''}
                        ${request.access_expiry_date ? `
                            <div class="info-item">
                                <label>Access Expiry Date</label>
                                <span>${formatDate(request.access_expiry_date)}</span>
                            </div>
                        ` : ''}
                        ${request.rejection_reason ? `
                            <div class="info-item full-width">
                                <label>Rejection Reason</label>
                                <div class="alert alert-danger" style="margin-top: 8px;">
                                    ${escapeHtml(request.rejection_reason)}
                                </div>
                            </div>
                        ` : ''}
                    </div>
                </div>
                
                ${accessHistoryHTML}
            </div>
        </div>
    `;
}

function approveRequest(requestId) {
    if (!confirm('Are you sure you want to approve this access request? The student will have access for the specified duration.')) {
        return;
    }
    
    const formData = new FormData();
    formData.append('csrf_token', csrfToken);
    formData.append('action_type', 'approve');
    formData.append('request_id', requestId);
    
    fetch('ebooks.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('requestModal');
            
            // Reload page after a short delay
            setTimeout(() => {
                window.location.reload();
            }, 1500);
        } else {
            showToast(data.message, 'error');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showToast('An error occurred. Please try again.', 'error');
    });
}

function showRejectForm(requestId) {
    currentRequestId = requestId;
    document.getElementById('rejectRequestId').value = requestId;
    closeModal('requestModal');
    
    const modal = document.getElementById('rejectModal');
    modal.style.display = 'block';
    document.body.style.overflow = 'hidden';
}

function rejectRequest(requestId) {
    showRejectForm(requestId);
}

// Handle reject form submission
document.getElementById('rejectRequestForm').addEventListener('submit', function(e) {
    e.preventDefault();
    
    const formData = new FormData(this);
    const submitBtn = this.querySelector('button[type="submit"]');
    const originalText = submitBtn.innerHTML;
    
    // Disable submit button
    submitBtn.disabled = true;
    submitBtn.innerHTML = `
        <div class="spinner" style="width: 16px; height: 16px; margin-right: 8px;"></div>
        Processing...
    `;
    
    fetch('ebooks.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('rejectModal');
            
            // Reload page after a short delay
            setTimeout(() => {
                window.location.reload();
            }, 1500);
        } else {
            showToast(data.message, 'error');
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showToast('An error occurred. Please try again.', 'error');
        submitBtn.disabled = false;
        submitBtn.innerHTML = originalText;
    });
});

function revokeAccess(requestId) {
    if (!confirm('Are you sure you want to revoke access? This will immediately expire the student\'s access to this eBook.')) {
        return;
    }
    
    // Note: You might want to add this functionality later
    // For now, we can just show a message
    showToast('Revoke access functionality is not yet implemented', 'warning');
}

function closeModal(modalId) {
    const modal = document.getElementById(modalId);
    modal.style.display = 'none';
    document.body.style.overflow = 'auto';
}

// Handle edit form submission
document.getElementById('editEbookForm').addEventListener('submit', function(e) {
    e.preventDefault();
    
    const formData = new FormData(this);
    const submitBtn = this.querySelector('button[type="submit"]');
    const originalText = submitBtn.innerHTML;
    
    // Disable submit button
    submitBtn.disabled = true;
    submitBtn.innerHTML = `
        <div class="spinner" style="width: 16px; height: 16px; margin-right: 8px;"></div>
        Updating...
    `;
    
    fetch('ebooks.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('editModal');
            
            // Reload page after a short delay
            setTimeout(() => {
                window.location.reload();
            }, 1500);
        } else {
            showToast(data.message, 'error');
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showToast('An error occurred. Please try again.', 'error');
        submitBtn.disabled = false;
        submitBtn.innerHTML = originalText;
    });
});

// Close modal when clicking outside
window.onclick = function(event) {
    const modals = document.querySelectorAll('.modal');
    modals.forEach(modal => {
        if (event.target == modal) {
            closeModal(modal.id);
        }
    });
};

function exportToCSV() {
    const params = new URLSearchParams(window.location.search);
    params.set('export', 'csv');
    const exportUrl = window.location.pathname + '?' + params.toString();
    window.open(exportUrl, '_blank');
}

function showToast(message, type = 'info') {
    const existingToasts = document.querySelectorAll('.toast');
    existingToasts.forEach(toast => toast.remove());
    
    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    
    let icon = 'ℹ';
    if (type === 'success') icon = '✓';
    if (type === 'error') icon = '✗';
    if (type === 'warning') icon = '⚠';
    
    toast.innerHTML = `
        <div class="toast-icon">${icon}</div>
        <div class="toast-message">${escapeHtml(message)}</div>
        <button class="toast-close" onclick="this.parentElement.remove()">&times;</button>
    `;
    
    document.getElementById('toastContainer').appendChild(toast);
    
    setTimeout(() => {
        if (toast.parentElement) {
            toast.remove();
        }
    }, 5000);
}

function escapeHtml(s) {
    const div = document.createElement('div');
    div.textContent = s;
    return div.innerHTML;
}

function nl2br(str) {
    return str.replace(/\n/g, '<br>');
}

// Initialize tab functionality
document.addEventListener('DOMContentLoaded', () => {
    // Check if there's a tab in URL parameters
    const urlParams = new URLSearchParams(window.location.search);
    const tab = urlParams.get('tab');
    
    if (tab) {
        const tabId = 'tab-' + tab;
        const tabElement = document.getElementById(tabId);
        const tabButton = document.querySelector(`.tab-btn[onclick*="${tabId}"]`);
        
        if (tabElement && tabButton) {
            openTab(tabId, tabButton);
        }
    }
    
    // Show success message if action parameter exists
    const action = urlParams.get('action');
    if (action === 'uploaded') {
        showToast('eBook uploaded successfully! Form has been cleared.', 'success');
    } else if (action === 'updated') {
        showToast('eBook updated successfully!', 'success');
    } else if (action === 'deleted') {
        showToast('eBook deleted successfully!', 'success');
    }
});
</script>

<style>
/* All the CSS styles from the original code remain exactly the same */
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
    overflow-y: auto;
    padding: 20px;
}

.modal-content {
    background-color: white;
    margin: 50px auto;
    max-width: 900px;
    width: 90%;
    border-radius: 12px;
    box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
    animation: modalFadeIn 0.3s ease;
}

@keyframes modalFadeIn {
    from {
        opacity: 0;
        transform: translateY(-50px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

.modal-header {
    padding: 20px 24px;
    border-bottom: 1px solid #e5e7eb;
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: linear-gradient(135deg, #f8fafc, #f1f5f9);
}

.modal-header h2 {
    margin: 0;
    font-size: 1.5rem;
    color: #1f2937;
    font-weight: 600;
}

.modal-close {
    background: none;
    border: none;
    font-size: 1.5rem;
    color: #6b7280;
    cursor: pointer;
    padding: 4px;
    line-height: 1;
    transition: color 0.2s ease;
}

.modal-close:hover {
    color: #374151;
}

.modal-body {
    padding: 24px;
    max-height: 70vh;
    overflow-y: auto;
}

.modal-footer {
    padding: 20px 24px;
    border-top: 1px solid #e5e7eb;
    display: flex;
    justify-content: flex-end;
    gap: 12px;
    background: #f9fafb;
    border-radius: 0 0 12px 12px;
}

.modal-loading {
    text-align: center;
    padding: 60px;
    color: #6b7280;
}

.spinner {
    display: inline-block;
    width: 40px;
    height: 40px;
    border: 3px solid #e5e7eb;
    border-radius: 50%;
    border-top-color: #4f46e5;
    animation: spin 1s ease-in-out infinite;
    margin-bottom: 16px;
}

@keyframes spin {
    to { transform: rotate(360deg); }
}

/* Page Container */
.page-container {
    max-width: 1400px;
    margin: 0 auto;
    padding: 24px;
    background: #f8fafc;
}

/* Alert Styles */
.alert {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 16px;
    border-radius: 8px;
    margin-bottom: 24px;
    animation: slideIn 0.3s ease;
    border-left: 4px solid;
}

@keyframes slideIn {
    from {
        transform: translateX(-20px);
        opacity: 0;
    }
    to {
        transform: translateX(0);
        opacity: 1;
    }
}

.alert-error {
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: #991b1b;
    border-left-color: #dc2626;
}

.alert-success {
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    color: #166534;
    border-left-color: #10b981;
}

.alert-warning {
    background: #fefce8;
    border: 1px solid #fde68a;
    color: #92400e;
    border-left-color: #f59e0b;
}

.alert-icon {
    flex-shrink: 0;
    margin-top: 2px;
}

.alert-content {
    flex: 1;
    font-size: 0.95rem;
    font-weight: 500;
}

/* Page Header */
.page-header {
    margin-bottom: 32px;
}

.header-content {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.header-title-row {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 20px;
    flex-wrap: wrap;
}

.page-title {
    font-size: 2.5rem;
    font-weight: 700;
    color: #1f2937;
    margin-bottom: 8px;
    background: linear-gradient(135deg, #4f46e5, #7c3aed);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    text-shadow: 0 2px 4px rgba(79, 70, 229, 0.1);
}

.page-subtitle {
    font-size: 1.125rem;
    color: #6b7280;
    margin-bottom: 0;
    font-weight: 500;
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
    background: linear-gradient(135deg, #4f46e5, #4338ca);
    color: white;
    border: none;
    border-radius: 8px;
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    text-decoration: none;
    box-shadow: 0 4px 6px -1px rgba(79, 70, 229, 0.2);
}

.btn-refresh:hover {
    background: linear-gradient(135deg, #4338ca, #3730a3);
    transform: translateY(-2px);
    box-shadow: 0 10px 15px -3px rgba(79, 70, 229, 0.3), 0 4px 6px -4px rgba(79, 70, 229, 0.2);
}

.btn-refresh:active {
    transform: translateY(0);
}

/* Statistics Cards */
.stats-bar {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 16px;
    margin-bottom: 32px;
}

.stat-card {
    background: white;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    padding: 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px 0 rgba(0, 0, 0, 0.06);
    position: relative;
    overflow: hidden;
}

.stat-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    width: 4px;
    height: 100%;
    background: linear-gradient(to bottom, #4f46e5, #8b5cf6);
}

.stat-card:hover {
    border-color: #d1d5db;
    box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -4px rgba(0, 0, 0, 0.1);
    transform: translateY(-4px);
}

.stat-content {
    display: flex;
    flex-direction: column;
}

.stat-label {
    font-size: 0.875rem;
    color: #6b7280;
    font-weight: 500;
    margin-bottom: 8px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.stat-value {
    font-size: 1.75rem;
    font-weight: 800;
    color: #1f2937;
    line-height: 1.2;
}

.stat-icon {
    width: 56px;
    height: 56px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #eef2ff, #c7d2fe);
    color: #4f46e5;
    border-radius: 12px;
    font-size: 1.5rem;
}

/* Tabs */
.tabs-container {
    background: white;
    border-radius: 12px;
    box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -4px rgba(0, 0, 0, 0.1);
    overflow: hidden;
    margin-bottom: 24px;
    border: 1px solid #e5e7eb;
}

.tabs-header {
    padding: 0;
    background: white;
    border-bottom: 1px solid #e5e7eb;
}

.tabs {
    display: flex;
    gap: 0;
    overflow-x: auto;
    background: #f8fafc;
}

.tab-btn {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 16px 24px;
    background: none;
    border: none;
    border-bottom: 3px solid transparent;
    font-weight: 600;
    color: #6b7280;
    cursor: pointer;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    white-space: nowrap;
    position: relative;
}

.tab-btn:hover {
    color: #4f46e5;
    background: #f1f5f9;
}

.tab-btn.active {
    color: #4f46e5;
    border-bottom-color: #4f46e5;
    background: white;
}

.tab-btn.active::after {
    content: '';
    position: absolute;
    bottom: -1px;
    left: 0;
    right: 0;
    height: 3px;
    background: #4f46e5;
}

.tab-content {
    display: none;
}

.tab-content.active {
    display: block;
    animation: fadeIn 0.3s ease;
}

@keyframes fadeIn {
    from { opacity: 0; transform: translateY(10px); }
    to { opacity: 1; transform: translateY(0); }
}

/* Card Styles */
.card-inner {
    padding: 32px;
}

.card-header {
    margin-bottom: 24px;
    padding-bottom: 20px;
    border-bottom: 1px solid #e5e7eb;
}

.card-title {
    margin: 0;
    font-size: 1.5rem;
    color: #1f2937;
    display: flex;
    align-items: center;
    gap: 12px;
    font-weight: 700;
}

/* Form Styles */
.form-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 24px;
}

.form-group {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.form-group.full-width {
    grid-column: 1 / -1;
}

.form-label {
    font-weight: 600;
    color: #374151;
    font-size: 0.875rem;
    display: flex;
    align-items: center;
    gap: 6px;
}

.form-label.required::after {
    content: "*";
    color: #ef4444;
    margin-left: 4px;
}

.form-input {
    padding: 12px 16px;
    border: 2px solid #e5e7eb;
    border-radius: 8px;
    font-size: 0.95rem;
    color: #1f2937;
    background: white;
    width: 100%;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
}

.form-input:focus {
    outline: none;
    border-color: #4f46e5;
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.form-input:disabled {
    background: #f9fafb;
    color: #9ca3af;
    cursor: not-allowed;
}

.form-select {
    padding: 12px 16px;
    border: 2px solid #e5e7eb;
    border-radius: 8px;
    background: white;
    color: #1f2937;
    font-size: 0.95rem;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    width: 100%;
    cursor: pointer;
    appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%236b7280' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 12px center;
    background-size: 16px;
}

.form-select:focus {
    outline: none;
    border-color: #4f46e5;
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.form-textarea {
    padding: 12px 16px;
    border: 2px solid #e5e7eb;
    border-radius: 8px;
    background: white;
    color: #1f2937;
    font-size: 0.95rem;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    width: 100%;
    font-family: inherit;
    resize: vertical;
    min-height: 120px;
    line-height: 1.6;
}

.form-textarea:focus {
    outline: none;
    border-color: #4f46e5;
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

/* File Upload Styles */
.file-upload-container {
    border: 2px dashed #d1d5db;
    border-radius: 8px;
    padding: 32px;
    text-align: center;
    background: #f9fafb;
    transition: all 0.3s ease;
    cursor: pointer;
    position: relative;
    overflow: hidden;
}

.file-upload-container:hover {
    border-color: #9ca3af;
    background: #f3f4f6;
}

.file-upload-container.drag-over {
    border-color: #4f46e5;
    background: #eef2ff;
}

.file-upload-icon {
    width: 64px;
    height: 64px;
    margin: 0 auto 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #e5e7eb;
    border-radius: 50%;
    color: #6b7280;
}

.file-upload-container:hover .file-upload-icon {
    background: #d1d5db;
    color: #4b5563;
}

.file-upload-text {
    margin-bottom: 8px;
}

.file-upload-text h4 {
    margin: 0 0 4px 0;
    color: #374151;
    font-weight: 600;
}

.file-upload-text p {
    margin: 0;
    color: #6b7280;
    font-size: 0.875rem;
}

.file-upload-hint {
    font-size: 0.75rem;
    color: #9ca3af;
    margin-top: 8px;
}

.file-upload-preview {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px;
    background: white;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    margin-top: 16px;
}

.file-upload-preview img {
    width: 60px;
    height: 90px;
    object-fit: cover;
    border-radius: 4px;
    border: 1px solid #e5e7eb;
}

.file-preview-info {
    flex: 1;
}

.file-preview-info h5 {
    margin: 0 0 4px 0;
    color: #374151;
    font-weight: 600;
    font-size: 0.95rem;
}

.file-preview-info p {
    margin: 0;
    color: #6b7280;
    font-size: 0.875rem;
}

.remove-file {
    background: none;
    border: none;
    color: #9ca3af;
    cursor: pointer;
    padding: 4px;
    border-radius: 4px;
}

.remove-file:hover {
    color: #ef4444;
    background: #fee2e2;
}

/* Current File Display */
.current-file-display {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px;
    background: #f8fafc;
    border-radius: 8px;
    border: 1px dashed #d1d5db;
    margin-bottom: 16px;
}

.current-file-icon {
    width: 48px;
    height: 48px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #eef2ff;
    color: #4f46e5;
    border-radius: 8px;
    font-size: 1.25rem;
}

.current-file-info {
    flex: 1;
}

.current-file-info h6 {
    margin: 0 0 4px 0;
    color: #374151;
    font-weight: 600;
    font-size: 0.95rem;
}

.current-file-info p {
    margin: 0;
    color: #6b7280;
    font-size: 0.875rem;
}

.file-update-note {
    font-size: 0.875rem;
    color: #6b7280;
    background: #fef3c7;
    padding: 8px 12px;
    border-radius: 6px;
    border: 1px solid #fde68a;
    margin-top: 8px;
}

.form-hint {
    font-size: 0.75rem;
    color: #6b7280;
    margin-top: 4px;
    line-height: 1.4;
}

/* Checkbox Styles */
.checkbox-group {
    display: flex;
    align-items: center;
    gap: 12px;
    cursor: pointer;
    padding: 8px 0;
}

.checkbox-input {
    width: 20px;
    height: 20px;
    cursor: pointer;
    border-radius: 4px;
    border: 2px solid #d1d5db;
    appearance: none;
    position: relative;
    transition: all 0.2s ease;
}

.checkbox-input:checked {
    background-color: #4f46e5;
    border-color: #4f46e5;
}

.checkbox-input:checked::after {
    content: "✓";
    position: absolute;
    top: 50%;
    left: 50%;
    transform: translate(-50%, -50%);
    color: white;
    font-size: 12px;
    font-weight: bold;
}

.checkbox-input:focus {
    outline: none;
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.checkbox-label {
    display: flex;
    align-items: center;
    gap: 8px;
    cursor: pointer;
    font-size: 0.95rem;
    color: #374151;
    font-weight: 500;
}

.checkbox-custom {
    width: 20px;
    height: 20px;
    border: 2px solid #9ca3af;
    border-radius: 4px;
    display: inline-block;
    position: relative;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    background: white;
}

.checkbox-input:checked + .checkbox-label .checkbox-custom {
    background: #4f46e5;
    border-color: #4f46e5;
}

.checkbox-input:checked + .checkbox-label .checkbox-custom::after {
    content: "✓";
    position: absolute;
    top: 50%;
    left: 50%;
    transform: translate(-50%, -50%);
    color: white;
    font-size: 12px;
    font-weight: bold;
}

/* Form Actions */
.form-actions {
    grid-column: 1 / -1;
    display: flex;
    gap: 12px;
    justify-content: flex-end;
    padding-top: 24px;
    border-top: 1px solid #e5e7eb;
    margin-top: 24px;
}

.btn-secondary {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 12px 24px;
    background: #f3f4f6;
    color: #374151;
    border: 2px solid #e5e7eb;
    border-radius: 8px;
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    text-decoration: none;
}

.btn-secondary:hover {
    background: #e5e7eb;
    border-color: #d1d5db;
    transform: translateY(-2px);
}

.btn-primary {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 12px 24px;
    background: linear-gradient(135deg, #4f46e5, #4338ca);
    color: white;
    border: none;
    border-radius: 8px;
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    text-decoration: none;
    box-shadow: 0 4px 6px -1px rgba(79, 70, 229, 0.2);
}

.btn-primary:hover {
    background: linear-gradient(135deg, #4338ca, #3730a3);
    transform: translateY(-2px);
    box-shadow: 0 10px 15px -3px rgba(79, 70, 229, 0.3), 0 4px 6px -4px rgba(79, 70, 229, 0.2);
}

.btn-primary:active {
    transform: translateY(0);
}

.btn-danger {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 12px 24px;
    background: linear-gradient(135deg, #ef4444, #dc2626);
    color: white;
    border: none;
    border-radius: 8px;
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    text-decoration: none;
    box-shadow: 0 4px 6px -1px rgba(239, 68, 68, 0.2);
}

.btn-danger:hover {
    background: linear-gradient(135deg, #dc2626, #b91c1c);
    transform: translateY(-2px);
    box-shadow: 0 10px 15px -3px rgba(239, 68, 68, 0.3), 0 4px 6px -4px rgba(239, 68, 68, 0.2);
}

.btn-danger:active {
    transform: translateY(0);
}

/* Filters */
.filters-section {
    margin-top: 24px;
}

.filters-section.compact {
    margin-top: 20px;
}

.filters-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 16px;
    align-items: start;
}

.filters-grid.compact-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 16px;
    align-items: start;
}

.search-input {
    padding: 12px 16px;
    border: 2px solid #d1d5db;
    border-radius: 8px;
    font-size: 0.95rem;
    color: #1f2937;
    background: white;
    width: 100%;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%239ca3af' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Ccircle cx='11' cy='11' r='8'/%3E%3Cpath d='m21 21-4.35-4.35'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 12px center;
    background-size: 16px;
    padding-right: 40px;
}

.search-input:focus {
    outline: none;
    border-color: #4f46e5;
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}

.filter-group {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.filter-actions {
    display: flex;
    gap: 8px;
    align-items: flex-end;
}

.btn-apply-filters {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 12px 24px;
    background: linear-gradient(135deg, #4f46e5, #4338ca);
    color: white;
    border: none;
    border-radius: 8px;
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    width: 100%;
    justify-content: center;
    box-shadow: 0 4px 6px -1px rgba(79, 70, 229, 0.2);
}

.btn-apply-filters:hover {
    background: linear-gradient(135deg, #4338ca, #3730a3);
    transform: translateY(-2px);
    box-shadow: 0 10px 15px -3px rgba(79, 70, 229, 0.3), 0 4px 6px -4px rgba(79, 70, 229, 0.2);
}

.btn-export {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 20px;
    background: linear-gradient(135deg, #10b981, #059669);
    color: white;
    border: none;
    border-radius: 8px;
    font-weight: 600;
    font-size: 0.875rem;
    cursor: pointer;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    box-shadow: 0 4px 6px -1px rgba(16, 185, 129, 0.2);
}

.btn-export:hover {
    background: linear-gradient(135deg, #059669, #047857);
    transform: translateY(-2px);
    box-shadow: 0 10px 15px -3px rgba(16, 185, 129, 0.3), 0 4px 6px -4px rgba(16, 185, 129, 0.2);
}

/* Bulk Actions */
.bulk-actions-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 20px;
    background: #f8fafc;
    border-bottom: 1px solid #e5e7eb;
    margin-bottom: 20px;
    border-radius: 8px 8px 0 0;
}

.bulk-controls {
    display: flex;
    gap: 12px;
    align-items: center;
}

.results-count {
    font-size: 0.875rem;
    color: #6b7280;
    font-weight: 600;
    background: white;
    padding: 6px 12px;
    border-radius: 20px;
    border: 1px solid #e5e7eb;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
}

/* Table Styles */
.table-responsive {
    overflow-x: auto;
    border-radius: 8px;
    border: 1px solid #e5e7eb;
    background: white;
    box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1), 0 1px 2px 0 rgba(0, 0, 0, 0.06);
}

.data-table {
    width: 100%;
    border-collapse: collapse;
    background: white;
    min-width: 1000px;
}

.data-table thead {
    background: linear-gradient(135deg, #f8fafc, #f1f5f9);
}

.data-table th {
    padding: 16px 20px;
    text-align: left;
    font-weight: 600;
    color: #374151;
    font-size: 0.875rem;
    border-bottom: 2px solid #e5e7eb;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    white-space: nowrap;
}

.data-table td {
    padding: 16px 20px;
    border-bottom: 1px solid #e5e7eb;
    vertical-align: middle;
    font-size: 0.95rem;
}

.data-table tbody tr {
    transition: all 0.2s ease;
}

.data-table tbody tr:hover {
    background: #f9fafb;
}

.data-table tbody tr:last-child td {
    border-bottom: none;
}

/* eBook Info Styles */
.ebook-info {
    display: flex;
    align-items: center;
    gap: 16px;
}

.ebook-thumb {
    width: 48px;
    height: 72px;
    object-fit: cover;
    border-radius: 6px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
    flex-shrink: 0;
    border: 1px solid #e5e7eb;
}

.ebook-thumb.placeholder {
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #f3f4f6, #e5e7eb);
    color: #9ca3af;
    border: 1px solid #e5e7eb;
    font-size: 1.5rem;
}

.ebook-details {
    flex: 1;
    min-width: 0;
}

.ebook-title {
    display: block;
    font-weight: 600;
    color: #1f2937;
    margin-bottom: 6px;
    line-height: 1.4;
    font-size: 1rem;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.ebook-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.ebook-meta .meta-item {
    font-size: 0.75rem;
    color: #6b7280;
    background: #f3f4f6;
    padding: 3px 8px;
    border-radius: 12px;
    white-space: nowrap;
    border: 1px solid #e5e7eb;
}

/* Badge Styles */
.badge {
    display: inline-flex;
    align-items: center;
    padding: 6px 12px;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    line-height: 1;
    border: 1px solid transparent;
}

.badge-success {
    background: #d1fae5;
    color: #065f46;
    border-color: #10b981;
}

.badge-warning {
    background: #fef3c7;
    color: #92400e;
    border-color: #f59e0b;
}

.badge-secondary {
    background: #e5e7eb;
    color: #374151;
    border-color: #9ca3af;
}

.badge-info {
    background: #dbeafe;
    color: #1e40af;
    border-color: #3b82f6;
}

.badge-danger {
    background: #fee2e2;
    color: #991b1b;
    border-color: #ef4444;
}

.badge-primary {
    background: #e0e7ff;
    color: #3730a3;
    border-color: #4f46e5;
}

/* Action Buttons */
.action-buttons {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}

.btn-action {
    width: 36px;
    height: 36px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    background: white;
    color: #6b7280;
    text-decoration: none;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    cursor: pointer;
    padding: 0;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
}

.btn-action:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
}

.btn-edit {
    border-color: #93c5fd;
    color: #1d4ed8;
    background: #eff6ff;
}

.btn-edit:hover {
    background: #dbeafe;
    border-color: #3b82f6;
    color: #1e40af;
}

.btn-view {
    border-color: #86efac;
    color: #15803d;
    background: #f0fdf4;
}

.btn-view:hover {
    background: #dcfce7;
    border-color: #22c55e;
    color: #166534;
}

.btn-download {
    border-color: #a5b4fc;
    color: #4f46e5;
    background: #eef2ff;
}

.btn-download:hover {
    background: #e0e7ff;
    border-color: #6366f1;
    color: #3730a3;
}

.btn-delete {
    border-color: #fca5a5;
    color: #dc2626;
    background: #fef2f2;
}

.btn-delete:hover {
    background: #fee2e2;
    border-color: #ef4444;
    color: #991b1b;
}

/* Stat Numbers */
.stat-number {
    font-weight: 700;
    color: #1f2937;
    font-size: 1.125rem;
}

.date-value {
    font-weight: 600;
    color: #1f2937;
    font-size: 0.95rem;
}

.text-muted {
    font-size: 0.75rem;
    color: #6b7280;
    display: block;
    line-height: 1.4;
}

.text-center {
    text-align: center;
}

.text-danger {
    color: #dc2626;
    font-weight: 500;
}

/* Empty State */
.empty-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 80px 40px;
    text-align: center;
    background: white;
    border-radius: 8px;
}

.empty-state.compact {
    padding: 60px 32px;
}

.empty-icon {
    color: #d1d5db;
    margin-bottom: 24px;
    width: 80px;
    height: 80px;
}

.empty-state h3 {
    margin: 0 0 16px 0;
    color: #374151;
    font-size: 1.5rem;
    font-weight: 600;
}

.empty-state p {
    margin: 0 0 32px 0;
    color: #6b7280;
    max-width: 400px;
    line-height: 1.6;
    font-size: 1rem;
}

/* Toast Notifications */
#toastContainer {
    position: fixed;
    top: 24px;
    right: 24px;
    z-index: 1001;
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.toast {
    min-width: 320px;
    max-width: 400px;
    background: white;
    border-radius: 8px;
    box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 16px;
    animation: slideInRight 0.3s ease;
    border-left: 4px solid;
    position: relative;
    overflow: hidden;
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
    border-left-color: #10b981;
    background: #f0fdf4;
}

.toast-error {
    border-left-color: #ef4444;
    background: #fef2f2;
}

.toast-warning {
    border-left-color: #f59e0b;
    background: #fefce8;
}

.toast-info {
    border-left-color: #3b82f6;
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
    border-radius: 50%;
    background: white;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.toast-message {
    flex: 1;
    font-size: 0.95rem;
    color: #374151;
    font-weight: 500;
}

.toast-close {
    background: none;
    border: none;
    color: #9ca3af;
    font-size: 1.5rem;
    cursor: pointer;
    padding: 0;
    width: 24px;
    height: 24px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    border-radius: 4px;
    transition: all 0.2s ease;
}

.toast-close:hover {
    color: #6b7280;
    background: rgba(0,0,0,0.05);
}

/* Request Stats */
.stats-row {
    display: flex;
    gap: 20px;
    margin: 24px 0;
    flex-wrap: wrap;
}

.stat-box {
    flex: 1;
    min-width: 150px;
    padding: 24px;
    background: white;
    border-radius: 12px;
    text-align: center;
    border-top: 4px solid #3b82f6;
    box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
    transition: all 0.3s ease;
}

.stat-box:hover {
    transform: translateY(-4px);
    box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -4px rgba(0, 0, 0, 0.06);
}

.stat-box.warning {
    border-top-color: #f59e0b;
    background: linear-gradient(135deg, #fef3c7, #fde68a);
}

.stat-box.success {
    border-top-color: #10b981;
    background: linear-gradient(135deg, #d1fae5, #a7f3d0);
}

.stat-box.danger {
    border-top-color: #ef4444;
    background: linear-gradient(135deg, #fee2e2, #fecaca);
}

.stat-box.secondary {
    border-top-color: #6b7280;
    background: linear-gradient(135deg, #e5e7eb, #d1d5db);
}

.stat-box .stat-number {
    font-size: 2.5rem;
    font-weight: 800;
    color: #111827;
    margin-bottom: 8px;
    line-height: 1;
}

.stat-box .stat-label {
    font-size: 0.875rem;
    color: #4b5563;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    font-weight: 600;
}

/* Reports Grid */
.reports-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 24px;
}

.report-card {
    background: white;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    padding: 24px;
    box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
}

.report-card.full-width {
    grid-column: 1 / -1;
}

.report-card h3 {
    margin-top: 0;
    margin-bottom: 20px;
    color: #1f2937;
    font-size: 1.25rem;
    font-weight: 700;
    padding-bottom: 12px;
    border-bottom: 2px solid #e5e7eb;
}

.report-chart {
    max-height: 400px;
    overflow-y: auto;
}

.stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 20px;
}

.quick-stat {
    background: white;
    border-radius: 8px;
    padding: 20px;
    text-align: center;
    border-left: 4px solid #4f46e5;
    box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05);
    transition: all 0.3s ease;
}

.quick-stat:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
}

.quick-stat .stat-value {
    font-size: 2.5rem;
    font-weight: 800;
    color: #1f2937;
    margin-bottom: 8px;
    line-height: 1;
}

.quick-stat .stat-label {
    font-size: 0.875rem;
    color: #6b7280;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    font-weight: 600;
}

/* Additional button styles for request management */
.btn-success {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 12px 24px;
    background: linear-gradient(135deg, #10b981, #059669);
    color: white;
    border: none;
    border-radius: 8px;
    font-weight: 600;
    font-size: 0.95rem;
    cursor: pointer;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    text-decoration: none;
    box-shadow: 0 4px 6px -1px rgba(16, 185, 129, 0.2);
}

.btn-success:hover {
    background: linear-gradient(135deg, #059669, #047857);
    transform: translateY(-2px);
    box-shadow: 0 10px 15px -3px rgba(16, 185, 129, 0.3), 0 4px 6px -4px rgba(16, 185, 129, 0.2);
}

/* eBook Detail View Styles */
.ebook-detail-view {
    padding: 0;
}

.ebook-detail-header {
    display: flex;
    gap: 32px;
    margin-bottom: 32px;
    padding-bottom: 24px;
    border-bottom: 1px solid #e5e7eb;
    flex-wrap: wrap;
}

.ebook-detail-cover {
    width: 200px;
    height: 300px;
    object-fit: cover;
    border-radius: 12px;
    box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -4px rgba(0, 0, 0, 0.1);
    border: 1px solid #e5e7eb;
    flex-shrink: 0;
}

.ebook-detail-cover.placeholder {
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #f3f4f6, #e5e7eb);
    color: #9ca3af;
    border: 1px solid #e5e7eb;
    font-size: 4rem;
}

.ebook-detail-title {
    flex: 1;
    min-width: 300px;
}

.ebook-detail-title h1 {
    margin: 0 0 12px 0;
    color: #1f2937;
    font-size: 2rem;
    font-weight: 800;
    line-height: 1.2;
}

.ebook-detail-title h2 {
    margin: 0 0 24px 0;
    color: #6b7280;
    font-size: 1.25rem;
    font-weight: 600;
    font-style: italic;
}

.ebook-detail-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    margin-top: 24px;
}

.ebook-detail-meta .meta-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 16px;
    background: #f8fafc;
    border-radius: 8px;
    border: 1px solid #e5e7eb;
    color: #4b5563;
    font-size: 0.875rem;
    font-weight: 500;
}

.ebook-detail-stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 16px;
    margin-bottom: 32px;
    padding: 24px;
    background: #f8fafc;
    border-radius: 12px;
    border: 1px solid #e5e7eb;
}

.ebook-detail-stats .stat-box {
    text-align: center;
    padding: 20px;
    background: white;
    border-radius: 8px;
    border: 1px solid #e5e7eb;
    transition: all 0.3s ease;
    box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05);
}

.ebook-detail-stats .stat-box:hover {
    transform: translateY(-4px);
    box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -4px rgba(0, 0, 0, 0.06);
}

.ebook-detail-stats .stat-value {
    font-size: 2rem;
    font-weight: 700;
    color: #1f2937;
    margin-bottom: 8px;
}

.ebook-detail-stats .stat-label {
    font-size: 0.875rem;
    color: #6b7280;
    font-weight: 500;
}

.ebook-detail-info {
    display: flex;
    flex-direction: column;
    gap: 24px;
}

.info-section {
    background: white;
    padding: 24px;
    border-radius: 12px;
    border: 1px solid #e5e7eb;
    box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05);
}

.info-section h3 {
    margin: 0 0 16px 0;
    color: #1f2937;
    font-size: 1.25rem;
    font-weight: 700;
    padding-bottom: 12px;
    border-bottom: 2px solid #e5e7eb;
}

.info-section p {
    margin: 0;
    color: #4b5563;
    line-height: 1.7;
    font-size: 1rem;
}

.info-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 20px;
}

.info-item {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.info-item label {
    font-size: 0.875rem;
    color: #6b7280;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.info-item span {
    font-size: 1rem;
    color: #1f2937;
    font-weight: 500;
    line-height: 1.5;
}

.info-item.full-width {
    grid-column: 1 / -1;
}

.file-info {
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 16px;
    background: #f8fafc;
    border-radius: 8px;
    border: 1px solid #e5e7eb;
}

.file-icon {
    font-size: 2.5rem;
    width: 64px;
    height: 64px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: white;
    border-radius: 8px;
    border: 1px solid #e5e7eb;
}

.file-details {
    flex: 1;
}

.file-details strong {
    display: block;
    color: #1f2937;
    font-weight: 600;
    margin-bottom: 8px;
    font-size: 1rem;
}

.file-meta {
    display: flex;
    gap: 16px;
    flex-wrap: wrap;
}

.file-meta span {
    font-size: 0.875rem;
    color: #6b7280;
    background: white;
    padding: 4px 8px;
    border-radius: 4px;
    border: 1px solid #e5e7eb;
}

.ebook-detail-actions {
    display: flex;
    gap: 16px;
    margin-top: 32px;
    padding-top: 24px;
    border-top: 1px solid #e5e7eb;
}

.request-detail-view {
    padding: 0;
}

.request-detail-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    margin-bottom: 32px;
    padding-bottom: 24px;
    border-bottom: 1px solid #e5e7eb;
    flex-wrap: wrap;
    gap: 16px;
}

.request-detail-header h2 {
    margin: 0;
    color: #1f2937;
    font-size: 1.75rem;
    font-weight: 700;
}

.request-status {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}

/* Update action buttons for request table */
.action-buttons .btn-success,
.action-buttons .btn-danger,
.action-buttons .btn-secondary {
    width: 36px;
    height: 36px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 8px;
    transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    cursor: pointer;
    padding: 0;
    border: none;
    box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
}

.action-buttons .btn-success {
    background: linear-gradient(135deg, #10b981, #059669);
    color: white;
}

.action-buttons .btn-success:hover {
    background: linear-gradient(135deg, #059669, #047857);
    transform: translateY(-2px);
    box-shadow: 0 4px 6px -1px rgba(16, 185, 129, 0.3), 0 2px 4px -1px rgba(16, 185, 129, 0.2);
}

.action-buttons .btn-danger {
    background: linear-gradient(135deg, #ef4444, #dc2626);
    color: white;
}

.action-buttons .btn-danger:hover {
    background: linear-gradient(135deg, #dc2626, #b91c1c);
    transform: translateY(-2px);
    box-shadow: 0 4px 6px -1px rgba(239, 68, 68, 0.3), 0 2px 4px -1px rgba(239, 68, 68, 0.2);
}

.action-buttons .btn-secondary {
    background: linear-gradient(135deg, #6b7280, #4b5563);
    color: white;
}

.action-buttons .btn-secondary:hover {
    background: linear-gradient(135deg, #4b5563, #374151);
    transform: translateY(-2px);
    box-shadow: 0 4px 6px -1px rgba(107, 114, 128, 0.3), 0 2px 4px -1px rgba(107, 114, 128, 0.2);
}

/* Responsive Design */
@media (max-width: 1200px) {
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
    
    .stats-bar {
        grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    }
    
    .form-grid {
        grid-template-columns: 1fr;
    }
    
    .filters-grid.compact-grid {
        grid-template-columns: 1fr;
    }
    
    .reports-grid {
        grid-template-columns: 1fr;
    }
    
    .ebook-detail-header {
        flex-direction: column;
        align-items: center;
        text-align: center;
    }
    
    .ebook-detail-meta {
        justify-content: center;
    }
    
    .ebook-detail-title {
        text-align: center;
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
    
    .stats-bar {
        grid-template-columns: 1fr;
    }
    
    .tabs {
        flex-direction: column;
    }
    
    .tab-btn {
        border-bottom: none;
        border-left: 3px solid transparent;
        border-radius: 0 8px 8px 0;
        width: 100%;
    }
    
    .tab-btn.active {
        border-left-color: #4f46e5;
        border-bottom: none;
    }
    
    .card-inner {
        padding: 20px;
    }
    
    .bulk-actions-bar {
        flex-direction: column;
        gap: 16px;
        align-items: stretch;
    }
    
    .bulk-controls {
        flex-direction: column;
        align-items: stretch;
    }
    
    .bulk-controls .form-select {
        width: 100%;
    }
    
    .form-actions {
        flex-direction: column;
    }
    
    .form-actions .btn-primary,
    .form-actions .btn-secondary,
    .form-actions .btn-danger {
        width: 100%;
        justify-content: center;
    }
    
    .data-table {
        font-size: 0.875rem;
        min-width: auto;
    }
    
    .data-table th,
    .data-table td {
        padding: 12px 16px;
    }
    
    .action-buttons {
        flex-direction: row;
        flex-wrap: nowrap;
    }
    
    .btn-action {
        width: 32px;
        height: 32px;
    }
    
    .ebook-info {
        flex-direction: column;
        align-items: flex-start;
        gap: 12px;
    }
    
    .ebook-thumb {
        width: 64px;
        height: 96px;
    }
    
    .stats-row {
        flex-direction: column;
    }
    
    .stat-box {
        min-width: 100%;
    }
    
    .info-grid {
        grid-template-columns: 1fr;
    }
    
    .request-detail-header {
        flex-direction: column;
        align-items: flex-start;
        gap: 12px;
    }
    
    .request-status {
        justify-content: flex-start;
    }
    
    .ebook-detail-cover {
        width: 150px;
        height: 225px;
    }
    
    .ebook-detail-actions {
        flex-direction: column;
    }
    
    .ebook-detail-actions .btn-primary,
    .ebook-detail-actions .btn-secondary {
        width: 100%;
        justify-content: center;
    }
    
    .modal-content {
        width: 95%;
        margin: 20px auto;
    }
}

@media (max-width: 480px) {
    .page-title {
        font-size: 1.5rem;
    }
    
    .btn-refresh,
    .btn-export,
    .btn-apply-filters {
        width: 100%;
        justify-content: center;
    }
    
    .ebook-detail-stats {
        grid-template-columns: 1fr;
    }
    
    .file-upload-container {
        padding: 20px;
    }
    
    .file-upload-preview {
        flex-direction: column;
        text-align: center;
    }
    
    .current-file-display {
        flex-direction: column;
        text-align: center;
        gap: 16px;
    }
}
</style>

<?php include __DIR__ . '/_footer.php'; ?>