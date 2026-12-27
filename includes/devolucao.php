<?php
/**
 * NF de devolução, sempre manual: a SEFAZ só deixa cancelar a nota até 24 h depois da emissão; depois disso, devolução de
 * mercadoria (total ou parcial) exige NF de devolução. A equipe abre "Gerar NF de devolução" no bloco Omie do pedido,
 * escolhe os itens, as quantidades e o motivo, e o plugin registra na Omie (DevolverPedido) e emite a nota
 * (FaturarDevolucaoVenda). DANFE e XML da devolução ficam no pedido, buscados na Omie a cada clique.
 */
defined('ABSPATH') || exit;

function aeeso_devolucoes(WC_Order $o): array { return array_values(array_filter((array) $o->get_meta('_aeeso_devolucoes'), 'is_array')); }
function aeeso_url_devolucao(WC_Order $o): string { return admin_url('admin.php?page=aeeso&devolver=' . $o->get_id()); }
/** O pedido pode ter NF de devolução? (nota autorizada, no ambiente em uso, e ainda sobra algo a devolver) */
function aeeso_pode_devolver(WC_Order $o): bool {
    if (!$o->get_meta('_aeeso_nf_chave') || !aeeso_pedido_no_ambiente($o) || !aeeso_ativa()) return false;
    foreach (aeeso_saldo_devolucao($o) as $q) if ($q > 0) return true;
    return false;
}
/** Quanto ainda dá para devolver de cada item: [id do item => quantidade]. */
function aeeso_saldo_devolucao(WC_Order $o): array {
    $s = [];
    foreach ($o->get_items() as $iid => $it) $s[$iid] = (float) $it->get_quantity();
    foreach (aeeso_devolucoes($o) as $d) foreach ((array) ($d['itens'] ?? []) as $iid => $q) if (isset($s[$iid])) $s[$iid] = max(0, $s[$iid] - (float) $q);
    return $s;
}

