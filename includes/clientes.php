<?php
/**
 * Bloco Omie no perfil do usuário: situação do cadastro na Omie, envio manual, dados e financeiro como estão lá
 * (carregados só ao clicar, para o perfil não chamar a Omie toda vez) e os pedidos desse cliente.
 */
defined('ABSPATH') || exit;

/** CPF/CNPJ do cadastro do usuário (mesmos campos do checkout; a loja pode trocar pelo filtro aeeso_documento_usuario). */
function aeeso_doc_usuario(int $uid): string {
    $d = aeeso_doc_limpo((string) (get_user_meta($uid, 'billing_cnpj', true) ?: get_user_meta($uid, 'billing_cpf', true)));
    return aeeso_doc_limpo((string) apply_filters('aeeso_documento_usuario', $d, $uid));
}
/** Dados de cliente da Omie a partir do cadastro do usuário (monta um pedido em memória, sem salvar, e reaproveita a mesma regra). */
function aeeso_dados_cliente_usuario(int $uid): array {
    $c = new WC_Customer($uid);
    $o = new WC_Order();
    $o->set_customer_id($uid);
    foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone'] as $k) {
        $o->{'set_billing_' . $k}((string) $c->{'get_billing_' . $k}());
        if (!in_array($k, ['email'], true) && method_exists($c, 'get_shipping_' . $k)) $o->{'set_shipping_' . $k}((string) $c->{'get_shipping_' . $k}());
    }
    foreach (['cpf', 'cnpj', 'ie', 'number', 'neighborhood', 'cellphone'] as $k) $o->update_meta_data('_billing_' . $k, (string) get_user_meta($uid, 'billing_' . $k, true));
    foreach (['number', 'neighborhood'] as $k) $o->update_meta_data('_shipping_' . $k, (string) get_user_meta($uid, 'shipping_' . $k, true));
    return aeeso_dados_cliente($o);
}

