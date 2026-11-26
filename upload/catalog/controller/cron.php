<?php
namespace Opencart\Catalog\Controller\Extension\NovaPoshtaPremium;

require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/client.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/crypto.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/cache.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/license.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/ttn.php';

class Cron extends \Opencart\System\Engine\Controller {
	public function pollStatus(): void {
		// Waybills the API could not take while it was down (wherever waybills are
		// open, see Gate). Stops at the first sign it is still down.
		\Opencart\System\Library\NovaPoshta\Ttn::retryQueued($this->db, $this->config, 20);

		// Pro feature: automated status polling. Free users see whatever
		// status was last manually refreshed from the shipments admin page.
		if (!\Opencart\System\Library\NovaPoshta\License::isPro($this->config)) {
			return;
		}
		$key = \Opencart\System\Library\NovaPoshta\Crypto::decrypt((string)$this->config->get('shipping_nova_poshta_api_key'));
		if ($key === '') {
			return;
		}
		$rows = $this->db->query("SELECT shipment_id, int_doc_number, status_code FROM `" . DB_PREFIX . "np_shipment` WHERE int_doc_number IS NOT NULL AND int_doc_number <> '' AND status_code < 9 LIMIT 100")->rows;
		if (!$rows) {
			return;
		}
		$client = new \Opencart\System\Library\NovaPoshta\Client($key, $this->db, 15);
		$byNumber = [];
		foreach ($rows as $r) {
			$byNumber[$r['int_doc_number']] = $r;
		}
		$response = $client->trackStatus(array_keys($byNumber));
		if (empty($response['success']) || !is_array($response['data'] ?? null)) {
			return;
		}
		foreach ($response['data'] as $doc) {
			$num = (string)($doc['Number'] ?? '');
			if (!isset($byNumber[$num])) continue;
			$prev = (int)$byNumber[$num]['status_code'];
			$newCode = (int)($doc['StatusCode'] ?? 0);
			$newText = (string)($doc['Status'] ?? '');
			$shipId  = (int)$byNumber[$num]['shipment_id'];
			$this->db->query("UPDATE `" . DB_PREFIX . "np_shipment` SET status_code = " . $newCode . ", status_text = '" . $this->db->escape($newText) . "', last_polled_at = NOW() WHERE shipment_id = " . $shipId);
			if ($newCode !== $prev) {
				$this->db->query("INSERT INTO `" . DB_PREFIX . "np_shipment_history` SET shipment_id = " . $shipId . ", status_code = " . $newCode . ", status_text = '" . $this->db->escape($newText) . "', changed_at = NOW()");
				$this->queueWebhooks($shipId, 'status.changed', [
					'shipment_id'      => $shipId,
					'int_doc_number'   => $num,
					'previous_status'  => $prev,
					'current_status'   => $newCode,
					'status_text'      => $newText,
				]);
			}
		}
	}

	private function queueWebhooks(int $shipmentId, string $event, array $payload): void {
		$endpoints = $this->db->query("SELECT endpoint_id FROM `" . DB_PREFIX . "np_webhook_endpoint` WHERE status = 1 AND FIND_IN_SET('" . $this->db->escape($event) . "', events)")->rows;
		foreach ($endpoints as $ep) {
			$this->db->query("INSERT INTO `" . DB_PREFIX . "np_webhook_delivery` SET endpoint_id = " . (int)$ep['endpoint_id'] . ", shipment_id = " . $shipmentId . ", event = '" . $this->db->escape($event) . "', payload = '" . $this->db->escape(json_encode($payload)) . "', status = 'queued', next_retry_at = NOW(), created_at = NOW()");
		}
	}

