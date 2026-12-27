<?php
/**
 * Fila (Action Scheduler: assíncrono, nunca no checkout, com novas tentativas) e o fluxo do pedido:
 * cliente → produtos → pedido → faturamento → etapa de entrega; cancelamento automático; varredura de hora em hora.
 */
defined('ABSPATH') || exit;

function aeeso_enfileirar(string $acao, array $args, int $daqui = 0): void {
    if (!function_exists('as_schedule_single_action')) return;
    // Só PENDENTE conta como duplicado: as_has_scheduled_action também conta a ação EM EXECUÇÃO, o que impediria
    // a própria ação de agendar a nova tentativa (retentativa e nova busca de NF nunca aconteceriam).
    if (as_get_scheduled_actions(['hook' => 'aeeso_' . $acao, 'args' => $args, 'group' => AEESO_GRUPO, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1], 'ids')) return;
    $daqui ? as_schedule_single_action(time() + $daqui, 'aeeso_' . $acao, $args, AEESO_GRUPO) : as_enqueue_async_action('aeeso_' . $acao, $args, AEESO_GRUPO);
}
function aeeso_marcar_erro(WC_Order $o, string $acao, string $erro): void {
    $o->update_meta_data('_aeeso_status', 'erro'); $o->update_meta_data('_aeeso_erro', mb_substr($erro, 0, 300)); $o->update_meta_data('_aeeso_erro_acao', $acao);
    if (!$o->get_meta('_aeeso_erro_desde')) $o->update_meta_data('_aeeso_erro_desde', time());
}
function aeeso_limpar_erro(WC_Order $o): void {
    foreach (['_aeeso_erro', '_aeeso_tentativas', '_aeeso_erro_desde', '_aeeso_erro_acao'] as $k) $o->delete_meta_data($k);
}
/** Falhou: se for limite/instabilidade, tenta de novo com espera crescente (até 8 vezes). */
function aeeso_retentar(WC_Order $o, string $acao, string $erro, bool $temporario): void {
    // Limite diário de chamadas (conta em avaliação/plano): espera a virada do dia sem gastar tentativas
    if (preg_match('/limite de \d+ requisi|limite.*atingido/iu', $erro) || (aeeso_limite_hoje() && get_option('aeeso_limite_app') === md5(aeeso_credenciais()[0]))) {
        aeeso_marcar_erro($o, $acao, $erro); $o->save();
        $meia_noite = strtotime('tomorrow 00:10', current_time('timestamp')) - (current_time('timestamp') - time());
        aeeso_enfileirar($acao, [$o->get_id()], max(600, $meia_noite - time()));
        $o->add_order_note(__('Omie: daily API call limit reached. Automatic retry after midnight.', 'ae-erp-sync-for-omie-and-woocommerce'));
        return;
    }
    // Em pausa global: agenda para depois da janela, espalhado (até 10 min), e não conta como tentativa
    if ($temporario && ($resta = aeeso_pausa_restante())) {
        aeeso_marcar_erro($o, $acao, $erro); $o->save();
        aeeso_enfileirar($acao, [$o->get_id()], $resta + 30 + wp_rand(0, 600));
        return;
    }
    $n = (int) $o->get_meta('_aeeso_tentativas') + 1;
    $o->update_meta_data('_aeeso_tentativas', $n);
    aeeso_marcar_erro($o, $acao, $erro);
    $o->save();
    if ($temporario && $n <= 8) {
        aeeso_enfileirar($acao, [$o->get_id()], min(6 * HOUR_IN_SECONDS, 60 * (2 ** $n)));
        /* translators: %s: Omie error message */
        $o->add_order_note(sprintf(__('Omie: temporary failure (%s). Automatic retry scheduled.', 'ae-erp-sync-for-omie-and-woocommerce'), $erro));
    } elseif ($o->get_meta('_aeeso_sem_ncm')) {
        /* translators: %s: products without NCM */
        $o->add_order_note(sprintf(__('Omie: order not sent. %s. Fill in the product NCM: the order is sent automatically as soon as the NCM is saved (or use "Retry" in the Omie box of the order).', 'ae-erp-sync-for-omie-and-woocommerce'), $erro));
    } else {
        aeeso_avisar($o, $erro);
        $verbo = ['faturar' => __('invoice', 'ae-erp-sync-for-omie-and-woocommerce'), 'cancelar' => __('cancel', 'ae-erp-sync-for-omie-and-woocommerce')][$acao] ?? __('send', 'ae-erp-sync-for-omie-and-woocommerce');
        /* translators: 1: action (send, invoice, cancel), 2: error message */
        $o->add_order_note(sprintf(__('Omie: could not %1$s (%2$s). Fix it and use "Retry" in the Omie box of the order.', 'ae-erp-sync-for-omie-and-woocommerce'), $verbo, $erro));
    }
}

