<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
start_app_session();
$user = current_user();

// Database connection for fetching notification counts
require_once __DIR__ . '/../includes/db.php';

// Function to get notification counts for different modules
function getNotificationCounts($role, $pdo) {
    $counts = [
        'view_requested_books' => 0,
        'issued_books' => 0,
        'lost_damaged_report' => 0,
        'clearance' => 0,
        'ebook_requests' => 0,
        'send_message' => 0
    ];
    
    if (!$pdo) return $counts;
    
    try {
        // For admin/librarian/assistant: count pending reservations
        if (in_array($role, ['admin', 'librarian', 'assistant'])) {
            // Count pending reservations for "View Requested Books"
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM reservations WHERE status = 'pending'");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['view_requested_books'] = $result ? (int)$result['count'] : 0;
            
            // Count pending extension requests for "Borrowed Books"
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM extension_requests WHERE status = 'pending'");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['issued_books'] = $result ? (int)$result['count'] : 0;
            
            // Count pending damage/lost reports for "Lost/Damaged Report"
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM lost_damaged_reports WHERE status = 'pending'");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['lost_damaged_report'] = $result ? (int)$result['count'] : 0;
            
            // Count pending clearances for "Clearance"
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM clearances WHERE status = 'pending'");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['clearance'] = $result ? (int)$result['count'] : 0;
            
            // Count pending ebook requests for "E-Book Requests"
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM ebook_requests WHERE status = 'pending'");
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $counts['ebook_requests'] = $result ? (int)$result['count'] : 0;
            
            // Count unread messages sent to admin/librarian for "Send Message To User"
            if ($user_id = $_SESSION['user_id'] ?? null) {
                $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM messages WHERE receiver_id = ? AND (SELECT created_at FROM messages WHERE receiver_id = ? ORDER BY created_at DESC LIMIT 1) > COALESCE((SELECT last_read FROM user_message_reads WHERE user_id = ?), '1970-01-01')");
                $stmt->execute([$user_id, $user_id, $user_id]);
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                $counts['send_message'] = $result ? (int)$result['count'] : 0;
            }
        }
        
        // For students/non_staff: count unread messages from admin
        if (in_array($role, ['student', 'non_staff'])) {
            if ($user_id = $_SESSION['user_id'] ?? null) {
                $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM messages WHERE receiver_id = ? AND (SELECT created_at FROM messages WHERE receiver_id = ? ORDER BY created_at DESC LIMIT 1) > COALESCE((SELECT last_read FROM user_message_reads WHERE user_id = ?), '1970-01-01')");
                $stmt->execute([$user_id, $user_id, $user_id]);
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                $counts['send_message_admin'] = $result ? (int)$result['count'] : 0;
            }
        }
        
    } catch (Exception $e) {
        // Silently fail - counts will remain 0
        error_log("Error fetching notification counts: " . $e->getMessage());
    }
    
    return $counts;
}

// Get notification counts
$notificationCounts = getNotificationCounts($user['role'], $pdo ?? null);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= htmlspecialchars(APP_NAME) ?></title>
    <link rel="stylesheet" href="styles/main.css" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" />
    <style>
        /* Styles for notification badges in sidebar */
        .menu-item {
            position: relative;
        }
        
        .notification-badge {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            background: #ef4444;
            color: white;
            font-size: 11px;
            font-weight: bold;
            min-width: 18px;
            height: 18px;
            border-radius: 9px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 4px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.2);
        }
        
        .sidebar-menu li.active .notification-badge {
            background: white;
            color: #4f46e5;
        }
        
        .menu-item.active {
            background: #4f46e5;
            color: white;
            border-radius: 8px;
            position: relative;
            overflow: hidden;
        }
        
        .menu-item.active::before {
            content: '';
            position: absolute;
            left: 0;
            top: 50%;
            transform: translateY(-50%);
            width: 4px;
            height: 70%;
            background: white;
            border-radius: 0 2px 2px 0;
        }
        
        .menu-item.active i,
        .menu-item.active span,
        .menu-item.active .notification-badge {
            color: white;
        }
        
        .menu-item.active:hover {
            background: #4338ca;
        }
        
        /* Ensure active state is visible */
        .sidebar-menu li.active {
            background: transparent;
        }
    </style>
