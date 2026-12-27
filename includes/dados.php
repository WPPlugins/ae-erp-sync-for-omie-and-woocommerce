<?php
/**
 * Montagem dos dados enviados à Omie (testável sem credenciais). Cada bloco passa por um filtro
 * (aeeso_dados_cliente, aeeso_dados_produto, aeeso_dados_pedido...) para a loja completar o que for dela.
 */
defined('ABSPATH') || exit;

/** O cadastro fiscal (NCM, CEST, origem...) e a categoria ficam no produto principal; a variação herda. */
function aeeso_id_fiscal(WC_Product $p): int { return $p->get_parent_id() ?: $p->get_id(); }
/**
 * Produto que vai para a Omie por um item da loja: com "variações separadas" ligado (padrão), cada variação é um produto
 * próprio na Omie (estoque e nota por variação, SKU da variação); desligado, as variações somam no produto principal.
 */
function aeeso_produto_omie(WC_Product $p): WC_Product {
    if (!$p->get_parent_id() || aeeso_cfg('variacoes', 1)) return $p;
    return wc_get_product($p->get_parent_id()) ?: $p;
}
/**
 * CFOP do item (opcional, nas configurações): dentro do estado da empresa, fora do estado (contribuinte) ou fora do estado
 * para consumidor/não contribuinte. Vazio = a Omie usa o do produto/cenário. Evita "CFOP não preenchido" e "CFOP não de
 * acordo com o tipo da operação" (venda para outro estado com CFOP de dentro do estado).
 */
function aeeso_cfop(WC_Order $o, bool $contribuinte): string {
    $uf_emp = (string) (aeeso_conexao()['uf'] ?? '');
    $uf_dest = strtoupper((string) ($o->get_shipping_state() ?: $o->get_billing_state()));
    if ($uf_emp === '' || $uf_dest === '') return (string) aeeso_cfg('cfop_dentro', '');
    if ($uf_emp === $uf_dest) return (string) aeeso_cfg('cfop_dentro', '');
    return $contribuinte ? (string) aeeso_cfg('cfop_fora', '') : (string) (aeeso_cfg('cfop_fora_nc', '') ?: aeeso_cfg('cfop_fora', ''));
}
/** Vendedor do pedido na Omie: o do cupom usado (quando o cupom tem vendedor), senão o vendedor padrão. */
function aeeso_vendedor(WC_Order $o): int {
    $v = 0;
    foreach ($o->get_coupon_codes() as $c) {
        $id = wc_get_coupon_id_by_code($c);
        if ($id && ($v = (int) get_post_meta($id, aeeso_mk('_aeeso_vendedor'), true))) break;
    }
    return (int) apply_filters('aeeso_vendedor', $v ?: (int) aeeso_cfg('vendedor', 0), $o);
}
/** Kit da loja que vai como kit na Omie: [[id do produto componente, quantidade], ...] ou [] quando não é kit. */
function aeeso_kit(WC_Product $p): array {
    if (get_post_meta($p->get_id(), '_aeeso_kit', true) !== 'yes') return [];
    $l = [];
    foreach ((array) get_post_meta($p->get_id(), '_aeeso_kit_itens', true) as $i) if (!empty($i['id']) && (float) ($i['qtd'] ?? 0) > 0) $l[] = [(int) $i['id'], (float) $i['qtd']];
    return $l;
}

/** CPF/CNPJ do pedido (padrão: campos _billing_cpf/_billing_cnpj do pedido ou da conta, como no Brazilian Market). */
function aeeso_doc(WC_Order $o): string {
    $uid = (int) $o->get_customer_id();
    $d = aeeso_doc_limpo((string) ($o->get_meta('_billing_cnpj') ?: $o->get_meta('_billing_cpf')));
    if (!$d && $uid) $d = aeeso_doc_limpo((string) (get_user_meta($uid, 'billing_cnpj', true) ?: get_user_meta($uid, 'billing_cpf', true)));
    return aeeso_doc_limpo((string) apply_filters('aeeso_documento', $d, $o));
}
/**
 * Dados fiscais do produto: ncm, cest, origem, unidade, peso_liq (kg). Padrão: campos da aba Omie do produto;
 * a loja que já tem cadastro fiscal próprio entrega os dela pelo filtro aeeso_fiscal_produto.
 */