/** Registra a devolução na Omie e emite a NF. $itens = [id do item => quantidade] (vazio = devolução integral). */
function aeeso_devolver(WC_Order $o, array $itens, int $motivo): array {
    $saldo = aeeso_saldo_devolucao($o);
    $lista = []; $tudo = true;
    foreach ($saldo as $iid => $max) {
        $q = isset($itens[$iid]) ? min($max, max(0, (float) $itens[$iid])) : 0;
        if ($q < $max) $tudo = false;
        if ($q <= 0) continue;
        $it = $o->get_item($iid);
        $p = $it && $it instanceof WC_Order_Item_Product ? $it->get_product() : null;
        $cod = $p ? (int) aeeso_cod_omie(aeeso_produto_omie($p)->get_id()) : 0;
        if (!$cod) return ['ok' => false, 'erro' => sprintf(
            /* translators: %s: product name */
            __('Product "%s" is not linked to Omie.', 'ae-erp-sync-for-omie-and-woocommerce'), $it ? $it->get_name() : $iid)];
        $lista[] = ['codigo_produto' => $cod, 'quantidade' => $q];
        $itens[$iid] = $q;
    }
    if (!$lista) return ['ok' => false, 'erro' => __('Choose at least one item and quantity to return.', 'ae-erp-sync-for-omie-and-woocommerce')];
    $param = ['codigo_pedido_integracao' => 'wc' . $o->get_id(), 'nIdMotivDevol' => $motivo];
    if (!$tudo || aeeso_devolucoes($o)) $param['itens'] = $lista; // devolução integral vai sem itens (a Omie devolve tudo)
    $r = aeeso_req('produtos/pedido', 'DevolverPedido', $param, 'pedido ' . $o->get_id());
    if (!$r['ok']) return ['ok' => false, 'erro' => aeeso_dica_erro($r['erro'])];
    $id_dev = (int) ($r['dados']['nIdDevolucao'] ?? 0);
    $dev = ['id' => $id_dev, 'em' => current_time('mysql'), 'itens' => array_filter(array_map('floatval', $itens)), 'motivo' => $motivo, 'nf' => '', 'chave' => '', 'status' => 'registrada',
        'por' => get_current_user_id()];
    $todas = aeeso_devolucoes($o);
    $todas[] = $dev;
    $o->update_meta_data('_aeeso_devolucoes', $todas);
    $o->save_meta_data();
    /* translators: %s: Omie return ID */
    $o->add_order_note(sprintf(__('Omie: return registered (ID %s). Issuing the return invoice.', 'ae-erp-sync-for-omie-and-woocommerce'), $id_dev));
    return aeeso_faturar_devolucao($o, $id_dev);
}
/** Emite (ou tenta de novo) a NF de uma devolução já registrada na Omie. */
function aeeso_faturar_devolucao(WC_Order $o, int $id_dev): array {
    $r = aeeso_req('produtos/devolucaovendafaturamento', 'FaturarDevolucaoVenda', ['nCodDevol' => $id_dev], 'pedido ' . $o->get_id());
    $todas = aeeso_devolucoes($o);
    foreach ($todas as &$d) {
        if ((int) $d['id'] !== $id_dev) continue;
        if (!$r['ok']) { $d['status'] = 'erro'; $d['erro'] = mb_substr($r['erro'], 0, 300); break; }
        $nf = (array) (($r['dados']['ListaNfe'] ?? [])[0] ?? []);
        $d['status'] = !empty($nf['cChaveNfe']) ? 'emitida' : 'faturando';
        $d['nf'] = ltrim((string) ($nf['cNumNfe'] ?? ''), '0');
        $d['chave'] = (string) ($nf['cChaveNfe'] ?? '');
        unset($d['erro']);
    }
    unset($d);
    $o->update_meta_data('_aeeso_devolucoes', $todas);
    $o->save_meta_data();
    if (!$r['ok']) {
        /* translators: %s: error */
        $o->add_order_note(sprintf(__('Omie: the return invoice was not issued (%s). The return is registered; use "Issue return invoice" again after fixing it.', 'ae-erp-sync-for-omie-and-woocommerce'), $r['erro']));
        aeeso_avisar($o, $r['erro']);
        return ['ok' => false, 'erro' => aeeso_dica_erro($r['erro'])];
    }
    $nfn = '';
    foreach ($todas as $d) if ((int) $d['id'] === $id_dev) $nfn = (string) $d['nf'];
    /* translators: %s: invoice number */
    $o->add_order_note($nfn ? sprintf(__('Omie: return invoice NF-e %s issued.', 'ae-erp-sync-for-omie-and-woocommerce'), $nfn) : __('Omie: return invoice requested; the number shows up when it is authorized.', 'ae-erp-sync-for-omie-and-woocommerce'));
    return ['ok' => true, 'erro' => ''];
}
/** Links do DANFE/XML da devolução (StatusDevolucaoVenda devolve links válidos por pouco tempo; cache de 6 h). */
function aeeso_dev_urls(WC_Order $o, int $id_dev, bool $renovar = false): array {
    $k = 'aeeso_dev_' . $o->get_id() . '_' . $id_dev;
    if (!$renovar && is_array($c = get_transient($k))) return $c;
    $r = aeeso_req('produtos/devolucaovendafaturamento', 'StatusDevolucaoVenda', ['nCodDevol' => $id_dev], 'pedido ' . $o->get_id());
    $nf = (array) (($r['dados']['ListaNfe'] ?? [])[0] ?? []);
    if (empty($nf['cChaveNfe'])) return [];
    $u = ['pdf' => (string) ($nf['cUrlDanfe'] ?? ''), 'xml' => (string) ($nf['cXmlDistr'] ?? ''), 'nf' => ltrim((string) ($nf['cNumNfe'] ?? ''), '0'), 'chave' => (string) $nf['cChaveNfe']];
    set_transient($k, $u, 6 * HOUR_IN_SECONDS);
    return $u;
}
// Download protegido da NF de devolução (só equipe)
add_action('admin_post_aeeso_nf_dev', function () {
    $id = absint($_GET['pedido'] ?? 0); $dev = absint($_GET['dev'] ?? 0);
    check_admin_referer('aeeso_nf_dev_' . $id . '_' . $dev);
    if (!current_user_can('edit_shop_orders')) wp_die(esc_html__('You do not have permission to do this.', 'ae-erp-sync-for-omie-and-woocommerce'), 403);
    $o = wc_get_order($id);
    $tipo = sanitize_key(wp_unslash($_GET['tipo'] ?? '')) === 'xml' ? 'xml' : 'pdf';
    $u = $o ? aeeso_dev_urls($o, $dev) : [];
    if (!$u) wp_die(esc_html__('The return invoice is not available yet. Try again in a few minutes.', 'ae-erp-sync-for-omie-and-woocommerce'), 404);
    if ($tipo === 'xml') {
        $corpo = (string) $u['xml'];
        if (!str_starts_with(ltrim($corpo), '<')) { $r = aeeso_baixar($corpo); $corpo = is_wp_error($r) ? '' : (string) wp_remote_retrieve_body($r); }
    } else {
        $r = aeeso_baixar((string) $u['pdf']);
        $corpo = is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200 ? '' : (string) wp_remote_retrieve_body($r);
    }
    if ($corpo === '') wp_die(esc_html__('The return invoice is not available yet. Try again in a few minutes.', 'ae-erp-sync-for-omie-and-woocommerce'), 503);
    nocache_headers();
    header('Content-Type: ' . ($tipo === 'xml' ? 'application/xml' : 'application/pdf'));
    header('Content-Disposition: attachment; filename="NF-devolucao-' . sanitize_file_name((string) $u['nf']) . '.' . $tipo . '"');
    echo $corpo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- arquivo da Omie (PDF/XML)
    exit;
});
function aeeso_url_nf_dev(WC_Order $o, int $dev, string $tipo): string {
    return wp_nonce_url(admin_url('admin-post.php?action=aeeso_nf_dev&pedido=' . $o->get_id() . '&dev=' . $dev . '&tipo=' . $tipo), 'aeeso_nf_dev_' . $o->get_id() . '_' . $dev);
}

