=== AE ERP Sync for Omie and WooCommerce ===
Contributors: aepress
Tags: omie, erp, invoice, nfe, brazil
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Syncs WooCommerce with the Omie ERP: orders, customers and products go to Omie; NF-e invoice, order stage and stock come back.

== Description ==

Omie is a Brazilian ERP. This plugin connects a WooCommerce store to it following the integration model recommended by the Omie API. It is built for Brazilian stores; a Brazilian Portuguese translation is available.

This plugin is developed by AEPress. It is not developed, endorsed or supported by Omie or by WooCommerce; Omie and WooCommerce are trademarks of their respective owners. An Omie account is required.

= Guided setup =

* Step-by-step checklist with buttons: create the app in Omie, paste the keys, test the connection, choose accounts and stages, register the webhook, fill in product NCM and switch on. Each step turns green when it is done.
* Test and production environments, each with its own keys and codes. Omie has no separate sandbox: the test environment is a free Omie test app with demo data and invoices without fiscal value.
* After testing the connection, bank accounts, revenue categories, tax scenarios, invoicing stages and stock locations come from Omie as lists: no codes to type.
* Webhook URL with a copy button; the step confirms when Omie's test notice arrives.
* Every field explains what it does and where to find it in Omie.

= Store to Omie (background queue, never during checkout) =

* Customers matched by CPF/CNPJ, without duplicates, with state registration, taxpayer flag, delivery address and a validated phone number (official area codes; an invalid number never blocks the order). Alphanumeric CNPJ is supported.
* City checked against the postal code (IBGE code), so Omie does not reject a city that does not match the state.
* Products identified by a fixed integration code (never the SKU), with NCM, CEST, origin, unit, GTIN, weights, dimensions and product family from the category. Only products that changed are sent again.
* Orders with a bank account per payment method, revenue category, tax scenario, NF-e payment type, real installments (credit card and store-managed payment terms), Pix discount spread over the items, shipping, carrier per shipping method, store's own delivery, local pickup and a separate delivery address.
* Automatic invoicing of paid orders; orders on payment terms go to an approval stage instead.
* Automatic cancellation in Omie when the order is cancelled or refunded in the store.
* Delivery stage in Omie when the order is completed (after the invoice).
* Receivables settled in Omie for what was paid in the store, and the settlement reversed when it is undone in the store.

= Omie to store =

* Product matching: products found in both are linked and you choose which fields come from Omie (NCM, CEST, origin, unit, weights, dimensions, GTIN, description, category, price, name, photos), only where the store is empty or replacing the store data. Linked products can be filled again later.
* Optional: Omie as the owner of stock, tax data, weight/dimensions and GTIN. In linked products these fields become read-only in the store, with the note to change them in Omie, and are updated by the product notice and an hourly check of the products changed in Omie.
* Webhook that answers immediately and processes in the queue: stock, order stage and invoice.
* NF-e on the order for the team and for the customer (My Account), with DANFE (PDF) and XML fetched from Omie on each click through a protected download.
* Available stock = physical − committed − store orders not yet sent to Omie (prevents overselling), by webhook and a check every 6 hours.

= Built not to lose orders =

* Respects the Omie API usage limits: pauses a method when Omie blocks it, waits for the next day when the daily limit is reached and spreads retries over time.
* Hourly sweep: no paid order is left without being sent or invoiced because of a silent failure.
* Product without NCM: the order waits, the team sees which product to fix and the order is sent automatically once the NCM is saved.
* Omie box on the order with the right action for each situation (send, retry, refresh), a column on the orders list and a status screen with connection test (lists bank accounts, categories, tax scenarios, stages and stock locations to copy), orders with errors and a log of the last 400 calls without credentials.

= For developers =

Every step goes through filters and actions (`aeeso_dados_cliente`, `aeeso_dados_produto`, `aeeso_dados_pedido`, `aeeso_item_fiscal`, `aeeso_fiscal_produto`, `aeeso_parcelas_site`, `aeeso_pedido_pago`, `aeeso_tipo_pagamento`, `aeeso_documento`, `aeeso_nf_autorizada`, `aeeso_parcela_paga`, `aeeso_log_registrado`, `aeeso_hosts_arquivos`, `aeeso_reserva_local_conta` and others), so a store can add its own rules without editing the plugin.

== External services ==