/* Gatilhos: pedido pago (ou a prazo aprovado) → envia; cancelado/reembolsado → cancela; concluído → etapa de entrega */
add_action('woocommerce_order_status_changed', function ($id, $de, $para, $o) {
    if (!aeeso_ativa() || !$o instanceof WC_Order || !aeeso_pedido_no_ambiente($o)) return;
    if (in_array($para, aeeso_status_enviar(), true) && !$o->get_meta('_aeeso_pedido')) aeeso_enfileirar('pedido', [$id]);
    if (in_array($para, aeeso_status_cancelar(), true) && $o->get_meta('_aeeso_pedido') && $o->get_meta('_aeeso_status') !== 'cancelado') aeeso_enfileirar('cancelar', [$id]);
    if ($para !== '' && $para === aeeso_status_entregue() && $o->get_meta('_aeeso_pedido') && !$o->get_meta('_aeeso_entregue')) aeeso_enfileirar('entregue', [$id], 60);
    // Pedido que foi para a Omie sem pagar (etapa de análise) e acabou de ser pago: fatura agora, sem esperar a varredura
    if ($o->get_meta('_aeeso_status') === 'integrado' && aeeso_pedido_pago($o) && aeeso_cfg('faturar_auto', 1)) aeeso_enfileirar('faturar', [$id], 60);
}, 50, 4);

// Um pedido por vez na Omie (limite de chamadas simultâneas); ocupado → tenta de novo em 1 minuto
add_action('aeeso_pedido', function ($id) {
    if (!aeeso_travar('pedido')) { aeeso_enfileirar('pedido', [(int) $id], 60); return; }
    try { aeeso_enviar_pedido($id); } finally { aeeso_destravar('pedido'); }
});

/*
 * Varredura de hora em hora: nenhum pedido pago fica sem ir para a Omie ou sem faturar por falha silenciosa.
 * Pedidos dos últimos 30 dias:
 * - pago e nunca enviado (sem _aeeso_pedido e sem erro definitivo) → envia;
 * - integrado há mais de 2 h, pago e com faturar automático → fatura;
 * - erro temporário que esgotou as tentativas → recomeça, no máximo 1 vez a cada 6 h.
 * Espalha os envios (1 por minuto) para não estourar o limite da Omie.
 */
