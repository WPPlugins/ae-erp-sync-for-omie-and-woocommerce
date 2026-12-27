<?php
/**
 * Exclusão do plugin: só apaga o que a loja escolheu em "Ao excluir o plugin" (padrão: manter tudo).
 * config = configurações, chaves, token, log e rotinas; tudo = isso e os dados da Omie gravados nos pedidos, produtos e clientes.
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

$aeeso_cfg = get_option('woocommerce_aeeso_settings', []);
$aeeso_modo = is_array($aeeso_cfg) ? ($aeeso_cfg['ao_excluir'] ?? 'manter') : 'manter';
if (!in_array($aeeso_modo, ['config', 'tudo'], true)) return;

global $wpdb;
if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions('', [], 'aeeso');
delete_option('woocommerce_aeeso_settings');
// Opções e transients com o prefixo do plugin (a lista muda entre versões, por isso o LIKE)
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- exclusão do plugin, roda uma vez
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
    $wpdb->esc_like('aeeso_') . '%', $wpdb->esc_like('_transient_aeeso_') . '%', $wpdb->esc_like('_transient_timeout_aeeso_') . '%'));
// Pasta privada em uploads (só arquivos temporários dos anexos da NF-e)
$aeeso_up = wp_upload_dir(null, false);
if (empty($aeeso_up['error'])) {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    if (WP_Filesystem()) {
        global $wp_filesystem;
        $wp_filesystem->delete(trailingslashit($aeeso_up['basedir']) . 'ae-erp-sync-for-omie-and-woocommerce', true);
    }
}

if ($aeeso_modo === 'tudo') {
    $aeeso_like = $wpdb->esc_like('_aeeso_') . '%';
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- exclusão do plugin, roda uma vez
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $aeeso_like));
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $aeeso_like));
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $aeeso_like));
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . 'wc_orders_meta')) === $wpdb->prefix . 'wc_orders_meta') {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key LIKE %s", $aeeso_like));
    }
    // phpcs:enable
}
wp_cache_flush();
