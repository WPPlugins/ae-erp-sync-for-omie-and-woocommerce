<?php
/**
 * Extras opcionais do financeiro, para qualquer forma de pagamento:
 *  - Taxa do pagamento lançada como despesa na conta corrente da Omie (uma vez por pedido).
 *  - NSU, bandeira e autorização do cartão enviados na baixa do recebimento.
 *
 * De onde vêm os dados, nesta ordem:
 *  1. filtro aeeso_dados_pagamento (qualquer plugin de pagamento pode informar);
 *  2. o que o plugin de pagamento gravou no pedido (Stripe, PayPal, Mercado Pago, PagSeguro, Cielo, Getnet, Rede, Asaas,
 *     Iugu, Pagar.me e outros: busca por nomes conhecidos e por padrão "fee/taxa", "nsu", "brand/bandeira");
 *  3. tabelas próprias do plugin oficial da Pagar.me (que não grava esses dados no pedido);
 *  4. para a taxa, sem valor real: o percentual + valor fixo configurado para aquela forma de pagamento.
 */
defined('ABSPATH') || exit;

/**
 * Formas de pagamento da tabela de taxas: as ativas na loja e as usadas em pedidos dos últimos 90 dias (um plugin ou tema
 * pode cobrar por fora e só gravar o id da forma no pedido). [id => nome que o cliente vê (nome técnico)].
 */
function aeeso_formas_pagamento(): array {
    $l = [];
    if (!function_exists('WC') || !WC()->payment_gateways()) return $l;
    $todas = WC()->payment_gateways()->payment_gateways();
    $usadas = get_transient('aeeso_formas_usadas');
    if (!is_array($usadas)) {
        $usadas = [];
        foreach (wc_get_orders(['limit' => 300, 'return' => 'objects', 'date_created' => '>' . (time() - 90 * DAY_IN_SECONDS), 'type' => 'shop_order']) as $o) {
            $m = (string) $o->get_payment_method();
            if ($m !== '' && !isset($usadas[$m])) $usadas[$m] = (string) $o->get_payment_method_title();
        }
        set_transient('aeeso_formas_usadas', $usadas, DAY_IN_SECONDS);
    }
    foreach ($todas as $id => $g) {
        if ($g->enabled !== 'yes' && !isset($usadas[$id])) continue;
        $tec = wp_strip_all_tags((string) $g->get_method_title());
        $vis = wp_strip_all_tags((string) ($g->get_title() ?: ($usadas[$id] ?? '')));
        $l[(string) $id] = $vis && mb_strtolower($vis) !== mb_strtolower($tec) ? $vis . ' (' . $tec . ')' : $tec;
    }
    foreach ($usadas as $id => $tit) if (!isset($l[$id])) $l[(string) $id] = $tit ?: (string) $id;
    return $l;
}
/** Taxa configurada por forma de pagamento: [id => ['pct' => float, 'fixo' => float]]. */
function aeeso_taxas_config(): array { return array_filter((array) get_option('aeeso_taxas_gateways', []), 'is_array'); }

/** Converte "R$ 1.234,56", "1234.56" ou centavos em reais. */
function aeeso_valor($v, bool $centavos = false): ?float {
    if (is_array($v) || is_object($v) || $v === '' || $v === null) return null;
    $s = trim(wp_strip_all_tags((string) $v));
    if (!preg_match('/\d/', $s)) return null;
    $s = (string) preg_replace('/[^\d,.\-]/', '', $s);
    if (strpos($s, ',') !== false) $s = str_replace(',', '.', str_replace('.', '', $s));
    $n = (float) $s;
    return $centavos ? $n / 100 : $n;
}

/**
 * Dados do pagamento do pedido: ['taxa' => ?float (R$), 'taxa_origem' => 'gateway'|'config'|'', 'nsu' => '', 'bandeira' => '', 'autorizacao' => '', 'tid' => ''].
 */
