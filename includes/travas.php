<?php
/**
 * Omie como dona de alguns dados do produto (opcional, nas configurações): estoque, dados fiscais, peso e medidas, EAN.
 * Com a trava ligada, esses campos ficam só de leitura nos produtos VINCULADOS (tela do produto, edição rápida, edição em
 * massa e importação CSV) e são atualizados pela Omie: aviso de produto alterado (webhook) e conferência de hora em hora
 * dos produtos alterados na Omie. Produto sem vínculo continua editável (é a loja que cria o cadastro dele).
 */
defined('ABSPATH') || exit;

/** Grupos que podem ser travados: [chave => rótulo]. */
function aeeso_grupos_trava(): array {
    return [
        'estoque' => __('Stock', 'ae-erp-sync-for-omie-and-woocommerce'),
        'fiscal' => __('Tax data (NCM, CEST, origin, unit, net weight)', 'ae-erp-sync-for-omie-and-woocommerce'),
        'medidas' => __('Gross weight and dimensions', 'ae-erp-sync-for-omie-and-woocommerce'),
        'ean' => 'GTIN/EAN',
    ];
}
/** Campos de aeeso_campos_omie() que a Omie mantém em cada grupo. */
function aeeso_campos_trava(): array {
    return ['fiscal' => ['ncm', 'cest', 'origem', 'unidade', 'peso_liq'], 'medidas' => ['peso', 'medidas'], 'ean' => ['ean']];
}
/** Propriedades do WooCommerce de cada grupo (revertidas se alguém mudar à mão). */
function aeeso_props_trava(): array {
    return ['estoque' => ['stock_quantity', 'manage_stock'], 'medidas' => ['weight', 'length', 'width', 'height'], 'ean' => ['global_unique_id']];
}
/** Grupos travados nas configurações. Estoque só trava com a sincronização de estoque ligada (senão ninguém o atualizaria). */
function aeeso_travas(): array {
    if (!aeeso_ativa()) return [];
    $g = array_values(array_intersect(array_keys(aeeso_grupos_trava()), array_map('strval', (array) aeeso_cfg('travar', []))));
    if (!aeeso_cfg('estoque_sync', 0)) $g = array_values(array_diff($g, ['estoque']));
    return $g;
}
/** Produto ligado a um produto da Omie (ele, o pai ou, no produto variável, alguma variação). */
function aeeso_vinculado(WC_Product $p): bool {
    if (aeeso_cod_omie($p->get_id()) !== '' || ($p->get_parent_id() && aeeso_cod_omie($p->get_parent_id()) !== '')) return true;
    if ($p->is_type('variable')) foreach ($p->get_children() as $v) if (aeeso_cod_omie((int) $v) !== '') return true;
    return false;
}
/** Grupos travados neste produto ([] = tudo editável). */
function aeeso_travas_produto(WC_Product $p): array {
    $g = aeeso_travas();
    return $g && aeeso_vinculado($p) ? $g : [];
}
/** Para o tema/outros plugins: este grupo do produto vem da Omie e não pode ser editado na loja? */
function aeeso_travado($p, string $grupo): bool {
    $p = $p instanceof WC_Product ? $p : wc_get_product((int) $p);
    return $p && in_array($grupo, aeeso_travas_produto($p), true);
}
function aeeso_txt_trava(): string { return __('Comes from Omie. Change it in Omie and the store updates by itself.', 'ae-erp-sync-for-omie-and-woocommerce'); }

/**
 * A gravação vem de uma edição manual deste produto? (tela do produto, edição rápida, em massa, variações, importação CSV).
 * Só nesses casos a trava reverte: baixa de estoque de pedido, sincronização e outras rotinas salvam normalmente.
 */
