<?php
namespace Opencart\Admin\Controller\Extension\NovaPoshtaPremium\Shipping;

require_once dirname(__DIR__, 3) . '/system/library/cc_keep.php';

require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/client.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/crypto.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/cache.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/license.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/guard.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/ttn.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/printing.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/gate.php';

class NovaPoshta extends \Opencart\System\Engine\Controller {
	public function __construct(\Opencart\System\Engine\Registry $registry) {
		parent::__construct($registry);

		// Any request to this screen may change the settings, and the core wipes them on uninstall.
		if (strpos((string)($this->request->get['route'] ?? ''), 'extension/nova_poshta_premium/shipping/nova_poshta') === 0) {
			\CcSettingsKeep::mirrorAfter($this->db, 'shipping_nova_poshta');
		}
	}

	private function jsonResponse(array $data): void {
		// Suppress PHP notices/deprecations from leaking into the JSON body
		// (e.g. core ecb.php curl_close deprecation under PHP 8.5+).
		if (ob_get_level() > 0) {
			ob_clean();
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($data));
	}

	private function apiKey(): string {
		$raw = (string)$this->config->get('shipping_nova_poshta_api_key');
		return $raw === '' ? '' : \Opencart\System\Library\NovaPoshta\Crypto::decrypt($raw);
	}

	/** What the settings page shows of a saved key: the first 4 and the last 2 characters. */
	private function keyMask(string $plain): string {
		$plain = trim($plain);
		if ($plain === '') return '';
		if (strlen($plain) < 10) return '••••••';
		return substr($plain, 0, 4) . '•••' . substr($plain, -2);
	}

