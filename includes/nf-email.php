<?php
/**
 * E-mail "Nota fiscal do pedido" (WooCommerce → Configurações → E-mails): sai quando a NF-e é autorizada, com o DANFE (PDF)
 * e o XML anexados. É um e-mail nativo do WooCommerce: liga/desliga, assunto, título e visual da loja.
 * Se a Omie também envia a nota por e-mail (configuração "E-mail da nota"), desligue um dos dois para o cliente não receber em dobro.
 */
defined('ABSPATH') || exit;

add_filter('woocommerce_email_classes', function ($emails) {
    if (!class_exists('AEESO_Email_NF')) {
        class AEESO_Email_NF extends WC_Email {
            /** @var string[] arquivos temporários desta mensagem */
            private $arquivos = [];

            public function __construct() {
                $this->id = 'aeeso_nota_fiscal';
                $this->customer_email = true;
                $this->title = __('Invoice (NF-e) of the order', 'ae-erp-sync-for-omie-and-woocommerce');
                $this->description = __('Sent to the customer when the NF-e of the order is authorized in Omie, with the DANFE (PDF) and the XML attached.', 'ae-erp-sync-for-omie-and-woocommerce');
                $this->placeholders = ['{order_number}' => '', '{order_date}' => '', '{nf_number}' => ''];
                parent::__construct();
                add_action('aeeso_nf_autorizada', [$this, 'disparar'], 30);
            }
            public function get_default_subject() { return __('Invoice for your order #{order_number}', 'ae-erp-sync-for-omie-and-woocommerce'); }
            public function get_default_heading() { return __('Your invoice is ready', 'ae-erp-sync-for-omie-and-woocommerce'); }

            public function disparar(WC_Order $o): void {
                if (!$this->is_enabled() || $o->get_meta('_aeeso_nf_email') === $o->get_meta('_aeeso_nf_chave')) return;
                $this->setup_locale();
                $this->object = $o;
                $this->recipient = $o->get_billing_email();
                $this->placeholders['{order_number}'] = $o->get_order_number();
                $this->placeholders['{order_date}'] = wc_format_datetime($o->get_date_created());
                $this->placeholders['{nf_number}'] = (string) $o->get_meta('_aeeso_nf_numero');
                if ($this->get_recipient()) {
                    $this->arquivos = $this->baixar_documentos($o);
                    if ($this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->arquivos)) {
                        $o->update_meta_data('_aeeso_nf_email', (string) $o->get_meta('_aeeso_nf_chave'));
                        $o->save_meta_data();
                        /* translators: %s: e-mail */
                        $o->add_order_note(sprintf(__('Invoice e-mail sent to %s with DANFE and XML attached.', 'ae-erp-sync-for-omie-and-woocommerce'), $this->get_recipient()));
                    }
                    if ($this->arquivos) {
                        $pasta = dirname($this->arquivos[0]);
                        foreach ($this->arquivos as $f) wp_delete_file($f);
                        @rmdir($pasta); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- pasta temporária vazia desta mensagem
                    }
                    $this->arquivos = [];
                }
                $this->restore_locale();
            }
            /** DANFE e XML da Omie em arquivos temporários (apagados logo depois do envio). */
            private function baixar_documentos(WC_Order $o): array {
                $urls = aeeso_nf_urls($o, true);
                $base = aeeso_pasta_privada();
                if ($base === '') return [];
                $dir = $base . '/nf-' . wp_generate_password(20, false);
                if (!wp_mkdir_p($dir)) return [];
                $arq = [];
                foreach (['pdf' => 'pdf', 'xml' => 'xml'] as $k => $ext) {
                    if (empty($urls[$k])) continue;
                    $r = aeeso_baixar($urls[$k]);
                    if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200 || !($c = wp_remote_retrieve_body($r))) continue;
                    $f = $dir . '/NF-' . sanitize_file_name((string) $o->get_meta('_aeeso_nf_numero')) . '.' . $ext;
                    if (file_put_contents($f, $c)) $arq[] = $f; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- arquivo temporário do anexo
                }
                return $arq;
            }
            public function get_content_html() {
                $o = $this->object;
                ob_start();
                do_action('woocommerce_email_header', $this->get_heading(), $this); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- gancho do próprio WooCommerce (cabeçalho padrão dos e-mails)
                /* translators: 1: invoice number, 2: order number */
                echo '<p>' . esc_html(sprintf(__('The invoice (NF-e %1$s) of your order #%2$s was issued. The DANFE (PDF) and the XML are attached to this e-mail.', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_meta('_aeeso_nf_numero'), $o->get_order_number())) . '</p>';
                echo '<p>' . esc_html__('You can also download them anytime in your account, in the order details.', 'ae-erp-sync-for-omie-and-woocommerce') . '</p>';
                /* translators: %s: NF-e access key */
                echo '<p style="font-size:12px;color:#777">' . esc_html(sprintf(__('Access key: %s', 'ae-erp-sync-for-omie-and-woocommerce'), trim(chunk_split((string) $o->get_meta('_aeeso_nf_chave'), 4, ' ')))) . '</p>';
                if ($this->get_additional_content()) echo wp_kses_post(wpautop(wptexturize($this->get_additional_content())));
                do_action('woocommerce_email_footer', $this); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- gancho do próprio WooCommerce (rodapé padrão dos e-mails)
                return (string) ob_get_clean();
            }
            public function get_content_plain() {
                $o = $this->object;
                /* translators: 1: invoice number, 2: order number */
                return sprintf(__('The invoice (NF-e %1$s) of your order #%2$s was issued. The DANFE (PDF) and the XML are attached to this e-mail.', 'ae-erp-sync-for-omie-and-woocommerce'), $o->get_meta('_aeeso_nf_numero'), $o->get_order_number()) . "\n\n"
                    /* translators: %s: NF-e access key */
                    . sprintf(__('Access key: %s', 'ae-erp-sync-for-omie-and-woocommerce'), (string) $o->get_meta('_aeeso_nf_chave'));
            }
        }
    }
    $emails['AEESO_Email_NF'] = new AEESO_Email_NF();
    return $emails;
});
/**
 * Pasta privada do plugin em uploads (wp-content/uploads/ae-erp-sync-for-omie-and-woocommerce), sem acesso direto:
 * .htaccess (Apache), web.config (IIS) e index.php. Guarda só os anexos da NF-e durante o envio do e-mail. '' se não deu.
 */
function aeeso_pasta_privada(): string {
    $up = wp_upload_dir(null, false);
    if (!empty($up['error'])) return '';
    $dir = trailingslashit($up['basedir']) . 'ae-erp-sync-for-omie-and-woocommerce';
    if (!wp_mkdir_p($dir)) return '';
    $protecao = [
        '.htaccess' => "Require all denied\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n",
        'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
        'index.php' => "<?php\n// Silence is golden.\n",
    ];
    foreach ($protecao as $nome => $conteudo) {
        if (!file_exists($dir . '/' . $nome)) file_put_contents($dir . '/' . $nome, $conteudo); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- proteção da pasta privada em uploads
    }
    return $dir;
}
// O e-mail precisa existir quando a NF chega pela fila (fora de uma tela que já carregou os e-mails)
add_action('aeeso_nf_autorizada', function () { WC()->mailer(); }, 1);