function aeeso_edicao_manual(WC_Product $p): bool {
    // phpcs:disable WordPress.Security.NonceVerification -- só identifica a tela de origem; o WordPress/WooCommerce já conferiram o nonce
    $id = $p->get_id(); $pai = $p->get_parent_id();
    $acao = sanitize_key(wp_unslash($_REQUEST['action'] ?? ''));
    $post = absint($_POST['post_ID'] ?? 0);
    $manual = false;
    if (wp_doing_ajax()) {
        if ($acao === 'inline-save') $manual = $post === $id;
        elseif ($acao === 'woocommerce_save_variations') $manual = $pai && absint($_POST['product_id'] ?? 0) === $pai;
        elseif ($acao === 'woocommerce_do_ajax_product_import') $manual = true;
    } elseif (is_admin() && !wp_doing_cron()) {
        if ($acao === 'editpost') $manual = $post && ($post === $id || $post === $pai);
        elseif (isset($_REQUEST['bulk_edit'])) { $ids = array_map('absint', (array) wp_unslash($_REQUEST['post'] ?? [])); $manual = in_array($id, $ids, true) || ($pai && in_array($pai, $ids, true)); }
    }
    // phpcs:enable
    return (bool) apply_filters('aeeso_edicao_manual', $manual, $p);
}
$aeeso_reverter = function (WC_Product $p) {
    if (!$p->get_id() || !($g = aeeso_travas_produto($p)) || !aeeso_edicao_manual($p)) return;
    $orig = $p->get_data(); $mud = $p->get_changes(); $voltou = [];
    foreach ($g as $grupo) foreach (aeeso_props_trava()[$grupo] ?? [] as $k) {
        if (!array_key_exists($k, $mud) || !array_key_exists($k, $orig) || $mud[$k] == $orig[$k] || !method_exists($p, 'set_' . $k)) continue; // phpcs:ignore Universal.Operators.StrictComparisons -- "10" e 10 são o mesmo valor
        try { $p->{'set_' . $k}($orig[$k]); $voltou[$grupo] = aeeso_grupos_trava()[$grupo]; } catch (Exception $e) { /* valor original sempre é válido */ }
    }
    if ($voltou && class_exists('WC_Admin_Meta_Boxes')) {
        /* translators: %s: list of fields */
        WC_Admin_Meta_Boxes::add_error(sprintf(__('Omie: %s not changed. These fields come from Omie: change them in Omie and the store updates by itself.', 'ae-erp-sync-for-omie-and-woocommerce'), implode(', ', $voltou)));
    }
};
add_action('woocommerce_before_product_object_save', $aeeso_reverter);
add_action('woocommerce_before_product_variation_object_save', $aeeso_reverter);

/* ================================================================ Omie → loja: dados alterados na Omie */

/** Atualiza os grupos travados do produto com os dados da Omie (substitui os da loja). */
function aeeso_aplicar_travas(int $pid, array $op): array {
    $p = wc_get_product($pid);
    if (!$p) return [];
    $campos = [];
    foreach (aeeso_travas_produto($p) as $g) $campos = array_merge($campos, aeeso_campos_trava()[$g] ?? []);
    return $campos ? aeeso_preencher_da_omie($pid, $op, $campos, true) : [];
}
function aeeso_travas_dados(): bool { return (bool) array_intersect(aeeso_travas(), array_keys(aeeso_campos_trava())); }
// Aviso de produto da Omie (webhook): consulta o cadastro e aplica
add_action('aeeso_produto_da_omie', function ($pid) {
    $p = wc_get_product((int) $pid);
    if (!$p || !aeeso_travas_dados() || !($cod = aeeso_cod_omie($p->get_id()))) return;
    $r = aeeso_req('geral/produtos', 'ConsultarProduto', ['codigo_produto' => (int) $cod], 'produto ' . $p->get_id());
    if (!$r['ok']) { if ($r['tentar_depois']) aeeso_enfileirar('produto_da_omie', [(int) $pid], 10 * MINUTE_IN_SECONDS); return; }
    if ($l = aeeso_aplicar_travas($p->get_id(), (array) $r['dados'])) aeeso_log(__('product from Omie', 'ae-erp-sync-for-omie-and-woocommerce') . ' · ' . $p->get_name(), 'ok', implode(', ', $l), 'produto ' . $p->get_id());
});
add_action('aeeso_webhook_recebido', function ($topico, $ev) {
    if (stripos((string) $topico, 'Produto') !== 0 || !aeeso_travas_dados()) return;
    $ids = aeeso_webhook_ids((array) $ev, '/^wc_product_(\d+)$/');
    if (!$ids) foreach (['codigo_produto', 'idProduto', 'nCodProd', 'id_prod'] as $k) if (!empty($ev[$k])) { $m = aeeso_mapa_produtos(); if (isset($m['omie'][(string) $ev[$k]])) $ids[] = $m['omie'][(string) $ev[$k]]; }
    // 1 min de espera: a Omie manda vários avisos seguidos do mesmo produto; a fila não duplica pendentes
    foreach (array_unique($ids) as $pid) aeeso_enfileirar('produto_da_omie', [(int) $pid], MINUTE_IN_SECONDS);
}, 10, 2);
/*
 * Conferência de hora em hora (reserva do webhook): produtos alterados na Omie desde a última conferência, 100 por página.
 * A primeira vez (trava recém-ligada) passa o catálogo inteiro, para a loja ficar igual à Omie.
 */
