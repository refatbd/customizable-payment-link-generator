<?php
if (!defined('pp_allowed_access')) {
    die('Direct access not allowed');
}

global $cplg_db_checked;
$cplg_db_checked = false;

// --- Constants for Update Process ---
define('CPLG_CURRENT_VERSION', '3.1.3');
define('CPLG_GITHUB_REPO', 'refatbd/customizable-payment-link-generator');
define('CPLG_REFAT_SERVER_URL', 'https://wordpress.refat.ovh/api/update.php');
define('CPLG_PLUGIN_SLUG', 'customizable-payment-link-generator');

/**
 * Get the database connection and run JIT setup.
 */
function cplg_get_db() {
    global $conn, $db_host, $db_user, $db_pass, $db_name;
    if (!($conn instanceof mysqli) || $conn->connect_error) {
        if (function_exists('connectDatabase')) {
            $conn = connectDatabase();
        } else {
            $conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
        }
        if (!$conn || $conn->connect_error) {
            error_log('CPLG DB connection failed.');
            http_response_code(500);
            die("Database connection failed.");
        }
    }

    // JIT Database Setup
    global $cplg_db_checked;
    if (!$cplg_db_checked) {
        cplg_check_and_setup_database($conn);
        $cplg_db_checked = true;
    }

    return $conn;
}

/**
 * Checks if the database table exists and safely migrates missing columns (never drops data).
 */
