<?php
// Fees Module for Students - View and Pay All Fees
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_login();
$u = current_user();

// Restrict access to students and non-staff
if (!in_array($u['role'], ['student', 'non_staff'], true)) {
    header('Location: dashboard.php');
    exit;
}

$patron_id = $u['patron_id'] ?? 0;
$username = $u['username'] ?? '';
$user_id = $u['id'] ?? 0;
$library_id = $u['student_id'] ?? '';

$pdo = DB::conn();

// Get all pending fees for the student
$pending_fees = [];
try {
    $stmt = $pdo->prepare("
        SELECT 
            'late_fee' as fee_type,
            bl.id as borrow_id,
            bl.book_copy_id,
            bl.book_id,
            bl.late_fee as amount,
            bl.penalty_fee as additional_fee,
            bl.fee_paid,
            bl.due_date,
            bl.returned_at,
            b.title,
            b.author,
            bc.copy_number,
            NULL as receipt_number,
            'Late Return Fee' as fee_description,
            DATE_FORMAT(bl.due_date, '%M %d, %Y') as due_date_formatted,
            CASE 
                WHEN bl.late_fee > 0 AND bl.fee_paid = 0 THEN 'pending'
                WHEN bl.late_fee > 0 AND bl.fee_paid = 1 THEN 'paid'
                ELSE 'na'
            END as payment_status
        FROM borrow_logs bl
        JOIN books b ON bl.book_id = b.id
        LEFT JOIN book_copies bc ON bl.book_copy_id = bc.id
        WHERE bl.patron_id = ? 
        AND bl.late_fee > 0 
        AND bl.fee_paid = 0
        AND bl.status IN ('returned', 'overdue')
        
        UNION ALL
        
        SELECT 
            'damage_fee' as fee_type,
            bl.id as borrow_id,
            bl.book_copy_id,
            bl.book_id,
            bl.penalty_fee as amount,
            0 as additional_fee,
            bl.fee_paid,
            bl.due_date,
            bl.returned_at,
            b.title,
            b.author,
            bc.copy_number,
            r.receipt_number,
            CASE 
                WHEN bl.damage_types IS NOT NULL AND bl.damage_types != '[]' THEN 'Damage Fee'
                ELSE 'Penalty Fee'
            END as fee_description,
            DATE_FORMAT(bl.due_date, '%M %d, %Y') as due_date_formatted,
            CASE 
                WHEN bl.penalty_fee > 0 AND bl.fee_paid = 0 THEN 'pending'
                WHEN bl.penalty_fee > 0 AND bl.fee_paid = 1 THEN 'paid'
                ELSE 'na'
            END as payment_status
        FROM borrow_logs bl
        JOIN books b ON bl.book_id = b.id
        LEFT JOIN book_copies bc ON bl.book_copy_id = bc.id
        LEFT JOIN receipts r ON bl.id = r.borrow_log_id AND r.damage_fee > 0
        WHERE bl.patron_id = ? 
        AND bl.penalty_fee > 0 
        AND bl.fee_paid = 0
        
        UNION ALL
        
        SELECT 
            'lost_fee' as fee_type,
            bl.id as borrow_id,
            bl.book_copy_id,
            bl.book_id,
            bl.lost_fee as amount,
            0 as additional_fee,
            bl.fee_paid,
            bl.due_date,
            bl.returned_at,
            b.title,
            b.author,
            bc.copy_number,
            r.receipt_number,
            'Lost Book Fee' as fee_description,
            DATE_FORMAT(bl.due_date, '%M %d, %Y') as due_date_formatted,
            CASE 
                WHEN bl.lost_fee > 0 AND bl.fee_paid = 0 THEN 'pending'
                WHEN bl.lost_fee > 0 AND bl.fee_paid = 1 THEN 'paid'
                ELSE 'na'
            END as payment_status
        FROM borrow_logs bl
        JOIN books b ON bl.book_id = b.id
        LEFT JOIN book_copies bc ON bl.book_copy_id = bc.id
        LEFT JOIN receipts r ON bl.id = r.borrow_log_id
        WHERE bl.patron_id = ? 
        AND bl.lost_fee > 0 
        AND bl.fee_paid = 0
        
        UNION ALL
        
        SELECT 
            'damage_report' as fee_type,
            ldr.id as borrow_id,
            ldr.book_copy_id,
            ldr.book_id,
            ldr.fee_charged as amount,
            0 as additional_fee,
            CASE WHEN ldr.status = 'resolved' THEN 1 ELSE 0 END as fee_paid,
            NULL as due_date,
            NULL as returned_at,
            b.title,
            b.author,
            bc.copy_number,
            r.receipt_number,
            CONCAT(UCASE(ldr.report_type), ' Book Report Fee') as fee_description,
            DATE_FORMAT(ldr.report_date, '%M %d, %Y') as report_date_formatted,
            ldr.status as payment_status
        FROM lost_damaged_reports ldr
        LEFT JOIN books b ON ldr.book_id = b.id
        LEFT JOIN book_copies bc ON ldr.book_copy_id = bc.id
        LEFT JOIN receipts r ON r.receipt_number LIKE CONCAT('LDR%') AND r.patron_id = ldr.patron_id
        WHERE ldr.patron_id = ? 
        AND ldr.status IN ('pending', 'resolved')
        AND ldr.fee_charged > 0
        AND (r.id IS NULL OR r.status = 'pending')
        
        UNION ALL
        
        SELECT 
            'extension_fee' as fee_type,
            er.id as borrow_id,
            er.book_copy_id,
            bl.book_id,
            er.extension_fee as amount,
            0 as additional_fee,
            CASE WHEN er.status = 'approved' THEN 1 ELSE 0 END as fee_paid,
            NULL as due_date,
            NULL as returned_at,
            b.title,
            b.author,
            bc.copy_number,
            er.receipt_number,
            'Book Extension Fee' as fee_description,
            DATE_FORMAT(er.created_at, '%M %d, %Y') as created_date_formatted,
            er.status as payment_status
        FROM extension_requests er
        JOIN borrow_logs bl ON er.borrow_log_id = bl.id
        JOIN books b ON bl.book_id = b.id
        LEFT JOIN book_copies bc ON er.book_copy_id = bc.id
        WHERE er.patron_id = ? 
        AND er.status = 'approved'
        AND er.extension_fee > 0
        AND er.receipt_number IS NOT NULL
        
        ORDER BY due_date DESC, amount DESC
    ");
    $stmt->execute([$patron_id, $patron_id, $patron_id, $patron_id, $patron_id]);
    $pending_fees = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("Error fetching pending fees: " . $e->getMessage());
}

// Calculate totals
$total_pending_amount = 0;
$total_paid_amount = 0;
$pending_fee_count = 0;

foreach ($pending_fees as $fee) {
    if ($fee['payment_status'] === 'pending' || $fee['payment_status'] === 'approved') {
        $total_pending_amount += (float)$fee['amount'];
        $pending_fee_count++;
    } elseif ($fee['payment_status'] === 'paid' || $fee['payment_status'] === 'resolved') {
        $total_paid_amount += (float)$fee['amount'];
    }
}

// Get all paid receipts
$paid_receipts = [];
try {
    $stmt = $pdo->prepare("
        SELECT r.*,
               b.title, b.author, bc.copy_number,
               p.name as patron_name,
               DATE_FORMAT(r.created_at, '%M %d, %Y %h:%i %p') as receipt_date_formatted,
               DATE_FORMAT(r.payment_date, '%M %d, %Y %h:%i %p') as payment_date_formatted,
               CASE 
                   WHEN r.damage_fee > 0 THEN 'Damage/Lost Report'
                   WHEN r.extension_fee > 0 THEN 'Extension Fee'
                   WHEN r.late_fee > 0 THEN 'Late Return Fee'
                   ELSE 'Other Fee'
               END as receipt_type,
               GROUP_CONCAT(DISTINCT 
                   CASE 
                       WHEN r.damage_fee > 0 THEN CONCAT('Damage Fee: ₱', FORMAT(r.damage_fee, 2))
                       WHEN r.extension_fee > 0 THEN CONCAT('Extension Fee: ₱', FORMAT(r.extension_fee, 2))
                       WHEN r.late_fee > 0 THEN CONCAT('Late Fee: ₱', FORMAT(r.late_fee, 2))
                       ELSE ''
                   END SEPARATOR ' + ') as fee_breakdown
        FROM receipts r
        LEFT JOIN borrow_logs bl ON r.borrow_log_id = bl.id
        LEFT JOIN books b ON bl.book_id = b.id
        LEFT JOIN book_copies bc ON bl.book_copy_id = bc.id
        LEFT JOIN patrons p ON r.patron_id = p.id
        WHERE r.patron_id = ?
        AND r.status = 'paid'
        AND (r.total_amount > 0 OR r.damage_fee > 0 OR r.extension_fee > 0 OR r.late_fee > 0)
        GROUP BY r.id
        ORDER BY r.payment_date DESC, r.created_at DESC
    ");
    $stmt->execute([$patron_id]);
    $paid_receipts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("Error fetching paid receipts: " . $e->getMessage());
}

// Handle cash payment request
$success_msg = '';
$error_msg = '';
$payment_success = false;
$combined_receipt_path = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pay_cash'])) {
    try {
        $pdo->beginTransaction();
        
        // Get selected fee IDs
        $selected_fee_ids = isset($_POST['selected_fees']) ? $_POST['selected_fees'] : [];
        
        if (empty($selected_fee_ids)) {
            throw new Exception("Please select at least one fee to pay");
        }
        
        $total_amount = 0;
        $fee_details = [];
        $receipt_items = [];
        
        // Process each selected fee
        foreach ($selected_fee_ids as $fee_data) {
            list($fee_type, $fee_id) = explode('_', $fee_data);
            
            if ($fee_type === 'borrow') {
                // Update borrow log
                $update_borrow = $pdo->prepare("
                    UPDATE borrow_logs 
                    SET fee_paid = 1,
                        updated_at = NOW()
                    WHERE id = ? 
                    AND patron_id = ?
                    AND (late_fee > 0 OR penalty_fee > 0 OR lost_fee > 0)
                    AND fee_paid = 0
                ");
                $update_borrow->execute([$fee_id, $patron_id]);
                
                // Get fee details for receipt
                $fee_stmt = $pdo->prepare("
                    SELECT bl.*, b.title, b.author, bc.copy_number,
                           COALESCE(bl.late_fee, 0) as late_fee,
                           COALESCE(bl.penalty_fee, 0) as damage_fee,
                           COALESCE(bl.lost_fee, 0) as lost_fee
                    FROM borrow_logs bl
                    JOIN books b ON bl.book_id = b.id
                    LEFT JOIN book_copies bc ON bl.book_copy_id = bc.id
                    WHERE bl.id = ? AND bl.patron_id = ?
                ");
                $fee_stmt->execute([$fee_id, $patron_id]);
                $borrow_fee = $fee_stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($borrow_fee) {
                    $fee_total = $borrow_fee['late_fee'] + $borrow_fee['damage_fee'] + $borrow_fee['lost_fee'];
                    $total_amount += $fee_total;
                    
                    $receipt_items[] = [
                        'type' => 'borrow',
                        'id' => $fee_id,
                        'title' => $borrow_fee['title'],
                        'author' => $borrow_fee['author'],
                        'copy_number' => $borrow_fee['copy_number'],
                        'late_fee' => $borrow_fee['late_fee'],
                        'damage_fee' => $borrow_fee['damage_fee'],
                        'lost_fee' => $borrow_fee['lost_fee'],
                        'total' => $fee_total
                    ];
                }
                
            } elseif ($fee_type === 'report') {
                // Update lost/damage report
                $update_report = $pdo->prepare("
                    UPDATE lost_damaged_reports 
                    SET status = 'resolved',
                        updated_at = NOW()
                    WHERE id = ? 
                    AND patron_id = ?
                    AND status = 'pending'
                ");
                $update_report->execute([$fee_id, $patron_id]);
                
                // Get report details
                $report_stmt = $pdo->prepare("
                    SELECT ldr.*, b.title, b.author, bc.copy_number
                    FROM lost_damaged_reports ldr
                    LEFT JOIN books b ON ldr.book_id = b.id
                    LEFT JOIN book_copies bc ON ldr.book_copy_id = bc.id
                    WHERE ldr.id = ? AND ldr.patron_id = ?
                ");
                $report_stmt->execute([$fee_id, $patron_id]);
                $report_fee = $report_stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($report_fee) {
                    $total_amount += $report_fee['fee_charged'];
                    
                    $receipt_items[] = [
                        'type' => 'report',
                        'id' => $fee_id,
                        'title' => $report_fee['title'],
                        'author' => $report_fee['author'],
                        'copy_number' => $report_fee['copy_number'],
                        'report_type' => $report_fee['report_type'],
                        'severity' => $report_fee['severity'],
                        'fee_charged' => $report_fee['fee_charged'],
                        'total' => $report_fee['fee_charged']
                    ];
                }
                
            } elseif ($fee_type === 'extension') {
                // Get extension request details
                $ext_stmt = $pdo->prepare("
                    SELECT er.*, b.title, b.author, bc.copy_number
                    FROM extension_requests er
                    JOIN borrow_logs bl ON er.borrow_log_id = bl.id
                    JOIN books b ON bl.book_id = b.id
                    LEFT JOIN book_copies bc ON er.book_copy_id = bc.id
                    WHERE er.id = ? AND er.patron_id = ?
                ");
                $ext_stmt->execute([$fee_id, $patron_id]);
                $ext_fee = $ext_stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($ext_fee) {
                    $total_amount += $ext_fee['extension_fee'];
                    
                    $receipt_items[] = [
                        'type' => 'extension',
                        'id' => $fee_id,
                        'title' => $ext_fee['title'],
                        'author' => $ext_fee['author'],
                        'copy_number' => $ext_fee['copy_number'],
                        'extension_days' => $ext_fee['extension_days'],
                        'extension_fee' => $ext_fee['extension_fee'],
                        'total' => $ext_fee['extension_fee']
                    ];
                }
            }
        }
        
        if ($total_amount <= 0) {
            throw new Exception("No valid fees selected for payment");
        }
        
        // Generate combined receipt
        $receipt_number = 'CASH' . date('YmdHis') . rand(100, 999);
        $receipt_date = date('Y-m-d H:i:s');
        $pdf_filename = "cash_receipt_{$receipt_number}_" . date('Ymd_His') . ".pdf";
        $pdf_path = "../receipts/" . $pdf_filename;
        
        // Create receipt in database with 'pending' status for cash payment
        $receipt_stmt = $pdo->prepare("
            INSERT INTO receipts 
            (receipt_number, patron_id, total_amount, late_fee, damage_fee, extension_fee, 
             payment_date, status, pdf_path, payment_method, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, 'cash', NOW(), NOW())
        ");
        
        $late_fee_total = 0;
        $damage_fee_total = 0;
        $extension_fee_total = 0;
        
        foreach ($receipt_items as $item) {
            if ($item['type'] === 'borrow') {
                $late_fee_total += $item['late_fee'];
                $damage_fee_total += $item['damage_fee'];
                $damage_fee_total += $item['lost_fee']; // lost fee goes to damage_fee column
            } elseif ($item['type'] === 'report') {
                $damage_fee_total += $item['fee_charged'];
            } elseif ($item['type'] === 'extension') {
                $extension_fee_total += $item['extension_fee'];
            }
        }
        
        $receipt_stmt->execute([
            $receipt_number,
            $patron_id,
            $total_amount,
            $late_fee_total,
            $damage_fee_total,
            $extension_fee_total,
            $receipt_date,
            $pdf_path
        ]);
        
        $receipt_id = $pdo->lastInsertId();
        
        // Create audit log
        $audit_stmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details, created_at)
            VALUES (?, 'cash_payment_request', 'receipts', ?, ?, NOW())
        ");
        $audit_stmt->execute([
            $user_id,
            $receipt_id,
            json_encode([
                'receipt_number' => $receipt_number,
                'total_amount' => $total_amount,
                'fee_count' => count($selected_fee_ids),
                'fee_types' => array_unique(array_map(function($fee) {
                    return explode('_', $fee)[0];
                }, $selected_fee_ids)),
                'payment_method' => 'cash'
            ])
        ]);
        
        $pdo->commit();
        
        // Generate PDF receipt using FPDF
        require_once __DIR__ . '/../vendor/setasign/fpdf/fpdf.php';
        
        $pdf = new FPDF();
        $pdf->AddPage();
        $pdf->SetFont('Arial', 'B', 16);
        
        // Header
        $pdf->Cell(0, 10, 'LIBRARY PAYMENT RECEIPT', 0, 1, 'C');
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(0, 10, 'Cash Payment - Pending at Cashier', 0, 1, 'C');
        $pdf->Ln(10);
        
        // Receipt Info
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(50, 10, 'Receipt Number:', 0, 0);
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(0, 10, $receipt_number, 0, 1);
        
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(50, 10, 'Date:', 0, 0);
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(0, 10, date('F d, Y h:i A'), 0, 1);
        
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(50, 10, 'Patron Name:', 0, 0);
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(0, 10, htmlspecialchars($u['name']), 0, 1);
        
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(50, 10, 'Library ID:', 0, 0);
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(0, 10, $library_id, 0, 1);
        
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(50, 10, 'Payment Method:', 0, 0);
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(0, 10, 'Cash', 0, 1);
        
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(50, 10, 'Payment Status:', 0, 0);
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(0, 10, 'Pending - Present at Cashier', 0, 1);
        
        $pdf->Ln(10);
        
        // Items Table Header
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->SetFillColor(200, 200, 200);
        $pdf->Cell(80, 10, 'Description', 1, 0, 'C', true);
        $pdf->Cell(40, 10, 'Type', 1, 0, 'C', true);
        $pdf->Cell(40, 10, 'Amount', 1, 1, 'C', true);
        
        // Items
        $pdf->SetFont('Arial', '', 11);
        
        foreach ($receipt_items as $item) {
            $description = htmlspecialchars($item['title']);
            if ($item['copy_number']) {
                $description .= " ({$item['copy_number']})";
            }
            
            $type = '';
            $amount = '₱' . number_format($item['total'], 2);
            
            if ($item['type'] === 'borrow') {
                if ($item['late_fee'] > 0) $type = 'Late Fee';
                elseif ($item['damage_fee'] > 0) $type = 'Damage Fee';
                elseif ($item['lost_fee'] > 0) $type = 'Lost Book';
            } elseif ($item['type'] === 'report') {
                $type = ucfirst($item['report_type']) . ' Report';
            } elseif ($item['type'] === 'extension') {
                $type = 'Extension Fee';
            }
            
            $pdf->Cell(80, 10, $description, 1, 0);
            $pdf->Cell(40, 10, $type, 1, 0, 'C');
            $pdf->Cell(40, 10, $amount, 1, 1, 'R');
        }
        
        // Total
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(120, 10, 'TOTAL AMOUNT:', 1, 0, 'R', true);
        $pdf->Cell(40, 10, '₱' . number_format($total_amount, 2), 1, 1, 'R', true);
        
        $pdf->Ln(10);
        
        // Payment Summary
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(0, 10, 'Payment Summary:', 0, 1);
        $pdf->SetFont('Arial', '', 11);
        
        if ($late_fee_total > 0) {
            $pdf->Cell(0, 8, 'Late Fees: ₱' . number_format($late_fee_total, 2), 0, 1);
        }
        if ($damage_fee_total > 0) {
            $pdf->Cell(0, 8, 'Damage/Lost Fees: ₱' . number_format($damage_fee_total, 2), 0, 1);
        }
        if ($extension_fee_total > 0) {
            $pdf->Cell(0, 8, 'Extension Fees: ₱' . number_format($extension_fee_total, 2), 0, 1);
        }
        
        $pdf->Ln(15);
        
        // Important Notice for Cash Payment
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->SetTextColor(255, 0, 0);
        $pdf->Cell(0, 10, 'IMPORTANT NOTICE', 0, 1, 'C');
        $pdf->SetTextColor(0, 0, 0);
        
        $pdf->SetFont('Arial', '', 11);
        $pdf->MultiCell(0, 8, 'This receipt confirms your selected fees. Payment is NOT completed yet. Please take this receipt to the library cashier to complete your cash payment.', 0, 'L');
        
        $pdf->Ln(10);
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(0, 10, 'Payment Instructions:', 0, 1);
        $pdf->SetFont('Arial', '', 11);
        
        $instructions = [
            '1. Present this receipt to the library cashier',
            '2. Pay the exact amount in cash: ₱' . number_format($total_amount, 2),
            '3. The cashier will mark this receipt as paid',
            '4. Keep the stamped receipt for your records',
            '5. Receipt is valid for 7 days from date of issue'
        ];
        
        foreach ($instructions as $instruction) {
            $pdf->Cell(0, 8, $instruction, 0, 1);
        }
        
        $pdf->Ln(10);
        
        // Footer
        $pdf->SetFont('Arial', 'I', 10);
        $pdf->Cell(0, 10, 'Library Cashier Hours: Monday-Friday 9:00 AM - 5:00 PM', 0, 1, 'C');
        $pdf->Cell(0, 10, 'Library Management System', 0, 1, 'C');
        $pdf->Cell(0, 10, 'Generated on: ' . date('F d, Y h:i A'), 0, 1, 'C');
        
        // Save PDF
        if (!file_exists('../receipts')) {
            mkdir('../receipts', 0777, true);
        }
        $pdf->Output('F', $pdf_path);
        
        $combined_receipt_path = $pdf_path;
        $payment_success = true;
        $success_msg = "Receipt generated successfully! Total amount to pay: ₱" . number_format($total_amount, 2) . 
                      ". Receipt number: {$receipt_number}. Please take this receipt to the library cashier to complete your payment.";
        
    } catch (Exception $e) {
        $pdo->rollBack();
        $error_msg = "Payment request failed: " . $e->getMessage();
    }
}

// Handle individual receipt viewing
$receipt_to_view = null;
if (isset($_GET['view_receipt'])) {
    $receipt_number = $_GET['view_receipt'];
    
    try {
        $stmt = $pdo->prepare("
            SELECT r.*,
                   b.title, b.author, bc.copy_number,
                   p.name as patron_name,
                   DATE_FORMAT(r.created_at, '%M %d, %Y %h:%i %p') as receipt_date_formatted,
                   DATE_FORMAT(r.payment_date, '%M %d, %Y %h:%i %p') as payment_date_formatted,
                   CASE 
                       WHEN r.damage_fee > 0 THEN 'Damage/Lost Report'
                       WHEN r.extension_fee > 0 THEN 'Extension Fee'
                       WHEN r.late_fee > 0 THEN 'Late Return Fee'
                       ELSE 'Other Fee'
                   END as receipt_type
            FROM receipts r
            LEFT JOIN borrow_logs bl ON r.borrow_log_id = bl.id
            LEFT JOIN books b ON bl.book_id = b.id
            LEFT JOIN book_copies bc ON bl.book_copy_id = bc.id
            LEFT JOIN patrons p ON r.patron_id = p.id
            WHERE r.receipt_number = ? 
            AND r.patron_id = ?
            LIMIT 1
        ");
        $stmt->execute([$receipt_number, $patron_id]);
        $receipt_to_view = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error fetching receipt: " . $e->getMessage());
    }
}

include __DIR__ . '/_header.php';
?>

<div class="page-container">
    <div class="page-header">
        <div class="header-content">
            <div class="header-title-row">
                <div>
                    <h1 class="page-title">My Fees & Payments</h1>
                    <p class="page-subtitle">View and generate cash payment receipts for library fees</p>
                </div>
                <div class="header-stats">
                    <div class="stat-card">
                        <div class="stat-value"><?php echo $pending_fee_count; ?></div>
                        <div class="stat-label">Pending Fees</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value">₱<?php echo number_format($total_pending_amount, 2); ?></div>
                        <div class="stat-label">Total Due</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-value"><?php echo count($paid_receipts); ?></div>
                        <div class="stat-label">Paid Receipts</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="fees-container">
        <?php if ($success_msg): ?>
            <div class="alert alert-success">
                <div class="alert-icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                        <polyline points="22 4 12 14.01 9 11.01"></polyline>
                    </svg>
                </div>
                <div class="alert-content">
                    <strong>Success!</strong> <?php echo htmlspecialchars($success_msg); ?>
                    <?php if ($payment_success && $combined_receipt_path): ?>
                        <div class="mt-2">
                            <a href="<?php echo $combined_receipt_path; ?>" target="_blank" class="btn-view-receipt">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                    <polyline points="7 10 12 15 17 10"></polyline>
                                    <line x1="12" y1="15" x2="12" y2="3"></line>
                                </svg>
                                Download Cash Payment Receipt
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        
        <?php if ($error_msg): ?>
            <div class="alert alert-error">
                <div class="alert-icon">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="12" y1="8" x2="12" y2="12"></line>
                        <line x1="12" y1="16" x2="12.01" y2="16"></line>
                    </svg>
                </div>
                <div class="alert-content">
                    <strong>Error!</strong> <?php echo htmlspecialchars($error_msg); ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="grid-layout">
            <!-- Left Column: Pending Fees -->
            <div class="pending-fees-container card">
                <div class="form-header">
                    <h3>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                            <line x1="2" y1="10" x2="22" y2="10"></line>
                        </svg>
                        Pending Fees
                    </h3>
                    <p class="form-subtitle">Select fees to generate a cash payment receipt</p>
                </div>
                
                <form method="POST" id="payFeesForm">
                    <div class="fees-list">
                        <?php if (empty($pending_fees)): ?>
                            <div class="empty-state">
                                <div class="empty-icon">
                                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                                        <line x1="2" y1="10" x2="22" y2="10"></line>
                                    </svg>
                                </div>
                                <h4>No Pending Fees</h4>
                                <p>You don't have any pending fees at the moment.</p>
                            </div>
                        <?php else: ?>
                            <div class="table-container">
                                <table class="fees-table">
                                    <thead>
                                        <tr>
                                            <th style="width: 40px;">
                                                <input type="checkbox" id="selectAllFees" onchange="toggleAllFees()">
                                            </th>
                                            <th>Description</th>
                                            <th>Book Details</th>
                                            <th>Type</th>
                                            <th>Amount</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pending_fees as $fee): ?>
                                            <?php 
                                            $fee_id = '';
                                            $fee_type = '';
                                            
                                            if ($fee['fee_type'] === 'late_fee' || $fee['fee_type'] === 'damage_fee' || $fee['fee_type'] === 'lost_fee') {
                                                $fee_id = "borrow_{$fee['borrow_id']}";
                                                $fee_type = 'borrow';
                                            } elseif ($fee['fee_type'] === 'damage_report') {
                                                $fee_id = "report_{$fee['borrow_id']}";
                                                $fee_type = 'report';
                                            } elseif ($fee['fee_type'] === 'extension_fee') {
                                                $fee_id = "extension_{$fee['borrow_id']}";
                                                $fee_type = 'extension';
                                            }
                                            
                                            $is_selectable = in_array($fee['payment_status'], ['pending', 'approved']);
                                            ?>
                                            
                                            <tr class="fee-item <?php echo !$is_selectable ? 'fee-paid' : ''; ?>">
                                                <td>
                                                    <?php if ($is_selectable): ?>
                                                        <input type="checkbox" 
                                                               name="selected_fees[]" 
                                                               value="<?php echo $fee_id; ?>"
                                                               class="fee-checkbox"
                                                               data-amount="<?php echo $fee['amount']; ?>"
                                                               onchange="calculateTotal()">
                                                    <?php else: ?>
                                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <circle cx="12" cy="12" r="10"></circle>
                                                            <path d="M8 12l3 3 5-5"></path>
                                                        </svg>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div class="fee-description">
                                                        <strong><?php echo htmlspecialchars($fee['fee_description']); ?></strong>
                                                        <?php if ($fee['due_date_formatted']): ?>
                                                            <small>Due: <?php echo $fee['due_date_formatted']; ?></small>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="book-info-small">
                                                        <strong><?php echo htmlspecialchars($fee['title']); ?></strong>
                                                        <small><?php echo htmlspecialchars($fee['author']); ?></small>
                                                        <?php if ($fee['copy_number']): ?>
                                                            <small>Copy: <?php echo htmlspecialchars($fee['copy_number']); ?></small>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <span class="fee-type-badge">
                                                        <?php 
                                                        switch($fee['fee_type']) {
                                                            case 'late_fee': echo 'Late Fee'; break;
                                                            case 'damage_fee': echo 'Damage'; break;
                                                            case 'lost_fee': echo 'Lost Book'; break;
                                                            case 'damage_report': echo 'Report'; break;
                                                            case 'extension_fee': echo 'Extension'; break;
                                                            default: echo ucfirst($fee['fee_type']);
                                                        }
                                                        ?>
                                                    </span>
                                                </td>
                                                <td class="text-right">
                                                    <span class="fee-amount">₱<?php echo number_format($fee['amount'], 2); ?></span>
                                                    <?php if ($fee['additional_fee'] > 0): ?>
                                                        <small class="additional-fee">+₱<?php echo number_format($fee['additional_fee'], 2); ?></small>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <span class="payment-status <?php echo $fee['payment_status']; ?>">
                                                        <?php echo ucfirst($fee['payment_status']); ?>
                                                    </span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            
                            <div class="payment-summary">
                                <div class="summary-header">
                                    <h4>Payment Summary</h4>
                                </div>
                                <div class="summary-details">
                                    <div class="summary-row">
                                        <span>Selected Items:</span>
                                        <span id="selectedCount">0</span>
                                    </div>
                                    <div class="summary-row">
                                        <span>Subtotal:</span>
                                        <span id="subtotalAmount">₱0.00</span>
                                    </div>
                                    <div class="summary-row total">
                                        <strong>Total Amount:</strong>
                                        <strong id="totalAmount">₱0.00</strong>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <?php if (!empty($pending_fees)): ?>
                        <div class="form-actions">
                            <button type="button" class="btn-secondary" onclick="clearSelection()">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polyline points="1 4 1 10 7 10"></polyline>
                                    <path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"></path>
                                </svg>
                                Clear Selection
                            </button>
                            <button type="submit" name="pay_cash" class="btn-primary" id="payButton" disabled>
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                                    <line x1="2" y1="10" x2="22" y2="10"></line>
                                </svg>
                                Generate Cash Receipt
                            </button>
                        </div>
                    <?php endif; ?>
                </form>
            </div>

            <!-- Right Column: Receipts -->
            <div class="receipts-container card">
                <div class="tabs-container">
                    <div class="tabs-header">
                        <button class="tab-button active" onclick="openTab('receipts-tab')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                                <line x1="2" y1="10" x2="22" y2="10"></line>
                            </svg>
                            My Receipts
                        </button>
                        <button class="tab-button" onclick="openTab('view-receipt-tab')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                <polyline points="7 10 12 15 17 10"></polyline>
                                <line x1="12" y1="15" x2="12" y2="3"></line>
                            </svg>
                            View Receipt
                        </button>
                    </div>
                    
                    <!-- Receipts List Tab -->
                    <div id="receipts-tab" class="tab-content active">
                        <div class="list-header">
                            <h3>
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                                    <line x1="2" y1="10" x2="22" y2="10"></line>
                                </svg>
                                Payment History
                            </h3>
                            <p class="list-subtitle">All your payment receipts</p>
                        </div>
                        
                        <?php if (empty($paid_receipts)): ?>
                            <div class="empty-state">
                                <div class="empty-icon">
                                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                                        <line x1="2" y1="10" x2="22" y2="10"></line>
                                    </svg>
                                </div>
                                <h4>No Receipts Yet</h4>
                                <p>You haven't made any payments yet.</p>
                            </div>
                        <?php else: ?>
                            <div class="receipts-list">
                                <?php foreach ($paid_receipts as $receipt): ?>
                                    <div class="receipt-card">
                                        <div class="receipt-header">
                                            <div class="receipt-info">
                                                <span class="receipt-number">
                                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                        <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                                                        <line x1="2" y1="10" x2="22" y2="10"></line>
                                                    </svg>
                                                    <?php echo htmlspecialchars($receipt['receipt_number']); ?>
                                                </span>
                                                <span class="receipt-status paid">Paid</span>
                                            </div>
                                            <div class="receipt-date">
                                                <?php echo $receipt['payment_date_formatted']; ?>
                                            </div>
                                        </div>
                                        
                                        <div class="receipt-content">
                                            <div class="receipt-type-badge">
                                                <span><?php echo $receipt['receipt_type']; ?></span>
                                            </div>
                                            
                                            <?php if ($receipt['title']): ?>
                                                <div class="receipt-book">
                                                    <h5><?php echo htmlspecialchars($receipt['title']); ?></h5>
                                                    <?php if ($receipt['author']): ?>
                                                        <p class="receipt-author"><?php echo htmlspecialchars($receipt['author']); ?></p>
                                                    <?php endif; ?>
                                                    <?php if ($receipt['copy_number']): ?>
                                                        <p class="copy-info">Copy: <?php echo htmlspecialchars($receipt['copy_number']); ?></p>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                            
                                            <div class="receipt-details">
                                                <div class="detail-item">
                                                    <span class="detail-label">Total Amount:</span>
                                                    <span class="detail-value text-danger">₱<?php echo number_format($receipt['total_amount'], 2); ?></span>
                                                </div>
                                                
                                                <?php if ($receipt['fee_breakdown']): ?>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Breakdown:</span>
                                                        <span class="detail-value"><?php echo htmlspecialchars($receipt['fee_breakdown']); ?></span>
                                                    </div>
                                                <?php endif; ?>
                                                
                                                <?php if ($receipt['payment_date']): ?>
                                                    <div class="detail-item">
                                                        <span class="detail-label">Paid On:</span>
                                                        <span class="detail-value"><?php echo $receipt['payment_date_formatted']; ?></span>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                            
                                            <div class="receipt-actions">
                                                <?php if ($receipt['pdf_path']): ?>
                                                    <a href="<?php echo htmlspecialchars($receipt['pdf_path']); ?>" target="_blank" class="btn-view-receipt">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                                            <polyline points="7 10 12 15 17 10"></polyline>
                                                            <line x1="12" y1="15" x2="12" y2="3"></line>
                                                        </svg>
                                                        View Receipt
                                                    </a>
                                                    <button class="btn-download-receipt" onclick="downloadReceipt('<?php echo htmlspecialchars($receipt['pdf_path']); ?>', '<?php echo htmlspecialchars($receipt['receipt_number']); ?>')">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                                            <polyline points="7 10 12 15 17 10"></polyline>
                                                            <line x1="12" y1="15" x2="12" y2="3"></line>
                                                        </svg>
                                                        Download
                                                    </button>
                                                    <a href="fees.php?view_receipt=<?php echo urlencode($receipt['receipt_number']); ?>" class="btn-view-details">
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                            <circle cx="12" cy="12" r="10"></circle>
                                                            <line x1="12" y1="8" x2="12" y2="12"></line>
                                                            <line x1="12" y1="16" x2="12.01" y2="16"></line>
                                                        </svg>
                                                        Details
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- View Receipt Tab -->
                    <div id="view-receipt-tab" class="tab-content">
                        <div class="list-header">
                            <h3>
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                    <polyline points="7 10 12 15 17 10"></polyline>
                                    <line x1="12" y1="15" x2="12" y2="3"></line>
                                </svg>
                                Receipt Details
                            </h3>
                            <p class="list-subtitle">View detailed receipt information</p>
                        </div>
                        
                        <?php if ($receipt_to_view): ?>
                            <div class="receipt-display">
                                <div class="receipt-header-display">
                                    <h3>Library Payment Receipt</h3>
                                    <p class="receipt-number-display">#<?php echo htmlspecialchars($receipt_to_view['receipt_number']); ?></p>
                                </div>
                                
                                <div class="receipt-info-display">
                                    <div class="info-row">
                                        <span>Date:</span>
                                        <span><?php echo $receipt_to_view['receipt_date_formatted']; ?></span>
                                    </div>
                                    <div class="info-row">
                                        <span>Patron:</span>
                                        <span><?php echo htmlspecialchars($receipt_to_view['patron_name']); ?></span>
                                    </div>
                                    <?php if ($receipt_to_view['title']): ?>
                                    <div class="info-row">
                                        <span>Book:</span>
                                        <span><?php echo htmlspecialchars($receipt_to_view['title']); ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <div class="info-row">
                                        <span>Payment Method:</span>
                                        <span><?php echo $receipt_to_view['payment_method'] ?? 'Cash'; ?></span>
                                    </div>
                                    <div class="info-row">
                                        <span>Status:</span>
                                        <span class="<?php echo $receipt_to_view['status'] === 'paid' ? 'text-success' : 'text-warning'; ?>">
                                            <?php echo ucfirst($receipt_to_view['status']); ?>
                                        </span>
                                    </div>
                                </div>
                                
                                <div class="receipt-items-display">
                                    <?php if ($receipt_to_view['late_fee'] > 0): ?>
                                    <div class="receipt-item">
                                        <div class="item-name">Late Return Fee</div>
                                        <div class="item-amount">₱<?php echo number_format($receipt_to_view['late_fee'], 2); ?></div>
                                    </div>
                                    <?php endif; ?>
                                    
                                    <?php if ($receipt_to_view['damage_fee'] > 0): ?>
                                    <div class="receipt-item">
                                        <div class="item-name">Damage/Lost Fee</div>
                                        <div class="item-amount">₱<?php echo number_format($receipt_to_view['damage_fee'], 2); ?></div>
                                    </div>
                                    <?php endif; ?>
                                    
                                    <?php if ($receipt_to_view['extension_fee'] > 0): ?>
                                    <div class="receipt-item">
                                        <div class="item-name">Extension Fee</div>
                                        <div class="item-amount">₱<?php echo number_format($receipt_to_view['extension_fee'], 2); ?></div>
                                    </div>
                                    <?php endif; ?>
                                    
                                    <?php if ($receipt_to_view['other_fees'] > 0): ?>
                                    <div class="receipt-item">
                                        <div class="item-name">Other Fees</div>
                                        <div class="item-amount">₱<?php echo number_format($receipt_to_view['other_fees'], 2); ?></div>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="receipt-total-display">
                                    <div class="total-label">Total Amount:</div>
                                    <div class="total-amount">₱<?php echo number_format($receipt_to_view['total_amount'], 2); ?></div>
                                </div>
                                
                                <div class="receipt-footer-display">
                                    <?php if ($receipt_to_view['status'] === 'paid' && $receipt_to_view['payment_date']): ?>
                                        <p>Payment Status: <strong class="text-success">Paid</strong></p>
                                        <p class="receipt-note">Payment Date: <?php echo $receipt_to_view['payment_date_formatted']; ?></p>
                                    <?php elseif ($receipt_to_view['status'] === 'pending'): ?>
                                        <p>Payment Status: <strong class="text-warning">Pending</strong></p>
                                        <p class="receipt-note">Please take this receipt to the cashier to complete payment</p>
                                    <?php endif; ?>
                                    
                                    <?php if ($receipt_to_view['pdf_path']): ?>
                                        <div class="receipt-actions-display">
                                            <a href="<?php echo htmlspecialchars($receipt_to_view['pdf_path']); ?>" target="_blank" class="btn-view-receipt">
                                                View Original Receipt
                                            </a>
                                            <button class="btn-download-receipt" onclick="downloadReceipt('<?php echo htmlspecialchars($receipt_to_view['pdf_path']); ?>', '<?php echo htmlspecialchars($receipt_to_view['receipt_number']); ?>')">
                                                Download PDF
                                            </button>
                                            <button class="btn-print-receipt" onclick="printReceipt()">
                                                Print Receipt
                                            </button>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <div class="empty-icon">
                                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                                        <line x1="2" y1="10" x2="22" y2="10"></line>
                                    </svg>
                                </div>
                                <h4>No Receipt Selected</h4>
                                <p>Select a receipt from the list or enter a receipt number to view details.</p>
                                
                                <div class="search-receipt">
                                    <form method="GET" class="search-form">
                                        <input type="text" name="view_receipt" placeholder="Enter receipt number..." 
                                               class="form-input" value="<?php echo isset($_GET['view_receipt']) ? htmlspecialchars($_GET['view_receipt']) : ''; ?>">
                                        <button type="submit" class="btn-primary">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                                <circle cx="11" cy="11" r="8"></circle>
                                                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                                            </svg>
                                            Search
                                        </button>
                                    </form>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// Global variables
let totalAmount = 0;
let selectedCount = 0;

// Tab switching functionality
function openTab(tabName) {
    // Hide all tab contents
    const tabContents = document.querySelectorAll('.tab-content');
    tabContents.forEach(tab => {
        tab.classList.remove('active');
    });
    
    // Remove active class from all tab buttons
    const tabButtons = document.querySelectorAll('.tab-button');
    tabButtons.forEach(button => {
        button.classList.remove('active');
    });
    
    // Show the selected tab content
    document.getElementById(tabName).classList.add('active');
    
    // Activate the clicked tab button
    event.currentTarget.classList.add('active');
}

// Select/Deselect all fees
function toggleAllFees() {
    const selectAll = document.getElementById('selectAllFees');
    const checkboxes = document.querySelectorAll('.fee-checkbox');
    
    checkboxes.forEach(checkbox => {
        checkbox.checked = selectAll.checked;
    });
    
    calculateTotal();
}

// Calculate total amount
function calculateTotal() {
    const checkboxes = document.querySelectorAll('.fee-checkbox:checked');
    totalAmount = 0;
    selectedCount = checkboxes.length;
    
    checkboxes.forEach(checkbox => {
        totalAmount += parseFloat(checkbox.dataset.amount) || 0;
    });
    
    // Update display
    document.getElementById('selectedCount').textContent = selectedCount;
    document.getElementById('subtotalAmount').textContent = '₱' + totalAmount.toFixed(2);
    document.getElementById('totalAmount').textContent = '₱' + totalAmount.toFixed(2);
    
    // Enable/disable pay button
    const payButton = document.getElementById('payButton');
    payButton.disabled = selectedCount === 0;
}

// Clear selection
function clearSelection() {
    const checkboxes = document.querySelectorAll('.fee-checkbox');
    checkboxes.forEach(checkbox => {
        checkbox.checked = false;
    });
    
    document.getElementById('selectAllFees').checked = false;
    calculateTotal();
}

// Show payment confirmation modal
function showPaymentConfirmation() {
    if (selectedCount === 0) {
        alert('Please select at least one fee to generate a receipt.');
        return false;
    }
    
    return confirm(`Generate cash payment receipt for ₱${totalAmount.toFixed(2)}?\n\nNote: This will create a receipt for cash payment. You need to take this receipt to the library cashier to complete the payment.`);
}

// Download receipt
function downloadReceipt(pdfPath, receiptNumber) {
    // Create a temporary link element
    const link = document.createElement('a');
    link.href = pdfPath;
    link.download = `Receipt_${receiptNumber}.pdf`;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

// Print receipt
function printReceipt() {
    const receiptContent = document.querySelector('.receipt-display').innerHTML;
    const printWindow = window.open('', '_blank');
    printWindow.document.write(`
        <html>
            <head>
                <title>Print Receipt</title>
                <style>
                    body { font-family: Arial, sans-serif; margin: 20px; }
                    .receipt { border: 1px solid #000; padding: 20px; max-width: 500px; }
                    .receipt-header { text-align: center; margin-bottom: 20px; }
                    .receipt-number { font-weight: bold; font-size: 1.2em; color: #4f46e5; }
                    .info-row { display: flex; justify-content: space-between; margin-bottom: 5px; }
                    .receipt-items { border-top: 1px solid #000; border-bottom: 1px solid #000; margin: 20px 0; padding: 10px 0; }
                    .receipt-item { display: flex; justify-content: space-between; margin-bottom: 10px; }
                    .receipt-total { display: flex; justify-content: space-between; font-weight: bold; font-size: 1.2em; margin-top: 20px; padding-top: 15px; border-top: 2px solid #000; }
                    .receipt-footer { text-align: center; margin-top: 30px; font-size: 0.9em; color: #666; }
                    .text-success { color: #10b981; }
                    .text-warning { color: #f59e0b; }
                    @media print { 
                        button { display: none; } 
                        body { margin: 0; }
                        .receipt { border: none; padding: 10px; }
                    }
                </style>
            </head>
            <body>
                <div class="receipt">
                    ${receiptContent}
                </div>
                <br>
                <div style="text-align: center; margin-top: 20px;">
                    <button onclick="window.print()">Print Receipt</button>
                    <button onclick="window.close()">Close</button>
                </div>
            </body>
        </html>
    `);
    printWindow.document.close();
}

// Form submission handling
document.getElementById('payFeesForm').addEventListener('submit', function(e) {
    if (selectedCount === 0) {
        e.preventDefault();
        alert('Please select at least one fee to generate a receipt.');
        return;
    }
    
    // Show confirmation before submission
    if (!showPaymentConfirmation()) {
        e.preventDefault();
    }
});

// Initialize calculation
document.addEventListener('DOMContentLoaded', () => {
    calculateTotal();
    
    // If URL has view_receipt parameter, switch to view receipt tab
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.has('view_receipt')) {
        openTab('view-receipt-tab');
    }
});
</script>

<style>
/* Fees module specific styles */
.fees-container {
    padding: 0 20px;
}

.grid-layout {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 30px;
    margin-top: 20px;
}

@media (max-width: 1200px) {
    .grid-layout {
        grid-template-columns: 1fr;
    }
}

/* Pending Fees Container */
.pending-fees-container {
    padding: 0;
}

.fees-list {
    padding: 24px;
    max-height: 800px;
    overflow-y: auto;
}

.table-container {
    overflow-x: auto;
}

.fees-table {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 24px;
}

.fees-table th {
    background: var(--gray-50);
    padding: 12px 16px;
    text-align: left;
    font-weight: 600;
    color: var(--gray-700);
    border-bottom: 2px solid var(--gray-300);
    font-size: 0.875rem;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.fees-table td {
    padding: 16px;
    border-bottom: 1px solid var(--gray-200);
    vertical-align: middle;
}

.fees-table tr:hover {
    background: var(--gray-50);
}

.fees-table tr.fee-paid {
    background: var(--gray-50);
    opacity: 0.7;
}

.fees-table tr.fee-paid:hover {
    background: var(--gray-100);
}

.fee-description {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.fee-description strong {
    color: var(--gray-900);
    font-size: 0.95rem;
}

.fee-description small {
    color: var(--gray-500);
    font-size: 0.75rem;
}

.book-info-small {
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.book-info-small strong {
    color: var(--gray-900);
    font-size: 0.9rem;
    line-height: 1.3;
}

.book-info-small small {
    color: var(--gray-500);
    font-size: 0.75rem;
}

.fee-type-badge {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 12px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    background: var(--gray-200);
    color: var(--gray-700);
}

.text-right {
    text-align: right;
}

.fee-amount {
    font-weight: 600;
    color: var(--danger);
    font-size: 1rem;
    display: block;
}

.additional-fee {
    color: var(--gray-500);
    font-size: 0.75rem;
    display: block;
}

.payment-status {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 12px;
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.payment-status.pending {
    background: #fef3c7;
    color: #92400e;
}

.payment-status.approved {
    background: #dbeafe;
    color: #1e40af;
}

.payment-status.paid {
    background: #d1fae5;
    color: #065f46;
}

.payment-status.resolved {
    background: #d1fae5;
    color: #065f46;
}

/* Payment Summary */
.payment-summary {
    background: var(--gray-50);
    border-radius: var(--radius);
    border: 1px solid var(--gray-300);
    margin-top: 24px;
    overflow: hidden;
}

.summary-header {
    padding: 16px 24px;
    background: var(--gray-100);
    border-bottom: 1px solid var(--gray-300);
}

.summary-header h4 {
    margin: 0;
    color: var(--gray-800);
    font-size: 1.125rem;
}

.summary-details {
    padding: 24px;
}

.summary-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 12px;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--gray-200);
}

.summary-row:last-child {
    border-bottom: none;
    margin-bottom: 0;
    padding-bottom: 0;
}

.summary-row.total {
    font-size: 1.25rem;
    padding-top: 12px;
    border-top: 2px solid var(--gray-300);
    margin-top: 12px;
}

/* Receipt Display */
.receipt-display {
    background: white;
    border: 1px solid var(--gray-300);
    border-radius: var(--radius);
    padding: 32px;
    margin: 24px;
    box-shadow: var(--shadow-md);
}

.receipt-header-display {
    text-align: center;
    margin-bottom: 24px;
    padding-bottom: 24px;
    border-bottom: 2px solid var(--gray-300);
}

.receipt-header-display h3 {
    margin: 0 0 8px 0;
    color: var(--gray-900);
    font-size: 1.5rem;
}

.receipt-number-display {
    font-weight: bold;
    color: var(--primary);
    font-size: 1.1rem;
}

.receipt-info-display {
    margin-bottom: 24px;
}

.info-row {
    display: flex;
    justify-content: space-between;
    margin-bottom: 8px;
    font-size: 0.95rem;
}

.info-row span:first-child {
    color: var(--gray-600);
    font-weight: 500;
}

.info-row span:last-child {
    color: var(--gray-800);
}

.receipt-items-display {
    border-top: 1px solid var(--gray-300);
    border-bottom: 1px solid var(--gray-300);
    margin: 24px 0;
    padding: 20px 0;
}

.receipt-item {
    display: flex;
    justify-content: space-between;
    margin-bottom: 12px;
    font-size: 0.95rem;
}

.receipt-item:last-child {
    margin-bottom: 0;
}

.item-name {
    color: var(--gray-700);
}

.item-amount {
    color: var(--gray-800);
    font-weight: 500;
}

.receipt-total-display {
    display: flex;
    justify-content: space-between;
    font-weight: bold;
    font-size: 1.2rem;
    margin-top: 20px;
    padding-top: 20px;
    border-top: 2px solid var(--gray-300);
}

.total-label {
    color: var(--gray-800);
}

.total-amount {
    color: var(--primary);
}

.receipt-footer-display {
    text-align: center;
    margin-top: 32px;
    font-size: 0.9rem;
    color: var(--gray-600);
}

.receipt-note {
    font-style: italic;
    margin-top: 10px;
}

.receipt-actions-display {
    display: flex;
    justify-content: center;
    gap: 12px;
    margin-top: 24px;
    flex-wrap: wrap;
}

.btn-print-receipt {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 10px 20px;
    background: var(--gray-200);
    color: var(--gray-700);
    border: none;
    border-radius: var(--radius);
    font-weight: 500;
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
}

.btn-print-receipt:hover {
    background: var(--gray-300);
    transform: translateY(-1px);
}

/* Search Receipt */
.search-receipt {
    margin-top: 24px;
    padding: 20px;
    background: var(--gray-50);
    border-radius: var(--radius);
    border: 1px solid var(--gray-200);
}

.search-form {
    display: flex;
    gap: 12px;
}

.search-form .form-input {
    flex: 1;
}

/* Button styles for fees module */
.btn-view-receipt, .btn-download-receipt {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    font-size: 0.875rem;
    font-weight: 500;
    border-radius: var(--radius);
    cursor: pointer;
    transition: var(--transition);
    text-decoration: none;
    border: none;
}

.btn-view-receipt {
    background: var(--gray-200);
    color: var(--gray-700);
}

.btn-view-receipt:hover {
    background: var(--gray-300);
    transform: translateY(-1px);
}

.btn-download-receipt {
    background: var(--info);
    color: white;
}

.btn-download-receipt:hover {
    background: var(--primary-dark);
    transform: translateY(-1px);
}

.btn-view-details {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 16px;
    background: var(--gray-200);
    color: var(--gray-700);
    border-radius: var(--radius);
    font-size: 0.875rem;
    font-weight: 500;
    text-decoration: none;
    transition: var(--transition);
}

.btn-view-details:hover {
    background: var(--gray-300);
    transform: translateY(-1px);
}

/* Keep existing card styles from original code */
.card {
    background: white;
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    overflow: hidden;
}

.form-header {
    padding: 24px 32px;
    border-bottom: 1px solid var(--gray-200);
    background: linear-gradient(135deg, var(--gray-50), white);
}

.form-header h3 {
    margin: 0 0 8px 0;
    font-size: 1.5rem;
    color: var(--gray-900);
    display: flex;
    align-items: center;
    gap: 12px;
}

.form-subtitle {
    margin: 0;
    color: var(--gray-600);
    font-size: 0.95rem;
}

/* Form actions */
.form-actions {
    padding: 24px;
    border-top: 1px solid var(--gray-200);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.btn-primary, .btn-secondary {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 12px 24px;
    font-weight: 600;
    font-size: 1rem;
    border-radius: var(--radius);
    cursor: pointer;
    transition: var(--transition);
    border: none;
    font-family: inherit;
}

.btn-primary {
    background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    color: white;
}

.btn-primary:hover:not(:disabled) {
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

.btn-primary:disabled {
    opacity: 0.5;
    cursor: not-allowed;
    transform: none !important;
    box-shadow: none !important;
}

.btn-secondary {
    background: var(--gray-200);
    color: var(--gray-700);
}

.btn-secondary:hover {
    background: var(--gray-300);
    transform: translateY(-2px);
}

/* Tabs styles */
.tabs-container {
    padding: 0;
}

.tabs-header {
    display: flex;
    border-bottom: 1px solid var(--gray-200);
    background: var(--gray-50);
}

.tab-button {
    padding: 16px 24px;
    background: none;
    border: none;
    border-bottom: 3px solid transparent;
    font-size: 1rem;
    font-weight: 500;
    color: var(--gray-600);
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 8px;
    transition: var(--transition);
}

.tab-button:hover {
    color: var(--gray-800);
    background: var(--gray-100);
}

.tab-button.active {
    color: var(--primary);
    border-bottom-color: var(--primary);
    background: white;
}

.tab-content {
    display: none;
    padding: 0;
}

.tab-content.active {
    display: block;
}

/* Receipt card styles */
.receipts-list {
    padding: 24px;
    max-height: 800px;
    overflow-y: auto;
}

.receipt-card {
    background: white;
    border: 1px solid var(--gray-200);
    border-radius: var(--radius);
    margin-bottom: 16px;
    overflow: hidden;
    transition: var(--transition);
}

.receipt-card:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

.receipt-header {
    padding: 12px 16px;
    background: var(--gray-50);
    border-bottom: 1px solid var(--gray-200);
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.receipt-info {
    display: flex;
    gap: 12px;
    align-items: center;
}

.receipt-number {
    font-weight: 600;
    color: var(--gray-800);
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 0.95rem;
}

.receipt-status {
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 3px 8px;
    border-radius: 12px;
}

.receipt-status.paid {
    background: var(--success-light);
    color: var(--success-dark);
}

.receipt-date {
    font-size: 0.875rem;
    color: var(--gray-600);
}

.receipt-content {
    padding: 20px;
}

.receipt-type-badge {
    margin-bottom: 16px;
}

.receipt-type-badge span {
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 4px 10px;
    border-radius: 12px;
    background: var(--gray-200);
    color: var(--gray-700);
}

.receipt-book {
    margin-bottom: 16px;
    padding-bottom: 16px;
    border-bottom: 1px solid var(--gray-200);
}

.receipt-book h5 {
    margin: 0 0 4px 0;
    font-size: 1rem;
    color: var(--gray-900);
    line-height: 1.3;
}

.receipt-author {
    margin: 0 0 4px 0;
    color: var(--gray-600);
    font-size: 0.875rem;
}

.receipt-details {
    margin-bottom: 16px;
}

.detail-item {
    display: flex;
    justify-content: space-between;
    margin-bottom: 8px;
    align-items: center;
}

.detail-item:last-child {
    margin-bottom: 0;
}

.detail-label {
    font-size: 0.875rem;
    color: var(--gray-600);
}

.detail-value {
    font-size: 0.875rem;
    color: var(--gray-800);
    font-weight: 500;
}

.text-danger { color: var(--danger); }
.text-success { color: var(--success); }
.text-warning { color: var(--warning); }
.text-muted { color: var(--gray-500); }

.receipt-actions {
    display: flex;
    gap: 8px;
    align-items: center;
    justify-content: flex-start;
    padding-top: 16px;
    border-top: 1px solid var(--gray-200);
}

/* Empty state */
.empty-state {
    padding: 60px 40px;
    text-align: center;
    color: var(--gray-500);
}

.empty-state .empty-icon {
    margin-bottom: 20px;
}

.empty-state h4 {
    margin: 0 0 12px 0;
    color: var(--gray-700);
    font-size: 1.25rem;
}

.empty-state p {
    margin: 0;
    font-size: 0.95rem;
    max-width: 300px;
    margin-left: auto;
    margin-right: auto;
}

/* Responsive Design */
@media (max-width: 768px) {
    .grid-layout {
        gap: 20px;
    }
    
    .fees-list {
        padding: 20px;
    }
    
    .fees-table {
        font-size: 0.875rem;
    }
    
    .fees-table th,
    .fees-table td {
        padding: 12px 8px;
    }
    
    .receipt-display {
        padding: 20px;
        margin: 16px;
    }
    
    .receipt-actions-display {
        flex-direction: column;
        align-items: stretch;
    }
    
    .btn-view-receipt,
    .btn-download-receipt,
    .btn-print-receipt {
        width: 100%;
        justify-content: center;
        margin-bottom: 8px;
    }
    
    .search-form {
        flex-direction: column;
    }
}

@media (max-width: 480px) {
    .form-actions {
        flex-direction: column;
        gap: 12px;
    }
    
    .btn-primary, .btn-secondary {
        width: 100%;
        justify-content: center;
    }
}

/* Color variables from original code */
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
    --success-light: #d1fae5;
    --success-dark: #065f46;
    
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

/* Base page styles from original code */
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

/* Alert Styles */
.alert {
    padding: 16px 20px;
    border-radius: var(--radius);
    margin-bottom: 24px;
    display: flex;
    align-items: flex-start;
    gap: 12px;
    animation: slideIn 0.3s ease;
}

.alert-success {
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    color: #166534;
}

.alert-error {
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: #991b1b;
}

.alert-icon {
    flex-shrink: 0;
}

.alert-content {
    flex: 1;
}

.mt-2 {
    margin-top: 8px;
}

/* Animations */
@keyframes fadeIn {
    from { opacity: 0; }
    to { opacity: 1; }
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
</style>

<?php include __DIR__ . '/_footer.php'; ?>