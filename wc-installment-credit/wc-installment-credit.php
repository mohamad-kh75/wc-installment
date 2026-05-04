<?php
/**
 * Plugin Name: WC Installment Credit
 * Description: سیستم اعتبار خرید اقساطی برای ووکامرس
 * Version: 2.0
 * Author: khosrojerdi
 */

if (!defined('ABSPATH')) exit;

require_once plugin_dir_path(__FILE__) . 'includes/class-jibit-api.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-ippanel-simple.php';

define('JIBIT_API_KEY', '6BvR7dZmcv');
define('JIBIT_SECRET_KEY', 'YMIUU5Vd2RkrtPFzxjwnYrSV7');

define('IPPANEL_API_KEY', 'YTExZTczMTItNTZjMi00MmYzLWIyNGItNWQ4NzgxYTI3NzdiZTkxOWIyNjQ5NmJiOGQ0MmRhYTRjOGU0NDhiM2JmOWU=');
define('IPPANEL_SENDER', '983000505');
define('IPPANEL_PATTERN_CODE', '8qj1fg93nz3xqtz');
define('IPPANEL_PATTERN_VAR', 'code');

class WC_Installment_Credit {

    const CREDIT_AMOUNT = 1000000;

    public function __construct() {

        add_action('init', [$this, 'add_endpoint']);
        add_filter('woocommerce_account_menu_items', [$this, 'add_menu_item']);
        add_action('woocommerce_account_my-credit_endpoint', [$this, 'endpoint_content']);

        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);

        add_action('wp_ajax_credit_verification', [$this, 'handle_credit_verification']);
        add_action('wp_ajax_send_otp_code', [$this, 'handle_send_otp']);
        add_action('wp_ajax_verify_otp_code', [$this, 'handle_verify_otp']);

        add_action('woocommerce_cart_calculate_fees', [$this, 'apply_credit']);
        add_action('woocommerce_order_status_processing', [$this, 'deduct_credit']);
        
        // هوک‌های جدید برای پرداخت
        add_action('woocommerce_order_status_completed', [$this, 'handle_verification_payment']);
        add_action('template_redirect', [$this, 'check_verification_payment']);

        // اطمینان از وجود محصول
        add_action('init', [$this, 'ensure_product_exists'], 20);
        add_action('wp_ajax_check_verification_status', [$this, 'handle_check_verification_status']);
        
        // ===== مورد 2: محدود کردن روش‌های پرداخت =====
        add_filter('woocommerce_available_payment_gateways', [$this, 'restrict_payment_gateways']);
        
        add_action('woocommerce_order_status_processing', [$this, 'auto_complete_credit_order']);
        
        add_filter('woocommerce_get_return_url', [$this, 'redirect_after_credit_payment'], 10, 2);
        
        add_filter('woocommerce_coupon_is_valid', [$this, 'disable_coupons_for_credit_product'], 10, 2);
        
    }



    public function handle_check_verification_status() {
    check_ajax_referer('credit_nonce', 'nonce');
    
    if (!is_user_logged_in()) {
        wp_send_json_error('ابتدا وارد شوید');
    }
    
    $user_id = get_current_user_id();
    $purchased = get_user_meta($user_id, '_verification_purchased', true);
    $remaining = (int) get_user_meta($user_id, '_verification_remaining', true);
    
    if ($purchased && $remaining > 0) {
        wp_send_json_success(['can_proceed' => true]);
    } else {
        wp_send_json_success(['can_proceed' => false]);
    }
    }




    /*--------------------------------------------------------------
    # ایجاد محصول مجازی پنهان
    --------------------------------------------------------------*/

    
    public function ensure_product_exists() {
    if (!class_exists('WooCommerce')) {
        return;
    }
    
    $product_id = get_option('credit_verification_product_id');
    if ($product_id && wc_get_product($product_id)) {
        return;
    }
    
    $this->create_verification_product();
}

