<?php
/**
 * Produtos ↔ Omie: vínculo, envio, importação (como rascunho), análise antes de sincronizar, estoque sob demanda.
 *
 * Vínculo (o que impede produto duplicado na Omie): cada produto da loja guarda, por ambiente,
 *  - _aeeso_produto: o código interno do produto na Omie (codigo_produto);
 *  - _aeeso_cod_int: o código de integração usado lá quando não é o padrão "wc_product_{id}"
 *    ("-" = o produto da Omie não aceitou código de integração; aí a loja usa o codigo_produto).
 * Correspondência: código de integração "wc_product_{id}" → código Omie já gravado → SKU da loja = "código" na Omie.
 * A loja é a dona do catálogo: ao vincular, a Omie só preenche os campos escolhidos (por padrão, os vazios da loja);
 * o que só existe na Omie entra como RASCUNHO, para revisar antes de publicar.
 */
defined('ABSPATH') || exit;

/* ================================================================ Vínculo */

/** Código de integração do produto na Omie ('' = usar o codigo_produto). */
function aeeso_cod_int(WC_Product $p): string {
    $v = (string) get_post_meta($p->get_id(), aeeso_mk('_aeeso_cod_int'), true);
    return $v === '' ? 'wc_product_' . $p->get_id() : ($v === '-' ? '' : $v);
}
function aeeso_cod_omie(int $pid): string { return (string) get_post_meta($pid, aeeso_mk('_aeeso_produto'), true); }
/** Mapa dos vínculos do ambiente: ['omie' => [codigo_produto => id], 'int' => [codigo_integracao => id]]. */
function aeeso_mapa_produtos(): array {
    global $wpdb;
    $m = ['omie' => [], 'int' => []];
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- leitura em lote dos vínculos, uma vez por sincronização
    $rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) AND meta_value <> ''", aeeso_mk('_aeeso_produto'), aeeso_mk('_aeeso_cod_int')));
    foreach ($rows as $r) {
        if ($r->meta_key === aeeso_mk('_aeeso_produto')) $m['omie'][(string) $r->meta_value] = (int) $r->post_id;
        elseif ($r->meta_value !== '-') $m['int'][(string) $r->meta_value] = (int) $r->post_id;
    }
    return $m;
}
/** Produto da loja que corresponde a um produto da Omie (0 = nenhum). */
function aeeso_achar_produto(array $op, ?array $mapa = null): int {
    $mapa = $mapa ?? aeeso_mapa_produtos();
    $int = (string) ($op['codigo_produto_integracao'] ?? '');
    if (preg_match('/^wc_product_(\d+)$/', $int, $m) && get_post_type((int) $m[1]) === 'product') return (int) $m[1];
    if ($int !== '' && isset($mapa['int'][$int])) return $mapa['int'][$int];
    if (!empty($op['codigo_produto']) && isset($mapa['omie'][(string) $op['codigo_produto']])) return $mapa['omie'][(string) $op['codigo_produto']];
    $sku = trim((string) ($op['codigo'] ?? ''));
    if ($sku !== '' && ($id = wc_get_product_id_by_sku($sku))) {
        $p = wc_get_product($id);
        return $p ? ($p->get_parent_id() ?: $p->get_id()) : 0;
    }
    return 0;
}
/**
 * Liga um produto da loja a um produto que já existe na Omie. Se o da Omie não tem código de integração, grava o da loja
 * lá (AssociarCodIntProduto); se já tem outro, a loja passa a usar o dele. Nada do cadastro é sobrescrito.
 */
function aeeso_vincular(int $pid, array $op): array {
    $cod = (string) ($op['codigo_produto'] ?? '');
    if ($cod === '') return ['ok' => false, 'erro' => __('Omie product without code.', 'ae-erp-sync-for-omie-and-woocommerce')];
    update_post_meta($pid, aeeso_mk('_aeeso_produto'), $cod);
    $int = (string) ($op['codigo_produto_integracao'] ?? '');
    if ($int === 'wc_product_' . $pid) { delete_post_meta($pid, aeeso_mk('_aeeso_cod_int')); return ['ok' => true, 'erro' => '']; }
    if ($int !== '') { update_post_meta($pid, aeeso_mk('_aeeso_cod_int'), $int); return ['ok' => true, 'erro' => '']; }
    $r = aeeso_req('geral/produtos', 'AssociarCodIntProduto', ['codigo_produto' => (int) $cod, 'codigo_produto_integracao' => 'wc_product_' . $pid], 'produto ' . $pid);
    if ($r['ok']) delete_post_meta($pid, aeeso_mk('_aeeso_cod_int'));
    elseif ($r['tentar_depois']) return ['ok' => false, 'erro' => $r['erro'], 'tentar_depois' => true];
    else update_post_meta($pid, aeeso_mk('_aeeso_cod_int'), '-'); // segue pelo codigo_produto
    delete_post_meta($pid, aeeso_mk('_aeeso_hash'));
    return ['ok' => true, 'erro' => ''];
}

/* ================================================================ Loja → Omie */

/** Produto pode ir para a Omie? Devolve '' ou o motivo. */
function aeeso_produto_pendencia(WC_Product $p): string {
    if (strlen((string) preg_replace('/\D/', '', (string) aeeso_fiscal(aeeso_id_fiscal($p))['ncm'])) !== 8) return __('no NCM', 'ae-erp-sync-for-omie-and-woocommerce');
    return '';
}
/** Cria/atualiza o produto na Omie (só se mudou desde o último envio). Retorna ['ok','erro','tentar_depois','pulado']. */
function aeeso_enviar_produto(WC_Product $p, bool $forcar = false): array {
    $id = $p->get_id();
    $dp = aeeso_dados_produto($p);
    $hash = md5((string) wp_json_encode($dp));
    if (!$forcar && get_post_meta($id, aeeso_mk('_aeeso_hash'), true) === $hash && aeeso_cod_omie($id)) {
        // Cadastro igual, mas a composição do kit pode ter mudado
        if (aeeso_kit($p)) { $k = aeeso_sincronizar_kit($p); if (!$k['ok']) return ['ok' => false, 'erro' => $k['erro'], 'tentar_depois' => $k['tentar_depois'], 'pulado' => false]; }
        return ['ok' => true, 'erro' => '', 'tentar_depois' => false, 'pulado' => true];
    }
    if (empty($dp['codigo_produto_integracao'])) {
        $dp['codigo_produto'] = (int) aeeso_cod_omie($id);
        $r = aeeso_req('geral/produtos', 'AlterarProduto', $dp, 'produto ' . $id);
    } else {
        $r = aeeso_req('geral/produtos', 'UpsertProduto', $dp, 'produto ' . $id);
    }
    if (!$r['ok']) {
        update_post_meta($id, aeeso_mk('_aeeso_produto_erro'), mb_substr($r['erro'], 0, 300));
        return ['ok' => false, 'erro' => $r['erro'], 'tentar_depois' => $r['tentar_depois'], 'pulado' => false];
    }
    if (!empty($r['dados']['codigo_produto'])) update_post_meta($id, aeeso_mk('_aeeso_produto'), (string) $r['dados']['codigo_produto']);
    update_post_meta($id, aeeso_mk('_aeeso_hash'), $hash);
    update_post_meta($id, aeeso_mk('_aeeso_enviado_em'), current_time('mysql'));
    delete_post_meta($id, aeeso_mk('_aeeso_produto_erro'));
    if (aeeso_kit($p)) {
        $k = aeeso_sincronizar_kit($p);
        if (!$k['ok']) return ['ok' => false, 'erro' => $k['erro'], 'tentar_depois' => $k['tentar_depois'], 'pulado' => false];
    }
    return ['ok' => true, 'erro' => '', 'tentar_depois' => false, 'pulado' => false];
}
/** Produto com variações e "variações separadas" ligado: cada variação vai como produto próprio; senão, o próprio produto. */
function aeeso_enviar_produto_ou_variacoes(WC_Product $p, bool $forcar = false): array {
    if (!$p->is_type('variable') || !aeeso_cfg('variacoes', 1)) return aeeso_enviar_produto($p, $forcar);
    $res = ['ok' => true, 'erro' => '', 'tentar_depois' => false, 'pulado' => true];
    foreach ($p->get_children() as $vid) {
        $v = wc_get_product($vid);
        if (!$v) continue;
        $r = aeeso_enviar_produto($v, $forcar);
        if (!$r['ok']) return $r;
        $res['pulado'] = $res['pulado'] && !empty($r['pulado']);
    }
    return $res;
}
/**
 * Kit na Omie (tipo "KT"): garante os itens que o compõem na Omie e grava a composição (AlterarComponentesKit), incluindo,
 * alterando e tirando o que mudou. Só chama a Omie quando a composição muda.
 */
