<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_login();

$pdo = DB::conn();
$user = current_user();

// Get ebook ID
$ebook_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if (!$ebook_id) {
    header('Location: ebooks.php');
    exit;
}

// Fetch ebook details
$stmt = $pdo->prepare('
    SELECT e.*, c.name as category_name 
    FROM ebooks e 
    LEFT JOIN ebook_categories c ON e.category_id = c.id 
    WHERE e.id = ?
');
$stmt->execute([$ebook_id]);
$ebook = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$ebook) {
    header('Location: ebooks.php');
    exit;
}

// Check if user has access
$has_access = true;
if ($ebook['access_type'] == 'restricted') {
    // Check if user is admin/librarian or has approved access
    if (!in_array($user['role'], ['admin', 'librarian'])) {
        $stmt = $pdo->prepare('
            SELECT COUNT(*) 
            FROM ebook_requests 
            WHERE ebook_id = ? 
            AND patron_id = ? 
            AND status = "approved"
            AND access_expiry_date >= CURDATE()
        ');
        $stmt->execute([$ebook_id, $user['patron_id']]);
        $has_access = $stmt->fetchColumn() > 0;
    }
}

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
        'epub' => '📚',
        'mobi' => '📘',
        'doc' => '📄',
        'docx' => '📄',
        'txt' => '📝'
    ];
    return $icons[$format] ?? '📁';
}

// Handle view count update (only count once per session)
session_start();
$view_key = 'ebook_viewed_' . $ebook_id;
if (!isset($_SESSION[$view_key])) {
    $stmt = $pdo->prepare('UPDATE ebooks SET view_count = view_count + 1 WHERE id = ?');
    $stmt->execute([$ebook_id]);
    $_SESSION[$view_key] = true;
}

// Handle download
if (isset($_GET['download'])) {
    if ($has_access && $ebook['allow_download']) {
        $file_path = '../uploads/ebooks/' . $ebook['file_path'];
        if (file_exists($file_path)) {
            // Update download count
            $stmt = $pdo->prepare('UPDATE ebooks SET download_count = download_count + 1 WHERE id = ?');
            $stmt->execute([$ebook_id]);
            
            // Log the download
            $stmt = $pdo->prepare('
                INSERT INTO ebook_access_logs (ebook_id, patron_id, access_type, access_date)
                VALUES (?, ?, "download", NOW())
            ');
            $stmt->execute([$ebook_id, $user['patron_id']]);
            
            // Send file
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . basename($ebook['file_path']) . '"');
            header('Content-Length: ' . filesize($file_path));
            readfile($file_path);
            exit;
        }
    }
    header('Location: preview_ebook.php?id=' . $ebook_id);
    exit;
}

