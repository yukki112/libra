<?php
// Admin page to manage token settings
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_login();
require_role('admin');

$pdo = DB::conn();

// Get current settings
$stmt = $pdo->prepare("SELECT * FROM token_settings");
$stmt->execute();
$settings = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Process form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_settings'])) {
    foreach ($_POST['settings'] as $key => $value) {
        $stmt = $pdo->prepare("
            INSERT INTO token_settings (`key`, `value`, `updated_at`) 
            VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = NOW()
        ");
        $stmt->execute([$key, $value]);
    }
    
    $success_msg = "Token settings updated successfully!";
}

include __DIR__ . '/_header.php';
?>

<h2>Token System Settings</h2>

<?php if (isset($success_msg)): ?>
    <div class="alert alert-success"><?= $success_msg ?></div>
<?php endif; ?>

<form method="POST">
    <div class="card">
        <h3>Token Configuration</h3>
        
        <div style="display:grid; gap:15px; max-width:600px;">
            <div>
                <label>Tokens per day:</label>
                <input type="number" name="settings[tokens_per_day]" 
                       value="<?= htmlspecialchars(get_setting($settings, 'tokens_per_day', '1')) ?>" 
                       min="1" max="10" required>
                <small>Number of tokens a student earns per day visiting the library</small>
            </div>
            
            <div>
                <label>Tokens for extension:</label>
                <input type="number" name="settings[tokens_for_extension]" 
                       value="<?= htmlspecialchars(get_setting($settings, 'tokens_for_extension', '15')) ?>" 
                       min="1" max="100" required>
                <small>Number of tokens required to extend a book for 7 days</small>
            </div>
            
            <div>
                <label>Extension days per token:</label>
                <input type="number" name="settings[extension_days_per_token]" 
                       value="<?= htmlspecialchars(get_setting($settings, 'extension_days_per_token', '7')) ?>" 
                       min="1" max="30" required>
                <small>Number of days extended when using tokens</small>
            </div>
            
            <div>
                <label>Max token extensions per book:</label>
                <input type="number" name="settings[max_token_extensions_per_book]" 
                       value="<?= htmlspecialchars(get_setting($settings, 'max_token_extensions_per_book', '1')) ?>" 
                       min="1" max="5" required>
                <small>Maximum number of times a book can be extended with tokens</small>
            </div>
            
            <div>
                <label>Welcome bonus tokens:</label>
                <input type="number" name="settings[welcome_bonus_tokens]" 
                       value="<?= htmlspecialchars(get_setting($settings, 'welcome_bonus_tokens', '10')) ?>" 
                       min="0" max="100">
                <small>Bonus tokens given when a student first uses the system (0 to disable)</small>
            </div>
        </div>
        
        <button type="submit" name="update_settings" class="btn" 
                style="margin-top:20px; background:#3b82f6; color:white;">
            Save Settings
        </button>
    </div>
</form>

<?php
function get_setting($settings, $key, $default) {
    foreach ($settings as $setting) {
        if ($setting['key'] === $key) {
            return $setting['value'];
        }
    }
    return $default;
}
include __DIR__ . '/_footer.php';