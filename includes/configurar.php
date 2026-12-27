<?php
/**
 * Configuração guiada: teste de conexão (com as listas da Omie para escolher em vez de digitar códigos),
 * passo a passo com o que falta, filtro de produtos sem NCM e botões de ação.
 */
defined('ABSPATH') || exit;

/* ================================================================ Conexão e listas da Omie */

function aeeso_conexao(?string $amb = null): array { return (array) get_option('aeeso_conexao_' . ($amb ?? aeeso_ambiente()), []); }
function aeeso_listas(?string $amb = null): array { return (array) get_option('aeeso_listas_' . ($amb ?? aeeso_ambiente()), []); }

/**
 * Testa as credenciais de um ambiente e traz as listas usadas na configuração (contas correntes, categorias de receita,
 * cenários fiscais, etapas de faturamento e locais de estoque). Guarda o resultado por ambiente.
 */
function aeeso_testar_conexao(?string $amb = null): array {
    $amb = $amb ?? aeeso_ambiente();
    $cred = aeeso_credenciais($amb);
    if ($cred[0] === '' || $cred[1] === '') {
        $res = ['ok' => false, 'em' => current_time('mysql'), 'msg' => __('Fill in App Key and App Secret first.', 'ae-erp-sync-for-omie-and-woocommerce'), 'empresa' => '', 'chave' => ''];
        update_option('aeeso_conexao_' . $amb, $res, false);
        return $res;
    }
    // Clique repetido logo depois de salvar (que já testa): a Omie bloqueia a mesma consulta em menos de 60 s
    $ant = aeeso_conexao($amb);
    if (!empty($ant['em']) && ($ant['chave'] ?? '') === wp_hash($cred[0] . '|' . $cred[1]) && strtotime((string) $ant['em']) > current_time('timestamp') - 60) return $ant;
    $cc = aeeso_req('geral/contacorrente', 'ListarContasCorrentes', ['pagina' => 1, 'registros_por_pagina' => 100, 'apenas_importado_api' => 'N'], 'teste', $cred);
    if (!$cc['ok']) {
        $msg = $cc['erro'];
        /* translators: %d: seconds */
        if (!empty($cc['pausa']) || preg_match('/redundan|aguarde/iu', $msg)) $msg = sprintf(__('Omie blocks the same query repeated within 1 minute. Wait %d seconds and test again.', 'ae-erp-sync-for-omie-and-woocommerce'), max(30, aeeso_pausa_restante('ListarContasCorrentes')));
        $msg = aeeso_dica_erro($msg);
        $res = ['ok' => false, 'em' => current_time('mysql'), 'msg' => $msg, 'empresa' => '', 'chave' => wp_hash($cred[0] . '|' . $cred[1])];
        update_option('aeeso_conexao_' . $amb, $res, false);
        return $res;
    }
    $l = ['contas' => [], 'categorias' => [], 'cenarios' => [], 'etapas' => [], 'locais' => []];
    foreach ((array) ($cc['dados']['ListarContasCorrentes'] ?? []) as $c) if (($c['inativo'] ?? '') !== 'S' && !empty($c['nCodCC'])) $l['contas'][(string) $c['nCodCC']] = (string) ($c['descricao'] ?? $c['nCodCC']);
    $cat = aeeso_req('geral/categorias', 'ListarCategorias', ['pagina' => 1, 'registros_por_pagina' => 500], 'teste', $cred);
    foreach ((array) ($cat['dados']['categoria_cadastro'] ?? []) as $c) if (($c['conta_receita'] ?? '') === 'S' && ($c['totalizadora'] ?? '') !== 'S' && ($c['conta_inativa'] ?? '') !== 'S' && !empty($c['codigo'])) $l['categorias'][(string) $c['codigo']] = (string) ($c['descricao'] ?? '');
    $cen = aeeso_req('geral/cenarios', 'ListarCenarios', ['nPagina' => 1, 'nRegPorPagina' => 100], 'teste', $cred);
    foreach ((array) ($cen['dados']['cenariosEncontrados'] ?? []) as $c) if (($c['inativo'] ?? '') !== 'S' && !empty($c['nCodigo'])) $l['cenarios'][(string) $c['nCodigo']] = (string) ($c['cNome'] ?? '') . (($c['padrao'] ?? '') === 'S' ? ' · ' . __('default', 'ae-erp-sync-for-omie-and-woocommerce') : '');
    $eta = aeeso_req('produtos/etapafat', 'ListarEtapasFaturamento', ['pagina' => 1, 'registros_por_pagina' => 50], 'teste', $cred);
    // Etapas por operação; quando o mesmo código existe em várias, vale a de venda de produto (é a dos pedidos da loja)
    $ops = (array) ($eta['dados']['cadastros'] ?? []);
    usort($ops, fn($a, $b) => (int) !preg_match('/venda.*produto/iu', (string) ($a['cDescOperacao'] ?? '')) <=> (int) !preg_match('/venda.*produto/iu', (string) ($b['cDescOperacao'] ?? '')));
    foreach ($ops as $op) {
        foreach ((array) ($op['etapas'] ?? []) as $e) if (($e['cInativo'] ?? '') !== 'S' && !empty($e['cCodigo']) && !isset($l['etapas'][(string) $e['cCodigo']])) $l['etapas'][(string) $e['cCodigo']] = (string) (($e['cDescricao'] ?? '') ?: ($e['cDescrPadrao'] ?? ''));
    }
    ksort($l['etapas']);
    $loc = aeeso_req('estoque/local', 'ListarLocaisEstoque', ['nPagina' => 1, 'nRegPorPagina' => 50], 'teste', $cred);
    foreach ((array) ($loc['dados']['locaisEncontrados'] ?? []) as $x) if (!empty($x['codigo_local_estoque'])) $l['locais'][(string) $x['codigo_local_estoque']] = (string) ($x['descricao'] ?? '') . (($x['padrao'] ?? '') === 'S' ? ' · ' . __('default', 'ae-erp-sync-for-omie-and-woocommerce') : '');
    $ven = aeeso_req('geral/vendedores', 'ListarVendedores', ['pagina' => 1, 'registros_por_pagina' => 100, 'apenas_importado_api' => 'N'], 'teste', $cred);
    $l['vendedores'] = [];
    foreach ((array) ($ven['dados']['cadastro'] ?? []) as $v) if (($v['inativo'] ?? '') !== 'S' && !empty($v['codigo'])) $l['vendedores'][(string) $v['codigo']] = (string) ($v['nome'] ?? '');
    $ori = aeeso_req('geral/origempedido', 'ListarOrigem', ['codigo' => ''], 'teste', $cred);
    $l['origens'] = [];
    foreach ((array) ($ori['dados']['origem'] ?? []) as $o) if (!empty($o['codigo'])) $l['origens'][(string) $o['codigo']] = (string) ($o['descricao'] ?? '');
    // Reforma Tributária: CST e classificação tributária do IBS/CBS, para conferir o cenário fiscal (a Omie calcula por ele)
    $cst = aeeso_req('produtos/icbscst', 'ListarCSTIbsCbs', ['nPagina' => 1, 'nRegistrosPorPagina' => 100], 'teste', $cred);
    $l['ibs_cst'] = [];
    foreach ((array) ($cst['dados']['cadastros'] ?? []) as $c) if (!empty($c['cCodigo'])) $l['ibs_cst'][(string) $c['cCodigo']] = (string) ($c['cDescricao'] ?? '');
    $mot = aeeso_req('geral/motivodevolucao', 'ListarMotivosDevol', ['nPagina' => 1, 'nRegPorPagina' => 100], 'teste', $cred);
    $l['motivos_dev'] = [];
    foreach ((array) ($mot['dados']['listaMotivo'] ?? []) as $m) if (($m['cInativo'] ?? '') !== 'S' && !empty($m['nCodigo'])) $l['motivos_dev'][(string) $m['nCodigo']] = (string) ($m['cDescricao'] ?? '');
    $l['categorias_despesa'] = [];
    foreach ((array) ($cat['dados']['categoria_cadastro'] ?? []) as $c) if (($c['conta_despesa'] ?? '') === 'S' && ($c['totalizadora'] ?? '') !== 'S' && ($c['conta_inativa'] ?? '') !== 'S' && !empty($c['codigo'])) $l['categorias_despesa'][(string) $c['codigo']] = (string) ($c['descricao'] ?? '');
    $emp = aeeso_req('geral/empresas', 'ListarEmpresas', ['pagina' => 1, 'registros_por_pagina' => 1], 'teste', $cred);
    $e0 = (array) (($emp['dados']['empresas_cadastro'] ?? [])[0] ?? []);
    $l['em'] = current_time('mysql');
    update_option('aeeso_listas_' . $amb, $l, false);
    // Conectou, mas a empresa não tem o básico cadastrado (ex.: aplicativo criado em branco): diz o que falta na Omie
    $vazio = [];
    if (!$e0) $vazio[] = __('company data (complete the company registration in the app)', 'ae-erp-sync-for-omie-and-woocommerce');
    if (!$l['contas']) $vazio[] = __('bank accounts (Finanças → Contas Correntes)', 'ae-erp-sync-for-omie-and-woocommerce');
    if (!$l['categorias']) $vazio[] = __('revenue categories', 'ae-erp-sync-for-omie-and-woocommerce');
    if (!$l['etapas']) $vazio[] = __('invoicing stages', 'ae-erp-sync-for-omie-and-woocommerce');
    $msg = $vazio
        /* translators: %s: what is missing in Omie */
        ? sprintf(/* translators: %s: missing lists, e.g. bank accounts */ __('The keys work, but this Omie company has no %s yet. Register them in Omie (or use a "Novo teste grátis" app, which comes with demo data) and test again.', 'ae-erp-sync-for-omie-and-woocommerce'), implode(', ', $vazio))
        : '';
    $res = ['ok' => true, 'em' => current_time('mysql'), 'msg' => $msg, 'empresa' => trim((string) (($e0['nome_fantasia'] ?? '') ?: ($e0['razao_social'] ?? ''))), 'uf' => strtoupper((string) ($e0['estado'] ?? '')), 'chave' => wp_hash($cred[0] . '|' . $cred[1])];
    update_option('aeeso_conexao_' . $amb, $res, false);
    return $res;
}
add_action('admin_post_aeeso_testar', function () {
    check_admin_referer('aeeso_testar');
    if (!current_user_can('manage_woocommerce')) wp_die(esc_html__('You do not have permission to do this.', 'ae-erp-sync-for-omie-and-woocommerce'), 403);
    $r = aeeso_testar_conexao();
    set_transient('aeeso_aviso_' . get_current_user_id(), $r['ok'] && $r['msg'] ? ['warning', $r['msg']] : ($r['ok']
        /* translators: 1: environment, 2: company name */
        ? ['success', sprintf(/* translators: %1$s: company name, %2$s: optional details */ __('Connected to Omie (%1$s)%2$s. The lists below were updated: choose the bank account, category and stages.', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_nome_ambiente(), $r['empresa'] ? ' · ' . $r['empresa'] : '')]
        /* translators: %s: error */
        : ['error', sprintf(/* translators: %s: error message */ __('Could not connect to Omie: %s', 'ae-erp-sync-for-omie-and-woocommerce'), $r['msg'])]), 120);
    wp_safe_redirect(wp_get_referer() ?: aeeso_url_config());
    exit;
});
function aeeso_url_testar(): string { return wp_nonce_url(admin_url('admin-post.php?action=aeeso_testar'), 'aeeso_testar'); }

/* ================================================================ Produtos sem NCM */

/** Quantos produtos publicados estão sem NCM válido (a nota não sai sem ele). */
function aeeso_qtd_sem_ncm(): int {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- contagem simples para o passo a passo, sem cache necessário
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} n ON n.post_id = p.ID AND n.meta_key = %s
        WHERE p.post_type = 'product' AND p.post_status = 'publish' AND (n.meta_value IS NULL OR CHAR_LENGTH(REPLACE(n.meta_value, '.', '')) <> 8)", aeeso_meta_ncm()));
}
function aeeso_url_sem_ncm(): string { return admin_url('edit.php?post_type=product&aeeso_sem_ncm=1'); }
// Lista de produtos filtrada pelo link "Ver produtos sem NCM"
add_action('pre_get_posts', function (WP_Query $q) {
    if (!is_admin() || !$q->is_main_query() || empty($_GET['aeeso_sem_ncm']) || $q->get('post_type') !== 'product') return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só filtra a listagem
    $q->set('post_status', 'publish');
    $q->set('meta_query', ['relation' => 'OR', // phpcs:ignore WordPress.DB.SlowDBQuery
        ['key' => aeeso_meta_ncm(), 'compare' => 'NOT EXISTS'],
        ['key' => aeeso_meta_ncm(), 'value' => '^[0-9]{4}\.?[0-9]{2}\.?[0-9]{2}$', 'compare' => 'NOT REGEXP'],
    ]);
});
add_action('admin_notices', function () {
    $t = get_current_screen();
    if (!$t || $t->id !== 'edit-product' || empty($_GET['aeeso_sem_ncm'])) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    echo '<div class="notice notice-info"><p>' . esc_html__('Showing published products without a valid NCM. Orders with these products wait until the NCM is filled in; after saving, they are sent automatically.', 'ae-erp-sync-for-omie-and-woocommerce')
        . ' <a href="' . esc_url(admin_url('edit.php?post_type=product')) . '">' . esc_html__('Show all products', 'ae-erp-sync-for-omie-and-woocommerce') . '</a></p></div>';
});

