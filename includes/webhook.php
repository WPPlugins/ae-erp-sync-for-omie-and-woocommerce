<?php
/**
 * Webhook da Omie (Omie → loja): responde 200 na hora e processa na fila. Estoque de produto, etapa do pedido e NF-e.
 * Endereço: /wp-json/aeeso/v1/webhook?t=TOKEN (o token fica na tela WooCommerce → Omie).
 */
defined('ABSPATH') || exit;

add_action('rest_api_init', function () {
    // Rota pública por natureza (quem chama é a Omie); a autorização é o token secreto conferido em aeeso_webhook()
    register_rest_route('aeeso/v1', '/webhook', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => 'aeeso_webhook']);
});

function aeeso_webhook(WP_REST_Request $req): WP_REST_Response {
    if (!hash_equals(aeeso_token(), (string) $req->get_param('t'))) return new WP_REST_Response(['ok' => false], 403);
    $b = (array) $req->get_json_params();
    $id = (string) ($b['messageId'] ?? md5((string) wp_json_encode($b)));
    if (get_transient('aeeso_msg_' . md5($id))) return new WP_REST_Response(['ok' => true, 'dup' => true], 200); // deduplica
    set_transient('aeeso_msg_' . md5($id), 1, DAY_IN_SECONDS);
    $topico = sanitize_text_field((string) ($b['topic'] ?? ''));
    $ev = (array) ($b['event'] ?? []);
    update_option('aeeso_ultimo_webhook', current_time('mysql') . ' · ' . $topico, false);
    update_option('aeeso_ultimo_webhook_ts', time(), false);
    delete_option('aeeso_webhook_alertado');
    aeeso_log(__('notice', 'ae-erp-sync-for-omie-and-woocommerce') . ' · ' . ($topico ?: __('Omie test', 'ae-erp-sync-for-omie-and-woocommerce')), 'ok', (string) wp_json_encode(array_map(fn($v) => is_scalar($v) ? sanitize_text_field((string) $v) : '…', $ev), JSON_UNESCAPED_UNICODE), 'webhook');
    if (stripos($topico, 'Produto') === 0) {
        $ids = aeeso_webhook_ids($ev, '/^wc_product_(\d+)$/');
        // Produto vinculado com código de integração próprio da Omie (importado ou de outro sistema)
        if (!$ids && !empty($ev['codigo_produto_integracao'])) { $m = aeeso_mapa_produtos(); if (isset($m['int'][(string) $ev['codigo_produto_integracao']])) $ids[] = $m['int'][(string) $ev['codigo_produto_integracao']]; }
        if (!$ids) foreach (['codigo_produto', 'idProduto', 'nCodProd', 'id_prod'] as $k) {
            if (!empty($ev[$k])) foreach (get_posts(['post_type' => 'product', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => 1, 'meta_key' => aeeso_mk('_aeeso_produto'), 'meta_value' => (string) $ev[$k]]) as $pid) $ids[] = (int) $pid; // phpcs:ignore WordPress.DB.SlowDBQuery
        }
        foreach (array_unique($ids) as $pid) aeeso_enfileirar('estoque_produto', [$pid], aeeso_webhook_espera('p' . $pid, 5, 120));
    }
    if (stripos($topico, 'VendaProduto') === 0 || stripos($topico, 'NFe') === 0) {
        $ids = aeeso_webhook_ids($ev, '/^wc(\d+)$/');
        // Sem o código de integração no evento: procura pelo código interno da Omie gravado no pedido
        if (!$ids) foreach (['idPedido', 'codigo_pedido', 'nCodPed', 'nIdPedido'] as $k) {
            if (!empty($ev[$k])) foreach (wc_get_orders(['limit' => 1, 'return' => 'ids', 'meta_key' => '_aeeso_pedido', 'meta_value' => (string) $ev[$k]]) as $oid) $ids[] = (int) $oid; // phpcs:ignore WordPress.DB.SlowDBQuery
        }
        // A etapa do aviso não é gravada: a consulta à API (aeeso_nf) grava a etapa real, então um aviso forjado não muda nada no pedido
        foreach (array_unique($ids) as $oid) aeeso_enfileirar('nf', [$oid], aeeso_webhook_espera('o' . $oid, 60, 300));
    }
    do_action('aeeso_webhook_recebido', $topico, $ev);
    return new WP_REST_Response(['ok' => true], 200);
}

