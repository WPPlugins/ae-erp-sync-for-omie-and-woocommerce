<?php
/**
 * Financeiro: baixa na Omie do que já foi pago na loja. A Omie cria o contas a receber ao emitir a nota.
 * Pago na loja (cartão/Pix/boleto, ou parcela a prazo paga) → baixa lá; baixa desfeita na loja → cancela lá.
 *
 * Parcelas a prazo controladas pela loja: informe-as pelo filtro aeeso_parcelas_site e dispare
 * do_action('aeeso_parcela_paga', $pedido, $numero) e do_action('aeeso_parcela_estornada', $pedido, $numero, $era_pago).
 */
defined('ABSPATH') || exit;

add_action('aeeso_nf_autorizada', function (WC_Order $o) {
    if (!aeeso_cfg('baixar_recebimentos', 0)) return;
    $parc = aeeso_parcelas_site($o);
    if (!$parc) { if ($o->is_paid()) aeeso_enfileirar('receber', [$o->get_id(), 0], 2 * MINUTE_IN_SECONDS); return; }
    foreach ($parc as $i => $x) if (($x['status'] ?? '') === 'pago') aeeso_enfileirar('receber', [$o->get_id(), $i + 1], 2 * MINUTE_IN_SECONDS);
});
add_action('aeeso_parcela_paga', function ($o, $n) {
    // Sem nota ainda, a conta não existe na Omie: a baixa acontece quando a NF for autorizada (gancho acima)
    if ($o instanceof WC_Order && aeeso_ativa() && aeeso_cfg('baixar_recebimentos', 0) && $o->get_meta('_aeeso_nf_chave')) aeeso_enfileirar('receber', [$o->get_id(), (int) $n], 60);
}, 10, 2);
add_action('aeeso_receber', function ($id, $parcela) {
    $o = wc_get_order((int) $id);
    $cli = $o ? (int) ($o->get_meta('_aeeso_cliente') ?: get_user_meta($o->get_customer_id(), aeeso_mk('_aeeso_cliente'), true)) : 0;
    if (!$o || !$cli || !$o->get_meta('_aeeso_numero') || !aeeso_pedido_no_ambiente($o)) return;
    $feitas = (array) $o->get_meta('_aeeso_baixas');
    $r = aeeso_req('financas/contareceber', 'ListarContasReceber', ['pagina' => 1, 'registros_por_pagina' => 100, 'filtrar_cliente' => $cli, 'filtrar_apenas_titulos_em_aberto' => 'S'], 'pedido ' . $id);
    if (!$r['ok']) { if ($r['tentar_depois']) aeeso_enfileirar('receber', [(int) $id, (int) $parcela], 15 * MINUTE_IN_SECONDS); return; }
    $chave = (string) $o->get_meta('_aeeso_nf_chave'); $num = ltrim((string) $o->get_meta('_aeeso_numero'), '0');
    $titulos = array_filter((array) ($r['dados']['conta_receber_cadastro'] ?? []), fn($t) => ($chave && ($t['chave_nfe'] ?? '') === $chave) || ltrim((string) ($t['numero_pedido'] ?? ''), '0') === $num);
    if (!$titulos) { // título ainda não gerado: tenta mais tarde (até 6x)
        $n = (int) $o->get_meta('_aeeso_receber_tent');
        if ($n < 6) { $o->update_meta_data('_aeeso_receber_tent', $n + 1); $o->save(); aeeso_enfileirar('receber', [(int) $id, (int) $parcela], HOUR_IN_SECONDS); }
        return;
    }
    $pg = aeeso_pagamento($o);
    $parc = aeeso_parcelas_site($o);
    // Parcela a prazo que deixou de estar paga (baixa desfeita enquanto esperava na fila): não baixa
    if ($parcela && $parc && ($parc[$parcela - 1]['status'] ?? '') !== 'pago') return;
    $canceladas = (array) $o->get_meta('_aeeso_baixas_canceladas');
    $dp = null;
    foreach ($titulos as $t) {
        $np = (int) strtok((string) ($t['numero_parcela'] ?? '1'), '/');
        if ($parcela && $np !== (int) $parcela) continue;
        // A Omie não aceita repetir o código de uma baixa cancelada: depois de um estorno, usa um sufixo novo
        $nc = count(array_filter($canceladas, fn($c) => strpos((string) $c, 'wc' . $o->get_id() . '-' . $np) === 0));
        $cod_baixa = 'wc' . $o->get_id() . '-' . $np . ($nc ? '-r' . $nc : '');
        if (in_array($cod_baixa, $feitas, true)) continue;
        $quando = $parcela && !empty($parc[$parcela - 1]['pago_em']) ? strtotime((string) $parc[$parcela - 1]['pago_em']) : ($o->get_date_paid() ? $o->get_date_paid()->getTimestamp() : time());
        /* translators: 1: order number, 2: payment method */
        $obs = sprintf(__('Paid in the store · order #%1$s · %2$s', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_order_number(), $o->get_payment_method_title());
        $baixa = ['codigo_lancamento' => (int) $t['codigo_lancamento_omie'], 'codigo_baixa_integracao' => $cod_baixa, 'codigo_conta_corrente' => $pg['conta'],
            'valor' => round((float) $t['valor_documento'], 2), 'data' => wp_date('d/m/Y', $quando)];
        if (aeeso_cfg('enviar_nsu', 0) && !$parcela) { // NSU/bandeira são da transação do gateway, não de parcela a prazo da loja
            $dp = $dp ?? aeeso_dados_pagamento($o);
            if ($dp['nsu'] !== '') $baixa['nsu'] = $dp['nsu'];
            foreach (['bandeira' => __('brand', 'ae-erp-sync-for-omie-and-woocommerce'), 'autorizacao' => __('authorization', 'ae-erp-sync-for-omie-and-woocommerce'), 'tid' => 'TID'] as $c => $rot) if ($dp[$c] !== '') $obs .= ' · ' . $rot . ' ' . $dp[$c];
        }
        $baixa['observacao'] = mb_substr($obs, 0, 500);
        $b = aeeso_req('financas/contareceber', 'LancarRecebimento', $baixa, 'pedido ' . $id);
        if ($b['ok'] || preg_match('/j[aá] (existe|cadastrad|baixad|liquidad)/iu', $b['erro'])) {
            $feitas[] = $cod_baixa;
            /* translators: %d: installment number */
            $o->add_order_note(sprintf(__('Omie: receipt of installment %d settled in accounts receivable.', 'ae-erp-sync-for-omie-and-woocommerce'), $np));
        } elseif ($b['tentar_depois']) aeeso_enfileirar('receber', [(int) $id, (int) $parcela], 15 * MINUTE_IN_SECONDS);
        /* translators: 1: installment number, 2: error */
        else $o->add_order_note(sprintf(__('Omie: could not settle the receipt of installment %1$d (%2$s). Settle it manually in Omie.', 'ae-erp-sync-for-omie-and-woocommerce'), $np, $b['erro']));
    }
    $o->update_meta_data('_aeeso_baixas', array_values(array_unique($feitas))); $o->save();
}, 10, 2);

// Baixa desfeita na loja: tira da fila a baixa que ainda não foi e cancela na Omie a que já foi
add_action('aeeso_parcela_estornada', function ($o, $n, $era_pago) {
    if (!$o instanceof WC_Order || !$era_pago || !function_exists('as_unschedule_all_actions')) return;
    $n = (int) $n;
    as_unschedule_all_actions('aeeso_receber', [$o->get_id(), $n], AEESO_GRUPO);
    $feita = array_values(array_filter((array) $o->get_meta('_aeeso_baixas'), fn($c) => preg_match('/^wc' . $o->get_id() . '-' . $n . '(-r\d+)?$/', (string) $c)));
    if (!$feita) return;
    if (aeeso_ativa()) { aeeso_enfileirar('receber_cancelar', [$o->get_id(), $n], 30); return; }
    /* translators: %d: installment number */
    $o->add_order_note(sprintf(__('Omie: installment %d is still settled in Omie (integration switched off). Cancel the receipt manually in Omie accounts receivable.', 'ae-erp-sync-for-omie-and-woocommerce'), $n));
}, 10, 3);
add_action('aeeso_receber_cancelar', function ($id, $parcela) {
    $o = wc_get_order((int) $id);
    if (!$o) return;
    $feitas = (array) $o->get_meta('_aeeso_baixas');
    $alvo = array_values(array_filter($feitas, fn($c) => preg_match('/^wc' . $o->get_id() . '-' . (int) $parcela . '(-r\d+)?$/', (string) $c)));
    if (!$alvo) return;
    $cod = end($alvo);
    $r = aeeso_req('financas/contareceber', 'CancelarRecebimento', ['codigo_baixa' => 0, 'codigo_baixa_integracao' => $cod], 'pedido ' . $id);
    if ($r['ok'] || preg_match('/n[aã]o (encontrad|localizad|existe)|j[aá] (cancelad|estornad)/iu', (string) $r['erro'])) {
        $o->update_meta_data('_aeeso_baixas', array_values(array_diff($feitas, [$cod])));
        $o->update_meta_data('_aeeso_baixas_canceladas', array_values(array_merge((array) $o->get_meta('_aeeso_baixas_canceladas'), [$cod])));
        $o->save();
        /* translators: %d: installment number */
        $o->add_order_note(sprintf(__('Omie: receipt of installment %d cancelled in accounts receivable (settlement undone in the store).', 'ae-erp-sync-for-omie-and-woocommerce'), (int) $parcela));
    } elseif ($r['tentar_depois']) {
        aeeso_enfileirar('receber_cancelar', [(int) $id, (int) $parcela], 15 * MINUTE_IN_SECONDS);
    } else {
        /* translators: 1: installment number, 2: error */
        $o->add_order_note(sprintf(__('Omie: could not cancel the receipt of installment %1$d (%2$s). Cancel it manually in Omie accounts receivable.', 'ae-erp-sync-for-omie-and-woocommerce'), (int) $parcela, $r['erro']));
    }
}, 10, 2);