add_action('aeeso_varredura', function () {
    if (!aeeso_travas_dados() || aeeso_pausa_restante()) return;
    aeeso_enfileirar('alterados_lote', [1, current_time('timestamp')]);
}, 20);
add_action('aeeso_alterados_lote', function ($pag = 1, $inicio = 0) {
    if (!aeeso_travas_dados()) return;
    $desde = (int) get_option('aeeso_alterados_desde_' . aeeso_ambiente(), 0);
    $param = ['pagina' => max(1, (int) $pag), 'registros_por_pagina' => 100, 'apenas_importado_api' => 'N', 'filtrar_apenas_omiepdv' => 'N'];
    if ($desde) {
        // Margem de 10 min: relógios diferentes e alterações gravadas durante a última conferência
        $de = $desde - 10 * MINUTE_IN_SECONDS;
        $param += ['filtrar_apenas_alteracao' => 'S', 'filtrar_por_data_de' => gmdate('d/m/Y', $de), 'filtrar_por_hora_de' => gmdate('H:i:s', $de),
            'filtrar_por_data_ate' => gmdate('d/m/Y', (int) $inicio), 'filtrar_por_hora_ate' => '23:59:59'];
    }
    $r = aeeso_req('geral/produtos', 'ListarProdutos', $param, 'produtos alterados');
    if (!$r['ok']) {
        // "Não existem registros" para a página = nada alterado
        if (!$r['tentar_depois'] && preg_match('/n[aã]o existem registros|nenhum registro/iu', $r['erro'])) update_option('aeeso_alterados_desde_' . aeeso_ambiente(), (int) $inicio, false);
        elseif ($r['tentar_depois']) as_schedule_single_action(time() + max(60, aeeso_pausa_restante() + 5), 'aeeso_alterados_lote', [(int) $pag, (int) $inicio], AEESO_GRUPO);
        return;
    }
    $mapa = aeeso_mapa_produtos();
    foreach ((array) ($r['dados']['produto_servico_cadastro'] ?? []) as $op) {
        $op = (array) $op;
        $pid = $mapa['omie'][(string) ($op['codigo_produto'] ?? '')] ?? 0;
        if (!$pid || ($op['inativo'] ?? 'N') === 'S') continue;
        if ($l = aeeso_aplicar_travas((int) $pid, $op)) aeeso_log(__('product from Omie', 'ae-erp-sync-for-omie-and-woocommerce') . ' · ' . get_the_title((int) $pid), 'ok', implode(', ', $l), 'produto ' . $pid);
    }
    $tot = (int) ($r['dados']['total_de_paginas'] ?? 1);
    if ((int) $pag < $tot && (int) $pag < 100) { as_schedule_single_action(time() + 3, 'aeeso_alterados_lote', [(int) $pag + 1, (int) $inicio], AEESO_GRUPO); return; }
    update_option('aeeso_alterados_desde_' . aeeso_ambiente(), (int) $inicio, false);
}, 10, 2);
// Trava mudou nas configurações: a próxima conferência passa o catálogo inteiro
add_action('update_option_woocommerce_aeeso_settings', function ($antes, $depois) {
    $k = aeeso_campo('travar');
    if ((array) ($antes[$k] ?? []) !== (array) ($depois[$k] ?? [])) delete_option('aeeso_alterados_desde_' . aeeso_ambiente());
}, 10, 2);

/* ================================================================ Tela: campos só de leitura */

/** Seletores dos campos de cada grupo na tela do produto (o tema/outro plugin acrescenta os dele pelo filtro). */
function aeeso_seletores_trava(): array {
    return (array) apply_filters('aeeso_seletores_trava', [
        'estoque' => '#_manage_stock, #_stock',
        'fiscal' => '#_aeeso_ncm, #_aeeso_cest, #_aeeso_origem, #_aeeso_unidade, #_aeeso_peso_liq',
        'medidas' => '#_weight, #product_length, #product_width, #product_height',
        'ean' => '#_global_unique_id',
        // Variações (dentro de cada .woocommerce_variation) e edição rápida da lista
        'v_estoque' => '[name^="variable_manage_stock"], [name^="variable_stock["]',
        'v_medidas' => '[name^="variable_weight"], [name^="variable_length"], [name^="variable_width"], [name^="variable_height"]',
        'v_ean' => '[name^="variable_global_unique_id"]',
        'q_estoque' => '[name="_manage_stock"], [name="_stock"]',
        'q_medidas' => '[name="_weight"], [name="_length"], [name="_width"], [name="_height"]',
    ]);
}
/** Dados para o admin.js (só na tela do produto e na lista). */
function aeeso_js_travas(): array {
    $t = get_current_screen();
    if (!$t || !in_array($t->id, ['product', 'edit-product'], true) || !aeeso_travas()) return [];
    $prod = [];
    if ($t->id === 'product') { global $post; $p = $post ? wc_get_product($post->ID) : null; $prod = $p ? aeeso_travas_produto($p) : []; }
    return ['travas' => $prod, 'travaSel' => aeeso_seletores_trava(), 'travaTxt' => aeeso_txt_trava()];
}
// Cada variação vinculada diz o que está travado nela (o admin.js trava ao carregar as variações)
add_action('woocommerce_variation_options', function ($i, $dados, $var) {
    $v = wc_get_product($var->ID);
    if ($v && ($g = aeeso_travas_produto($v))) echo '<span hidden data-aeeso-travas="' . esc_attr(implode(',', $g)) . '"></span>';
}, 10, 3);
// Lista de produtos: a edição rápida sabe o que está travado em cada linha
add_action('manage_product_posts_custom_column', function ($col, $pid) {
    if ($col !== 'aeeso' || !($p = wc_get_product($pid)) || !($g = aeeso_travas_produto($p))) return;
    echo '<span hidden data-aeeso-travas="' . esc_attr(implode(',', $g)) . '"></span>';
}, 20, 2);
