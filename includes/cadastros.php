<?php
/**
 * Cadastros ligados à Omie: kit no produto, vendedor no cupom e NCM validado na tabela da Omie (com busca pela descrição).
 */
defined('ABSPATH') || exit;

/* ================================================================ NCM na tabela da Omie */

/**
 * Consulta o NCM na tabela da Omie (cache: 30 dias se existe, 1 dia se não existe).
 * Retorna ['ok' => bool, 'descricao' => string] ou null quando não deu para consultar (sem chaves, Omie fora do ar).
 */
function aeeso_ncm_info(string $ncm): ?array {
    $d = (string) preg_replace('/\D/', '', $ncm);
    if (strlen($d) !== 8 || !aeeso_tem_credenciais()) return null;
    $fmt = substr($d, 0, 4) . '.' . substr($d, 4, 2) . '.' . substr($d, 6, 2);
    $k = 'aeeso_ncm_' . $d;
    $c = get_transient($k);
    if (is_array($c)) return $c;
    $r = aeeso_req('produtos/ncm', 'ConsultarNCM', ['cCodigo' => $fmt], 'ncm ' . $fmt);
    if ($r['ok'] && !empty($r['dados']['cDescricao'])) $res = ['ok' => true, 'descricao' => (string) $r['dados']['cDescricao']];
    elseif (!$r['ok'] && preg_match('/n[aã]o cadastrad|n[aã]o encontrad/iu', $r['erro'])) $res = ['ok' => false, 'descricao' => ''];
    else return null;
    set_transient($k, $res, $res['ok'] ? 30 * DAY_IN_SECONDS : DAY_IN_SECONDS);
    return $res;
}
/** Produtos do pedido com NCM que não existe na tabela da Omie: [id fiscal => "nome (NCM)"]. */
function aeeso_ncm_inexistentes(WC_Order $o): array {
    if (!aeeso_cfg('validar_ncm', 1)) return [];
    $l = [];
    foreach ($o->get_items() as $it) {
        $p = $it->get_product();
        if (!$p) continue;
        $fid = aeeso_id_fiscal($p);
        $ncm = (string) aeeso_fiscal($fid)['ncm'];
        $i = aeeso_ncm_info($ncm);
        if ($i && !$i['ok']) $l[$fid] = get_the_title($fid) . ' (' . $ncm . ')';
    }
    return $l;
}
// Consulta e busca de NCM na tela do produto
add_action('wp_ajax_aeeso_ncm', function () {
    check_ajax_referer('aeeso_ncm');
    if (!current_user_can('edit_products')) wp_send_json_error([], 403);
    $busca = trim(sanitize_text_field(wp_unslash($_POST['busca'] ?? '')));
    if ($busca !== '' && !preg_match('/^\d/', $busca)) {
        if (mb_strlen($busca) < 3) wp_send_json_success(['lista' => []]);
        $k = 'aeeso_ncmb_' . md5(mb_strtolower($busca));
        $lista = get_transient($k);
        if (!is_array($lista)) {
            $r = aeeso_req('produtos/ncm', 'ListarNCM', ['nPagina' => 1, 'nRegPorPagina' => 30, 'cDescricao' => '%' . $busca . '%', 'cOrdenarPor' => 'CODIGO'], 'ncm busca');
            if (!$r['ok']) wp_send_json_error(['msg' => aeeso_dica_erro($r['erro'])]);
            $lista = array_values(array_map(fn($n) => ['c' => (string) $n['cCodigo'], 'd' => (string) $n['cDescricao']], array_filter((array) ($r['dados']['listaNCM'] ?? []), fn($n) => empty($n['cEX']))));
            set_transient($k, $lista, 7 * DAY_IN_SECONDS);
        }
        wp_send_json_success(['lista' => array_values((array) $lista)]);
    }
    $i = aeeso_ncm_info(sanitize_text_field(wp_unslash($_POST['ncm'] ?? '')));
    if ($i === null) wp_send_json_success(['estado' => 'desconhecido']);
    wp_send_json_success(['estado' => $i['ok'] ? 'ok' : 'inexistente', 'descricao' => $i['descricao']]);
});

/* ================================================================ Kit (produto) */

