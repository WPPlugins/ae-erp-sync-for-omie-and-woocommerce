<?php
/**
 * NF-e de volta ao pedido: número, série e chave ficam no pedido; DANFE e XML são buscados na Omie a cada clique
 * (download protegido para o dono do pedido e a equipe).
 */
defined('ABSPATH') || exit;

add_action('aeeso_nf', 'aeeso_buscar_nf');
/**
 * Reforma Tributária: IBS e CBS não são enviados pela loja; a Omie calcula pelo cenário fiscal. Aqui a loja só lê os totais
 * calculados (ConsultarPedido → total_pedido) e guarda no pedido, para a equipe conferir.
 */
function aeeso_ler_tributos(WC_Order $o): void {
    $c = aeeso_req('produtos/pedido', 'ConsultarPedido', ['codigo_pedido_integracao' => 'wc' . $o->get_id()], 'pedido ' . $o->get_id());
    $t = (array) ($c['dados']['pedido_venda_produto']['total_pedido'] ?? []);
    if (!$c['ok'] || !$t) return;
    $o->update_meta_data('_aeeso_tributos', array_filter([
        'base_ibs_cbs' => (float) ($t['base_ibs_cbs'] ?? 0), 'ibs' => (float) ($t['valor_ibs'] ?? 0), 'cbs' => (float) ($t['valor_cbs'] ?? 0),
        'icms' => (float) ($t['valor_icms'] ?? 0), 'st' => (float) ($t['valor_st'] ?? 0), 'ipi' => (float) ($t['valor_ipi'] ?? 0),
    ], fn($v) => $v > 0));
    $o->save_meta_data();
}
/**
 * StatusPedido traz a etapa, a NF autorizada (número, chave e links de DANFE/XML válidos por 1 dia) e se o pedido foi
 * cancelado. Também é o que o botão "Atualizar da Omie" do pedido executa. Devolve o resultado da chamada.
 */
