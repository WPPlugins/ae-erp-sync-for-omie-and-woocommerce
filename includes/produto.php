<?php
/**
 * Aba "Omie" no produto: NCM, CEST, origem, unidade e peso líquido (dados que a nota fiscal exige).
 * Loja com cadastro fiscal próprio desliga com add_filter('aeeso_campos_produto', '__return_false') e entrega os
 * dados pelo filtro aeeso_fiscal_produto.
 */
defined('ABSPATH') || exit;

function aeeso_origens(): array {
    return [
        '0' => __('0 · Domestic', 'ae-erp-sync-for-omie-and-woocommerce'),
        '1' => __('1 · Foreign, direct import', 'ae-erp-sync-for-omie-and-woocommerce'),
        '2' => __('2 · Foreign, bought in the domestic market', 'ae-erp-sync-for-omie-and-woocommerce'),
        '3' => __('3 · Domestic, import content above 40% and up to 70%', 'ae-erp-sync-for-omie-and-woocommerce'),
        '4' => __('4 · Domestic, basic production processes', 'ae-erp-sync-for-omie-and-woocommerce'),
        '5' => __('5 · Domestic, import content up to 40%', 'ae-erp-sync-for-omie-and-woocommerce'),
        '6' => __('6 · Foreign, direct import, no domestic equivalent (CAMEX)', 'ae-erp-sync-for-omie-and-woocommerce'),
        '7' => __('7 · Foreign, domestic market, no domestic equivalent (CAMEX)', 'ae-erp-sync-for-omie-and-woocommerce'),
        '8' => __('8 · Domestic, import content above 70%', 'ae-erp-sync-for-omie-and-woocommerce'),
    ];
}
function aeeso_unidades(): array {
    return ['UN' => 'UN', 'CX' => 'CX', 'PCT' => 'PCT', 'KG' => 'KG', 'G' => 'G', 'L' => 'L', 'ML' => 'ML', 'FD' => 'FD', 'DZ' => 'DZ', 'PAR' => 'PAR', 'KIT' => 'KIT', 'M' => 'M'];
}
function aeeso_campos_produto_ativos(): bool { return (bool) apply_filters('aeeso_campos_produto', true); }

