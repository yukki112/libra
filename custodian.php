<?php

error_reporting(E_ALL);
ini_set('display_errors', 1);
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST');
header('Access-Control-Allow-Headers: Content-Type');



class CustodianAPI {
    private $conn;
    
    public function __construct($conn) {
        $this->conn = $conn;
    }

    public function getAllCustodianData() {
        try {
            $data = [
                'success' => true,
                'timestamp' => date('Y-m-d H:i:s'),
                'data_retrieved' => 'All custodian inventory and asset data',
                'sections' => []
            ];
            
       
            $data['sections']['quick_overview'] = $this->getQuickOverview();
            
     
            $data['sections']['damaged_books'] = $this->getDamagedBooks();
            

            $data['sections']['lost_books'] = $this->getLostBooks();
            

            $data['sections']['inventory_status'] = $this->getInventoryStatus();
            
            // SECTION 5: ASSET REGISTRY (Book Copies with Details)
            $data['sections']['asset_registry'] = $this->getAssetRegistry();
            
            // SECTION 6: RECENT LOSSES/DAMAGES (Last 30 days)
            $data['sections']['recent_incidents'] = $this->getRecentIncidents();
            
            // SECTION 7: CATEGORY SUMMARY
            $data['sections']['category_summary'] = $this->getCategorySummary();
            
            // SECTION 8: FINANCIAL IMPACT
            $data['sections']['financial_impact'] = $this->getFinancialImpact();
            
            return json_encode($data, JSON_PRETTY_PRINT);
            
        } catch (Exception $e) {
            return json_encode([
                'success' => false,
                'error' => $e->getMessage(),
                'timestamp' => date('Y-m-d H:i:s')
            ], JSON_PRETTY_PRINT);
        }
    }
    
    // 1. QUICK OVERVIEW - Most important stats at a glance
    private function getQuickOverview() {
        $overview = [];
        
        // Total physical copies
        $query = "SELECT COUNT(*) as total FROM book_copies WHERE is_active = 1";
        $result = $this->conn->query($query);
        $overview['total_physical_copies'] = (int)$result->fetch_assoc()['total'];
        
        // Available copies
        $query = "SELECT COUNT(*) as total FROM book_copies WHERE status = 'available' AND is_active = 1";
        $result = $this->conn->query($query);
        $overview['available_copies'] = (int)$result->fetch_assoc()['total'];
        
        // Damaged copies (CRITICAL FOR CUSTODIAN)
        $query = "SELECT COUNT(*) as total FROM book_copies WHERE status = 'damaged' AND is_active = 1";
        $result = $this->conn->query($query);
        $overview['damaged_copies'] = (int)$result->fetch_assoc()['total'];
        
        // Lost copies (CRITICAL FOR CUSTODIAN)
        $query = "SELECT COUNT(*) as total FROM book_copies WHERE status = 'lost' AND is_active = 1";
        $result = $this->conn->query($query);
        $overview['lost_copies'] = (int)$result->fetch_assoc()['total'];
        
        // Borrowed copies
        $query = "SELECT COUNT(*) as total FROM book_copies WHERE status = 'borrowed' AND is_active = 1";
        $result = $this->conn->query($query);
        $overview['borrowed_copies'] = (int)$result->fetch_assoc()['total'];
        
        // Reserved copies
        $query = "SELECT COUNT(*) as total FROM book_copies WHERE status = 'reserved' AND is_active = 1";
        $result = $this->conn->query($query);
        $overview['reserved_copies'] = (int)$result->fetch_assoc()['total'];
        
        // Unique book titles
        $query = "SELECT COUNT(DISTINCT id) as total FROM books WHERE is_active = 1";
        $result = $this->conn->query($query);
        $overview['unique_book_titles'] = (int)$result->fetch_assoc()['total'];
        
        return $overview;
    }
    