// Confere o agendamento só no painel ou na rotina de fundo, e no máximo 1 vez por hora (nunca nas páginas da loja)
add_action('init', function () {
    if ((!is_admin() && !wp_doing_cron()) || wp_doing_ajax() || !function_exists('as_has_scheduled_action') || !aeeso_ativa() || get_transient('aeeso_agenda_ok')) return;
    if (!as_has_scheduled_action('aeeso_varredura', [], AEESO_GRUPO)) as_schedule_recurring_action(time() + 900, HOUR_IN_SECONDS, 'aeeso_varredura', [], AEESO_GRUPO);
    if (aeeso_cfg('estoque_sync', 0) && !as_has_scheduled_action('aeeso_estoque_lote', [], AEESO_GRUPO)) as_schedule_recurring_action(time() + 600, 6 * HOUR_IN_SECONDS, 'aeeso_estoque_lote', [], AEESO_GRUPO);
    set_transient('aeeso_agenda_ok', 1, HOUR_IN_SECONDS);
});
add_action('aeeso_varredura', function () {
    if (!aeeso_ativa() || aeeso_pausa_restante() || aeeso_limite_hoje()) return;
    $ids = wc_get_orders(['limit' => 200, 'return' => 'ids', 'status' => aeeso_status_enviar(), 'date_created' => '>' . (time() - 30 * DAY_IN_SECONDS)]);
    $passo = 0;
    foreach ($ids as $id) {
        $o = wc_get_order($id);
        if (!$o || !aeeso_pedido_no_ambiente($o)) continue;
        $st = (string) $o->get_meta('_aeeso_status');
        $acao = '';
        if (!$o->get_meta('_aeeso_pedido') && $st !== 'erro') $acao = 'pedido';
        elseif ($st === 'integrado' && aeeso_pedido_pago($o) && aeeso_cfg('faturar_auto', 1)
            && ($o->get_date_paid() ? $o->get_date_paid()->getTimestamp() : 0) < time() - 2 * HOUR_IN_SECONDS) $acao = 'faturar';
        elseif ($st === 'erro' && (int) $o->get_meta('_aeeso_tentativas') > 8 && preg_match('/too many|aguarde|consumo|bloquead|timeout|HTTP 5|broken|pausa|paused/iu', (string) $o->get_meta('_aeeso_erro'))
            && (int) $o->get_meta('_aeeso_varredura') < time() - 6 * HOUR_IN_SECONDS) {
            $acao = (string) $o->get_meta('_aeeso_erro_acao') ?: 'pedido';
            $o->update_meta_data('_aeeso_tentativas', 0); $o->update_meta_data('_aeeso_varredura', time()); $o->save();
        } elseif ($st === 'erro' && !$o->get_meta('_aeeso_sem_ncm') && in_array((string) $o->get_meta('_aeeso_erro_acao'), ['pedido', 'faturar'], true)
            && (int) $o->get_meta('_aeeso_erro_desde') > time() - 7 * DAY_IN_SECONDS && (int) $o->get_meta('_aeeso_varredura') < time() - 6 * HOUR_IN_SECONDS) {
            // Erro de cadastro corrigido na Omie (ex.: CFOP do produto) é refeito sozinho, sem ninguém clicar
            $acao = (string) $o->get_meta('_aeeso_erro_acao');
            $o->update_meta_data('_aeeso_varredura', time()); $o->save();
        }
        if (!$acao) continue;
        aeeso_enfileirar($acao, [$o->get_id()], 60 + 60 * $passo++);
        if ($passo >= 30) break;
    }
});

/* ================================================================ NCM */