This plugin connects to one external service, the Omie API. Nothing else is sent anywhere: there is no tracking or usage data.

**Omie API** (https://app.omie.com.br/api/v1/), the ERP this plugin integrates with. It is only called when the integration is switched on and the store owner has entered their own Omie App Key and App Secret. It sends customer data (name, CPF/CNPJ, e-mail, phone, addresses), product data and order data (items, prices, taxes, shipping, payment method) to create and update records in the store owner's Omie account, and reads back invoices, order stages, receivables and stock. The App Key and App Secret go in each request and are never written to the logs. The NF-e files (DANFE and XML) are downloaded from the address Omie returns (omie.com.br or Amazon S3, *.amazonaws.com) only when someone clicks to download them. Omie privacy policy: https://www.omie.com.br/uploads/politica-de-privacidade-omie-solucao.pdf · Security and privacy: https://www.omie.com.br/seguranca-e-privacidade/ · API documentation: https://developer.omie.com.br/ · The terms of service are the ones in the contract the store signs with Omie.

The plugin also receives notices from Omie (stock, order stage and invoice) at a REST URL protected by its own secret key (webhook).

To avoid Omie refusing a city that does not match the state, the plugin also asks the Omie API (city table, geral/cidades) for the official IBGE code of the customer's city, sending only the city name and state. Results are cached for 30 days.

== Installation ==

1. Install and activate the plugin (WooCommerce is required).
2. Go to WooCommerce → Settings → Integration → Omie and follow the step-by-step checklist at the top of the page.
3. Start in the Test environment with an Omie test app; switch to Production when the tests are fine.

Brazilian fields (number, neighborhood, CPF, CNPJ, state registration, mobile) are read from the meta keys used by the Brazilian Market on WooCommerce plugin (`_billing_number`, `_billing_neighborhood`, `_billing_cpf`, `_billing_cnpj`, `_billing_ie`, `_billing_cellphone`).

== Frequently Asked Questions ==

= Are orders sent to Omie during checkout? =

No. The order goes into a queue and is sent in the background as soon as the payment is confirmed (processing or completed). Customers never wait for Omie.

= What happens if Omie is down or blocks for usage limits? =

The order is marked with a temporary error and sent again automatically with increasing waits, respecting the block time reported by Omie. The hourly sweep catches anything left.

= How is the App Secret stored? =

Encrypted in the database (libsodium, with a key derived from the WordPress security keys, or from `AEESO_KEY` when defined in wp-config.php). The settings page shows only its last 4 characters and it is never written to the log. If the WordPress security keys change, the plugin screens ask you to paste it again. You can also keep the keys out of the database with `AEESO_APP_KEY` and `AEESO_APP_SECRET` (and `AEESO_APP_KEY_TEST` / `AEESO_APP_SECRET_TEST` for the test app) in wp-config.php; they take precedence over the settings.

= I already have my own product tax fields. =

Disable the plugin fields with `add_filter('aeeso_campos_produto', '__return_false')` and provide your data through the `aeeso_fiscal_produto` filter.

= What is deleted when I deactivate or delete the plugin? =

Deactivating never deletes anything; it only stops the scheduled routines. When deleting the plugin in Plugins, the setting "When the plugin is deleted" (Alerts and diagnostics) decides: keep everything (default, so installing again brings it all back), delete only settings, keys and log, or delete everything, including the Omie data saved in orders, products and customers. Orders and invoices in Omie are never touched.

== Screenshots ==

1. Guided setup: each step turns green when it is done, with separate keys and codes for the test and production apps.
2. Overview: orders sent, invoices issued, orders with errors and the integration queue, without opening Omie.
3. Omie column in the order list: invoiced orders with the NF-e number and orders with errors.
4. Omie box inside the order: Omie order number, stage, IBS and CBS, NF-e DANFE and XML, and the return invoice button.
5. Product sync: products only in Omie come in as drafts, products in both are linked without duplicates, products without NCM are flagged.

== Changelog ==

= 1.0.1 =
* Fixed: on stores that keep orders in the posts table (HPOS off), WooCommerce ignored the plugin's order filters. The overview counters counted every order, saving a product's NCM queued every order again, and changing the Omie app marked every order.

= 1.0.0 =
* First public release.

== Upgrade Notice ==

= 1.0.1 =
Fixes the overview counters on stores without HPOS.