    // 2. DETAILED DAMAGED BOOKS LIST
    private function getDamagedBooks() {
        $damaged = [];
        
        // Get all damaged books with details
        $query = "SELECT 
                    bc.id as copy_id,
                    bc.copy_number,
                    bc.barcode,
                    bc.book_condition,
                    bc.current_section,
                    bc.current_shelf,
                    bc.current_row,
                    bc.current_slot,
                    bc.acquisition_date,
                    b.id as book_id,
                    b.title,
                    b.author,
                    b.isbn,
                    b.price,
                    b.category,
                    (
                        SELECT ldr.fee_charged 
                        FROM lost_damaged_reports ldr 
                        WHERE ldr.book_copy_id = bc.id 
                        AND ldr.report_type = 'damaged'
                        ORDER BY ldr.report_date DESC 
                        LIMIT 1
                    ) as last_damage_fee
                  FROM book_copies bc
                  JOIN books b ON bc.book_id = b.id
                  WHERE bc.status = 'damaged' 
                    AND bc.is_active = 1
                  ORDER BY b.title, bc.copy_number";
        
        $result = $this->conn->query($query);
        $damaged['list'] = [];
        
        while ($row = $result->fetch_assoc()) {
            $damaged['list'][] = [
                'copy_id' => (int)$row['copy_id'],
                'copy_number' => $row['copy_number'],
                'barcode' => $row['barcode'],
                'book_title' => $row['title'],
                'author' => $row['author'],
                'isbn' => $row['isbn'],
                'condition' => $row['book_condition'],
                'location' => $row['current_section'] . 
                             '-Shelf' . $row['current_shelf'] . 
                             '-Row' . $row['current_row'] . 
                             '-Slot' . $row['current_slot'],
                'category' => $row['category'],
                'price' => number_format($row['price'], 2),
                'last_damage_fee' => $row['last_damage_fee'] ? number_format($row['last_damage_fee'], 2) : '0.00',
                'acquisition_date' => $row['acquisition_date']
            ];
        }
        
        // Summary counts
        $damaged['summary'] = [
            'total_damaged_books' => count($damaged['list']),
            'total_estimated_value' => array_sum(array_column($damaged['list'], 'price'))
        ];
        
        return $damaged;
    }
    
    // 3. DETAILED LOST BOOKS LIST
    private function getLostBooks() {
        $lost = [];
        
        // Get all lost books with details
        $query = "SELECT 
                    bc.id as copy_id,
                    bc.copy_number,
                    bc.barcode,
                    bc.acquisition_date,
                    b.id as book_id,
                    b.title,
                    b.author,
                    b.isbn,
                    b.price,
                    b.category,
                    (
                        SELECT ldr.fee_charged 
                        FROM lost_damaged_reports ldr 
                        WHERE ldr.book_copy_id = bc.id 
                        AND ldr.report_type = 'lost'
                        ORDER BY ldr.report_date DESC 
                        LIMIT 1
                    ) as replacement_fee_paid,
                    (
                        SELECT p.name 
                        FROM lost_damaged_reports ldr 
                        JOIN patrons p ON ldr.patron_id = p.id
                        WHERE ldr.book_copy_id = bc.id 
                        AND ldr.report_type = 'lost'
                        ORDER BY ldr.report_date DESC 
                        LIMIT 1
                    ) as reported_by_patron,
                    (
                        SELECT ldr.report_date 
                        FROM lost_damaged_reports ldr 
                        WHERE ldr.book_copy_id = bc.id 
                        AND ldr.report_type = 'lost'
                        ORDER BY ldr.report_date DESC 
                        LIMIT 1
                    ) as date_reported
                  FROM book_copies bc
                  JOIN books b ON bc.book_id = b.id
                  WHERE bc.status = 'lost' 
                    AND bc.is_active = 1
                  ORDER BY b.title, bc.copy_number";
        
        $result = $this->conn->query($query);
        $lost['list'] = [];
        
        while ($row = $result->fetch_assoc()) {
            $lost['list'][] = [
                'copy_id' => (int)$row['copy_id'],
                'copy_number' => $row['copy_number'],
                'barcode' => $row['barcode'],
                'book_title' => $row['title'],
                'author' => $row['author'],
                'isbn' => $row['isbn'],
                'category' => $row['category'],
                'price' => number_format($row['price'], 2),
                'replacement_fee_paid' => $row['replacement_fee_paid'] ? number_format($row['replacement_fee_paid'], 2) : '0.00',
                'reported_by' => $row['reported_by_patron'] ? $row['reported_by_patron'] : 'Unknown',
                'date_reported' => $row['date_reported'],
                'acquisition_date' => $row['acquisition_date']
            ];
        }
        
        // Summary counts
        $lost['summary'] = [
            'total_lost_books' => count($lost['list']),
            'total_replacement_value' => array_sum(array_column($lost['list'], 'price')),
            'total_fees_collected' => array_sum(array_column($lost['list'], 'replacement_fee_paid'))
        ];
        
        return $lost;
    }
    