function aeeso_sincronizar_kit(WC_Product $p): array {
    $itens = aeeso_kit($p);
    $id = $p->get_id();
    $hash = md5((string) wp_json_encode($itens));
    $kit_cod = (int) aeeso_cod_omie($id);
    if (!$kit_cod) return ['ok' => false, 'erro' => __('Kit not in Omie yet.', 'ae-erp-sync-for-omie-and-woocommerce'), 'tentar_depois' => true];
    if (get_post_meta($id, aeeso_mk('_aeeso_kit_hash'), true) === $hash) return ['ok' => true, 'erro' => '', 'tentar_depois' => false];
    $antes = array_filter((array) get_post_meta($id, aeeso_mk('_aeeso_kit_comp'), true)); // [id do produto na loja => codigo_componente]
    if (!$antes) {
        // Kit que já existia na Omie (vinculado, não criado pela loja): parte da composição de lá, senão os itens entrariam duas vezes
        $atual = aeeso_req('geral/produtos', 'ConsultarProduto', ['codigo_produto' => $kit_cod], 'produto ' . $id);
        if (!$atual['ok']) return ['ok' => false, 'erro' => $atual['erro'], 'tentar_depois' => $atual['tentar_depois']];
        $antes = aeeso_kit_comp_da_omie((array) ($atual['dados']['componentes_kit'] ?? []), aeeso_mapa_produtos());
    }
    $comp = []; $novos = [];
    foreach ($itens as [$cid, $qtd]) {
        $c = wc_get_product($cid);
        if (!$c) continue;
        $c = aeeso_produto_omie($c);
        $rc = aeeso_enviar_produto($c);
        if (!$rc['ok']) return ['ok' => false, 'erro' => sprintf(
            /* translators: 1: component name, 2: error */
            __('Kit item "%1$s": %2$s', 'ae-erp-sync-for-omie-and-woocommerce'), $c->get_name(), $rc['erro']), 'tentar_depois' => $rc['tentar_depois']];
        $cod_c = (int) aeeso_cod_omie($c->get_id());
        $linha = ['codigo_produto_componente' => $cod_c, 'quantidade_componente' => $qtd, 'valor_unitario_componente' => (float) $c->get_regular_price('edit')];
        if ($l = aeeso_cfg('local_estoque')) $linha['codigo_local_estoque'] = (int) $l;
        if (!empty($antes[$c->get_id()])) $comp[] = ['acao_componente' => 'A', 'codigo_componente' => (int) $antes[$c->get_id()]] + $linha;
        else { $comp[] = ['acao_componente' => 'I'] + $linha; $novos[$cod_c] = $c->get_id(); }
        unset($antes[$c->get_id()]);
    }
    foreach ($antes as $cod_comp) if ($cod_comp) $comp[] = ['acao_componente' => 'E', 'codigo_componente' => (int) $cod_comp];
    if (!$comp) return ['ok' => true, 'erro' => '', 'tentar_depois' => false];
    $r = aeeso_req('geral/produtoskit', 'AlterarComponentesKit', ['codigo_produto' => $kit_cod, 'componentes_kit' => $comp], 'produto ' . $id);
    if (!$r['ok']) return ['ok' => false, 'erro' => $r['erro'], 'tentar_depois' => $r['tentar_depois']];
    // Guarda o código de cada componente para a próxima alteração (o retorno traz a composição atual)
    $mapa = [];
    $por_cod = [];
    foreach ($itens as [$cid]) { $c = wc_get_product($cid); if ($c) { $c = aeeso_produto_omie($c); $por_cod[(int) aeeso_cod_omie($c->get_id())] = $c->get_id(); } }
    foreach ((array) ($r['dados']['componentes_kit'] ?? []) as $x) {
        $pc = (int) ($x['codigo_produto_componente'] ?? 0);
        if ($pc && isset($por_cod[$pc]) && !empty($x['codigo_componente'])) $mapa[$por_cod[$pc]] = (int) $x['codigo_componente'];
    }
    update_post_meta($id, aeeso_mk('_aeeso_kit_comp'), $mapa);
    update_post_meta($id, aeeso_mk('_aeeso_kit_hash'), $mapa ? $hash : '');
    return ['ok' => true, 'erro' => '', 'tentar_depois' => false];
}
add_action('aeeso_produto_enviar', function ($id, $forcar = 0) {
    $p = wc_get_product((int) $id);
    if (!$p || $p->get_parent_id() || !aeeso_tem_credenciais()) return;
    if ($pend = aeeso_produto_pendencia($p)) { update_post_meta($p->get_id(), aeeso_mk('_aeeso_produto_erro'), $pend); return; }
    $r = aeeso_enviar_produto_ou_variacoes($p, (bool) $forcar);
    if (!$r['ok'] && $r['tentar_depois']) aeeso_enfileirar('produto_enviar', [(int) $id, (int) $forcar], 10 * MINUTE_IN_SECONDS);
}, 10, 2);
// Produto publicado salvo → vai para a Omie (opcional; os pedidos já enviam o produto quando precisam)
add_action('woocommerce_update_product', function ($id) {
    if (!aeeso_ativa() || !aeeso_cfg('produto_auto', 0) || get_post_status($id) !== 'publish' || wp_is_post_revision($id)) return;
    aeeso_enfileirar('produto_enviar', [(int) $id, 0], 30);
});

/* ================================================================ Omie → loja (importação como rascunho) */

/** Grava os dados fiscais vindos da Omie no cadastro fiscal da loja (a loja pode assumir pelo filtro aeeso_importar_fiscal). */
function aeeso_salvar_fiscal(int $id, array $f): void {
    if (apply_filters('aeeso_importar_fiscal', false, $id, $f)) return;
    $ncm = (string) preg_replace('/\D/', '', $f['ncm']);
    if (strlen($ncm) === 8) update_post_meta($id, '_aeeso_ncm', substr($ncm, 0, 4) . '.' . substr($ncm, 4, 2) . '.' . substr($ncm, 6, 2));
    $cest = (string) preg_replace('/\D/', '', $f['cest']);
    if (strlen($cest) === 7) update_post_meta($id, '_aeeso_cest', substr($cest, 0, 2) . '.' . substr($cest, 2, 3) . '.' . substr($cest, 5, 2));
    if (isset(aeeso_origens()[$f['origem']])) update_post_meta($id, '_aeeso_origem', $f['origem']);
    if (isset(aeeso_unidades()[$f['unidade']])) update_post_meta($id, '_aeeso_unidade', $f['unidade']);
    if ((float) $f['peso_liq'] > 0) update_post_meta($id, '_aeeso_peso_liq', (string) round((float) $f['peso_liq'], 3));
}
/** Categoria da loja para a família da Omie (pelo código já ligado ou pelo mesmo nome). Não cria categorias. */
function aeeso_categoria_da_familia(array $op): int {
    $cod = (string) ($op['codigo_familia'] ?? '');
    if ($cod !== '' && $cod !== '0') {
        $t = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'fields' => 'ids', 'number' => 1, 'meta_key' => aeeso_mk('_aeeso_familia'), 'meta_value' => $cod]); // phpcs:ignore WordPress.DB.SlowDBQuery
        if (!is_wp_error($t) && $t) return (int) $t[0];
    }
    $nome = trim((string) ($op['descricao_familia'] ?? ''));
    $t = $nome !== '' ? get_term_by('name', $nome, 'product_cat') : null;
    return $t ? (int) $t->term_id : 0;
}
/** Campos da loja que a Omie pode preencher: [chave => [rótulo, marcado por padrão ao vincular]]. */
function aeeso_campos_omie(): array {
    return [
        'ncm' => ['NCM', true], 'cest' => ['CEST', true], 'origem' => [__('Origin', 'ae-erp-sync-for-omie-and-woocommerce'), true],
        'unidade' => [__('Unit', 'ae-erp-sync-for-omie-and-woocommerce'), true], 'peso_liq' => [__('Net weight', 'ae-erp-sync-for-omie-and-woocommerce'), true],
        'peso' => [__('Gross weight', 'ae-erp-sync-for-omie-and-woocommerce'), true], 'medidas' => [__('Dimensions', 'ae-erp-sync-for-omie-and-woocommerce'), true],
        'ean' => ['GTIN/EAN', true], 'descricao' => [__('Description', 'ae-erp-sync-for-omie-and-woocommerce'), false],
        'categoria' => [__('Category (by Omie family)', 'ae-erp-sync-for-omie-and-woocommerce'), false], 'preco' => [__('Price', 'ae-erp-sync-for-omie-and-woocommerce'), false],
        'nome' => [__('Name', 'ae-erp-sync-for-omie-and-woocommerce'), false], 'fotos' => [__('Photos', 'ae-erp-sync-for-omie-and-woocommerce'), false],
    ];
}
/** Escolha padrão ao vincular sem passar pela tela: os campos marcados por padrão, só onde a loja está vazia. */
function aeeso_preencher_padrao(): array {
    return ['campos' => array_keys(array_filter(aeeso_campos_omie(), fn($c) => $c[1])), 'substituir' => false];
}
/**
 * Preenche o produto da loja com os dados da Omie, só nos campos pedidos. Sem $substituir, só onde a loja está vazia
 * (origem "0" e unidade "UN" são o padrão da tela e contam como vazios). Fiscais, nome, descrição, categoria e fotos vão
 * no produto principal; peso, medidas, EAN e preço na variação de mesmo SKU quando o produto é variável.
 * Retorna os rótulos dos campos alterados.
 */
