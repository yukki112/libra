<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_login();
require_role(['admin', 'librarian']);

$pdo = DB::conn();
$user = current_user();

// Handle request approval/rejection
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['approve_request'])) {
        $request_id = intval($_POST['request_id']);
        $duration = intval($_POST['duration'] ?? 7);
        
        $stmt = $pdo->prepare('
            UPDATE ebook_requests 
            SET status = "approved", 
                approved_by = ?, 
                approved_at = NOW(),
                access_start_date = CURDATE(),
                access_expiry_date = DATE_ADD(CURDATE(), INTERVAL ? DAY)
            WHERE id = ?
        ');
        $stmt->execute([$user['id'], $duration, $request_id]);
        
        // Send notification to student
        $notifStmt = $pdo->prepare('
            INSERT INTO notifications (user_id, type, message, meta, created_at)
            SELECT u.id, "ebook_access_approved", 
                   CONCAT("Your access request for ebook has been approved. Access valid for ", ?, " days."),
                   ?, NOW()
            FROM ebook_requests er
            JOIN users u ON er.username = u.username
            WHERE er.id = ?
        ');
        $notifStmt->execute([$duration, json_encode(['request_id' => $request_id]), $request_id]);
        
        header('Location: admin_ebook_requests.php?action=approved');
        exit;
        
    } elseif (isset($_POST['reject_request'])) {
        $request_id = intval($_POST['request_id']);
        $reason = trim($_POST['rejection_reason'] ?? '');
        
        $stmt = $pdo->prepare('
            UPDATE ebook_requests 
            SET status = "rejected", 
                approved_by = ?, 
                approved_at = NOW(),
                rejection_reason = ?
            WHERE id = ?
        ');
        $stmt->execute([$user['id'], $reason ?: null, $request_id]);
        
        // Send notification to student
        $notifStmt = $pdo->prepare('
            INSERT INTO notifications (user_id, type, message, meta, created_at)
            SELECT u.id, "ebook_access_rejected", 
                   CONCAT("Your access request for ebook has been rejected.", IF(? IS NOT NULL, " Reason: ", ""), COALESCE(?, "")),
                   ?, NOW()
            FROM ebook_requests er
            JOIN users u ON er.username = u.username
            WHERE er.id = ?
        ');
        $notifStmt->execute([$reason, $reason, json_encode(['request_id' => $request_id, 'reason' => $reason]), $request_id]);
        
        header('Location: admin_ebook_requests.php?action=rejected');
        exit;
    }
}

// Get filter parameters
$status_filter = $_GET['status'] ?? 'pending';
$search = $_GET['search'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';

// Build query
$query = '
    SELECT er.*, 
           e.title as ebook_title, 
           e.access_type,
           e.access_duration_days,
           p.name as patron_name,
           p.library_id,
           u2.name as approver_name,
           DATEDIFF(er.access_expiry_date, CURDATE()) as days_remaining
    FROM ebook_requests er
    JOIN ebooks e ON er.ebook_id = e.id
    LEFT JOIN patrons p ON er.patron_id = p.id
    LEFT JOIN users u2 ON er.approved_by = u2.id
    WHERE 1=1
';
$params = [];

if ($status_filter && $status_filter !== 'all') {
    $query .= ' AND er.status = ?';
    $params[] = $status_filter;
}

if ($search) {
    $query .= ' AND (e.title LIKE ? OR p.name LIKE ? OR p.library_id LIKE ?)';
    $search_term = "%$search%";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
}

if ($date_from) {
    $query .= ' AND er.request_date >= ?';
    $params[] = $date_from . ' 00:00:00';
}

if ($date_to) {
    $query .= ' AND er.request_date <= ?';
    $params[] = $date_to . ' 23:59:59';
}

$query .= ' ORDER BY er.request_date DESC';

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get statistics
$statsStmt = $pdo->query('
    SELECT 
        COUNT(*) as total_requests,
        SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) as pending_requests,
        SUM(CASE WHEN status = "approved" THEN 1 ELSE 0 END) as approved_requests,
        SUM(CASE WHEN status = "rejected" THEN 1 ELSE 0 END) as rejected_requests,
        SUM(CASE WHEN status = "expired" THEN 1 ELSE 0 END) as expired_requests
    FROM ebook_requests
');
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);
?>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">eBook Access Requests</h2>
        
        <!-- Stats -->
        <div class="stats-row">
            <div class="stat-box">
                <div class="stat-number"><?php echo $stats['total_requests']; ?></div>
                <div class="stat-label">Total Requests</div>
            </div>
            <div class="stat-box warning">
                <div class="stat-number"><?php echo $stats['pending_requests']; ?></div>
                <div class="stat-label">Pending</div>
            </div>
            <div class="stat-box success">
                <div class="stat-number"><?php echo $stats['approved_requests']; ?></div>
                <div class="stat-label">Approved</div>
            </div>
            <div class="stat-box danger">
                <div class="stat-number"><?php echo $stats['rejected_requests']; ?></div>
                <div class="stat-label">Rejected</div>
            </div>
        </div>
        
        <!-- Filters -->
        <form method="GET" class="filter-form">
            <div class="filter-row">
                <div class="filter-group">
                    <select name="status" class="form-select" onchange="this.form.submit()">
                        <option value="all" <?php echo $status_filter == 'all' ? 'selected' : ''; ?>>All Status</option>
                        <option value="pending" <?php echo $status_filter == 'pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="approved" <?php echo $status_filter == 'approved' ? 'selected' : ''; ?>>Approved</option>
                        <option value="rejected" <?php echo $status_filter == 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                        <option value="expired" <?php echo $status_filter == 'expired' ? 'selected' : ''; ?>>Expired</option>
                    </select>
                </div>
                
                <div class="filter-group">
                    <input type="text" name="search" placeholder="Search by title, student name or ID..." 
                           class="form-control" value="<?php echo htmlspecialchars($search); ?>">
                </div>
                
                <div class="filter-group">
                    <input type="date" name="date_from" class="form-control" 
                           value="<?php echo htmlspecialchars($date_from); ?>" placeholder="From Date">
                </div>
                
                <div class="filter-group">
                    <input type="date" name="date_to" class="form-control" 
                           value="<?php echo htmlspecialchars($date_to); ?>" placeholder="To Date">
                </div>
                
                <div class="filter-actions">
                    <button type="submit" class="btn btn-primary">Filter</button>
                    <a href="admin_ebook_requests.php" class="btn btn-secondary">Reset</a>
                </div>
            </div>
        </form>
    </div>
    
    <!-- Requests Table -->
    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Request ID</th>
                    <th>eBook Title</th>
                    <th>Student</th>
                    <th>Request Date</th>
                    <th>Status</th>
                    <th>Access Period</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($requests)): ?>
                    <tr>
                        <td colspan="7" class="text-center">No access requests found</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($requests as $request): ?>
                        <tr>
                            <td>#<?php echo $request['id']; ?></td>
                            <td>
                                <strong><?php echo htmlspecialchars($request['ebook_title']); ?></strong><br>
                                <small class="text-muted">
                                    <?php echo $request['access_type'] == 'free' ? 'Free Access' : 'Restricted'; ?>
                                </small>
                            </td>
                            <td>
                                <div><?php echo htmlspecialchars($request['patron_name']); ?></div>
                                <small class="text-muted">ID: <?php echo htmlspecialchars($request['library_id']); ?></small>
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
                                    <?php if ($request['status'] == 'pending'): ?>
                                        <button type="button" class="btn-action btn-approve" 
                                                onclick="openApproveModal(<?php echo $request['id']; ?>, <?php echo $request['access_duration_days']; ?>)"
                                                title="Approve">
                                            ✓
                                        </button>
                                        <button type="button" class="btn-action btn-reject" 
                                                onclick="openRejectModal(<?php echo $request['id']; ?>)"
                                                title="Reject">
                                            ✗
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" class="btn-action btn-info" 
                                            onclick="viewRequestDetails(<?php echo $request['id']; ?>)"
                                            title="View Details">
                                        ℹ️
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Approve Modal -->
<div id="approveModal" class="modal">
    <div class="modal-content" style="max-width: 500px;">
        <div class="modal-header">
            <h3>Approve eBook Access</h3>
            <button type="button" class="modal-close" onclick="closeModal('approveModal')">&times;</button>
        </div>
        <div class="modal-body">
            <form id="approveForm" method="POST">
                <input type="hidden" name="request_id" id="approve_request_id">
                
                <div class="form-group">
                    <label class="form-label">Access Duration (Days)</label>
                    <input type="number" name="duration" id="access_duration" 
                           class="form-control" min="1" max="365" value="7" required>
                    <small class="form-hint">How many days the student can access this eBook</small>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Notes (Optional)</label>
                    <textarea name="notes" class="form-control" rows="3" 
                              placeholder="Any special instructions or notes..."></textarea>
                </div>
                
                <div class="form-actions">
                    <button type="submit" name="approve_request" class="btn btn-success">
                        ✓ Approve Access
                    </button>
                    <button type="button" class="btn btn-secondary" 
                            onclick="closeModal('approveModal')">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Reject Modal -->
<div id="rejectModal" class="modal">
    <div class="modal-content" style="max-width: 500px;">
        <div class="modal-header">
            <h3>Reject eBook Access Request</h3>
            <button type="button" class="modal-close" onclick="closeModal('rejectModal')">&times;</button>
        </div>
        <div class="modal-body">
            <form id="rejectForm" method="POST">
                <input type="hidden" name="request_id" id="reject_request_id">
                
                <div class="form-group">
                    <label class="form-label required">Reason for Rejection</label>
                    <textarea name="rejection_reason" class="form-control" rows="4" 
                              placeholder="Please provide a reason for rejecting this access request..." required></textarea>
                    <small class="form-hint">This reason will be shown to the student</small>
                </div>
                
                <div class="form-actions">
                    <button type="submit" name="reject_request" class="btn btn-danger">
                        ✗ Reject Request
                    </button>
                    <button type="button" class="btn btn-secondary" 
                            onclick="closeModal('rejectModal')">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>

<style>
.stats-row {
    display: flex;
    gap: 20px;
    margin: 20px 0;
    flex-wrap: wrap;
}

.stat-box {
    flex: 1;
    min-width: 150px;
    padding: 20px;
    background: #f9fafb;
    border-radius: 8px;
    text-align: center;
    border-left: 4px solid #3b82f6;
}

.stat-box.warning {
    border-left-color: #f59e0b;
    background: #fef3c7;
}

.stat-box.success {
    border-left-color: #10b981;
    background: #d1fae5;
}

.stat-box.danger {
    border-left-color: #ef4444;
    background: #fee2e2;
}

.stat-number {
    font-size: 2rem;
    font-weight: bold;
    color: #111827;
    margin-bottom: 4px;
}

.stat-label {
    font-size: 0.875rem;
    color: #6b7280;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.modal {
    display: none;
    position: fixed;
    z-index: 1000;
    left: 0;
    top: 0;
    width: 100%;
    height: 100%;
    background-color: rgba(0, 0, 0, 0.5);
    align-items: center;
    justify-content: center;
}

.modal-content {
    background: white;
    border-radius: 12px;
    box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1);
    animation: modalSlideIn 0.3s ease;
}

@keyframes modalSlideIn {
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
    padding: 20px;
    border-bottom: 1px solid #e5e7eb;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.modal-header h3 {
    margin: 0;
    color: #111827;
}

.modal-close {
    background: none;
    border: none;
    font-size: 24px;
    color: #6b7280;
    cursor: pointer;
    padding: 0;
    width: 32px;
    height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 6px;
    transition: all 0.2s;
}

.modal-close:hover {
    background: #f3f4f6;
    color: #111827;
}

.modal-body {
    padding: 20px;
}

.btn-approve {
    background: #10b981;
    color: white;
}

.btn-approve:hover {
    background: #059669;
}

.btn-reject {
    background: #ef4444;
    color: white;
}

.btn-reject:hover {
    background: #dc2626;
}

.btn-info {
    background: #3b82f6;
    color: white;
}

.btn-info:hover {
    background: #2563eb;
}
</style>

<script>
function openApproveModal(requestId, defaultDuration) {
    document.getElementById('approve_request_id').value = requestId;
    document.getElementById('access_duration').value = defaultDuration;
    document.getElementById('approveModal').style.display = 'flex';
}

function openRejectModal(requestId) {
    document.getElementById('reject_request_id').value = requestId;
    document.getElementById('rejectModal').style.display = 'flex';
}

function closeModal(modalId) {
    document.getElementById(modalId).style.display = 'none';
}

function viewRequestDetails(requestId) {
    // You can implement a detailed view or redirect
    window.location.href = `request_details.php?id=${requestId}`;
}

// Close modals when clicking outside
window.onclick = function(event) {
    if (event.target.classList.contains('modal')) {
        event.target.style.display = 'none';
    }
}
</script>