function aeeso_fiscal(int $id): array {
    $m = fn($k, $d = '') => ($v = get_post_meta($id, $k, true)) === '' ? $d : $v;
    $f = ['ncm' => (string) $m('_aeeso_ncm'), 'cest' => (string) $m('_aeeso_cest'), 'origem' => (string) $m('_aeeso_origem', '0'),
        'unidade' => (string) $m('_aeeso_unidade', 'UN'), 'peso_liq' => (string) $m('_aeeso_peso_liq')];
    return array_merge($f, (array) apply_filters('aeeso_fiscal_produto', $f, $id));
}
/**
 * Cidade/UF conferidas: a Omie recusa cidade que não bate com a UF
 * ("Cidade não cadastrada para o Código [SAO PAULO (PE)]"). Devolve [cidade (código IBGE ou nome), UF].
 */
function aeeso_cidade(string $cep, string $cidade, string $uf): array {
    $d = aeeso_ibge($cep, $cidade, $uf);
    return [$d['ibge'] !== '' ? $d['ibge'] : mb_substr($cidade, 0, 40), $d['uf']];
}
function aeeso_dados_cliente(WC_Order $o): array {
    $uid = (int) $o->get_customer_id();
    $doc = aeeso_doc($o);
    $pj = strlen($doc) === 14;
    $ie = strtoupper(trim((string) ($o->get_meta('_billing_ie') ?: ($uid ? get_user_meta($uid, 'billing_ie', true) : ''))));
    // IE com pontos passa de 14 caracteres e a Omie recusa o cliente ("131.585.891.111"): vai só números e letras (ou ISENTO)
    if ($ie !== '' && !str_contains($ie, 'ISENT')) $ie = (string) preg_replace('/[^0-9A-Z]/', '', $ie); elseif ($ie !== '') $ie = 'ISENTO';
    // Telefone é opcional na Omie, mas um número inválido faz ela recusar o cliente e o pedido trava: inválido não vai
    $tel = aeeso_telefone_partes($o->get_billing_phone());
    $cel = aeeso_telefone_partes((string) $o->get_meta('_billing_cellphone'));
    if (!$tel && $cel) { $tel = $cel; $cel = null; }
    if ($cel === $tel) $cel = null;
    $nome = trim($o->get_billing_first_name() . ' ' . $o->get_billing_last_name());
    $m = fn($k) => (string) $o->get_meta('_billing_' . $k);
    $cid_fat = aeeso_cidade($o->get_billing_postcode(), $o->get_billing_city(), $o->get_billing_state());
    $c = [
        // UpsertClienteCpfCnpj casa pelo documento e recusa codigo_cliente_integracao
        'cnpj_cpf' => $doc, 'razao_social' => mb_substr($pj ? ($o->get_billing_company() ?: $nome) : $nome, 0, 60),
        'nome_fantasia' => mb_substr($pj ? ($o->get_billing_company() ?: $nome) : $nome, 0, 100),
        'email' => $o->get_billing_email(),
        'endereco' => mb_substr($o->get_billing_address_1(), 0, 60), 'endereco_numero' => mb_substr($m('number') ?: 'S/N', 0, 10),
        'complemento' => mb_substr($o->get_billing_address_2(), 0, 60), 'bairro' => mb_substr($m('neighborhood'), 0, 60),
        'cidade' => $cid_fat[0], 'estado' => $cid_fat[1], 'cep' => preg_replace('/\D/', '', $o->get_billing_postcode()),
        'telefone1_ddd' => $tel['ddd'] ?? '', 'telefone1_numero' => $tel['numero'] ?? '',
        'telefone2_ddd' => $cel['ddd'] ?? '', 'telefone2_numero' => $cel['numero'] ?? '',
        'contribuinte' => $pj && $ie && $ie !== 'ISENTO' ? 'S' : 'N', 'inscricao_estadual' => $pj ? ($ie ?: 'ISENTO') : '',
        'tags' => [['tag' => $pj ? 'PJ' : 'PF']],
    ];
    if ($o->get_shipping_address_1() && $o->get_shipping_postcode() !== $o->get_billing_postcode()) {
        $cid_ent = aeeso_cidade($o->get_shipping_postcode(), $o->get_shipping_city(), $o->get_shipping_state());
        $c['enderecoEntrega'] = ['entEndereco' => mb_substr($o->get_shipping_address_1(), 0, 60), 'entNumero' => (string) $o->get_meta('_shipping_number'), 'entComplemento' => mb_substr($o->get_shipping_address_2(), 0, 60),
            'entBairro' => (string) $o->get_meta('_shipping_neighborhood'), 'entCEP' => preg_replace('/\D/', '', $o->get_shipping_postcode()), 'entEstado' => $cid_ent[1], 'entCidade' => $cid_ent[0]];
    }
    $c = (array) apply_filters('aeeso_dados_cliente', $c, $o, $pj);
    return array_filter($c, fn($v) => $v !== '' && $v !== []);
}
/** Família da Omie = categoria principal do produto (criada na Omie na 1ª vez, código guardado na categoria). */
function aeeso_familia(WC_Product $p): int {
    $termos = wp_get_post_terms(aeeso_id_fiscal($p), 'product_cat', ['orderby' => 'parent', 'order' => 'DESC']);
    if (is_wp_error($termos) || !$termos) return 0;
    $t = $termos[0];
    if ($cod = (int) get_term_meta($t->term_id, aeeso_mk('_aeeso_familia'), true)) return $cod;
    $r = aeeso_req('geral/familias', 'UpsertFamilia', ['codInt' => 'wc_cat_' . $t->term_id, 'nomeFamilia' => mb_substr(html_entity_decode($t->name, ENT_QUOTES), 0, 50)], 'categoria ' . $t->term_id);
    $cod = (int) ($r['dados']['codigo'] ?? 0);
    if ($cod) update_term_meta($t->term_id, aeeso_mk('_aeeso_familia'), $cod);
    return $cod;
}
function aeeso_dados_produto(WC_Product $p): array {
    $id = $p->get_id();
    $f = aeeso_fiscal(aeeso_id_fiscal($p));
    $kg = round((float) wc_get_weight((float) $p->get_weight(), 'kg'), 3);
    $d = [
        'codigo_produto_integracao' => aeeso_cod_int($p), // nunca o SKU como chave: SKU muda
        'codigo' => $p->get_sku() ?: (string) apply_filters('aeeso_codigo_produto_sem_sku', 'WC' . $id, $p),
        'descricao' => mb_substr($p->get_name(), 0, 120),
        'unidade' => $f['unidade'] ?: 'UN',
        'ncm' => $f['ncm'],
        'ean' => method_exists($p, 'get_global_unique_id') ? (string) $p->get_global_unique_id() : '',
        'valor_unitario' => (float) $p->get_regular_price('edit'), // referência fixa; o pedido leva o preço real
        'peso_bruto' => $kg,
        'peso_liq' => (float) $f['peso_liq'] ?: $kg,
        'recomendacoes_fiscais' => array_filter(['origem_mercadoria' => (string) ($f['origem'] ?: '0'), 'id_cest' => preg_replace('/\D/', '', (string) $f['cest'])], fn($v) => $v !== ''),
        // Dimensões em cm (Omie) a partir da unidade configurada no Woo
        'altura' => round((float) wc_get_dimension((float) $p->get_height(), 'cm'), 2),
        'largura' => round((float) wc_get_dimension((float) $p->get_width(), 'cm'), 2),
        'profundidade' => round((float) wc_get_dimension((float) $p->get_length(), 'cm'), 2),
    ];
    if ($fam = aeeso_familia($p)) $d['codigo_familia'] = $fam;
    if (aeeso_kit($p)) $d['tipoItem'] = 'KT';
    $d = (array) apply_filters('aeeso_dados_produto', $d, $p);
    return array_filter($d, fn($v) => $v !== '' && $v !== 0.0 && $v !== []);
}
/** Meio de pagamento (tPag da NF-e) e conta corrente de cada forma de pagamento da loja. */
function aeeso_pagamento(WC_Order $o): array {
    $m = (string) $o->get_payment_method();
    $tipo = aeeso_parcelas_site($o) ? 'boleto' : (preg_match('/credit_?card|cartao|card/i', $m) ? 'cartao' : (preg_match('/pix/i', $m) ? 'pix' : (preg_match('/billet|boleto|ticket/i', $m) ? 'boleto' : ($m === 'bacs' ? 'transferencia' : 'outros'))));
    $tipo = (string) apply_filters('aeeso_tipo_pagamento', $tipo, $o);
    if (!in_array($tipo, ['cartao', 'pix', 'boleto', 'transferencia', 'outros'], true)) $tipo = 'outros';
    $tpag = ['cartao' => '03', 'pix' => '17', 'boleto' => '15', 'transferencia' => '18', 'outros' => '99'][$tipo];
    $conta = (int) aeeso_cfg('conta_' . $tipo, 0) ?: (int) aeeso_cfg('conta_corrente', 0);
    return ['tipo' => $tipo, 'tpag' => $tpag, 'conta' => $conta, 'doc' => ['cartao' => 'CRC', 'pix' => 'PIX', 'boleto' => 'BOL', 'transferencia' => 'TRA', 'outros' => '99999'][$tipo]];
}
/**
 * Parcelas do pedido: a prazo controlado pelo site usa as datas reais (condição "999" = personalizada);
 * cartão parcelado vira N parcelas de 30 dias; demais, à vista ("000").
 */