function aeeso_preencher_da_omie(int $pid, array $op, array $campos, bool $substituir): array {
    $p = wc_get_product($pid);
    if (!$p) return [];
    $rot = aeeso_campos_omie();
    $quer = fn($c) => in_array($c, $campos, true);
    $dig = fn($v) => (string) preg_replace('/\D/', '', (string) $v);
    $feitos = [];

    // Fiscal no produto principal (a variação herda), passando pelos filtros da loja que tem cadastro fiscal próprio
    $fid = $p->get_parent_id() ?: $pid;
    $atual = aeeso_fiscal($fid);
    $omie = ['ncm' => $dig($op['ncm'] ?? ''), 'cest' => $dig($op['recomendacoes_fiscais']['id_cest'] ?? $op['cest'] ?? ''),
        'origem' => (string) ($op['recomendacoes_fiscais']['origem_mercadoria'] ?? ''), 'unidade' => strtoupper((string) ($op['unidade'] ?? '')), 'peso_liq' => (string) ($op['peso_liq'] ?? '')];
    $valido = ['ncm' => strlen($omie['ncm']) === 8, 'cest' => strlen($omie['cest']) === 7, 'origem' => isset(aeeso_origens()[$omie['origem']]),
        'unidade' => isset(aeeso_unidades()[$omie['unidade']]), 'peso_liq' => (float) $omie['peso_liq'] > 0];
    $tem = ['ncm' => strlen($dig($atual['ncm'])) === 8, 'cest' => strlen($dig($atual['cest'])) === 7, 'origem' => !in_array((string) $atual['origem'], ['', '0'], true),
        'unidade' => !in_array((string) $atual['unidade'], ['', 'UN'], true), 'peso_liq' => (float) $atual['peso_liq'] > 0];
    $igual = ['ncm' => $dig($atual['ncm']) === $omie['ncm'], 'cest' => $dig($atual['cest']) === $omie['cest'], 'origem' => (string) $atual['origem'] === $omie['origem'],
        'unidade' => (string) $atual['unidade'] === $omie['unidade'], 'peso_liq' => abs((float) $atual['peso_liq'] - (float) $omie['peso_liq']) < 0.0005];
    $fiscal = array_fill_keys(array_keys($omie), '');
    foreach (array_keys($omie) as $k) {
        if (!$quer($k) || !$valido[$k] || $igual[$k] || ($tem[$k] && !$substituir)) continue;
        $fiscal[$k] = $omie[$k];
        $feitos[] = $rot[$k][0];
    }
    if ($feitos) aeeso_salvar_fiscal($fid, $fiscal);

    // Peso, medidas, EAN e preço: no próprio produto ou na variação de mesmo SKU
    $alvo = $p;
    if ($p->is_type('variable')) {
        $sku = trim((string) ($op['codigo'] ?? ''));
        $var = $sku !== '' ? wc_get_product(wc_get_product_id_by_sku($sku)) : null;
        $alvo = $var && $var->get_parent_id() === $pid ? $var : null;
    }
    $muda_alvo = false;
    if ($alvo && $quer('peso')) {
        $kg = (float) ($op['peso_bruto'] ?? 0) ?: (float) ($op['peso_liq'] ?? 0);
        $novo = $kg > 0 ? (float) wc_format_decimal(wc_get_weight($kg, (string) get_option('woocommerce_weight_unit', 'kg'), 'kg')) : 0.0;
        $tinha = (float) $alvo->get_weight('edit');
        if ($novo > 0 && abs($novo - $tinha) > 0.0005 && ($substituir || $tinha <= 0)) { $alvo->set_weight(wc_format_decimal($novo)); $feitos[] = $rot['peso'][0]; $muda_alvo = true; }
    }
    if ($alvo && $quer('medidas')) {
        $un = (string) get_option('woocommerce_dimension_unit', 'cm');
        $mudou = false;
        foreach (['altura' => 'height', 'largura' => 'width', 'profundidade' => 'length'] as $k => $m) {
            $cm = (float) ($op[$k] ?? 0);
            if ($cm <= 0) continue;
            $novo = (float) wc_format_decimal(wc_get_dimension($cm, $un, 'cm'));
            $tinha = (float) $alvo->{'get_' . $m}('edit');
            if (abs($novo - $tinha) > 0.005 && ($substituir || $tinha <= 0)) { $alvo->{'set_' . $m}(wc_format_decimal($novo)); $mudou = true; }
        }
        if ($mudou) { $feitos[] = $rot['medidas'][0]; $muda_alvo = true; }
    }
    if ($alvo && $quer('ean') && method_exists($alvo, 'set_global_unique_id')) {
        $ean = $dig($op['ean'] ?? '');
        $tinha = (string) $alvo->get_global_unique_id('edit');
        if ($ean !== '' && $ean !== $tinha && ($substituir || $tinha === '')) {
            try { $alvo->set_global_unique_id($ean); $feitos[] = $rot['ean'][0]; $muda_alvo = true; } catch (Exception $e) { /* EAN já usado em outro produto da loja: segue sem */ }
        }
    }
    if ($alvo && $quer('preco')) {
        $novo = (float) ($op['valor_unitario'] ?? 0);
        $tinha = (string) $alvo->get_regular_price('edit');
        if ($novo > 0 && abs($novo - (float) $tinha) > 0.004 && ($substituir || $tinha === '')) { $alvo->set_regular_price(wc_format_decimal($novo)); $feitos[] = $rot['preco'][0]; $muda_alvo = true; }
    }

    // Nome, descrição, categoria e fotos: no produto principal
    $muda_p = false;
    if ($quer('nome')) {
        $novo = wp_strip_all_tags((string) ($op['descricao'] ?? ''));
        if ($novo !== '' && $novo !== $p->get_name('edit') && ($substituir || trim($p->get_name('edit')) === '')) { $p->set_name($novo); $feitos[] = $rot['nome'][0]; $muda_p = true; }
    }
    if ($quer('descricao')) {
        $novo = wp_kses_post((string) ($op['descr_detalhada'] ?? ''));
        if (trim($novo) !== '' && $novo !== $p->get_description('edit') && ($substituir || trim($p->get_description('edit')) === '')) { $p->set_description($novo); $feitos[] = $rot['descricao'][0]; $muda_p = true; }
    }
    if ($quer('categoria') && ($cat = aeeso_categoria_da_familia($op))) {
        // Só a categoria padrão ("Sem categoria") conta como vazio
        $atuais = array_diff($p->get_category_ids('edit'), [(int) get_option('default_product_cat')]);
        if ($atuais !== [$cat] && ($substituir || !$atuais)) { $p->set_category_ids([$cat]); $feitos[] = $rot['categoria'][0]; $muda_p = true; }
    }
    if ($quer('fotos') && ($substituir || !$p->get_image_id('edit'))) {
        $fotos = array_values(array_filter(array_map(fn($i) => esc_url_raw((string) ($i['url_imagem'] ?? '')), (array) ($op['imagens'] ?? []))));
        if ($fotos) { aeeso_enfileirar('produto_fotos', [$pid, array_slice($fotos, 0, 10)], 5); $feitos[] = $rot['fotos'][0]; }
    }
    // Kit (tipo KT) na Omie: sempre monta a aba Kit (Omie), não é opção. Sem ela a loja trataria o kit como produto
    // comum ao enviar o cadastro. Kit já montado na loja não é trocado.
    if (($op['tipoItem'] ?? '') === 'KT' && $p->is_type('simple') && get_post_meta($pid, '_aeeso_kit', true) !== 'yes') {
        $faltam = aeeso_kit_da_omie($pid, $op);
        /* translators: %s: Omie codes of the kit items */
        $feitos[] = $faltam ? sprintf(__('kit not filled, items not linked in the store: %s', 'ae-erp-sync-for-omie-and-woocommerce'), implode(', ', $faltam)) : __('Kit composition', 'ae-erp-sync-for-omie-and-woocommerce');
    }
    if ($muda_alvo && $alvo !== $p) $alvo->save();
    if ($muda_p || ($muda_alvo && $alvo === $p)) $p->save();
    return $feitos;
}
/** [id do produto na loja => codigo_componente] a partir dos componentes de um kit da Omie (só os itens vinculados na loja). */
function aeeso_kit_comp_da_omie(array $componentes, array $mapa): array {
    $m = [];
    foreach ($componentes as $x) {
        $cid = $mapa['omie'][(string) ($x['codigo_produto_componente'] ?? '')] ?? 0;
        if ($cid && !empty($x['codigo_componente'])) $m[$cid] = (int) $x['codigo_componente'];
    }
    return $m;
}
/**
 * Preenche a aba Kit (Omie) com a composição do kit na Omie e guarda o código de cada componente, para a loja não
 * incluir os itens de novo na próxima sincronização. Só monta com todos os itens vinculados na loja (kit pela metade
 * venderia sem baixar um item). Devolve [] quando montou ou os códigos Omie dos itens que faltam vincular.
 */
