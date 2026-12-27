<?php
/**
 * Configurações em WooCommerce → Configurações → Integração → Omie (formulário nativo do WooCommerce),
 * com o passo a passo no topo, explicação de cada campo (o que faz e onde achar na Omie) e listas vindas da Omie.
 * Cada campo é validado aqui no servidor; a tela também trava a digitação (assets/admin.js).
 */
defined('ABSPATH') || exit;

class AEESO_Integracao extends WC_Integration {

    public function __construct() {
        $this->id = 'aeeso';
        $this->method_title = 'Omie';
        $this->method_description = __('Sends customers, products and paid orders to Omie and brings back the invoice (NF-e), order stage and stock.', 'ae-erp-sync-for-omie-and-woocommerce');
        $this->init_form_fields();
        $this->init_settings();
        add_action('woocommerce_update_options_integration_' . $this->id, [$this, 'process_admin_options']);
    }

    /** Campo com lista da Omie (select) quando a conexão já foi testada; senão, texto com trava de números. */
    private function campo_lista(string $base, string $titulo, string $desc, string $lista, string $vazio = '', string $mascara = 'numero', int $max = 15, array $fixas = []): array {
        $op = aeeso_listas()[$lista] ?? [] ?: $fixas;
        $atual = (string) aeeso_cfg($base, '');
        if ($op) {
            $o = $vazio !== '' ? ['' => $vazio] : ['' => __('— choose —', 'ae-erp-sync-for-omie-and-woocommerce')];
            foreach ($op as $cod => $nome) $o[(string) $cod] = $cod . ' · ' . $nome;
            /* translators: %s: code */
            if ($atual !== '' && !isset($o[$atual])) $o[$atual] = sprintf(__('%s · not found in Omie (check it)', 'ae-erp-sync-for-omie-and-woocommerce'), $atual);
            return ['title' => $titulo, 'type' => 'select', 'class' => 'wc-enhanced-select', 'options' => $o, 'description' => $desc, 'default' => aeeso_padroes()[$base] ?? ''];
        }
        return ['title' => $titulo, 'type' => 'text', 'description' => $desc . ' ' . __('Test the connection to choose from the Omie list instead of typing the code.', 'ae-erp-sync-for-omie-and-woocommerce'),
            'default' => aeeso_padroes()[$base] ?? '', 'custom_attributes' => ['inputmode' => $mascara === 'numero' ? 'numeric' : 'decimal', 'maxlength' => $max, 'data-aeeso-mascara' => $mascara]];
    }

    /** App Key: definida no wp-config, o campo mostra só a nota e fica bloqueado. */
    private function campo_chave(string $k, string $desc, array $attr): array {
        if (aeeso_constante($k) === null) return ['title' => 'App Key', 'type' => 'text', 'description' => $desc, 'custom_attributes' => $attr];
        return ['title' => 'App Key', 'type' => 'text', 'placeholder' => __('Defined in wp-config', 'ae-erp-sync-for-omie-and-woocommerce'),
            'description' => __('Defined in wp-config.php (it takes precedence over this field).', 'ae-erp-sync-for-omie-and-woocommerce'), 'custom_attributes' => ['disabled' => 'disabled']];
    }