function aeeso_dados_pagamento(WC_Order $o): array {
    $d = ['taxa' => null, 'taxa_origem' => '', 'nsu' => '', 'bandeira' => '', 'autorizacao' => '', 'tid' => (string) $o->get_transaction_id()];

    // 2. Metadados do pedido gravados pelo plugin de pagamento
    $nomes_taxa = ['_stripe_fee', 'PayPal Transaction Fee', '_paypal_transaction_fee', '_ppcp_paypal_fees', '_mp_fee_amount', '_mercadopago_fee', 'Mercado Pago - Fee',
        '_pagseguro_fee', '_wc_pagseguro_fee', '_asaas_fee', '_iugu_taxes_paid_cents', '_pagarme_fee', '_wc_pagarme_fee', '_gateway_fee', '_payment_fee', '_taxa_gateway', '_taxa_pagamento'];
    $nomes_nsu = ['_nsu', 'nsu', '_cielo_nsu', '_wc_cielo_nsu', '_getnet_nsu', '_rede_nsu', '_acquirer_nsu', '_pagarme_nsu', '_mp_nsu', '_card_nsu', 'NSU'];
    $nomes_band = ['_card_brand', 'card_brand', '_cartao_bandeira', '_bandeira', '_wc_cielo_card_brand', '_payment_card_brand', '_stripe_card_brand', '_mp_card_brand', '_pagarme_card_brand', 'Bandeira', 'Card Brand'];
    $nomes_aut = ['_authorization_code', '_auth_code', '_cielo_authorization_code', '_codigo_autorizacao', '_acquirer_auth_code', 'Authorization Code'];
    $metas = [];
    foreach ($o->get_meta_data() as $m) { $md = $m->get_data(); if (is_scalar($md['value'])) $metas[(string) $md['key']] = (string) $md['value']; }
    // Devolve [chave, valor]: primeiro pelos nomes conhecidos, depois pelo padrão do nome
    $achar = function (array $nomes, string $padrao) use ($metas): array {
        foreach ($nomes as $k) if (isset($metas[$k]) && trim($metas[$k]) !== '') return [$k, trim($metas[$k])];
        foreach ($metas as $k => $v) if (trim($v) !== '' && preg_match($padrao, (string) $k)) return [(string) $k, trim($v)];
        return ['', ''];
    };
    [$kt, $t] = $achar($nomes_taxa, '/(^|_)(gateway_)?(fee|fees|taxa|tarifa)(_amount|_total)?$/i');
    $v = $t !== '' ? aeeso_valor($t, str_ends_with($kt, '_cents')) : null;
    if ($v !== null && $v > 0 && $v < (float) $o->get_total()) { $d['taxa'] = round($v, 2); $d['taxa_origem'] = 'gateway'; }
    $d['nsu'] = $achar($nomes_nsu, '/(^|_)nsu$/i')[1];
    $d['bandeira'] = $achar($nomes_band, '/(card_?brand|bandeira)$/i')[1];
    $d['autorizacao'] = $achar($nomes_aut, '/(auth(orization)?_code|autoriza(cao|ção))$/i')[1];

    // 3. Plugin oficial da Pagar.me: dados nas tabelas dele (o pedido só guarda o id da cobrança)
    if ($d['nsu'] === '' || $d['bandeira'] === '') {
        $pm = aeeso_dados_pagarme($o, $d['tid']);
        foreach (['nsu', 'bandeira', 'autorizacao'] as $c) if ($d[$c] === '' && !empty($pm[$c])) $d[$c] = (string) $pm[$c];
    }

    // 1. Filtro: o plugin de pagamento (ou o tema) tem a palavra final
    $d = (array) apply_filters('aeeso_dados_pagamento', $d, $o);

    // 4. Sem taxa real: percentual + fixo configurado para a forma de pagamento
    if (($d['taxa'] ?? null) === null) {
        $cfg = aeeso_taxas_config()[(string) $o->get_payment_method()] ?? null;
        if ($cfg && ((float) $cfg['pct'] > 0 || (float) $cfg['fixo'] > 0)) {
            $d['taxa'] = round((float) $o->get_total() * (float) $cfg['pct'] / 100 + (float) $cfg['fixo'], 2);
            $d['taxa_origem'] = 'config';
        }
    }
    $d['nsu'] = mb_substr(preg_replace('/[^\w\-]/', '', (string) $d['nsu']), 0, 20);
    $d['bandeira'] = mb_substr(ucfirst(strtolower(sanitize_text_field((string) $d['bandeira']))), 0, 30);
    $d['autorizacao'] = mb_substr(sanitize_text_field((string) $d['autorizacao']), 0, 20);
    return $d;
}
/**
 * Pagar.me (plugin oficial): a resposta da cobrança fica no pedido (_pagarme_response_data) e, em versões antigas, só nas
 * tabelas do plugin. Devolve NSU, autorização e bandeira da última transação.
 */