	public function install(): void {
		\CcSettingsKeep::restoreAfter($this->db, 'shipping_nova_poshta');

		$prefix = DB_PREFIX;

		$this->db->query("CREATE TABLE IF NOT EXISTS `{$prefix}np_shipment` (
			`shipment_id` int NOT NULL AUTO_INCREMENT,
			`order_id` int NOT NULL,
			`int_doc_number` varchar(32) DEFAULT NULL,
			`int_doc_ref` varchar(64) DEFAULT NULL,
			`return_int_doc_number` varchar(32) DEFAULT NULL,
			`return_int_doc_ref` varchar(64) DEFAULT NULL,
			`sender_city_ref` varchar(64) DEFAULT NULL,
			`sender_warehouse_ref` varchar(64) DEFAULT NULL,
			`recipient_city_ref` varchar(64) DEFAULT NULL,
			`recipient_warehouse_ref` varchar(64) DEFAULT NULL,
			`recipient_phone` varchar(32) DEFAULT NULL,
			`recipient_name` varchar(255) DEFAULT NULL,
			`service_type` varchar(32) DEFAULT NULL,
			`weight` decimal(10,3) DEFAULT NULL,
			`declared_cost` decimal(15,2) DEFAULT NULL,
			`cod_amount` decimal(15,2) DEFAULT NULL,
			`status_code` int DEFAULT '0',
			`status_text` varchar(255) DEFAULT NULL,
			`money_transfer_number` varchar(64) DEFAULT NULL,
			`created_at` datetime DEFAULT NULL,
			`last_polled_at` datetime DEFAULT NULL,
			PRIMARY KEY (`shipment_id`),
			KEY `order_id` (`order_id`),
			KEY `int_doc_number` (`int_doc_number`),
			KEY `status_code` (`status_code`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `{$prefix}np_shipment_history` (
			`history_id` int NOT NULL AUTO_INCREMENT,
			`shipment_id` int NOT NULL,
			`status_code` int DEFAULT '0',
			`status_text` varchar(255) DEFAULT NULL,
			`changed_at` datetime DEFAULT NULL,
			PRIMARY KEY (`history_id`),
			KEY `shipment_id` (`shipment_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `{$prefix}np_webhook_endpoint` (
			`endpoint_id` int NOT NULL AUTO_INCREMENT,
			`url` varchar(512) NOT NULL,
			`secret` varchar(128) DEFAULT NULL,
			`events` varchar(255) DEFAULT 'status.changed',
			`status` tinyint(1) DEFAULT '1',
			PRIMARY KEY (`endpoint_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `{$prefix}np_webhook_delivery` (
			`delivery_id` int NOT NULL AUTO_INCREMENT,
			`endpoint_id` int NOT NULL,
			`shipment_id` int DEFAULT NULL,
			`event` varchar(64) DEFAULT NULL,
			`payload` longtext,
			`response_code` int DEFAULT NULL,
			`response_body` text,
			`attempt` int DEFAULT '1',
			`status` enum('queued','sent','failed') DEFAULT 'queued',
			`next_retry_at` datetime DEFAULT NULL,
			`created_at` datetime DEFAULT NULL,
			PRIMARY KEY (`delivery_id`),
			KEY `endpoint_id` (`endpoint_id`),
			KEY `status_next` (`status`,`next_retry_at`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `{$prefix}np_cities` (
			`ref` char(36) NOT NULL,
			`description` varchar(255) DEFAULT NULL,
			`area_description` varchar(255) DEFAULT NULL,
			`updated_at` datetime DEFAULT NULL,
			PRIMARY KEY (`ref`),
			KEY `description` (`description`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `{$prefix}np_warehouses` (
			`ref` char(36) NOT NULL,
			`city_ref` char(36) NOT NULL,
			`number` varchar(16) DEFAULT NULL,
			`description` varchar(512) DEFAULT NULL,
			`type_ref` char(36) DEFAULT NULL,
			`updated_at` datetime DEFAULT NULL,
			PRIMARY KEY (`ref`),
			KEY `city_ref` (`city_ref`),
			KEY `updated_at` (`updated_at`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

		// Circuit-breaker state shared by all requests (see system/library/nova_poshta/guard.php).
		\Opencart\System\Library\NovaPoshta\Guard::createTable($this->db);

		// Last tariff the API quoted per route and weight — the price shown when it is down.
		$this->db->query("CREATE TABLE IF NOT EXISTS `{$prefix}np_rate_cache` (
			`sender_city_ref` varchar(64) NOT NULL,
			`recipient_city_ref` varchar(64) NOT NULL,
			`weight_kg` int NOT NULL,
			`cost` decimal(15,2) NOT NULL,
			`updated_at` datetime NOT NULL,
			PRIMARY KEY (`sender_city_ref`, `recipient_city_ref`, `weight_kg`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

		$this->db->query("CREATE TABLE IF NOT EXISTS `{$prefix}np_api_log` (
			`log_id` int NOT NULL AUTO_INCREMENT,
			`method` varchar(128) DEFAULT NULL,
			`request` longtext,
			`response` longtext,
			`success` tinyint(1) DEFAULT '0',
			`created_at` datetime DEFAULT NULL,
			PRIMARY KEY (`log_id`),
			KEY `created_at` (`created_at`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

		$this->load->model('setting/event');
		foreach (['nova_poshta_premium_order_added', 'nova_poshta_premium_order_added_slash', 'nova_poshta_premium_order_edited', 'nova_poshta_premium_order_edited_slash', 'nova_poshta_premium_order_history_added', 'nova_poshta_premium_order_history_added_slash', 'nova_poshta_premium_footer_inject', \Opencart\System\Library\NovaPoshta\Printing::EVENT_CODE] as $code) {
			$this->model_setting_event->deleteEventByCode($code);
		}
		// OpenCart 4 fires model events as `model/<route>/<before|after>` — the
		// `catalog/` prefix is stripped by catalog/controller/startup/event.php.
		// The method separator differs by minor version, and a trigger that
		// doesn't match fires nothing (no error): OC 4.1.x uses a DOT
		// (`order.addOrder`) while OC 4.0.2.x uses a SLASH (`order/addOrder`).
		// Register both so the capture works on either branch.
		$this->model_setting_event->addEvent([
			'code'        => 'nova_poshta_premium_order_added',
			'description' => 'Nova Poshta Premium — capture cart shipping selection on order create (OC 4.1.x dot separator)',
			'trigger'     => 'catalog/model/checkout/order*addOrder/after',
			'action'      => 'extension/nova_poshta_premium/events.orderAdded',
			'status'      => 1,
			'sort_order'  => 10,
		]);
		$this->model_setting_event->addEvent([
			'code'        => 'nova_poshta_premium_order_added_slash',
			'description' => 'Nova Poshta Premium — capture cart shipping selection on order create (OC 4.0.2.x slash separator)',
			'trigger'     => 'catalog/model/checkout/order/addOrder/after',
			'action'      => 'extension/nova_poshta_premium/events.orderAdded',
			'status'      => 1,
			'sort_order'  => 10,
		]);
		// OC 4 rewrites the order from the session on every confirm refresh
		// (editOrder), so the NP address/oblast is stamped after that as well.
		$this->model_setting_event->addEvent([
			'code'        => 'nova_poshta_premium_order_edited',
			'description' => 'Nova Poshta Premium — stamp the NP address and oblast after the order is rewritten (OC 4.1.x dot separator)',
			'trigger'     => 'catalog/model/checkout/order*editOrder/after',
			'action'      => 'extension/nova_poshta_premium/events.orderEdited',
			'status'      => 1,
			'sort_order'  => 10,
		]);
		$this->model_setting_event->addEvent([
			'code'        => 'nova_poshta_premium_order_edited_slash',
			'description' => 'Nova Poshta Premium — stamp the NP address and oblast after the order is rewritten (OC 4.0.2.x slash separator)',
			'trigger'     => 'catalog/model/checkout/order/editOrder/after',
			'action'      => 'extension/nova_poshta_premium/events.orderEdited',
			'status'      => 1,
			'sort_order'  => 10,
		]);
		$this->model_setting_event->addEvent([
			'code'        => 'nova_poshta_premium_order_history_added',
			'description' => 'Nova Poshta Premium — auto-create TTN on order status reaching the configured trigger (OC 4.1.x dot separator)',
			'trigger'     => 'catalog/model/checkout/order*addHistory/after',
			'action'      => 'extension/nova_poshta_premium/events.orderHistoryAdded',
			'status'      => 1,
			'sort_order'  => 10,
		]);
		$this->model_setting_event->addEvent([
			'code'        => 'nova_poshta_premium_order_history_added_slash',
			'description' => 'Nova Poshta Premium — auto-create TTN on order status reaching the configured trigger (OC 4.0.2.x slash separator)',
			'trigger'     => 'catalog/model/checkout/order/addHistory/after',
			'action'      => 'extension/nova_poshta_premium/events.orderHistoryAdded',
			'status'      => 1,
			'sort_order'  => 10,
		]);
		$this->model_setting_event->addEvent([
			'code'        => 'nova_poshta_premium_footer_inject',
			'description' => 'Nova Poshta Premium — inject checkout picker on storefront footer render',
			'trigger'     => 'catalog/view/common/footer/after',
			'action'      => 'extension/nova_poshta_premium/events.footerInject',
			'status'      => 1,
			'sort_order'  => 10,
		]);

		\Opencart\System\Library\NovaPoshta\Printing::ensureOrderListEvent($this->db);

		$this->load->model('setting/cron');
		// Best-effort cleanup of any prior install
		try { $this->model_setting_cron->deleteCronByCode('nova_poshta_premium_poll'); } catch (\Throwable $e) {}
		try { $this->model_setting_cron->deleteCronByCode('nova_poshta_premium_webhook'); } catch (\Throwable $e) {}
		try { $this->model_setting_cron->deleteCronByCode('nova_poshta_premium_license'); } catch (\Throwable $e) {}

		// OC 4.1.0.3 signature: addCron(code, description, cycle, action, status)
		$this->model_setting_cron->addCron('nova_poshta_premium_poll', 'Nova Poshta Premium — poll shipment status', 'hour', 'extension/nova_poshta_premium/cron.pollStatus', true);
		$this->model_setting_cron->addCron('nova_poshta_premium_webhook', 'Nova Poshta Premium — dispatch queued outbound webhooks', 'hour', 'extension/nova_poshta_premium/cron.dispatchWebhooks', true);
		$this->model_setting_cron->addCron('nova_poshta_premium_license', 'Nova Poshta Premium — daily license check', 'day', 'extension/nova_poshta_premium/cron.licenseCheck', true);
		try { $this->model_setting_cron->deleteCronByCode('nova_poshta_premium_sync_cities'); } catch (\Throwable $e) {}
		$this->model_setting_cron->addCron('nova_poshta_premium_sync_cities', 'Nova Poshta Premium — weekly full city sync', 'week', 'extension/nova_poshta_premium/cron.syncCities', true);
		try { $this->model_setting_cron->deleteCronByCode('nova_poshta_premium_sync_cod'); } catch (\Throwable $e) {}
		$this->model_setting_cron->addCron('nova_poshta_premium_sync_cod', 'Nova Poshta Premium — daily COD payout sync', 'day', 'extension/nova_poshta_premium/cron.syncCod', true);

		// Idempotent schema upgrade: add return columns on existing installs.
		try {
			$this->db->query("ALTER TABLE `{$prefix}np_shipment` ADD COLUMN `return_int_doc_number` varchar(32) DEFAULT NULL AFTER `int_doc_ref`");
		} catch (\Throwable $e) {}
		try {
			$this->db->query("ALTER TABLE `{$prefix}np_shipment` ADD COLUMN `return_int_doc_ref` varchar(64) DEFAULT NULL AFTER `return_int_doc_number`");
		} catch (\Throwable $e) {}

		// Grant access+modify on our admin routes to the current user group.
		$this->load->model('user/user_group');
		foreach (['extension/nova_poshta_premium/shipping/nova_poshta', 'extension/nova_poshta_premium/shipment'] as $route) {
			try {
				$this->model_user_user_group->addPermission((int)$this->user->getGroupId(), 'access', $route);
				$this->model_user_user_group->addPermission((int)$this->user->getGroupId(), 'modify', $route);
			} catch (\Throwable $e) {}
		}
	}

	public function uninstall(): void {
		$this->load->model('setting/event');
		foreach (['nova_poshta_premium_order_added', 'nova_poshta_premium_order_added_slash', 'nova_poshta_premium_order_edited', 'nova_poshta_premium_order_edited_slash', 'nova_poshta_premium_order_history_added', 'nova_poshta_premium_order_history_added_slash', 'nova_poshta_premium_footer_inject', \Opencart\System\Library\NovaPoshta\Printing::EVENT_CODE] as $code) {
			try { $this->model_setting_event->deleteEventByCode($code); } catch (\Throwable $e) {}
		}
		$this->load->model('setting/cron');
		foreach (['nova_poshta_premium_poll', 'nova_poshta_premium_webhook', 'nova_poshta_premium_license', 'nova_poshta_premium_sync_cities', 'nova_poshta_premium_sync_cod'] as $code) {
			try { $this->model_setting_cron->deleteCronByCode($code); } catch (\Throwable $e) {}
		}
		// Tables intentionally preserved on uninstall to avoid losing shipment history.
	}

	public function setup(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$json = [];
		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			try {
				$this->install();
				$json['success'] = $this->language->get('text_setup_ok');
			} catch (\Throwable $e) {
				$json['error'] = 'Setup failed: ' . $e->getMessage();
			}
		}
		$this->jsonResponse($json);
	}

	public function index(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');

		$this->document->setTitle($this->language->get('heading_title'));

		$ut = $this->session->data['user_token'];

		\Opencart\System\Library\NovaPoshta\Printing::ensureOrderListEvent($this->db);

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', 'user_token=' . $ut)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', 'user_token=' . $ut . '&type=shipping')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta', 'user_token=' . $ut)],
		];

		$data['save']           = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.save', 'user_token=' . $ut);
		$data['url_cities_page'] = str_replace('&amp;', '&', $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.citiesPage', 'user_token=' . $ut));
		$data['np_cities_sparse'] = $this->apiKey() !== '' && !\Opencart\System\Library\NovaPoshta\Cache::citiesComplete($this->db);
		$data['test']           = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.test', 'user_token=' . $ut);
		$data['search_cities']  = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.searchCities', 'user_token=' . $ut);
		$data['get_warehouses'] = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.getWarehouses', 'user_token=' . $ut);
		$data['quote_preview']  = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.quotePreview', 'user_token=' . $ut);
		$data['setup_url']      = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.setup', 'user_token=' . $ut);
		$data['shipments_url']  = $this->url->link('extension/nova_poshta_premium/shipment.list', 'user_token=' . $ut);
		$data['url_license_check']= $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.licenseCheck', 'user_token=' . $ut);
		$data['url_counterparties'] = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.loadCounterparties', 'user_token=' . $ut);
		$data['url_contacts']       = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.loadContactPersons', 'user_token=' . $ut);
		$data['back']           = $this->url->link('marketplace/extension', 'user_token=' . $ut . '&type=shipping');

		// The saved key never goes back to the browser: only its mask.
		$data['np_api_key_mask']                           = $this->keyMask($this->apiKey());
		$data['shipping_nova_poshta_default_cost']         = $this->config->get('shipping_nova_poshta_default_cost');
		$data['shipping_nova_poshta_live_rate']            = (int)$this->config->get('shipping_nova_poshta_live_rate');
		$data['shipping_nova_poshta_accent_color']         = (string)($this->config->get('shipping_nova_poshta_accent_color') ?: '#da291c');
		$radiusCfg = $this->config->get('shipping_nova_poshta_radius');
		$data['shipping_nova_poshta_radius']               = ($radiusCfg === null || $radiusCfg === '') ? 14 : (int)$radiusCfg;
		$data['shipping_nova_poshta_theme']                = (string)($this->config->get('shipping_nova_poshta_theme') ?: 'auto');
		$data['shipping_nova_poshta_status']               = $this->config->get('shipping_nova_poshta_status');
		$data['shipping_nova_poshta_sort_order']           = $this->config->get('shipping_nova_poshta_sort_order');
		$data['shipping_nova_poshta_tax_class_id']         = (int)$this->config->get('shipping_nova_poshta_tax_class_id');
		$data['shipping_nova_poshta_geo_zone_id']          = (int)$this->config->get('shipping_nova_poshta_geo_zone_id');
		$data['shipping_nova_poshta_sender_city_ref']      = (string)$this->config->get('shipping_nova_poshta_sender_city_ref');
		$data['shipping_nova_poshta_sender_city_name']     = (string)$this->config->get('shipping_nova_poshta_sender_city_name');
		$data['shipping_nova_poshta_sender_warehouse_ref'] = (string)$this->config->get('shipping_nova_poshta_sender_warehouse_ref');
		$data['shipping_nova_poshta_sender_warehouse_name']= (string)$this->config->get('shipping_nova_poshta_sender_warehouse_name');
		$data['shipping_nova_poshta_sender_counterparty_ref']  = (string)$this->config->get('shipping_nova_poshta_sender_counterparty_ref');
		$data['shipping_nova_poshta_sender_counterparty_name'] = (string)$this->config->get('shipping_nova_poshta_sender_counterparty_name');
		$data['shipping_nova_poshta_sender_contact_ref']       = (string)$this->config->get('shipping_nova_poshta_sender_contact_ref');
		$data['shipping_nova_poshta_sender_contact_name']      = (string)$this->config->get('shipping_nova_poshta_sender_contact_name');
		$data['shipping_nova_poshta_sender_phone']             = (string)$this->config->get('shipping_nova_poshta_sender_phone');
		$data['shipping_nova_poshta_auto_ttn_status_id']   = (int)$this->config->get('shipping_nova_poshta_auto_ttn_status_id');
		// The saved licence key never goes back to the browser: the field stays empty,
		// its placeholder is the mask, an empty «Activate» re-checks the saved key.
		$data['shipping_nova_poshta_license_status']       = \Opencart\System\Library\NovaPoshta\License::describe($this->config);
		$data['shipping_nova_poshta_license_is_pro']       = \Opencart\System\Library\NovaPoshta\License::isPro($this->config);

		$license = '\Opencart\System\Library\NovaPoshta\License';

		$data['is_pro']          = $license::isPro($this->config);
		// Waybills, the shipments log and printing: Pro, or kept by a shop that
		// used them before (worked out once, on the first run — see Gate).
		$data['ttn_ok']          = \Opencart\System\Library\NovaPoshta\Gate::ttn($this->db, $this->config);
		$data['ttn_legacy']      = $data['ttn_ok'] && !$data['is_pro'];
		if ($data['ttn_legacy']) {
			$data['text_license_help'] = $this->language->get('text_license_help_legacy');
			$data['text_notice_pro']   = $this->language->get('text_notice_pro_legacy');
		}
		// Without Pro the waybill fields are disabled and show nothing stored.
		if (!$data['ttn_ok']) {
			foreach ($this->proKeys() as $proKey) {
				$data[$proKey] = $proKey === 'shipping_nova_poshta_auto_ttn_status_id' ? 0 : '';
			}
		}
		$data['has_license']     = $license::hasKey($this->config);
		$data['trial_available'] = $license::trialAvailable($this->config);
		$data['trial_active']    = $license::trialActive($this->config);
		$data['trial_over']      = $license::trialOver($this->config);
		$data['trial_days_left'] = $license::trialDaysLeft($this->config);
		$data['license_expires'] = $license::expiresAt($this->config);
		$data['license_verdict'] = (string)$this->config->get('shipping_nova_poshta_license_status');
		// A stored key is otherwise invisible on the page (it lives in the modal), so
		// a rejection read like «no key, yet the server refused it». Name the key.
		$storedKey = trim((string)$this->config->get('shipping_nova_poshta_license_key'));
		$data['license_key_masked'] = $storedKey === '' ? '' : (strlen($storedKey) > 9 ? substr($storedKey, 0, 4) . '…' . substr($storedKey, -4) : $storedKey);
		$data['url_license_trial']      = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.licenseTrial', 'user_token=' . $this->session->data['user_token']);
		$data['url_license_deactivate'] = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.licenseDeactivate', 'user_token=' . $this->session->data['user_token']);
		$data['url_dismiss_notice']  = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta.dismissNotice', 'user_token=' . $this->session->data['user_token']);
		$data['buy_url']         = $this->ccModuleUrl('opencart-nova-poshta-premium');

		// Nova Poshta API outage: say so plainly and say what the shop does meanwhile.
		\Opencart\System\Library\NovaPoshta\Guard::bind($this->db);
		$guard = \Opencart\System\Library\NovaPoshta\Guard::status();
		$data['np_api_down'] = $guard['down'] ? sprintf(
			$this->language->get('text_api_down'),
			date('d.m H:i', $guard['since'] ?: time()),
			$guard['last_error'],
			date('H:i', max($guard['retry_at'], time()))
		) : '';
		// The waybill needs the recipient's phone. OpenCart 4.0.2+ can hide the
		// field from the checkout (Settings → Option); say so instead of letting
		// every waybill fail on an empty phone.
		$data['np_phone_hint'] = '';
		if ($data['ttn_ok'] && $this->config->has('config_telephone_display') && (!$this->config->get('config_telephone_display') || !$this->config->get('config_telephone_required'))) {
			$data['np_phone_hint'] = sprintf($this->language->get('text_phone_hint'), $this->url->link('setting/setting', 'user_token=' . $this->session->data['user_token']));
		}
		$queued = \Opencart\System\Library\NovaPoshta\Ttn::queuedCount($this->db);
		$data['np_ttn_queued'] = ($queued > 0 && $data['ttn_ok']) ? sprintf($this->language->get('text_ttn_queued'), $queued) : '';

		// The single nudge: shown once the module is actually carrying orders
		// (switched on and an API key saved), never on a bare install, and
		// never again once closed.
		$data['show_notice'] = !$data['is_pro']
			&& (string)$this->config->get('shipping_nova_poshta_notice_dismissed') !== '1'
			&& (string)$this->config->get('shipping_nova_poshta_status') === '1'
			&& trim((string)$this->config->get('shipping_nova_poshta_api_key')) !== '';

		$this->load->model('localisation/tax_class');
		$data['tax_classes'] = $this->model_localisation_tax_class->getTaxClasses();

		$this->load->model('localisation/geo_zone');
		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$this->load->model('localisation/order_status');
		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		$data['header']      = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer']      = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/nova_poshta_premium/shipping/nova_poshta', $data));
	}

	/** Settings used only to create waybills (Pro, or kept by a shop that used waybills before). */
	private function proKeys(): array {
		return ['shipping_nova_poshta_sender_counterparty_ref', 'shipping_nova_poshta_sender_counterparty_name', 'shipping_nova_poshta_sender_contact_ref', 'shipping_nova_poshta_sender_contact_name', 'shipping_nova_poshta_sender_phone', 'shipping_nova_poshta_auto_ttn_status_id'];
	}

	public function save(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
		}

		if (!$json) {
			$post = $this->request->post;
			// Work the waybill flag out from what the shop had BEFORE this save, so
			// a first save of a fresh install never counts as earlier waybill use.
			\Opencart\System\Library\NovaPoshta\Gate::legacy($this->db, $this->config);
			// Encrypt API key at rest if user is changing it (non-empty incoming
			// → store encrypted). An empty / missing api_key field means "don't
			// touch what's already saved" — important because OC's editSetting()
			// is replace-all and would wipe the stored key otherwise.
			$this->load->model('setting/setting');
			$current = $this->model_setting_setting->getSetting('shipping_nova_poshta');
			if (!is_array($current)) { $current = []; }

			// Worked out by the module itself, never taken from a form.
			unset($post[\Opencart\System\Library\NovaPoshta\Gate::KEY]);

			// The form never holds the saved key: an empty field keeps it, a new
			// value replaces it, the «remove» checkbox clears it.
			$newKey   = trim((string)($post['shipping_nova_poshta_api_key'] ?? ''));
			$clearKey = !empty($post['shipping_nova_poshta_api_key_clear']);
			unset($post['shipping_nova_poshta_api_key_clear']);
			if ($newKey !== '') {
				$post['shipping_nova_poshta_api_key'] = \Opencart\System\Library\NovaPoshta\Crypto::encrypt($newKey);
				$maskAfter = $this->keyMask($newKey);
			} elseif ($clearKey) {
				$post['shipping_nova_poshta_api_key'] = '';
				$maskAfter = '';
			} else {
				unset($post['shipping_nova_poshta_api_key']);
				$maskAfter = $this->keyMask($this->apiKey());
			}

			// The licence state is written by the licence calls only, never by this form.
			foreach (array_keys($post) as $postKey) {
				if (strpos($postKey, 'shipping_nova_poshta_license_') === 0 || $postKey === 'shipping_nova_poshta_trial_started') {
					unset($post[$postKey]);
				}
			}
			// Without Pro the waybill fields are disabled: a save (or a forged POST)
			// keeps what is stored.
			if (!\Opencart\System\Library\NovaPoshta\Gate::ttn($this->db, $this->config)) {
				foreach ($this->proKeys() as $proKey) {
					unset($post[$proKey]);
				}
			}

			// Merge so unposted keys (api_key, license_*, sender_*, etc.) keep
			// their current value instead of being wiped by replace-all.
			$merged = array_merge($current, $post);
			$this->model_setting_setting->editSetting('shipping_nova_poshta', $merged);
			$json['success'] = $this->language->get('text_success');
			$json['np_api_key_mask'] = $maskAfter;
		}

		$this->jsonResponse($json);
	}

	/** One page of the city directory for the loader on the settings page. */
	public function citiesPage(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$out = ['ok' => false];
		if ($this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$page = max(1, (int)($this->request->post['page'] ?? 1));
			$out = \Opencart\System\Library\NovaPoshta\Cache::syncCitiesPage($this->db, $this->apiKey(), $page);
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($out));
	}

	public function test(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$key = trim((string)($this->request->post['shipping_nova_poshta_api_key'] ?? ''));
			if ($key === '') {
				$key = $this->apiKey();
			}
			if ($key === '') {
				$json['error'] = $this->language->get('error_api_key_empty');
			} else {
				// The merchant's manual probe: asks the API even while the breaker
				// is open, and a success closes it.
				$client   = (new \Opencart\System\Library\NovaPoshta\Client($key, $this->db))->bypassGuard();
				$response = $client->testConnection();
				if (!empty($response['success'])) {
					$count = is_array($response['data']) ? count($response['data']) : 0;
					$json['success'] = sprintf($this->language->get('text_test_ok'), $count);
				} else {
					$json['error'] = $this->language->get('text_test_fail') . ' ' . (is_array($response['errors']) ? implode('; ', $response['errors']) : '');
				}
			}
		}

		$this->jsonResponse($json);
	}

	public function searchCities(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$json = ['cities' => []];

		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$query = trim((string)($this->request->post['q'] ?? $this->request->get['q'] ?? ''));
			if ($query === '') {
				$json['error'] = $this->language->get('error_query_empty');
			} else {
				$json = ['cities' => \Opencart\System\Library\NovaPoshta\Cache::searchCities($this->db, $query, $this->apiKey())];
			}
		}
		$this->jsonResponse($json);
	}

	public function getWarehouses(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$json = ['warehouses' => []];

		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$cityRef = trim((string)($this->request->post['city_ref'] ?? $this->request->get['city_ref'] ?? ''));
			if ($cityRef === '') {
				$json['error'] = $this->language->get('error_city_empty');
			} else {
				$json = ['warehouses' => \Opencart\System\Library\NovaPoshta\Cache::getWarehouses($this->db, $cityRef, $this->apiKey())];
			}
		}
		$this->jsonResponse($json);
	}

	public function quotePreview(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$key       = $this->apiKey();
			$senderRef = (string)$this->config->get('shipping_nova_poshta_sender_city_ref');
			$kyivRef   = '8d5a980d-391c-11dd-90d9-001a92567626';

			if ($key === '') {
				$json['error'] = $this->language->get('error_api_key_empty');
			} elseif ($senderRef === '') {
				$json['error'] = $this->language->get('error_sender_city_empty');
			} else {
				$client   = new \Opencart\System\Library\NovaPoshta\Client($key, $this->db);
				$response = $client->call('InternetDocument', 'getDocumentPrice', [
					'CitySender'    => $senderRef,
					'CityRecipient' => $kyivRef,
					'Weight'        => '1',
					'ServiceType'   => 'WarehouseWarehouse',
					'Cost'          => '500',
					'CargoType'     => 'Cargo',
					'SeatsAmount'   => '1',
				]);
				if (!empty($response['success']) && !empty($response['data'][0]['Cost'])) {
					$json['success'] = sprintf($this->language->get('text_quote_ok'), (float)$response['data'][0]['Cost']);
				} else {
					$json['error'] = $this->language->get('text_quote_fail') . ' ' . (is_array($response['errors'] ?? null) ? implode('; ', $response['errors']) : '');
				}
			}
		}

		$this->jsonResponse($json);
	}

	public function loadCounterparties(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$json = ['counterparties' => []];
		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$key = $this->apiKey();
			if ($key === '') {
				$json['error'] = $this->language->get('error_api_key_empty');
			} else {
				$client = new \Opencart\System\Library\NovaPoshta\Client($key, $this->db);
				$resp = $client->getSenderCounterparties();
				if (!empty($resp['success']) && is_array($resp['data'] ?? null)) {
					foreach ($resp['data'] as $row) {
						$json['counterparties'][] = [
							'ref'  => (string)($row['Ref'] ?? ''),
							'name' => (string)($row['Description'] ?? ''),
							'type' => (string)($row['CounterpartyType'] ?? ''),
						];
					}
				} else {
					$json['error'] = (is_array($resp['errors'] ?? null) ? implode('; ', $resp['errors']) : 'Unknown error');
				}
			}
		}
		$this->jsonResponse($json);
	}

	public function loadContactPersons(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$json = ['contacts' => []];
		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$key = $this->apiKey();
			$cpRef = (string)($this->request->post['counterparty_ref'] ?? '');
			if ($key === '' || $cpRef === '') {
				$json['error'] = $this->language->get('error_api_key_empty');
			} else {
				$client = new \Opencart\System\Library\NovaPoshta\Client($key, $this->db);
				$resp = $client->getContactPersons($cpRef);
				if (!empty($resp['success']) && is_array($resp['data'] ?? null)) {
					foreach ($resp['data'] as $row) {
						$json['contacts'][] = [
							'ref'   => (string)($row['Ref'] ?? ''),
							'name'  => (string)($row['Description'] ?? ''),
							'phone' => (string)($row['Phones'] ?? ''),
						];
					}
				} else {
					$json['error'] = (is_array($resp['errors'] ?? null) ? implode('; ', $resp['errors']) : 'Unknown error');
				}
			}
		}
		$this->jsonResponse($json);
	}

	/**
	 * Activate or re-verify the license key against the CatCode server.
	 * Called from the settings page when the merchant clicks
	 * "Activate / Re-check License".
	 */
	public function licenseCheck(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$json = [];
		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$key = trim((string)($this->request->post['shipping_nova_poshta_license_key'] ?? ''));
			if ($key === '') {
				$key = trim((string)$this->config->get('shipping_nova_poshta_license_key'));
			}
			if ($key === '') {
				$json['error'] = $this->language->get('error_license_empty');
			} else {
				$this->load->model('setting/setting');
				$storedKey = (string)$this->config->get('shipping_nova_poshta_license_key');
				// If the user submitted the same key we already have, treat as
				// re-verify (no extra activation slot). Otherwise this is a
				// fresh activate (may consume a slot).
				$result = ($storedKey !== '' && $storedKey === $key)
					? \Opencart\System\Library\NovaPoshta\License::verify($this->config, $this->model_setting_setting)
					: \Opencart\System\Library\NovaPoshta\License::activate($this->config, $this->model_setting_setting, $key);

				if (!empty($result['ok'])) {
					$tpl = $this->language->get('text_license_ok');
					// The product name comes from WordPress, which stores it
					// HTML-encoded (`3.x &#038; 4.x`). The UI sets it as plain
					// text, so decode or the entity shows up verbatim.
					$name = html_entity_decode((string)($result['product_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
					$json['success'] = sprintf($tpl, $name);
				} else {
					$err = (string)($result['error'] ?? 'unknown');
					// Map server error codes to localized messages where we have them.
					$key_for_msg = 'text_license_err_' . $err;
					$msg = $this->language->get($key_for_msg);
					if ($msg === $key_for_msg) {
						$msg = $this->language->get('text_license_bad') . ' (' . $err . ')';
					}
					$json['error'] = $msg;
				}
			}
		}
		$this->jsonResponse($json);
	}

	/**
	 * "Try 7 days free": mint a real trial licence for this shop and activate
	 * it. Nothing here runs on its own — the merchant has to type an e-mail and
	 * click, which is the whole point of the redesign.
	 */
	public function licenseTrial(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
			$this->jsonResponse($json);
			return;
		}

		$this->load->model('setting/setting');

		$result = \Opencart\System\Library\NovaPoshta\License::startTrial(
			$this->config,
			$this->model_setting_setting,
			(string)($this->request->post['email'] ?? '')
		);

		if (!empty($result['ok'])) {
			$json['success']    = $this->language->get('text_trial_started');
			$json['key']        = (string)($result['key'] ?? '');
			$json['expires_at'] = (string)($result['expires_at'] ?? '');
		} else {
			$code = (string)($result['error'] ?? 'unknown');
			$msgKey = 'text_license_err_' . $code;
			$msg    = $this->language->get($msgKey);
			if ($msg === $msgKey) {
				$msg = trim((string)($result['message'] ?? '')) ?: $this->language->get('text_license_bad') . ' (' . $code . ')';
			}
			$json['error'] = $msg;
		}

		$this->jsonResponse($json);
	}

	/** Close the Pro nudge for good. */
	public function dismissNotice(): void {
		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = 'forbidden';
			$this->jsonResponse($json);
			return;
		}

		$this->load->model('setting/setting');
		$current = $this->model_setting_setting->getSetting('shipping_nova_poshta');
		if (!is_array($current)) { $current = []; }
		$current['shipping_nova_poshta_notice_dismissed'] = '1';
		$this->model_setting_setting->editSetting('shipping_nova_poshta', $current);

		$json['success'] = '1';
		$this->jsonResponse($json);
	}

	/**
	 * Release the activation slot on the server AND clear local cache.
	 * Called when the merchant clicks "Deactivate License" — useful when
	 * moving a key to a different domain.
	 */
	public function licenseDeactivate(): void {
		$this->load->language('extension/nova_poshta_premium/shipping/nova_poshta');
		$json = [];
		if (!$this->user->hasPermission('modify', 'extension/nova_poshta_premium/shipping/nova_poshta')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$this->load->model('setting/setting');
			\Opencart\System\Library\NovaPoshta\License::deactivate($this->config, $this->model_setting_setting);
			$json['success'] = $this->language->get('text_license_deactivated');
		}
		$this->jsonResponse($json);
	}

	/** Module page on catcode.com.ua in the admin's language (uk / ru / everything else → en). Template: _factory/buylink/oc-module-url.php. */
	private function ccModuleUrl($slug) {
		$code = (string)$this->config->get('config_language_admin');
		if ($code === '') {
			$code = (string)$this->config->get('config_admin_language');
		}
		$lang = strtolower(substr($code, 0, 2));
		$prefix = ($lang === 'uk' || $lang === 'ua') ? '' : ($lang === 'ru' ? 'ru/' : 'en/');
		return 'https://catcode.com.ua/' . $prefix . 'modules/' . $slug . '/';
	}
}
