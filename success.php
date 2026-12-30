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
$transaction_status = null;

if ($pp_id) {
    $transaction = pp_get_transation($pp_id);
    if (isset($transaction['response'][0])) {
        $t = $transaction['response'][0];
        $transaction_status = strtolower((string)($t['transaction_status'] ?? ''));

        $metadata = isset($t['transaction_metadata']) ? json_decode($t['transaction_metadata'], true) : [];
        if (!is_array($metadata)) $metadata = [];
        $link_id = $metadata['cplg_link_id'] ?? null;

        if ($transaction_status === 'completed') {
            cplg_sync_stock_for_transaction($pp_id);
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
}

if ($link_id) {
    $settings = cplg_get_link_settings($link_id);
}
if (!$settings) {
    $settings = cplg_get_default_link();
}

$base_url = pp_get_site_url() . "/pp-content/plugins/modules/customizable-payment-link-generator/";
$token_suffix_pretty = ($raw_token !== '' && is_string($raw_token)) ? '?t=' . rawurlencode($raw_token) : '';
$token_suffix_plain = ($raw_token !== '' && is_string($raw_token)) ? '&t=' . rawurlencode($raw_token) : '';
$slug_url_part = trim((string)($settings['link_slug'] ?? ''), '/');

if ($transaction_status === 'pending') {
    $pending_url = ($settings['pretty_link_enabled'] === 'true' && $slug_url_part !== '')
        ? pp_get_site_url() . "/{$slug_url_part}/pending/" . rawurlencode((string)$pp_id) . $token_suffix_pretty
        : $base_url . "pending.php?pp_id=" . rawurlencode((string)$pp_id) . $token_suffix_plain;
    header("Location: " . $pending_url);
    exit();
}

if (in_array($transaction_status, ['failed', 'cancelled', 'canceled', 'refunded'], true)) {
    $cancel_url = ($settings['pretty_link_enabled'] === 'true' && $slug_url_part !== '')
        ? pp_get_site_url() . "/{$slug_url_part}/cancel/" . rawurlencode((string)$pp_id) . $token_suffix_pretty
        : $base_url . "cancel.php?pp_id=" . rawurlencode((string)$pp_id) . $token_suffix_plain;
    header("Location: " . $cancel_url);
    exit();
}

$payment_link = $base_url . 'link.php?slug=' . rawurlencode((string)($settings['link_slug'] ?? ''));
if ($settings['pretty_link_enabled'] === 'true' && $slug_url_part !== '') {
    $payment_link = pp_get_site_url() . '/' . $slug_url_part;
}
$payment_link_esc = htmlspecialchars($payment_link, ENT_QUOTES, 'UTF-8');

// Refuse to render success or redirect unless transaction is genuinely completed
if ($transaction_status !== 'completed') {
    header("Location: " . $payment_link);
    exit();
}

$safe_redirect_url = cplg_sanitize_http_url($settings['redirect_url'] ?? '');
if ($safe_redirect_url !== '') {
    header("Location: " . $safe_redirect_url);
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Successful</title>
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
        .status-icon { margin-bottom: 1.5rem; color: #2dbd83; }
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
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" class="bi bi-check-circle-fill" viewBox="0 0 16 16">
                    <path d="M16 8A8 8 0 1 1 0 8a8 8 0 0 1 16 0zm-3.97-3.03a.75.75 0 0 0-1.08.022L7.477 9.417 5.384 7.323a.75.75 0 0 0-1.06 1.06L6.97 11.03a.75.75 0 0 0 1.079-.02l3.992-4.99a.75.75 0 0 0-.01-1.05z"/>
                </svg>
            </div>
            <h4 class="card-title">Payment Successful</h4>
            <p class="card-text">Thank you! Your payment has been processed successfully.</p>
            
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