// Formulário (tela WooCommerce → Omie com ?devolver=ID)
add_action('admin_post_aeeso_devolver', function () {
    $id = absint($_POST['pedido'] ?? 0);
    check_admin_referer('aeeso_devolver_' . $id);
    if (!current_user_can('edit_shop_orders')) wp_die(esc_html__('You do not have permission to do this.', 'ae-erp-sync-for-omie-and-woocommerce'), 403);
    $o = wc_get_order($id);
    if (!$o) wp_die(esc_html__('Order not found.', 'ae-erp-sync-for-omie-and-woocommerce'), 404);
    $dev = absint($_POST['reemitir'] ?? 0);
    if ($dev) $r = aeeso_faturar_devolucao($o, $dev);
    else {
        $itens = [];
        foreach ((array) wp_unslash($_POST['qtd'] ?? []) as $iid => $q) $itens[absint($iid)] = (float) str_replace(',', '.', sanitize_text_field((string) $q)); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cada quantidade é sanitizada aqui
        $r = aeeso_devolver($o, $itens, absint($_POST['motivo'] ?? 0));
    }
    set_transient('aeeso_aviso_' . get_current_user_id(), $r['ok'] ? ['success', __('Return registered in Omie and invoice requested. The DANFE and XML show up in the order as soon as the SEFAZ authorizes it.', 'ae-erp-sync-for-omie-and-woocommerce')] : ['error', 'Omie: ' . $r['erro']], 120);
    wp_safe_redirect($r['ok'] ? $o->get_edit_order_url() : aeeso_url_devolucao($o));
    exit;
});
function aeeso_tela_devolucao(WC_Order $o): void {
    $saldo = aeeso_saldo_devolucao($o);
    $motivos = aeeso_listas()['motivos_dev'] ?? [];
    echo aeeso_cabecalho(__('Return invoice', 'ae-erp-sync-for-omie-and-woocommerce'), [[__('Back to the order', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_edit_order_url(), false]]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape
    /* translators: 1: order number, 2: invoice number */
    echo '<p class="aeeso-intro">' . esc_html(sprintf(__('Order #%1$s · NF-e %2$s. Use this when goods come back after the 24 hours in which the invoice can still be cancelled. Choose what came back: the return invoice is issued for those items only (partial return is fine).', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_order_number(), $o->get_meta('_aeeso_nf_numero'))) . '</p>';
    foreach (aeeso_devolucoes($o) as $d) if (($d['status'] ?? '') === 'erro') {
        echo '<div class="notice notice-error inline"><p>' . esc_html(sprintf(
            /* translators: 1: return ID, 2: error */
            __('Return %1$s is registered but its invoice was not issued: %2$s', 'ae-erp-sync-for-omie-and-woocommerce'), $d['id'], $d['erro'] ?? '')) . '</p>'
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="aeeso-inline">' . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('aeeso_devolver_' . $o->get_id())) . '">'
            . '<input type="hidden" name="action" value="aeeso_devolver"><input type="hidden" name="pedido" value="' . (int) $o->get_id() . '"><input type="hidden" name="reemitir" value="' . (int) $d['id'] . '">'
            . '<p><button class="button button-primary">' . esc_html__('Issue return invoice', 'ae-erp-sync-for-omie-and-woocommerce') . '</button></p></form></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape
    }
    if (!array_filter($saldo)) { echo '<p>' . esc_html__('Everything in this order was already returned.', 'ae-erp-sync-for-omie-and-woocommerce') . '</p>'; return; }
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="aeeso-devolucao">
      <?php wp_nonce_field('aeeso_devolver_' . $o->get_id()); ?>
      <input type="hidden" name="action" value="aeeso_devolver"><input type="hidden" name="pedido" value="<?php echo (int) $o->get_id(); ?>">
      <table class="widefat striped"><thead><tr><th><?php esc_html_e('Item', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Sold', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Can be returned', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th style="width:140px"><?php esc_html_e('Returning now', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th></tr></thead><tbody>
      <?php foreach ($o->get_items() as $iid => $it) : $max = (float) ($saldo[$iid] ?? 0); ?>
        <tr><td><?php echo esc_html($it->get_name()); ?></td><td><?php echo esc_html(wc_format_decimal($it->get_quantity())); ?></td><td><?php echo esc_html(wc_format_decimal($max)); ?></td>
          <td><input type="number" name="qtd[<?php echo (int) $iid; ?>]" min="0" max="<?php echo esc_attr((string) $max); ?>" step="any" value="<?php echo esc_attr((string) $max); ?>" <?php disabled($max <= 0); ?> style="width:100%"></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <p><label><strong><?php esc_html_e('Reason', 'ae-erp-sync-for-omie-and-woocommerce'); ?></strong><br>
        <?php if ($motivos) : ?><select name="motivo" required><?php foreach ($motivos as $cod => $nome) echo '<option value="' . esc_attr((string) $cod) . '">' . esc_html($nome) . '</option>'; ?></select>
        <?php else : ?><input type="number" name="motivo" required placeholder="<?php esc_attr_e('Omie reason code', 'ae-erp-sync-for-omie-and-woocommerce'); ?>"> <span class="description"><?php esc_html_e('Test the connection in the settings to choose from the Omie list.', 'ae-erp-sync-for-omie-and-woocommerce'); ?></span><?php endif; ?></label></p>
      <p><button class="button button-primary" data-aeeso-titulo="<?php esc_attr_e('Issue the return invoice?', 'ae-erp-sync-for-omie-and-woocommerce'); ?>" data-aeeso-ok="<?php esc_attr_e('Issue return invoice', 'ae-erp-sync-for-omie-and-woocommerce'); ?>"
        data-aeeso-confirmar="<?php esc_attr_e('Omie registers the return of the chosen items (stock comes back) and issues the return invoice at the SEFAZ. An issued invoice cannot be undone here. The refund to the customer is done separately, in the order.', 'ae-erp-sync-for-omie-and-woocommerce'); ?>"><?php esc_html_e('Issue return invoice', 'ae-erp-sync-for-omie-and-woocommerce'); ?></button></p>
    </form>
    <?php
}
