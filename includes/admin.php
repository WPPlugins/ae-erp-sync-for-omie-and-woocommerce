<?php
/**
 * Painel: bloco Omie no pedido (status, nº, etapa, NF e a ação certa para cada situação), coluna na lista de pedidos,
 * tela WooCommerce → Omie (passo a passo, status, listas da Omie, webhook, pedidos com erro e log).
 */
defined('ABSPATH') || exit;

/**
 * Situação do pedido na Omie, pronta para exibir:
 * ['rotulo', 'tipo' (ok|info|erro|neutro), 'sub' (lista de HTML seguro), 'erro', 'ncm' (HTML seguro), 'botao' => ['texto','url','title'] | null].
 * Null quando a integração está desligada e o pedido nunca foi para a Omie.
 */
function aeeso_resumo_pedido(WC_Order $o): ?array {
    $st = (string) $o->get_meta('_aeeso_status');
    if (!$st && !aeeso_ativa()) return null;
    $rot = [
        'integrado' => [__('Integrated', 'ae-erp-sync-for-omie-and-woocommerce'), 'info'], 'faturado' => [__('Invoiced', 'ae-erp-sync-for-omie-and-woocommerce'), 'ok'],
        'cancelado' => [__('Cancelled', 'ae-erp-sync-for-omie-and-woocommerce'), 'neutro'], 'cancelado_omie' => [__('Cancelled in Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'erro'],
        'erro' => [__('Error', 'ae-erp-sync-for-omie-and-woocommerce'), 'erro'],
    ][$st] ?? [__('Not integrated', 'ae-erp-sync-for-omie-and-woocommerce'), 'neutro'];
    $sub = [];
    /* translators: %s: Omie order number */
    if ($n = $o->get_meta('_aeeso_numero')) $sub[] = esc_html(sprintf(__('order no. %s', 'ae-erp-sync-for-omie-and-woocommerce'), $n));
    if (!aeeso_pedido_no_ambiente($o)) $sub[] = esc_html__('other environment or imported history: not sent by this store', 'ae-erp-sync-for-omie-and-woocommerce');
    elseif ($o->get_meta('_aeeso_ambiente') === 'teste') $sub[] = esc_html__('test environment', 'ae-erp-sync-for-omie-and-woocommerce');
    /* translators: %s: order stage in Omie */
    if (($et = (string) $o->get_meta('_aeeso_etapa')) && strpos($et, '|') !== false) { [$ec, $ed] = explode('|', $et, 2); $sub[] = esc_html(sprintf(__('stage: %s', 'ae-erp-sync-for-omie-and-woocommerce'), $ed ?: $ec)); }
    $na_omie = (bool) $o->get_meta('_aeeso_pedido');
    $vivo = !in_array($st, ['cancelado', 'cancelado_omie'], true);
    $trib = (array) $o->get_meta('_aeeso_tributos');
    if (!empty($trib['ibs']) || !empty($trib['cbs'])) $sub[] = esc_html(sprintf(
        /* translators: 1: IBS amount, 2: CBS amount */
        __('IBS %1$s · CBS %2$s', 'ae-erp-sync-for-omie-and-woocommerce'), html_entity_decode(wp_strip_all_tags(wc_price($trib['ibs'] ?? 0)), ENT_QUOTES, 'UTF-8'), html_entity_decode(wp_strip_all_tags(wc_price($trib['cbs'] ?? 0)), ENT_QUOTES, 'UTF-8')));
    if ($o->get_meta('_aeeso_nf_chave')) {
        $sub[] = esc_html(sprintf('NF %s', $o->get_meta('_aeeso_nf_numero'))) . ': <a href="' . esc_url(aeeso_nf_url($o, 'pdf')) . '">DANFE</a> · <a href="' . esc_url(aeeso_nf_url($o, 'xml')) . '">XML</a>';
    } elseif ($na_omie && $vivo) $sub[] = esc_html__('no invoice yet', 'ae-erp-sync-for-omie-and-woocommerce');
    // Uma ação por situação: com erro → tentar de novo; já na Omie → atualizar; pago e fora da Omie → enviar
    $botao = null;
    if (aeeso_ativa() && $vivo && aeeso_pedido_no_ambiente($o)) {
        $url = wp_nonce_url(admin_url('admin-post.php?action=aeeso_reenviar&pedido=' . $o->get_id()), 'aeeso_reenviar_' . $o->get_id());
        if ($st === 'erro' && ($na_omie || $o->has_status(aeeso_status_enviar()))) $botao = ['texto' => __('Retry', 'ae-erp-sync-for-omie-and-woocommerce'), 'url' => $url, 'title' => ''];
        elseif ($na_omie) $botao = ['texto' => __('Refresh from Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'url' => $url, 'title' => __('Fetches the status, stage and invoice of this order from Omie', 'ae-erp-sync-for-omie-and-woocommerce')];
        elseif ($o->has_status(aeeso_status_enviar())) $botao = ['texto' => __('Send to Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'url' => $url, 'title' => ''];
        /* translators: %s: store order statuses */
        elseif (!$st && !$o->has_status(array_merge(aeeso_status_cancelar(), ['cancelled', 'refunded', 'failed']))) $sub[] = esc_html(sprintf(__('goes to Omie when the status is %s', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_nomes_status(aeeso_status_enviar())));
    }
    foreach (aeeso_devolucoes($o) as $d) {
        if (!empty($d['chave'])) $sub[] = esc_html(sprintf(
            /* translators: %s: return invoice number */
            __('return NF %s', 'ae-erp-sync-for-omie-and-woocommerce'), $d['nf'])) . ': <a href="' . esc_url(aeeso_url_nf_dev($o, (int) $d['id'], 'pdf')) . '">DANFE</a> · <a href="' . esc_url(aeeso_url_nf_dev($o, (int) $d['id'], 'xml')) . '">XML</a>';
        elseif (($d['status'] ?? '') === 'erro') $sub[] = '<a href="' . esc_url(aeeso_url_devolucao($o)) . '">' . esc_html__('return invoice not issued · see', 'ae-erp-sync-for-omie-and-woocommerce') . '</a>';
        else $sub[] = esc_html__('return invoice being issued', 'ae-erp-sync-for-omie-and-woocommerce');
    }
    $erro = $st === 'erro' ? (string) $o->get_meta('_aeeso_erro') : '';
    $extra = aeeso_pode_devolver($o) ? ['texto' => __('Generate return invoice', 'ae-erp-sync-for-omie-and-woocommerce'), 'url' => aeeso_url_devolucao($o), 'title' => __('For goods that came back after the 24 hours in which the invoice can be cancelled. Total or partial.', 'ae-erp-sync-for-omie-and-woocommerce')] : null;
    return ['rotulo' => $rot[0], 'tipo' => $rot[1], 'sub' => $sub, 'erro' => $erro, 'ncm' => $erro ? aeeso_links_ncm($o) : '', 'botao' => $botao, 'extra' => $extra];
}

/* ================================================================ Pedido: caixa lateral */

add_action('add_meta_boxes', function () {
    if (!apply_filters('aeeso_metabox', true)) return;
    $tela = function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'shop_order';
    add_meta_box('aeeso', 'Omie', function ($obj) {
        $o = $obj instanceof WC_Order ? $obj : wc_get_order($obj->ID ?? 0);
        $r = $o ? aeeso_resumo_pedido($o) : null;
        if (!$r) { echo '<p>' . esc_html__('Integration off.', 'ae-erp-sync-for-omie-and-woocommerce') . ' <a href="' . esc_url(aeeso_url_config()) . '">' . esc_html__('Set up', 'ae-erp-sync-for-omie-and-woocommerce') . '</a></p>'; return; }
        echo '<p><span class="aeeso-st aeeso-st--' . esc_attr($r['tipo']) . '"' . ($r['erro'] ? ' title="' . esc_attr($r['erro']) . '"' : '') . '>' . esc_html($r['rotulo']) . '</span></p>';
        foreach ($r['sub'] as $s) echo '<p class="aeeso-sub">' . wp_kses_post($s) . '</p>';
        if ($r['erro']) echo '<p class="aeeso-erro">' . esc_html($r['erro']) . '</p>';
        if ($r['ncm']) echo '<p class="aeeso-sub">' . wp_kses_post($r['ncm']) . '</p>';
        if ($r['botao']) echo '<p><a class="button" href="' . esc_url($r['botao']['url']) . '"' . ($r['botao']['title'] ? ' title="' . esc_attr($r['botao']['title']) . '"' : '') . '>' . esc_html($r['botao']['texto']) . '</a></p>';
        if (!empty($r['extra'])) echo '<p><a class="button" href="' . esc_url($r['extra']['url']) . '" title="' . esc_attr($r['extra']['title']) . '">' . esc_html($r['extra']['texto']) . '</a></p>';
    }, $tela, 'side', 'default');
});

add_action('admin_post_aeeso_reenviar', function () {
    $id = absint($_GET['pedido'] ?? 0);
    check_admin_referer('aeeso_reenviar_' . $id);
    if (!current_user_can('edit_shop_orders')) wp_die(esc_html__('You do not have permission to do this.', 'ae-erp-sync-for-omie-and-woocommerce'), 403);
    $o = wc_get_order($id);
    // Pedido de outro ambiente ou histórico importado de outra plataforma: já está (ou estaria) em outra empresa na Omie
    if ($o && !aeeso_pedido_no_ambiente($o)) {
        set_transient('aeeso_aviso_' . get_current_user_id(), ['error', __('This order belongs to another environment or was imported from another system, so it is not sent to this Omie company.', 'ae-erp-sync-for-omie-and-woocommerce')], 120);
        $o = null;
    }
    if ($o && aeeso_ativa()) {
        $falhou = $o->get_meta('_aeeso_status') === 'erro' ? (string) $o->get_meta('_aeeso_erro_acao') : '';
        $o->update_meta_data('_aeeso_tentativas', 0); $o->save();
        $r = null;
        if ($o->get_meta('_aeeso_pedido') && in_array($falhou, ['faturar', 'cancelar'], true)) { if ($falhou === 'faturar') aeeso_faturar_pedido($id); else do_action('aeeso_cancelar', $id); $feito = 'tentar'; }
        elseif ($o->get_meta('_aeeso_pedido')) { $r = aeeso_buscar_nf($id); $feito = 'atualizar'; }
        else { aeeso_enviar_pedido($id); $feito = 'enviar'; }
        $o = wc_get_order($id);
        if ($feito === 'atualizar' && !$r['ok']) $aviso = ['error', __('Could not query Omie now:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . $r['erro']];
        elseif ($o->get_meta('_aeeso_status') === 'erro') $aviso = ['error', 'Omie: ' . $o->get_meta('_aeeso_erro')];
        elseif ($feito === 'atualizar') {
            $et = explode('|', (string) $o->get_meta('_aeeso_etapa'), 2);
            /* translators: %s: Omie order number */
            $txt = sprintf(__('Data refreshed from Omie: order no. %s', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_meta('_aeeso_numero'));
            /* translators: %s: stage */
            if ($et[0] !== '') $txt .= ', ' . sprintf(__('stage %s', 'ae-erp-sync-for-omie-and-woocommerce'), ($et[1] ?? '') ?: $et[0]);
            /* translators: %s: invoice number */
            $txt .= $o->get_meta('_aeeso_nf_numero') ? ', ' . sprintf(__('invoice %s.', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_meta('_aeeso_nf_numero')) : ', ' . __('no invoice yet.', 'ae-erp-sync-for-omie-and-woocommerce');
            $aviso = ['success', $txt];
        /* translators: %s: Omie order number */
        } elseif ($o->get_meta('_aeeso_pedido')) $aviso = ['success', sprintf(__('Order sent to Omie (order no. %s).', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_meta('_aeeso_numero'))];
        /* translators: %s: store order statuses */
        else $aviso = ['warning', sprintf(__('The order has not gone to Omie yet: only orders with status %s are sent (WooCommerce → Settings → Integration → Omie).', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_nomes_status(aeeso_status_enviar()))];
        set_transient('aeeso_aviso_' . get_current_user_id(), $aviso, 120);
    }
    wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=wc-orders'));
    exit;
});
add_action('admin_notices', function () {
    $a = get_transient('aeeso_aviso_' . get_current_user_id());
    if (!is_array($a)) return;
    delete_transient('aeeso_aviso_' . get_current_user_id());
    echo '<div class="notice notice-' . esc_attr($a[0]) . ' is-dismissible"><p>' . esc_html($a[1]) . '</p></div>';
});

/* ================================================================ Lista de pedidos: coluna Omie */

$aeeso_coluna = function ($c) {
    if (!apply_filters('aeeso_coluna_pedidos', true)) return $c;
    $n = [];
    foreach ($c as $k => $v) { $n[$k] = $v; if ($k === 'order_status') $n['aeeso'] = 'Omie'; }
    if (!isset($n['aeeso'])) $n['aeeso'] = 'Omie';
    return $n;
};
$aeeso_celula = function ($col, $o) {
    if ($col !== 'aeeso') return;
    $o = $o instanceof WC_Order ? $o : wc_get_order($o);
    $r = $o ? aeeso_resumo_pedido($o) : null;
    if (!$r) { echo '—'; return; }
    echo '<span class="aeeso-st aeeso-st--' . esc_attr($r['tipo']) . '"' . ($r['erro'] ? ' title="' . esc_attr($r['erro']) . '"' : '') . '>' . esc_html($r['rotulo']) . '</span>';
    if ($o->get_meta('_aeeso_nf_numero')) echo '<br><small>' . esc_html(sprintf('NF %s', $o->get_meta('_aeeso_nf_numero'))) . '</small>';
};
add_filter('manage_woocommerce_page_wc-orders_columns', $aeeso_coluna, 30);
add_action('manage_woocommerce_page_wc-orders_custom_column', $aeeso_celula, 10, 2);
add_filter('manage_edit-shop_order_columns', $aeeso_coluna, 30);
add_action('manage_shop_order_posts_custom_column', fn($col, $pid) => $aeeso_celula($col, $pid), 10, 2);

/* ================================================================ Tela WooCommerce → Omie */

add_action('admin_menu', function () { add_submenu_page('woocommerce', 'Omie', 'Omie', current_user_can('manage_woocommerce') ? 'manage_woocommerce' : 'edit_shop_orders', 'aeeso', 'aeeso_tela'); }, 62);
/** Quantos pedidos atendem a uma consulta (sem carregar os pedidos). */
function aeeso_contar_pedidos(array $q): int {
    $r = wc_get_orders($q + ['limit' => 1, 'paginate' => true, 'return' => 'ids']);
    return (int) ($r->total ?? 0);
}
/** Números do painel (cache de 5 min: a tela não refaz as contas a cada visita). */
function aeeso_numeros(): array {
    $c = get_transient('aeeso_numeros_' . aeeso_ambiente());
    if (is_array($c)) return $c;
    $d7 = '>' . (time() - 7 * DAY_IN_SECONDS); $d30 = '>' . (time() - 30 * DAY_IN_SECONDS);
    $amb = ['key' => '_aeeso_ambiente', 'value' => aeeso_ambiente()];
    $n = [
        'enviados7' => aeeso_contar_pedidos(['date_created' => $d7, 'meta_query' => [['key' => '_aeeso_pedido', 'compare' => 'EXISTS'], $amb]]), // phpcs:ignore WordPress.DB.SlowDBQuery
        'enviados30' => aeeso_contar_pedidos(['date_created' => $d30, 'meta_query' => [['key' => '_aeeso_pedido', 'compare' => 'EXISTS'], $amb]]), // phpcs:ignore WordPress.DB.SlowDBQuery
        'notas30' => aeeso_contar_pedidos(['date_created' => $d30, 'meta_query' => [['key' => '_aeeso_nf_chave', 'compare' => 'EXISTS'], $amb]]), // phpcs:ignore WordPress.DB.SlowDBQuery
        // Só o que aeeso_pedido_no_ambiente() deixaria enviar: ambiente vazio ou o atual, e sem app ou o app atual
        // (histórico importado de outra plataforma e pedidos de outro ambiente nunca vão, então não "aguardam")
        'aguardando' => aeeso_contar_pedidos(['date_created' => $d30, 'status' => aeeso_status_enviar(), 'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery
            ['key' => '_aeeso_pedido', 'compare' => 'NOT EXISTS'], ['key' => '_aeeso_status', 'compare' => 'NOT EXISTS'],
            ['relation' => 'OR', ['key' => '_aeeso_ambiente', 'compare' => 'NOT EXISTS'], ['key' => '_aeeso_ambiente', 'value' => ['', aeeso_ambiente()], 'compare' => 'IN']],
            ['relation' => 'OR', ['key' => '_aeeso_app', 'compare' => 'NOT EXISTS'], ['key' => '_aeeso_app', 'value' => ['', aeeso_app_id()], 'compare' => 'IN']],
        ]]),
        'sem_nf' => aeeso_contar_pedidos(['date_created' => $d30, 'meta_query' => [['key' => '_aeeso_status', 'value' => 'faturado'], ['key' => '_aeeso_nf_chave', 'compare' => 'NOT EXISTS'], $amb]]), // phpcs:ignore WordPress.DB.SlowDBQuery
        'vinculados' => count(aeeso_mapa_produtos()['omie']),
        'sem_ncm' => apply_filters('aeeso_passo_ncm', true) ? aeeso_qtd_sem_ncm() : 0,
        'fila' => function_exists('as_get_scheduled_actions') ? count(as_get_scheduled_actions(['group' => AEESO_GRUPO, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 500], 'ids')) : 0,
    ];
    set_transient('aeeso_numeros_' . aeeso_ambiente(), $n, 5 * MINUTE_IN_SECONDS);
    return $n;
}
function aeeso_tela(): void {
    if (!current_user_can('edit_shop_orders')) return;
    if (!empty($_GET['devolver']) && ($od = wc_get_order(absint($_GET['devolver'])))) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só abre o formulário; a ação tem nonce
        echo '<div class="wrap aeeso">'; aeeso_tela_devolucao($od); echo aeeso_rodape() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape
        return;
    }
    if (!current_user_can('manage_woocommerce')) return;
    $erros = wc_get_orders(['limit' => 50, 'meta_key' => '_aeeso_status', 'meta_value' => 'erro', 'return' => 'objects']); // phpcs:ignore WordPress.DB.SlowDBQuery
    $so_erros = sanitize_key(wp_unslash($_GET['log'] ?? '')) === 'erros'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só filtra a listagem
    $log_todo = (array) get_option('aeeso_log', []);
    $dia = current_time('timestamp') - DAY_IN_SECONDS;
    $erros24 = count(array_filter($log_todo, fn($l) => ($l['status'] ?? '') === 'erro' && strtotime((string) $l['em']) > $dia));
    $avisos24 = count(array_filter($log_todo, fn($l) => ($l['ref'] ?? '') === 'webhook' && strtotime((string) $l['em']) > $dia));
    $log = array_slice($so_erros ? array_values(array_filter($log_todo, fn($l) => ($l['status'] ?? '') === 'erro')) : $log_todo, 0, 80);
    $n = aeeso_numeros();
    $passos = aeeso_passos();
    $obrig = array_filter($passos, fn($p) => empty($p['opcional']));
    $falta = array_filter($obrig, fn($p) => empty($p['feito']));
    $listas = aeeso_listas();
    $nomes = ['contas' => __('Bank accounts', 'ae-erp-sync-for-omie-and-woocommerce'), 'categorias' => __('Revenue categories', 'ae-erp-sync-for-omie-and-woocommerce'), 'cenarios' => __('Tax scenarios', 'ae-erp-sync-for-omie-and-woocommerce'), 'etapas' => __('Invoicing stages', 'ae-erp-sync-for-omie-and-woocommerce'), 'locais' => __('Stock locations', 'ae-erp-sync-for-omie-and-woocommerce'), 'vendedores' => __('Sellers', 'ae-erp-sync-for-omie-and-woocommerce'), 'ibs_cst' => __('IBS/CBS tax situation codes (CST)', 'ae-erp-sync-for-omie-and-woocommerce')];
    $kpi = function (string $tit, string $val, string $sub, string $url = '', bool $alerta = false) {
        echo '<div class="' . ($alerta ? 'is-alerta' : '') . '"><dt>' . esc_html($tit) . '</dt><dd' . (strlen($val) > 8 ? ' class="is-texto"' : '') . '>' . ($url ? '<a href="' . esc_url($url) . '">' . esc_html($val) . '</a>' : esc_html($val)) . '</dd><small>' . esc_html($sub) . '</small></div>';
    };
    $lista_pedidos = fn(array $q) => add_query_arg($q, admin_url('admin.php?page=wc-orders'));
    ?>
    <div class="wrap aeeso">
      <?php echo aeeso_cabecalho(__('Overview', 'ae-erp-sync-for-omie-and-woocommerce'), [[__('Sync products', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_url_sync(), false], [__('Settings', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_url_config(), false]]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape ?>

      <?php if ($falta) : $prox = reset($falta); ?>
        <div class="notice notice-warning inline"><p><strong><?php /* translators: 1: steps done, 2: total steps */ echo esc_html(sprintf(__('Setup incomplete: %1$d of %2$d steps done.', 'ae-erp-sync-for-omie-and-woocommerce'), count($obrig) - count($falta), count($obrig))); ?></strong>
          <?php /* translators: %s: next step */ echo esc_html(sprintf(__('Next: %s.', 'ae-erp-sync-for-omie-and-woocommerce'), $prox['titulo'])); ?>
          <a class="button button-small" href="<?php echo esc_url(aeeso_url_config()); ?>"><?php esc_html_e('Continue setup', 'ae-erp-sync-for-omie-and-woocommerce'); ?></a></p></div>
      <?php endif; ?>

      <?php if ($parado = aeeso_webhook_parado()) : ?>
        <div class="notice notice-error inline"><p><strong><?php esc_html_e('Omie stopped sending notices to the store.', 'ae-erp-sync-for-omie-and-woocommerce'); ?></strong>
          <?php /* translators: %s: date */ echo esc_html(sprintf(__('An order was sent on %s and no notice came back. Check the webhook address in Omie Developer → your app → Webhook and use "Send test" there.', 'ae-erp-sync-for-omie-and-woocommerce'), wp_date('d/m/Y H:i', $parado))); ?>
          <button type="button" class="button button-small" data-aeeso-copiar="<?php echo esc_attr(aeeso_url_webhook()); ?>"><?php esc_html_e('Copy webhook address', 'ae-erp-sync-for-omie-and-woocommerce'); ?></button></p></div>
      <?php endif; ?>

      <dl class="aeeso-kpis">
        <?php
        $kpi(__('Integration', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_ativa() ? __('On', 'ae-erp-sync-for-omie-and-woocommerce') : __('Off', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_nome_ambiente(), aeeso_url_config(), !aeeso_ativa());
        /* translators: %d: orders in 30 days */
        $kpi(__('Orders sent · 7 days', 'ae-erp-sync-for-omie-and-woocommerce'), (string) $n['enviados7'], sprintf(/* translators: %d: number of orders */ __('%d in 30 days', 'ae-erp-sync-for-omie-and-woocommerce'), $n['enviados30']));
        $kpi(__('Invoices issued · 30 days', 'ae-erp-sync-for-omie-and-woocommerce'), (string) $n['notas30'], __('NF-e back on the order', 'ae-erp-sync-for-omie-and-woocommerce'));
        $kpi(__('Orders with errors', 'ae-erp-sync-for-omie-and-woocommerce'), (string) count($erros), __('temporary failures are retried automatically', 'ae-erp-sync-for-omie-and-woocommerce'), $erros ? '#aeeso-erros' : '', (bool) $erros);
        /* translators: %s: store statuses */
        $kpi(__('Waiting to be sent', 'ae-erp-sync-for-omie-and-woocommerce'), (string) $n['aguardando'], sprintf(/* translators: %s: list of order statuses */ __('paid (%s), last 30 days', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_nomes_status(aeeso_status_enviar())), '', $n['aguardando'] > 0 && !aeeso_ativa());
        $kpi(__('Invoiced, no invoice yet', 'ae-erp-sync-for-omie-and-woocommerce'), (string) $n['sem_nf'], __('the store checks Omie automatically', 'ae-erp-sync-for-omie-and-woocommerce'));
        /* translators: %d: products without NCM */
        $kpi(__('Linked products', 'ae-erp-sync-for-omie-and-woocommerce'), (string) $n['vinculados'], $n['sem_ncm'] ? sprintf(/* translators: %d: number of products */ __('%d published without NCM', 'ae-erp-sync-for-omie-and-woocommerce'), $n['sem_ncm']) : __('all published have NCM', 'ae-erp-sync-for-omie-and-woocommerce'), $n['sem_ncm'] ? aeeso_url_sem_ncm() : aeeso_url_sync(), $n['sem_ncm'] > 0);
        /* translators: %d: notices in 24 hours */
        $kpi(__('Last notice from Omie', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_ultimo_aviso() ?: '—', sprintf(/* translators: %d: number of notices */ __('%d notices in 24 h', 'ae-erp-sync-for-omie-and-woocommerce'), $avisos24));
        /* translators: %d: errors in 24 hours */
        $kpi(__('Queue', 'ae-erp-sync-for-omie-and-woocommerce'), (string) $n['fila'], sprintf(/* translators: %d: number of errors */ __('%d call errors in 24 h', 'ae-erp-sync-for-omie-and-woocommerce'), $erros24), admin_url('admin.php?page=wc-status&tab=action-scheduler&s=aeeso&status=pending'), $erros24 > 20);
        if (aeeso_limite_hoje()) $kpi(__('Daily limit', 'ae-erp-sync-for-omie-and-woocommerce'), __('Reached today', 'ae-erp-sync-for-omie-and-woocommerce'), __('Omie releases it at midnight; sending resumes automatically', 'ae-erp-sync-for-omie-and-woocommerce'), '', true);
        /* translators: %d: minutes */
        if ($p = aeeso_pausa_restante()) $kpi(__('Paused for usage limit', 'ae-erp-sync-for-omie-and-woocommerce'), sprintf(/* translators: %d: minutes */ __('%d min', 'ae-erp-sync-for-omie-and-woocommerce'), (int) ceil($p / 60)), __('sending resumes automatically', 'ae-erp-sync-for-omie-and-woocommerce'), '', true);
        ?>
      </dl>

      <h2 id="aeeso-erros"><?php esc_html_e('Orders with errors', 'ae-erp-sync-for-omie-and-woocommerce'); ?> <span class="count">(<?php echo (int) count($erros); ?>)</span></h2>
      <?php if (!$erros) : ?><p class="aeeso-data"><?php esc_html_e('No orders with errors.', 'ae-erp-sync-for-omie-and-woocommerce'); ?></p><?php else : ?>
        <table class="widefat striped"><thead><tr><th><?php esc_html_e('Order', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Date', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Step', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Error', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Attempts', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th></th></tr></thead><tbody>
        <?php $etapas_acao = ['pedido' => __('send', 'ae-erp-sync-for-omie-and-woocommerce'), 'faturar' => __('invoice', 'ae-erp-sync-for-omie-and-woocommerce'), 'cancelar' => __('cancel', 'ae-erp-sync-for-omie-and-woocommerce')];
        foreach ($erros as $o) {
            $ncm = aeeso_links_ncm($o);
            echo '<tr><td><a href="' . esc_url($o->get_edit_order_url()) . '">#' . esc_html($o->get_order_number()) . '</a><br><small>' . esc_html($o->get_formatted_billing_full_name()) . '</small></td>'
                . '<td>' . esc_html($o->get_date_created() ? $o->get_date_created()->date_i18n('d/m H:i') : '') . '</td>'
                . '<td>' . esc_html($etapas_acao[(string) $o->get_meta('_aeeso_erro_acao')] ?? '—') . '</td>'
                . '<td>' . esc_html($o->get_meta('_aeeso_erro')) . ($ncm ? '<br><small>' . wp_kses_post($ncm) . '</small>' : '') . '</td>'
                . '<td>' . (int) $o->get_meta('_aeeso_tentativas') . '</td><td>'
                . (aeeso_pedido_no_ambiente($o) ? '<a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=aeeso_reenviar&pedido=' . $o->get_id()), 'aeeso_reenviar_' . $o->get_id())) . '">' . esc_html__('Retry', 'ae-erp-sync-for-omie-and-woocommerce') . '</a>' : '') . '</td></tr>';
        } ?>
        </tbody></table>
      <?php endif; ?>

      <h2><?php esc_html_e('Last calls', 'ae-erp-sync-for-omie-and-woocommerce'); ?>
        <span class="aeeso-filtro"><a href="<?php echo esc_url(remove_query_arg('log')); ?>"<?php echo $so_erros ? '' : ' class="current"'; ?>><?php esc_html_e('All', 'ae-erp-sync-for-omie-and-woocommerce'); ?></a> | <a href="<?php echo esc_url(add_query_arg('log', 'erros')); ?>"<?php echo $so_erros ? ' class="current"' : ''; ?>><?php esc_html_e('Errors only', 'ae-erp-sync-for-omie-and-woocommerce'); ?></a></span></h2>
      <table class="widefat striped aeeso-log"><thead><tr><th><?php esc_html_e('When', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Call', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Ref.', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Result', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th></tr></thead><tbody>
        <?php if (!$log) echo '<tr><td colspan="4">' . esc_html__('No calls yet.', 'ae-erp-sync-for-omie-and-woocommerce') . '</td></tr>';
        foreach ($log as $l) {
            $ref = (string) $l['ref'];
            $ref_html = preg_match('/^pedido (\d+)$/', $ref, $m) && ($po = wc_get_order((int) $m[1])) ? '<a href="' . esc_url($po->get_edit_order_url()) . '">#' . esc_html($po->get_order_number()) . '</a>'
                : (preg_match('/^produto (\d+)$/', $ref, $m) ? '<a href="' . esc_url((string) get_edit_post_link((int) $m[1])) . '">' . esc_html($ref) . '</a>' : esc_html($ref));
            echo '<tr><td>' . esc_html(date_i18n('d/m H:i', strtotime((string) $l['em']))) . (($l['amb'] ?? '') === 'teste' ? ' <small>' . esc_html__('test', 'ae-erp-sync-for-omie-and-woocommerce') . '</small>' : '') . '</td><td>' . esc_html($l['acao']) . '</td><td>' . $ref_html . '</td><td><span class="aeeso-st aeeso-st--' . ($l['status'] === 'ok' ? 'ok' : 'erro') . '">' . esc_html($l['status']) . '</span> ' . esc_html($l['msg']) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $ref_html montado com escape
        } ?>
      </tbody></table>

      <?php if (array_filter(array_intersect_key($listas, $nomes))) : ?>
        <details class="aeeso-codigos"><summary><?php esc_html_e('Codes in Omie', 'ae-erp-sync-for-omie-and-woocommerce'); ?> <span class="aeeso-data"><?php /* translators: %s: date */ echo esc_html(sprintf(__('updated on %s', 'ae-erp-sync-for-omie-and-woocommerce'), date_i18n('d/m/Y H:i', strtotime((string) ($listas['em'] ?? 'now'))))); ?></span></summary>
          <div class="aeeso-listas">
            <?php foreach ($nomes as $k => $tit) : ?>
              <div><h3><?php echo esc_html($tit); ?></h3><ul><?php if (empty($listas[$k])) echo '<li>—</li>'; foreach ((array) ($listas[$k] ?? []) as $cod => $nome) echo '<li><code>' . esc_html((string) $cod) . '</code> ' . esc_html($nome) . '</li>'; ?></ul></div>
            <?php endforeach; ?>
          </div>
        </details>
      <?php endif; ?>
      <?php echo aeeso_rodape(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape ?>
    </div>
    <?php
}

add_action('admin_enqueue_scripts', function () {
    $t = get_current_screen();
    if (!$t) return;
    $pedido = function_exists('wc_get_page_screen_id') && $t->id === wc_get_page_screen_id('shop-order');
    $config = $t->id === 'woocommerce_page_wc-settings' && sanitize_key(wp_unslash($_GET['section'] ?? '')) === 'aeeso'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só escolhe qual CSS/JS carregar
    $produtos = in_array($t->id, ['product', 'edit-product', 'product_page_aeeso-produtos', 'user-edit', 'profile'], true);
    if ($t->id === 'woocommerce_page_aeeso' || $pedido || $t->id === 'edit-shop_order' || $t->id === 'shop_order' || $config || $produtos) {
        wp_enqueue_style('aeeso-admin', AEESO_URL . 'assets/admin.css', [], AEESO_VERSAO . '.' . filemtime(AEESO_DIR . 'assets/admin.css'));
    }
    // O carregamento dos botões vale em todas as telas onde há ações da Omie (inclusive o pedido)
    if ($config || $produtos || $pedido || $t->id === 'edit-shop_order' || $t->id === 'shop_order' || $t->id === 'woocommerce_page_aeeso') {
        wp_enqueue_script('aeeso-admin', AEESO_URL . 'assets/admin.js', [], AEESO_VERSAO . '.' . filemtime(AEESO_DIR . 'assets/admin.js'), true);
        wp_localize_script('aeeso-admin', 'aeesoTxt', [
            'aguarde' => __('Please wait…', 'ae-erp-sync-for-omie-and-woocommerce'), 'rodando' => __('running', 'ae-erp-sync-for-omie-and-woocommerce'),
            'concluido' => __('finished', 'ae-erp-sync-for-omie-and-woocommerce'), 'erro' => __('stopped with error', 'ae-erp-sync-for-omie-and-woocommerce'),
            'cancelar' => __('Cancel', 'ae-erp-sync-for-omie-and-woocommerce'), 'continuar' => __('Continue', 'ae-erp-sync-for-omie-and-woocommerce'), 'confirmar' => __('Confirm', 'ae-erp-sync-for-omie-and-woocommerce'),
            'ajax' => admin_url('admin-ajax.php'), 'ncmNonce' => wp_create_nonce('aeeso_ncm'), 'ncmAtivo' => aeeso_cfg('validar_ncm', 1) && aeeso_tem_credenciais() ? 1 : 0,
            'ncmSel' => (string) apply_filters('aeeso_ncm_seletor', '[data-aeeso-mascara="ncm"]'),
            'ncmInexistente' => __('This NCM does not exist in the NCM table. Omie refuses the invoice with it.', 'ae-erp-sync-for-omie-and-woocommerce'),
            'ncmBuscar' => __('search NCM by description', 'ae-erp-sync-for-omie-and-woocommerce'), 'ncmBuscaPh' => __('e.g. chocolate, sugar, t-shirt', 'ae-erp-sync-for-omie-and-woocommerce'),
            'ncmNada' => __('Nothing found.', 'ae-erp-sync-for-omie-and-woocommerce'),
        ] + aeeso_js_travas());
    }
});