function cplg_check_and_setup_database($conn) {
    global $db_prefix;
    $table_name_only = "{$db_prefix}cplg_links";
    $table_escaped = $conn->real_escape_string($table_name_only);

    $result = $conn->query("SHOW TABLES LIKE '{$table_escaped}'");

    if ($result && $result->num_rows > 0) {
        $col_check_amount_mode = $conn->query("SHOW COLUMNS FROM `{$table_name_only}` LIKE 'amount_mode'");
        if ($col_check_amount_mode && $col_check_amount_mode->num_rows === 0) {
            $conn->query("ALTER TABLE `{$table_name_only}`
                          ADD COLUMN `amount_mode` VARCHAR(10) NOT NULL DEFAULT 'custom',
                          ADD COLUMN `fixed_amount` DECIMAL(20,2) DEFAULT 0.00,
                          ADD COLUMN `min_amount` DECIMAL(20,2) DEFAULT 0.00,
                          ADD COLUMN `max_amount` DECIMAL(20,2) DEFAULT 0.00,
                          ADD COLUMN `suggested_amounts` VARCHAR(255) DEFAULT '',
                          ADD COLUMN `custom_fields` TEXT,
                          ADD COLUMN `redirect_url` VARCHAR(500) DEFAULT '';");
        }

        // --- Check for Quantity/Stock columns ---
        $col_check_quantity = $conn->query("SHOW COLUMNS FROM `{$table_name_only}` LIKE 'allow_quantity'");
        if ($col_check_quantity && $col_check_quantity->num_rows === 0) {
            $conn->query("ALTER TABLE `{$table_name_only}`
                          ADD COLUMN `allow_quantity` VARCHAR(10) NOT NULL DEFAULT 'false' AFTER `redirect_url`,
                          ADD COLUMN `total_stock` INT(11) DEFAULT 0 AFTER `allow_quantity`,
                          ADD COLUMN `current_stock` INT(11) DEFAULT 0 AFTER `total_stock`;");
        }

        // --- Check for Standard Field Mode columns ---
        $col_check_name_mode = $conn->query("SHOW COLUMNS FROM `{$table_name_only}` LIKE 'show_name_mode'");
        if ($col_check_name_mode && $col_check_name_mode->num_rows === 0) {
            $conn->query("ALTER TABLE `{$table_name_only}`
                          ADD COLUMN `show_name_mode` VARCHAR(10) NOT NULL DEFAULT 'required' AFTER `use_system_currency`,
                          ADD COLUMN `show_contact_mode` VARCHAR(10) NOT NULL DEFAULT 'required' AFTER `show_name_mode`;");

            $old_show_name = $conn->query("SHOW COLUMNS FROM `{$table_name_only}` LIKE 'show_name'");
            if ($old_show_name && $old_show_name->num_rows > 0) {
                $conn->query("UPDATE `{$table_name_only}` SET `show_name_mode` = IF(`show_name` = 'true', 'required', 'disabled') WHERE `show_name` IS NOT NULL;");
            }
            $old_show_contact = $conn->query("SHOW COLUMNS FROM `{$table_name_only}` LIKE 'show_contact'");
            if ($old_show_contact && $old_show_contact->num_rows > 0) {
                $conn->query("UPDATE `{$table_name_only}` SET `show_contact_mode` = IF(`show_contact` = 'true', 'required', 'disabled') WHERE `show_contact` IS NOT NULL;");
            }
        }
    } else {
        cplg_setup_database($conn);
    }
}

/**
 * Generate an HMAC token binding a transaction pp_id for safe customer view links.
 */
function cplg_get_view_token($pp_id) {
    $pp_id = (string)$pp_id;
    $secret = function_exists('pp_get_server_secret') ? pp_get_server_secret() : (defined('PP_SECRET_KEY') ? (string)PP_SECRET_KEY : '');
    if ($secret === '' || $pp_id === '') {
        return '';
    }
    return hash_hmac('sha256', 'cplg_view|' . $pp_id, $secret);
}

/**
 * Constant-time verification of customer view token.
 */
function cplg_verify_view_token($pp_id, $token) {
    $expected = cplg_get_view_token($pp_id);
    $token = is_string($token) ? trim($token) : '';
    return ($expected !== '' && $token !== '' && hash_equals($expected, $token));
}

/**
 * Check if a normalized slug collides with reserved PipraPay routes or directories.
 */
function cplg_is_reserved_slug($slug) {
    $first = strtolower(explode('/', trim((string)$slug, '/'))[0] ?? '');
    $reserved = [
        'admin', 'api', 'payment', 'payment-link', 'invoice', 'install',
        'pp-include', 'pp-content', 'pp-external', 'error', 'index',
        'assets', 'uploads', 'backups', 'cgi-bin', 'well-known', '.well-known'
    ];
    return $first === '' || in_array($first, $reserved, true);
}

/**
 * Generate a lightweight CSRF token for public payment link form POSTs.
 */
function cplg_get_public_csrf_token($slug) {
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        @session_start();
    }
    $key = 'cplg_csrf_' . md5((string)$slug);
    if (empty($_SESSION[$key]) || !is_string($_SESSION[$key])) {
        $_SESSION[$key] = bin2hex(random_bytes(16));
    }
    return $_SESSION[$key];
}

function cplg_verify_public_csrf_token($slug, $token) {
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        @session_start();
    }
    $key = 'cplg_csrf_' . md5((string)$slug);
    $expected = isset($_SESSION[$key]) && is_string($_SESSION[$key]) ? $_SESSION[$key] : '';
    $provided = is_string($token) ? $token : '';
    return $expected !== '' && $provided !== '' && hash_equals($expected, $provided);
}

/**
 * Get the link database table name.
 */
function cplg_get_table_name() {
    global $db_prefix;
    return "{$db_prefix}cplg_links";
}

/**
 * Default settings for a new link.
 */
function cplg_get_default_settings() {
    return [
        'link_slug' => 'custom-payment',
        'is_default' => 0,
        'link_enabled' => 'true',
        'link_title' => 'Customizable Payment',
        'link_description' => 'Use this link to make a custom payment.',
        'link_currency' => 'USD',
        'use_system_currency' => 'false',
        'show_name_mode' => 'required', // 'disabled', 'optional', 'required'
        'show_contact_mode' => 'required', // 'disabled', 'optional', 'required'
        'logo_url' => '',
        'favicon_url' => '',
        'show_footer_text' => 'true',
        'footer_text' => 'Payments are secure and encrypted with PipraPay',
        'pretty_link_enabled' => 'true',
        'show_instruction' => 'true',
        'instruction_text' => "To Complete Your Payment:\n\nEnter your due amount, full name, and either your email address or mobile number.\nClick the \"Pay\" button.\nChoose your preferred payment method.\nComplete the payment process.",
        
        'amount_mode' => 'custom', // 'custom' or 'fixed'
        'fixed_amount' => '10.00',
        'min_amount' => '1.00',
        'max_amount' => '0.00', // 0 = no limit
        'suggested_amounts' => '10, 20, 50',
        'custom_fields' => '[]', // JSON array of {type: "text", label: "Field", required: false, enabled: true, options: ""}
        'redirect_url' => '',

        'allow_quantity' => 'false',
        'total_stock' => '0', // 0 = unlimited
        'current_stock' => '0',
    ];
}

/**
 * Plugin Activation: Create table.
 */
function cplg_setup_database($conn) {
    $table_name = cplg_get_table_name();

    // SQL to create the new table with all new fields
    $sql = "CREATE TABLE IF NOT EXISTS `{$table_name}` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `link_slug` VARCHAR(255) NOT NULL,
        `is_default` TINYINT(1) NOT NULL DEFAULT 0,
        `link_enabled` VARCHAR(10) NOT NULL DEFAULT 'true',
        `link_title` VARCHAR(255) NOT NULL,
        `link_description` TEXT,
        `link_currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
        `use_system_currency` VARCHAR(10) NOT NULL DEFAULT 'false',
        `show_name_mode` VARCHAR(10) NOT NULL DEFAULT 'required',
        `show_contact_mode` VARCHAR(10) NOT NULL DEFAULT 'required',
        `logo_url` VARCHAR(500),
        `favicon_url` VARCHAR(500),
        `show_footer_text` VARCHAR(10) NOT NULL DEFAULT 'true',
        `footer_text` VARCHAR(255),
        `pretty_link_enabled` VARCHAR(10) NOT NULL DEFAULT 'false',
        `show_instruction` VARCHAR(10) NOT NULL DEFAULT 'true',
        `instruction_text` TEXT,
        
        `amount_mode` VARCHAR(10) NOT NULL DEFAULT 'custom',
        `fixed_amount` DECIMAL(20,2) DEFAULT 0.00,
        `min_amount` DECIMAL(20,2) DEFAULT 0.00,
        `max_amount` DECIMAL(20,2) DEFAULT 0.00,
        `suggested_amounts` VARCHAR(255) DEFAULT '',
        `custom_fields` TEXT,
        `redirect_url` VARCHAR(500) DEFAULT '',

        `allow_quantity` VARCHAR(10) NOT NULL DEFAULT 'false',
        `total_stock` INT(11) DEFAULT 0,
        `current_stock` INT(11) DEFAULT 0,

        PRIMARY KEY (`id`),
        UNIQUE KEY `link_slug` (`link_slug`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    
    $conn->query($sql);

    // Check if the table is empty
    $result = $conn->query("SELECT COUNT(*) as count FROM `{$table_name}`");
    $row = $result->fetch_assoc();
    
    if ($row['count'] == 0) {
        // Create a default link since no data exists
        $settings_to_insert = cplg_get_default_settings();
        $settings_to_insert['link_title'] = 'Default Payment Link';
        $settings_to_insert['link_slug'] = 'custom-payment';
        $settings_to_insert['is_default'] = 1;
        $settings_to_insert['pretty_link_enabled'] = 'true';
        $settings_to_insert['min_amount'] = '1.00';
        $settings_to_insert['suggested_amounts'] = '5, 10, 25';

        cplg_save_link($settings_to_insert, null, true);
    }
}

/**
 * Get settings for a specific link by ID.
 */
function cplg_get_link_settings($id) {
    $conn = cplg_get_db();
    $table_name = cplg_get_table_name();
    
    $stmt = $conn->prepare("SELECT * FROM `{$table_name}` WHERE `id` = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result && $result->num_rows > 0) {
        return $result->fetch_assoc();
    }
    return null;
}

/**
 * Get settings for a specific link by SLUG.
 */
function cplg_get_link_settings_by_slug($slug) {
    $conn = cplg_get_db();
    $table_name = cplg_get_table_name();
    
    $stmt = $conn->prepare("SELECT * FROM `{$table_name}` WHERE `link_slug` = ?");
    $stmt->bind_param("s", $slug);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result && $result->num_rows > 0) {
        return $result->fetch_assoc();
    }
    return null;
}

/**
 * Get the default link settings.
 */
function cplg_get_default_link() {
    $conn = cplg_get_db();
    $table_name = cplg_get_table_name();
    
    $result = $conn->query("SELECT * FROM `{$table_name}` WHERE `is_default` = 1 LIMIT 1");
    if ($result && $result->num_rows > 0) {
        return $result->fetch_assoc();
    }
    
    // Fallback if no default is set
    $result = $conn->query("SELECT * FROM `{$table_name}` LIMIT 1");
    if ($result && $result->num_rows > 0) {
        return $result->fetch_assoc();
    }

    return cplg_get_default_settings();
}

/**
 * Get all created links.
 */
function cplg_get_all_links() {
    $conn = cplg_get_db();
    $table_name = cplg_get_table_name();
    $links = [];
    
    $result = $conn->query("SELECT * FROM `{$table_name}` ORDER BY `is_default` DESC, `id` ASC");
    if ($result && $result->num_rows > 0) {
        while($row = $result->fetch_assoc()) {
            $links[] = $row;
        }
    }
    return $links;
}

/**
 * Get all available currencies.
 */
function cplg_get_all_currencies() {
    $conn = cplg_get_db();
    global $db_prefix;
    $currencies = [];
    $sql = "SELECT currency_code, currency_name FROM `{$db_prefix}currency`";
    $result = $conn->query($sql);
    if ($result && $result->num_rows > 0) {
        while($row = $result->fetch_assoc()) {
            $currencies[$row['currency_code']] = $row['currency_name'];
        }
    }
    return $currencies;
}

/**
 * Validate that a URL uses http/https scheme only (prevents javascript:/data: injection).
 */
function cplg_sanitize_http_url($url) {
    $url = trim((string)$url);
    if ($url === '') {
        return '';
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return '';
    }
    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return '';
    }
    $sanitized = filter_var($url, FILTER_SANITIZE_URL);
    return ($sanitized && filter_var($sanitized, FILTER_VALIDATE_URL)) ? $sanitized : '';
}

/**
 * Validate that a slug contains only safe path segments (no traversal or regex metacharacters).
 */
function cplg_normalize_slug($raw_slug) {
    $slug = strtolower(trim((string)$raw_slug));
    $slug = str_replace('\\', '/', $slug);
    $slug = preg_replace('/[^a-z0-9_\-\/]/', '', $slug);
    $segments = array_filter(explode('/', $slug), function($seg) {
        return $seg !== '' && $seg !== '.' && $seg !== '..';
    });
    return implode('/', $segments);
}

/**
 * Verify the current request comes from an authenticated PipraPay admin and same-origin (when headers present).
 */
function cplg_require_admin_request() {
    global $global_user_login, $global_auth_via_cookie;

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['status' => false, 'message' => 'Method not allowed.']);
        exit();
    }

    if (!isset($global_user_login) || $global_user_login !== true || ($global_auth_via_cookie ?? false) !== true) {
        http_response_code(401);
        echo json_encode(['status' => false, 'message' => 'Unauthorized access.']);
        exit();
    }

    if (function_exists('pp_is_2fa_enabled') && pp_is_2fa_enabled() && function_exists('pp_is_2fa_verified') && !pp_is_2fa_verified()) {
        http_response_code(403);
        echo json_encode(['status' => false, 'message' => 'Two-factor authentication required.']);
        exit();
    }

    if (function_exists('pp_verify_csrf_request') && !pp_verify_csrf_request()) {
        http_response_code(403);
        echo json_encode(['status' => false, 'message' => 'Invalid CSRF token.']);
        exit();
    }
}

/**
 * Allow only HTTPS update downloads strictly pinned to this plugin's official repo or update server.
 */
function cplg_is_allowed_update_url($url) {
    $url = trim((string)$url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    if (strtolower($parts['scheme'] ?? '') !== 'https') {
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    if (isset($parts['port']) && (int)$parts['port'] !== 443) {
        return false;
    }
    $host = strtolower($parts['host'] ?? '');
    $path = (string)($parts['path'] ?? '');
    $repo = CPLG_GITHUB_REPO;

    if ($host === 'github.com' && strpos($path, "/{$repo}/releases/download/") === 0) {
        return true;
    }
    if ($host === 'api.github.com' && strpos($path, "/repos/{$repo}/zipball") === 0) {
        return true;
    }
    if ($host === 'codeload.github.com' && strpos($path, "/{$repo}/") === 0) {
        return true;
    }
    if ($host === 'objects.githubusercontent.com') {
        return true;
    }
    if ($host === 'wordpress.refat.ovh') {
        return true;
    }
    return false;
}

/**
 * Format changelog text safely (escape HTML first, then apply minimal markdown formatting).
 */
function cplg_format_safe_changelog($raw_text) {
    $safe = htmlspecialchars((string)$raw_text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safe = preg_replace('/^### (.*)$/m', '<h5>$1</h5>', $safe);
    $safe = preg_replace('/\*\*(.*?)\*\*/', '<strong>$1</strong>', $safe);
    $safe = preg_replace('/^[-*]\s+(.*)$/m', '<li>$1</li>', $safe);
    $safe = nl2br($safe);
    return str_replace(['<li><br />', '</h5><br />'], ['<li>', '</h5>'], $safe);
}

/**
 * Save (create or update) a link.
 */
function cplg_save_link($data, $id = null, $is_setup = false) {
    $conn = cplg_get_db();
    $table_name = cplg_get_table_name();
    global $global_setting_response;

    $use_system_currency = isset($data['use_system_currency']) ? 'true' : 'false';
    
    if ($use_system_currency === 'true') {
        $link_currency = isset($global_setting_response['response'][0]['default_currency'])
                         ? (string)$global_setting_response['response'][0]['default_currency']
                         : 'USD';
    } else {
        $requested_currency = trim((string)($data['link_currency'] ?? 'USD'));
        $valid_currencies = cplg_get_all_currencies();
        $link_currency = (!empty($valid_currencies) && isset($valid_currencies[$requested_currency]))
            ? $requested_currency
            : (isset($global_setting_response['response'][0]['default_currency']) ? (string)$global_setting_response['response'][0]['default_currency'] : 'USD');
    }

    $slug = cplg_normalize_slug($data['link_slug'] ?? '');
    if (empty($slug) || (!$is_setup && cplg_is_reserved_slug($slug))) {
        $slug = 'custom-payment-' . bin2hex(random_bytes(3));
    }

    if (!$is_setup) {
        $check_sql = "SELECT id FROM `{$table_name}` WHERE `link_slug` = ? AND `id` != ?";
        $stmt_check = $conn->prepare($check_sql);
        $check_id = $id ? $id : 0;
        $stmt_check->bind_param("si", $slug, $check_id);
        $stmt_check->execute();
        $result_check = $stmt_check->get_result();
        if ($result_check->num_rows > 0) {
            $slug = $slug . '-' . random_int(100, 999);
        }
        $stmt_check->close();
    }

    // --- Validate and sanitize advanced custom fields JSON ---
    $allowed_field_types = ['text', 'textarea', 'select', 'checkbox', 'radio'];
    $custom_fields_json = $data['custom_fields_json'] ?? '[]';
    $custom_fields_decoded = json_decode((string)$custom_fields_json, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($custom_fields_decoded)) {
        $custom_fields_json = '[]';
    } else {
        $sanitized_fields = [];
        foreach ($custom_fields_decoded as $field) {
            if (!is_array($field)) {
                continue;
            }
            $ftype = strtolower(trim((string)($field['type'] ?? '')));
            $flabel = trim((string)($field['label'] ?? ''));
            if ($flabel !== '' && in_array($ftype, $allowed_field_types, true)) {
                $sanitized_fields[] = [
                    'type' => $ftype,
                    'label' => substr($flabel, 0, 120),
                    'options' => is_string($field['options'] ?? '') ? (string)$field['options'] : '',
                    'required' => !empty($field['required']),
                    'enabled' => !empty($field['enabled']),
                ];
            }
        }
        $custom_fields_json = json_encode($sanitized_fields);
    }

    // --- Handle Stock Logic ---
    $total_stock = (int)($data['total_stock'] ?? 0);
    $current_stock = (int)($data['current_stock'] ?? 0);

    if ($id) {
        // Editing an existing link
        $old_settings = cplg_get_link_settings($id);
        $old_total_stock = (int)$old_settings['total_stock'];
        
        if ($total_stock != $old_total_stock) {
            // Total stock has changed
            if ($total_stock > $old_total_stock) {
                // Stock was increased
                $difference = $total_stock - $old_total_stock;
                $current_stock = (int)$old_settings['current_stock'] + $difference;
            } else {
                // Stock was decreased
                $current_stock = min($total_stock, (int)$old_settings['current_stock']);
            }
        }
        // If total_stock is 0 (unlimited), current_stock should also be 0
        if ($total_stock <= 0) {
            $current_stock = 0;
        }

    } else {
        // Creating a new link
        $current_stock = $total_stock;
    }


    $settings = [
        'link_slug' => $slug,
        'link_enabled' => isset($data['link_enabled']) ? 'true' : 'false',
        'link_title' => trim((string)($data['link_title'] ?? '')),
        'link_description' => trim((string)($data['link_description'] ?? '')),
        'use_system_currency' => $use_system_currency,
        'link_currency' => $link_currency,
        'show_name_mode' => in_array($data['show_name_mode'] ?? '', ['disabled', 'optional', 'required'], true) ? $data['show_name_mode'] : 'required',
        'show_contact_mode' => in_array($data['show_contact_mode'] ?? '', ['disabled', 'optional', 'required'], true) ? $data['show_contact_mode'] : 'required',
        'logo_url' => cplg_sanitize_http_url($data['logo_url'] ?? ''),
        'favicon_url' => cplg_sanitize_http_url($data['favicon_url'] ?? ''),
        'show_footer_text' => isset($data['show_footer_text']) ? 'true' : 'false',
        'footer_text' => trim((string)($data['footer_text'] ?? '')),
        'pretty_link_enabled' => isset($data['pretty_link_enabled']) ? 'true' : 'false',
        'show_instruction' => isset($data['show_instruction']) ? 'true' : 'false',
        'instruction_text' => trim((string)($data['instruction_text'] ?? '')),
        'is_default' => isset($data['is_default']) ? (int)$data['is_default'] : 0,
        
        'amount_mode' => in_array($data['amount_mode'] ?? '', ['custom', 'fixed'], true) ? $data['amount_mode'] : 'custom',
        'fixed_amount' => (float)($data['fixed_amount'] ?? 0.0),
        'min_amount' => (float)($data['min_amount'] ?? 0.0),
        'max_amount' => (float)($data['max_amount'] ?? 0.0),
        'suggested_amounts' => trim((string)($data['suggested_amounts'] ?? '')),
        'custom_fields' => $custom_fields_json,
        'redirect_url' => cplg_sanitize_http_url($data['redirect_url'] ?? ''),
        
        // --- Add new fields to array ---
        'allow_quantity' => isset($data['allow_quantity']) ? 'true' : 'false',
        'total_stock' => $total_stock,
        'current_stock' => $current_stock,
    ];


    if ($id) {
        $sql = "UPDATE `{$table_name}` SET 
                    link_slug = ?, link_enabled = ?, link_title = ?, link_description = ?, 
                    use_system_currency = ?, link_currency = ?, show_name_mode = ?, show_contact_mode = ?, 
                    logo_url = ?, favicon_url = ?, show_footer_text = ?, footer_text = ?, 
                    pretty_link_enabled = ?, show_instruction = ?, instruction_text = ?,
                    amount_mode = ?, fixed_amount = ?, min_amount = ?, max_amount = ?,
                    suggested_amounts = ?, custom_fields = ?, redirect_url = ?,
                    allow_quantity = ?, total_stock = ?, current_stock = ?
                WHERE `id` = ?";
        
        $stmt = $conn->prepare($sql);
        
        $stmt->bind_param("ssssssssssssssssdddssssiii", 
            $settings['link_slug'], $settings['link_enabled'], $settings['link_title'], $settings['link_description'],
            $settings['use_system_currency'], $settings['link_currency'], $settings['show_name_mode'], $settings['show_contact_mode'],
            $settings['logo_url'], $settings['favicon_url'], $settings['show_footer_text'], $settings['footer_text'],
            $settings['pretty_link_enabled'], $settings['show_instruction'], $settings['instruction_text'],
            $settings['amount_mode'], $settings['fixed_amount'], $settings['min_amount'], $settings['max_amount'],
            $settings['suggested_amounts'], $settings['custom_fields'], $settings['redirect_url'],
            $settings['allow_quantity'], $settings['total_stock'], $settings['current_stock'],
            $id
        );
    } else {
        $sql = "INSERT INTO `{$table_name}` 
                    (link_slug, link_enabled, link_title, link_description, use_system_currency, link_currency, 
                     show_name_mode, show_contact_mode, logo_url, favicon_url, show_footer_text, footer_text, 
                     pretty_link_enabled, show_instruction, instruction_text, is_default,
                     amount_mode, fixed_amount, min_amount, max_amount, suggested_amounts, custom_fields, redirect_url,
                     allow_quantity, total_stock, current_stock) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $conn->prepare($sql);
        
        $stmt->bind_param("sssssssssssssssisdddssssii",
            $settings['link_slug'], $settings['link_enabled'], $settings['link_title'], $settings['link_description'],
            $settings['use_system_currency'], $settings['link_currency'], $settings['show_name_mode'], $settings['show_contact_mode'],
            $settings['logo_url'], $settings['favicon_url'], $settings['show_footer_text'], $settings['footer_text'],
            $settings['pretty_link_enabled'], $settings['show_instruction'], $settings['instruction_text'], $settings['is_default'],
            $settings['amount_mode'], $settings['fixed_amount'], $settings['min_amount'], $settings['max_amount'],
            $settings['suggested_amounts'], $settings['custom_fields'], $settings['redirect_url'],
            $settings['allow_quantity'], $settings['total_stock'], $settings['current_stock']
        );
    }
    
    $success = $stmt->execute();
    if (!$success) {
         error_log("CPLG SQL Error: " . $stmt->error);
    }
    cplg_update_htaccess();
    return $success;
}

/**
 * Delete a link by ID.
 */
function cplg_delete_link($id) {
    $conn = cplg_get_db();
    $table_name = cplg_get_table_name();

    $link = cplg_get_link_settings($id);
    if ($link && $link['is_default'] == 1) {
        return false;
    }

    $stmt = $conn->prepare("DELETE FROM `{$table_name}` WHERE `id` = ? AND `is_default` = 0");
    $stmt->bind_param("i", $id);
    $success = $stmt->execute();
    
    cplg_update_htaccess();

    return $success;
}

/**
 * Update the .htaccess file with all active pretty links.
 */
function cplg_update_htaccess() {
    $all_links = cplg_get_all_links();
    $active_links = [];
    foreach ($all_links as $link) {
        if ($link['pretty_link_enabled'] === 'true' && !empty($link['link_slug'])) {
            $active_links[] = $link;
        }
    }

    $marker_start = "# BEGIN CustomizablePaymentLink";
    $marker_end   = "# END CustomizablePaymentLink";
    $htaccess_path = __DIR__ . '/../../../../.htaccess';

    $htaccess_message = '';

    if (file_exists($htaccess_path)) {
        if (is_writable($htaccess_path)) {
            $lock_path = cplg_get_backup_dir() . 'htaccess.lock';
            $lock_fp = @fopen($lock_path, 'cb');
            if ($lock_fp) {
                @flock($lock_fp, LOCK_EX);
            }

            $backup_path = cplg_get_backup_dir() . 'htaccess.cplg-backup';
            if (!@copy($htaccess_path, $backup_path)) {
                $htaccess_message = ' Could not create .htaccess backup.';
            }

            $htaccess_content = (string)file_get_contents($htaccess_path);

            $pattern = "/\n?" . preg_quote($marker_start, '/') . "\n.*?\n" . preg_quote($marker_end, '/') . "\n?/s";
            $htaccess_content = preg_replace($pattern, "\n", $htaccess_content);
            $htaccess_content = trim($htaccess_content);

            if (!empty($active_links)) {
                $plugin_path_base = 'pp-content/plugins/modules/customizable-payment-link-generator';
                $new_rules = [$marker_start, "RewriteEngine On"];

                foreach ($active_links as $link) {
                    $slug = cplg_normalize_slug($link['link_slug']);
                    if ($slug === '' || cplg_is_reserved_slug($slug) || !preg_match('/^[a-z0-9_-]+(\/[a-z0-9_-]+)*$/', $slug)) {
                        continue;
                    }

                    $new_rules[] = "RewriteRule ^{$slug}/success/([a-zA-Z0-9_-]+)/?$ {$plugin_path_base}/success.php?slug={$slug}&pp_id=$1 [L,QSA]";
                    $new_rules[] = "RewriteRule ^{$slug}/cancel/([a-zA-Z0-9_-]+)/?$ {$plugin_path_base}/cancel.php?slug={$slug}&pp_id=$1 [L,QSA]";
                    $new_rules[] = "RewriteRule ^{$slug}/pending/([a-zA-Z0-9_-]+)/?$ {$plugin_path_base}/pending.php?slug={$slug}&pp_id=$1 [L,QSA]";
                    $new_rules[] = "RewriteRule ^{$slug}/?$ {$plugin_path_base}/link.php?slug={$slug} [L,QSA]";
                }

                $new_rules[] = $marker_end;
                $block = implode("\n", $new_rules);

                // Insert BEFORE plugin-blocking RewriteRules or ErrorDocument so rules remain reachable
                $anchor_pos = strpos($htaccess_content, '# Custom error documents');
                if ($anchor_pos === false) {
                    $anchor_pos = strpos($htaccess_content, 'RewriteRule ^pp-content/plugins/');
                }
                if ($anchor_pos !== false) {
                    $htaccess_content = rtrim(substr($htaccess_content, 0, $anchor_pos)) . "\n\n" . $block . "\n\n" . ltrim(substr($htaccess_content, $anchor_pos));
                } else {
                    $htaccess_content .= "\n\n" . $block . "\n";
                }
            }

            if (@file_put_contents($htaccess_path, $htaccess_content, LOCK_EX) !== false) {
                $htaccess_message = ' .htaccess file updated successfully.';
            } else {
                $htaccess_message = ' Failed to write to .htaccess. Please update it manually.';
            }

            if ($lock_fp) {
                @flock($lock_fp, LOCK_UN);
                @fclose($lock_fp);
            }
        } else {
            $htaccess_message = ' .htaccess file is not writable. Please update it manually.';
        }
    } else {
         $htaccess_message = ' .htaccess file not found. Please create it or add rules manually.';
    }
    
    return $htaccess_message;
}

/**
 * Get aggregated reports for all links, with optional date range.
 *
 * @param string $start_date The start date (Y-m-d).
 * @param string $end_date The end date (Y-m-d).
 * @return array
 */
function cplg_get_link_reports($start_date = '', $end_date = '') {
    global $conn, $db_prefix;
    cplg_get_db();

    $params = [];
    $types = "";
    
    // Base SQL
    $sql = "
        SELECT
            links.link_title AS title,
            SUM(trx.transaction_amount) AS revenue,
            COUNT(trx.id) AS count,
            AVG(trx.transaction_amount) AS avg,
            SUM(JSON_EXTRACT(trx.transaction_metadata, '$.cplg_quantity')) AS items_sold
        FROM `{$db_prefix}transaction` AS trx
        JOIN `{$db_prefix}cplg_links` AS links
            ON JSON_EXTRACT(trx.transaction_metadata, '$.cplg_link_id') = links.id
        WHERE
            trx.transaction_status = 'completed'
    ";

    // Add date range conditions
    if (!empty($start_date)) {
        $sql .= " AND trx.created_at >= ?";
        array_push($params, $start_date . ' 00:00:00');
        $types .= "s";
    }
    if (!empty($end_date)) {
        $sql .= " AND trx.created_at <= ?";
        array_push($params, $end_date . ' 23:59:59');
        $types .= "s";
    }

    // Grouping and Ordering
    $sql .= "
        GROUP BY
            links.id, links.link_title
        ORDER BY
            revenue DESC
    ";

    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        error_log("CPLG SQL Prepare Error: " . $conn->error);
        return [];
    }

    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }

    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        return $result->fetch_all(MYSQLI_ASSOC);
    }

    return [];
}


// --- AJAX Handlers ---

if (isset($_POST['customizable-payment-link-generator-action'])) {
    header('Content-Type: application/json');
    cplg_require_admin_request();
    $action = (string)$_POST['customizable-payment-link-generator-action'];

    if ($action === 'save_link') {
        $link_id = isset($_POST['link_id']) ? (int)$_POST['link_id'] : null;
        
        if (cplg_save_link($_POST, $link_id)) {
            $htaccess_message = cplg_update_htaccess();
            echo json_encode(['status' => true, 'message' => 'Link settings saved successfully.' . $htaccess_message]);
        } else {
             echo json_encode(['status' => false, 'message' => 'Failed to save link settings.']);
        }
        exit();
    }
    
    if ($action === 'delete_link') {
        $link_id = isset($_POST['link_id']) ? (int)$_POST['link_id'] : 0;
        if ($link_id > 0) {
            if (cplg_delete_link($link_id)) {
                $htaccess_message = cplg_update_htaccess();
                echo json_encode(['status' => true, 'message' => 'Link deleted successfully.' . $htaccess_message]);
            } else {
                echo json_encode(['status' => false, 'message' => 'Failed to delete link. You cannot delete the default link.']);
            }
        } else {
            echo json_encode(['status' => false, 'message' => 'Invalid link ID.']);
        }
        exit();
    }
    
    if ($action === 'bulk_delete_transactions') {
        $pp_ids = $_POST['pp_ids'] ?? [];
        if (!is_array($pp_ids) || empty($pp_ids)) {
            echo json_encode(['status' => false, 'message' => 'No transactions selected.']);
            exit();
        }

        if (cplg_delete_transactions_bulk($pp_ids)) {
            echo json_encode(['status' => true, 'message' => 'Selected transactions deleted successfully.']);
        } else {
            echo json_encode(['status' => false, 'message' => 'Failed to delete selected transactions.']);
        }
        exit();
    }

    // --- MODIFIED: Check both update sources ---
    if ($action === 'check_for_updates') {
        $github_update = cplg_check_for_github_updates();
        $refat_update = cplg_check_for_refat_server_updates();
        
        $github_available = $github_update && version_compare($github_update['new_version'], CPLG_CURRENT_VERSION, '>');
        $refat_available = $refat_update && version_compare($refat_update['new_version'], CPLG_CURRENT_VERSION, '>');

        echo json_encode([
            'status' => true,
            'github' => [
                'update_available' => $github_available,
                'data' => $github_update
            ],
            'refat' => [
                'update_available' => $refat_available,
                'data' => $refat_update
            ],
            'message' => (!$github_available && !$refat_available) ? 'You are using the latest version (' . CPLG_CURRENT_VERSION . ').' : 'Update check complete.'
        ]);
        exit();
    }

    // --- Install update (server-verified release source only, never trust arbitrary client URL) ---
    if ($action === 'install_update') {
        $source = strtolower(trim((string)($_POST['source'] ?? '')));
        $release = null;
        if ($source === 'github') {
            $release = cplg_check_for_github_updates();
        } elseif ($source === 'refat') {
            $release = cplg_check_for_refat_server_updates();
        } else {
            http_response_code(400);
            echo json_encode(['status' => false, 'message' => 'Invalid update source specified.']);
            exit();
        }

        if (!$release || empty($release['new_version']) || !version_compare((string)$release['new_version'], CPLG_CURRENT_VERSION, '>')) {
            http_response_code(400);
            echo json_encode(['status' => false, 'message' => 'No newer update is currently available from the selected source.']);
            exit();
        }

        $download_url = trim((string)($release['download_url'] ?? ''));
        if (!cplg_is_allowed_update_url($download_url)) {
            http_response_code(400);
            echo json_encode(['status' => false, 'message' => 'Update download URL is not permitted. Only official HTTPS hosts are allowed.']);
            exit();
        }

        // 1. Create backup
        $backup_path = cplg_create_backup();
        if ($backup_path === false) {
            echo json_encode(['status' => false, 'message' => 'Failed to create backup. Update aborted. Please check file permissions for the backups directory.']);
            exit();
        }

        // 2. Download, validate, and install update safely
        $install_result = cplg_install_update_from_zip($download_url);

        if ($install_result === true) {
            @unlink($backup_path);
            echo json_encode(['status' => true, 'message' => 'Update installed successfully.']);
        } else {
            // Restore if live directory appears broken; keep backup on copy failure for manual recovery
            if (is_file($backup_path) && !file_exists(cplg_get_plugin_dir() . '/functions.php')) {
                cplg_restore_from_backup($backup_path);
            }
            echo json_encode(['status' => false, 'message' => 'Update failed: ' . $install_result]);
        }
        exit();
    }
}


/**
 * Get all transactions generated by this plugin, with pagination AND FILTERS.
 */
function cplg_get_all_transactions($search_term = '', $status = '', $start_date = '', $end_date = '', $limit = 20, $offset = 0) {
    global $conn, $db_prefix;
    cplg_get_db();

    $params = [];
    $types = "";
    
    // Base SQL using JSON_CONTAINS_PATH so other plugins' text values cannot match
    $sql = "SELECT `pp_id`, `c_name`, `transaction_amount`, `transaction_currency`, `transaction_status`,
                   `created_at`, `payment_verify_id`, `payment_sender_number`
            FROM `{$db_prefix}transaction`
            WHERE JSON_VALID(`transaction_metadata`) AND JSON_CONTAINS_PATH(`transaction_metadata`, 'one', '$.cplg_link_id')";

    if (!empty($search_term)) {
        $escaped_search = addcslashes(substr((string)$search_term, 0, 120), "\\%_");
        $sql .= " AND (`pp_id` LIKE ? ESCAPE '\\\\' OR `c_name` LIKE ? ESCAPE '\\\\' OR `payment_verify_id` LIKE ? ESCAPE '\\\\' OR `payment_sender_number` LIKE ? ESCAPE '\\\\')";
        $search_like = "%{$escaped_search}%";
        array_push($params, $search_like, $search_like, $search_like, $search_like);
        $types .= "ssss";
    }

    if (!empty($status)) {
        $sql .= " AND `transaction_status` = ?";
        array_push($params, $status);
        $types .= "s";
    }

    if (!empty($start_date)) {
        $sql .= " AND `created_at` >= ?";
        array_push($params, $start_date . ' 00:00:00');
        $types .= "s";
    }

    if (!empty($end_date)) {
        $sql .= " AND `created_at` <= ?";
        array_push($params, $end_date . ' 23:59:59');
        $types .= "s";
    }

    $sql .= " ORDER BY `created_at` DESC LIMIT ? OFFSET ?";
    array_push($params, $limit, $offset);
    $types .= "ii";

    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        return [];
    }

    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        return $result->fetch_all(MYSQLI_ASSOC);
    }
    
    return [];
}

/**
 * Get the total count of transactions for pagination, WITH FILTERS.
 */
function cplg_get_transaction_count($search_term = '', $status = '', $start_date = '', $end_date = '') {
    global $conn, $db_prefix;
    cplg_get_db();

    $params = [];
    $types = "";
    
    $sql = "SELECT COUNT(`id`) as total
            FROM `{$db_prefix}transaction`
            WHERE JSON_VALID(`transaction_metadata`) AND JSON_CONTAINS_PATH(`transaction_metadata`, 'one', '$.cplg_link_id')";

    if (!empty($search_term)) {
        $escaped_search = addcslashes(substr((string)$search_term, 0, 120), "\\%_");
        $sql .= " AND (`pp_id` LIKE ? ESCAPE '\\\\' OR `c_name` LIKE ? ESCAPE '\\\\' OR `payment_verify_id` LIKE ? ESCAPE '\\\\' OR `payment_sender_number` LIKE ? ESCAPE '\\\\')";
        $search_like = "%{$escaped_search}%";
        array_push($params, $search_like, $search_like, $search_like, $search_like);
        $types .= "ssss";
    }

    if (!empty($status)) {
        $sql .= " AND `transaction_status` = ?";
        array_push($params, $status);
        $types .= "s";
    }

    if (!empty($start_date)) {
        $sql .= " AND `created_at` >= ?";
        array_push($params, $start_date . ' 00:00:00');
        $types .= "s";
    }

    if (!empty($end_date)) {
        $sql .= " AND `created_at` <= ?";
        array_push($params, $end_date . ' 23:59:59');
        $types .= "s";
    }

    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        return 0;
    }

    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result && $result->num_rows > 0) {
        $row = $result->fetch_assoc();
        return (int)$row['total'];
    }
    
    return 0;
}


/**
 * Get a single transaction by its pp_id and verify it belongs to this plugin.
 */
function cplg_get_transaction_by_pp_id($pp_id) {
    global $conn, $db_prefix;
    cplg_get_db();

    $sql = "SELECT * FROM `{$db_prefix}transaction`
            WHERE `pp_id` = ? AND JSON_VALID(`transaction_metadata`) AND JSON_CONTAINS_PATH(`transaction_metadata`, 'one', '$.cplg_link_id')
            LIMIT 1";
            
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        return null;
    }
    
    $stmt->bind_param("s", $pp_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows > 0) {
        return $result->fetch_assoc();
    }
    
    return null;
}

/**
 * Delete a list of transactions by their pp_id.
 *
 * @param array $pp_ids An array of pp_id strings.
 * @return bool True on success, false on failure.
 */
function cplg_delete_transactions_bulk($pp_ids) {
    global $conn, $db_prefix;
    cplg_get_db();

    if (!is_array($pp_ids) || empty($pp_ids)) {
        return false;
    }

    // Sanitize and bound pp_ids
    $sanitized_ids = [];
    foreach ($pp_ids as $raw_id) {
        if (!is_string($raw_id) && !is_numeric($raw_id)) continue;
        $val = trim((string)$raw_id);
        if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $val)) {
            $sanitized_ids[] = $val;
        }
    }
    $sanitized_ids = array_slice(array_values(array_unique($sanitized_ids)), 0, 100);
    if (empty($sanitized_ids)) {
        return false;
    }

    $placeholders = implode(',', array_fill(0, count($sanitized_ids), '?'));
    $types = str_repeat('s', count($sanitized_ids));

    $sql = "DELETE FROM `{$db_prefix}transaction`
            WHERE `pp_id` IN ({$placeholders})
            AND JSON_VALID(`transaction_metadata`)
            AND JSON_CONTAINS_PATH(`transaction_metadata`, 'one', '$.cplg_link_id')";
            
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        error_log("CPLG Bulk Delete SQL Prepare Error: " . $conn->error);
        return false;
    }
    
    $stmt->bind_param($types, ...$sanitized_ids);
    
    return $stmt->execute();
}


/**
 * This should be called by IPN file when a payment is CONFIRMED.
 *
 * @param int $link_id The ID of the link.
 * @param int $quantity The quantity purchased.
 */
function cplg_decrement_stock($link_id, $quantity) {
    $conn = cplg_get_db();
    $table_name = cplg_get_table_name();

    $link_id = (int)$link_id;
    $quantity = (int)$quantity;

    if ($link_id <= 0 || $quantity <= 0) {
        return false;
    }

    // Get current stock to make sure we don't go below zero
    $link = cplg_get_link_settings($link_id);
    if ($link && (int)$link['total_stock'] > 0) {
        
        $sql = "UPDATE `{$table_name}` 
                SET `current_stock` = GREATEST(0, `current_stock` - ?) 
                WHERE `id` = ? AND `total_stock` > 0";
                
        $stmt = $conn->prepare($sql);
        if ($stmt === false) {
            error_log("CPLG Stock Decrement SQL Prepare Error: " . $conn->error);
            return false;
        }
        
        $stmt->bind_param("ii", $quantity, $link_id);
        return $stmt->execute();
    }
    
    return false; // Not a stocked item or link not found
}


/**
 * Checks a single transaction, decrements stock if needed, and flags it as processed.
 * This is safe to run multiple times (idempotent).
 *
 * @param string $pp_id The transaction ID.
 * @return bool True if stock was processed or was already processed, false on failure.
 */
function cplg_sync_stock_for_transaction($pp_id) {
    global $conn, $db_prefix;
    cplg_get_db();

    $conn->begin_transaction();
    try {
        $stmt_sel = $conn->prepare("SELECT `transaction_status`, `transaction_metadata`
                                    FROM `{$db_prefix}transaction`
                                    WHERE `pp_id` = ?
                                      AND JSON_VALID(`transaction_metadata`)
                                      AND JSON_CONTAINS_PATH(`transaction_metadata`, 'one', '$.cplg_link_id')
                                    LIMIT 1 FOR UPDATE");
        if (!$stmt_sel) {
            $conn->rollback();
            return false;
        }
        $stmt_sel->bind_param("s", $pp_id);
        $stmt_sel->execute();
        $res = $stmt_sel->get_result();
        $trx = $res ? $res->fetch_assoc() : null;
        $stmt_sel->close();

        if (!$trx || $trx['transaction_status'] !== 'completed') {
            $conn->rollback();
            return false;
        }

        $metadata = json_decode((string)$trx['transaction_metadata'], true);
        if (!is_array($metadata)) {
            $conn->rollback();
            return false;
        }

        if (!empty($metadata['cplg_stock_deducted'])) {
            $conn->commit();
            return true;
        }

        $link_id = isset($metadata['cplg_link_id']) ? (int)$metadata['cplg_link_id'] : 0;
        $quantity = isset($metadata['cplg_quantity']) ? (int)$metadata['cplg_quantity'] : 0;

        if ($link_id > 0 && $quantity > 0) {
            $table_name = cplg_get_table_name();
            $stmt_lnk = $conn->prepare("SELECT `total_stock` FROM `{$table_name}` WHERE `id` = ? LIMIT 1 FOR UPDATE");
            if ($stmt_lnk) {
                $stmt_lnk->bind_param("i", $link_id);
                $stmt_lnk->execute();
                $res_lnk = $stmt_lnk->get_result();
                $link_row = $res_lnk ? $res_lnk->fetch_assoc() : null;
                $stmt_lnk->close();

                if ($link_row && (int)$link_row['total_stock'] > 0) {
                    $stmt_dec = $conn->prepare("UPDATE `{$table_name}` SET `current_stock` = GREATEST(0, `current_stock` - ?) WHERE `id` = ? AND `total_stock` > 0");
                    if (!$stmt_dec) {
                        $conn->rollback();
                        return false;
                    }
                    $stmt_dec->bind_param("ii", $quantity, $link_id);
                    $ok_dec = $stmt_dec->execute();
                    $stmt_dec->close();
                    if (!$ok_dec) {
                        $conn->rollback();
                        return false;
                    }
                }
            }
        }

        $metadata['cplg_stock_deducted'] = true;
        $new_metadata_json = json_encode($metadata);
        $stmt_upd = $conn->prepare("UPDATE `{$db_prefix}transaction` SET `transaction_metadata` = ? WHERE `pp_id` = ? LIMIT 1");
        if (!$stmt_upd) {
            $conn->rollback();
            return false;
        }
        $stmt_upd->bind_param("ss", $new_metadata_json, $pp_id);
        $ok_upd = $stmt_upd->execute();
        $stmt_upd->close();

        if (!$ok_upd) {
            $conn->rollback();
            return false;
        }
        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        error_log("CPLG Stock Sync Error: " . $e->getMessage());
        return false;
    }
}

/**
 * Scans for any completed CPLG transactions that haven't had stock deducted
 * and processes them. This is designed to catch manual admin approvals.
 */
function cplg_sync_all_unprocessed_stock() {
    global $conn, $db_prefix;
    cplg_get_db();

    $sql = "SELECT `pp_id` FROM `{$db_prefix}transaction`
            WHERE `transaction_status` = 'completed'
            AND JSON_VALID(`transaction_metadata`)
            AND JSON_CONTAINS_PATH(`transaction_metadata`, 'one', '$.cplg_link_id')
            AND (JSON_EXTRACT(`transaction_metadata`, '$.cplg_stock_deducted') IS NULL OR JSON_EXTRACT(`transaction_metadata`, '$.cplg_stock_deducted') != true)";

    $result = $conn->query($sql);

    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            cplg_sync_stock_for_transaction($row['pp_id']);
        }
    }
}


// --- UPDATE FUNCTIONS ---

/**
 * Get the path to the plugin directory.
 */
function cplg_get_plugin_dir() {
    return __DIR__;
}

/**
 * Get the path to the backups directory.
 * (e.g., /.../pp-content/backups/cplg/)
 */
function cplg_get_backup_dir() {
    // Go up 3 levels from /pp-content/plugins/modules/customizable-payment-link-generator/
    $backup_root = dirname(__DIR__, 3) . '/backups/';
    $backup_dir = $backup_root . 'cplg/';
    if (!is_dir($backup_dir)) {
        @mkdir($backup_dir, 0700, true);
    }
    foreach ([$backup_root, $backup_dir] as $dir) {
        $htaccess = $dir . '.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents($htaccess, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\nOptions -Indexes\n");
        }
        $index = $dir . 'index.html';
        if (!file_exists($index)) {
            @file_put_contents($index, '');
        }
    }
    return $backup_dir;
}

/**
 * Safely extract a ZIP archive into $dest_dir while blocking ZipSlip, absolute paths,
 * symlinks, special files, and excessive entry count/size.
 */
function cplg_safe_extract_zip($zip_path, $dest_dir, $max_files = 1000, $max_total_bytes = 52428800) {
    if (!class_exists('ZipArchive')) {
        return 'ZipArchive class is not available.';
    }

    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) {
        return 'Failed to open ZIP archive.';
    }

    if ($zip->numFiles > $max_files) {
        $zip->close();
        return 'ZIP archive contains too many entries.';
    }

    if (!is_dir($dest_dir) && !@mkdir($dest_dir, 0755, true)) {
        $zip->close();
        return 'Failed to create extraction directory.';
    }

    $dest_real = realpath($dest_dir);
    if ($dest_real === false) {
        $zip->close();
        return 'Invalid extraction directory.';
    }
    $dest_prefix = rtrim($dest_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $total_bytes = 0;
    $entries = [];

    // First pass: validate EVERY entry before writing a single byte.
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (!$stat) {
            $zip->close();
            return 'Corrupt ZIP entry metadata.';
        }

        $name = str_replace('\\', '/', (string)$stat['name']);
        if ($name === '' || strpos($name, "\0") !== false) {
            $zip->close();
            return 'Invalid ZIP entry name.';
        }
        if ($name[0] === '/' || preg_match('/^[a-zA-Z]:/', $name)) {
            $zip->close();
            return 'Absolute path detected in ZIP archive.';
        }

        $is_dir = substr($name, -1) === '/';
        $parts = explode('/', trim($name, '/'));
        foreach ($parts as $part) {
            if ($part === '..' || $part === '') {
                if ($part === '..') {
                    $zip->close();
                    return 'Path traversal detected in ZIP archive.';
                }
            }
        }

        // Reject Unix symlinks and special device/FIFO entries
        $external_attr = 0;
        $opsys = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $external_attr) && $opsys === ZipArchive::OPSYS_UNIX) {
            $mode = ($external_attr >> 16) & 0170000;
            if ($mode === 0120000 || $mode === 0060000 || $mode === 0020000 || $mode === 0010000 || $mode === 0140000) {
                $zip->close();
                return 'Unsupported symlink or special file detected in ZIP archive.';
            }
        }

        $entry_size = (int)($stat['size'] ?? 0);
        if ($entry_size < 0 || ($total_bytes + $entry_size) > $max_total_bytes) {
            $zip->close();
            return 'ZIP archive exceeds maximum allowed uncompressed size.';
        }
        $total_bytes += $entry_size;
        $entries[] = ['index' => $i, 'name' => ltrim(implode('/', array_filter($parts, fn($p) => $p !== '' && $p !== '.')), '/'), 'is_dir' => $is_dir];
    }

    // Second pass: stream validated entries directly under $dest_real.
    foreach ($entries as $entry) {
        if ($entry['name'] === '') {
            continue;
        }
        $target = $dest_prefix . str_replace('/', DIRECTORY_SEPARATOR, $entry['name']);
        if ($entry['is_dir']) {
            if (!is_dir($target) && !@mkdir($target, 0755, true)) {
                $zip->close();
                return 'Failed to create directory from ZIP archive.';
            }
            continue;
        }

        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
            $zip->close();
            return 'Failed to create parent directory from ZIP archive.';
        }
        $parent_real = realpath($parent);
        if ($parent_real === false || strpos(rtrim($parent_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR, $dest_prefix) !== 0) {
            $zip->close();
            return 'Extraction path escaped target directory.';
        }

        $stream = $zip->getStream($zip->getNameIndex($entry['index']));
        if ($stream === false) {
            $zip->close();
            return 'Failed to read ZIP entry stream.';
        }
        $out = @fopen($target, 'wb');
        if ($out === false) {
            fclose($stream);
            $zip->close();
            return 'Failed to write extracted file.';
        }
        while (!feof($stream)) {
            $chunk = fread($stream, 8192);
            if ($chunk === false || fwrite($out, $chunk) === false) {
                fclose($stream);
                fclose($out);
                $zip->close();
                return 'Failed while extracting ZIP entry.';
            }
        }
        fclose($stream);
        fclose($out);
    }

    $zip->close();
    return true;
}

/**
 * Recursively copy a validated directory tree into destination.
 */
function cplg_copy_directory($src, $dst) {
    if (!is_dir($src)) {
        return false;
    }
    if (!is_dir($dst) && !@mkdir($dst, 0755, true)) {
        return false;
    }
    foreach (scandir($src) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $from = $src . DIRECTORY_SEPARATOR . $item;
        $to = $dst . DIRECTORY_SEPARATOR . $item;
        if (is_link($from)) {
            continue;
        }
        if (is_dir($from)) {
            if (!cplg_copy_directory($from, $to)) {
                return false;
            }
        } else {
            if (!@copy($from, $to)) {
                return false;
            }
        }
    }
    return true;
}

/**
 * Deletes a directory and all its contents.
 */
function cplg_delete_directory($dir) {
    if (!file_exists($dir) && !is_link($dir)) { return true; }
    if (is_link($dir) || !is_dir($dir)) { return @unlink($dir); }
    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') { continue; }
        if (!cplg_delete_directory($dir . DIRECTORY_SEPARATOR . $item)) { return false; }
    }
    return @rmdir($dir);
}

/**
 * Create a zip backup of the current plugin directory.
 */
function cplg_create_backup() {
    if (!class_exists('ZipArchive')) {
        return false;
    }

    $plugin_dir = cplg_get_plugin_dir();
    $backup_dir = cplg_get_backup_dir();

    if (!is_writable($backup_dir)) {
        error_log("CPLG Backup Error: Directory not writable: " . $backup_dir);
        return false;
    }

    $backup_file = $backup_dir . CPLG_PLUGIN_SLUG . '-backup-' . time() . '-' . bin2hex(random_bytes(6)) . '.zip';

    $zip = new ZipArchive();
    if ($zip->open($backup_file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== TRUE) {
        return false;
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($plugin_dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($files as $name => $file) {
        if ($file->isLink() || $file->isDir()) {
            continue;
        }
        $filePath = $file->getRealPath();
        if ($filePath !== false) {
            $relativePath = substr($filePath, strlen(realpath($plugin_dir)) + 1);
            $zip->addFile($filePath, $relativePath);
        }
    }

    $zip->close();
    return $backup_file;
}

/**
 * Restore the plugin from a backup zip (validated path & ZipSlip safe).
 */
function cplg_restore_from_backup($backup_path) {
    if (!class_exists('ZipArchive') || !is_file($backup_path)) {
        return false;
    }

    $backup_real = realpath($backup_path);
    $backup_dir_real = realpath(cplg_get_backup_dir());
    if ($backup_real === false || $backup_dir_real === false || strpos($backup_real, rtrim($backup_dir_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) !== 0) {
        return false;
    }

    $plugin_dir = cplg_get_plugin_dir();
    $staging_dir = cplg_get_backup_dir() . 'cplg-restore-' . bin2hex(random_bytes(4)) . '/';
    $extract_result = cplg_safe_extract_zip($backup_real, $staging_dir);
    if ($extract_result !== true) {
        cplg_delete_directory($staging_dir);
        return false;
    }

    cplg_delete_directory($plugin_dir);
    @mkdir($plugin_dir, 0755, true);
    $ok = cplg_copy_directory($staging_dir, $plugin_dir);
    cplg_delete_directory($staging_dir);
    return $ok;
}

/**
 * Download, validate, and install the update from an allowlisted HTTPS zip URL.
 */
function cplg_install_update_from_zip($download_url) {
    if (!class_exists('ZipArchive')) {
        return "ZipArchive class is not available.";
    }

    if (!cplg_is_allowed_update_url($download_url)) {
        return "Download URL is not from a trusted HTTPS update host.";
    }

    $plugin_dir = cplg_get_plugin_dir();
    $backup_dir = cplg_get_backup_dir();
    $token = bin2hex(random_bytes(6));
    $temp_zip = $backup_dir . 'cplg-update-' . $token . '.zip';
    $temp_extract_dir = $backup_dir . 'cplg-extract-' . $token . '/';
    $max_download_bytes = 25 * 1024 * 1024;

    // 1. Download the zip file strictly over verified HTTPS with redirect & size guards
    $ch = curl_init();
    $curl_opts = [
        CURLOPT_URL => $download_url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_USERAGENT => 'PipraPay Plugin Update Checker',
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => function($resource, $download_size, $downloaded) use ($max_download_bytes) {
            return ($download_size > $max_download_bytes || $downloaded > $max_download_bytes) ? 1 : 0;
        },
    ];
    if (defined('CURLPROTO_HTTPS')) {
        $curl_opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        $curl_opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
    }
    curl_setopt_array($ch, $curl_opts);
    $zip_data = curl_exec($ch);
    $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $effective_url = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($zip_data === false || $http_code !== 200) {
        return "Failed to download update file (HTTP code: {$http_code}" . ($curl_error ? ", {$curl_error}" : "") . ").";
    }
    if (!cplg_is_allowed_update_url($effective_url)) {
        return "Update redirect target is not a trusted HTTPS host.";
    }
    if (strlen($zip_data) === 0 || strlen($zip_data) > $max_download_bytes) {
        return "Downloaded update file size is invalid.";
    }

    if (@file_put_contents($temp_zip, $zip_data) === false) {
        return "Failed to save temporary update file.";
    }

    // 2. Extract to staging dir and validate contents BEFORE touching live plugin dir
    $extract_result = cplg_safe_extract_zip($temp_zip, $temp_extract_dir);
    @unlink($temp_zip);
    if ($extract_result !== true) {
        cplg_delete_directory($temp_extract_dir);
        return $extract_result;
    }

    $source_dir = $temp_extract_dir;
    $root_items = array_values(array_filter(scandir($temp_extract_dir) ?: [], fn($i) => $i !== '.' && $i !== '..'));
    if (count($root_items) === 1 && is_dir($temp_extract_dir . $root_items[0])) {
        $source_dir = $temp_extract_dir . $root_items[0];
    }

    if (!is_file($source_dir . '/functions.php') || !is_file($source_dir . '/meta.json')) {
        cplg_delete_directory($temp_extract_dir);
        return "Update archive does not appear to be a valid plugin package (missing functions.php or meta.json).";
    }

    // 3. Replace live plugin files only after staging passed validation
    cplg_delete_directory($plugin_dir);
    @mkdir($plugin_dir, 0755, true);
    $copied = cplg_copy_directory($source_dir, $plugin_dir);
    cplg_delete_directory($temp_extract_dir);

    if (!$copied) {
        return "Failed to copy validated update files into plugin directory.";
    }

    return true;
}


/**
 * Check GitHub for plugin updates.
 */
function cplg_check_for_github_updates() {
    $api_url = "https://api.github.com/repos/" . CPLG_GITHUB_REPO . "/releases/latest";

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $api_url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_USERAGENT => 'PipraPay Plugin Update Checker'
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    if ($response) {
        $release_data = json_decode($response, true);

        if (isset($release_data['tag_name'])) {
            $latest_version = ltrim($release_data['tag_name'], 'v');
            $download_url = '';

            if (!empty($release_data['assets'])) {
                foreach ($release_data['assets'] as $asset) {
                    if (strpos($asset['name'], '.zip') !== false) {
                        $download_url = $asset['browser_download_url'];
                        break;
                    }
                }
            }
            
            // Fallback if no zip asset, use the auto-generated one
            if (empty($download_url) && isset($release_data['zipball_url'])) {
                 $download_url = $release_data['zipball_url'];
            }

            if (!cplg_is_allowed_update_url($download_url)) {
                $download_url = '';
            }

            $html_changelog = cplg_format_safe_changelog($release_data['body'] ?? '');

            return [
                'new_version' => $latest_version,
                'download_url' => $download_url,
                'changelog' => $html_changelog
            ];
        }
    }

    return null;
}

/**
 * Check Refat's Server for plugin updates.
 */
function cplg_check_for_refat_server_updates() {
    $api_url = CPLG_REFAT_SERVER_URL;
    $payload = [
        'action'  => 'update_check',
        'request' => json_encode([
            'slug'    => CPLG_PLUGIN_SLUG,
            'version' => CPLG_CURRENT_VERSION
        ])
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $api_url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $result = curl_exec($ch);
    curl_close($ch);

    if ($result === false) {
        return null;
    }

    $response = json_decode($result);

    if ($response && isset($response->success) && $response->success && isset($response->data)) {
        $data = $response->data;
        $changelog = '';

        // --- FIX: Access as an object property (->) instead of an array ([]) ---
        if (isset($data->sections) && isset($data->sections->changelog)) {
            $changelog = cplg_format_safe_changelog(strip_tags((string)$data->sections->changelog));
        }

        $download_url = isset($data->package) && cplg_is_allowed_update_url($data->package) ? (string)$data->package : '';

        return [
            'new_version' => (string)($data->new_version ?? ''),
            'download_url' => $download_url,
            'changelog' => $changelog
        ];
    }
    
    return null;
}

?>