</head>
<body>
    <div class="app-container">
        <aside class="sidebar">
            <div class="sidebar-header">
                <div style="display:flex;align-items:center;gap:10px;">
                    <!-- Dashboard logo using the custom icon. The container has no gradient and simply shows the logo file -->
                    <div style="width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;overflow:hidden;">
                        <img src="<?= htmlspecialchars(APP_LOGO_URL) ?>" alt="Logo" style="width:100%;height:100%;object-fit:contain;" onerror="this.style.display='none'" />
                    </div>
                    <div>
                        <div style="font-weight:800;color:#1e293b;line-height:1;">LMS</div>
                        <div style="color:#6b7280;font-size:12px;">Library Management</div>
                    </div>
                </div>
            </div>
            <?php if ($user): ?>
            <ul class="sidebar-menu">
                <?php
                $role = $user['role'];
                $items = [
                    ['Dashboard','dashboard.php','fa-gauge',['admin','librarian','assistant','student','non_staff']],
                    ['Manage Books','manage_books.php','fa-book',['admin','librarian','assistant']],
                    ['Library Map','library_map.php','fa-map',['admin','librarian','assistant',]],
                    ['Books','books.php','fa-book',['student','non_staff']],
                    ['Request Book','request_book.php','fa-book-medical',['student','non_staff']],
                    ['My Borrowed Books','my_borrowed_books.php','fa-user-clock',['student','non_staff']],
                     ['View Requested Books','view_requested_books.php','fa-eye',['admin','librarian','assistant']],
                    ['Borrowed Books','issued_books.php','fa-file-lines',['admin','librarian','assistant']],
                    ['Lost/Damaged Report','lost_damaged_report.php','fa-triangle-exclamation',['admin','librarian','assistant']],
                   ['Student Information','student_information.php','fa-user-graduate',['admin','librarian','assistant']],
                    
                     ['Lost/Damaged Report','student_report.php','fa-triangle-exclamation',['student','non_staff']],
                     ['E-Books','student_ebooks.php','fa-book-open-reader',['student','non_staff']],
                    ['E‑Books','ebooks.php','fa-book-open-reader',['admin','librarian','assistant']],
            
                  ['Request Clearance','request_clearance.php','fa-circle-check',['student','non_staff']],
                  ['Clearance','clearance.php','fa-circle-check',['admin','librarian','assistant']],

                    
                     
                   
                
                    ['Manage User','manage_user.php','fa-users',['admin','librarian','assistant']],
                    ['ChatBot','send_message_admin.php','fa-comment',['student','non_staff']],
                    ['Analytics','reports_analytics.php','fa-chart-line',['admin','librarian']],
                    ['Audit Logs','audit.php','fa-shield-halved',['admin','librarian','assistant']],
                    ['Profile','profile_details.php','fa-user',['admin','librarian','assistant','student','non_staff']],
                      
               
                ];
                
                // Determine the current request URI (including query) for accurate active highlighting.
                $curr = $_SERVER['REQUEST_URI'] ?? '';
                // Extract just the filename for comparison
                $current_file = basename(parse_url($curr, PHP_URL_PATH) ?? '');
                
                foreach ($items as [$label,$href,$icon,$roles]) {
                    if (!in_array($role, $roles, true)) continue;
                    
                    // Get the filename from href
                    $href_file = basename($href);
                    
                    // Mark active if current file matches href file
                    $active = ($current_file === $href_file) ? 'active' : '';
                    
                    // Get notification count for this module
                    $badge_count = 0;
                    $badge_html = '';
                    
                    // Map href files to notification count keys
                    switch ($href_file) {
                        case 'view_requested_books.php':
                            $badge_count = $notificationCounts['view_requested_books'];
                            break;
                        case 'issued_books.php':
                            $badge_count = $notificationCounts['issued_books'];
                            break;
                        case 'lost_damaged_report.php':
                            $badge_count = $notificationCounts['lost_damaged_report'];
                            break;
                        case 'clearance.php':
                            $badge_count = $notificationCounts['clearance'];
                            break;
                        case 'ebook_requests.php':
                            $badge_count = $notificationCounts['ebook_requests'];
                            break;
                        case 'send_message.php':
                            $badge_count = $notificationCounts['send_message'];
                            break;
                        case 'send_message_admin.php':
                            $badge_count = $notificationCounts['send_message_admin'] ?? 0;
                            break;
                    }
                    
                    if ($badge_count > 0) {
                        $badge_html = '<span class="notification-badge">' . $badge_count . '</span>';
                    }
                    
                    echo '<li class="' . $active . '">';
                    echo '<a class="menu-item ' . $active . '" href="' . htmlspecialchars($href) . '">';
                    echo '<i class="fa ' . $icon . '"></i>';
                    echo '<span>' . htmlspecialchars($label) . '</span>';
                    echo $badge_html;
                    echo '</a></li>';
                }
                ?>
            </ul>
            <div class="sidebar-footer">
                <div class="user-card">
                    <div class="user-avatar"><i class="fa fa-user"></i></div>
                    <div class="user-meta">
                        <div class="user-name"><?= htmlspecialchars($user['username']) ?></div>
                        <div class="user-role"><?= htmlspecialchars($user['role']) ?></div>
                    </div>
                    <button id="logoutBtn" class="user-logout" title="Logout"><i class="fa fa-right-from-bracket"></i></button>
                </div>
            </div>
            <?php endif; ?>
        </aside>
        <main class="main-content">
            <div class="module-header">
                <div class="page-line">
                    <h1 class="page-heading">Overview</h1>
                </div>
                <div class="header-right">
                    <!-- Notification bell.  When clicked it links to the notifications page.  The badge
                         displays the count of unread notifications and updates periodically via JavaScript. -->
                    <div class="notification-bell" style="position:relative; margin-right:16px;">
                        <a href="notifications.php" style="color:#374151; font-size:18px; position:relative; display:inline-block;">
                            <i class="fa fa-bell"></i>
                            <span id="notifBadge" style="position:absolute; top:-6px; right:-8px; background:#ef4444; color:#fff; font-size:10px; padding:2px 4px; border-radius:9999px; display:none;">0</span>
                        </a>
                    </div>
                    <!-- Global search now redirects to the book search page -->
                    <div class="global-search">
                        <i class="fa fa-search"></i>
                        <input
                            placeholder="Search..."
                            onkeydown="
                                if (event.key === 'Enter') {
                                    const raw = this.value.trim();
                                    if (!raw) return;
                                    const q = raw.toLowerCase();
                                    let target = '';
                                    // Route common module keywords directly to the appropriate page.  This
                                    // mapping allows users to navigate modules such as Profile, Request
                                    // Book, E‑Books and Books without typing the full URL.  Any unknown
                                    // search term will fall back to the online book search.
                                    if (q === 'profile' || q === 'profile details') {
                                        target = 'profile_details.php';
                                    } else if (q === 'request book' || q === 'book request' || q === 'request') {
                                        target = 'request_book.php';
                                    } else if (q === 'books' || q === 'book' || q === 'books catalogue' || q === 'catalogue') {
                                        target = 'books.php';
                                    } else if (q === 'e books' || q === 'ebooks' || q === 'e-books' || q === 'e book') {
                                        target = 'ebooks.php';
                                    } else if (q === 'dashboard' || q === 'home') {
                                        target = 'dashboard.php';
                                    } else if (q === 'my issued books' || q === 'issued books' || q === 'my books' || q === 'my borrowed books' || q === 'borrowed books') {
                                        target = 'my_borrowed_books.php';
                                    } else if (q === 'message admin' || q === 'contact admin' || q === 'send message to admin') {
                                        target = 'send_message_admin.php';
                                    } else {
                                        target = 'online_search.php?q=' + encodeURIComponent(raw);
                                    }
                                    window.location.href = target;
                                }
                            "
                        />
                    </div>
                    <div class="current-period"><i class="fa fa-calendar"></i> <?= date('F Y') ?></div>
                </div>
            </div>
            <!-- Initialize CSRF token for API calls -->
            <script>
              (async function(){
                try {
                  const r = await fetch('../api/auth.php');
                  const d = await r.json();
                  if (d && d.csrf) sessionStorage.setItem('csrf', d.csrf);
                } catch(e) {}
              })();
            </script>
            <!-- Poll for unread notifications every 30 seconds and update the badge. -->
            <script>
              async function refreshNotifications(){
                try {
                  const res = await fetch('../api/notifications.php?all=1');
                  const list = await res.json();
                  if (!Array.isArray(list)) return;
                  // Count unread notifications for the current user (is_read == 0)
                  const unread = list.filter(n => !n.is_read).length;
                  const badge = document.getElementById('notifBadge');
                  if (badge){
                    if (unread > 0){
                      badge.textContent = unread;
                      badge.style.display = 'inline-block';
                    } else {
                      badge.style.display = 'none';
                    }
                  }
                } catch(e){ /* ignore */ }
              }
              // Initial fetch and periodic refresh
              refreshNotifications();
              setInterval(refreshNotifications, 30000);
            </script>