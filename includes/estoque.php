<?php
/**
 * Estoque: Omie → loja, por webhook (produto a produto) e conferência em lote a cada 6 horas.
 */
defined('ABSPATH') || exit;

/**
 * Disponível para vender = físico − comprometido na Omie (maior entre reservado e pedidos em aberto não faturados)
 * − pedidos da loja que já baixaram o estoque aqui e ainda não chegaram na Omie. Sem isso a loja "devolveria"
 * as unidades de pedidos pagos e ainda não faturados e venderia de novo (overselling).
 */
function aeeso_disponivel(array $omie, int $pid, array $locais): int {
    $fis = isset($omie['fisico']) && $omie['fisico'] !== null && $omie['fisico'] !== '' ? (float) $omie['fisico'] : (float) ($omie['saldo'] ?? 0);
    $comp = max((float) ($omie['reservado'] ?? 0), (float) ($omie['pendente'] ?? 0));
    return max(0, (int) floor($fis - $comp - ($locais[$pid] ?? 0)));
}
/**
 * Quantidades por produto (id do produto ou da variação) de pedidos da loja que já baixaram estoque e ainda não estão na Omie.
 * Pública: o tema pode chamar para mostrar "segurado em pedidos a caminho da Omie". Cache de 2 min.
 * Fica fora pedido marcado com outro ambiente (_aeeso_ambiente: teste/produção trocados ou histórico importado de outro sistema)
 * e o que o filtro aeeso_reserva_local_conta (bool, WC_Order) recusar.
 */
function aeeso_qtd_locais(): array {
    // Cache de 2 min: vários avisos de estoque seguidos não releem os pedidos a cada um
    $c = get_transient('aeeso_qtd_locais');
    if (is_array($c)) return $c;
    $q = [];
    $ids = wc_get_orders(['limit' => 500, 'return' => 'ids', 'status' => array_values(array_unique(array_merge(wc_get_is_paid_statuses(), ['on-hold']))), 'date_created' => '>' . (time() - 30 * DAY_IN_SECONDS)]);
    foreach ($ids as $id) {
        $o = wc_get_order($id);
        if (!$o || $o->get_meta('_aeeso_pedido') || !$o->get_data_store()->get_stock_reduced($id)) continue;
        $amb = (string) $o->get_meta('_aeeso_ambiente');
        if (($amb !== '' && $amb !== aeeso_ambiente()) || !apply_filters('aeeso_reserva_local_conta', true, $o)) continue;
        foreach ($o->get_items() as $it) { $pid = (int) ($it->get_variation_id() ?: $it->get_product_id()); $q[$pid] = ($q[$pid] ?? 0) + (float) $it->get_quantity(); }
    }
    set_transient('aeeso_qtd_locais', $q, 2 * MINUTE_IN_SECONDS);
    return $q;
}
add_action('aeeso_estoque_produto', function ($id, $forcar = 0) {
    $p = wc_get_product((int) $id);
    if (!$p || (!$forcar && !aeeso_cfg('estoque_sync', 0))) return;
    // Avisos repetidos do mesmo produto em menos de 1 min (a Omie manda vários): não consulta de novo (evita "consumo redundante")
    if (!$forcar && strtotime((string) get_post_meta($p->get_id(), '_aeeso_estoque_em', true)) > current_time('timestamp') - 60) return;
    $int = aeeso_cod_int($p);
    $param = $int !== '' ? ['cod_int' => $int] : ['id_prod' => (int) aeeso_cod_omie($p->get_id())];
    $param['data'] = current_time('d/m/Y');
    if ($l = aeeso_cfg('local_estoque')) $param['codigo_local_estoque'] = (int) $l;
    $r = aeeso_req('estoque/consulta', 'PosicaoEstoque', $param, 'estoque ' . $id);
    if (!$r['ok'] || !isset($r['dados']['saldo'])) return;
    aeeso_aplicar_estoque($p, aeeso_disponivel($r['dados'], $p->get_id(), aeeso_qtd_locais()));
}, 10, 2);
function aeeso_aplicar_estoque(WC_Product $p, int $disp): void {
    update_post_meta($p->get_id(), '_aeeso_estoque_em', current_time('mysql'));
    if ($p->managing_stock() && (int) $p->get_stock_quantity() === $disp) return;
    $antes = $p->managing_stock() ? (int) $p->get_stock_quantity() : null;
    $p->set_manage_stock(true);
    $p->set_stock_quantity($disp);
    $p->save();
    aeeso_log(__('stock', 'ae-erp-sync-for-omie-and-woocommerce') . ' · ' . $p->get_name(), 'ok', ($antes === null ? '—' : $antes) . ' → ' . $disp, 'produto ' . $p->get_id());
}
// Conferência periódica (reserva do webhook): a cada 6 horas, posição de estoque em lote (agendada junto da varredura, em fila.php)
/*
 * Estoque em lote: uma página (100 produtos) por ação, a próxima agendada em seguida; nunca um laço longo na mesma
 * requisição. Usado pela conferência de 6 em 6 horas e pelo botão "Sincronizar estoque" ($forcar = 1, mesmo com a
 * sincronização automática desligada). Só mexe em produtos vinculados.
 */
