<?php
/**
 * Configuração, ambiente (testes/produção), cliente HTTP da API da Omie (com pausas por limite de uso e log)
 * e utilitários brasileiros (documento, telefone, cidade pelo CEP).
 */
defined('ABSPATH') || exit;

/* ================================================================ Configuração */

/** Valores padrão das configurações (WooCommerce → Configurações → Integração → Omie). */
function aeeso_padroes(): array {
    return [
        'ativa' => 0, 'ambiente' => 'teste', 'app_key_teste' => '', 'app_secret_teste' => '', 'app_key' => '', 'app_secret' => '',
        'conta_corrente' => '', 'conta_cartao' => '', 'conta_pix' => '', 'conta_boleto' => '', 'conta_transferencia' => '', 'categoria' => '1.01.01',
        'local_estoque' => '', 'cenario_pf' => '', 'cenario_pj' => '', 'etapa_pago' => '50', 'etapa_analise' => '10', 'etapa_entregue' => '70',
        'faturar_auto' => 1, 'estoque_sync' => 0, 'produto_auto' => 0, 'origem_pedido' => 'WOO', 'vendedor' => '', 'variacoes' => 1, 'validar_ncm' => 1, 'travar' => [], 'cfop_dentro' => '', 'cfop_fora' => '', 'cfop_fora_nc' => '', 'email_avisos' => '', 'log_detalhado' => 0, 'status_enviar' => ['processing', 'completed'], 'status_entregue' => 'completed', 'status_cancelar' => ['cancelled', 'refunded'], 'enviar_email' => 0, 'lancar_taxa' => 0, 'categoria_taxa' => '', 'enviar_nsu' => 0, 'baixar_recebimentos' => 0, 'transportadoras' => '', 'entrega_propria' => '', 'ao_excluir' => 'manter',
    ];
}
/**
 * Códigos que são de cada empresa na Omie (o aplicativo de teste é outra empresa): cada ambiente guarda os seus.
 * Em produção a chave é o nome puro; em testes, nome + "_teste".
 */
const AEESO_POR_AMBIENTE = ['conta_corrente', 'conta_cartao', 'conta_pix', 'conta_boleto', 'conta_transferencia', 'categoria', 'local_estoque',
    'cenario_pf', 'cenario_pj', 'etapa_pago', 'etapa_analise', 'etapa_entregue', 'transportadoras', 'vendedor', 'categoria_taxa'];
/** Nome do campo gravado para uma configuração no ambiente em uso. */
function aeeso_campo(string $k): string { return in_array($k, AEESO_POR_AMBIENTE, true) && aeeso_em_teste() ? $k . '_teste' : $k; }
/** Lê uma configuração. Caixas de seleção voltam como 1/0. Vazio cai no padrão informado (ou no padrão do plugin). */
function aeeso_cfg(string $k, $padrao = null) {
    if ($padrao === null) $padrao = aeeso_padroes()[$k] ?? '';
    if ($k !== 'ambiente') $k = aeeso_campo($k);
    $s = get_option('woocommerce_aeeso_settings', []);
    $v = is_array($s) ? ($s[$k] ?? null) : null;
    if ($v === 'yes') $v = 1; elseif ($v === 'no') $v = 0;
    return $v === null || $v === '' ? $padrao : $v;
}
/** Ambiente em uso: 'teste' (aplicativo de teste da Omie, notas sem valor fiscal) ou 'producao'. */
function aeeso_ambiente(): string { return aeeso_cfg('ambiente') === 'producao' ? 'producao' : 'teste'; }
function aeeso_em_teste(): bool { return aeeso_ambiente() === 'teste'; }
/** App Key e App Secret do ambiente em uso. Constantes do wp-config têm precedência sobre a tela. */
function aeeso_credenciais(?string $amb = null): array {
    $suf = ($amb ?? aeeso_ambiente()) === 'teste' ? '_teste' : '';
    $k = aeeso_constante('app_key' . $suf);
    return [$k ?? (string) aeeso_cfg('app_key' . $suf), aeeso_segredo('app_secret' . $suf)];
}

/* ================================================================ App Secret cifrado */