// Log view access
$stmt = $pdo->prepare('
    INSERT INTO ebook_access_logs (ebook_id, patron_id, access_type, access_date)
    VALUES (?, ?, "view", NOW())
');
$stmt->execute([$ebook_id, $user['patron_id']]);

include __DIR__ . '/_header.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Preview: <?php echo htmlspecialchars($ebook['title']); ?> - Library System</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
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
            
            --radius-sm: 0.375rem;
            --radius: 0.5rem;
            --radius-md: 0.75rem;
            --radius-lg: 1rem;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            color: var(--gray-800);
            padding: 20px;
        }

        .container {
            max-width: 1200px;
            margin: 0 auto;
        }

        .header {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border-radius: var(--radius-lg);
            padding: 30px;
            margin-bottom: 30px;
            box-shadow: var(--shadow-lg);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .header-content {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 20px;
        }

        .header-title h1 {
            font-size: 2rem;
            font-weight: 800;
            color: var(--gray-900);
            margin-bottom: 8px;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .header-title p {
            font-size: 1.125rem;
            color: var(--gray-600);
            font-weight: 500;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 20px;
            border: none;
            border-radius: var(--radius);
            font-weight: 600;
            font-size: 0.95rem;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
        }

        .btn-primary {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white;
            box-shadow: 0 4px 6px -1px rgba(79, 70, 229, 0.3);
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 15px -3px rgba(79, 70, 229, 0.4);
        }

        .btn-secondary {
            background: var(--gray-200);
            color: var(--gray-700);
        }

        .btn-secondary:hover {
            background: var(--gray-300);
        }

        .btn-success {
            background: var(--success);
            color: white;
        }

        .btn-success:hover {
            background: var(--secondary-dark);
        }

        .main-content {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border-radius: var(--radius-lg);
            padding: 40px;
            box-shadow: var(--shadow-lg);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .ebook-preview {
            display: grid;
            grid-template-columns: 300px 1fr;
            gap: 40px;
        }

        .ebook-cover {
            width: 300px;
            height: 400px;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: var(--shadow-lg);
            background: linear-gradient(135deg, var(--primary-light), #e0e7ff);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .ebook-cover img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .ebook-cover.placeholder {
            color: var(--primary);
            font-size: 4rem;
        }

        .ebook-details {
            flex: 1;
        }

        .ebook-title {
            font-size: 2rem;
            font-weight: 800;
            color: var(--gray-900);
            margin-bottom: 16px;
            line-height: 1.2;
        }

        .ebook-author {
            font-size: 1.25rem;
            color: var(--gray-600);
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .ebook-meta {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .meta-item {
            background: var(--gray-50);
            border-radius: var(--radius);
            padding: 16px;
            border-left: 4px solid var(--primary);
        }

        .meta-label {
            font-size: 0.875rem;
            color: var(--gray-500);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 4px;
        }

        .meta-value {
            font-size: 1.125rem;
            font-weight: 600;
            color: var(--gray-800);
        }

        .ebook-description {
            background: var(--gray-50);
            border-radius: var(--radius);
            padding: 24px;
            margin-bottom: 30px;
            line-height: 1.6;
        }

        .ebook-description h3 {
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--gray-800);
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .ebook-actions {
            display: flex;
            gap: 16px;
            flex-wrap: wrap;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 16px;
            margin-top: 40px;
            padding-top: 30px;
            border-top: 2px solid var(--gray-200);
        }

        .stat-item {
            text-align: center;
            padding: 20px;
            background: var(--gray-50);
            border-radius: var(--radius);
        }

        .stat-value {
            font-size: 2rem;
            font-weight: 800;
            color: var(--gray-900);
            margin-bottom: 8px;
        }

        .stat-label {
            font-size: 0.875rem;
            color: var(--gray-500);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .access-restricted {
            background: linear-gradient(135deg, #fef3c7, #fde68a);
            border: 2px solid var(--warning);
            border-radius: var(--radius);
            padding: 30px;
            text-align: center;
            margin-top: 40px;
        }

        .access-restricted i {
            font-size: 4rem;
            color: var(--warning);
            margin-bottom: 20px;
        }

        .access-restricted h3 {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--gray-800);
            margin-bottom: 16px;
        }

        .access-restricted p {
            color: var(--gray-600);
            margin-bottom: 24px;
            max-width: 600px;
            margin-left: auto;
            margin-right: auto;
        }

        .badge {
            display: inline-block;
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 0.8125rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            white-space: nowrap;
        }

        .badge-success {
            background: linear-gradient(135deg, #d1fae5, #a7f3d0);
            color: #065f46;
            border: 1px solid #10b981;
        }

        .badge-warning {
            background: linear-gradient(135deg, #fef3c7, #fde68a);
            color: #92400e;
            border: 1px solid #f59e0b;
        }

        @media (max-width: 768px) {
            body {
                padding: 10px;
            }
            
            .header {
                padding: 20px;
            }
            
            .main-content {
                padding: 20px;
            }
            
            .ebook-preview {
                grid-template-columns: 1fr;
            }
            
            .ebook-cover {
                width: 100%;
                max-width: 300px;
                margin: 0 auto;
            }
            
            .ebook-actions {
                flex-direction: column;
            }
            
            .ebook-actions .btn {
                width: 100%;
                justify-content: center;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <div class="header-content">
                <div class="header-title">
                    <h1><i class="fas fa-book-open"></i> eBook Preview</h1>
                    <p>View and access eBook details</p>
                </div>
                <div>
                    <a href="ebooks.php?tab=manage" class="btn btn-secondary">
                        <i class="fas fa-arrow-left"></i>
                        Back to eBooks
                    </a>
                </div>
            </div>
        </div>
        
        <div class="main-content">
            <?php if (!$has_access && $ebook['access_type'] == 'restricted'): ?>
                <div class="access-restricted">
                    <i class="fas fa-lock"></i>
                    <h3>Access Restricted</h3>
                    <p>This eBook requires special access approval. Please request access from the library administrator.</p>
                    <a href="request_ebook_access.php?id=<?php echo $ebook_id; ?>" class="btn btn-primary">
                        <i class="fas fa-envelope"></i>
                        Request Access
                    </a>
                </div>
            <?php else: ?>
                <div class="ebook-preview">
                    <div class="ebook-cover <?php echo !$ebook['cover_image'] ? 'placeholder' : ''; ?>">
                        <?php if ($ebook['cover_image']): ?>
                            <img src="../uploads/ebook_covers/<?php echo htmlspecialchars($ebook['cover_image']); ?>" 
                                 alt="<?php echo htmlspecialchars($ebook['title']); ?>">
                        <?php else: ?>
                            <i class="fas fa-book"></i>
                        <?php endif; ?>
                    </div>
                    
                    <div class="ebook-details">
                        <h1 class="ebook-title"><?php echo htmlspecialchars($ebook['title']); ?></h1>
                        <div class="ebook-author">
                            <i class="fas fa-user-edit"></i>
                            <?php echo htmlspecialchars($ebook['author']); ?>
                        </div>
                        
                        <div class="ebook-meta">
                            <div class="meta-item">
                                <div class="meta-label">Category</div>
                                <div class="meta-value"><?php echo htmlspecialchars($ebook['category_name'] ?? 'Uncategorized'); ?></div>
                            </div>
                            
                            <div class="meta-item">
                                <div class="meta-label">Publisher</div>
                                <div class="meta-value"><?php echo htmlspecialchars($ebook['publisher'] ?? 'Not specified'); ?></div>
                            </div>
                            
                            <div class="meta-item">
                                <div class="meta-label">Year Published</div>
                                <div class="meta-value"><?php echo htmlspecialchars($ebook['year_published'] ?? 'N/A'); ?></div>
                            </div>
                            
                            <div class="meta-item">
                                <div class="meta-label">ISBN</div>
                                <div class="meta-value"><?php echo htmlspecialchars($ebook['isbn'] ?? 'Not available'); ?></div>
                            </div>
                            
                            <div class="meta-item">
                                <div class="meta-label">Format</div>
                                <div class="meta-value"><?php echo strtoupper($ebook['file_format']); ?> <?php echo getFileIcon($ebook['file_format']); ?></div>
                            </div>
                            
                            <div class="meta-item">
                                <div class="meta-label">File Size</div>
                                <div class="meta-value"><?php echo formatFileSize($ebook['file_size']); ?></div>
                            </div>
                        </div>
                        
                        <?php if ($ebook['description']): ?>
                            <div class="ebook-description">
                                <h3><i class="fas fa-align-left"></i> Description</h3>
                                <p><?php echo nl2br(htmlspecialchars($ebook['description'])); ?></p>
                            </div>
                        <?php endif; ?>
                        
                        <div class="ebook-actions">
                            <?php if ($ebook['allow_download'] && $has_access): ?>
                                <a href="preview_ebook.php?id=<?php echo $ebook_id; ?>&download=1" class="btn btn-success">
                                    <i class="fas fa-download"></i>
                                    Download eBook
                                </a>
                            <?php endif; ?>
                            
                            <?php if (in_array($user['role'], ['admin', 'librarian'])): ?>
                                <a href="edit_ebook.php?id=<?php echo $ebook_id; ?>" class="btn btn-primary">
                                    <i class="fas fa-edit"></i>
                                    Edit Details
                                </a>
                            <?php endif; ?>
                            
                            <?php if ($ebook['view_only']): ?>
                                <span class="badge badge-warning">
                                    <i class="fas fa-eye"></i>
                                    View Only - Download Disabled
                                </span>
                            <?php endif; ?>
                            
                            <?php if ($ebook['access_type'] == 'restricted'): ?>
                                <span class="badge badge-warning">
                                    <i class="fas fa-lock"></i>
                                    Restricted Access
                                </span>
                            <?php else: ?>
                                <span class="badge badge-success">
                                    <i class="fas fa-unlock"></i>
                                    Free Access
                                </span>
                            <?php endif; ?>
                        </div>
                        
                        <div class="stats-grid">
                            <div class="stat-item">
                                <div class="stat-value"><?php echo number_format($ebook['view_count']); ?></div>
                                <div class="stat-label">Total Views</div>
                            </div>
                            <div class="stat-item">
                                <div class="stat-value"><?php echo number_format($ebook['download_count']); ?></div>
                                <div class="stat-label">Downloads</div>
                            </div>
                            <div class="stat-item">
                                <div class="stat-value"><?php echo $ebook['access_duration_days']; ?></div>
                                <div class="stat-label">Access Days</div>
                            </div>
                            <div class="stat-item">
                                <div class="stat-value">
                                    <?php echo date('M d, Y', strtotime($ebook['created_at'])); ?>
                                </div>
                                <div class="stat-label">Uploaded</div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        // Add confirmation for download
        const downloadBtn = document.querySelector('a[href*="download=1"]');
        if (downloadBtn) {
            downloadBtn.addEventListener('click', function(e) {
                if (!confirm('Are you sure you want to download this eBook?')) {
                    e.preventDefault();
                }
            });
        }
    });
    </script>
</body>
</html>