function aeeso_buscar_nf($id): array {
    $o = wc_get_order((int) $id);
    if (!$o || !$o->get_meta('_aeeso_pedido')) return ['ok' => false, 'dados' => [], 'erro' => __('Order is not in Omie yet.', 'ae-erp-sync-for-omie-and-woocommerce'), 'tentar_depois' => false];
    $s = aeeso_req('produtos/pedido', 'StatusPedido', ['codigo_pedido_integracao' => 'wc' . $o->get_id()], 'pedido ' . $id);
    $de_novo = function () use ($o) {
        $n = (int) $o->get_meta('_aeeso_nf_tentativas');
        if ($n >= 48) return; // ~2 dias procurando; depois só pelo webhook ou pelo botão
        $o->update_meta_data('_aeeso_nf_tentativas', $n + 1); $o->save();
        aeeso_enfileirar('nf', [$o->get_id()], $n < 6 ? 10 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS);
    };
    if (!$s['ok']) { $de_novo(); return $s; }
    $d = $s['dados'];
    // Etapa atual (a descrição só vem no webhook; se a etapa mudou, fica só o código)
    if (isset($d['etapa']) && (string) $d['etapa'] !== '' && strtok((string) $o->get_meta('_aeeso_etapa'), '|') !== (string) $d['etapa']) {
        $o->update_meta_data('_aeeso_etapa', sanitize_text_field((string) $d['etapa']) . '|'); $o->save();
    }
    // Cancelado/excluído direto na Omie: avisa a equipe (não cancela o pedido da loja sozinho, pode haver reembolso)
    if (($d['cancelada'] ?? '') === 'S' && !in_array($o->get_meta('_aeeso_status'), ['cancelado', 'cancelado_omie'], true)) {
        $o->update_meta_data('_aeeso_status', 'cancelado_omie'); $o->save();
        $o->add_order_note(__('Omie: the order/invoice was CANCELLED in Omie. Check whether the store order should also be cancelled and refunded.', 'ae-erp-sync-for-omie-and-woocommerce'));
        return $s;
    }
    $nf = null;
    foreach ((array) ($d['ListaNfe'] ?? []) as $n) if (!empty($n['chave_nfe']) && !empty($n['protocolo']) && ($n['tipo'] ?? 'S') !== 'E') $nf = $n;
    if (!$nf) { if (($d['faturada'] ?? '') !== 'N' || $o->get_meta('_aeeso_status') === 'faturado') $de_novo(); return $s; }
    $novo = $o->get_meta('_aeeso_nf_chave') !== (string) $nf['chave_nfe'];
    $o->update_meta_data('_aeeso_nf_numero', ltrim((string) $nf['numero_nfe'], '0'));
    $o->update_meta_data('_aeeso_nf_serie', (string) ($nf['serie_nfe'] ?? ''));
    $o->update_meta_data('_aeeso_nf_chave', (string) $nf['chave_nfe']);
    $o->update_meta_data('_aeeso_nf_data', trim(($nf['data_emissao'] ?? '') . ' ' . ($nf['hora_emissao'] ?? '')));
    $o->update_meta_data('_aeeso_status', 'faturado');
    $o->save();
    if ($novo) {
        /* translators: %s: NF-e number */
        $o->add_order_note(sprintf(__('Omie: NF-e %s authorized. DANFE and XML are available on the order (fetched from Omie on each click).', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_meta('_aeeso_nf_numero')));
        do_action('aeeso_nf_autorizada', $o);
    }
    return $s;
}
/** Links de DANFE/XML da Omie (válidos por 1 dia; cache de 12 h para não consultar a cada clique). */
function aeeso_nf_urls(WC_Order $o, bool $renovar = false): array {
    $k = 'aeeso_nf_links_' . $o->get_id();
    if (!$renovar && is_array($c = get_transient($k))) return $c;
    $s = aeeso_req('produtos/pedido', 'StatusPedido', ['codigo_pedido_integracao' => 'wc' . $o->get_id()], 'pedido ' . $o->get_id());
    foreach ((array) ($s['dados']['ListaNfe'] ?? []) as $n) {
        if (($n['chave_nfe'] ?? '') !== $o->get_meta('_aeeso_nf_chave')) continue;
        $u = ['pdf' => (string) ($n['danfe'] ?? ''), 'xml' => (string) ($n['xml_distr'] ?? '')];
        set_transient($k, $u, 12 * HOUR_IN_SECONDS);
        return $u;
    }
    return [];
}
/**
 * Baixa um arquivo (DANFE/XML) cujo endereço veio da API: só https, só hosts da Omie e do armazenamento dela
 * (filtro aeeso_hosts_arquivos, subdomínios aceitos) e por wp_safe_remote_get, que recusa endereços internos.
 */
function aeeso_baixar(string $url) {
    $p = wp_parse_url($url);
    $host = strtolower((string) ($p['host'] ?? ''));
    $ok = ($p['scheme'] ?? '') === 'https' && $host !== '';
    if ($ok) {
        $ok = false;
        foreach ((array) apply_filters('aeeso_hosts_arquivos', ['omie.com.br', 'amazonaws.com']) as $h) { // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- lista de hosts permitidos para baixar a NF-e da API, nada é carregado de fora
            $h = strtolower((string) $h);
            if ($host === $h || str_ends_with($host, '.' . $h)) { $ok = true; break; }
        }
    }
    if (!$ok) {
        aeeso_log(__('Invoice file', 'ae-erp-sync-for-omie-and-woocommerce'), 'erro', sprintf(
            /* translators: %s: host name */
            __('Address not allowed (%s). Add the host with the aeeso_hosts_arquivos filter if it is from Omie.', 'ae-erp-sync-for-omie-and-woocommerce'), $host ?: '-'));
        return new WP_Error('aeeso_host', 'host');
    }
    return wp_safe_remote_get($url, ['timeout' => 25]);
}
/** Endereço protegido de download da NF (pdf ou xml). */
function aeeso_nf_url(WC_Order $o, string $tipo): string {
    $q = ['aeeso_nf' => $tipo === 'xml' ? 'xml' : 'pdf', 'pedido' => $o->get_id()];
    // Pedido de convidado: a chave do pedido prova que o link veio do próprio pedido (o nonce sozinho vale para qualquer visitante)
    if (!$o->get_customer_id()) $q['key'] = $o->get_order_key();
    return wp_nonce_url(add_query_arg($q, home_url('/')), 'aeeso_nf_' . $o->get_id());
}
/** Download protegido da NF (dono do pedido ou equipe): busca na Omie e entrega com o nome certo. */
add_action('init', function () {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- o nonce depende do pedido e é conferido logo abaixo, antes de qualquer ação
    if (empty($_GET['aeeso_nf']) || empty($_GET['pedido'])) return;
    $o = wc_get_order(absint($_GET['pedido']));
    $nonce = sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? ''));
    $equipe = current_user_can('edit_shop_orders');
    $dono = $o && ($o->get_customer_id() ? (int) $o->get_customer_id() === get_current_user_id() : $o->key_is_valid(sanitize_text_field(wp_unslash($_GET['key'] ?? ''))));
    if (!$o || (!$equipe && !$dono) || !wp_verify_nonce($nonce, 'aeeso_nf_' . $o->get_id())) wp_die(esc_html__('Access denied.', 'ae-erp-sync-for-omie-and-woocommerce'), 403);
    if (!$o->get_meta('_aeeso_nf_chave')) wp_die(esc_html__('This order does not have an invoice yet.', 'ae-erp-sync-for-omie-and-woocommerce'), 404);
    $tipo = sanitize_key(wp_unslash($_GET['aeeso_nf'])) === 'xml' ? 'xml' : 'pdf';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    $corpo = '';
    foreach ([false, true] as $renovar) { // link do cache expirado → pede um novo uma vez
        $url = aeeso_nf_urls($o, $renovar)[$tipo] ?? '';
        if (!$url) continue;
        $r = aeeso_baixar($url);
        if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200 && ($corpo = wp_remote_retrieve_body($r))) break;
        $corpo = '';
    }
    if (!$corpo) {
        wp_die(esc_html__('The invoice is temporarily unavailable. Try again in a few minutes.', 'ae-erp-sync-for-omie-and-woocommerce') . '<br><br>' . esc_html__('You can also look it up by the access key on the NF-e portal:', 'ae-erp-sync-for-omie-and-woocommerce')
            . '<br><code>' . esc_html(trim(chunk_split((string) $o->get_meta('_aeeso_nf_chave'), 4, ' '))) . '</code>', esc_html__('Invoice', 'ae-erp-sync-for-omie-and-woocommerce'), ['response' => 503, 'back_link' => true]);
    }
    nocache_headers();
    header('Content-Type: ' . ($tipo === 'xml' ? 'application/xml' : 'application/pdf'));
    header('Content-Disposition: attachment; filename="NF-' . sanitize_file_name((string) $o->get_meta('_aeeso_nf_numero')) . '.' . $tipo . '"');
    echo $corpo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- arquivo binário (PDF/XML) vindo da Omie
    exit;
});
/** "NF-e 123 · DANFE (PDF) · XML" para o pedido (vazio se ainda não tem nota). */
function aeeso_nf_links(WC_Order $o): string {
    if (!$o->get_meta('_aeeso_nf_chave')) return '';
    /* translators: %s: NF-e number */
    return '<span class="aeeso-nf">' . esc_html(sprintf(__('NF-e %s', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_meta('_aeeso_nf_numero'))) . ' · <a href="' . esc_url(aeeso_nf_url($o, 'pdf')) . '">' . esc_html__('DANFE (PDF)', 'ae-erp-sync-for-omie-and-woocommerce') . '</a> · <a href="' . esc_url(aeeso_nf_url($o, 'xml')) . '">XML</a></span>';
}
// Cliente: nota fiscal no detalhe do pedido (Minha conta e página de pedido recebido)
add_action('woocommerce_order_details_after_order_table', function ($o) {
    if (!$o instanceof WC_Order || !($h = aeeso_nf_links($o))) return;
    $html = '<section class="woocommerce-aeeso-nf"><h2>' . esc_html__('Invoice', 'ae-erp-sync-for-omie-and-woocommerce') . '</h2><p>' . $h . '</p></section>';
    echo wp_kses_post(apply_filters('aeeso_nf_html_cliente', $html, $o, $h));
}, 5);