	public function dispatchWebhooks(): void {
		// Pro feature: outbound webhooks on shipment status changes.
		if (!\Opencart\System\Library\NovaPoshta\License::isPro($this->config)) {
			return;
		}
		$rows = $this->db->query("SELECT d.*, e.url, e.secret FROM `" . DB_PREFIX . "np_webhook_delivery` d INNER JOIN `" . DB_PREFIX . "np_webhook_endpoint` e ON e.endpoint_id = d.endpoint_id WHERE d.status = 'queued' AND d.next_retry_at <= NOW() AND d.attempt <= 4 LIMIT 50")->rows;
		foreach ($rows as $r) {
			$body = (string)$r['payload'];
			$signature = hash_hmac('sha256', $body, (string)$r['secret']);
			$ch = curl_init((string)$r['url']);
			curl_setopt_array($ch, [
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_POST           => true,
				CURLOPT_HTTPHEADER     => [
					'Content-Type: application/json',
					'X-NP-Event: ' . (string)$r['event'],
					'X-NP-Signature: sha256=' . $signature,
				],
				CURLOPT_POSTFIELDS     => $body,
				CURLOPT_TIMEOUT        => 10,
			]);
			$respBody = (string)curl_exec($ch);
			$code     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$attempt  = (int)$r['attempt'];
			if ($code >= 200 && $code < 300) {
				$this->db->query("UPDATE `" . DB_PREFIX . "np_webhook_delivery` SET status = 'sent', response_code = " . $code . ", response_body = '" . $this->db->escape(substr($respBody, 0, 4000)) . "' WHERE delivery_id = " . (int)$r['delivery_id']);
			} else {
				$nextAttempt = $attempt + 1;
				$backoffMin = (int)pow(2, $attempt) * 5; // 5, 10, 20, 40 min
				if ($nextAttempt > 4) {
					$this->db->query("UPDATE `" . DB_PREFIX . "np_webhook_delivery` SET status = 'failed', attempt = " . $nextAttempt . ", response_code = " . $code . ", response_body = '" . $this->db->escape(substr($respBody, 0, 4000)) . "' WHERE delivery_id = " . (int)$r['delivery_id']);
				} else {
					$this->db->query("UPDATE `" . DB_PREFIX . "np_webhook_delivery` SET attempt = " . $nextAttempt . ", response_code = " . $code . ", response_body = '" . $this->db->escape(substr($respBody, 0, 4000)) . "', next_retry_at = DATE_ADD(NOW(), INTERVAL " . $backoffMin . " MINUTE) WHERE delivery_id = " . (int)$r['delivery_id']);
				}
			}
		}
	}

	/**
	 * Daily license re-verification. Refreshes status against the CatCode
	 * server. Network failures are absorbed by the GRACE_DAYS window in
	 * License::isPro(), so a transient outage doesn't disable Pro mid-day.
	 */
	public function licenseCheck(): void {
		$key = (string)$this->config->get('shipping_nova_poshta_license_key');
		if ($key === '') {
			return;
		}
		// Not model_setting_setting: its catalog copy has no editSetting().
		\Opencart\System\Library\NovaPoshta\License::verify($this->config, new \Opencart\System\Library\NovaPoshta\SettingStore($this->db));
	}

	public function syncCities(): void {
		$key = \Opencart\System\Library\NovaPoshta\Crypto::decrypt((string)$this->config->get('shipping_nova_poshta_api_key'));
		\Opencart\System\Library\NovaPoshta\Cache::syncCities($this->db, $key);
		// Branch lists of the popular cities and of recent destinations, so the
		// checkout has them when the API is down.
		\Opencart\System\Library\NovaPoshta\Cache::warmWarehouses($this->db, $key, [(string)$this->config->get('shipping_nova_poshta_sender_city_ref')]);
	}

	public function syncCod(): void {
		// Pro feature: COD payout reconciliation (BackwardDeliverySum +
		// MoneyTransferNumber tracking against NP getDocumentList).
		if (!\Opencart\System\Library\NovaPoshta\License::isPro($this->config)) {
			return;
		}
		$key = \Opencart\System\Library\NovaPoshta\Crypto::decrypt((string)$this->config->get('shipping_nova_poshta_api_key'));
		if ($key === '') return;
		$client = new \Opencart\System\Library\NovaPoshta\Client($key, $this->db, 15);
		$dateFrom = date('d.m.Y', strtotime('-90 days'));
		$dateTo   = date('d.m.Y');
		for ($page = 1; $page <= 10; $page++) {
			$resp = $client->getOwnShipments($dateFrom, $dateTo, $page);
			if (empty($resp['success']) || empty($resp['data'])) break;
			foreach ($resp['data'] as $row) {
				$num = (string)($row['IntDocNumber'] ?? '');
				$bds = (float)($row['BackwardDeliverySum'] ?? 0);
				if ($bds <= 0 && !empty($row['AfterpaymentOnGoodsCost'])) $bds = (float)$row['AfterpaymentOnGoodsCost']; // «Контроль оплати»
				$mtn = (string)($row['MoneyTransferNumber'] ?? '');
				if ($num === '') continue;
				$this->db->query("UPDATE `" . DB_PREFIX . "np_shipment` SET cod_amount = " . $bds . ", money_transfer_number = '" . $this->db->escape($mtn) . "' WHERE int_doc_number = '" . $this->db->escape($num) . "'");
			}
			if (count($resp['data']) < 100) break;
		}
	}
}