/**
 * Atraso da consulta disparada por aviso: a primeira sai em $min segundos; avisos seguidos do mesmo pedido/produto
 * dentro de $janela segundos caem no fim da janela, e a fila (só uma pendente por item) junta todos numa consulta.
 * Limita o gasto do limite diário da API mesmo com o token vazado e avisos repetidos.
 */
function aeeso_webhook_espera(string $item, int $min, int $janela): int {
    $k = 'aeeso_wh_' . $item;
    $ate = (int) get_transient($k);
    if ($ate > time()) return max($min, $ate - time());
    set_transient($k, time() + $janela, $janela);
    return $min;
}

/** IDs da loja encontrados em qualquer campo do evento (os nomes dos campos variam entre os tópicos da Omie). */
function aeeso_webhook_ids(array $ev, string $padrao): array {
    $ids = [];
    array_walk_recursive($ev, function ($v) use (&$ids, $padrao) { if (is_scalar($v) && preg_match($padrao, (string) $v, $m)) $ids[] = (int) $m[1]; });
    return array_values(array_unique($ids));
}

/* ================================================================ Webhook parado */

/**
 * A Omie avisa a loja (VendaProduto.Incluida, etapa, NF) a cada pedido que o plugin envia. Se um pedido foi enviado há mais de
 * 6 h e nenhum aviso chegou desde então, o webhook está parado (endereço apagado na Omie, token trocado, site bloqueando).
 * Sem envio, não há alarme: loja parada não é webhook parado. Retorna o horário do envio sem resposta ou 0.
 */
function aeeso_webhook_parado(): int {
    if (!aeeso_ativa()) return 0;
    $envio = (int) get_option('aeeso_ultimo_envio_' . aeeso_ambiente(), 0);
    $aviso = (int) get_option('aeeso_ultimo_webhook_ts', 0);
    return $envio && $envio > $aviso && time() - $envio > 6 * HOUR_IN_SECONDS ? $envio : 0;
}
function aeeso_vigiar_webhook(): void {
    $desde = aeeso_webhook_parado();
    if (!$desde || get_option('aeeso_webhook_alertado')) return;
    $para = array_filter(array_map('trim', explode(',', (string) aeeso_cfg('email_avisos', ''))), 'is_email') ?: [get_option('admin_email')];
    /* translators: %s: store name */
    $assunto = sprintf(__('[Omie] Omie stopped sending notices to the store · %s', 'ae-erp-sync-for-omie-and-woocommerce'), wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES));
    $corpo = sprintf(
        /* translators: 1: date of the last order sent, 2: last notice received, 3: webhook URL, 4: plugin overview URL */
        __("Orders are being sent to Omie, but no notice came back since %1\$s (last notice: %2\$s).\n\nWithout these notices the store does not learn when an invoice is issued, stock changes or an order moves in Omie (the hourly check still catches up, but slower).\n\nCheck in Omie Developer → your app → Webhook that the address is exactly:\n%3\$s\n\nThen click \"Send test\" there. Details:\n%4\$s", 'ae-erp-sync-for-omie-and-woocommerce'),
        wp_date('d/m/Y H:i', $desde), aeeso_ultimo_aviso() ?: __('never', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_url_webhook(), admin_url('admin.php?page=aeeso'));
    if (wp_mail($para, $assunto, $corpo)) update_option('aeeso_webhook_alertado', time(), false);
}
add_action('aeeso_varredura', 'aeeso_vigiar_webhook', 5);