    /** Origem do pedido na Omie (lista da Omie; "WOO" = WooCommerce separa o canal nos relatórios). */
    private function campo_origem(): array {
        $op = aeeso_listas()['origens'] ?? ['WOO' => 'Woocommerce', 'API' => 'Integração (API)'];
        $o = [];
        foreach ($op as $cod => $nome) $o[(string) $cod] = $cod . ' · ' . $nome;
        return ['title' => __('Order origin', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'select', 'class' => 'wc-enhanced-select', 'options' => $o, 'default' => 'WOO',
            'description' => __('How the store orders appear in Omie. "WOO · Woocommerce" separates the online store in the Omie sales reports.', 'ae-erp-sync-for-omie-and-woocommerce')];
    }

    /** Métodos de entrega da loja com o id a usar no mapeamento de transportadoras. */
    private function metodos_entrega(): string {
        if (!class_exists('WC_Shipping_Zones')) return '';
        $zonas = WC_Shipping_Zones::get_zones();
        $zonas[] = ['zone_name' => __('Other locations', 'ae-erp-sync-for-omie-and-woocommerce'), 'shipping_methods' => (new WC_Shipping_Zone(0))->get_shipping_methods()];
        $l = [];
        foreach ($zonas as $z) foreach ((array) ($z['shipping_methods'] ?? []) as $m) {
            if (($m->enabled ?? 'yes') !== 'yes') continue;
            $l[] = '<code>' . esc_html($m->id . ':' . $m->instance_id) . '</code> ' . esc_html($m->get_title()) . ' <span class="description">(' . esc_html($z['zone_name']) . ')</span>';
        }
        return $l ? '<br><strong>' . esc_html__('Shipping methods of this store:', 'ae-erp-sync-for-omie-and-woocommerce') . '</strong><br>' . implode('<br>', $l) : '';
    }

    public function init_form_fields() {
        $p = aeeso_padroes();
        $c = fn($k) => aeeso_campo($k);
        $amb = aeeso_nome_ambiente();
        $chave = __('Omie Developer → "Aplicativos" → click the app → App Key. Or "Meus Aplicativos" → gear of the app → "Resumo do App" → "Chave de Integração (API)".', 'ae-erp-sync-for-omie-and-woocommerce');
        $segredo = __('Same place as the App Key; click "Exibir" to see it. Stored encrypted: this page shows only the last 4 characters and it is never written to the log. You can also define it in wp-config.php (AEESO_APP_SECRET, or AEESO_APP_SECRET_TEST for the test app).', 'ae-erp-sync-for-omie-and-woocommerce');
        $num = ['inputmode' => 'numeric', 'autocomplete' => 'off', 'data-aeeso-mascara' => 'numero', 'maxlength' => 20];
        $status = [];
        foreach (wc_get_order_statuses() as $k => $nome) if (!in_array($k, ['wc-checkout-draft'], true)) $status[preg_replace('/^wc-/', '', $k)] = $nome;
        // Etapas padrão da Omie, para escolher mesmo antes de testar a conexão
        $etapas = ['10' => 'Pedido de Venda', '50' => 'Faturar', '60' => 'Faturado', '70' => 'Entrega'];
        $this->form_fields = [
            'ativa' => ['title' => __('Integration', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Integration on', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'no',
                'description' => __('When on, paid orders are sent to Omie in the background (never during checkout). Switching off stops new sends; nothing is deleted.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'ambiente' => ['title' => __('Environment', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'select', 'default' => 'teste',
                'options' => ['teste' => __('Test (Omie test app, invoices without fiscal value)', 'ae-erp-sync-for-omie-and-woocommerce'), 'producao' => __('Production (real company, real invoices)', 'ae-erp-sync-for-omie-and-woocommerce')],
                'description' => __('Omie has no separate sandbox: the test environment is a free test app, with demo data and invoices without fiscal value, valid for 7 days (Omie support can extend it). Each environment has its own keys and its own codes (accounts, category, stages), because they are different companies in Omie. Orders sent in one environment are not invoiced or cancelled by the other.', 'ae-erp-sync-for-omie-and-woocommerce')],

            'sec_teste' => ['title' => __('Test app keys', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'title',
                'description' => __('Create a test app in Omie: "Meus Aplicativos" → "+ Novo Aplicativo" (or "Novo teste grátis"). Only Omie administrators can create apps and see the keys.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'app_key_teste' => $this->campo_chave('app_key_teste', $chave, $num),
            'app_secret_teste' => ['title' => 'App Secret', 'type' => 'password', 'description' => $segredo, 'custom_attributes' => ['autocomplete' => 'new-password']],
            'sec_producao' => ['title' => __('Production app keys', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'title',
                'description' => __('The app of your real company in Omie. Fill in when the tests are fine and switch "Environment" to Production.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'app_key' => $this->campo_chave('app_key', $chave, $num),
            'app_secret' => ['title' => 'App Secret', 'type' => 'password', 'description' => $segredo, 'custom_attributes' => ['autocomplete' => 'new-password']],

            /* translators: %s: environment (Test/Production) */
            'sec_financeiro' => ['title' => sprintf(__('Finance · %s', 'ae-erp-sync-for-omie-and-woocommerce'), $amb), 'type' => 'title',
                'description' => __('Codes of the company of the current environment. The names are the same you see in Omie under Finanças → Contas Correntes.', 'ae-erp-sync-for-omie-and-woocommerce')],
            $c('conta_corrente') => $this->campo_lista('conta_corrente', __('Default bank account', 'ae-erp-sync-for-omie-and-woocommerce'), __('Required. Where Omie records the store sales when there is no specific account below.', 'ae-erp-sync-for-omie-and-woocommerce'), 'contas'),
            $c('conta_cartao') => $this->campo_lista('conta_cartao', __('Account · card', 'ae-erp-sync-for-omie-and-woocommerce'), __('Sales paid by card (e.g. the account of your card acquirer). Empty = default account.', 'ae-erp-sync-for-omie-and-woocommerce'), 'contas', __('Default account', 'ae-erp-sync-for-omie-and-woocommerce')),
            $c('conta_pix') => $this->campo_lista('conta_pix', __('Account · Pix', 'ae-erp-sync-for-omie-and-woocommerce'), __('Sales paid by Pix. Empty = default account.', 'ae-erp-sync-for-omie-and-woocommerce'), 'contas', __('Default account', 'ae-erp-sync-for-omie-and-woocommerce')),
            $c('conta_boleto') => $this->campo_lista('conta_boleto', __('Account · boleto and payment terms', 'ae-erp-sync-for-omie-and-woocommerce'), __('Sales by boleto and orders on payment terms. Empty = default account.', 'ae-erp-sync-for-omie-and-woocommerce'), 'contas', __('Default account', 'ae-erp-sync-for-omie-and-woocommerce')),
            $c('conta_transferencia') => $this->campo_lista('conta_transferencia', __('Account · bank transfer', 'ae-erp-sync-for-omie-and-woocommerce'), __('Sales by bank transfer. Empty = default account.', 'ae-erp-sync-for-omie-and-woocommerce'), 'contas', __('Default account', 'ae-erp-sync-for-omie-and-woocommerce')),
            $c('categoria') => $this->campo_lista('categoria', __('Revenue category', 'ae-erp-sync-for-omie-and-woocommerce'), __('Category of the sales in Omie finance (revenue categories; your accountant usually defines them). Format like 1.01.01.', 'ae-erp-sync-for-omie-and-woocommerce'), 'categorias', '', 'categoria', 20),
            'baixar_recebimentos' => ['title' => __('Receipts', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Settle in Omie what was paid in the store', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'no',
                'description' => __('When the invoice is issued, Omie creates the account receivable. With this on, what was already paid in the store (card, Pix, boleto, paid installment) is settled there automatically, and a settlement undone in the store is cancelled there.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'enviar_nsu' => ['title' => __('Card details in the receipt', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Send NSU, brand and authorization of the payment with the receipt', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'no',
                'description' => __('Optional, for the card reconciliation with the acquirer statement. Works with any payment plugin that records these data in the order (and with the official Pagar.me plugin). What is not available is simply left out. Needs "Receipts" on.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'lancar_taxa' => ['title' => __('Payment fees', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Record the fee of each payment as an expense in Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'no',
                'description' => __('Optional. When the invoice is issued, the fee goes to the bank account of the payment method as an expense, once per order. Uses the real fee when the payment plugin informs it; otherwise the rate set below for that payment method.', 'ae-erp-sync-for-omie-and-woocommerce')],
            $c('categoria_taxa') => $this->campo_lista('categoria_taxa', __('Expense category of fees', 'ae-erp-sync-for-omie-and-woocommerce'), __('E.g. "Tarifas bancárias" or "Taxas de cartão" (expense categories, 2.x).', 'ae-erp-sync-for-omie-and-woocommerce'), 'categorias_despesa', '', 'categoria', 20),
            'taxas_gateways' => ['title' => __('Rate per payment method', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'ae_taxas',
                'description' => __('Used only when the payment plugin does not inform the real fee. Percentage over the order total plus a fixed amount (e.g. card 3.99% + R$ 0.00; boleto 0% + R$ 3.49). Leave empty for methods without fee.', 'ae-erp-sync-for-omie-and-woocommerce')],

            /* translators: %s: environment (Test/Production) */
            'sec_fluxo' => ['title' => sprintf(__('Order flow · %s', 'ae-erp-sync-for-omie-and-woocommerce'), $amb), 'type' => 'title',
                'description' => __('Two different things: the status is the one of the order in WooCommerce (Processing, Completed...); the stage is where the sales order sits inside Omie (10 Pedido de Venda, 50 Faturar, 60 Faturado, 70 Entrega). Here you choose which store status moves the order to which Omie stage.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'status_enviar' => ['title' => __('Send to Omie when the store status is', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'multiselect', 'class' => 'wc-enhanced-select', 'options' => $status, 'default' => $p['status_enviar'],
                'description' => __('Usually Processing (paid) and Completed. Include another status only if the order is already confirmed at that point (e.g. a custom status for approved orders on payment terms).', 'ae-erp-sync-for-omie-and-woocommerce')],
            $c('etapa_pago') => $this->campo_lista('etapa_pago', __('Omie stage · paid order', 'ae-erp-sync-for-omie-and-woocommerce'), __('Where paid orders enter in Omie. Usually 50 (Faturar), so the invoice can be issued.', 'ae-erp-sync-for-omie-and-woocommerce'), 'etapas', '', 'numero', 2, $etapas),
            $c('etapa_analise') => $this->campo_lista('etapa_analise', __('Omie stage · unpaid order (payment terms)', 'ae-erp-sync-for-omie-and-woocommerce'), __('Where orders sent but not paid yet enter (payment terms), for approval, without automatic invoicing. Usually 10 (Pedido de Venda).', 'ae-erp-sync-for-omie-and-woocommerce'), 'etapas', '', 'numero', 2, $etapas),
            'faturar_auto' => ['title' => __('Invoicing', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Invoice paid orders automatically', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'yes',
                'description' => __('Omie issues the NF-e as soon as the paid order arrives. Off = the order waits in the paid stage for your team to invoice in Omie.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'status_entregue' => ['title' => __('Move to the delivery stage when the store status is', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'select', 'options' => ['none' => __('Never', 'ae-erp-sync-for-omie-and-woocommerce')] + $status, 'default' => $p['status_entregue'],
                'description' => __('Usually Completed. It only moves after the invoice is authorized.', 'ae-erp-sync-for-omie-and-woocommerce')],
            $c('etapa_entregue') => $this->campo_lista('etapa_entregue', __('Omie stage · delivered', 'ae-erp-sync-for-omie-and-woocommerce'), __('Usually 70 (Entrega).', 'ae-erp-sync-for-omie-and-woocommerce'), 'etapas', '', 'numero', 2, $etapas),
            'status_cancelar' => ['title' => __('Cancel in Omie when the store status is', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'multiselect', 'class' => 'wc-enhanced-select', 'options' => $status, 'default' => $p['status_cancelar'],
                'description' => __('Usually Cancelled and Refunded. Order already invoiced: the invoice is cancelled in Omie; not invoiced yet: the order is deleted in Omie. Leave empty to never cancel automatically.', 'ae-erp-sync-for-omie-and-woocommerce')],

            'sec_pedido' => ['title' => __('Order in Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'title'],
            'origem_pedido' => $this->campo_origem(),
            $c('vendedor') => $this->campo_lista('vendedor', __('Default seller', 'ae-erp-sync-for-omie-and-woocommerce'), __('Seller of the store orders in Omie (commission and sales reports by seller). A coupon can have its own seller: in the coupon, field "Seller in Omie".', 'ae-erp-sync-for-omie-and-woocommerce'), 'vendedores', __('No seller', 'ae-erp-sync-for-omie-and-woocommerce')),

            /* translators: %s: environment (Test/Production) */
            'sec_fiscal' => ['title' => sprintf(__('Invoice · %s', 'ae-erp-sync-for-omie-and-woocommerce'), $amb), 'type' => 'title'],
            $c('cenario_pf') => $this->campo_lista('cenario_pf', __('Tax scenario · consumer', 'ae-erp-sync-for-omie-and-woocommerce'), __('Omie calculates the invoice taxes by the tax scenario. Used for orders from individuals (CPF).', 'ae-erp-sync-for-omie-and-woocommerce'), 'cenarios', __('Omie default scenario', 'ae-erp-sync-for-omie-and-woocommerce')),
            $c('cenario_pj') => $this->campo_lista('cenario_pj', __('Tax scenario · company', 'ae-erp-sync-for-omie-and-woocommerce'), __('Used for orders from companies (CNPJ).', 'ae-erp-sync-for-omie-and-woocommerce'), 'cenarios', __('Omie default scenario', 'ae-erp-sync-for-omie-and-woocommerce')),
            'cfop_dentro' => ['title' => __('CFOP · same state', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'text', 'placeholder' => '5.102', 'custom_attributes' => ['maxlength' => 5, 'data-aeeso-mascara' => 'cfop'],
                'description' => __('Optional. Sent in each item when the customer is in the same state as the company. Empty = Omie uses the CFOP of the product or tax scenario. Ask your accountant (e.g. 5.102 resale, 5.101 own production).', 'ae-erp-sync-for-omie-and-woocommerce')],
            'cfop_fora' => ['title' => __('CFOP · other state (taxpayer)', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'text', 'placeholder' => '6.102', 'custom_attributes' => ['maxlength' => 5, 'data-aeeso-mascara' => 'cfop'],
                'description' => __('Optional. Customer in another state with state registration (company that pays ICMS).', 'ae-erp-sync-for-omie-and-woocommerce')],
            'cfop_fora_nc' => ['title' => __('CFOP · other state (consumer)', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'text', 'placeholder' => '6.108', 'custom_attributes' => ['maxlength' => 5, 'data-aeeso-mascara' => 'cfop'],
                'description' => __('Optional. Customer in another state without state registration (individual or exempt company). Empty = same as above.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'enviar_email' => ['title' => __('Invoice e-mail', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Omie e-mails the invoice to the customer', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'no',
                'description' => sprintf(
                    /* translators: %s: link to the WooCommerce e-mail settings */
                    __('The store already sends the e-mail "Invoice (NF-e) of the order" with the DANFE and XML, in the store layout (%s). Turn this on only if you prefer the Omie e-mail; with both on, the customer receives it twice.', 'ae-erp-sync-for-omie-and-woocommerce'),
                    '<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=email&section=aeeso_email_nf')) . '">' . esc_html__('WooCommerce → E-mails', 'ae-erp-sync-for-omie-and-woocommerce') . '</a>')],

            'sec_estoque' => ['title' => __('Stock', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'title'],
            'estoque_sync' => ['title' => __('Stock', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Bring stock from Omie to the store', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'no',
                'description' => __('Omie becomes the stock source: the store shows physical stock minus what is committed and minus store orders not yet sent. Updated by webhook and checked every 6 hours.', 'ae-erp-sync-for-omie-and-woocommerce')],
            $c('local_estoque') => $this->campo_lista('local_estoque', __('Stock location', 'ae-erp-sync-for-omie-and-woocommerce'), __('Only if your company uses more than one stock location in Omie.', 'ae-erp-sync-for-omie-and-woocommerce'), 'locais', __('Omie default location', 'ae-erp-sync-for-omie-and-woocommerce')),

            'sec_produtos' => ['title' => __('Products', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'title',
                'description' => sprintf(
                    /* translators: %s: link to the sync screen */
                    __('To bring products from Omie (as drafts) or send the store products to Omie, use %s. It analyzes first and shows everything before changing anything.', 'ae-erp-sync-for-omie-and-woocommerce'),
                    '<a href="' . esc_url(aeeso_url_sync()) . '">' . esc_html__('Products → Sync with Omie', 'ae-erp-sync-for-omie-and-woocommerce') . '</a>')],
            'variacoes' => ['title' => __('Variations', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Send variations as separate products', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'yes',
                'description' => __('Each variation (size, color, flavor) becomes its own product in Omie, with its SKU: stock and invoice by variation. Off = variations are added up in the main product.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'validar_ncm' => ['title' => __('NCM', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Check the NCM in the Omie NCM table', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'yes',
                'description' => __('The product screen shows the NCM description (or that it does not exist) and lets you search by description. An order with an NCM that does not exist waits, instead of being refused by Omie.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'produto_auto' => ['title' => __('Product changes', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Send to Omie when a published product is saved', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'no',
                'description' => __('Keeps name, price, NCM, weights and dimensions up to date in Omie. Off = products go to Omie only with the orders or by "Send to Omie". Products without NCM are not sent.', 'ae-erp-sync-for-omie-and-woocommerce')],

            'travar' => ['title' => __('Fields that come from Omie', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'multiselect', 'class' => 'wc-enhanced-select', 'options' => aeeso_grupos_trava(), 'default' => [],
                'description' => __('Optional. In products linked to Omie, these fields become read-only in the store (product screen, quick edit, bulk edit and CSV import) with the note "change it in Omie". They are updated from Omie by the product notice (webhook) and by an hourly check of the products changed in Omie. Stock is only locked with "Bring stock from Omie" on. Products not linked stay editable.', 'ae-erp-sync-for-omie-and-woocommerce')],

            'sec_avisos' => ['title' => __('Alerts and diagnostics', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'title'],
            'email_avisos' => ['title' => __('Alert e-mails', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'text', 'placeholder' => 'financeiro@sualoja.com.br, comercial@sualoja.com.br',
                'description' => __('Optional. Who receives an e-mail when an order stops because of something to fix in Omie (e.g. product CFOP, NCM, registration). Once per order and per error. Separate with commas.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'log_detalhado' => ['title' => __('Detailed log', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'checkbox', 'label' => __('Record every call and response (without keys) in WooCommerce → Status → Logs', 'ae-erp-sync-for-omie-and-woocommerce'), 'default' => 'no',
                'description' => __('For analysis with support. Turn off afterwards: it writes a lot.', 'ae-erp-sync-for-omie-and-woocommerce')],
            'ao_excluir' => ['title' => __('When the plugin is deleted', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'select', 'default' => 'manter',
                'options' => [
                    'manter' => __('Keep everything (installing again brings it all back)', 'ae-erp-sync-for-omie-and-woocommerce'),
                    'config' => __('Delete settings, keys and log; keep the Omie data in orders and products', 'ae-erp-sync-for-omie-and-woocommerce'),
                    'tudo' => __('Delete everything, including the Omie data saved in orders, products and customers', 'ae-erp-sync-for-omie-and-woocommerce'),
                ],
                'description' => __('Applies only when the plugin is deleted in Plugins. Deactivating never deletes anything. The invoices and orders in Omie are not affected.', 'ae-erp-sync-for-omie-and-woocommerce')],

            'sec_entrega' => ['title' => __('Shipping', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'title'],
            $c('transportadoras') => ['title' => __('Carrier per shipping method', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'textarea', 'css' => 'min-height:90px;font-family:monospace',
                'placeholder' => "correios-cws=1234567890\nflat_rate:3=1234567890",
                'description' => __('One per line: method-id=Omie code of the carrier record. Use id:instance for a specific zone. Without a line, the invoice goes without carrier.', 'ae-erp-sync-for-omie-and-woocommerce') . $this->metodos_entrega()],
            'entrega_propria' => ['title' => __('Store own delivery', 'ae-erp-sync-for-omie-and-woocommerce'), 'type' => 'textarea', 'css' => 'min-height:60px;font-family:monospace',
                'placeholder' => "local_delivery\nflat_rate:5",
                'description' => __('One method id per line (e.g. your courier). The invoice goes as own transport of the sender, without carrier. Local pickup is detected automatically.', 'ae-erp-sync-for-omie-and-woocommerce')],
        ];
    }

    /** Passo a passo antes do formulário. */
    public function admin_options() {
        echo aeeso_cabecalho(__('Settings', 'ae-erp-sync-for-omie-and-woocommerce'), [[__('Overview', 'ae-erp-sync-for-omie-and-woocommerce'), admin_url('admin.php?page=aeeso'), false], [__('Sync products', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_url_sync(), false]], false) . wp_kses_post(wpautop($this->get_method_description())); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- cabeçalho montado com escape
        // Duas colunas: campos à esquerda, passo a passo fixo à direita (em tela estreita o passo a passo vem antes)
        $lado = '<div class="aeeso-config"><aside class="aeeso-config-lado">' . aeeso_passos_html()
            . '<p class="aeeso-config-link"><a href="' . esc_url(admin_url('admin.php?page=aeeso')) . '">' . esc_html__('Status, orders with errors and log: WooCommerce → Omie', 'ae-erp-sync-for-omie-and-woocommerce') . '</a></p>' . aeeso_rodape() . '</aside>';
        echo $lado; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- passo a passo e rodapé montados com escape
        // O rodapé da marca fica na coluna do passo a passo: aqui embaixo ele cairia entre os campos e o botão Salvar
        echo '<div class="aeeso-config-campos"><table class="form-table">' . $this->generate_settings_html($this->get_form_fields(), false) . '</table></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML do próprio WooCommerce
    }

    /** Erro de validação: avisa e mantém o valor anterior. */
    private function recusar(string $key, string $msg) {
        WC_Admin_Settings::add_error(($this->form_fields[$key]['title'] ?? $key) . ': ' . $msg);
        return $this->get_option($key);
    }
    private static function base(string $key): string { return preg_replace('/_teste$/', '', $key); }
    private function validar_codigo(string $key, string $v) {
        $v = trim($v);
        $b = self::base($key);
        if (in_array($b, ['conta_corrente', 'conta_cartao', 'conta_pix', 'conta_boleto', 'conta_transferencia', 'local_estoque', 'cenario_pf', 'cenario_pj', 'vendedor'], true)) {
            return $v === '' || preg_match('/^\d{1,15}$/', $v) ? $v : $this->recusar($key, __('use digits only.', 'ae-erp-sync-for-omie-and-woocommerce'));
        }
        if (in_array($b, ['etapa_pago', 'etapa_analise', 'etapa_entregue'], true)) return preg_match('/^\d{2}$/', $v) ? $v : $this->recusar($key, __('a stage has 2 digits (e.g. 10, 50, 70).', 'ae-erp-sync-for-omie-and-woocommerce'));
        if ($b === 'categoria_taxa') return $v === '' || preg_match('/^2(\.\d+)+$/', $v) ? $v : $this->recusar($key, __('use an expense category (2.x), e.g. 2.01.03.', 'ae-erp-sync-for-omie-and-woocommerce'));
        if ($b === 'categoria') return $v === '' || preg_match('/^\d+(\.\d+)+$/', $v) ? $v : $this->recusar($key, __('use the Omie format, e.g. 1.01.01.', 'ae-erp-sync-for-omie-and-woocommerce'));
        if (in_array($b, ['cfop_dentro', 'cfop_fora', 'cfop_fora_nc'], true)) {
            $d = (string) preg_replace('/\D/', '', $v);
            return $v === '' ? '' : (strlen($d) === 4 ? $d[0] . '.' . substr($d, 1) : $this->recusar($key, __('CFOP has 4 digits (e.g. 5.102).', 'ae-erp-sync-for-omie-and-woocommerce')));
        }
        if ($b === 'email_avisos') {
            $l = array_filter(array_map('trim', explode(',', $v)));
            foreach ($l as $e) if (!is_email($e)) return $this->recusar($key, __('invalid e-mail.', 'ae-erp-sync-for-omie-and-woocommerce'));
            return implode(', ', $l);
        }
        // Definida no wp-config o campo vem desativado (fora do POST): mantém o que está no banco
        if ($b === 'app_key' && aeeso_constante($key) !== null) return (string) $this->get_option($key);
        if ($b === 'app_key') return $v === '' || preg_match('/^\d{6,20}$/', $v) ? $v : $this->recusar($key, __('the App Key has digits only.', 'ae-erp-sync-for-omie-and-woocommerce'));
        return $v;
    }
    /** Tabela de taxas por forma de pagamento (guardada em opção própria). */
    public function generate_ae_taxas_html($key, $data) {
        $cfg = aeeso_taxas_config();
        $formas = aeeso_formas_pagamento();
        $f = $this->get_field_key($key);
        ob_start();
        echo '<tr valign="top"><th scope="row" class="titledesc"><label>' . esc_html($data['title']) . '</label></th><td class="forminp">';
        if (!$formas) echo '<p>' . esc_html__('No active payment method.', 'ae-erp-sync-for-omie-and-woocommerce') . '</p>';
        else {
            echo '<table class="widefat striped aeeso-taxas"><thead><tr><th>' . esc_html__('Payment method', 'ae-erp-sync-for-omie-and-woocommerce') . '</th><th>%</th><th>R$</th></tr></thead><tbody>';
            foreach ($formas as $id => $nome) {
                $v = $cfg[$id] ?? ['pct' => '', 'fixo' => ''];
                echo '<tr><td>' . esc_html($nome) . ' <code>' . esc_html($id) . '</code></td>'
                    . '<td><input type="text" inputmode="decimal" data-aeeso-mascara="decimal" style="width:80px" name="' . esc_attr($f . '[' . $id . '][pct]') . '" value="' . esc_attr($v['pct'] !== '' ? wc_format_localized_decimal((string) $v['pct']) : '') . '" placeholder="0"></td>'
                    . '<td><input type="text" inputmode="decimal" data-aeeso-mascara="decimal" style="width:80px" name="' . esc_attr($f . '[' . $id . '][fixo]') . '" value="' . esc_attr($v['fixo'] !== '' ? wc_format_localized_decimal((string) $v['fixo']) : '') . '" placeholder="0,00"></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<p class="description">' . esc_html($data['description']) . '</p></td></tr>';
        return (string) ob_get_clean();
    }
    public function validate_ae_taxas_field($key, $value) {
        $l = [];
        $formas = aeeso_formas_pagamento();
        foreach ((array) $value as $id => $v) {
            $id = sanitize_key((string) $id);
            if (!isset($formas[$id]) || !is_array($v)) continue;
            $pct = aeeso_valor(sanitize_text_field(wp_unslash((string) ($v['pct'] ?? '')))) ?? 0.0;
            $fixo = aeeso_valor(sanitize_text_field(wp_unslash((string) ($v['fixo'] ?? '')))) ?? 0.0;
            if ($pct < 0 || $pct >= 30 || $fixo < 0 || $fixo > 1000) { $this->recusar((string) $key, __('rate between 0 and 30% and fixed amount between R$ 0 and R$ 1,000.', 'ae-erp-sync-for-omie-and-woocommerce')); return ''; }
            if ($pct > 0 || $fixo > 0) $l[$id] = ['pct' => round($pct, 4), 'fixo' => round($fixo, 2)];
        }
        // Formas desativadas agora mantêm a taxa guardada (voltam a valer se forem reativadas)
        update_option('aeeso_taxas_gateways', $l + array_diff_key(aeeso_taxas_config(), $formas), false);
        return '';
    }
    public function validate_text_field($key, $value) { return $this->validar_codigo((string) $key, sanitize_text_field(wp_unslash((string) $value))); }
    public function validate_select_field($key, $value) {
        $value = sanitize_text_field(wp_unslash((string) $value));
        if ($key === 'ambiente') return in_array($value, ['teste', 'producao'], true) ? $value : 'teste';
        if ($key === 'ao_excluir') return in_array($value, ['manter', 'config', 'tudo'], true) ? $value : 'manter';
        if ($key === 'origem_pedido') return preg_match('/^[A-Z0-9]{2,3}$/', $value) ? $value : 'WOO';
        if ($key === 'status_entregue') return $value === 'none' || isset($this->form_fields[$key]['options'][$value]) ? $value : $this->recusar($key, __('invalid status.', 'ae-erp-sync-for-omie-and-woocommerce'));
        return $this->validar_codigo((string) $key, $value);
    }
    public function validate_multiselect_field($key, $value) {
        $ok = array_keys((array) ($this->form_fields[$key]['options'] ?? []));
        $v = array_values(array_intersect(array_map('sanitize_key', array_map('wp_unslash', (array) $value)), $ok));
        if ($key === 'status_enviar' && !$v) return $this->recusar($key, __('choose at least one status.', 'ae-erp-sync-for-omie-and-woocommerce'));
        // Vazio de propósito (nunca cancelar sozinho) precisa ser guardado, senão o padrão voltaria
        return $v ?: ['none'];
    }
    /**
     * App Secret: o valor salvo nunca volta ao HTML. Vazio = mantém o atual; "Remove" apaga; preenchido valida e grava cifrado.
     * Definido no wp-config: campo bloqueado, nada é gravado.
     */
    public function generate_password_html($key, $data) {
        $id = $this->get_field_key($key);
        $data = wp_parse_args($data, ['title' => '', 'class' => '', 'css' => '', 'desc_tip' => false, 'description' => '', 'custom_attributes' => []]);
        unset($data['custom_attributes']['autocomplete']);
        $const = aeeso_constante((string) $key) !== null;
        $tem = aeeso_segredo_gravado((string) $key) !== '';
        $claro = $tem && !$const ? aeeso_segredo((string) $key) : '';
        $ilegivel = $tem && !$const && $claro === '';
        // Salvo: máscara com os 4 últimos (o segredo nunca vai para a página); ao focar, o JS seleciona tudo para colar por cima
        $mascara = $claro !== '' ? str_repeat("\u{2022}", 8) . substr($claro, -4) : '';
        ob_start();
        echo '<tr valign="top"><th scope="row" class="titledesc"><label for="' . esc_attr($id) . '">' . wp_kses_post($data['title']) . ' ' . $this->get_tooltip_html($data) . '</label></th><td class="forminp"><fieldset>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tooltip do WooCommerce
        echo '<legend class="screen-reader-text"><span>' . wp_kses_post($data['title']) . '</span></legend>';
        echo '<input class="input-text regular-input ' . esc_attr($data['class']) . '" type="text" name="' . esc_attr($id) . '" id="' . esc_attr($id) . '" style="' . esc_attr($data['css']) . '" value="' . esc_attr($mascara) . '"'
            . ($const ? ' placeholder="' . esc_attr__('Defined in wp-config', 'ae-erp-sync-for-omie-and-woocommerce') . '" disabled' : '')
            . ' autocomplete="off" spellcheck="false" data-1p-ignore="true" data-lpignore="true" data-aeeso-segredo="1" ' . $this->get_custom_attribute_html($data) . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- atributos escapados pelo WooCommerce
        if ($const) echo '<p class="description">' . esc_html__('Defined in wp-config.php (it takes precedence over this field).', 'ae-erp-sync-for-omie-and-woocommerce') . '</p>';
        elseif ($tem) {
            if (!$ilegivel) echo '<p class="description">' . esc_html__('Saved. To change it, paste the new one over it.', 'ae-erp-sync-for-omie-and-woocommerce') . '</p>';
            echo '<p><label><input type="checkbox" name="' . esc_attr($id . '_remover') . '" value="1"> ' . esc_html__('Remove', 'ae-erp-sync-for-omie-and-woocommerce') . '</label></p>';
        }
        if ($ilegivel) echo '<p class="description" style="color:#b32d2e">' . esc_html__('The saved App Secret cannot be read: the WordPress security keys (salts) or AEESO_KEY changed. Paste it again; until then this environment is treated as not configured.', 'ae-erp-sync-for-omie-and-woocommerce') . '</p>';
        echo $this->get_description_html($data) . '</fieldset></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- descrição do WooCommerce
        return (string) ob_get_clean();
    }
    public function validate_password_field($key, $value) {
        $key = (string) $key;
        // Mantém o valor atual (já cifrado; texto puro antigo é cifrado aqui)
        $atual = aeeso_segredo_gravado($key);
        $manter = $atual === '' || str_starts_with($atual, AEESO_CIFRA) ? $atual : aeeso_cifrar($atual);
        if (aeeso_constante($key) !== null) return $manter;
        if (!empty($this->get_post_data()[$this->get_field_key($key) . '_remover'])) return '';
        $value = trim(sanitize_text_field(wp_unslash((string) $value)));
        // Vazio ou a própria máscara ("••••••••45cd") = mantém o atual
        if ($value === '' || str_starts_with($value, "\u{2022}")) return $manter;
        if (!preg_match('/^[A-Za-z0-9]{16,64}$/', $value)) {
            WC_Admin_Settings::add_error(($this->form_fields[$key]['title'] ?? $key) . ': ' . __('invalid format (letters and digits, as shown in Omie Developer).', 'ae-erp-sync-for-omie-and-woocommerce'));
            return $manter;
        }
        $ruins = (array) get_option('aeeso_segredo_ilegivel', []);
        if (in_array($key, $ruins, true)) update_option('aeeso_segredo_ilegivel', array_values(array_diff($ruins, [$key])), false);
        return aeeso_cifrar($value);
    }
    public function validate_textarea_field($key, $value) {
        $value = sanitize_textarea_field(wp_unslash((string) $value));
        $b = self::base((string) $key);
        foreach (preg_split('/\R/', $value) ?: [] as $n => $l) {
            if (trim($l) === '') continue;
            /* translators: %d: line number */
            if ($b === 'transportadoras' && !preg_match('/^\s*[\w:.-]+\s*[=:]\s*\d+\s*$/', $l)) return $this->recusar((string) $key, sprintf(__('line %d is not in the format method-id=code (digits only in the code).', 'ae-erp-sync-for-omie-and-woocommerce'), $n + 1));
            /* translators: %d: line number */
            if ($b === 'entrega_propria' && !preg_match('/^\s*[\w:.-]+\s*$/', $l)) return $this->recusar((string) $key, sprintf(__('line %d: use only the method id (letters, digits, - _ : .).', 'ae-erp-sync-for-omie-and-woocommerce'), $n + 1));
        }
        return implode("\n", array_filter(array_map('trim', preg_split('/\R/', $value) ?: [])));
    }

    public function process_admin_options() {
        $antes = [aeeso_credenciais('teste'), aeeso_credenciais('producao'), aeeso_ambiente()];
        $ok = parent::process_admin_options();
        // Chaves novas (ou troca de ambiente): testa sozinho e já traz as listas da Omie para os campos
        foreach (['teste' => 0, 'producao' => 1] as $amb => $i) {
            $novas = aeeso_credenciais($amb);
            // App Key diferente = outra empresa na Omie: os vínculos daquele ambiente recomeçam do zero
            if ($antes[$i][0] !== '' && $novas[0] !== $antes[$i][0]) {
                aeeso_trocou_aplicativo($amb, $antes[$i][0]);
                /* translators: %s: environment */
                WC_Admin_Settings::add_message(sprintf(__('Omie app changed (%s): product, family and customer links of this environment were reset. Orders sent with the previous app keep their data and are not invoiced or cancelled by the new one.', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_nome_ambiente($amb)));
            }
            if ($novas !== $antes[$i] && $novas[0] !== '' && $novas[1] !== '') aeeso_testar_conexao($amb);
        }
        if ($antes[2] !== aeeso_ambiente() && aeeso_tem_credenciais() && !aeeso_conexao()) aeeso_testar_conexao();
        $this->init_form_fields();
        // Ligou sem o mínimo: avisa o que falta (o envio não sai sem credenciais nem conta corrente)
        if ($this->get_option('ativa') === 'yes') {
            $falta = [];
            if (!aeeso_tem_credenciais()) $falta[] = 'App Key / App Secret';
            if (!aeeso_cfg('conta_corrente')) $falta[] = __('default bank account', 'ae-erp-sync-for-omie-and-woocommerce');
            /* translators: 1: environment, 2: missing fields */
            if ($falta) WC_Admin_Settings::add_error(sprintf(__('Omie is on (%1$s), but missing: %2$s. Orders are not sent until these are filled in.', 'ae-erp-sync-for-omie-and-woocommerce'), aeeso_nome_ambiente(), implode(', ', $falta)));
        }
        return $ok;
    }
}