function aeeso_dados_pagarme(WC_Order $o, string $charge): array {
    $r = $o->get_meta('_pagarme_response_data');
    $r = is_string($r) ? json_decode($r, true) : json_decode((string) wp_json_encode($r), true);
    if (is_array($r)) {
        $tx = (array) ($r['charges'][0]['last_transaction'] ?? $r['last_transaction'] ?? []);
        if (is_string($r['postData']['tran_data'] ?? null)) $tx += (array) json_decode($r['postData']['tran_data'], true);
        $tx += (array) ($r['postData'] ?? []);
        $card = (array) ($tx['card'] ?? []);
        $res = ['nsu' => (string) ($tx['acquirer_nsu'] ?? ''), 'autorizacao' => (string) ($tx['acquirer_auth_code'] ?? ''), 'bandeira' => (string) ($card['brand'] ?? $tx['card_brand'] ?? '')];
        if (array_filter($res)) return $res;
    }
    if (!preg_match('/^ch_\w+$/', $charge)) return [];
    global $wpdb;
    $tc = $wpdb->prefix . 'pagarme_module_core_charge';
    $tt = $wpdb->prefix . 'pagarme_module_core_transaction';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $tt)) !== $tt) return []; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- tabela do plugin da Pagar.me, sem API
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- nomes de tabela fixos com o prefixo do site
    $row = $wpdb->get_row($wpdb->prepare("SELECT t.acquirer_nsu, t.acquirer_auth_code, t.card_data FROM {$tt} t JOIN {$tc} c ON c.id = t.charge_id WHERE c.pagarme_id = %s ORDER BY t.id DESC LIMIT 1", $charge), ARRAY_A);
    if (!$row) return [];
    $card = json_decode((string) $row['card_data'], true);
    return ['nsu' => (string) $row['acquirer_nsu'], 'autorizacao' => (string) $row['acquirer_auth_code'], 'bandeira' => is_array($card) ? (string) ($card['brand'] ?? $card['card_brand'] ?? '') : ''];
}

/* ================================================================ Taxa lançada como despesa */

add_action('aeeso_nf_autorizada', function (WC_Order $o) {
    if (aeeso_cfg('lancar_taxa', 0) && $o->is_paid() && !$o->get_meta('_aeeso_taxa_lanc')) aeeso_enfileirar('taxa', [$o->get_id()], 3 * MINUTE_IN_SECONDS);
}, 20);
add_action('aeeso_taxa', function ($id) {
    $o = wc_get_order((int) $id);
    if (!$o || $o->get_meta('_aeeso_taxa_lanc') || !aeeso_pedido_no_ambiente($o) || !aeeso_cfg('lancar_taxa', 0)) return;
    $cat = (string) aeeso_cfg('categoria_taxa');
    $d = aeeso_dados_pagamento($o);
    $taxa = round((float) ($d['taxa'] ?? 0), 2);
    if ($taxa <= 0 || $cat === '') {
        if ($cat === '') $o->add_order_note(__('Omie: payment fee not recorded: choose the expense category for fees in the Omie settings.', 'ae-erp-sync-for-omie-and-woocommerce'));
        return;
    }
    $pg = aeeso_pagamento($o);
    $quando = $o->get_date_paid() ? $o->get_date_paid()->getTimestamp() : time();
    $obs = sprintf(
        /* translators: 1: order number, 2: payment method, 3: source of the fee */
        __('Payment fee · order #%1$s · %2$s · %3$s', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_order_number(), $o->get_payment_method_title(),
        $d['taxa_origem'] === 'gateway' ? __('amount informed by the payment provider', 'ae-erp-sync-for-omie-and-woocommerce') : __('estimated by the rate set in the plugin', 'ae-erp-sync-for-omie-and-woocommerce'));
    if ($d['nsu']) $obs .= ' · NSU ' . $d['nsu'];
    $r = aeeso_req('financas/contacorrentelancamentos', 'IncluirLancCC', [
        'cCodIntLanc' => 'wc' . $o->get_id() . '-taxa',
        'cabecalho' => ['nCodCC' => $pg['conta'], 'dDtLanc' => wp_date('d/m/Y', $quando), 'nValorLanc' => $taxa],
        'detalhes' => ['cCodCateg' => $cat, 'cTipo' => 'TAR', 'cNumDoc' => (string) $o->get_order_number(), 'cObs' => mb_substr($obs, 0, 500)],
    ], 'pedido ' . $id);
    if ($r['ok'] || preg_match('/j[aá] (existe|cadastrad)/iu', $r['erro'])) {
        $o->update_meta_data('_aeeso_taxa_lanc', (string) $taxa);
        $o->save_meta_data();
        /* translators: %s: amount */
        $o->add_order_note(sprintf(__('Omie: payment fee of %s recorded as an expense in the bank account.', 'ae-erp-sync-for-omie-and-woocommerce'), wp_strip_all_tags(wc_price($taxa))));
    } elseif ($r['tentar_depois']) aeeso_enfileirar('taxa', [(int) $id], 15 * MINUTE_IN_SECONDS);
    /* translators: %s: error */
    else $o->add_order_note(sprintf(__('Omie: could not record the payment fee (%s). Record it manually in Omie.', 'ae-erp-sync-for-omie-and-woocommerce'), $r['erro']));
});
