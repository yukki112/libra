<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_login();
require_role(['admin', 'librarian']);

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

// Get categories for dropdown
$categories = $pdo->query('SELECT id, name FROM ebook_categories WHERE is_active = 1 ORDER BY name')->fetchAll();

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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
    
    // Handle cover image upload
    $cover_image = $ebook['cover_image'];
    if (isset($_FILES['cover_image']) && $_FILES['cover_image']['error'] === UPLOAD_ERR_OK) {
        // Delete old cover image if exists
        if ($cover_image && file_exists('../uploads/ebook_covers/' . $cover_image)) {
            unlink('../uploads/ebook_covers/' . $cover_image);
        }
        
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
    
    // Handle eBook file upload
    $file_path = $ebook['file_path'];
    $file_format = $ebook['file_format'];
    $file_size = $ebook['file_size'];
    
    if (isset($_FILES['ebook_file']) && $_FILES['ebook_file']['error'] === UPLOAD_ERR_OK) {
        // Delete old file if exists
        if ($file_path && file_exists('../uploads/ebooks/' . $file_path)) {
            unlink('../uploads/ebooks/' . $file_path);
        }
        
        $upload_dir = '../uploads/ebooks/';
        $file = $_FILES['ebook_file'];
        $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        $unique_name = uniqid() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $file['name']);
        $target_file = $upload_dir . $unique_name;
        
        if (move_uploaded_file($file['tmp_name'], $target_file)) {
            $file_path = $unique_name;
            $file_format = in_array($file_ext, ['pdf', 'epub', 'mobi', 'txt']) ? $file_ext : 'doc';
            $file_size = $file['size'];
        }
    }
    
    // Update database
    $stmt = $pdo->prepare('
        UPDATE ebooks SET
            title = ?,
            author = ?,
            isbn = ?,
            category_id = ?,
            publisher = ?,
            year_published = ?,
            description = ?,
            cover_image = ?,
            file_path = ?,
            file_format = ?,
            file_size = ?,
            access_type = ?,
            access_duration_days = ?,
            view_only = ?,
            allow_download = ?,
            is_active = ?,
            updated_at = NOW()
        WHERE id = ?
    ');
    
    $stmt->execute([
        $title, $author, $isbn ?: null, $category_id ?: null, $publisher ?: null, $year ?: null,
        $description ?: null, $cover_image ?: null, $file_path, $file_format, $file_size,
        $access_type, $access_duration, $view_only, $allow_download, $is_active, $ebook_id
    ]);
    
    // Log the action
    $logStmt = $pdo->prepare('
        INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
        VALUES (?, "update", "ebooks", ?, ?, NOW())
    ');
    $logStmt->execute([$user['id'], $ebook_id, json_encode(['title' => $title])]);
    
    header('Location: ebooks.php?tab=manage&action=updated');
    exit;
}

include __DIR__ . '/_header.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit eBook - Library System</title>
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

        .main-content {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border-radius: var(--radius-lg);
            padding: 40px;
            box-shadow: var(--shadow-lg);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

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
            color: var(--gray-700);
            font-size: 0.9375rem;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .form-label i {
            color: var(--primary);
            font-size: 1.1em;
        }

        .form-label.required::after {
            content: "*";
            color: var(--danger);
            margin-left: 4px;
        }

        .form-control {
            padding: 12px 16px;
            border: 2px solid var(--gray-300);
            border-radius: var(--radius);
            font-size: 1rem;
            color: var(--gray-800);
            background: white;
            width: 100%;
            transition: all 0.3s ease;
        }

        .form-control:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1);
        }

        .form-select {
            padding: 12px 16px;
            border: 2px solid var(--gray-300);
            border-radius: var(--radius);
            background: white;
            color: var(--gray-800);
            font-size: 1rem;
            transition: all 0.3s ease;
            width: 100%;
            cursor: pointer;
        }

        .form-select:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1);
        }

        .form-textarea {
            padding: 12px 16px;
            border: 2px solid var(--gray-300);
            border-radius: var(--radius);
            background: white;
            color: var(--gray-800);
            font-size: 1rem;
            transition: all 0.3s ease;
            width: 100%;
            font-family: inherit;
            resize: vertical;
            min-height: 120px;
        }

        .form-textarea:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 4px rgba(79, 70, 229, 0.1);
        }

        .form-hint {
            font-size: 0.8125rem;
            color: var(--gray-500);
            margin-top: 4px;
            display: block;
        }

        .file-upload {
            position: relative;
            border: 2px dashed var(--gray-300);
            border-radius: var(--radius);
            padding: 30px 20px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s ease;
            background: var(--gray-50);
        }

        .file-upload:hover {
            border-color: var(--primary);
            background: var(--primary-light);
        }

        .file-upload i {
            font-size: 2.5rem;
            color: var(--primary);
            margin-bottom: 16px;
        }

        .file-upload-text {
            font-size: 1rem;
            font-weight: 600;
            color: var(--gray-700);
            margin-bottom: 8px;
        }

        .file-upload-hint {
            font-size: 0.875rem;
            color: var(--gray-500);
        }

        .file-upload-input {
            position: absolute;
            width: 100%;
            height: 100%;
            top: 0;
            left: 0;
            opacity: 0;
            cursor: pointer;
        }

        .current-file {
            background: var(--gray-100);
            border-radius: var(--radius);
            padding: 12px 16px;
            margin-top: 8px;
            border: 1px solid var(--gray-200);
        }

        .current-file i {
            color: var(--primary);
            margin-right: 8px;
        }

        .checkbox-group {
            display: flex;
            align-items: center;
            gap: 12px;
            cursor: pointer;
        }

        .checkbox-input {
            width: 20px;
            height: 20px;
            cursor: pointer;
        }

        .checkbox-label {
            display: flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            font-size: 1rem;
            color: var(--gray-700);
        }

        .checkbox-custom {
            width: 20px;
            height: 20px;
            border: 2px solid var(--gray-400);
            border-radius: 6px;
            display: inline-block;
            position: relative;
            transition: all 0.3s ease;
        }

        .checkbox-input:checked + .checkbox-label .checkbox-custom {
            background: var(--primary);
            border-color: var(--primary);
        }

        .checkbox-input:checked + .checkbox-label .checkbox-custom::after {
            content: "✓";
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            color: white;
            font-size: 14px;
            font-weight: bold;
        }

        .form-actions {
            grid-column: 1 / -1;
            display: flex;
            gap: 16px;
            justify-content: flex-end;
            padding-top: 32px;
            border-top: 2px solid var(--gray-200);
            margin-top: 20px;
        }

        .alert {
            display: flex;
            align-items: flex-start;
            gap: 16px;
            padding: 20px;
            border-radius: var(--radius);
            margin-bottom: 30px;
            background: linear-gradient(135deg, #fee2e2, #fecaca);
            border: 1px solid #fca5a5;
            color: #991b1b;
            animation: slideIn 0.4s ease;
        }

        @keyframes slideIn {
            from {
                transform: translateY(-20px);
                opacity: 0;
            }
            to {
                transform: translateY(0);
                opacity: 1;
            }
        }

        .alert-icon i {
            font-size: 1.5rem;
        }

        .alert-content {
            flex: 1;
            font-size: 1rem;
            line-height: 1.6;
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
            
            .form-grid {
                grid-template-columns: 1fr;
            }
            
            .form-actions {
                flex-direction: column;
            }
            
            .form-actions .btn {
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
                    <h1><i class="fas fa-edit"></i> Edit eBook</h1>
                    <p>Update details for: <?php echo htmlspecialchars($ebook['title']); ?></p>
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
            <form method="POST" enctype="multipart/form-data" class="form-grid">
                <div class="form-group">
                    <label for="title" class="form-label required">
                        <i class="fas fa-heading"></i>
                        Title
                    </label>
                    <input type="text" id="title" name="title" class="form-control" 
                           value="<?php echo htmlspecialchars($ebook['title']); ?>" 
                           placeholder="Enter eBook title" required>
                </div>
                
                <div class="form-group">
                    <label for="author" class="form-label required">
                        <i class="fas fa-user-edit"></i>
                        Author
                    </label>
                    <input type="text" id="author" name="author" class="form-control" 
                           value="<?php echo htmlspecialchars($ebook['author']); ?>" 
                           placeholder="Enter author name" required>
                </div>
                
                <div class="form-group">
                    <label for="isbn" class="form-label">
                        <i class="fas fa-barcode"></i>
                        ISBN
                    </label>
                    <input type="text" id="isbn" name="isbn" class="form-control" 
                           value="<?php echo htmlspecialchars($ebook['isbn'] ?? ''); ?>"
                           placeholder="Enter ISBN number">
                </div>
                
                <div class="form-group">
                    <label for="category_id" class="form-label">
                        <i class="fas fa-tag"></i>
                        Category
                    </label>
                    <select id="category_id" name="category_id" class="form-select">
                        <option value="">Select Category</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?php echo $cat['id']; ?>" 
                                <?php echo $ebook['category_id'] == $cat['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($cat['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label for="publisher" class="form-label">
                        <i class="fas fa-building"></i>
                        Publisher
                    </label>
                    <input type="text" id="publisher" name="publisher" class="form-control" 
                           value="<?php echo htmlspecialchars($ebook['publisher'] ?? ''); ?>"
                           placeholder="Enter publisher name">
                </div>
                
                <div class="form-group">
                    <label for="year_published" class="form-label">
                        <i class="fas fa-calendar-alt"></i>
                        Year Published
                    </label>
                    <input type="number" id="year_published" name="year_published" class="form-control" 
                           value="<?php echo htmlspecialchars($ebook['year_published'] ?? date('Y')); ?>" 
                           min="1900" max="<?php echo date('Y'); ?>"
                           placeholder="Year">
                </div>
                
                <div class="form-group full-width">
                    <label for="description" class="form-label">
                        <i class="fas fa-align-left"></i>
                        Description
                    </label>
                    <textarea id="description" name="description" class="form-textarea" rows="4" 
                              placeholder="Enter eBook description"><?php echo htmlspecialchars($ebook['description'] ?? ''); ?></textarea>
                </div>
                
                <div class="form-group">
                    <label class="form-label">
                        <i class="fas fa-image"></i>
                        Cover Image
                    </label>
                    <?php if ($ebook['cover_image']): ?>
                        <div class="current-file">
                            <i class="fas fa-file-image"></i>
                            Current: <?php echo htmlspecialchars($ebook['cover_image']); ?>
                        </div>
                    <?php endif; ?>
                    <div class="file-upload">
                        <i class="fas fa-file-image"></i>
                        <div class="file-upload-text">Upload New Cover Image</div>
                        <div class="file-upload-hint">Click to browse or drag & drop</div>
                        <input type="file" id="cover_image" name="cover_image" class="file-upload-input" 
                               accept=".jpg,.jpeg,.png,.gif,.webp">
                    </div>
                    <small class="form-hint">Optional. Max 5MB. Allowed: JPG, PNG, GIF, WebP</small>
                </div>
                
                <div class="form-group">
                    <label class="form-label">
                        <i class="fas fa-file-alt"></i>
                        eBook File
                    </label>
                    <div class="current-file">
                        <i class="fas fa-file"></i>
                        Current: <?php echo htmlspecialchars($ebook['file_path']); ?> 
                        (<?php echo strtoupper($ebook['file_format']); ?>)
                    </div>
                    <div class="file-upload">
                        <i class="fas fa-file-upload"></i>
                        <div class="file-upload-text">Upload New eBook File</div>
                        <div class="file-upload-hint">Click to browse or drag & drop</div>
                        <input type="file" id="ebook_file" name="ebook_file" class="file-upload-input"
                               accept=".pdf,.epub,.mobi,.doc,.docx,.txt">
                    </div>
                    <small class="form-hint">Max 50MB. Allowed: PDF, EPUB, MOBI, DOC, TXT</small>
                </div>
                
                <div class="form-group">
                    <label for="access_type" class="form-label required">
                        <i class="fas fa-lock"></i>
                        Access Type
                    </label>
                    <select id="access_type" name="access_type" class="form-select" required>
                        <option value="free" <?php echo $ebook['access_type'] == 'free' ? 'selected' : ''; ?>>Free Access</option>
                        <option value="restricted" <?php echo $ebook['access_type'] == 'restricted' ? 'selected' : ''; ?>>Restricted Access</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label for="access_duration_days" class="form-label">
                        <i class="fas fa-clock"></i>
                        Access Duration (Days)
                    </label>
                    <input type="number" id="access_duration_days" name="access_duration_days" 
                           class="form-control" value="<?php echo $ebook['access_duration_days']; ?>" 
                           min="1" max="365" required
                           placeholder="Number of days">
                    <small class="form-hint">How long students can access after approval</small>
                </div>
                
                <div class="form-group">
                    <div class="checkbox-group">
                        <input type="checkbox" id="view_only" name="view_only" value="1" 
                               <?php echo $ebook['view_only'] ? 'checked' : ''; ?>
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
                               <?php echo $ebook['allow_download'] ? 'checked' : ''; ?>
                               class="checkbox-input">
                        <label for="allow_download" class="checkbox-label">
                            <span class="checkbox-custom"></span>
                            Allow Download
                        </label>
                    </div>
                </div>
                
                <div class="form-group">
                    <div class="checkbox-group">
                        <input type="checkbox" id="is_active" name="is_active" value="1" 
                               <?php echo $ebook['is_active'] ? 'checked' : ''; ?>
                               class="checkbox-input">
                        <label for="is_active" class="checkbox-label">
                            <span class="checkbox-custom"></span>
                            Active (Visible to students)
                        </label>
                    </div>
                </div>
                
                <div class="form-actions">
                    <a href="ebooks.php?tab=manage" class="btn btn-secondary">
                        <i class="fas fa-times"></i>
                        Cancel
                    </a>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save"></i>
                        Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
    
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        // File upload preview
        const fileInputs = document.querySelectorAll('.file-upload-input');
        fileInputs.forEach(input => {
            input.addEventListener('change', function() {
                const parent = this.closest('.file-upload');
                if (this.files.length > 0) {
                    const fileName = this.files[0].name;
                    const fileSize = (this.files[0].size / (1024 * 1024)).toFixed(2);
                    
                    parent.querySelector('.file-upload-text').textContent = fileName;
                    parent.querySelector('.file-upload-hint').textContent = `${fileSize} MB`;
                    parent.style.borderColor = '#10b981';
                    parent.style.background = '#d1fae5';
                }
            });
        });
    });
    </script>
</body>
</html>