/** Produtos do pedido sem NCM válido (8 números): [id do produto => nome]. */
function aeeso_sem_ncm(WC_Order $o): array {
    $sem = [];
    foreach ($o->get_items() as $it) {
        $p = $it->get_product();
        if (!$p) continue;
        $fid = aeeso_id_fiscal($p);
        if (strlen((string) preg_replace('/\D/', '', (string) aeeso_fiscal($fid)['ncm'])) !== 8) $sem[$fid] = get_the_title($fid);
    }
    return $sem;
}
/** Onde corrigir o NCM de um produto (padrão: edição do produto, aba Omie). */
function aeeso_url_ncm(int $pid): string {
    return (string) apply_filters('aeeso_url_corrigir_ncm', admin_url('post.php?post=' . $pid . '&action=edit#aeeso'), $pid);
}
/** Links "Preencher NCM" para os produtos que travaram o pedido. */
function aeeso_links_ncm(WC_Order $o): string {
    $ids = array_filter(array_map('intval', explode(',', (string) $o->get_meta('_aeeso_sem_ncm'))));
    $l = [];
    foreach ($ids as $pid) if (get_post($pid)) $l[] = '<a href="' . esc_url(aeeso_url_ncm($pid)) . '">' . esc_html(get_the_title($pid)) . '</a>';
    return $l ? esc_html__('Fill in NCM:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . implode(', ', $l) : '';
}
function aeeso_meta_ncm(): string { return (string) apply_filters('aeeso_meta_ncm', '_aeeso_ncm'); }
// NCM salvo no produto → reenvia sozinho os pedidos que estavam travados por ele
$aeeso_ncm_salvo = function ($mid, $pid, $chave) {
    if ($chave !== aeeso_meta_ncm() || !aeeso_ativa()) return;
    $ids = wc_get_orders(['limit' => 100, 'return' => 'ids', 'meta_query' => [['key' => '_aeeso_sem_ncm', 'value' => ',' . (int) $pid . ',', 'compare' => 'LIKE']]]); // phpcs:ignore WordPress.DB.SlowDBQuery -- só roda quando o NCM de um produto é salvo
    foreach ($ids as $oid) aeeso_enfileirar('pedido', [(int) $oid], 30);
};
add_action('added_post_meta', $aeeso_ncm_salvo, 10, 3);
add_action('updated_post_meta', $aeeso_ncm_salvo, 10, 3);

/* ================================================================ Envio */

/** Cliente com CNPJ alfanumérico: inclui com código de integração próprio; se já existir, altera pelo mesmo código. */
function aeeso_cliente_alfanumerico(array $dc, string $ref): array {
    $dc['codigo_cliente_integracao'] = (string) apply_filters('aeeso_prefixo_cliente', 'wc-') . $dc['cnpj_cpf'];
    $r = aeeso_req('geral/clientes', 'IncluirCliente', $dc, $ref);
    if (!$r['ok'] && preg_match('/cliente j[aá] cadastrado.*com o id \[(\d+)\]/iu', $r['erro'], $mi)) return ['ok' => true, 'dados' => ['codigo_cliente_omie' => (int) $mi[1]], 'erro' => '', 'tentar_depois' => false];
    if (!$r['ok'] && preg_match('/j[aá] (existe|cadastrad)/iu', $r['erro'])) $r = aeeso_req('geral/clientes', 'AlterarCliente', $dc, $ref);
    /* translators: 1: CNPJ, 2: Omie error */
    if (!$r['ok'] && !$r['tentar_depois']) $r['erro'] = sprintf(__('CNPJ with letters (%1$s): %2$s If the customer already exists in Omie, check the record there.', 'ae-erp-sync-for-omie-and-woocommerce'), $dc['cnpj_cpf'], $r['erro']);
    return $r;
}
function aeeso_enviar_pedido($id): void {
    $o = wc_get_order((int) $id);
    // Pedido de outro ambiente (ou importado de outra plataforma) nunca vai para esta empresa na Omie
    if (!$o || $o->get_meta('_aeeso_pedido') || !$o->has_status(aeeso_status_enviar()) || !aeeso_pedido_no_ambiente($o)) return;
    // 0) Sem NCM a nota não sai: confere todos os produtos antes de gastar chamadas e aponta quais corrigir
    if ($sem = aeeso_sem_ncm($o)) {
        $o->update_meta_data('_aeeso_sem_ncm', ',' . implode(',', array_keys($sem)) . ',');
        $nomes = implode(', ', array_map(fn($n) => '"' . $n . '"', $sem));
        /* translators: %s: product names */
        aeeso_retentar($o, 'pedido', sprintf(_n('Product without NCM: %s', 'Products without NCM: %s', count($sem), 'ae-erp-sync-for-omie-and-woocommerce'), $nomes), false);
        return;
    }
    if ($inex = aeeso_ncm_inexistentes($o)) {
        $o->update_meta_data('_aeeso_sem_ncm', ',' . implode(',', array_keys($inex)) . ',');
        /* translators: %s: products and NCM */
        aeeso_retentar($o, 'pedido', sprintf(__('NCM not found in the NCM table: %s', 'ae-erp-sync-for-omie-and-woocommerce'), implode(', ', $inex)), false);
        return;
    }
    if ($o->get_meta('_aeeso_sem_ncm')) { $o->delete_meta_data('_aeeso_sem_ncm'); $o->save(); }
    // 1) Cliente
    $dc = aeeso_dados_cliente($o);
    if (empty($dc['cnpj_cpf'])) { aeeso_retentar($o, 'pedido', __('Order without CPF/CNPJ', 'ae-erp-sync-for-omie-and-woocommerce'), false); return; }
    $ref = 'pedido ' . $id;
    $rc = aeeso_req('geral/clientes', 'UpsertClienteCpfCnpj', $dc, $ref);
    // CNPJ com letras: a Omie liberou (10/04/2026) só IncluirCliente/AlterarCliente, não o Upsert por documento
    if (!$rc['ok'] && !$rc['tentar_depois'] && preg_match('/[A-Z]/', (string) $dc['cnpj_cpf'])) $rc = aeeso_cliente_alfanumerico($dc, $ref);
    if (!$rc['ok']) { aeeso_retentar($o, 'pedido', __('Customer:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . $rc['erro'], $rc['tentar_depois']); return; }
    $cli = (string) ($rc['dados']['codigo_cliente_omie'] ?? '');
    if ($o->get_customer_id() && $cli) update_user_meta($o->get_customer_id(), aeeso_mk('_aeeso_cliente'), $cli);
    if ($cli) $o->update_meta_data('_aeeso_cliente', $cli);
    // 2) Produtos (só os que mudaram desde o último envio a esta empresa)
    foreach ($o->get_items() as $it) {
        $p = $it->get_product();
        if (!$p) continue;
        $base = aeeso_produto_omie($p);
        $rp = aeeso_enviar_produto($base);
        /* translators: 1: product, 2: error */
        if (!$rp['ok']) { aeeso_retentar($o, 'pedido', sprintf(__('Product "%1$s": %2$s', 'ae-erp-sync-for-omie-and-woocommerce'), $base->get_name(), $rp['erro']), $rp['tentar_depois']); return; }
    }
    // 3) Pedido
    $dados = aeeso_dados_pedido($o, $cli);
    if (empty($dados['informacoes_adicionais']['codigo_conta_corrente'])) { aeeso_retentar($o, 'pedido', __('Omie bank account not set (WooCommerce → Settings → Integration → Omie)', 'ae-erp-sync-for-omie-and-woocommerce'), false); return; }
    $rp = aeeso_req('produtos/pedido', 'IncluirPedido', $dados, $ref);
    $cod = (string) ($rp['dados']['codigo_pedido'] ?? ''); $num = (string) ($rp['dados']['numero_pedido'] ?? '');
    if (!$rp['ok']) {
        // Produto que a loja achava que estava na Omie e não está (ex.: excluído lá): esquece o vínculo, reenvia e tenta de novo
        if (preg_match('/produto n[aã]o cadastrado.*integra[cç][aã]o \[([^\]]+)\]/iu', $rp['erro'], $mp)) {
            $pid = preg_match('/^wc_product_(\d+)$/', $mp[1], $mi) ? (int) $mi[1] : (aeeso_mapa_produtos()['int'][$mp[1]] ?? 0);
            if ($pid && !$o->get_meta('_aeeso_reenvio_produto_' . $pid)) {
                foreach (['_aeeso_produto', '_aeeso_hash', '_aeeso_cod_int'] as $k) delete_post_meta($pid, aeeso_mk($k));
                $o->update_meta_data('_aeeso_reenvio_produto_' . $pid, 1); $o->save();
                /* translators: %s: product name */
                $o->add_order_note(sprintf(__('Omie: product "%s" was not in Omie; sending it again and retrying the order.', 'ae-erp-sync-for-omie-and-woocommerce'), get_the_title($pid)));
                aeeso_enfileirar('pedido', [$o->get_id()], 20);
                return;
            }
        }
        // Já existe (reenvio depois de timeout): recupera o pedido em vez de duplicar
        if (!preg_match('/j[aá] (existe|cadastrad)/iu', $rp['erro'])) { aeeso_retentar($o, 'pedido', __('Order:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . $rp['erro'], $rp['tentar_depois']); return; }
        if (preg_match('/C[oó]digo \[(\d+)\].*N[uú]mero \[(\d+)\]/iu', $rp['erro'], $mm)) { $cod = $mm[1]; $num = $mm[2]; }
        else {
            $c = aeeso_req('produtos/pedido', 'ConsultarPedido', ['codigo_pedido_integracao' => 'wc' . $o->get_id()], $ref);
            $cod = (string) ($c['dados']['pedido_venda_produto']['cabecalho']['codigo_pedido'] ?? ''); $num = (string) ($c['dados']['pedido_venda_produto']['cabecalho']['numero_pedido'] ?? '');
        }
    }
    $o->update_meta_data('_aeeso_pedido', $cod ?: 'existente');
    $o->update_meta_data('_aeeso_numero', ltrim($num, '0'));
    $o->update_meta_data('_aeeso_status', 'integrado');
    update_option('aeeso_ultimo_envio_' . aeeso_ambiente(), time(), false);
    $o->update_meta_data('_aeeso_ambiente', aeeso_ambiente());
    $o->update_meta_data('_aeeso_app', aeeso_app_id());
    aeeso_limpar_erro($o);
    $o->save();
    $o->add_order_note($rp['ok']
        /* translators: 1: Omie order number, 2: environment (Test/Production) */
        ? sprintf(/* translators: %1$s: Omie order number, %2$s: environment */ __('Omie: sales order %1$s created (%2$s).', 'ae-erp-sync-for-omie-and-woocommerce'), ltrim($num, '0'), aeeso_nome_ambiente())
        /* translators: 1: Omie order number, 2: environment (Test/Production) */
        : sprintf(/* translators: %1$s: Omie order number, %2$s: environment */ __('Omie: sales order %1$s already existed and was linked (%2$s).', 'ae-erp-sync-for-omie-and-woocommerce'), ltrim($num, '0'), aeeso_nome_ambiente()));
    aeeso_ler_tributos($o);
    do_action('aeeso_pedido_integrado', $o);
    // 4) Faturar automaticamente só o que já está pago (a prazo fica na etapa de análise)
    if (aeeso_pedido_pago($o) && aeeso_cfg('faturar_auto', 1)) aeeso_enfileirar('faturar', [$o->get_id()], 30);
}
add_action('aeeso_faturar', function ($id) {
    if (!aeeso_travar('pedido')) { aeeso_enfileirar('faturar', [(int) $id], 60); return; }
    try { aeeso_faturar_pedido((int) $id); } finally { aeeso_destravar('pedido'); }
});
function aeeso_faturar_pedido(int $id): void {
    $o = wc_get_order($id);
    if (!$o || !$o->get_meta('_aeeso_pedido') || $o->get_meta('_aeeso_status') === 'faturado' || !aeeso_pedido_no_ambiente($o)) return;
    $r = aeeso_req('produtos/pedidovendafat', 'FaturarPedidoVenda', ['cCodIntPed' => 'wc' . $o->get_id()], 'pedido ' . $id);
    if (!$r['ok'] && preg_match('/j[aá] (foi |est[aá] )?faturad|faturamento j[aá]/iu', $r['erro'])) $r['ok'] = true; // faturado direto na Omie
    // Parcela/previsão no passado (pedido incluído dias antes de faturar): realinha a data do pedido para hoje e fatura de novo
    if (!$r['ok'] && !$o->get_meta('_aeeso_realinhado') && preg_match('/vencid|data de (vencimento|previs)|previs[aã]o.*anterior|data.*passad/iu', $r['erro'])) {
        $o->update_meta_data('_aeeso_realinhado', time()); $o->save_meta_data();
        $d = aeeso_dados_pedido($o, (string) $o->get_meta('_aeeso_cliente'));
        $a = aeeso_req('produtos/pedido', 'AlterarPedidoVenda', $d, 'pedido ' . $id);
        if ($a['ok']) {
            $o->add_order_note(__('Omie: the order date was in the past; the plugin updated it to today and is invoicing again.', 'ae-erp-sync-for-omie-and-woocommerce'));
            aeeso_enfileirar('faturar', [$o->get_id()], 30);
            return;
        }
    }
    if (!$r['ok']) { aeeso_retentar($o, 'faturar', __('Invoice:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . $r['erro'], $r['tentar_depois']); return; }
    $o->update_meta_data('_aeeso_status', 'faturado');
    aeeso_limpar_erro($o);
    $o->save();
    $o->add_order_note(__('Omie: invoicing requested. The invoice comes back to the order as soon as it is authorized.', 'ae-erp-sync-for-omie-and-woocommerce'));
    aeeso_enfileirar('nf', [$o->get_id()], 5 * MINUTE_IN_SECONDS);
}
/* Concluído na loja → etapa de entrega na Omie. Só depois da nota; se ainda não saiu, a NF autorizada dispara de novo. */
add_action('aeeso_entregue', function ($id) {
    $o = wc_get_order((int) $id);
    if (!$o || !$o->get_meta('_aeeso_pedido') || $o->get_meta('_aeeso_entregue') || !aeeso_status_entregue() || !$o->has_status(aeeso_status_entregue()) || !aeeso_pedido_no_ambiente($o)) return;
    if (!$o->get_meta('_aeeso_nf_chave')) return;
    $etapa = (string) aeeso_cfg('etapa_entregue', '70');
    $r = aeeso_req('produtos/pedido', 'TrocarEtapaPedido', ['codigo_pedido_integracao' => 'wc' . $o->get_id(), 'etapa' => $etapa], 'pedido ' . $id);
    if (!$r['ok']) {
        if ($r['tentar_depois']) aeeso_enfileirar('entregue', [$o->get_id()], 15 * MINUTE_IN_SECONDS);
        /* translators: %s: error */
        else $o->add_order_note(sprintf(__('Omie: could not move the order to the delivery stage (%s).', 'ae-erp-sync-for-omie-and-woocommerce'), $r['erro']));
        return;
    }
    $o->update_meta_data('_aeeso_entregue', current_time('mysql')); $o->save();
    /* translators: %s: stage code */
    $o->add_order_note(sprintf(__('Omie: order moved to the delivery stage (%s).', 'ae-erp-sync-for-omie-and-woocommerce'), $etapa));
});
add_action('aeeso_nf_autorizada', function (WC_Order $o) { if (aeeso_status_entregue() && $o->has_status(aeeso_status_entregue()) && !$o->get_meta('_aeeso_entregue')) aeeso_enfileirar('entregue', [$o->get_id()], 60); }, 20);
add_action('aeeso_cancelar', function ($id) {
    $o = wc_get_order((int) $id);
    if (!$o || !$o->get_meta('_aeeso_pedido') || !aeeso_pedido_no_ambiente($o)) return;
    $faturado = $o->get_meta('_aeeso_status') === 'faturado' || $o->get_meta('_aeeso_nf_numero');
    $r = $faturado
        ? aeeso_req('produtos/pedidovendafat', 'CancelarPedidoVenda', ['cCodIntPed' => 'wc' . $o->get_id()], 'pedido ' . $id)
        : aeeso_req('produtos/pedido', 'ExcluirPedido', ['codigo_pedido_integracao' => 'wc' . $o->get_id()], 'pedido ' . $id);
    if (!$r['ok'] && $faturado && preg_match('/prazo|24 ?h|horas|n[aã]o (é|e) (mais )?poss[ií]vel cancelar|cancelamento n[aã]o/iu', $r['erro'])) {
        aeeso_marcar_erro($o, 'cancelar', __('Invoice past the cancellation deadline: generate the return invoice in the Omie box of the order.', 'ae-erp-sync-for-omie-and-woocommerce') . ' (' . $r['erro'] . ')');
        $o->save();
        $o->add_order_note(__('Omie: the invoice can no longer be cancelled (deadline passed). Use "Generate return invoice" in the Omie box of the order.', 'ae-erp-sync-for-omie-and-woocommerce'));
        return;
    }
    if (!$r['ok']) { aeeso_retentar($o, 'cancelar', __('Cancel:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . $r['erro'], $r['tentar_depois']); return; }
    $o->update_meta_data('_aeeso_status', 'cancelado'); $o->save();
    $o->add_order_note($faturado ? __('Omie: order and invoice cancelled in Omie.', 'ae-erp-sync-for-omie-and-woocommerce') : __('Omie: order deleted in Omie.', 'ae-erp-sync-for-omie-and-woocommerce'));
});
