<?php
/**
 * Plugin Name: TC Login Tracker
 * Description: Adds an admin page showing all users who accepted T&C and logged in, and XLSX export
 * Version: 1.2.0
 * Author: Mappek
 */

// Track T&C acceptance and last login
/**
 * This hook runs every time a user successfully logs in,
 * no matter if the login form is at /wp-login.php or /acceso
 *
 * IMPORTANT: your login form must send a field named "accept_terms"
 * when the T&C checkbox is checked.
 */
add_action('wp_login', 'tc_logins_register_acceptance', 10, 2);
function tc_logins_register_acceptance($user_login, $user) {
    // If checkbox is present, mark that the user accepted T&C
    if (isset($_POST['accept_terms'])) {
        update_user_meta($user->ID, 'accepted_tc', true);
        // Only set accepted_tc_date if it wasnt set before
        if (!get_user_meta($user->ID, 'accepted_tc_date', true)) {
            update_user_meta($user->ID, 'accepted_tc_date', current_time('mysql'));
        }
    }

    // Track last login anyway
    update_user_meta($user->ID, 'last_login', current_time('mysql'));
}


// Track checkout T&C acceptance (WooCommerce)
add_action('woocommerce_checkout_order_processed', 'tc_logins_checkout_acceptance', 10, 3);
function tc_logins_checkout_acceptance($order_id, $posted_data, $order) {
    if (isset($_POST['terms']) || isset($_POST['terms-field'])) {
        update_post_meta($order_id, '_checkout_tc_accepted', true);
        update_post_meta($order_id, '_checkout_tc_date', current_time('mysql'));
    }
}


// Track Lead form T&C acceptance from Fluent Forms,  Form ID 3
add_action('fluentform/submission_inserted', 'tc_logins_lead_acceptance', 10, 3);
function tc_logins_lead_acceptance($entryId, $formData, $form) {
    if ($form->id != 3) {
        return;
    }

    if (empty($formData['terms-n-condition'])) {
        return;
    }

    $name = '';
    if (!empty($formData['names']['first_name'])) {
        $name = sanitize_text_field($formData['names']['first_name']);
    }

    $email = !empty($formData['email']) ? sanitize_email($formData['email']) : '';
    $phone = !empty($formData['telefono']) ? sanitize_text_field($formData['telefono']) : '';

    $record = [
        'display_name' => $name,
        'user_email' => $email,
        'phone' => $phone,
        'accepted_tc_date' => current_time('mysql'),
    ];

    $records = get_option('tc_logins_lead_records', []);
    $records[] = $record;
    update_option('tc_logins_lead_records', $records);
}


// Admin menu item
add_action('admin_menu', 'tc_logins_menu_item');
function tc_logins_menu_item() {
    add_menu_page(
        'T&C Logins',
        'T&C Logins',
        'manage_options',
        'tc-logins',
        'tc_logins_page',
        'dashicons-yes-alt',
        50
    );
}

// Get all users who accepted T&C (both Register and Checkout)
function tc_logins_get_users() {
    $rows = [];

    // Get Registration T&C records (existing user meta)
    $users = get_users([
        'meta_key' => 'accepted_tc',
        'meta_value' => true,
        'number' => -1,
    ]);

    foreach ($users as $user) {
        $rows[] = [
            'display_name' => $user->display_name,
            'user_email' => $user->user_email,
            'tc_type' => 'T&C Register',
            'accepted_tc_date' => get_user_meta($user->ID, 'accepted_tc_date', true),
            'last_login' => get_user_meta($user->ID, 'last_login', true),
        ];
    }

    // Get Checkout T&C records
    if (function_exists('wc_get_orders')) {
        $orders = wc_get_orders([
            'limit' => -1,
            'meta_key' => '_checkout_tc_accepted',
            'meta_value' => true,
        ]);

        foreach ($orders as $order) {
            $user_id = $order->get_user_id();
            
            // Get user info, from user profile if logged in or billing info for guests
            if ($user_id) {
                $user = get_user_by('ID', $user_id);
                $display_name = $user ? $user->display_name : $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
                $user_email = $user ? $user->user_email : $order->get_billing_email();
                $last_login = get_user_meta($user_id, 'last_login', true);
            } else {
                $display_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
                $user_email = $order->get_billing_email();
                $last_login = '';
            }

            $rows[] = [
                'display_name' => $display_name ?: 'Guest',
                'user_email' => $user_email,
                'tc_type' => 'T&C Checkout',
                'accepted_tc_date' => get_post_meta($order->get_id(), '_checkout_tc_date', true),
                'last_login' => $last_login,
            ];
        }
    }

    // Get Lead T&C records
    $lead_records = get_option('tc_logins_lead_records', []);
    foreach ($lead_records as $record) {
        $rows[] = [
            'display_name' => $record['display_name'] ?: 'Lead',
            'user_email' => $record['user_email'],
            'tc_type' => 'LEAD',
            'accepted_tc_date' => $record['accepted_tc_date'],
            'last_login' => '',
        ];
    }

    usort($rows, function($a, $b) {
        return strtotime($b['accepted_tc_date'] ?: '1970-01-01') - strtotime($a['accepted_tc_date'] ?: '1970-01-01');
    });

    return $rows;
}