function aeeso_kit_da_omie(int $pid, array $op): array {
    $comps = (array) ($op['componentes_kit'] ?? []);
    if (!$comps) return ['—'];
    $mapa = aeeso_mapa_produtos();
    $itens = []; $faltam = [];
    foreach ($comps as $x) {
        $cod = (string) ($x['codigo_produto_componente'] ?? '');
        $cid = (int) ($mapa['omie'][$cod] ?? 0);
        if (!$cid || $cid === $pid) { $faltam[] = $cod; continue; }
        $qtd = (float) ($x['quantidade_componente'] ?? $x['quantidade'] ?? 1) ?: 1;
        $itens[$cid] = ['id' => $cid, 'qtd' => round(($itens[$cid]['qtd'] ?? 0) + $qtd, 3)];
    }
    if ($faltam) return $faltam;
    update_post_meta($pid, '_aeeso_kit', 'yes');
    update_post_meta($pid, '_aeeso_kit_itens', array_values($itens));
    update_post_meta($pid, aeeso_mk('_aeeso_kit_comp'), aeeso_kit_comp_da_omie($comps, $mapa));
    // Mesmo cálculo de aeeso_sincronizar_kit(): composição igual à da Omie não gera chamada
    update_post_meta($pid, aeeso_mk('_aeeso_kit_hash'), md5((string) wp_json_encode(aeeso_kit(wc_get_product($pid)))));
    return [];
}
/**
 * Traz um produto da Omie: se já existe na loja (código de integração, vínculo ou SKU), vincula e preenche os campos escolhidos
 * ($preencher = ['campos', 'substituir']; null = aeeso_preencher_padrao()); senão cria como RASCUNHO com todos os dados da Omie
 * (nome, SKU, preço, descrição, peso, medidas, EAN, fiscais, categoria pela família e fotos, estas em seguida na fila).
 * Retorna ['acao' => 'vinculado'|'criado'|'erro', 'id', 'erro', 'preenchidos' => rótulos].
 */
function aeeso_importar_produto(array $op, ?array $mapa = null, ?array $preencher = null): array {
    $pid = aeeso_achar_produto($op, $mapa);
    if ($pid) {
        $v = aeeso_vincular($pid, $op);
        if (!$v['ok']) return ['acao' => 'erro', 'id' => $pid, 'erro' => $v['erro'], 'preenchidos' => []];
        $preencher = $preencher ?? aeeso_preencher_padrao();
        return ['acao' => 'vinculado', 'id' => $pid, 'erro' => '', 'preenchidos' => aeeso_preencher_da_omie($pid, $op, $preencher['campos'], $preencher['substituir'])];
    }
    $p = new WC_Product_Simple();
    $p->set_name(wp_strip_all_tags((string) ($op['descricao'] ?? '')) ?: __('Product from Omie', 'ae-erp-sync-for-omie-and-woocommerce'));
    $p->set_status('draft');
    $sku = trim((string) ($op['codigo'] ?? ''));
    if ($sku !== '' && !wc_get_product_id_by_sku($sku)) $p->set_sku($sku);
    $id = $p->save();
    if (!$id) return ['acao' => 'erro', 'id' => 0, 'erro' => __('Could not create the product in the store.', 'ae-erp-sync-for-omie-and-woocommerce'), 'preenchidos' => []];
    aeeso_preencher_da_omie($id, $op, array_diff(array_keys(aeeso_campos_omie()), ['nome']), true);
    update_post_meta($id, '_aeeso_importado', current_time('mysql'));
    $v = aeeso_vincular($id, $op);
    do_action('aeeso_produto_importado', $id, $op);
    return ['acao' => 'criado', 'id' => $id, 'erro' => $v['ok'] ? '' : $v['erro'], 'preenchidos' => []];
}
// Fotos do produto importado: a primeira vira a imagem principal, as demais a galeria
add_action('aeeso_produto_fotos', function ($id, $urls) {
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $p = wc_get_product((int) $id);
    if (!$p) return;
    $ids = [];
    foreach ((array) $urls as $u) {
        $a = media_sideload_image((string) $u, (int) $id, $p->get_name(), 'id');
        if (!is_wp_error($a)) $ids[] = (int) $a;
    }
    if (!$ids) return;
    $p->set_image_id(array_shift($ids));
    if ($ids) $p->set_gallery_image_ids($ids);
    $p->save();
}, 10, 2);

/* ================================================================ Tarefa em segundo plano (análise, importação, envio, estoque) */

function aeeso_job(): array { return (array) get_option('aeeso_job', []); }
function aeeso_job_salvar(array $j): void { update_option('aeeso_job', $j, false); }
function aeeso_job_rodando(): bool { $j = aeeso_job(); return ($j['status'] ?? '') === 'rodando' && strtotime((string) ($j['atualizado'] ?? '')) > current_time('timestamp') - 15 * MINUTE_IN_SECONDS; }
function aeeso_job_linha(array &$j, string $txt): void { array_unshift($j['linhas'], current_time('H:i:s') . ' · ' . $txt); $j['linhas'] = array_slice($j['linhas'], 0, 60); }
function aeeso_job_iniciar(string $tipo, string $etapa, int $total = 0, array $fila = [], array $extra = []): void {
    aeeso_job_salvar(['tipo' => $tipo, 'status' => 'rodando', 'etapa' => $etapa, 'inicio' => current_time('mysql'), 'atualizado' => current_time('mysql'), 'fim' => '',
        'feitos' => 0, 'total' => $total, 'cont' => [], 'linhas' => [], 'fila' => $fila, 'amb' => aeeso_ambiente()] + $extra);
}
function aeeso_job_contar(array &$j, string $k, int $n = 1): void { $j['cont'][$k] = ($j['cont'][$k] ?? 0) + $n; }
function aeeso_job_fim(array &$j, string $status = 'concluido'): void { $j['status'] = $status; $j['fim'] = current_time('mysql'); $j['atualizado'] = current_time('mysql'); }

