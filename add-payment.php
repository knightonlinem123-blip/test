<?php
/**
 * --
 *
 * @package Aidat Yönetimi
 * @since 1.0.0
 */
defined('ABSPATH') or die('Yetkisiz Erişim');

add_action('wp_ajax_dsc_add_payment', 'dsc_handle_add_payment_ajax');

// AJAX - Ödeme Ekle
function dsc_handle_add_payment_ajax() {
    global $wpdb;
    $device_table = $wpdb->prefix . 'device_status';
    $payment_table = $wpdb->prefix . 'device_payments';

    check_ajax_referer('dsc_add_payment', 'nonce');

    // Yetki kontrolü: Admin veya özel yetkisi varsa geçsin
    if (!current_user_can('manage_options') && !dsc_user_has_permission(get_current_user_id(), 'add_payment')) {
        wp_send_json_error(['message' => 'Yetkisiz erişim.']);
    }

    $tc_kimlikno = sanitize_text_field($_POST['tc_kimlikno'] ?? '');
    $amount = floatval($_POST['amount'] ?? 0);
    $payment_type = sanitize_text_field($_POST['payment_type'] ?? 'Nakit');
    $payment_date = !empty($_POST['payment_date']) ? sanitize_text_field($_POST['payment_date']) : current_time('mysql');

    if (empty($tc_kimlikno) || $amount <= 0) {
        wp_send_json_error(['message' => 'Lütfen tutar giriniz!']);
    }

    $member = $wpdb->get_row($wpdb->prepare(
        "SELECT isim_soyisim, phone_number, is_active FROM $device_table WHERE tc_kimlikno = %s",
        $tc_kimlikno
    ));

    if (!$member || !$member->is_active) {
        wp_send_json_error(['message' => 'Pasif üyelere ödeme eklenemez!']);
    }

    $inserted = $wpdb->insert($payment_table, [
        'tc_kimlikno' => $tc_kimlikno,
        'amount' => $amount,
        'payment_type' => $payment_type,
        'payment_date' => $payment_date
    ], ['%s', '%f', '%s', '%s']);

    if ($inserted === false) {
        wp_send_json_error(['message' => 'Ödeme kaydedilemedi!']);
    }

    if (function_exists('dsc_update_member_debt_status')) {
        dsc_update_member_debt_status($tc_kimlikno);
    }

    // SMS
    // SMS Gönderimi - Yeni şablon sistemi
    if (get_option('dsc_sms_payment_enabled', '1') === '1' && !empty($member->phone_number)) {
        $kalan_borc = $wpdb->get_var($wpdb->prepare("SELECT status FROM $device_table WHERE tc_kimlikno = %s", $tc_kimlikno));
        $kalan_borc_format = dsc_format_amount($kalan_borc);
        $tutar_format = dsc_format_amount($amount);

        // Şablonları al
        $template_positive = get_option('dsc_sms_payment_template_positive', 'Sayın {isim}, {tutar} TL ödemeniz alındı. Kalan borcunuz {kalan_borc} TL.');
        $template_zero = get_option('dsc_sms_payment_template_zero', 'Sayın {isim}, {tutar} TL ödemeniz alındı. Borcunuz kapandı, teşekkürler!');

        // Yer tutucuları değiştir
        $replacements = [
            '{isim}' => $member->isim_soyisim,
            '{tutar}' => $tutar_format,
            '{kalan_borc}' => $kalan_borc_format
        ];

        if ($kalan_borc > 0) {
            $msg = strtr($template_positive, $replacements);
        } else {
            $msg = strtr($template_zero, $replacements);
        }

        if (function_exists('dsc_send_auto_sms')) {
            dsc_send_auto_sms($member->phone_number, $msg, $member->isim_soyisim);
        }
    }

    wp_send_json_success(['message' => 'Ödeme başarıyla kaydedildi!']);
}