function aeeso_parcelas(WC_Order $o): array {
    $parc = aeeso_parcelas_site($o);
    $total = (float) $o->get_total();
    if ($parc && $total > 0) {
        $l = []; $soma = 0.0;
        $criado = $o->get_date_created() ? $o->get_date_created()->getTimestamp() : time();
        foreach ($parc as $i => $p) {
            $perc = $i === count($parc) - 1 ? round(100 - $soma, 2) : round((float) $p['valor'] / $total * 100, 2);
            $soma += $perc;
            $venc = strtotime((string) $p['venc']);
            $l[] = ['numero_parcela' => $i + 1, 'valor' => round((float) $p['valor'], 2), 'percentual' => $perc, 'data_vencimento' => gmdate('d/m/Y', $venc),
                'quantidade_dias' => max(0, (int) round(($venc - strtotime(gmdate('Y-m-d', $criado))) / DAY_IN_SECONDS)),
                'meio_pagamento' => '15', 'tipo_documento' => 'BOL', 'nao_gerar_boleto' => 'S']; // o boleto é do gateway; a Omie não gera outro
        }
        return ['codigo' => '999', 'lista' => $l];
    }
    // Cartão parcelado: N parcelas a cada 30 dias (o que a operadora repassa), para o contas a receber da Omie bater
    $n = (int) ($o->get_meta('_pagarme_installments_card1') ?: $o->get_meta('pagarme_installments_card1') ?: $o->get_meta('_installments'));
    $n = (int) apply_filters('aeeso_parcelas_cartao', $n, $o);
    if ($n > 0 && $total > 0 && preg_match('/credit_?card|cartao/i', (string) $o->get_payment_method())) {
        $l = []; $soma = 0.0; $cada = floor($total / $n * 100) / 100;
        $base = $o->get_date_paid() ? $o->get_date_paid()->getTimestamp() : time();
        for ($i = 1; $i <= $n; $i++) {
            $valor = $i === $n ? round($total - $cada * ($n - 1), 2) : $cada;
            $perc = $i === $n ? round(100 - $soma, 2) : round($valor / $total * 100, 2);
            $soma += $perc;
            $l[] = ['numero_parcela' => $i, 'valor' => $valor, 'percentual' => $perc, 'data_vencimento' => wp_date('d/m/Y', strtotime('+' . (30 * $i) . ' days', $base)), 'quantidade_dias' => 30 * $i, 'meio_pagamento' => '03', 'tipo_documento' => 'CRC', 'nao_gerar_boleto' => 'S'];
        }
        return ['codigo' => '999', 'lista' => $l];
    }
    return ['codigo' => '000', 'lista' => []];
}
/** Previsão de entrega a partir do prazo do método ("até 7 dias úteis") contando só dias úteis. */
function aeeso_previsao(string $titulo): string {
    if (!preg_match('/(\d{1,2})\s*dias?\s*(ú|u)teis/iu', $titulo, $m) && !preg_match('/(\d{1,2})\s*dias?/iu', $titulo, $m)) return '';
    $t = current_time('timestamp'); $n = (int) $m[1];
    while ($n > 0) { $t = strtotime('+1 day', $t); if ((int) gmdate('N', $t) < 6) $n--; }
    return gmdate('d/m/Y', $t);
}
/** Linhas "chave=valor" de uma configuração de texto. */
function aeeso_linhas(string $txt): array {
    return array_values(array_filter(array_map('trim', preg_split('/\R/', $txt) ?: [])));
}
/** Transportadora da Omie para o método de entrega do pedido (configuração "método=código", uma por linha). */
function aeeso_transportadora(WC_Order $o): array {
    $mapa = [];
    foreach (aeeso_linhas((string) aeeso_cfg('transportadoras', '')) as $linha) {
        if (preg_match('/^\s*([\w:.-]+)\s*[=:]\s*(\d+)\s*$/', $linha, $mm)) $mapa[$mm[1]] = (int) $mm[2];
    }
    $proprios = aeeso_linhas((string) aeeso_cfg('entrega_propria', ''));
    foreach ($o->get_items('shipping') as $sh) {
        $met = (string) $sh->get_method_id();
        $cod = $mapa[$met . ':' . $sh->get_instance_id()] ?? $mapa[$met] ?? 0;
        $t = ['metodo' => $met, 'titulo' => $sh->get_name(), 'prevista' => (string) $sh->get_meta('Entrega prevista'), 'codigo' => $cod,
            'retirada' => $met === 'local_pickup' || $met === 'pickup_location', 'proprio' => in_array($met, $proprios, true) || in_array($met . ':' . $sh->get_instance_id(), $proprios, true)];
        return (array) apply_filters('aeeso_transportadora', $t, $o, $sh);
    }
    return ['metodo' => '', 'titulo' => '', 'prevista' => '', 'codigo' => 0, 'retirada' => true, 'proprio' => false];
}
/**
 * Valores do item para a nota: [valor_unitario, desconto, impostos, unidade]. Padrão: preço cobrado e desconto do cupom.
 * A loja que destaca impostos (IPI, ICMS-ST/FCP-ST) entrega os valores pelo filtro aeeso_item_fiscal, para a nota
 * sair com o mesmo total que o cliente pagou.
 */
