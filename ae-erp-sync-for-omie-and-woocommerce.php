<?php
/**
 * Plugin Name:       AE ERP Sync for Omie and WooCommerce
 * Plugin URI:        https://aepress.com.br/plugins/ae-erp-sync-for-omie-and-woocommerce/
 * Description:       Connects WooCommerce to the Omie ERP: customers, products and paid orders go to Omie through a queue with automatic retries; the NF-e invoice (DANFE and XML), order stage and stock come back to the store.
 * Version:           1.0.1
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.2
 * WC tested up to:   11.3
 * Author:            AEPress
 * Author URI:        https://aepress.com.br/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ae-erp-sync-for-omie-and-woocommerce
 * Domain Path:       /languages
 */
defined('ABSPATH') || exit;

if (defined('AEESO_VERSAO')) return;

define('AEESO_VERSAO', '1.0.1');
define('AEESO_ARQUIVO', __FILE__);
define('AEESO_DIR', plugin_dir_path(__FILE__));
define('AEESO_URL', plugin_dir_url(__FILE__));
const AEESO_API = 'https://app.omie.com.br/api/v1/';
const AEESO_GRUPO = 'aeeso';
const AEESO_SITE = 'https://aepress.com.br/plugins/ae-erp-sync-for-omie-and-woocommerce/';
const AEESO_SUPORTE = 'https://wordpress.org/support/plugin/ae-erp-sync-for-omie-and-woocommerce/';

// Pedidos em tabelas próprias (HPOS) e checkout em blocos: compatível
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            $t = get_current_screen();
            if (!$t || $t->id !== 'plugins' || !current_user_can('activate_plugins')) return;
            echo '<div class="notice notice-error"><p>' . esc_html__('AE ERP Sync for Omie and WooCommerce needs WooCommerce to be active.', 'ae-erp-sync-for-omie-and-woocommerce') . '</p></div>';
        });
        return;
    }
    foreach (['funcoes', 'dados', 'fila', 'nf', 'financeiro', 'webhook', 'estoque', 'produto', 'configurar', 'produtos', 'travas', 'clientes', 'cadastros', 'nf-email', 'devolucao', 'financeiro-extra', 'admin'] as $f) require_once AEESO_DIR . 'includes/' . $f . '.php';
    add_filter('woocommerce_integrations', function ($l) {
        require_once AEESO_DIR . 'includes/class-aeeso-integracao.php';
        $l[] = 'AEESO_Integracao';
        return $l;
    });
    do_action('aeeso_carregado');
}, 20);

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($l) {
    array_unshift($l, '<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=integration&section=aeeso')) . '">' . esc_html__('Settings', 'ae-erp-sync-for-omie-and-woocommerce') . '</a>');
    return $l;
});
// Tela de Plugins: "Site do plugin" só quando veio do WordPress.org (o core já mostra o Plugin URI nos demais) e "Suporte"
add_filter('plugin_row_meta', function ($links, $file, $data = []) {
    if (plugin_basename(__FILE__) !== $file) return $links;
    if (!empty($data['slug'])) $links[] = '<a href="' . esc_url(AEESO_SITE) . '" target="_blank" rel="noopener">' . esc_html__('Plugin site', 'ae-erp-sync-for-omie-and-woocommerce') . '</a>';
    $links[] = '<a href="' . esc_url(AEESO_SUPORTE) . '" target="_blank" rel="noopener">' . esc_html__('Support', 'ae-erp-sync-for-omie-and-woocommerce') . '</a>';
    return $links;
}, 10, 3);

// Desativado: tira as rotinas recorrentes da fila (pedidos, log e configurações ficam)
register_deactivation_hook(__FILE__, function () {
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('aeeso_varredura', [], AEESO_GRUPO);
        as_unschedule_all_actions('aeeso_estoque_lote', [], AEESO_GRUPO);
    }
});