    // 4. INVENTORY STATUS BREAKDOWN
    private function getInventoryStatus() {
        $status = [];
        
        $query = "SELECT 
                    status,
                    COUNT(*) as count,
                    ROUND((COUNT(*) * 100.0 / (SELECT COUNT(*) FROM book_copies WHERE is_active = 1)), 1) as percentage
                  FROM book_copies 
                  WHERE is_active = 1
                  GROUP BY status
                  ORDER BY count DESC";
        
        $result = $this->conn->query($query);
        $status['breakdown'] = [];
        
        while ($row = $result->fetch_assoc()) {
            $status['breakdown'][] = [
                'status' => ucfirst($row['status']),
                'count' => (int)$row['count'],
                'percentage' => (float)$row['percentage']
            ];
        }
        
        return $status;
    }
    
    // 5. ASSET REGISTRY - All book copies with full details
    private function getAssetRegistry() {
        $assets = [];
        
        // Get first 50 assets for quick view (can be paginated later)
        $query = "SELECT 
                    bc.id as asset_id,
                    bc.copy_number as asset_number,
                    bc.barcode,
                    bc.status,
                    bc.book_condition,
                    bc.current_section,
                    bc.current_shelf,
                    bc.current_row,
                    bc.current_slot,
                    bc.acquisition_date,
                    b.title,
                    b.author,
                    b.isbn,
                    b.price,
                    b.category,
                    c.section_code
                  FROM book_copies bc
                  JOIN books b ON bc.book_id = b.id
                  LEFT JOIN categories c ON b.category_id = c.id
                  WHERE bc.is_active = 1
                  ORDER BY bc.id DESC
                  LIMIT 50";
        
        $result = $this->conn->query($query);
        $assets['recent_assets'] = [];
        
        while ($row = $result->fetch_assoc()) {
            $assets['recent_assets'][] = [
                'asset_id' => (int)$row['asset_id'],
                'asset_number' => $row['asset_number'],
                'barcode' => $row['barcode'],
                'status' => $row['status'],
                'condition' => $row['book_condition'],
                'location' => $row['current_section'] . 
                             '-S' . $row['current_shelf'] . 
                             '-R' . $row['current_row'] . 
                             '-P' . $row['current_slot'],
                'book_title' => $row['title'],
                'author' => $row['author'],
                'category' => $row['category'],
                'section' => $row['section_code'],
                'acquisition_date' => $row['acquisition_date'],
                'value' => number_format($row['price'], 2)
            ];
        }
        
        $assets['total_assets'] = count($assets['recent_assets']) . ' (showing most recent 50)';
        
        return $assets;
    }
    
    // 6. RECENT INCIDENTS (Last 30 days)
    private function getRecentIncidents() {
        $incidents = [];
        
        $query = "SELECT 
                    ldr.id as report_id,
                    ldr.report_type,
                    ldr.severity,
                    ldr.report_date,
                    ldr.fee_charged,
                    bc.copy_number,
                    b.title,
                    b.author,
                    p.name as patron_name,
                    p.library_id
                  FROM lost_damaged_reports ldr
                  JOIN book_copies bc ON ldr.book_copy_id = bc.id
                  JOIN books b ON ldr.book_id = b.id
                  JOIN patrons p ON ldr.patron_id = p.id
                  WHERE ldr.report_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                  ORDER BY ldr.report_date DESC
                  LIMIT 20";
        
        $result = $this->conn->query($query);
        $incidents['list'] = [];
        
        while ($row = $result->fetch_assoc()) {
            $incidents['list'][] = [
                'report_id' => (int)$row['report_id'],
                'type' => ucfirst($row['report_type']),
                'severity' => $row['severity'],
                'date' => $row['report_date'],
                'fee' => number_format($row['fee_charged'], 2),
                'copy_number' => $row['copy_number'],
                'book_title' => $row['title'],
                'author' => $row['author'],
                'patron' => $row['patron_name'],
                'library_id' => $row['library_id']
            ];
        }
        
        return $incidents;
    }
    