function aeeso_item_fiscal(WC_Order_Item_Product $it): array {
    $qtd = max(1e-9, (float) $it->get_quantity());
    $sub = (float) $it->get_subtotal(); $tot = (float) $it->get_total();
    $padrao = ['unitario' => round($sub / $qtd, 6), 'desconto' => round($sub - $tot, 2), 'impostos' => [], 'unidade' => ''];
    return array_merge($padrao, (array) apply_filters('aeeso_item_fiscal', $padrao, $it));
}
function aeeso_dados_pedido(WC_Order $o, string $cliente_omie): array {
    $pago = aeeso_pedido_pago($o);
    $pj = strlen(aeeso_doc($o)) === 14;
    $pg = aeeso_pagamento($o);
    $cenario = (int) aeeso_cfg($pj ? 'cenario_pj' : 'cenario_pf', 0);
    $det = []; $peso_b = 0.0; $peso_l = 0.0;
    $ie_cli = strtoupper((string) ($o->get_meta('_billing_ie') ?: ($o->get_customer_id() ? get_user_meta($o->get_customer_id(), 'billing_ie', true) : '')));
    $cfop = aeeso_cfop($o, $pj && $ie_cli !== '' && !str_contains($ie_cli, 'ISENT'));
    foreach ($o->get_items() as $it) {
        $p = $it->get_product();
        if (!$p) continue;
        $qtd = (float) $it->get_quantity();
        $fi = aeeso_item_fiscal($it);
        $base = aeeso_produto_omie($p);
        $linha = [
            'ide' => ['codigo_item_integracao' => 'wc_item_' . $it->get_id()],
            'produto' => array_filter(['codigo_produto_integracao' => aeeso_cod_int($base), 'codigo_produto' => aeeso_cod_int($base) === '' ? (int) get_post_meta($base->get_id(), aeeso_mk('_aeeso_produto'), true) : 0, 'quantidade' => $qtd, 'valor_unitario' => $fi['unitario'], 'unidade' => (string) $fi['unidade']]),
        ];
        if ($fi['desconto'] > 0) { $linha['produto']['tipo_desconto'] = 'V'; $linha['produto']['valor_desconto'] = $fi['desconto']; }
        if ($cfop !== '') $linha['produto']['cfop'] = $cfop;
        if ($fi['impostos']) $linha['imposto'] = $fi['impostos'];
        // Omie trabalha em kg (o peso líquido do cadastro fiscal já é em kg)
        $pl = (float) (aeeso_fiscal(aeeso_id_fiscal($base))['peso_liq'] ?: 0);
        $pb = (float) wc_get_weight((float) $p->get_weight(), 'kg');
        $peso_b += $pb * $qtd; $peso_l += ($pl ?: $pb) * $qtd;
        $adic = array_filter(['codigo_cenario_impostos_item' => $cenario, 'peso_bruto' => round($pb * $qtd, 3), 'peso_liquido' => round(($pl ?: $pb) * $qtd, 3)]);
        if ($adic) $linha['inf_adic'] = $adic;
        $det[] = $linha;
    }
    // Taxas do pedido: negativas (ex.: "Desconto Pix 5%") viram desconto rateado nos itens, como na nota;
    // positivas entram como outras despesas. Sem isso o total da Omie fica maior que o cobrado.
    $neg = 0.0; $pos = 0.0;
    foreach ($o->get_fees() as $fee) { $v = (float) $fee->get_total(); if ($v < 0) $neg += -$v; else $pos += $v; }
    if ($neg > 0 && $det) {
        $bases = array_map(fn($l) => $l['produto']['quantidade'] * $l['produto']['valor_unitario'] - ($l['produto']['valor_desconto'] ?? 0), $det);
        $soma = array_sum($bases); $resto = round($neg, 2);
        foreach ($det as $i => &$l) {
            $parte = $i === array_key_last($det) ? $resto : round($neg * ($soma > 0 ? $bases[$i] / $soma : 0), 2);
            $resto = round($resto - $parte, 2);
            $l['produto']['tipo_desconto'] = 'V';
            $l['produto']['valor_desconto'] = round(($l['produto']['valor_desconto'] ?? 0) + $parte, 2);
        }
        unset($l);
    }
    $parc = aeeso_parcelas($o);
    $cab = [
        'codigo_pedido_integracao' => 'wc' . $o->get_id(),
        'codigo_cliente' => (int) $cliente_omie,
        'data_previsao' => current_time('d/m/Y'),
        'etapa' => (string) aeeso_cfg($pago ? 'etapa_pago' : 'etapa_analise', $pago ? '50' : '10'),
        'codigo_parcela' => $parc['codigo'],
        'origem_pedido' => (string) aeeso_cfg('origem_pedido', 'WOO'),
        'quantidade_itens' => count($det),
    ];
    if ($parc['lista']) $cab['qtde_parcelas'] = count($parc['lista']);
    if ($cenario) $cab['codigo_cenario_impostos'] = $cenario;
    $tr = aeeso_transportadora($o);
    $frete = (float) $o->get_shipping_total();
    $fr = array_filter([
        'codigo_transportadora' => $tr['proprio'] ? 0 : $tr['codigo'],
        'valor_frete' => round($frete, 2), 'quantidade_volumes' => $tr['retirada'] ? 0 : max(1, (int) ceil($peso_b / 25)), 'especie_volumes' => $tr['retirada'] ? '' : 'CAIXA',
        'previsao_entrega' => preg_match('#^\d{2}/\d{2}/\d{4}$#', $tr['prevista']) ? $tr['prevista'] : aeeso_previsao($tr['titulo']), // data que o frete calculou
        'peso_bruto' => round($peso_b, 3), 'peso_liquido' => round($peso_l, 3), 'outras_despesas' => round($pos, 2),
    ], fn($v) => $v !== '' && $v !== 0 && $v !== 0.0);
    // "9" sem transporte (retirada) · "3" transporte próprio do remetente (entrega da loja) · "0" por conta do remetente (CIF, inclusive frete grátis)
    $fr['modalidade'] = $tr['retirada'] ? '9' : ($tr['proprio'] ? '3' : '0');
    $info = array_filter([
        'codigo_categoria' => (string) aeeso_cfg('categoria', '1.01.01'),
        'codVend' => aeeso_vendedor($o),
        'codigo_conta_corrente' => $pg['conta'],
        'consumidor_final' => $pj ? 'N' : 'S',
        'enviar_email' => aeeso_cfg('enviar_email', 1) ? 'S' : 'N',
        'numero_pedido_cliente' => (string) $o->get_order_number(),
        'meio_pagamento' => $pg['tpag'],
        'contato' => mb_substr(trim($o->get_billing_first_name() . ' ' . $o->get_billing_last_name()) . ($o->get_billing_phone() ? ' · ' . $o->get_billing_phone() : ''), 0, 100),
        'tipo_documento' => $pg['doc'],
        'utilizar_emails' => $o->get_billing_email(),
    ]);
    // Local de entrega na nota quando a entrega é em outro endereço (o faturamento pode ser diferente)
    if (!$tr['retirada'] && $o->get_shipping_postcode() && (preg_replace('/\D/', '', $o->get_shipping_postcode()) !== preg_replace('/\D/', '', $o->get_billing_postcode()) || $o->get_shipping_address_1() !== $o->get_billing_address_1() || $o->get_meta('_shipping_number') !== $o->get_meta('_billing_number'))) {
        $cid_ent = aeeso_cidade($o->get_shipping_postcode(), $o->get_shipping_city(), $o->get_shipping_state());
        $info['outros_detalhes'] = array_filter([
            'cCnpjCpfOd' => aeeso_doc($o), 'cNomeOd' => mb_substr(trim($o->get_shipping_company() ?: ($o->get_shipping_first_name() . ' ' . $o->get_shipping_last_name())), 0, 60),
            'cEnderecoOd' => mb_substr($o->get_shipping_address_1(), 0, 60), 'cNumeroOd' => (string) $o->get_meta('_shipping_number'), 'cComplementoOd' => mb_substr($o->get_shipping_address_2(), 0, 60),
            'cBairroOd' => (string) $o->get_meta('_shipping_neighborhood'), 'cCidadeOd' => $cid_ent[0], 'cEstadoOd' => $cid_ent[1],
            'cCEPOd' => preg_replace('/\D/', '', $o->get_shipping_postcode()), 'cTelefoneOd' => implode('', (array) aeeso_telefone_partes($o->get_shipping_phone() ?: $o->get_billing_phone())), 'cSepararEnderecoOd' => 'N',
        ]);
    }
    /* translators: %s: order number in the store */
    $titulo = (string) apply_filters('aeeso_obs_titulo', sprintf(__('Store order #%s', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_order_number()), $o);
    $obs = $titulo . ' · ' . $o->get_payment_method_title() . ($tr['titulo'] ? ' · ' . __('Shipping:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . $tr['titulo'] : '') . ($o->get_customer_note() ? ' · ' . __('Note:', 'ae-erp-sync-for-omie-and-woocommerce') . ' ' . $o->get_customer_note() : '');
    $d = ['cabecalho' => $cab, 'det' => $det, 'frete' => $fr, 'informacoes_adicionais' => $info, 'observacoes' => ['obs_venda' => mb_substr($obs, 0, 500)]];
    if ($parc['lista']) $d['lista_parcelas'] = ['parcela' => $parc['lista']];
    return (array) apply_filters('aeeso_dados_pedido', $d, $o);
}