/** Lista simplificada de um produto da Omie para a análise. */
function aeeso_resumo_produto_omie(array $op): array {
    return ['c' => (string) ($op['codigo_produto'] ?? ''), 'i' => (string) ($op['codigo_produto_integracao'] ?? ''), 's' => (string) ($op['codigo'] ?? ''),
        'd' => mb_substr((string) ($op['descricao'] ?? ''), 0, 120), 'p' => (float) ($op['valor_unitario'] ?? 0), 'n' => (string) ($op['ncm'] ?? ''),
        'x' => ($op['inativo'] ?? 'N') === 'S' ? 1 : 0, 'f' => (string) ($op['descricao_familia'] ?? '')];
}
// Análise: lê os produtos da Omie, 100 por vez (uma página por ação, para não estourar tempo nem limite da API)
add_action('aeeso_job_analisar', function ($pag) {
    $j = aeeso_job();
    if (($j['tipo'] ?? '') !== 'analisar' || $j['status'] !== 'rodando') return;
    $r = aeeso_req('geral/produtos', 'ListarProdutos', ['pagina' => (int) $pag, 'registros_por_pagina' => 100, 'apenas_importado_api' => 'N', 'filtrar_apenas_omiepdv' => 'N'], 'sincronizar');
    if (!$r['ok']) {
        if ($r['tentar_depois']) { aeeso_job_linha($j, $r['erro']); $j['atualizado'] = current_time('mysql'); aeeso_job_salvar($j); as_schedule_single_action(time() + max(60, aeeso_pausa_restante() + 5), 'aeeso_job_analisar', [(int) $pag], AEESO_GRUPO); return; }
        aeeso_job_linha($j, aeeso_dica_erro($r['erro'])); aeeso_job_fim($j, 'erro'); aeeso_job_salvar($j); return;
    }
    $lista = (array) get_option('aeeso_analise_omie', []);
    foreach ((array) ($r['dados']['produto_servico_cadastro'] ?? []) as $op) $lista[] = aeeso_resumo_produto_omie((array) $op);
    update_option('aeeso_analise_omie', $lista, false);
    $tot = (int) ($r['dados']['total_de_paginas'] ?? 1);
    $j['total'] = $tot; $j['feitos'] = (int) $pag; $j['atualizado'] = current_time('mysql');
    /* translators: 1: page, 2: total pages, 3: products read */
    aeeso_job_linha($j, sprintf(__('Omie page %1$d of %2$d read (%3$d products so far).', 'ae-erp-sync-for-omie-and-woocommerce'), (int) $pag, max(1, $tot), count($lista)));
    if ((int) $pag < $tot) { aeeso_job_salvar($j); as_schedule_single_action(time() + 2, 'aeeso_job_analisar', [(int) $pag + 1], AEESO_GRUPO); return; }
    aeeso_analise_montar($lista);
    aeeso_job_linha($j, __('Analysis finished.', 'ae-erp-sync-for-omie-and-woocommerce'));
    aeeso_job_fim($j); aeeso_job_salvar($j);
});
/** Cruza os produtos da Omie com os da loja e guarda os grupos para a tela. */
function aeeso_analise_montar(array $lista): void {
    $mapa = aeeso_mapa_produtos();
    $g = ['so_omie' => [], 'parear' => [], 'vinculados' => [], 'inativos' => [], 'so_loja' => [], 'em' => current_time('mysql'), 'amb' => aeeso_ambiente()];
    $na_omie = [];
    foreach ($lista as $op) {
        if ($op['x']) { $g['inativos'][] = $op; continue; }
        $pid = aeeso_achar_produto(['codigo_produto' => $op['c'], 'codigo_produto_integracao' => $op['i'], 'codigo' => $op['s']], $mapa);
        if (!$pid) { $g['so_omie'][] = $op; continue; }
        $na_omie[$pid] = true;
        $op['id'] = $pid;
        if (aeeso_cod_omie($pid) === $op['c']) $g['vinculados'][] = $op; else $g['parear'][] = $op;
    }
    // Produtos da loja numa consulta só (catálogo grande não carrega objeto por objeto)
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- leitura em lote para a análise em segundo plano
    $rows = $wpdb->get_results($wpdb->prepare("SELECT p.ID, p.post_title, p.post_status, sku.meta_value AS sku, pr.meta_value AS preco, n.meta_value AS ncm
        FROM {$wpdb->posts} p
        LEFT JOIN {$wpdb->postmeta} sku ON sku.post_id = p.ID AND sku.meta_key = '_sku'
        LEFT JOIN {$wpdb->postmeta} pr ON pr.post_id = p.ID AND pr.meta_key = '_regular_price'
        LEFT JOIN {$wpdb->postmeta} n ON n.post_id = p.ID AND n.meta_key = %s
        WHERE p.post_type = 'product' AND p.post_status IN ('publish', 'draft', 'pending', 'private')", aeeso_meta_ncm()));
    $fiscal_proprio = has_filter('aeeso_fiscal_produto');
    foreach ($rows as $r) {
        $pid = (int) $r->ID;
        if (isset($na_omie[$pid])) continue;
        $ncm = $fiscal_proprio ? (string) aeeso_fiscal($pid)['ncm'] : (string) $r->ncm;
        $g['so_loja'][] = ['id' => $pid, 'd' => (string) $r->post_title, 's' => (string) $r->sku, 'p' => (float) $r->preco, 'st' => (string) $r->post_status,
            'pend' => strlen((string) preg_replace('/\D/', '', $ncm)) === 8 ? '' : __('no NCM', 'ae-erp-sync-for-omie-and-woocommerce')];
    }
    update_option('aeeso_analise', $g, false);
}
// Importar / vincular / enviar: 10 itens por ação, até a fila acabar
add_action('aeeso_job_lote', function () {
    $j = aeeso_job();
    if (!in_array($j['tipo'] ?? '', ['importar', 'atualizar', 'enviar'], true) || $j['status'] !== 'rodando') return;
    $mapa = aeeso_mapa_produtos();
    for ($n = 0; $n < 10 && $j['fila']; $n++) {
        $item = array_shift($j['fila']);
        if ($j['tipo'] === 'importar' || $j['tipo'] === 'atualizar') {
            $c = aeeso_req('geral/produtos', 'ConsultarProduto', ['codigo_produto' => (int) $item], 'sincronizar');
            if (!$c['ok']) {
                if ($c['tentar_depois']) { array_unshift($j['fila'], $item); break; }
                /* translators: 1: Omie code, 2: error */
                aeeso_job_contar($j, 'erros'); aeeso_job_linha($j, sprintf(__('Omie %1$s: %2$s', 'ae-erp-sync-for-omie-and-woocommerce'), $item, $c['erro'])); $j['feitos']++; continue;
            }
            $comps_fila = array_intersect(array_map(fn($x) => (string) ($x['codigo_produto_componente'] ?? ''), (array) ($c['dados']['componentes_kit'] ?? [])), array_map('strval', $j['fila']));
            if ($comps_fila && empty($j['adiados'][$item])) { $j['adiados'][$item] = 1; $j['fila'][] = $item; continue; }
            $nome = (string) ($c['dados']['descricao'] ?? $item);
            $pre = isset($j['preencher']) ? (array) $j['preencher'] : null;
            /* translators: %s: list of fields */
            $txt_pre = fn($l) => $l ? ' (' . sprintf(__('filled from Omie: %s', 'ae-erp-sync-for-omie-and-woocommerce'), implode(', ', $l)) . ')' : '';
            if ($j['tipo'] === 'atualizar') {
                $pid = aeeso_achar_produto((array) $c['dados'], $mapa);
                if (!$pid) {
                    /* translators: %s: product name */
                    aeeso_job_contar($j, 'erros'); aeeso_job_linha($j, sprintf(__('%s: not found in the store.', 'ae-erp-sync-for-omie-and-woocommerce'), $nome)); $j['feitos']++; continue;
                }
                $l = aeeso_preencher_da_omie($pid, (array) $c['dados'], (array) ($pre['campos'] ?? []), !empty($pre['substituir']));
                aeeso_job_contar($j, $l ? 'preenchidos' : 'sem_mudanca');
                /* translators: %s: product name */
                aeeso_job_linha($j, $l ? get_the_title($pid) . $txt_pre($l) : sprintf(__('Nothing to fill: %s', 'ae-erp-sync-for-omie-and-woocommerce'), get_the_title($pid)));
                $j['feitos']++;
                continue;
            }
            $r = aeeso_importar_produto((array) $c['dados'], $mapa, $pre);
            aeeso_job_contar($j, $r['acao'] === 'criado' ? 'criados' : ($r['acao'] === 'vinculado' ? 'vinculados' : 'erros'));
            /* translators: %s: product name */
            aeeso_job_linha($j, $r['acao'] === 'criado' ? sprintf(__('Created as draft: %s', 'ae-erp-sync-for-omie-and-woocommerce'), $nome)
                /* translators: %s: product name */
                : ($r['acao'] === 'vinculado' ? sprintf(/* translators: %s: Omie product code */ __('Linked: %s', 'ae-erp-sync-for-omie-and-woocommerce'), $nome) . $txt_pre($r['preenchidos']) : $nome . ': ' . $r['erro']));
            if ($r['id']) { $mapa['omie'][(string) $item] = $r['id']; }
        } else {
            $p = wc_get_product((int) $item);
            if (!$p) { $j['feitos']++; continue; }
            if ($pend = aeeso_produto_pendencia($p)) {
                /* translators: 1: product name, 2: reason */
                aeeso_job_contar($j, 'pulados'); aeeso_job_linha($j, sprintf(__('Skipped %1$s (%2$s).', 'ae-erp-sync-for-omie-and-woocommerce'), $p->get_name(), $pend)); $j['feitos']++; continue;
            }
            $r = aeeso_enviar_produto_ou_variacoes($p, true);
            if (!$r['ok'] && $r['tentar_depois']) { array_unshift($j['fila'], $item); break; }
            aeeso_job_contar($j, $r['ok'] ? 'enviados' : 'erros');
            /* translators: %s: product name */
            aeeso_job_linha($j, $r['ok'] ? sprintf(__('Sent: %s', 'ae-erp-sync-for-omie-and-woocommerce'), $p->get_name()) : $p->get_name() . ': ' . $r['erro']);
        }
        $j['feitos']++;
    }
    $j['atualizado'] = current_time('mysql');
    // Próxima rodada em 3 s: ~200 chamadas/min, abaixo do limite de 240 por método da Omie
    if ($j['fila']) { aeeso_job_salvar($j); as_schedule_single_action(time() + max(3, aeeso_pausa_restante() + 3), 'aeeso_job_lote', [], AEESO_GRUPO); return; }
    aeeso_job_linha($j, __('Finished.', 'ae-erp-sync-for-omie-and-woocommerce'));
    aeeso_job_fim($j); aeeso_job_salvar($j);
    // A análise fica desatualizada depois de importar/enviar: refaz a parte da loja com a lista da Omie já lida
    if ($l = (array) get_option('aeeso_analise_omie', [])) aeeso_analise_montar($l);
});

/* ================================================================ Tela Produtos → Sincronizar com a Omie */

/** Escolha dos campos que vêm da Omie (vai dentro do formulário da tabela). */
function aeeso_html_campos(): string {
    $h = '<fieldset class="aeeso-campos"><input type="hidden" name="campos_form" value="1"><legend>' . esc_html__('Fields to bring from Omie', 'ae-erp-sync-for-omie-and-woocommerce') . '</legend><p>';
    foreach (aeeso_campos_omie() as $k => [$rot, $padrao]) $h .= '<label><input type="checkbox" name="campos[]" value="' . esc_attr($k) . '"' . checked($padrao, true, false) . '> ' . esc_html($rot) . '</label>';
    $h .= '</p><p>';
    foreach (['vazios' => __('Only where the store is empty', 'ae-erp-sync-for-omie-and-woocommerce'), 'substituir' => __('Replace the store data with the Omie data', 'ae-erp-sync-for-omie-and-woocommerce')] as $k => $rot)
        $h .= '<label><input type="radio" name="modo" value="' . esc_attr($k) . '"' . checked($k, 'vazios', false) . '> ' . esc_html($rot) . '</label>';
    return $h . '</p><p class="aeeso-data">' . esc_html__('Origin 0 (national) and unit UN are the default values and count as empty. In variable products, weight, dimensions, GTIN and price go to the variation with the same SKU. Photos replace the main image and the gallery. Omie kits always fill the Kit (Omie) tab when all kit items are linked in the store (select the items together with the kit); a kit already set up in the store is kept.', 'ae-erp-sync-for-omie-and-woocommerce') . '</p></fieldset>';
}
/** Atributos do modal de confirmação do estoque (título, texto e botão). */
function aeeso_attr_confirmar_estoque(): string {
    return ' data-aeeso-titulo="' . esc_attr__('Sync stock with Omie?', 'ae-erp-sync-for-omie-and-woocommerce') . '"'
        . ' data-aeeso-confirmar="' . esc_attr__('The stock of every linked product will be replaced by the Omie stock: physical minus committed, minus store orders not yet sent to Omie. Products that are not linked are not changed. It runs in the background and you can follow the progress.', 'ae-erp-sync-for-omie-and-woocommerce') . '"'
        . ' data-aeeso-ok="' . esc_attr__('Sync stock', 'ae-erp-sync-for-omie-and-woocommerce') . '"';
}
function aeeso_url_sync(): string { return admin_url('edit.php?post_type=product&page=aeeso-produtos'); }
add_action('admin_menu', function () {
    add_submenu_page('edit.php?post_type=product', __('Sync with Omie', 'ae-erp-sync-for-omie-and-woocommerce'), __('Sync with Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'manage_woocommerce', 'aeeso-produtos', 'aeeso_tela_produtos');
}, 70);

add_action('admin_post_aeeso_sync', function () {
    check_admin_referer('aeeso_sync');
    if (!current_user_can('manage_woocommerce')) wp_die(esc_html__('You do not have permission to do this.', 'ae-erp-sync-for-omie-and-woocommerce'), 403);
    $acao = sanitize_key(wp_unslash($_POST['acao'] ?? $_GET['acao'] ?? ''));
    $aviso = null;
    if (!aeeso_tem_credenciais()) $aviso = ['error', __('Fill in the Omie keys first (WooCommerce → Settings → Integration → Omie).', 'ae-erp-sync-for-omie-and-woocommerce')];
    elseif (aeeso_job_rodando()) $aviso = ['warning', __('A synchronization is already running. Wait for it to finish.', 'ae-erp-sync-for-omie-and-woocommerce')];
    elseif ($acao === 'analisar') {
        update_option('aeeso_analise_omie', [], false);
        aeeso_job_iniciar('analisar', __('Reading the Omie products', 'ae-erp-sync-for-omie-and-woocommerce'));
        as_enqueue_async_action('aeeso_job_analisar', [1], AEESO_GRUPO);
    } elseif (in_array($acao, ['importar', 'atualizar', 'enviar'], true)) {
        $sel = array_values(array_unique(array_filter(array_map('sanitize_text_field', (array) wp_unslash($_POST['itens'] ?? [])))));
        // Campos escolhidos na tela (sem a escolha, o vínculo usa o padrão: campos fiscais, peso, medidas e EAN, só onde está vazio)
        $extra = isset($_POST['campos_form']) ? ['preencher' => [
            'campos' => array_values(array_intersect(array_keys(aeeso_campos_omie()), array_map('sanitize_key', (array) wp_unslash($_POST['campos'] ?? [])))),
            'substituir' => sanitize_key(wp_unslash($_POST['modo'] ?? '')) === 'substituir']] : [];
        $etapas = ['importar' => __('Bringing products from Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'atualizar' => __('Filling products with Omie data', 'ae-erp-sync-for-omie-and-woocommerce'), 'enviar' => __('Sending products to Omie', 'ae-erp-sync-for-omie-and-woocommerce')];
        if (!$sel) $aviso = ['warning', __('Select at least one product.', 'ae-erp-sync-for-omie-and-woocommerce')];
        elseif ($acao === 'atualizar' && empty($extra['preencher']['campos'])) $aviso = ['warning', __('Select at least one field to bring from Omie.', 'ae-erp-sync-for-omie-and-woocommerce')];
        else {
            aeeso_job_iniciar($acao, $etapas[$acao], count($sel), $sel, $extra);
            as_enqueue_async_action('aeeso_job_lote', [], AEESO_GRUPO);
        }
    } elseif ($acao === 'estoque') {
        aeeso_job_iniciar('estoque', __('Updating stock from Omie', 'ae-erp-sync-for-omie-and-woocommerce'));
        as_enqueue_async_action('aeeso_estoque_lote', [1], AEESO_GRUPO);
    }
    if ($aviso) set_transient('aeeso_aviso_' . get_current_user_id(), $aviso, 120);
    wp_safe_redirect(aeeso_url_sync());
    exit;
});
// Progresso para a tela (consultado a cada poucos segundos enquanto roda)
add_action('wp_ajax_aeeso_job', function () {
    check_ajax_referer('aeeso_job');
    if (!current_user_can('manage_woocommerce')) wp_send_json_error([], 403);
    $j = aeeso_job();
    unset($j['fila']);
    wp_send_json_success($j + ['rodando' => aeeso_job_rodando()]);
});

function aeeso_tela_produtos(): void {
    if (!current_user_can('manage_woocommerce')) return;
    $j = aeeso_job();
    $g = (array) get_option('aeeso_analise', []);
    $rodando = aeeso_job_rodando();
    $acao = fn($a, $rot, $pri = false) => '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="aeeso-inline"><input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('aeeso_sync')) . '">'
        . '<input type="hidden" name="action" value="aeeso_sync"><input type="hidden" name="acao" value="' . esc_attr($a) . '"><button class="button' . ($pri ? ' button-primary' : '') . '"' . ($rodando ? ' disabled' : '') . ($a === 'estoque' ? aeeso_attr_confirmar_estoque() : '') . '>' . esc_html($rot) . '</button></form>';
    $ct = $j['cont'] ?? [];
    $nomes_cont = ['criados' => __('created as draft', 'ae-erp-sync-for-omie-and-woocommerce'), 'vinculados' => __('linked', 'ae-erp-sync-for-omie-and-woocommerce'), 'enviados' => __('sent', 'ae-erp-sync-for-omie-and-woocommerce'),
        'atualizados' => __('stock updated', 'ae-erp-sync-for-omie-and-woocommerce'), 'iguais' => __('stock unchanged', 'ae-erp-sync-for-omie-and-woocommerce'), 'sem_vinculo' => __('not linked', 'ae-erp-sync-for-omie-and-woocommerce'),
        'preenchidos' => __('filled from Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'sem_mudanca' => __('nothing to fill', 'ae-erp-sync-for-omie-and-woocommerce'),
        'pulados' => __('skipped', 'ae-erp-sync-for-omie-and-woocommerce'), 'erros' => __('errors', 'ae-erp-sync-for-omie-and-woocommerce')];
    ?>
    <div class="wrap aeeso">
      <?php echo aeeso_cabecalho(__('Sync with Omie', 'ae-erp-sync-for-omie-and-woocommerce'), [[__('Overview', 'ae-erp-sync-for-omie-and-woocommerce'), admin_url('admin.php?page=aeeso'), false], [__('Settings', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_url_config(), false]]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape ?>
      <p class="aeeso-intro"><?php echo esc_html(sprintf(
          /* translators: %s: environment */
          __('Environment: %s. The store owns the catalog: linked products keep name, price and photos of the store. Products that exist only in Omie come in as drafts, for you to review and publish. Store and Omie products are matched by integration code and, if there is none, by SKU = Omie product code.', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_nome_ambiente())); ?></p>

      <?php
      $estado = $rodando ? 'rodando' : (($j['status'] ?? '') === 'erro' ? 'erro' : 'concluido');
      $tot = (int) ($j['total'] ?? 0); $feitos = (int) ($j['feitos'] ?? 0);
      $pct = $tot > 0 ? min(100, (int) round($feitos / $tot * 100)) : ($estado === 'rodando' ? 0 : 100);
      ?>
      <div class="aeeso-job is-<?php echo esc_attr($estado); ?><?php echo $estado === 'rodando' && $tot < 1 ? ' is-indeterminado' : ''; ?>" data-aeeso-job="<?php echo esc_attr(wp_create_nonce('aeeso_job')); ?>" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
        data-estado="<?php echo esc_attr($estado); ?>" data-nomes="<?php echo esc_attr((string) wp_json_encode($nomes_cont)); ?>"<?php echo $j ? '' : ' hidden'; ?>>
        <div class="aeeso-job-topo">
          <span class="aeeso-job-icone" aria-hidden="true"></span>
          <strong class="js-etapa"><?php echo esc_html($j['etapa'] ?? ''); ?></strong>
          <span class="js-status aeeso-job-status"><?php echo esc_html($estado === 'rodando' ? __('running', 'ae-erp-sync-for-omie-and-woocommerce') : ($estado === 'erro' ? __('stopped with error', 'ae-erp-sync-for-omie-and-woocommerce') : __('finished', 'ae-erp-sync-for-omie-and-woocommerce'))); ?></span>
          <?php if (!empty($j['fim'])) : ?><span class="aeeso-data"><?php echo esc_html(date_i18n('d/m/Y H:i', strtotime((string) $j['fim']))); ?></span><?php endif; ?>
          <span class="js-pct aeeso-job-pct"><?php echo $tot > 0 ? esc_html(sprintf('%d / %d · %d%%', $feitos, $tot, $pct)) : ''; ?></span>
        </div>
        <div class="aeeso-barra" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo (int) $pct; ?>"><span class="js-barra" style="width:<?php echo (int) $pct; ?>%"></span></div>
        <p class="js-cont aeeso-job-cont"><?php foreach ($ct as $k => $v) echo '<span class="is-' . esc_attr($k) . '"><b>' . (int) $v . '</b> ' . esc_html($nomes_cont[$k] ?? $k) . '</span>'; ?></p>
        <details<?php echo $rodando ? ' open' : ''; ?>><summary><?php esc_html_e('Details', 'ae-erp-sync-for-omie-and-woocommerce'); ?></summary><ul class="js-linhas"><?php foreach ((array) ($j['linhas'] ?? []) as $l) echo '<li>' . esc_html($l) . '</li>'; ?></ul></details>
      </div>

      <div class="aeeso-cards">
        <div><h2><?php esc_html_e('1. Analyze', 'ae-erp-sync-for-omie-and-woocommerce'); ?></h2><p><?php esc_html_e('Reads all products from Omie and compares them with the store. Nothing is changed.', 'ae-erp-sync-for-omie-and-woocommerce'); ?></p>
          <?php echo $acao('analisar', __('Analyze products', 'ae-erp-sync-for-omie-and-woocommerce'), true); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- formulário montado com escape ?>
          <?php if (!empty($g['em'])) : ?><p class="aeeso-data"><?php /* translators: 1: date, 2: environment */ echo esc_html(sprintf(__('Last analysis: %1$s (%2$s)', 'ae-erp-sync-for-omie-and-woocommerce'), date_i18n('d/m/Y H:i', strtotime((string) $g['em'])), aeeso_nome_ambiente((string) ($g['amb'] ?? '')))); ?></p><?php endif; ?></div>
        <div><h2><?php esc_html_e('Stock', 'ae-erp-sync-for-omie-and-woocommerce'); ?></h2><p><?php esc_html_e('Brings the stock of all linked products from Omie now (physical minus committed minus store orders not yet sent). Products not linked are not touched.', 'ae-erp-sync-for-omie-and-woocommerce'); ?></p>
          <?php echo $acao('estoque', __('Sync stock now', 'ae-erp-sync-for-omie-and-woocommerce')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
      </div>

      <?php if (!empty($g['em'])) :
          $tab = function (string $titulo, string $texto, array $itens, string $acao_lote, string $rot, array $cols, callable $linha, bool $sel = true, string $antes = '', bool $todos = true) use ($rodando) {
              echo '<h2>' . esc_html($titulo) . ' <span class="count">(' . count($itens) . ')</span></h2><p>' . esc_html($texto) . '</p>';
              if (!$itens) { echo '<p class="aeeso-data">—</p>'; return; }
              if ($sel) echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('aeeso_sync')) . '"><input type="hidden" name="action" value="aeeso_sync"><input type="hidden" name="acao" value="' . esc_attr($acao_lote) . '">';
              echo $antes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape em aeeso_html_campos()
              echo '<div class="aeeso-tabela"><table class="widefat striped"><thead><tr>' . ($sel ? '<td class="check-column"><input type="checkbox" data-aeeso-todos' . ($todos ? ' checked' : '') . '></td>' : '');
              foreach ($cols as $c) echo '<th>' . esc_html($c) . '</th>';
              echo '</tr></thead><tbody>';
              foreach (array_slice($itens, 0, 500) as $it) echo $linha($it); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- linhas montadas com escape
              echo '</tbody></table></div>';
              /* translators: %d: number of products not shown */
              if (count($itens) > 500) echo '<p class="aeeso-data">' . esc_html(sprintf(__('Showing 500; %d more are not listed and are not selected.', 'ae-erp-sync-for-omie-and-woocommerce'), count($itens) - 500)) . '</p>';
              if ($sel) echo '<p><button class="button button-primary"' . ($rodando ? ' disabled' : '') . '>' . esc_html($rot) . '</button></p></form>';
          };
          $preco = fn($v) => $v > 0 ? wp_strip_all_tags(wc_price($v)) : '—';
          $ed = fn($id, $nome) => '<a href="' . esc_url((string) get_edit_post_link((int) $id)) . '">' . esc_html($nome) . '</a>';

          $tab(__('Only in Omie', 'ae-erp-sync-for-omie-and-woocommerce'), __('They will be created in the store as drafts with name, SKU, price, description, weight, dimensions, GTIN, tax data, category (by Omie family, when a category with the same name exists) and photos. Review and publish them afterwards.', 'ae-erp-sync-for-omie-and-woocommerce'),
              $g['so_omie'], 'importar', __('Bring selected as drafts', 'ae-erp-sync-for-omie-and-woocommerce'), [__('Omie code', 'ae-erp-sync-for-omie-and-woocommerce'), __('Product', 'ae-erp-sync-for-omie-and-woocommerce'), 'SKU', __('Price', 'ae-erp-sync-for-omie-and-woocommerce'), 'NCM', __('Family', 'ae-erp-sync-for-omie-and-woocommerce')],
              fn($o) => '<tr><th class="check-column"><input type="checkbox" name="itens[]" value="' . esc_attr($o['c']) . '" checked></th><td>' . esc_html($o['c']) . '</td><td>' . esc_html($o['d']) . '</td><td>' . esc_html($o['s']) . '</td><td>' . esc_html($preco($o['p'])) . '</td><td>' . esc_html($o['n'] ?: '—') . '</td><td>' . esc_html($o['f'] ?: '—') . '</td></tr>');

          $tab(__('In both, not linked yet', 'ae-erp-sync-for-omie-and-woocommerce'), __('Same product found by SKU or integration code. Linking connects them and brings from Omie the fields you choose below. Nothing is changed in Omie, and the store stops creating a duplicate there.', 'ae-erp-sync-for-omie-and-woocommerce'),
              $g['parear'], 'importar', __('Link selected', 'ae-erp-sync-for-omie-and-woocommerce'), [__('Store product', 'ae-erp-sync-for-omie-and-woocommerce'), 'SKU', __('Store price', 'ae-erp-sync-for-omie-and-woocommerce'), __('Omie product', 'ae-erp-sync-for-omie-and-woocommerce'), __('Omie price', 'ae-erp-sync-for-omie-and-woocommerce')],
              fn($o) => '<tr><th class="check-column"><input type="checkbox" name="itens[]" value="' . esc_attr($o['c']) . '" checked></th><td>' . $ed($o['id'], get_the_title((int) $o['id'])) . '</td><td>' . esc_html($o['s']) . '</td><td>' . esc_html($preco((float) get_post_meta((int) $o['id'], '_regular_price', true))) . '</td><td>' . esc_html($o['d']) . ' <small>(' . esc_html($o['c']) . ')</small></td><td>' . esc_html($preco($o['p'])) . '</td></tr>',
              true, aeeso_html_campos());

          $tab(__('Only in the store', 'ae-erp-sync-for-omie-and-woocommerce'), __('They will be created in Omie with the store data (name, SKU, price, NCM, CEST, origin, unit, GTIN, weights, dimensions and family by category). Products without NCM are skipped: fill in the NCM first.', 'ae-erp-sync-for-omie-and-woocommerce'),
              $g['so_loja'], 'enviar', __('Send selected to Omie', 'ae-erp-sync-for-omie-and-woocommerce'), [__('Product', 'ae-erp-sync-for-omie-and-woocommerce'), 'SKU', __('Price', 'ae-erp-sync-for-omie-and-woocommerce'), __('Status', 'ae-erp-sync-for-omie-and-woocommerce'), __('Can be sent?', 'ae-erp-sync-for-omie-and-woocommerce')],
              fn($o) => '<tr><th class="check-column"><input type="checkbox" name="itens[]" value="' . esc_attr((string) $o['id']) . '"' . ($o['pend'] ? '' : ' checked') . '></th><td>' . $ed($o['id'], $o['d']) . '</td><td>' . esc_html($o['s'] ?: '—') . '</td><td>' . esc_html($preco($o['p'])) . '</td><td>' . esc_html(get_post_status_object($o['st'])->label ?? $o['st']) . '</td><td>' . ($o['pend'] ? '<span class="aeeso-st aeeso-st--erro">' . esc_html($o['pend']) . '</span>' : '<span class="aeeso-st aeeso-st--ok">' . esc_html__('yes', 'ae-erp-sync-for-omie-and-woocommerce') . '</span>') . '</td></tr>');

          $tab(__('Already linked', 'ae-erp-sync-for-omie-and-woocommerce'), __('These go to Omie with the orders and receive stock from Omie. To bring data from Omie to them (e.g. a missing NCM), select the products and the fields.', 'ae-erp-sync-for-omie-and-woocommerce'),
              $g['vinculados'], 'atualizar', __('Fill selected with Omie data', 'ae-erp-sync-for-omie-and-woocommerce'), [__('Store product', 'ae-erp-sync-for-omie-and-woocommerce'), 'SKU', __('Omie code', 'ae-erp-sync-for-omie-and-woocommerce')],
              fn($o) => '<tr><th class="check-column"><input type="checkbox" name="itens[]" value="' . esc_attr($o['c']) . '"></th><td>' . $ed($o['id'], get_the_title((int) $o['id'])) . '</td><td>' . esc_html($o['s']) . '</td><td>' . esc_html($o['c']) . '</td></tr>',
              true, aeeso_html_campos(), false);

          $tab(__('Inactive in Omie', 'ae-erp-sync-for-omie-and-woocommerce'), __('Ignored: they are not brought to the store.', 'ae-erp-sync-for-omie-and-woocommerce'), $g['inativos'], '', '', [__('Omie code', 'ae-erp-sync-for-omie-and-woocommerce'), __('Product', 'ae-erp-sync-for-omie-and-woocommerce'), 'SKU'],
              fn($o) => '<tr><td>' . esc_html($o['c']) . '</td><td>' . esc_html($o['d']) . '</td><td>' . esc_html($o['s']) . '</td></tr>', false);
      endif; ?>
      <?php echo aeeso_rodape(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape ?>
    </div>
    <?php
}

/* ================================================================ Lista de produtos: botões, coluna e ações em massa */

// Botões no topo da lista de produtos (o admin.js os coloca ao lado de "Adicionar novo")
add_action('all_admin_notices', function () {
    $t = get_current_screen();
    if (!$t || $t->id !== 'edit-product' || !current_user_can('manage_woocommerce')) return;
    echo '<div id="aeeso-botoes" hidden><a class="page-title-action" href="' . esc_url(aeeso_url_sync()) . '">' . esc_html__('Sync with Omie', 'ae-erp-sync-for-omie-and-woocommerce') . '</a>'
        . '<a class="page-title-action" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=aeeso_sync&acao=estoque'), 'aeeso_sync')) . '"' . aeeso_attr_confirmar_estoque() . '>' . esc_html__('Sync stock', 'ae-erp-sync-for-omie-and-woocommerce') . '</a></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- atributos escapados em aeeso_attr_confirmar_estoque()
});
add_filter('manage_edit-product_columns', function ($c) {
    if (!apply_filters('aeeso_coluna_produtos', true)) return $c;
    $n = [];
    foreach ($c as $k => $v) { $n[$k] = $v; if ($k === 'price') $n['aeeso'] = 'Omie'; }
    if (!isset($n['aeeso'])) $n['aeeso'] = 'Omie';
    return $n;
}, 30);
/** Situação do produto na Omie para a coluna e para o bloco do produto: [rótulo, tipo, detalhe]. */
function aeeso_situacao_produto(WC_Product $p): array {
    $id = $p->get_id();
    $cod = aeeso_cod_omie($id);
    $err = (string) get_post_meta($id, aeeso_mk('_aeeso_produto_erro'), true);
    /* translators: %s: Omie product code */
    if ($cod && !$err) return [__('Linked', 'ae-erp-sync-for-omie-and-woocommerce'), 'ok', sprintf(/* translators: %s: Omie product code */ __('code %s', 'ae-erp-sync-for-omie-and-woocommerce'), $cod)];
    if ($err) return [__('Error', 'ae-erp-sync-for-omie-and-woocommerce'), 'erro', $err];
    if ($pend = aeeso_produto_pendencia($p)) return [__('Not in Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'neutro', $pend];
    return [__('Not in Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'neutro', __('goes with the first order or by "Send to Omie"', 'ae-erp-sync-for-omie-and-woocommerce')];
}
add_action('manage_product_posts_custom_column', function ($col, $pid) {
    if ($col !== 'aeeso' || !($p = wc_get_product($pid))) return;
    [$rot, $tipo, $det] = aeeso_situacao_produto($p);
    echo '<span class="aeeso-st aeeso-st--' . esc_attr($tipo) . '" title="' . esc_attr($det) . '">' . esc_html($rot) . '</span>';
    if (get_post_meta($pid, '_aeeso_importado', true) && get_post_status($pid) === 'draft') echo '<br><small>' . esc_html__('imported from Omie', 'ae-erp-sync-for-omie-and-woocommerce') . '</small>';
}, 10, 2);
add_filter('bulk_actions-edit-product', function ($a) {
    $a['aeeso_enviar'] = __('Send to Omie', 'ae-erp-sync-for-omie-and-woocommerce');
    $a['aeeso_estoque'] = __('Update stock from Omie', 'ae-erp-sync-for-omie-and-woocommerce');
    return $a;
});
add_filter('handle_bulk_actions-edit-product', function ($url, $acao, $ids) {
    if (!in_array($acao, ['aeeso_enviar', 'aeeso_estoque'], true) || !current_user_can('manage_woocommerce')) return $url;
    foreach ((array) $ids as $id) aeeso_enfileirar($acao === 'aeeso_enviar' ? 'produto_enviar' : 'estoque_produto', $acao === 'aeeso_enviar' ? [(int) $id, 1] : [(int) $id, 1], 5);
    set_transient('aeeso_aviso_' . get_current_user_id(), ['success', sprintf(
        /* translators: %d: number of products */
        _n('%d product queued for Omie. The Omie column updates in a few moments.', '%d products queued for Omie. The Omie column updates in a few moments.', count((array) $ids), 'ae-erp-sync-for-omie-and-woocommerce'), count((array) $ids))], 120);
    return $url;
}, 10, 3);

/* ================================================================ Produto: bloco Omie */

add_action('add_meta_boxes_product', function ($post) {
    add_meta_box('aeeso-produto', 'Omie', function ($post) {
        $p = wc_get_product($post->ID);
        if (!$p) return;
        [$rot, $tipo, $det] = aeeso_situacao_produto($p);
        echo '<p><span class="aeeso-st aeeso-st--' . esc_attr($tipo) . '">' . esc_html($rot) . '</span></p><p class="aeeso-sub">' . esc_html($det) . '</p>';
        if ($em = get_post_meta($p->get_id(), '_aeeso_importado', true)) {
            /* translators: %s: date */
            echo '<p class="aeeso-sub">' . esc_html(sprintf(__('Imported from Omie on %s. Review photos, description and categories before publishing.', 'ae-erp-sync-for-omie-and-woocommerce'), date_i18n('d/m/Y H:i', strtotime((string) $em)))) . '</p>';
        }
        /* translators: %s: date */
        if ($e = get_post_meta($p->get_id(), '_aeeso_estoque_em', true)) echo '<p class="aeeso-sub">' . esc_html(sprintf(__('Stock from Omie: %s', 'ae-erp-sync-for-omie-and-woocommerce'), date_i18n('d/m/Y H:i', strtotime((string) $e)))) . '</p>';
        if (!aeeso_tem_credenciais() || $p->get_parent_id()) return;
        $u = fn($a) => wp_nonce_url(admin_url('admin-post.php?action=aeeso_produto&acao=' . $a . '&id=' . $p->get_id()), 'aeeso_produto_' . $p->get_id());
        echo '<p><a class="button" href="' . esc_url($u('enviar')) . '">' . esc_html__('Send to Omie now', 'ae-erp-sync-for-omie-and-woocommerce') . '</a></p>';
        if (aeeso_cod_omie($p->get_id())) echo '<p><a class="button" href="' . esc_url($u('estoque')) . '">' . esc_html__('Update stock from Omie', 'ae-erp-sync-for-omie-and-woocommerce') . '</a></p>';
    }, 'product', 'side', 'default');
});
add_action('admin_post_aeeso_produto', function () {
    $id = absint($_GET['id'] ?? 0);
    check_admin_referer('aeeso_produto_' . $id);
    if (!current_user_can('edit_product', $id)) wp_die(esc_html__('You do not have permission to do this.', 'ae-erp-sync-for-omie-and-woocommerce'), 403);
    $p = wc_get_product($id);
    $acao = sanitize_key(wp_unslash($_GET['acao'] ?? ''));
    if ($p && $acao === 'enviar') {
        $pend = aeeso_produto_pendencia($p);
        $r = $pend ? ['ok' => false, 'erro' => $pend] : aeeso_enviar_produto_ou_variacoes($p, true);
        /* translators: %s: Omie product code */
        $aviso = $r['ok'] ? ['success', sprintf(__('Product sent to Omie (code %s).', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_cod_omie($id))] : ['error', __('Omie:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . $r['erro']];
    } elseif ($p && $acao === 'estoque') {
        $antes = $p->get_stock_quantity();
        do_action('aeeso_estoque_produto', $id, 1);
        $p = wc_get_product($id);
        /* translators: 1: stock before, 2: stock now */
        $aviso = ['success', sprintf(__('Stock updated from Omie: %1$s → %2$s.', 'ae-erp-sync-for-omie-and-woocommerce'), $antes === null ? '—' : $antes, (string) $p->get_stock_quantity())];
    }
    if (!empty($aviso)) set_transient('aeeso_aviso_' . get_current_user_id(), $aviso, 120);
    wp_safe_redirect(wp_get_referer() ?: get_edit_post_link($id, 'url'));
    exit;
});