function aeeso_campos_kit_ativos(): bool { return (bool) apply_filters('aeeso_campos_kit', true); }
add_filter('woocommerce_product_data_tabs', function ($t) {
    if (!aeeso_campos_kit_ativos()) return $t;
    $t['aeeso-kit'] = ['label' => __('Kit (Omie)', 'ae-erp-sync-for-omie-and-woocommerce'), 'target' => 'aeeso_kit_painel', 'class' => ['show_if_simple'], 'priority' => 76];
    return $t;
});
add_action('woocommerce_product_data_panels', function () {
    if (!aeeso_campos_kit_ativos()) return;
    global $post;
    $id = (int) $post->ID;
    $itens = (array) get_post_meta($id, '_aeeso_kit_itens', true);
    echo '<div id="aeeso_kit_painel" class="panel woocommerce_options_panel hidden"><div class="options_group">';
    wp_nonce_field('aeeso_kit', 'aeeso_kit_nonce');
    woocommerce_wp_checkbox(['id' => '_aeeso_kit', 'label' => __('Kit in Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'value' => get_post_meta($id, '_aeeso_kit', true) ?: 'no',
        'description' => __('This product goes to Omie as a kit (type KT): when it is invoiced, Omie takes the stock of each item below. Leave unticked if in Omie the kit is a normal product with its own stock.', 'ae-erp-sync-for-omie-and-woocommerce')]);
    echo '<div class="aeeso-kit-itens"><p class="form-field"><label>' . esc_html__('Kit items', 'ae-erp-sync-for-omie-and-woocommerce') . '</label></p><table class="widefat"><thead><tr><th>' . esc_html__('Product', 'ae-erp-sync-for-omie-and-woocommerce') . '</th><th style="width:110px">' . esc_html__('Quantity', 'ae-erp-sync-for-omie-and-woocommerce') . '</th><th style="width:40px"></th></tr></thead><tbody class="js-aeeso-kit-linhas">';
    $linha = function ($pid, $qtd) {
        $p = $pid ? wc_get_product($pid) : null;
        return '<tr><td><select class="wc-product-search" style="width:100%" name="aeeso_kit_id[]" data-placeholder="' . esc_attr__('Search for a product…', 'ae-erp-sync-for-omie-and-woocommerce') . '" data-action="woocommerce_json_search_products_and_variations" data-allow_clear="true">'
            . ($p ? '<option value="' . (int) $pid . '" selected>' . esc_html(wp_strip_all_tags($p->get_formatted_name())) . '</option>' : '') . '</select></td>'
            . '<td><input type="number" name="aeeso_kit_qtd[]" min="0.001" step="any" value="' . esc_attr((string) ($qtd ?: 1)) . '" style="width:100%"></td>'
            . '<td><button type="button" class="button-link js-aeeso-kit-tirar" aria-label="' . esc_attr__('Remove', 'ae-erp-sync-for-omie-and-woocommerce') . '">×</button></td></tr>';
    };
    foreach ($itens as $i) if (!empty($i['id'])) echo $linha((int) $i['id'], (float) ($i['qtd'] ?? 1)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- linha montada com escape
    echo '</tbody></table><p><button type="button" class="button js-aeeso-kit-mais" data-modelo="' . esc_attr($linha(0, 1)) . '">' . esc_html__('Add item', 'ae-erp-sync-for-omie-and-woocommerce') . '</button></p>'
        . '<p class="description">' . esc_html__('Items without NCM block the kit from going to Omie. Variations count as their own products when "Send variations as separate products" is on.', 'ae-erp-sync-for-omie-and-woocommerce') . '</p></div>';
    echo '</div></div>';
});
add_action('woocommerce_admin_process_product_object', function (WC_Product $p) {
    if (!aeeso_campos_kit_ativos() || !isset($_POST['aeeso_kit_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['aeeso_kit_nonce'])), 'aeeso_kit')) return;
    if (!current_user_can('edit_product', $p->get_id())) return;
    $kit = !empty($_POST['_aeeso_kit']) ? 'yes' : 'no';
    $ids = array_map('absint', (array) wp_unslash($_POST['aeeso_kit_id'] ?? []));
    $qtds = array_map(fn($q) => (float) str_replace(',', '.', sanitize_text_field((string) $q)), (array) wp_unslash($_POST['aeeso_kit_qtd'] ?? [])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cada item é sanitizado no array_map
    $itens = [];
    foreach ($ids as $n => $cid) {
        if (!$cid || $cid === $p->get_id() || ($qtds[$n] ?? 0) <= 0) continue;
        $itens[$cid] = ['id' => $cid, 'qtd' => round(($itens[$cid]['qtd'] ?? 0) + $qtds[$n], 3)];
    }
    if ($kit === 'yes' && !$itens) { WC_Admin_Meta_Boxes::add_error(__('Omie: a kit needs at least one item.', 'ae-erp-sync-for-omie-and-woocommerce')); $kit = 'no'; }
    $p->update_meta_data('_aeeso_kit', $kit);
    $p->update_meta_data('_aeeso_kit_itens', array_values($itens));
});

/* ================================================================ Vendedor no cupom */

add_action('woocommerce_coupon_options', function ($cid) {
    $v = aeeso_listas()['vendedores'] ?? [];
    if (!$v) return;
    woocommerce_wp_select(['id' => 'aeeso_vendedor', 'label' => __('Seller in Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'value' => (string) get_post_meta($cid, aeeso_mk('_aeeso_vendedor'), true),
        'options' => ['' => __('— default seller —', 'ae-erp-sync-for-omie-and-woocommerce')] + array_map(fn($n) => $n, $v), 'desc_tip' => true,
        'description' => __('Orders that use this coupon go to Omie with this seller (for commission reports). Useful for representative coupons.', 'ae-erp-sync-for-omie-and-woocommerce')]);
}, 20);
add_action('woocommerce_coupon_options_save', function ($cid) {
    if (!isset($_POST['woocommerce_meta_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data')) return;
    if (!current_user_can('edit_post', $cid)) return;
    $v = (string) absint(wp_unslash($_POST['aeeso_vendedor'] ?? 0));
    if ($v !== '0' && isset((aeeso_listas()['vendedores'] ?? [])[$v])) update_post_meta($cid, aeeso_mk('_aeeso_vendedor'), $v);
    else delete_post_meta($cid, aeeso_mk('_aeeso_vendedor'));
});