add_action('aeeso_estoque_lote', function ($forcar = 0, $pag = 1) {
    if (!$forcar && !aeeso_cfg('estoque_sync', 0)) return;
    $pag = max(1, (int) $pag);
    $j = aeeso_job();
    $com_tela = $forcar && ($j['tipo'] ?? '') === 'estoque' && ($j['status'] ?? '') === 'rodando';
    $param = ['nPagina' => $pag, 'nRegPorPagina' => 100, 'dDataPosicao' => current_time('d/m/Y'), 'cExibeTodos' => 'N'];
    if ($l = aeeso_cfg('local_estoque')) $param['codigo_local_estoque'] = (int) $l;
    $r = aeeso_req('estoque/consulta', 'ListarPosEstoque', $param, 'estoque lote');
    if (!$r['ok']) {
        if ($r['tentar_depois']) { as_schedule_single_action(time() + max(60, aeeso_pausa_restante() + 5), 'aeeso_estoque_lote', [(int) $forcar, $pag], AEESO_GRUPO); return; }
        if ($com_tela) { aeeso_job_linha($j, $r['erro']); aeeso_job_fim($j, 'erro'); aeeso_job_salvar($j); }
        return;
    }
    $mapa = aeeso_mapa_produtos();
    $locais = null;
    $at = 0; $ig = 0; $sem = 0;
    foreach ((array) ($r['dados']['produtos'] ?? []) as $it) {
        $int = (string) ($it['cCodInt'] ?? '');
        $pid = preg_match('/^wc_product_(\d+)$/', $int, $mm) ? (int) $mm[1] : ($mapa['int'][$int] ?? ($mapa['omie'][(string) ($it['nCodProd'] ?? '')] ?? 0));
        $p = $pid ? wc_get_product($pid) : null;
        if (!$p) { $sem++; continue; }
        $locais = $locais ?? aeeso_qtd_locais();
        $antes = $p->managing_stock() ? (int) $p->get_stock_quantity() : null;
        $disp = aeeso_disponivel(['fisico' => $it['fisico'] ?? null, 'saldo' => $it['nSaldo'] ?? 0, 'reservado' => $it['reservado'] ?? 0, 'pendente' => $it['nPendente'] ?? 0], $p->get_id(), $locais);
        aeeso_aplicar_estoque($p, $disp);
        if ($antes === $disp) $ig++; else $at++;
    }
    $tot = (int) ($r['dados']['nTotPaginas'] ?? 1);
    if ($com_tela) {
        $j = aeeso_job();
        aeeso_job_contar($j, 'atualizados', $at); aeeso_job_contar($j, 'iguais', $ig); aeeso_job_contar($j, 'sem_vinculo', $sem);
        $j['total'] = $tot; $j['feitos'] = $pag; $j['atualizado'] = current_time('mysql');
        /* translators: 1: page, 2: total pages */
        aeeso_job_linha($j, sprintf(__('Stock page %1$d of %2$d.', 'ae-erp-sync-for-omie-and-woocommerce'), $pag, max(1, $tot)));
        if ($pag >= $tot) { aeeso_job_linha($j, __('Finished.', 'ae-erp-sync-for-omie-and-woocommerce')); aeeso_job_fim($j); }
        aeeso_job_salvar($j);
    }
    if ($pag < $tot && $pag < 200) as_schedule_single_action(time() + 3, 'aeeso_estoque_lote', [(int) $forcar, $pag + 1], AEESO_GRUPO);
}, 10, 2);