    // 7. CATEGORY SUMMARY
    private function getCategorySummary() {
        $categories = [];
        
        $query = "SELECT 
                    c.name as category,
                    c.section_code,
                    COUNT(DISTINCT b.id) as book_count,
                    COUNT(bc.id) as copy_count,
                    SUM(CASE WHEN bc.status = 'available' THEN 1 ELSE 0 END) as available,
                    SUM(CASE WHEN bc.status = 'damaged' THEN 1 ELSE 0 END) as damaged,
                    SUM(CASE WHEN bc.status = 'lost' THEN 1 ELSE 0 END) as lost,
                    COALESCE(SUM(b.price), 0) as total_value
                  FROM categories c
                  LEFT JOIN books b ON c.id = b.category_id AND b.is_active = 1
                  LEFT JOIN book_copies bc ON b.id = bc.book_id AND bc.is_active = 1
                  WHERE c.is_active = 1
                  GROUP BY c.id, c.name, c.section_code
                  ORDER BY c.name";
        
        $result = $this->conn->query($query);
        $categories['list'] = [];
        
        while ($row = $result->fetch_assoc()) {
            $categories['list'][] = [
                'category' => $row['category'],
                'section' => $row['section_code'],
                'unique_books' => (int)$row['book_count'],
                'total_copies' => (int)$row['copy_count'],
                'available_copies' => (int)$row['available'],
                'damaged_copies' => (int)$row['damaged'],
                'lost_copies' => (int)$row['lost'],
                'total_value' => number_format($row['total_value'], 2)
            ];
        }
        
        return $categories;
    }
    
    // 8. FINANCIAL IMPACT
    private function getFinancialImpact() {
        $financial = [];
        
        // Total value of inventory
        $query = "SELECT 
                    COALESCE(SUM(b.price), 0) as total_inventory_value
                  FROM book_copies bc
                  JOIN books b ON bc.book_id = b.id
                  WHERE bc.is_active = 1 AND b.is_active = 1";
        $result = $this->conn->query($query);
        $financial['total_inventory_value'] = number_format($result->fetch_assoc()['total_inventory_value'], 2);
        
        // Value of damaged inventory
        $query = "SELECT 
                    COALESCE(SUM(b.price), 0) as value
                  FROM book_copies bc
                  JOIN books b ON bc.book_id = b.id
                  WHERE bc.status = 'damaged' AND bc.is_active = 1 AND b.is_active = 1";
        $result = $this->conn->query($query);
        $financial['damaged_inventory_value'] = number_format($result->fetch_assoc()['value'], 2);
        
        // Value of lost inventory
        $query = "SELECT 
                    COALESCE(SUM(b.price), 0) as value
                  FROM book_copies bc
                  JOIN books b ON bc.book_id = b.id
                  WHERE bc.status = 'lost' AND bc.is_active = 1 AND b.is_active = 1";
        $result = $this->conn->query($query);
        $financial['lost_inventory_value'] = number_format($result->fetch_assoc()['value'], 2);
        
        // Total fees collected from damages/losses
        $query = "SELECT 
                    COALESCE(SUM(fee_charged), 0) as total_fees
                  FROM lost_damaged_reports 
                  WHERE status = 'resolved'";
        $result = $this->conn->query($query);
        $financial['total_fees_collected'] = number_format($result->fetch_assoc()['total_fees'], 2);
        
        // Summary
        $financial['summary'] = [
            'net_loss' => number_format(
                floatval(str_replace(',', '', $financial['damaged_inventory_value'])) + 
                floatval(str_replace(',', '', $financial['lost_inventory_value'])) - 
                floatval(str_replace(',', '', $financial['total_fees_collected'])), 
                2
            ),
            'recovery_rate' => floatval(str_replace(',', '', $financial['total_fees_collected'])) > 0 ? 
                round(
                    (floatval(str_replace(',', '', $financial['total_fees_collected'])) / 
                    (floatval(str_replace(',', '', $financial['damaged_inventory_value'])) + 
                     floatval(str_replace(',', '', $financial['lost_inventory_value'])))) * 100, 
                    2
                ) . '%' : '0%'
        ];
        
        return $financial;
    }
}

// INSTANTLY RETURN DATA - NO PARAMETERS NEEDED!
try {
    // Create API instance
    $api = new CustodianAPI($conn);
    
    // Get and output all custodian data
    echo $api->getAllCustodianData();
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => 'API Error: ' . $e->getMessage(),
        'timestamp' => date('Y-m-d H:i:s')
    ], JSON_PRETTY_PRINT);
}

// Close connection
$conn->close();
?>