// XLSX export
function tc_logins_export_xlsx() {
    if (!current_user_can('manage_options')) {
        wp_die('You do not have permission to export this data.');
    }

    if (!class_exists('ZipArchive')) {
        wp_die('ZipArchive PHP extension is required to export XLSX.');
    }

    $rows = tc_logins_get_users();

    // Headers row
    $header = ['User', 'Email', 'T&C Type', 'Accepted Date', 'Last Login'];
    array_unshift($rows, [
        'display_name' => $header[0],
        'user_email' => $header[1],
        'tc_type' => $header[2],
        'accepted_tc_date' => $header[3],
        'last_login' => $header[4],
    ]);

    // Build sheet XML
    $sheetRowsXml = '';
    $rowIndex = 1;

    foreach ($rows as $row) {
        $sheetRowsXml .= '<row r="' . $rowIndex . '">';
        $colIndex = 1;

        foreach ($row as $cellValue) {
            // Column letter
            $columnLetter = '';
            $n = $colIndex;
            while ($n > 0) {
                $remainder = ($n - 1) % 26;
                $columnLetter = chr(65 + $remainder) . $columnLetter;
                $n = intval(($n - 1) / 26);
            }

            $cellRef = $columnLetter . $rowIndex;
            $cellValueEscaped = htmlspecialchars((string)$cellValue, ENT_QUOTES | ENT_XML1);

            $sheetRowsXml .= '<c r="' . $cellRef . '" t="inlineStr"><is><t>' . $cellValueEscaped . '</t></is></c>';
            $colIndex++;
        }

        $sheetRowsXml .= '</row>';
        $rowIndex++;
    }

    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetData>' . $sheetRowsXml . '</sheetData>'
        . '</worksheet>';

    // Basic XLSX structure files
    $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '</Types>';

    $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbookRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '</Relationships>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets>'
        . '<sheet name="TC Logins" sheetId="1" r:id="rId1"/>'
        . '</sheets>'
        . '</workbook>';

    // Create temp file and zip everything
    $tmpFile = tempnam(sys_get_temp_dir(), 'tcxlsx');

    $zip = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
        wp_die('Could not create XLSX file.');
    }

    $zip->addFromString('[Content_Types].xml', $contentTypesXml);
    $zip->addFromString('_rels/.rels', $relsXml);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRelsXml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);

    $zip->close();

    // Output file
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="tc-logins.xlsx"');
    header('Content-Length: ' . filesize($tmpFile));
    readfile($tmpFile);
    @unlink($tmpFile);
    exit;
}


// Handle export request and render admin page
add_action('admin_init', function () {
    if (
        isset($_GET['page'], $_GET['tc_export']) && 
        $_GET['page'] === 'tc-logins' && 
        $_GET['tc_export'] === 'xlsx'
    ) {
        tc_logins_export_xlsx();
    }
});

function tc_logins_page() {
    $rows = tc_logins_get_users();
    ?>
    <div class="wrap">
        <h1>Users Who Accepted Terms & Conditions</h1>

        <p>
            <a href="<?php echo esc_url( add_query_arg('tc_export', 'xlsx') ); ?>" class="button button-primary">
                Export to XLSX
            </a>
        </p>

        <table class="widefat fixed striped">
            <thead>
                <tr>
                    <th>User</th>
                    <th>Email</th>
                    <th>T&C Type</th>
                    <th>Accepted Date</th>
                    <th>Last Login</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($rows)) : ?>
                <tr><td colspan="5">No users have accepted Terms & Conditions yet.</td></tr>
            <?php else : ?>
                <?php foreach ($rows as $row) : ?>
                    <tr>
                        <td><?php echo esc_html($row['display_name']); ?></td>
                        <td><?php echo esc_html($row['user_email']); ?></td>
                        <td><?php echo esc_html($row['tc_type']); ?></td>
                        <td><?php echo esc_html($row['accepted_tc_date'] ?: '-'); ?></td>
                        <td><?php echo esc_html($row['last_login'] ?: '-'); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>

    </div>
    <?php
}