// Modal + KAPALI DURUMU UYARISI – Admin Footer’da herkese açık
add_action('admin_footer', function () {
    $screen = get_current_screen();
    if (!$screen || $screen->id !== 'toplevel_page_device-status-checker') {
        return;
    }

    // Modül genel olarak kapalı mı?
    $module_enabled = get_option('dsc_module_add_payment', '1') === '1';

    // Kullanıcının yetkisi var mı?
    $user_has_permission = current_user_can('manage_options') || dsc_user_has_permission(get_current_user_id(), 'add_payment');
    ?>
    <!-- Ödeme Ekle Modal – Akıllı değişir -->
    <div class="modal fade" id="addPaymentModal" tabindex="-1" data-bs-backdrop="false">
        <div class="modal-dialog <?php echo ($module_enabled && $user_has_permission) ? '' : 'modal-sm modal-dialog-centered'; ?>">
            <div class="modal-content <?php echo ($module_enabled && $user_has_permission) ? '' : 'border-0'; ?>">

                <?php if (!$module_enabled): ?>
                    <!-- 1. KİLİT EKRANI: Modül tamamen kapalı (eski hali) -->
                    <div class="modal-body text-center py-3 px-6">
                        <div class="mb-4">
                            <i class="dashicons dashicons-lock text-warning" style="font-size: 30px; opacity: 0.9;"></i>
                        </div>
                        <h4 class="fw-bold text-dark mb-3">Ödeme Ekleme Devre Dışı</h4>
                        <p class="text-muted mb-4">
                            Bu özellik yöneticiniz tarafından<br>
                            <strong>geçici olarak kapatılmıştır</strong>.
                        </p>
                        <button type="button" class="btn btn-aidat-primary btn-lg px-5" data-bs-dismiss="modal">
                            Tamam
                        </button>
                    </div>

                <?php elseif (!$user_has_permission): ?>
                    <!-- 2. KİLİT EKRANI: Modül açık ama yetki yok -->
                    <div class="modal-body text-center py-3 px-6">
                        <div class="mb-4">
                            <i class="dashicons dashicons-lock text-warning" style="font-size: 30px; opacity: 0.9;"></i>
                        </div>
                        <h4 class="fw-bold text-dark mb-3">Ödeme Ekleme Yetkiniz Yok</h4>
                        <p class="text-muted mb-4">
                            Bu işlem için gerekli yetkiye sahip değilsiniz.<br>
                            <strong>Lütfen yönetici ile iletişime geçin</strong>.
                        </p>
                        <button type="button" class="btn btn-aidat-primary btn-lg px-5" data-bs-dismiss="modal">
                            Tamam
                        </button>
                    </div>

                <?php else: ?>
                    <!-- NORMAL FORM: Hem modül açık hem yetkisi var -->
                    <div class="modal-header bg-aidat-success text-white">
                        <h5 class="modal-title">Ödeme Ekle</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <form id="addPaymentForm">
                        <?php wp_nonce_field('dsc_add_payment', 'nonce'); ?>
                        <input type="hidden" name="tc_kimlikno" id="payment_tc_kimlikno">
                        <div class="modal-body">
                            <div class="alert alert-info mb-3">
                                <strong id="payment_member_name"></strong> için ödeme ekleniyor
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Ödeme Tutarı (TL) <span class="text-danger">*</span></label>
                                <input type="number" name="amount" class="form-control" step="0.01" min="0.01" required placeholder="0,00">
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Ödeme Tipi</label>
                                    <select name="payment_type" class="form-select">
                                        <option value="Nakit">Nakit</option>
                                        <option value="Banka">Banka</option>
                                        <option value="Kredi Kartı">Kredi Kartı</option>
                                        <option value="Havale/EFT">Havale/EFT</option>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Ödeme Tarihi</label>
                                    <input type="date" name="payment_date" class="form-control" value="<?php echo date('Y-m-d'); ?>">
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">İptal</button>
                            <button type="submit" class="btn btn-aidat-success fw-bold">Ödeme Ekle</button>
                        </div>
                    </form>
                <?php endif; ?>

            </div>
        </div>
    </div>
    <?php
});