/**
 * Valor definido no wp-config: AEESO_APP_KEY / AEESO_APP_SECRET (produção) e
 * AEESO_APP_KEY_TEST / AEESO_APP_SECRET_TEST (aplicativo de teste). Null quando não definido.
 */
function aeeso_constante(string $campo): ?string {
    $c = 'AEESO_' . strtoupper(preg_replace('/_teste$/', '_test', $campo));
    return defined($c) && (string) constant($c) !== '' ? trim((string) constant($c)) : null;
}
const AEESO_CIFRA = 'aeo1:';
/** Chave de 32 bytes: AEESO_KEY do wp-config quando definida, senão os salts do WordPress. */
function aeeso_chave_cifra(): string {
    $base = defined('AEESO_KEY') && (string) AEESO_KEY !== '' ? (string) AEESO_KEY : wp_salt('auth');
    return sodium_crypto_generichash('aepress-omie|' . $base, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}
function aeeso_cifrar(string $v): string {
    if ($v === '') return '';
    $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return AEESO_CIFRA . sodium_bin2hex($n . sodium_crypto_secretbox($v, $n, aeeso_chave_cifra()));
}
/** Null quando o valor não abre com a chave atual (salts trocados ou AEESO_KEY diferente). */
function aeeso_decifrar(string $v): ?string {
    if (!str_starts_with($v, AEESO_CIFRA)) return null;
    $h = substr($v, strlen(AEESO_CIFRA));
    if (!ctype_xdigit($h) || strlen($h) % 2) return null;
    $b = sodium_hex2bin($h);
    if (strlen($b) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
    $r = sodium_crypto_secretbox_open(substr($b, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($b, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), aeeso_chave_cifra());
    return $r === false ? null : $r;
}
/** Valor gravado como está na opção (cifrado). */
function aeeso_segredo_gravado(string $campo): string {
    $s = get_option('woocommerce_aeeso_settings', []);
    return is_array($s) ? (string) ($s[$campo] ?? '') : '';
}
/**
 * App Secret em texto puro, só para a chamada à API (o campo sempre grava cifrado).
 * Se não abrir, conta como não configurado e marca o campo para a tela do plugin avisar (o site segue normal).
 */
function aeeso_segredo(string $campo): string {
    if (($c = aeeso_constante($campo)) !== null) return $c;
    $v = aeeso_segredo_gravado($campo);
    if ($v === '') return '';
    $r = aeeso_decifrar($v);
    $ruins = (array) get_option('aeeso_segredo_ilegivel', []);
    if ($r === null && !in_array($campo, $ruins, true)) update_option('aeeso_segredo_ilegivel', array_merge($ruins, [$campo]), false);
    elseif ($r !== null && in_array($campo, $ruins, true)) update_option('aeeso_segredo_ilegivel', array_values(array_diff($ruins, [$campo])), false);
    return $r ?? '';
}
/** Tira o App Secret de qualquer texto que vá para log. */
function aeeso_sem_segredo(string $t, string $sec): string { return $sec !== '' ? str_replace($sec, '***', $t) : $t; }
function aeeso_tem_credenciais(): bool { [$k, $s] = aeeso_credenciais(); return $k !== '' && $s !== ''; }
function aeeso_ativa(): bool { return (bool) aeeso_cfg('ativa', 0) && aeeso_tem_credenciais(); }
/**
 * Chave de cache por ambiente: os códigos que a Omie devolve (produto, família, cliente) são de uma empresa;
 * o aplicativo de teste é outra empresa, então cada ambiente guarda os seus.
 */
function aeeso_mk(string $k): string { return aeeso_em_teste() ? $k . '_teste' : $k; }
/**
 * Loja sem HPOS (pedidos na tabela de posts): o wc_get_orders ignora 'meta_query' e devolve todos os pedidos.
 * Repassa ao WP_Query só os filtros do plugin (chaves _aeeso_*), para contagens e buscas valerem nas duas formas de armazenamento.
 */
add_filter('woocommerce_order_data_store_cpt_get_orders_query', function ($q, $v) {
    $mq = (array) ($v['meta_query'] ?? []);
    $do_plugin = false;
    array_walk_recursive($mq, function ($x, $k) use (&$do_plugin) { if ($k === 'key' && str_starts_with((string) $x, '_aeeso_')) $do_plugin = true; });
    if ($do_plugin) $q['meta_query'] = empty($q['meta_query']) ? $mq : ['relation' => 'AND', $q['meta_query'], $mq]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- mesmo filtro que o HPOS já aplica
    return $q;
}, 10, 2);
function aeeso_nome_ambiente(?string $amb = null): string {
    return ($amb ?? aeeso_ambiente()) === 'teste' ? __('Test', 'ae-erp-sync-for-omie-and-woocommerce') : __('Production', 'ae-erp-sync-for-omie-and-woocommerce');
}
/** O pedido foi integrado no ambiente em uso? (pedido de teste não é faturado/cancelado pela conta de produção e vice-versa) */
function aeeso_pedido_no_ambiente(WC_Order $o): bool {
    $a = (string) $o->get_meta('_aeeso_ambiente');
    $app = (string) $o->get_meta('_aeeso_app');
    // Mesmo ambiente e mesmo aplicativo (trocar as chaves do ambiente = outra empresa na Omie)
    return ($a === '' || $a === aeeso_ambiente()) && ($app === '' || $app === aeeso_app_id());
}
/** Identificador curto do aplicativo (empresa) da Omie em uso num ambiente, sem expor a chave. */
function aeeso_app_id(?string $amb = null, ?string $chave = null): string {
    $k = $chave ?? aeeso_credenciais($amb)[0];
    return $k === '' ? '' : substr(md5('aeeso|' . $k), 0, 12);
}
/**
 * Trocou o aplicativo de um ambiente (outra empresa na Omie): os códigos guardados (produto, família, cliente) não valem
 * mais. Os pedidos já enviados ficam marcados com o aplicativo antigo, para não serem faturados/cancelados pelo novo.
 */
function aeeso_trocou_aplicativo(string $amb, string $chave_antiga): void {
    global $wpdb;
    $suf = $amb === 'teste' ? '_teste' : '';
    if ($chave_antiga !== '') {
        foreach (wc_get_orders(['limit' => -1, 'return' => 'ids', 'meta_query' => [['key' => '_aeeso_pedido', 'compare' => 'EXISTS'], ['key' => '_aeeso_app', 'compare' => 'NOT EXISTS']]]) as $oid) { // phpcs:ignore WordPress.DB.SlowDBQuery -- só quando as chaves mudam
            $o = wc_get_order($oid);
            if (!$o || ((string) $o->get_meta('_aeeso_ambiente') ?: 'producao') !== $amb) continue;
            $o->update_meta_data('_aeeso_app', aeeso_app_id($amb, $chave_antiga));
            $o->save_meta_data();
        }
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- limpeza em lote, só quando as chaves mudam
    foreach (['_aeeso_produto', '_aeeso_hash', '_aeeso_cod_int', '_aeeso_produto_erro', '_aeeso_enviado_em', '_aeeso_kit_comp', '_aeeso_kit_hash'] as $k) $wpdb->delete($wpdb->postmeta, ['meta_key' => $k . $suf]);
    $wpdb->delete($wpdb->termmeta, ['meta_key' => '_aeeso_familia' . $suf]);
    $wpdb->delete($wpdb->usermeta, ['meta_key' => '_aeeso_cliente' . $suf]);
    // phpcs:enable
    delete_option('aeeso_listas_' . $amb);
    delete_option('aeeso_analise');
    delete_option('aeeso_analise_omie');
    wp_cache_flush();
}
function aeeso_token(): string {
    $t = (string) get_option('aeeso_webhook_token');
    if (!$t) { $t = wp_generate_password(32, false); update_option('aeeso_webhook_token', $t, false); }
    return $t;
}
function aeeso_url_webhook(): string { return add_query_arg('t', aeeso_token(), rest_url('aeeso/v1/webhook')); }
/** Último aviso recebido da Omie (webhook), formatado: "03/12/2026 20:24 · VendaProduto.Faturada" ou "". */
function aeeso_ultimo_aviso(): string {
    $u = (string) get_option('aeeso_ultimo_webhook');
    if ($u === '') return '';
    [$quando, $topico] = array_pad(explode(' · ', $u, 2), 2, '');
    return date_i18n('d/m/Y H:i', strtotime($quando)) . (trim($topico) !== '' ? ' · ' . trim($topico) : '');
}
function aeeso_url_config(): string { return admin_url('admin.php?page=wc-settings&tab=integration&section=aeeso'); }

/* ================================================================ Marca AEPress nas telas do plugin */

/**
 * Cabeçalho das telas do plugin (padrão AEPress, igual ao AE Cookies): ícone, nome do produto, título da tela,
 * ações da tela e "Suporte". $acoes: [[rótulo, url, primário?], ...]. $h1 = false em telas que já têm o h1 do WooCommerce.
 */
function aeeso_cabecalho(string $titulo, array $acoes = [], bool $h1 = true): string {
    $tag = $h1 ? 'h1' : 'h2';
    $h = '<div class="aeeso-cab"><div class="aeeso-cab-marca"><img src="' . esc_url(AEESO_URL . 'assets/img/aeeso-icon.svg?ver=' . filemtime(AEESO_DIR . 'assets/img/aeeso-icon.svg')) . '" alt="" width="36" height="36">'
        . '<div><span class="aeeso-cab-produto">AE ERP Sync for Omie</span><' . $tag . ' class="aeeso-cab-tit">' . esc_html($titulo) . '</' . $tag . '></div></div><div class="aeeso-cab-acoes">';
    foreach ($acoes as [$rot, $url, $pri]) $h .= '<a class="button' . ($pri ? ' button-primary' : '') . '" href="' . esc_url($url) . '">' . esc_html($rot) . '</a>';
    $h .= '<a class="aeeso-cab-ajuda" href="' . esc_url(AEESO_SUPORTE) . '" target="_blank" rel="noopener">' . esc_html__('Support', 'ae-erp-sync-for-omie-and-woocommerce') . '</a></div></div>';
    // App Secret gravado que não abre mais (salts trocados): só nas telas do plugin, nunca no resto do painel
    if (array_filter((array) get_option('aeeso_segredo_ilegivel', []), fn($c) => aeeso_segredo_gravado((string) $c) !== '')) {
        $h .= '<div class="notice notice-error inline"><p>' . esc_html__('A saved Omie App Secret cannot be read because the WordPress security keys (salts) or AEESO_KEY changed. That environment is treated as not configured: paste the App Secret again in the settings.', 'ae-erp-sync-for-omie-and-woocommerce')
            . ' <a href="' . esc_url(aeeso_url_config()) . '">' . esc_html__('Settings', 'ae-erp-sync-for-omie-and-woocommerce') . '</a></p></div>';
    }
    return $h . ($h1 ? '<hr class="wp-header-end">' : '');
}
/** Rodapé discreto das telas do plugin: versão e site da AEPress. */
function aeeso_rodape(): string {
    return '<p class="aeeso-rodape"><a href="' . esc_url(AEESO_SITE) . '" target="_blank" rel="noopener">AE ERP Sync for Omie and WooCommerce</a> · '
        /* translators: %s: plugin version */
        . esc_html(sprintf(/* translators: %s: plugin version */ __('version %s', 'ae-erp-sync-for-omie-and-woocommerce'), AEESO_VERSAO)) . ' · <a href="https://aepress.com.br/" target="_blank" rel="noopener">AEPress</a></p>';
}

/* ================================================================ Limites da API */

/**
 * Pausa por método. A Omie limita por IP + App Key + Método ("Limites de consumo da API"): na 10ª requisição com erro
 * no mesmo método bloqueia por 30 min (HTTP 425, "API bloqueada por consumo indevido. Tente novamente em N segundos");
 * redundante (mesma chamada em 60 s) volta a contar a cada nova falha. Durante a pausa nenhuma chamada daquele método
 * sai: várias retentativas batendo juntas a cada fim de janela deixam pedidos horas sem nota. Sem $call, devolve a maior pausa ativa.
 */
function aeeso_pausa_restante(string $call = ''): int {
    $p = (array) get_option('aeeso_pausas', []);
    $ate = $call !== '' ? (int) ($p[$call] ?? 0) : (int) ($p ? max($p) : 0);
    return max(0, $ate - time());
}
function aeeso_pausar(string $call, int $seg): void {
    $p = array_filter((array) get_option('aeeso_pausas', []), fn($t) => (int) $t > time());
    $ate = time() + min(3600, max(60, $seg));
    if ($ate > (int) ($p[$call] ?? 0)) { $p[$call] = $ate; update_option('aeeso_pausas', $p, false); }
}
function aeeso_limite_hoje(): bool { return get_option('aeeso_limite_dia') === current_time('Y-m-d'); }

/* ================================================================ Cliente HTTP (com log, sem segredos) */

/** Chama a API com as credenciais do ambiente em uso (ou as informadas). Retorna ['ok', 'dados', 'erro', 'tentar_depois']. */
function aeeso_req(string $servico, string $call, array $param, string $ref = '', ?array $cred = null): array {
    [$key, $sec] = $cred ?? aeeso_credenciais();
    if ($key === '' || $sec === '') return ['ok' => false, 'dados' => [], 'erro' => __('Omie credentials missing (WooCommerce → Settings → Integration → Omie).', 'ae-erp-sync-for-omie-and-woocommerce'), 'tentar_depois' => false];
    // Limite diário da conta atingido hoje (ex.: aplicativo em avaliação, 100 chamadas/dia): nem chama até a virada do dia
    if (aeeso_limite_hoje() && get_option('aeeso_limite_app') === md5($key)) {
        return ['ok' => false, 'dados' => [], 'erro' => __('Omie daily call limit reached for this app. It resets at midnight; pending sends resume automatically.', 'ae-erp-sync-for-omie-and-woocommerce'), 'tentar_depois' => true, 'pausa' => true];
    }
    if ($resta = aeeso_pausa_restante($call)) {
        /* translators: %d: minutes until Omie releases the API */
        return ['ok' => false, 'dados' => [], 'erro' => sprintf(__('Omie paused for usage limit (releases in %d min)', 'ae-erp-sync-for-omie-and-woocommerce'), (int) ceil($resta / 60)), 'tentar_depois' => true, 'pausa' => true];
    }
    $r = wp_remote_post(AEESO_API . trim($servico, '/') . '/', [
        'timeout' => 40, 'headers' => ['Content-Type' => 'application/json'],
        'body' => wp_json_encode(['call' => $call, 'app_key' => $key, 'app_secret' => $sec, 'param' => [$param]]),
    ]);
    $code = is_wp_error($r) ? 0 : (int) wp_remote_retrieve_response_code($r);
    $body = is_wp_error($r) ? [] : (array) json_decode(wp_remote_retrieve_body($r), true);
    $erro = is_wp_error($r) ? $r->get_error_message() : (string) ($body['faultstring'] ?? ($code >= 400 ? 'HTTP ' . $code : ''));
    // Recusa "dentro" de uma resposta 200: FaturarPedidoVenda, TrocarEtapa etc. devolvem cCodStatus/codigo_status diferente
    // de "0" com o motivo (ex.: "O CFOP do produto não está preenchido"). Sem isto, a recusa passava como sucesso.
    if (!$erro) {
        $st = $body['cCodStatus'] ?? $body['codigo_status'] ?? null;
        if ($st !== null && trim((string) $st) !== '' && trim((string) $st) !== '0') {
            $erro = (string) ($body['cDescStatus'] ?? $body['cDesStatus'] ?? $body['descricao_status'] ?? '') ?: 'Status ' . $st;
        }
    }
    $erro = aeeso_sem_segredo(html_entity_decode($erro, ENT_QUOTES), $sec);
    // Log detalhado (opcional, para análise): chamada e resposta completas, sem as chaves, nos logs do WooCommerce
    if (aeeso_cfg('log_detalhado', 0) && function_exists('wc_get_logger')) {
        wc_get_logger()->debug(aeeso_sem_segredo((string) wp_json_encode(['metodo' => $servico . ' · ' . $call, 'ref' => $ref, 'http' => $code, 'pedido' => $param,
            'resposta' => mb_substr((string) wp_json_encode($body, JSON_UNESCAPED_UNICODE), 0, 6000), 'erro' => $erro], JSON_UNESCAPED_UNICODE), $sec), ['source' => 'aepress-omie']);
    }
    // Lista vazia vem como erro na Omie ("Não existem registros para a página [1]!"): é sucesso sem itens
    // Nas listagens, "Nenhuma conta corrente foi encontrada!" e afins também são lista vazia
    if ($erro && (preg_match('/n[aã]o existem registros/iu', $erro) || (str_starts_with($call, 'Listar') && preg_match('/nenhum[a]? .{0,40}(encontrad|cadastrad)/iu', $erro)))) { aeeso_log($servico . ' · ' . $call, 'ok', __('No records', 'ae-erp-sync-for-omie-and-woocommerce'), $ref); return ['ok' => true, 'dados' => [], 'erro' => '', 'tentar_depois' => false]; }
    // Limites da Omie: "Too many requests", bloqueio 425, consumo redundante, "aguarde N segundos"
    $depois = $code === 425 || $code === 429 || $code === 0 || ($code >= 500 && empty($body['faultstring']) && empty($body['cDescStatus'])) || preg_match('/too many|aguarde|consumo (indevido|redundante)|already|j[aá] realizad|timeout|broken|limite de \d+ requisi/iu', $erro);
    if ($erro && preg_match('/limite de \d+ requisi/iu', $erro)) { update_option('aeeso_limite_dia', current_time('Y-m-d'), false); update_option('aeeso_limite_app', md5($key), false); }
    // Bloqueio do aplicativo: respeita o tempo que a Omie informa (+30 s de folga) antes de qualquer nova chamada
    $seg = preg_match('/(\d+)\s*segundo/iu', $erro, $sm) ? (int) $sm[1] : 0;
    if ($code === 425 || ($erro && preg_match('/bloquead|consumo indevido/iu', $erro))) aeeso_pausar($call, ($seg ?: 1800) + 30);
    elseif ($code === 429 || ($erro && preg_match('/too many|redundan|j[aá] realizad|aguarde/iu', $erro))) aeeso_pausar($call, ($seg ?: 60) + 15);
    aeeso_log($servico . ' · ' . $call, $erro ? 'erro' : 'ok', aeeso_sem_segredo($erro ?: (string) ($body['descricao_status'] ?? $body['cDescStatus'] ?? $body['cDesStatus'] ?? 'OK'), $sec), $ref);
    return ['ok' => !$erro, 'dados' => $body, 'erro' => $erro, 'tentar_depois' => (bool) $depois];
}
/** Chave inválida ou aplicativo suspenso (ex.: aplicativo de teste que passou dos 7 dias). */
function aeeso_erro_chave(string $erro): bool { return (bool) preg_match('/chave de acesso|inv[aá]lid.*(app|chave)|suspens|app_key|app_secret/iu', $erro); }
/** Erro da Omie com a orientação do que fazer, quando a causa é conhecida. */
function aeeso_dica_erro(string $erro): string {
    if (preg_match('/cfop/iu', $erro)) return $erro . ' ' . __('Fill in the CFOP of the product in Omie (product registration or tax scenario), or set the default CFOP in the plugin settings. The plugin retries the invoice automatically every 6 hours.', 'ae-erp-sync-for-omie-and-woocommerce');
    if (preg_match('/redundan|consumo indevido|too many/iu', $erro)) {
        $seg = preg_match('/(\d+)\s*segundo/iu', $erro, $m) ? (int) $m[1] : 60;
        /* translators: %d: seconds */
        return sprintf(__('Omie blocks the same query repeated within 1 minute. Wait %d seconds and test again.', 'ae-erp-sync-for-omie-and-woocommerce'), max(5, $seg));
    }
    if (preg_match('/informa[cç][oõ]es da sua empresa/iu', $erro)) return $erro . ' ' . __('The company registration of this Omie app is not finished: open the app in Omie, complete the company data and try again.', 'ae-erp-sync-for-omie-and-woocommerce');
    if (aeeso_erro_chave($erro)) return $erro . ' ' . (aeeso_em_teste()
        ? __('Omie test apps expire after 7 days: ask Omie support to extend it or create a new test app and paste the new keys.', 'ae-erp-sync-for-omie-and-woocommerce')
        : __('Check that App Key and App Secret were copied from the right app and that the app is active in Omie.', 'ae-erp-sync-for-omie-and-woocommerce'));
    return $erro;
}
/** Log circular (últimas 400 chamadas): nunca grava credenciais nem o corpo inteiro. Dispara aeeso_log_registrado. */
function aeeso_log(string $acao, string $status, string $msg, string $ref = ''): void {
    $l = get_option('aeeso_log', []);
    if (!is_array($l)) $l = [];
    $linha = ['em' => current_time('mysql'), 'acao' => $acao, 'status' => $status, 'msg' => mb_substr($msg, 0, 300), 'ref' => $ref, 'amb' => aeeso_ambiente()];
    array_unshift($l, $linha);
    update_option('aeeso_log', array_slice($l, 0, 400), false);
    do_action('aeeso_log_registrado', $linha);
}

/* ================================================================ Uma integração de pedido por vez */

/**
 * Trava curta (add_option é atômico): a Omie aceita no máximo 4 chamadas simultâneas por método e cada pedido faz várias;
 * com a fila drenando vários pedidos ao mesmo tempo, isso estourava o limite. Expira sozinha (nunca prende a fila).
 */
function aeeso_travar(string $nome, int $seg = 120): bool {
    $k = 'aeeso_trava_' . $nome;
    if (add_option($k, time() + $seg, '', 'no')) return true;
    if ((int) get_option($k) < time()) { delete_option($k); return add_option($k, time() + $seg, '', 'no'); }
    return false;
}
function aeeso_destravar(string $nome): void { delete_option('aeeso_trava_' . $nome); }

/* ================================================================ Aviso por e-mail */

/** Avisa a equipe (e-mails das configurações) uma vez por pedido e por erro, quando o erro precisa de alguém (cadastro). */
function aeeso_avisar(WC_Order $o, string $erro): void {
    $para = array_filter(array_map('trim', explode(',', (string) aeeso_cfg('email_avisos', ''))), 'is_email');
    if (!$para) return;
    $chave = '_aeeso_aviso_' . md5((string) preg_replace('/\d+/', 'N', $erro));
    if ($o->get_meta($chave)) return;
    /* translators: 1: order number, 2: store name */
    $assunto = sprintf(__('[Omie] Order #%1$s needs attention · %2$s', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_order_number(), wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES));
    $corpo = sprintf(
        /* translators: 1: order number, 2: Omie order number, 3: error with guidance, 4: order edit link */
        __("The Omie integration of order #%1\$s stopped and needs an action.\n\nOmie order: %2\$s\nWhat Omie said: %3\$s\n\nAfter fixing it, the plugin retries automatically (every 6 hours for up to 7 days), or use \"Retry\" in the order:\n%4\$s", 'ae-erp-sync-for-omie-and-woocommerce'),
        $o->get_order_number(), (string) $o->get_meta('_aeeso_numero') ?: '—', aeeso_dica_erro($erro), $o->get_edit_order_url());
    if (wp_mail($para, $assunto, $corpo)) { $o->update_meta_data($chave, time()); $o->save_meta_data(); }
}

/* ================================================================ Utilitários */

/** Documento só com números e letras maiúsculas (CPF, CNPJ numérico ou CNPJ alfanumérico). */
function aeeso_doc_limpo(string $doc): string { return strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $doc)); }

/** DDDs em uso no Brasil (Anatel). DDD fora da lista, como 56, faz a Omie recusar o cadastro do cliente. */
const AEESO_DDDS = ['11', '12', '13', '14', '15', '16', '17', '18', '19', '21', '22', '24', '27', '28', '31', '32', '33', '34', '35', '37', '38',
    '41', '42', '43', '44', '45', '46', '47', '48', '49', '51', '53', '54', '55', '61', '62', '63', '64', '65', '66', '67', '68', '69',
    '71', '73', '74', '75', '77', '79', '81', '82', '83', '84', '85', '86', '87', '88', '89', '91', '92', '93', '94', '95', '96', '97', '98', '99'];
/**
 * Telefone brasileiro separado em DDD e número, ou null se inválido. Aceita +55. Fixo: 8 dígitos começando de 2 a 5;
 * celular: 9 dígitos começando com 9. Número inválido faz a Omie recusar o cliente (e o pedido trava), então não vai.
 */
function aeeso_telefone_partes(string $tel): ?array {
    $d = (string) preg_replace('/\D/', '', $tel);
    if ((strlen($d) === 12 || strlen($d) === 13) && str_starts_with($d, '55')) $d = substr($d, 2);
    if (!preg_match('/^\d{10,11}$/', $d) || !in_array(substr($d, 0, 2), AEESO_DDDS, true) || preg_match('/^(\d)\1+$/', substr($d, 2))) return null;
    $n = substr($d, 2);
    $ok = strlen($n) === 8 ? in_array($n[0], ['2', '3', '4', '5'], true) : $n[0] === '9';
    return $ok ? ['ddd' => substr($d, 0, 2), 'numero' => $n] : null;
}
/**
 * Código IBGE da cidade pela tabela de cidades da própria Omie (geral/cidades, PesquisarCidades), cache de 30 dias.
 * A loja pode entregar os dados do CEP pelo filtro aeeso_cep_dados (['uf','cidade','ibge']). '' = não achou.
 */
function aeeso_ibge(string $cep, string $cidade, string $uf): array {
    $pre = apply_filters('aeeso_cep_dados', null, (string) preg_replace('/\D/', '', $cep));
    if (is_array($pre) && !empty($pre['ibge'])) return ['ibge' => (string) $pre['ibge'], 'uf' => strtoupper((string) ($pre['uf'] ?? $uf))];
    $uf = strtoupper(trim($uf));
    $nome = strtoupper(trim((string) preg_replace('/\s+/', ' ', remove_accents($cidade))));
    if ($nome === '' || !preg_match('/^[A-Z]{2}$/', $uf)) return ['ibge' => '', 'uf' => $uf];
    $k = 'aeeso_cidade_' . md5($uf . '|' . $nome);
    $c = get_transient($k);
    if (is_string($c)) return ['ibge' => $c, 'uf' => $uf];
    $r = aeeso_req('geral/cidades', 'PesquisarCidades', ['pagina' => 1, 'registros_por_pagina' => 50, 'filtrar_cidade_contendo' => mb_substr($nome, 0, 40), 'filtrar_por_uf' => $uf]);
    if (!$r['ok']) return ['ibge' => '', 'uf' => $uf]; // falha da API: não guarda, tenta de novo no próximo envio
    $ibge = '';
    foreach ((array) ($r['dados']['lista_cidades'] ?? []) as $l) {
        if (strtoupper(remove_accents((string) ($l['cNome'] ?? ''))) === $nome && strtoupper((string) ($l['cUF'] ?? '')) === $uf) { $ibge = (string) ($l['nCodIBGE'] ?? ''); break; }
    }
    set_transient($k, $ibge, $ibge !== '' ? 30 * DAY_IN_SECONDS : DAY_IN_SECONDS);
    return ['ibge' => $ibge, 'uf' => $uf];
}
/* ================================================================ Status da loja que movem o pedido na Omie */

/** Status da loja (sem "wc-") que enviam o pedido para a Omie. */
function aeeso_status_enviar(): array { return array_values(array_filter((array) aeeso_cfg('status_enviar'), fn($s) => $s !== 'none')) ?: ['processing', 'completed']; }
/** Status da loja que move o pedido para a etapa de entrega ('' = nunca). */
function aeeso_status_entregue(): string { $s = (string) aeeso_cfg('status_entregue'); return $s === 'none' ? '' : $s; }
/** Status da loja que cancelam o pedido na Omie ([] = nunca cancela sozinho). */
function aeeso_status_cancelar(): array { return array_values(array_filter((array) aeeso_cfg('status_cancelar'), fn($s) => $s !== 'none')); }
/** Nomes dos status para mensagens ("Processando, Concluído"). */
function aeeso_nomes_status(array $l): string { return implode(', ', array_map('wc_get_order_status_name', $l)); }

/** Situação "pago de verdade" para faturar (a loja pode excluir formas a prazo, como crédito PJ). */
function aeeso_pedido_pago(WC_Order $o): bool { return (bool) apply_filters('aeeso_pedido_pago', $o->is_paid(), $o); }
/** Parcelas controladas pela própria loja (ex.: crédito PJ): lista de ['valor','venc','status','pago_em'] ou []. */
function aeeso_parcelas_site(WC_Order $o): array { return array_values((array) apply_filters('aeeso_parcelas_site', [], $o)); }