add_action('show_user_profile', 'aeeso_bloco_usuario', 30);
add_action('edit_user_profile', 'aeeso_bloco_usuario', 30);
function aeeso_bloco_usuario(WP_User $u): void {
    if (!current_user_can('edit_shop_orders') || !apply_filters('aeeso_bloco_usuario', true, $u)) return;
    $uid = (int) $u->ID;
    $cod = (string) get_user_meta($uid, aeeso_mk('_aeeso_cliente'), true);
    $doc = aeeso_doc_usuario($uid);
    $pedidos = wc_get_orders(['customer_id' => $uid, 'limit' => 5, 'meta_key' => '_aeeso_pedido', 'meta_compare' => 'EXISTS', 'orderby' => 'date', 'order' => 'DESC']); // phpcs:ignore WordPress.DB.SlowDBQuery
    $nonce = wp_create_nonce('aeeso_usuario_' . $uid);
    ?>
    <div class="aeeso-usuario" id="aeeso-usuario" data-uid="<?php echo (int) $uid; ?>" data-nonce="<?php echo esc_attr($nonce); ?>" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">
      <h2><img src="<?php echo esc_url(AEESO_URL . 'assets/img/aeeso-icon.svg?ver=' . filemtime(AEESO_DIR . 'assets/img/aeeso-icon.svg')); ?>" alt="" width="22" height="22"> Omie</h2>
      <p>
        <?php if ($cod) : ?>
          <span class="aeeso-st aeeso-st--ok"><?php esc_html_e('Registered in Omie', 'ae-erp-sync-for-omie-and-woocommerce'); ?></span>
          <?php /* translators: 1: Omie customer code, 2: environment */ echo esc_html(sprintf(__('code %1$s · %2$s', 'ae-erp-sync-for-omie-and-woocommerce'), $cod, aeeso_nome_ambiente())); ?>
        <?php else : ?>
          <span class="aeeso-st aeeso-st--neutro"><?php esc_html_e('Not in Omie yet', 'ae-erp-sync-for-omie-and-woocommerce'); ?></span>
          <?php esc_html_e('goes with the first order sent, or send now.', 'ae-erp-sync-for-omie-and-woocommerce'); ?>
        <?php endif; ?>
        <?php if ($doc) : ?> · <?php echo esc_html(strlen($doc) === 14 ? 'CNPJ ' : 'CPF '); ?><code><?php echo esc_html($doc); ?></code>
          <button type="button" class="button-link aeeso-copiar-doc" data-aeeso-copiar="<?php echo esc_attr($doc); ?>" data-ok="<?php esc_attr_e('Copied', 'ae-erp-sync-for-omie-and-woocommerce'); ?>"><?php esc_html_e('copy', 'ae-erp-sync-for-omie-and-woocommerce'); ?></button><?php endif; ?>
      </p>
      <p class="aeeso-usuario-acoes">
        <?php if (aeeso_tem_credenciais() && $doc) : ?>
          <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=aeeso_usuario_enviar&uid=' . $uid), 'aeeso_usuario_' . $uid)); ?>"><?php esc_html_e('Send registration to Omie now', 'ae-erp-sync-for-omie-and-woocommerce'); ?></a>
          <?php if ($cod) : ?><button type="button" class="button js-aeeso-usuario-carregar"><?php esc_html_e('See data and finance in Omie', 'ae-erp-sync-for-omie-and-woocommerce'); ?></button><?php endif; ?>
        <?php endif; ?>
      </p>
      <?php if (!$doc) : ?><p class="description"><?php esc_html_e('This customer has no CPF/CNPJ yet: Omie needs the document to register the customer and issue the invoice.', 'ae-erp-sync-for-omie-and-woocommerce'); ?></p><?php endif; ?>
      <div class="js-aeeso-usuario-dados"></div>
      <?php if ($pedidos) : ?>
        <h3><?php esc_html_e('Orders sent to Omie', 'ae-erp-sync-for-omie-and-woocommerce'); ?></h3>
        <table class="widefat striped aeeso-usuario-pedidos"><thead><tr><th><?php esc_html_e('Order', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Date', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Omie order', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Stage', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th><th><?php esc_html_e('Invoice', 'ae-erp-sync-for-omie-and-woocommerce'); ?></th></tr></thead><tbody>
        <?php foreach ($pedidos as $o) {
            $et = explode('|', (string) $o->get_meta('_aeeso_etapa'), 2);
            echo '<tr><td><a href="' . esc_url($o->get_edit_order_url()) . '">#' . esc_html($o->get_order_number()) . '</a></td><td>' . esc_html($o->get_date_created() ? $o->get_date_created()->date_i18n('d/m/Y') : '') . '</td><td>'
                . esc_html((string) $o->get_meta('_aeeso_numero') ?: '—') . ($o->get_meta('_aeeso_ambiente') === 'teste' ? ' <small>' . esc_html__('test', 'ae-erp-sync-for-omie-and-woocommerce') . '</small>' : '') . '</td><td>'
                . esc_html(($et[1] ?? '') ?: ($et[0] ?? '') ?: '—') . '</td><td>' . (aeeso_nf_links($o) ? wp_kses_post(aeeso_nf_links($o)) : '—') . '</td></tr>';
        } ?>
        </tbody></table>
      <?php endif; ?>
    </div>
    <?php
}

add_action('admin_post_aeeso_usuario_enviar', function () {
    $uid = absint($_GET['uid'] ?? 0);
    check_admin_referer('aeeso_usuario_' . $uid);
    if (!current_user_can('edit_shop_orders') || !current_user_can('edit_user', $uid)) wp_die(esc_html__('You do not have permission to do this.', 'ae-erp-sync-for-omie-and-woocommerce'), 403);
    $dc = aeeso_dados_cliente_usuario($uid);
    if (empty($dc['cnpj_cpf'])) $aviso = ['error', __('This customer has no CPF/CNPJ yet: Omie needs the document to register the customer and issue the invoice.', 'ae-erp-sync-for-omie-and-woocommerce')];
    else {
        $r = aeeso_req('geral/clientes', 'UpsertClienteCpfCnpj', $dc, 'cliente ' . $uid);
        if (!$r['ok'] && !$r['tentar_depois'] && preg_match('/[A-Z]/', (string) $dc['cnpj_cpf'])) $r = aeeso_cliente_alfanumerico($dc, 'cliente ' . $uid);
        if ($r['ok'] && ($cod = (string) ($r['dados']['codigo_cliente_omie'] ?? ''))) {
            update_user_meta($uid, aeeso_mk('_aeeso_cliente'), $cod);
            delete_transient('aeeso_usuario_' . aeeso_ambiente() . '_' . $uid);
            /* translators: %s: Omie customer code */
            $aviso = ['success', sprintf(__('Customer registration sent to Omie (code %s).', 'ae-erp-sync-for-omie-and-woocommerce'), $cod)];
        } else $aviso = ['error', __('Omie:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . aeeso_dica_erro((string) $r['erro'])];
    }
    set_transient('aeeso_aviso_' . get_current_user_id(), $aviso, 120);
    wp_safe_redirect(wp_get_referer() ?: admin_url('user-edit.php?user_id=' . $uid));
    exit;
});

/** Dados e financeiro do cliente como estão na Omie (cache de 10 min; só quando alguém clica para ver). */
add_action('wp_ajax_aeeso_usuario', function () {
    $uid = absint($_POST['uid'] ?? 0);
    check_ajax_referer('aeeso_usuario_' . $uid);
    if (!current_user_can('edit_shop_orders')) wp_send_json_error([], 403);
    $cod = (int) get_user_meta($uid, aeeso_mk('_aeeso_cliente'), true);
    if (!$cod) wp_send_json_error(['msg' => __('Not in Omie yet', 'ae-erp-sync-for-omie-and-woocommerce')]);
    $k = 'aeeso_usuario_' . aeeso_ambiente() . '_' . $uid;
    $res = get_transient($k);
    if (!is_array($res)) {
        $c = aeeso_req('geral/clientes', 'ConsultarCliente', ['codigo_cliente_omie' => $cod], 'cliente ' . $uid);
        if (!$c['ok']) wp_send_json_error(['msg' => aeeso_dica_erro($c['erro'])]);
        $d = (array) $c['dados'];
        $f = aeeso_req('financas/contareceber', 'ListarContasReceber', ['pagina' => 1, 'registros_por_pagina' => 200, 'filtrar_cliente' => $cod, 'filtrar_apenas_titulos_em_aberto' => 'S'], 'cliente ' . $uid);
        $aberto = 0.0; $vencido = 0.0; $qa = 0; $qv = 0; $hoje = strtotime(current_time('Y-m-d'));
        foreach ((array) ($f['dados']['conta_receber_cadastro'] ?? []) as $t) {
            $v = (float) ($t['valor_documento'] ?? 0); $qa++; $aberto += $v;
            $dv = DateTime::createFromFormat('d/m/Y', (string) ($t['data_vencimento'] ?? ''));
            if ($dv && $dv->getTimestamp() < $hoje) { $qv++; $vencido += $v; }
        }
        $res = [
            'dados' => array_filter([
                __('Name', 'ae-erp-sync-for-omie-and-woocommerce') => (string) ($d['razao_social'] ?? ''),
                __('Trade name', 'ae-erp-sync-for-omie-and-woocommerce') => (string) ($d['nome_fantasia'] ?? ''),
                'CPF/CNPJ' => (string) ($d['cnpj_cpf'] ?? ''),
                __('State registration', 'ae-erp-sync-for-omie-and-woocommerce') => (string) ($d['inscricao_estadual'] ?? ''),
                __('City', 'ae-erp-sync-for-omie-and-woocommerce') => (string) ($d['cidade'] ?? ''),
                __('E-mail', 'ae-erp-sync-for-omie-and-woocommerce') => (string) ($d['email'] ?? ''),
                __('Phone', 'ae-erp-sync-for-omie-and-woocommerce') => trim((!empty($d['telefone1_ddd']) ? '(' . $d['telefone1_ddd'] . ') ' : '') . ($d['telefone1_numero'] ?? '')),
                __('Tags', 'ae-erp-sync-for-omie-and-woocommerce') => implode(', ', array_filter(array_map(fn($t) => (string) ($t['tag'] ?? ''), (array) ($d['tags'] ?? [])))),
                __('Last change in Omie', 'ae-erp-sync-for-omie-and-woocommerce') => trim((string) ($d['info']['dAlt'] ?? '') . ' ' . (string) ($d['info']['hAlt'] ?? '')),
            ]),
            'alerta' => ($d['bloqueado'] ?? '') === 'S' ? __('Blocked in Omie', 'ae-erp-sync-for-omie-and-woocommerce') : (($d['inativo'] ?? '') === 'S' ? __('Inactive in Omie', 'ae-erp-sync-for-omie-and-woocommerce') : ''),
            'financeiro' => $f['ok'] ? [
                /* translators: 1: number of open items, 2: amount */
                'aberto' => sprintf(_n('%1$d open item · %2$s', '%1$d open items · %2$s', $qa, 'ae-erp-sync-for-omie-and-woocommerce'), $qa, html_entity_decode(wp_strip_all_tags(wc_price($aberto)), ENT_QUOTES, 'UTF-8')),
                /* translators: 1: number of overdue items, 2: amount */
                'vencido' => $qv ? sprintf(_n('%1$d overdue · %2$s', '%1$d overdue · %2$s', $qv, 'ae-erp-sync-for-omie-and-woocommerce'), $qv, html_entity_decode(wp_strip_all_tags(wc_price($vencido)), ENT_QUOTES, 'UTF-8')) : '',
            ] : ['erro' => $f['erro']],
            'em' => current_time('d/m/Y H:i'),
        ];
        set_transient($k, $res, 10 * MINUTE_IN_SECONDS);
    }
    wp_send_json_success($res + ['rotulos' => ['dados' => __('In Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'fin' => __('Accounts receivable in Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'em' => __('read at', 'ae-erp-sync-for-omie-and-woocommerce')]]);
});
