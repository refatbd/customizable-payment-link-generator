<?php
define('pp_allowed_access', true);
define('pp_skip_model_dispatch', true);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Cache-Control: no-store, no-cache, must-revalidate');

// Load PipraPay environment
$pp_root = dirname(__DIR__, 4);
if (file_exists($pp_root . "/pp-config.php")) {
    if (file_exists($pp_root . '/maintenance.lock')) {
        die('System is under maintenance. Please try again later.');
    }
    require_once $pp_root . "/pp-config.php";
    if (file_exists($pp_root . '/pp-include/pp-controller.php')) {
        include_once $pp_root . "/pp-include/pp-controller.php";
    }
} else {
    exit('Configuration file not found.');
}
// Include the plugin's functions file
require_once __DIR__ . '/functions.php';

// Get transaction details
$raw_pp_id = $_GET['pp_id'] ?? null;
$raw_token = $_GET['t'] ?? '';
$pp_id = (is_string($raw_pp_id) && preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $raw_pp_id)) ? $raw_pp_id : null;
$token_valid = ($pp_id !== null) && cplg_verify_view_token($pp_id, $raw_token);
$transaction_details = null;
$settings = null;
$link_id = null;

if ($pp_id) {
    $transaction = pp_get_transation($pp_id);
    if (isset($transaction['response'][0])) {
        $t = $transaction['response'][0];
        
        $metadata = isset($t['transaction_metadata']) ? json_decode($t['transaction_metadata'], true) : [];
        if (!is_array($metadata)) $metadata = [];
        $link_id = $metadata['cplg_link_id'] ?? null;

        if ($token_valid) {
            $transaction_details = [
                'amount' => htmlspecialchars((string)$t['transaction_amount'], ENT_QUOTES, 'UTF-8'),
                'currency' => htmlspecialchars((string)$t['transaction_currency'], ENT_QUOTES, 'UTF-8'),
                'customer_name' => htmlspecialchars((string)$t['c_name'], ENT_QUOTES, 'UTF-8'),
                'payment_method' => htmlspecialchars((string)(!empty($t['payment_method']) && $t['payment_method'] !== '--' ? $t['payment_method'] : ($metadata['payment_method'] ?? 'N/A')), ENT_QUOTES, 'UTF-8'),
                'sender_number' => htmlspecialchars((string)(!empty($t['payment_sender_number']) && $t['payment_sender_number'] !== '--' ? $t['payment_sender_number'] : ($metadata['sender_number'] ?? $metadata['phone'] ?? 'N/A')), ENT_QUOTES, 'UTF-8'),
                'date' => htmlspecialchars(!empty($t['created_at']) ? date("d M Y, h:i A", strtotime($t['created_at'])) : 'N/A', ENT_QUOTES, 'UTF-8'),
                'payment_id' => htmlspecialchars((string)($t['pp_id'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'),
                'gateway_trx_id' => htmlspecialchars((string)($t['payment_verify_id'] ?? 'N/A'), ENT_QUOTES, 'UTF-8')
            ];
        }
    }
}


if ($link_id) {
    $settings = cplg_get_link_settings($link_id);
}
if (!$settings) {
    $settings = cplg_get_default_link();
}


$payment_link = pp_get_site_url() . '/pp-content/plugins/modules/customizable-payment-link-generator/link.php?slug=' . rawurlencode($settings['link_slug']);
if ($settings['pretty_link_enabled'] === 'true' && !empty($settings['link_slug'])) {
    $payment_link = pp_get_site_url() . '/' . trim($settings['link_slug'], '/');
}
$payment_link_esc = htmlspecialchars($payment_link, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Pending</title>
	<?php $safe_favicon = cplg_sanitize_http_url($settings['favicon_url'] ?? ''); if ($safe_favicon !== ''): ?>
        <link rel="icon" href="<?php echo htmlspecialchars($safe_favicon, ENT_QUOTES, 'UTF-8'); ?>" type="image/png">
    <?php else: ?>
        <link rel="icon" href="<?php echo htmlspecialchars(pp_get_site_url(), ENT_QUOTES, 'UTF-8'); ?>/pp-content/plugins/modules/customizable-payment-link-generator/assets/icon.png" type="image/png">
    <?php endif; ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f8f9fa; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
        .status-container { max-width: 550px; margin: 4rem auto; }
        .status-card { background: #fff; border-radius: 0.5rem; box-shadow: 0 4px 12px rgba(0,0,0,0.08); padding: 3rem 2.5rem; text-align: center; }
        .logo-img { max-height: 40px; margin-bottom: 1.5rem; }
        .status-icon { margin-bottom: 1.5rem; color: #ffc107; }
        .status-icon svg { width: 60px; height: 60px; }
        .card-title { font-weight: 600; color: #333; margin-bottom: 0.5rem; }
        .card-text { color: #6c757d; font-size: 1rem; }
        .payment-details { list-style: none; padding: 0; margin-top: 2rem; text-align: left; }
        .payment-details li { display: flex; justify-content: space-between; padding: 0.75rem 0; border-bottom: 1px solid #e9ecef; }
        .payment-details li:last-child { border-bottom: none; }
        .payment-details span { color: #6c757d; }
        .payment-details strong { color: #333; }
        .btn-primary { background-color: #2dbd83; border-color: #2dbd83; font-weight: 600; padding: 0.75rem; border-radius: 0.375rem; transition: background-color 0.2s ease; margin-top: 2rem; }
        .btn-primary:hover { background-color: #28a773; border-color: #28a773; }
    </style>
</head>
<body>
    <div class="container status-container">
        <div class="text-center">
            <?php $safe_logo = cplg_sanitize_http_url($settings['logo_url'] ?? ''); if ($safe_logo !== ''): ?>
                <a href="<?php echo $payment_link_esc; ?>"><img src="<?php echo htmlspecialchars($safe_logo, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo" class="logo-img"></a>
            <?php endif; ?>
        </div>
        <div class="status-card">
            <div class="status-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-clock-history" viewBox="0 0 16 16">
                    <path d="M8.515 1.019A7 7 0 0 0 8 1V0a8 8 0 0 1 .589.022l-.074.997zM12.983 3.017l.792-.61a8 8 0 0 1-.984.984l-.61-.792zM11 8a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"/>
                    <path d="M8 3.5a.5.5 0 0 0-1 0V9a.5.5 0 0 0 .252.434l3.5 2a.5.5 0 0 0 .496-.868L8 8.71V3.5z"/>
                    <path d="M.56 3.404a.5.5 0 0 1 0 .708l-2 2a.5.5 0 0 1-.708 0l-2-2a.5.5 0 0 1 .708-.708L2.5 5.293l1.646-1.647a.5.5 0 0 1 .708 0zM7 1a.5.5 0 0 1 .5.5v2a.5.5 0 0 1-1 0v-2A.5.5 0 0 1 7 1zm3.293 1.293a.5.5 0 0 1 0 .708l-2 2a.5.5 0 0 1-.708 0l-2-2a.5.5 0 1 1 .708-.708L9 3.293l1.293-1.293a.5.5 0 0 1 .708 0z"/>
                </svg>
            </div>
            <h4 class="card-title">Payment Pending</h4>
            <p class="card-text">Your transaction is awaiting confirmation. You will be notified once the payment is confirmed.</p>
            
            <?php if ($transaction_details): ?>
            <ul class="payment-details">
                <li><span>Amount:</span><strong><?php echo $transaction_details['amount'] . ' ' . $transaction_details['currency']; ?></strong></li>
                <li><span>From:</span><strong><?php echo $transaction_details['customer_name']; ?></strong></li>
                <li><span>Method:</span><strong><?php echo $transaction_details['payment_method']; ?></strong></li>
                <li><span>Sender:</span><strong><?php echo $transaction_details['sender_number']; ?></strong></li>
                <li><span>Date:</span><strong><?php echo $transaction_details['date']; ?></strong></li>
                <li><span>Payment ID:</span><strong><?php echo $transaction_details['payment_id']; ?></strong></li>
                <li><span>Transaction ID:</span><strong><?php echo $transaction_details['gateway_trx_id']; ?></strong></li>
            </ul>
            <?php endif; ?>

            <a href="<?php echo $payment_link_esc; ?>" class="btn btn-primary w-100">Make Another Payment</a>
        </div>
    </div>
</body>
</html>