/* ================================================================ Passo a passo */

/** Etapas da configuração com a situação de cada uma: [['titulo','texto','feito','acoes' => [[rótulo, url, primário?, nova aba?]]]]. */
function aeeso_passos(): array {
    $teste = aeeso_em_teste();
    $con = aeeso_conexao();
    $ult = aeeso_ultimo_aviso();
    $sem = aeeso_qtd_sem_ncm();
    $p = [];
    $p[] = ['titulo' => __('Create the app in Omie', 'ae-erp-sync-for-omie-and-woocommerce'),
        'texto' => $teste
            ? __('In Omie, open "Meus Aplicativos" and click "+ Novo Aplicativo" (or "Novo teste grátis"). The test app comes with demo data, its invoices have no fiscal value and it expires after 7 days (Omie support can extend it). Only Omie administrators can create apps and see the keys.', 'ae-erp-sync-for-omie-and-woocommerce')
            : __('Use the app of your real company in Omie ("Meus Aplicativos"). Only Omie administrators can see the keys. Invoices issued here are real.', 'ae-erp-sync-for-omie-and-woocommerce'),
        'feito' => aeeso_tem_credenciais(),
        'acoes' => [[__('Open "Meus Aplicativos"', 'ae-erp-sync-for-omie-and-woocommerce'), 'https://portal.omie.com.br/meus-aplicativos/', false, true]]];
    $p[] = ['titulo' => __('Paste App Key and App Secret', 'ae-erp-sync-for-omie-and-woocommerce'),
        'texto' => __('In the Omie Developer area, click "Aplicativos" and then on your app: App Key and App Secret appear there. Another way: "Meus Aplicativos" → gear of the app → "Resumo do App" → "Chave de Integração (API)" → "Exibir".', 'ae-erp-sync-for-omie-and-woocommerce'),
        'feito' => aeeso_tem_credenciais(),
        'acoes' => [[__('Open Omie Developer', 'ae-erp-sync-for-omie-and-woocommerce'), 'https://developer.omie.com.br/', false, true]]];
    $p[] = ['titulo' => __('Test the connection', 'ae-erp-sync-for-omie-and-woocommerce'),
        'texto' => !empty($con['ok']) && !empty($con['msg']) ? $con['msg'] : (!empty($con['ok'])
            /* translators: 1: company name, 2: date */
            ? sprintf(/* translators: %1$s: company name, %2$s: date and time */ __('Connected%1$s on %2$s. Bank accounts, categories, tax scenarios, stages and stock locations were loaded from Omie for the fields below.', 'ae-erp-sync-for-omie-and-woocommerce'), $con['empresa'] ? ' · ' . $con['empresa'] : '', date_i18n('d/m/Y H:i', strtotime((string) $con['em'])))
            : (!empty($con['msg']) ? $con['msg'] : __('Save the keys and click the button: the plugin checks the keys and brings the Omie lists so you choose instead of typing codes.', 'ae-erp-sync-for-omie-and-woocommerce'))),
        'feito' => !empty($con['ok']) && empty($con['msg']), 'erro' => !empty($con) && (empty($con['ok']) || !empty($con['msg'])),
        'acoes' => aeeso_tem_credenciais() ? [[__('Test connection', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_url_testar(), true, false]] : []];
    $p[] = ['titulo' => __('Choose bank account, category and stages', 'ae-erp-sync-for-omie-and-woocommerce'),
        'texto' => __('Below, in "Finance" and "Order flow" (which store status sends the order and to which Omie stage). The bank account is required: it is where Omie records the sales.', 'ae-erp-sync-for-omie-and-woocommerce'),
        'feito' => (bool) aeeso_cfg('conta_corrente'), 'acoes' => []];
    $p[] = ['titulo' => __('Register the webhook in Omie', 'ae-erp-sync-for-omie-and-woocommerce'),
        'texto' => $ult
            /* translators: %s: date and topic of the last notice */
            ? sprintf(/* translators: %s: date and topic of the last notice */ __('Receiving notices from Omie. Last one: %s.', 'ae-erp-sync-for-omie-and-woocommerce'), $ult)
            : __('Omie has no API to register webhooks, so this step is done in Omie: Developer → "Aplicativos" → your app → "Adicionar novo webhook". Paste the URL below, enable all VendaProduto events (included, changed, stage changed, invoiced, cancelled, deleted) and Produto events (changed, stock movement) and click "Salvar". Omie sends a test notice when saving: this step turns green when it arrives.', 'ae-erp-sync-for-omie-and-woocommerce'),
        'feito' => (bool) $ult, 'url' => aeeso_url_webhook(),
        'acoes' => [[__('Open Omie Developer', 'ae-erp-sync-for-omie-and-woocommerce'), 'https://developer.omie.com.br/', false, true]]];
    $an = (array) get_option('aeeso_analise', []);
    $p[] = ['titulo' => __('Sync the products', 'ae-erp-sync-for-omie-and-woocommerce'),
        'texto' => !empty($an['em'])
            /* translators: 1: only in Omie, 2: only in the store, 3: not linked */
            ? sprintf(/* translators: %1$d: products only in Omie, %2$d: only in the store, %3$d: in both but not linked */ __('Last analysis: %1$d only in Omie, %2$d only in the store, %3$d in both but not linked.', 'ae-erp-sync-for-omie-and-woocommerce'), count($an['so_omie'] ?? []), count($an['so_loja'] ?? []), count($an['parear'] ?? []))
            : __('Optional, but recommended if Omie already has products: analyze to link the existing ones (avoids duplicates in Omie), bring the ones that exist only in Omie as drafts and send the ones that exist only in the store.', 'ae-erp-sync-for-omie-and-woocommerce'),
        'feito' => !empty($an['em']) && empty($an['parear']), 'opcional' => true, 'acoes' => [[__('Sync with Omie', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_url_sync(), false, false]]];
    $sem_cenario = !aeeso_cfg('cenario_pf') || !aeeso_cfg('cenario_pj');
    $p[] = ['titulo' => __('Tax reform (IBS and CBS)', 'ae-erp-sync-for-omie-and-woocommerce'),
        'texto' => __('IBS and CBS are not sent by the store: Omie calculates them by the tax scenario of the order. Check with your accountant that the scenarios used here have the IBS/CBS classification filled in Omie (Tax scenarios → IBS/CBS). The order shows the IBS and CBS calculated by Omie.', 'ae-erp-sync-for-omie-and-woocommerce')
            . ($sem_cenario ? ' ' . __('No scenario chosen yet: orders use the Omie default scenario.', 'ae-erp-sync-for-omie-and-woocommerce') : ''),
        'feito' => !$sem_cenario, 'opcional' => true, 'acoes' => []];
    if (apply_filters('aeeso_passo_ncm', true)) {
        $p[] = ['titulo' => __('Fill in the NCM of the products', 'ae-erp-sync-for-omie-and-woocommerce'),
            'texto' => $sem
                ? sprintf(/* translators: %d: number of products */ _n('%d published product has no NCM. Without NCM Omie does not issue the invoice: orders with it wait and are sent as soon as the NCM is saved.', '%d published products have no NCM. Without NCM Omie does not issue the invoice: orders with them wait and are sent as soon as the NCM is saved.', $sem, 'ae-erp-sync-for-omie-and-woocommerce'), $sem)
                : __('All published products have an NCM.', 'ae-erp-sync-for-omie-and-woocommerce'),
            'feito' => !$sem, 'acoes' => $sem ? [[__('See products without NCM', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_url_sem_ncm(), false, false]] : []];
    }
    $p[] = ['titulo' => __('Switch the integration on', 'ae-erp-sync-for-omie-and-woocommerce'),
        'texto' => aeeso_ativa()
            ? __('On. Paid orders go to Omie in the background; follow them in WooCommerce → Omie.', 'ae-erp-sync-for-omie-and-woocommerce')
            : __('Tick "Integration on" below and save. Orders paid from then on go to Omie; older paid orders from the last 30 days are picked up by the hourly sweep.', 'ae-erp-sync-for-omie-and-woocommerce'),
        'feito' => aeeso_ativa(), 'acoes' => []];
    if ($teste) $p[] = ['titulo' => __('When the tests are fine, switch to production', 'ae-erp-sync-for-omie-and-woocommerce'),
        'texto' => __('Change "Environment" to Production, paste the keys of the real company app, test the connection again and choose the accounts and stages of the real company (codes differ between companies). Register the webhook in the production app too.', 'ae-erp-sync-for-omie-and-woocommerce'),
        'feito' => false, 'opcional' => true, 'acoes' => []];
    return $p;
}
/**
 * Passo a passo em HTML, compacto: passo feito vira uma linha (abre ao clicar); só o próximo pendente (ou com erro) vem
 * aberto; com tudo feito, o bloco inteiro fica recolhido numa linha para os campos aparecerem logo.
 */
function aeeso_passos_html(): string {
    $passos = aeeso_passos();
    $obrig = array_filter($passos, fn($p) => empty($p['opcional']));
    $feitos = count(array_filter($obrig, fn($p) => !empty($p['feito'])));
    $completo = $feitos === count($obrig);
    $aberto = null;
    foreach ($passos as $k => $p) if (!empty($p['erro'])) { $aberto = $k; break; }
    if ($aberto === null) foreach ($passos as $k => $p) if (empty($p['feito']) && empty($p['opcional'])) { $aberto = $k; break; }
    $amb = '<span class="aeeso-amb aeeso-amb--' . esc_attr(aeeso_ambiente()) . '">'
        /* translators: %s: environment (Test/Production) */
        . esc_html(sprintf(/* translators: %s: Test or Production */ __('Environment: %s', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_nome_ambiente())) . '</span>';
    $h = '<details class="aeeso-passos' . ($completo ? ' is-completo' : '') . '"' . ($completo ? '' : ' open') . '><summary class="aeeso-passos-topo">'
        . '<span class="aeeso-passo-st' . ($completo ? ' is-feito' : '') . '" aria-hidden="true"></span><strong>'
        . esc_html($completo ? __('Setup complete', 'ae-erp-sync-for-omie-and-woocommerce')
            /* translators: 1: steps done, 2: total steps */
            : sprintf(/* translators: %1$d: steps done, %2$d: total steps */ __('Setup · %1$d of %2$d steps done', 'ae-erp-sync-for-omie-and-woocommerce'), $feitos, count($obrig))) . '</strong> ' . $amb
        . '<span class="aeeso-passos-ver">' . esc_html__('see steps', 'ae-erp-sync-for-omie-and-woocommerce') . '</span></summary><ol>';
    foreach ($passos as $k => $p) {
        $cl = !empty($p['feito']) ? 'is-feito' : (!empty($p['erro']) ? 'is-erro' : '');
        $h .= '<li class="' . $cl . '"><details' . ($k === $aberto ? ' open' : '') . '><summary><span class="aeeso-passo-st" aria-hidden="true"></span><span class="aeeso-passo-tit">' . esc_html($p['titulo'])
            . (!empty($p['opcional']) ? ' <small>' . esc_html__('optional', 'ae-erp-sync-for-omie-and-woocommerce') . '</small>' : '')
            . (!empty($p['feito']) ? ' <span class="screen-reader-text">(' . esc_html__('done', 'ae-erp-sync-for-omie-and-woocommerce') . ')</span>' : '') . '</span></summary><div class="aeeso-passo-corpo"><p>' . esc_html($p['texto']) . '</p>';
        if (!empty($p['url'])) $h .= '<p class="aeeso-copiar"><code>' . esc_html($p['url']) . '</code> <button type="button" class="button button-small" data-aeeso-copiar="' . esc_attr($p['url']) . '" data-ok="' . esc_attr__('Copied', 'ae-erp-sync-for-omie-and-woocommerce') . '">' . esc_html__('Copy URL', 'ae-erp-sync-for-omie-and-woocommerce') . '</button></p>';
        if ($p['acoes']) {
            $h .= '<p class="aeeso-acoes">';
            foreach ($p['acoes'] as [$rot, $url, $pri, $nova]) $h .= '<a class="button' . ($pri ? ' button-primary' : '') . '" href="' . esc_url($url) . '"' . ($nova ? ' target="_blank" rel="noopener"' : '') . '>' . esc_html($rot) . '</a> ';
            $h .= '</p>';
        }
        $h .= '</div></details></li>';
    }
    return $h . '</ol></details>';
}