private function create_verification_product() {
    try {
        $product = new WC_Product();
        $product->set_name('هزینه استعلام');
        $product->set_slug('credit-verification-fee');
        $product->set_regular_price(10000);
        $product->set_virtual(true);
        $product->set_catalog_visibility('hidden');
        $product->set_sold_individually(true);
        $product->set_description('هزینه بررسی تطابق کد ملی با شماره موبایل');
        
        $new_product_id = $product->save();
        
        if ($new_product_id) {
            update_option('credit_verification_product_id', $new_product_id);
        }
    } catch (Exception $e) {
        error_log('خطا در ساخت محصول: ' . $e->getMessage());
    }
}

    /*--------------------------------------------------------------
    # بررسی پرداخت و هدایت به صفحه پرداخت
    --------------------------------------------------------------*/
    
    public function check_verification_payment() {
    if (!is_user_logged_in() || !is_account_page()) {
        return;
    }
    
    if (!isset($_GET['action']) || $_GET['action'] !== 'verify_credit') {
        return;
    }
    
    $user_id = get_current_user_id();
    $product_id = get_option('credit_verification_product_id');
    
    if (!$product_id) {
        error_log('محصول پرداخت وجود ندارد');
        return;
    }
    
    $purchased = get_user_meta($user_id, '_verification_purchased', true);
    $remaining = (int) get_user_meta($user_id, '_verification_remaining', true);
    
    // اگه قبلاً پرداخت کرده و تعداد مجاز داره، مستقیم برو به مودال
    if ($purchased && $remaining > 0) {
        // فقط صفحه رو رفرش کن تا مودال باز بشه
        wp_redirect(wc_get_account_endpoint_url('my-credit'));
        exit;
    }
    
    // اگه نیاز به پرداخت داره
    if (!$purchased || $remaining <= 0) {
        WC()->cart->empty_cart();
        
        $cart_item_key = WC()->cart->add_to_cart($product_id, 1);
        
        if ($cart_item_key) {
            WC()->session->set('return_to_credit', true);
            WC()->session->set('return_url', wc_get_account_endpoint_url('my-credit'));
            
            wp_redirect(wc_get_checkout_url());
            exit;
        } else {
            wc_add_notice('خطا در اضافه کردن محصول به سبد خرید', 'error');
        }
    }
}
    
    
    public function handle_verification_payment($order_id) {

    if (!$order_id) {
        return;
    }

    $order = wc_get_order($order_id);
    if (!$order) {
        return;
    }

    $user_id = $order->get_user_id();
    if (!$user_id) {
        return;
    }

    $product_id = get_option('credit_verification_product_id');

    // جلوگیری از اجرای دوباره روی همین سفارش
    if ($order->get_meta('_verification_processed') === 'yes') {
        return;
    }

    foreach ($order->get_items() as $item) {

        if ($item->get_product_id() == $product_id) {

            // اگر هنوز کامل نشده، کاملش کن
            if ($order->get_status() !== 'completed') {
                $order->update_status('completed');
            }

            // افزایش تعداد باقی‌مانده (اگر قبلاً داشته جمع شود)
            $remaining = (int) get_user_meta($user_id, '_verification_remaining', true);
            $used      = (int) get_user_meta($user_id, '_verification_used', true);

            update_user_meta($user_id, '_verification_purchased', 'yes');
            update_user_meta($user_id, '_verification_remaining', $remaining + 3);
            update_user_meta($user_id, '_verification_used', $used);

            // فلگ باز شدن مودال
            update_user_meta($user_id, '_show_verification_modal', 'yes');

            // علامت بزن که این سفارش پردازش شده
            $order->update_meta_data('_verification_processed', 'yes');
            $order->save();

            // پاک کردن سشن
            if (WC()->session) {
                WC()->session->__unset('return_to_credit');
                WC()->session->__unset('return_url');
            }

            break;
        }
    }
}
    
    private function can_proceed_verification($user_id) {
        $purchased = get_user_meta($user_id, '_verification_purchased', true);
        $remaining = (int) get_user_meta($user_id, '_verification_remaining', true);
        
        return ($purchased && $remaining > 0);
    }
    
    private function decrease_verification_count($user_id) {
        $remaining = (int) get_user_meta($user_id, '_verification_remaining', true);
        $used = (int) get_user_meta($user_id, '_verification_used', true);
        
        update_user_meta($user_id, '_verification_remaining', $remaining - 1);
        update_user_meta($user_id, '_verification_used', $used + 1);
        
        if ($remaining - 1 <= 0) {
            update_user_meta($user_id, '_verification_purchased', '');
            return false;
        }
        return true;
    }

    /*--------------------------------------------------------------
    # Account Endpoint
    --------------------------------------------------------------*/

    public function add_endpoint() {
        add_rewrite_endpoint('my-credit', EP_ROOT | EP_PAGES);
    }

    public function add_menu_item($items) {
        $items['my-credit'] = 'اعتبار من';
        return $items;
    }

    public function endpoint_content() {

    if (!is_user_logged_in()) return;

    $user_id = get_current_user_id();
    $credit = (int) get_user_meta($user_id, '_credit_balance', true);
    $status = get_user_meta($user_id, '_credit_status', true);
    
    // ===== مورد 3: چک کردن فلگ برای باز کردن مودال =====
    $show_modal = get_user_meta($user_id, '_show_verification_modal', true);
    if ($show_modal == 'yes') {
        delete_user_meta($user_id, '_show_verification_modal');
        ?>
        <script type="text/javascript">
        jQuery(document).ready(function($) {
            console.log('✅ فلگ فعال است، مودال باز می‌شود...');
            setTimeout(function() {
                if ($('#open-credit-modal').length) {
                    $('#open-credit-modal').trigger('click');
                } else {
                    console.log('❌ دکمه پیدا نشد!');
                }
            }, 1000);
        });
        </script>
        <?php
    }

    echo "<h3>موجودی اعتبار شما:</h3>";
    echo "<p style='font-size:18px'>" . number_format($credit) . " تومان</p>";

    if ($status !== 'approved') {
        // نمایش وضعیت پرداخت و تعداد مجاز
        $purchased = get_user_meta($user_id, '_verification_purchased', true);
        $remaining = (int) get_user_meta($user_id, '_verification_remaining', true);
        
        if ($purchased) {
            echo "<p>تعداد بررسی‌های باقیمانده: <strong>{$remaining}</strong></p>";
        }
        
        ?>
        <style>
            .credit-modal-overlay {
                display: none;
                position: fixed;
                top: 0;
                left: 0;
                width: 100%;
                height: 100%;
                background: rgba(0,0,0,0.5);
                z-index: 999999;
                justify-content: center;
                align-items: center;
            }
            .credit-modal-overlay.is-open { display: flex; }
            .credit-modal-box {
                background: #fff;
                border-radius: 8px;
                padding: 24px;
                max-width: 420px;
                width: 90%;
                box-shadow: 0 4px 20px rgba(0,0,0,0.2);
                position: relative;
                direction: rtl;
                text-align: right;
            }
            .credit-modal-close {
                position: absolute;
                top: 12px;
                left: 12px;
                background: none;
                border: none;
                font-size: 24px;
                cursor: pointer;
                color: #666;
                line-height: 1;
                padding: 4px;
            }
            .credit-modal-close:hover { color: #000; }
            #credit-modal-content h4 { margin-top: 0; margin-bottom: 16px; }
            #credit-modal-content input[type="text"] {
                width: 100%;
                padding: 10px 12px;
                margin-bottom: 12px;
                box-sizing: border-box;
            }
            #credit-modal-content .button { margin-left: 8px; margin-bottom: 8px; }
            #credit-modal-content .credit-modal-buttons-row {
                display: flex;
                justify-content: space-between;
                flex-direction: row;
                direction: ltr;
                margin-top: 12px;
                margin-bottom: 8px;
                gap: 12px;
            }
            #credit-modal-content .credit-modal-buttons-row .button { margin: 0; }
            .credit-result-msg { margin-top: 12px; min-height: 20px; }
            /* نوار مراحل: ۳ دایره */
            .credit-steps {
                display: flex;
                align-items: center;
                justify-content: center;
                gap: 0;
                margin-bottom: 20px;
            }
            .credit-step-dot {
                width: 32px;
                height: 32px;
                border-radius: 50%;
                border: 2px solid #ddd;
                background: #fff;
                transition: all 0.25s ease;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 14px;
                font-weight: bold;
            }
            .credit-step-dot.done {
                background: #46b450;
                border-color: #46b450;
                color: #fff;
            }
            .credit-step-dot.done::after {
                content: "✓";
                font-size: 14px;
                font-weight: bold;
            }
            .credit-step-dot.active {
                background: #2271b1;
                border-color: #2271b1;
                color: #fff;
                box-shadow: 0 0 0 3px rgba(34, 113, 177, 0.3);
            }
            .credit-step-line {
                width: 40px;
                height: 2px;
                background: #ddd;
            }
            .credit-step-line.done { background: #46b450; }
        </style>
        <button id="open-credit-modal" class="button">درخواست اعتبارسنجی</button>
        <div id="credit-modal-overlay" class="credit-modal-overlay" aria-hidden="true">
            <div class="credit-modal-box">
                <button type="button" class="credit-modal-close" aria-label="بستن">&times;</button>
                <div id="credit-modal-content"></div>
            </div>
        </div>
        <?php
    } else {
        echo "<p style='color:green'>اعتبار شما فعال است ✅</p>";
    }
}

    /*--------------------------------------------------------------
    # Scripts
    --------------------------------------------------------------*/

    public function enqueue_scripts() {
    if (is_account_page()) {
        wp_enqueue_script('credit-script', plugin_dir_url(__FILE__) . 'assets/script.js', ['jquery'], '2.0', true);
        
        // چک کن که آیا فلگ فعاله
        $from_payment = get_user_meta(get_current_user_id(), '_show_verification_modal', true);
        
        wp_localize_script('credit-script', 'credit_ajax', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('credit_nonce'),
            'account_page' => wc_get_account_endpoint_url('my-credit')
        ]);
        
        // متغیر جداگانه برای فلگ
        wp_localize_script('credit-script', 'from_payment', $from_payment);
    }
}

    /*--------------------------------------------------------------
    # OTP Management
    --------------------------------------------------------------*/
    
    private function generate_otp($length = 5) {
        return random_int(10000, 99999);
    }
    
    private function save_otp($user_id, $phone, $otp) {
        $data = [
            'phone' => $phone,
            'otp' => $otp,
            'time' => time(),
            'attempts' => 0
        ];
        set_transient('otp_' . $user_id, $data, 5 * MINUTE_IN_SECONDS);
    }
    
    private function get_otp_data($user_id) {
        return get_transient('otp_' . $user_id);
    }
    
    private function delete_otp($user_id) {
        delete_transient('otp_' . $user_id);
    }
    
    public function handle_send_otp() {
        
        check_ajax_referer('credit_nonce', 'nonce');
        
        if (!is_user_logged_in()) {
            wp_send_json_error('ابتدا وارد شوید');
        }
        
        $user_id = get_current_user_id();
        $phone = sanitize_text_field($_POST['phone']);
        
        if (!preg_match('/^09[0-9]{9}$/', $phone)) {
            wp_send_json_error('شماره موبایل معتبر نیست');
        }
        
        // چک کن که کاربر مجاز به بررسی هست
        if (!$this->can_proceed_verification($user_id)) {
            wp_send_json_error('لطفا ابتدا هزینه بررسی را پرداخت کنید');
        }
        
        $attempts = get_transient('otp_attempts_' . $user_id) ?: 0;
        if ($attempts >= 3) {
            wp_send_json_error('تعداد درخواست‌های شما بیش از حد مجاز است');
        }
        
        $otp = $this->generate_otp(5);
        $this->save_otp($user_id, $phone, $otp);
        set_transient('otp_attempts_' . $user_id, $attempts + 1, HOUR_IN_SECONDS);
        
        $ippanel = new IPPanel_Simple_SMS(
            IPPANEL_API_KEY,
            IPPANEL_SENDER,
            IPPANEL_PATTERN_CODE,
            IPPANEL_PATTERN_VAR
        );
        
        $site_name = get_bloginfo('name');
        $result = $ippanel->send_otp($phone, $otp, $site_name);
        
        if ($result['success']) {
            wp_send_json_success('کد تایید ارسال شد');
        } else {
            $this->delete_otp($user_id);
            wp_send_json_error('خطا در ارسال پیامک: ' . $result['error']);
        }
    }
    
    public function handle_verify_otp() {
        
        check_ajax_referer('credit_nonce', 'nonce');
        
        if (!is_user_logged_in()) {
            wp_send_json_error('ابتدا وارد شوید');
        }
        
        $user_id = get_current_user_id();
        $input_otp = sanitize_text_field($_POST['otp_code']);
        
        $otp_data = $this->get_otp_data($user_id);
        
        if (!$otp_data) {
            wp_send_json_error('کد منقضی شده یا درخواست نامعتبر');
        }
        
        if ($otp_data['attempts'] >= 3) {
            $this->delete_otp($user_id);
            wp_send_json_error('تعداد تلاش‌های ناموفق بیش از حد مجاز');
        }
        
        $otp_data['attempts']++;
        set_transient('otp_' . $user_id, $otp_data, 5 * MINUTE_IN_SECONDS);
        
        if ($otp_data['otp'] != $input_otp) {
            wp_send_json_error('کد وارد شده صحیح نیست');
        }
        
        set_transient('verified_phone_' . $user_id, $otp_data['phone'], HOUR_IN_SECONDS);
        $this->delete_otp($user_id);
        
        wp_send_json_success('شماره با موفقیت تأیید شد');
    }
    
    public function handle_credit_verification() {
        
        check_ajax_referer('credit_nonce', 'nonce');
        
        if (!is_user_logged_in()) {
            wp_send_json_error('ابتدا وارد شوید');
        }
        
        $user_id = get_current_user_id();
        $national_code = sanitize_text_field($_POST['national_code']);
        
        // چک کن که شماره تأیید شده باشه
        $verified_phone = get_transient('verified_phone_' . $user_id);
        if (!$verified_phone) {
            wp_send_json_error('ابتدا شماره موبایل خود را تأیید کنید');
        }
        
        // چک کن که کاربر مجاز به بررسی هست
        if (!$this->can_proceed_verification($user_id)) {
            wp_send_json_error('لطفا ابتدا هزینه بررسی را پرداخت کنید');
        }
        
        $status = get_user_meta($user_id, '_credit_status', true);
        if ($status === 'approved') {
            wp_send_json_error('قبلاً اعتبار دریافت کرده‌اید');
        }
        
        if (!$this->validate_national_code($national_code)) {
            wp_send_json_error('کد ملی معتبر نیست');
        }
        
        $phone = $verified_phone;
        if (substr($phone, 0, 2) === '09') {
            $phone = '98' . substr($phone, 1);
        }
        
        $jibit = new Jibit_API(JIBIT_API_KEY, JIBIT_SECRET_KEY);
        $result = $jibit->verify_national_mobile($national_code, $phone);
        
        if (!$result['success']) {
            wp_send_json_error('خطا در ارتباط با سرویس اعتبارسنجی');
        }
        
        if (!$result['matched']) {
            // بررسی ناموفق بود، یکی از تعداد مجاز رو کم کن
            $this->decrease_verification_count($user_id);
            wp_send_json_error('کد ملی و شماره موبایل متعلق به یک شخص نیستند');
        }
        
        // بررسی موفق بود
        update_user_meta($user_id, '_credit_balance', self::CREDIT_AMOUNT);
        update_user_meta($user_id, '_credit_status', 'approved');
        update_user_meta($user_id, '_national_code', $national_code);
        update_user_meta($user_id, '_credit_verified_at', current_time('mysql'));
        update_user_meta($user_id, '_verified_phone', $verified_phone);
        
        delete_transient('verified_phone_' . $user_id);
        
        wp_send_json_success('اعتبار با موفقیت فعال شد');
    }

    /*--------------------------------------------------------------
    # National Code Validation
    --------------------------------------------------------------*/

    private function validate_national_code($code) {
        if (!preg_match('/^\d{10}$/', $code)) return false;

        for ($i = 0; $i < 10; $i++) {
            if (preg_match('/^' . $i . '{10}$/', $code)) return false;
        }

        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((10 - $i) * intval(substr($code, $i, 1)));
        }

        $remainder = $sum % 11;
        $check = intval(substr($code, 9, 1));

        return ($remainder < 2 && $check == $remainder) ||
               ($remainder >= 2 && $check == (11 - $remainder));
    }

    /*--------------------------------------------------------------
    # Apply Credit in Cart
    --------------------------------------------------------------*/

    public function apply_credit($cart) {
        if (is_admin() || !is_user_logged_in()) return;

        $user_id = get_current_user_id();
        $credit = (int) get_user_meta($user_id, '_credit_balance', true);
        $total = $cart->get_subtotal();

        if ($credit <= 0) return;

        $discount = min($credit, $total);
        $cart->add_fee('استفاده از اعتبار', -$discount);
    }

    /*--------------------------------------------------------------
    # Deduct After Order
    --------------------------------------------------------------*/

    public function deduct_credit($order_id) {
        $order = wc_get_order($order_id);
        $user_id = $order->get_user_id();

        foreach ($order->get_fees() as $fee) {
            if ($fee->get_name() === 'استفاده از اعتبار') {
                $used = abs($fee->get_total());
                $current_credit = (int) get_user_meta($user_id, '_credit_balance', true);
                update_user_meta($user_id, '_credit_balance', max(0, $current_credit - $used));
            }
        }
    }
    
    // ===== مورد 2: تابع محدود کردن روش‌های پرداخت =====
    public function restrict_payment_gateways($available_gateways) {
    if (!is_checkout()) {
        return $available_gateways;
    }
    
    // چک کن که محصول استعلام توی سبد خرید هست
    $product_id = get_option('credit_verification_product_id');
    $has_verification_product = false;
    
    if (!WC()->cart) {
        return $available_gateways;
    }
    
    foreach (WC()->cart->get_cart() as $cart_item) {
        if ($cart_item['product_id'] == $product_id) {
            $has_verification_product = true;
            break;
        }
    }
    
    if ($has_verification_product) {
        // فقط درگاه‌های آنلاین رو نگه دار
        $online_gateways = [
            'wc_zibal',      // زیبال
            'zarinpal',      // زرین‌پال (اگه داری)
            'mellat',        // ملت (اگه داری)
            'saman',         // سامان (اگه داری)
            'pasargad',      // پاسارگاد (اگه داری)
            'vandar',        // وندار (اگه داری)
            'idpay'          // آیدی پی (اگه داری)
        ];
        
        foreach ($available_gateways as $gateway_id => $gateway) {
            if (!in_array($gateway_id, $online_gateways)) {
                unset($available_gateways[$gateway_id]);
            }
        }
    }
    
    return $available_gateways;
    }
    
    public function auto_complete_credit_order($order_id) {

    $order = wc_get_order($order_id);
    $verification_product_id = get_option('credit_verification_product_id');

    foreach ($order->get_items() as $item) {

        if ($item->get_product_id() == $verification_product_id) {

            if ($order->get_status() !== 'completed') {
                $order->update_status('completed');
            }

            break;
        }
    }
}
 
 
 public function redirect_after_credit_payment($return_url, $order) {

    $verification_product_id = get_option('credit_verification_product_id');

    foreach ($order->get_items() as $item) {

        if ($item->get_product_id() == $verification_product_id) {

            return wc_get_account_endpoint_url('my-credit');
        }
    }

    return $return_url;
}
 
 
 /*--------------------------------------------------------------
    # جلوگیری از اعمال کد تخفیف روی محصول استعلام
    --------------------------------------------------------------*/
    
    public function disable_coupons_for_credit_product($valid, $coupon) {
        if (!WC()->cart) {
            return $valid;
        }
        
        $product_id = get_option('credit_verification_product_id');
        
        foreach (WC()->cart->get_cart() as $cart_item) {
            if ($cart_item['product_id'] == $product_id) {
                // محصول استعلام تو سبد خرید هست → کد تخفیف ممنوع!
                wc_add_notice('امکان استفاده از کد تخفیف برای محصول "هزینه استعلام" وجود ندارد.', 'error');
                return false;
            }
        }
        
        return $valid;
    }
 
 
    
}

new WC_Installment_Credit();