add_filter('woocommerce_product_data_tabs', function ($t) {
    if (!aeeso_campos_produto_ativos()) return $t;
    $t['aeeso'] = ['label' => __('Omie (tax)', 'ae-erp-sync-for-omie-and-woocommerce'), 'target' => 'aeeso_produto', 'class' => [], 'priority' => 75];
    return $t;
});
add_action('woocommerce_product_data_panels', function () {
    if (!aeeso_campos_produto_ativos()) return;
    global $post;
    $id = (int) $post->ID;
    echo '<div id="aeeso_produto" class="panel woocommerce_options_panel hidden"><div class="options_group">';
    wp_nonce_field('aeeso_produto', 'aeeso_produto_nonce');
    woocommerce_wp_text_input(['id' => '_aeeso_ncm', 'label' => __('NCM', 'ae-erp-sync-for-omie-and-woocommerce'), 'placeholder' => '0000.00.00', 'desc_tip' => true,
        'description' => __('Required to issue the invoice. 8 digits. Without NCM the order is not sent to Omie and the store shows which product to fix.', 'ae-erp-sync-for-omie-and-woocommerce'),
        'custom_attributes' => ['inputmode' => 'numeric', 'maxlength' => 10, 'data-aeeso-mascara' => 'ncm'], 'value' => get_post_meta($id, '_aeeso_ncm', true)]);
    woocommerce_wp_text_input(['id' => '_aeeso_cest', 'label' => __('CEST', 'ae-erp-sync-for-omie-and-woocommerce'), 'placeholder' => '00.000.00', 'desc_tip' => true,
        'description' => __('7 digits. Only for products under tax substitution (ICMS-ST).', 'ae-erp-sync-for-omie-and-woocommerce'),
        'custom_attributes' => ['inputmode' => 'numeric', 'maxlength' => 9, 'data-aeeso-mascara' => 'cest'], 'value' => get_post_meta($id, '_aeeso_cest', true)]);
    woocommerce_wp_select(['id' => '_aeeso_origem', 'label' => __('Origin', 'ae-erp-sync-for-omie-and-woocommerce'), 'options' => aeeso_origens(), 'value' => get_post_meta($id, '_aeeso_origem', true) ?: '0']);
    woocommerce_wp_select(['id' => '_aeeso_unidade', 'label' => __('Unit', 'ae-erp-sync-for-omie-and-woocommerce'), 'options' => aeeso_unidades(), 'value' => get_post_meta($id, '_aeeso_unidade', true) ?: 'UN']);
    woocommerce_wp_text_input(['id' => '_aeeso_peso_liq', 'label' => __('Net weight (kg)', 'ae-erp-sync-for-omie-and-woocommerce'), 'placeholder' => '0,000', 'desc_tip' => true,
        'description' => __('Without packaging. Empty = uses the product weight.', 'ae-erp-sync-for-omie-and-woocommerce'),
        'custom_attributes' => ['inputmode' => 'decimal', 'maxlength' => 9, 'data-aeeso-mascara' => 'peso'], 'value' => get_post_meta($id, '_aeeso_peso_liq', true)]);
    echo '</div></div>';
});
/** Valida e grava (servidor). Campo inválido não é gravado e a equipe vê o aviso no topo do produto. */
add_action('woocommerce_admin_process_product_object', function (WC_Product $p) {
    if (!aeeso_campos_produto_ativos() || !isset($_POST['aeeso_produto_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['aeeso_produto_nonce'])), 'aeeso_produto')) return;
    if (!current_user_can('edit_product', $p->get_id())) return;
    // Dados fiscais vindos da Omie (trava ligada): a tela não grava
    if (aeeso_travado($p, 'fiscal')) return;
    $txt = fn($k) => isset($_POST[$k]) ? trim(sanitize_text_field(wp_unslash($_POST[$k]))) : null;
    $erros = [];
    if (($v = $txt('_aeeso_ncm')) !== null) {
        $d = (string) preg_replace('/\D/', '', $v);
        if ($v === '') $p->delete_meta_data('_aeeso_ncm');
        elseif (strlen($d) !== 8) $erros[] = __('NCM must have 8 digits (e.g. 1806.32.10).', 'ae-erp-sync-for-omie-and-woocommerce');
        else $p->update_meta_data('_aeeso_ncm', substr($d, 0, 4) . '.' . substr($d, 4, 2) . '.' . substr($d, 6, 2));
    }
    if (($v = $txt('_aeeso_cest')) !== null) {
        $d = (string) preg_replace('/\D/', '', $v);
        if ($v === '') $p->delete_meta_data('_aeeso_cest');
        elseif (strlen($d) !== 7) $erros[] = __('CEST must have 7 digits (e.g. 17.001.00).', 'ae-erp-sync-for-omie-and-woocommerce');
        else $p->update_meta_data('_aeeso_cest', substr($d, 0, 2) . '.' . substr($d, 2, 3) . '.' . substr($d, 5, 2));
    }
    if (($v = $txt('_aeeso_origem')) !== null) { if (isset(aeeso_origens()[$v])) $p->update_meta_data('_aeeso_origem', $v); else $erros[] = __('Invalid origin.', 'ae-erp-sync-for-omie-and-woocommerce'); }
    if (($v = $txt('_aeeso_unidade')) !== null) { if (isset(aeeso_unidades()[$v])) $p->update_meta_data('_aeeso_unidade', $v); else $erros[] = __('Invalid unit.', 'ae-erp-sync-for-omie-and-woocommerce'); }
    if (($v = $txt('_aeeso_peso_liq')) !== null) {
        $n = str_replace(',', '.', $v);
        if ($v === '') $p->delete_meta_data('_aeeso_peso_liq');
        elseif (!is_numeric($n) || $n < 0 || $n > 1000) $erros[] = __('Invalid net weight (kg, from 0 to 1000).', 'ae-erp-sync-for-omie-and-woocommerce');
        else $p->update_meta_data('_aeeso_peso_liq', (string) round((float) $n, 3));
    }
    foreach ($erros as $e) WC_Admin_Meta_Boxes::add_error(__('Omie:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . $e);
});
