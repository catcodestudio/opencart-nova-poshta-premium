<?php
namespace Opencart\Admin\Controller\Extension\NovaPoshtaPremium;

require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/client.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/crypto.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/license.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/ttn.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/printing.php';
require_once DIR_EXTENSION . 'nova_poshta_premium/system/library/nova_poshta/gate.php';

class Shipment extends \Opencart\System\Engine\Controller {
	private function jsonResponse(array $data): void {
		if (ob_get_level() > 0) { ob_clean(); }
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($data));
	}

	private function apiKey(): string {
		$raw = (string)$this->config->get('shipping_nova_poshta_api_key');
		return $raw === '' ? '' : \Opencart\System\Library\NovaPoshta\Crypto::decrypt($raw);
	}

	public function list(): void {
		$this->load->language('extension/nova_poshta_premium/shipment');
		$this->document->setTitle($this->language->get('heading_title'));

		$ut = $this->session->data['user_token'];

		\Opencart\System\Library\NovaPoshta\Printing::ensureOrderListEvent($this->db);

		// Waybills, this log and printing are Pro (or kept by a shop that used
		// them before). Without them the page explains that and lists only the
		// waybills that already exist, to look at and track.
		$ttnOk = \Opencart\System\Library\NovaPoshta\Gate::ttn($this->db, $this->config);

		// Opening the list retries waybills queued while the API was down (a few
		// at a time, and not at all while the breaker says it still is) — on
		// OpenCart builds without a working cron this is the retry.
		\Opencart\System\Library\NovaPoshta\Guard::bind($this->db);
		if (!\Opencart\System\Library\NovaPoshta\Guard::status()['down'] || \Opencart\System\Library\NovaPoshta\Guard::allow()) {
			\Opencart\System\Library\NovaPoshta\Ttn::retryQueued($this->db, $this->config, 5);
		}

		// --- filters, search and pages ------------------------------------------
		// Request values arrive HTML-escaped by the core; work with the plain text.
		$filterQ      = trim(html_entity_decode((string)($this->request->get['filter_q'] ?? ''), ENT_QUOTES, 'UTF-8'));
		$filterStatus = trim(html_entity_decode((string)($this->request->get['filter_status'] ?? ''), ENT_QUOTES, 'UTF-8'));
		$page         = max(1, (int)($this->request->get['page'] ?? 1));
		$limit        = 25;

		// The status the merchant reads: waybill errors and the retry queue carry
		// details in status_text, so they are grouped under one name for the filter.
		$label = "CASE WHEN s.status_code = " . \Opencart\System\Library\NovaPoshta\Ttn::QUEUED . " THEN 'У черзі на ТТН'"
			. " WHEN s.status_text LIKE 'Помилка ТТН%' THEN 'Помилка ТТН'"
			. " WHEN s.status_text IS NULL OR s.status_text = '' THEN 'Чернетка'"
			. " ELSE s.status_text END";

		// Built once per query: on the OpenCart 4 pdo driver every escape() is a
		// placeholder bound to the NEXT query only and must not repeat inside it.
		$where = function () use ($filterQ, $filterStatus, $label, $ttnOk) {
			$w = array();
			if (!$ttnOk) {
				$w[] = "(s.int_doc_number IS NOT NULL AND s.int_doc_number <> '')";
			}
			if ($filterQ !== '') {
				$or = array();
				foreach (array('s.int_doc_number', 's.return_int_doc_number', "CONCAT_WS(' ', o.firstname, o.lastname)", "CONCAT_WS(' ', o.shipping_firstname, o.shipping_lastname)", 'o.telephone', 's.recipient_phone') as $col) {
					// Wildcards go inside escape().
					$or[] = $col . " LIKE '" . $this->db->escape('%' . addcslashes($filterQ, '%_') . '%') . "'";
				}
				$digits = ltrim($filterQ, '#');
				if ($digits !== '' && ctype_digit($digits)) {
					$or[] = "s.order_id = " . (int)$digits;
				}
				$w[] = '(' . implode(' OR ', $or) . ')';
			}
			if ($filterStatus !== '') {
				$w[] = "(" . $label . ") = '" . $this->db->escape($filterStatus) . "'";
			}
			return $w ? ' WHERE ' . implode(' AND ', $w) : '';
		};
		$from     = " FROM `" . DB_PREFIX . "np_shipment` s LEFT JOIN `" . DB_PREFIX . "order` o ON o.order_id = s.order_id";

		$total = (int)$this->db->query("SELECT COUNT(*) AS cnt" . $from . $where())->row['cnt'];
		$rows  = $this->db->query("SELECT s.*, (" . $label . ") AS status_label, o.firstname, o.lastname, o.telephone, o.shipping_firstname, o.shipping_lastname, o.shipping_city, o.shipping_address_1"
			. $from . $where() . " ORDER BY s.shipment_id DESC LIMIT " . (($page - 1) * $limit) . ", " . $limit)->rows;

		$data['statuses'] = array_column($this->db->query("SELECT DISTINCT (" . $label . ") AS status_label" . $from . ($ttnOk ? '' : " WHERE s.int_doc_number IS NOT NULL AND s.int_doc_number <> ''") . " ORDER BY status_label")->rows, 'status_label');

		$data['shipments'] = array_map(function ($r) use ($ut, $ttnOk) {
			// Recipient = the person who collects the parcel: the order's delivery
			// name (falls back to the buyer) and phone. The branch is shown apart.
			$name = trim((string)($r['shipping_firstname'] ?? '') . ' ' . (string)($r['shipping_lastname'] ?? ''));
			if ($name === '' || $name === '-') {
				$name = trim((string)($r['firstname'] ?? '') . ' ' . (string)($r['lastname'] ?? ''));
			}
			$phone = trim((string)($r['recipient_phone'] ?? '')) ?: trim((string)($r['telephone'] ?? ''));
			// recipient_name holds «city / branch» picked at checkout.
			$dest = trim((string)($r['recipient_name'] ?? ''), " /");
			if ($dest === '') {
				$dest = trim((string)($r['shipping_city'] ?? '') . ', ' . (string)($r['shipping_address_1'] ?? ''), ' ,');
			}
			$code = (int)$r['status_code'];
			$label = (string)$r['status_label'];
			$detail = (string)($r['status_text'] ?? '');
			return [
				'shipment_id'    => $r['shipment_id'],
				'order_id'       => $r['order_id'],
				'order_url'      => $this->url->link('sale/order.info', 'user_token=' . $ut . '&order_id=' . (int)$r['order_id']),
				'int_doc_number' => $r['int_doc_number'] ?? '',
				'tracking_url'   => $r['int_doc_number'] ? ('https://novaposhta.ua/tracking/?cargo_number=' . urlencode((string)$r['int_doc_number'])) : '',
				'recipient'      => $name,
				'phone'          => $phone,
				'destination'    => str_replace(' / ', ', ', $dest),
				'status_code'    => $code,
				'status_label'   => $label,
				// «Помилка ТТН: <why>» / «У черзі на ТТН: <why>» — the badge already says the first part.
				'status_detail'  => $detail !== $label ? trim(preg_replace('/^(Помилка ТТН|У черзі на ТТН)\s*:\s*/u', '', $detail)) : '',
				'status_class'   => $label === 'Помилка ТТН' ? 'bg-danger' : ($code === 9 ? 'bg-success' : ($code > 0 ? 'bg-info' : ($code < 0 ? 'bg-warning text-dark' : 'bg-secondary'))),
				'cod_amount'     => (float)($r['cod_amount'] ?? 0),
				'money_transfer' => (string)($r['money_transfer_number'] ?? ''),
				'return_ttn'     => (string)($r['return_int_doc_number'] ?? ''),
				'created_at'     => $r['created_at'] ?? '',
				'last_polled_at' => $r['last_polled_at'] ?? '',
				'can_return'     => $ttnOk && !empty($r['int_doc_number']) && empty($r['return_int_doc_number']),
				'return_url'     => $this->url->link('extension/nova_poshta_premium/shipment.createReturn', 'user_token=' . $ut . '&shipment_id=' . (int)$r['shipment_id']),
			];
		}, $rows);
		$data['has_actions'] = (bool)array_filter(array_column($data['shipments'], 'can_return'));

		$data['filter_q']      = $filterQ;
		$data['filter_status'] = $filterStatus;
		$data['action']        = $this->url->link('extension/nova_poshta_premium/shipment.list', 'user_token=' . $ut);
		$data['user_token']    = $ut;
		$query = '';
		if ($filterQ !== '') {
			$query .= '&filter_q=' . urlencode($filterQ);
		}
		if ($filterStatus !== '') {
			$query .= '&filter_status=' . urlencode($filterStatus);
		}
		$data['reset_url']  = $data['action'];
		$data['pagination'] = $this->load->controller('common/pagination', [
			'total' => $total,
			'page'  => $page,
			'limit' => $limit,
			'url'   => $this->url->link('extension/nova_poshta_premium/shipment.list', 'user_token=' . $ut . $query . '&page={page}'),
		]);
		$data['results'] = $total ? sprintf($this->language->get('text_results'), ($page - 1) * $limit + 1, min($total, $page * $limit), $total) : '';

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', 'user_token=' . $ut)],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/nova_poshta_premium/shipment.list', 'user_token=' . $ut)],
		];
		$data['back']      = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta', 'user_token=' . $ut);
		$data['sync_url']  = $this->url->link('extension/nova_poshta_premium/shipment.syncCod', 'user_token=' . $ut);
		$data['print_url'] = $this->url->link('extension/nova_poshta_premium/shipment.printDocs', 'user_token=' . $ut);

		// Return TTN and COD reconciliation are Pro. The buttons stay on screen
		// but disabled, so the merchant can see what a licence adds instead of
		// finding out only after clicking.
		$data['is_pro']    = \Opencart\System\Library\NovaPoshta\License::isPro($this->config);
		$data['ttn_ok']    = $ttnOk;
		$data['settings_url'] = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta', 'user_token=' . $ut);

		$data['header']      = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer']      = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/nova_poshta_premium/shipment_list', $data));
	}

	/**
	 * Print menu on the core orders page (event on its view). Uses the same
	 * `form` + `formaction` buttons as the core invoice button, so the checked
	 * rows of #form-order arrive here. A customised template without that button
	 * simply stays as it is.
	 */
	public function orderListInject(string &$route, array &$args, mixed &$output): void {
		if (!is_string($output) || strpos($output, 'id="np-print-menu"') !== false) {
			return;
		}
		$anchor = strpos($output, 'id="button-invoice"');
		$end    = $anchor === false ? false : strpos($output, '</button>', $anchor);
		if ($end === false || !$this->user->hasPermission('access', 'extension/nova_poshta_premium/shipment')) {
			return;
		}
		$this->load->language('extension/nova_poshta_premium/shipment');
		$url = $this->url->link('extension/nova_poshta_premium/shipment.printDocs', 'user_token=' . $this->session->data['user_token'] . '&source=order');

		$items = '';
		if (\Opencart\System\Library\NovaPoshta\Gate::ttn($this->db, $this->config)) {
			foreach (['ttn' => 'button_print_ttn', 'marking' => 'button_print_marking', 'zebra' => 'button_print_zebra', 'invoice' => 'button_print_invoice'] as $doc => $label) {
				$items .= '<li><button type="submit" form="form-order" formaction="' . $url . '" formtarget="_blank" name="doc" value="' . $doc . '" class="dropdown-item">'
					. htmlspecialchars($this->language->get($label), ENT_QUOTES, 'UTF-8') . '</button></li>';
			}
		} else {
			// Printing is Pro: say so in the menu instead of hiding it.
			$settings = $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta', 'user_token=' . $this->session->data['user_token']);
			$items .= '<li><span class="dropdown-item-text small text-muted" style="max-width:260px;white-space:normal">' . htmlspecialchars($this->language->get('error_ttn_pro'), ENT_QUOTES, 'UTF-8') . '</span></li>'
				. '<li><a class="dropdown-item" href="' . $settings . '">' . htmlspecialchars($this->language->get('button_try_pro'), ENT_QUOTES, 'UTF-8') . '</a></li>';
		}
		$title = htmlspecialchars($this->language->get('text_print_menu'), ENT_QUOTES, 'UTF-8');
		$menu  = ' <div class="btn-group" id="np-print-menu"><button type="button" class="btn btn-info dropdown-toggle" data-bs-toggle="dropdown" title="' . $title . '"><i class="fa-solid fa-barcode"></i></button>'
			. '<ul class="dropdown-menu dropdown-menu-end"><li><h6 class="dropdown-header">' . $title . '</h6></li>' . $items . '</ul></div>';

		$output = substr_replace($output, '</button>' . $menu, $end, strlen('</button>'));
	}

	/**
	 * Print the checked rows of the shipments list or of the orders list.
	 * Answers in the tab the button opened: a PDF from Nova Poshta, our delivery
	 * notes, or a short message.
	 */
	public function printDocs(): void {
		$this->load->language('extension/nova_poshta_premium/shipment');
		$lang = $this->language;

		$post   = $this->request->post;
		$source = (string)($post['source'] ?? ($this->request->get['source'] ?? ''));
		$source = $source === 'order' ? 'order' : 'shipment';
		$doc    = (string)($post['doc'] ?? '');
		$ids    = \Opencart\System\Library\NovaPoshta\Printing::ids($post['selected'] ?? []);
		$title  = $lang->get('text_print_title');
		$base   = 'user_token=' . $this->session->data['user_token'];

		if (!\Opencart\System\Library\NovaPoshta\Gate::ttn($this->db, $this->config)) {
			$link = '<p><a href="' . $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta', $base) . '">' . htmlspecialchars($lang->get('button_try_pro'), ENT_QUOTES, 'UTF-8') . '</a></p>';
			$this->response->setOutput(\Opencart\System\Library\NovaPoshta\Printing::notice($title, $lang->get('error_ttn_pro'), $link));
			return;
		}
		if (!$ids || !\Opencart\System\Library\NovaPoshta\Printing::isDoc($doc)) {
			$this->response->setOutput(\Opencart\System\Library\NovaPoshta\Printing::notice($title, $lang->get('error_print_none')));
			return;
		}
		if (count($ids) > \Opencart\System\Library\NovaPoshta\Printing::MAX_ITEMS) {
			$this->response->setOutput(\Opencart\System\Library\NovaPoshta\Printing::notice($title, sprintf($lang->get('error_print_limit'), \Opencart\System\Library\NovaPoshta\Printing::MAX_ITEMS)));
			return;
		}
		if (count($ids) > 1 && !\Opencart\System\Library\NovaPoshta\License::isPro($this->config)) {
			$link = '<p><a href="' . $this->url->link('extension/nova_poshta_premium/shipping/nova_poshta', $base) . '">' . htmlspecialchars($lang->get('button_try_pro'), ENT_QUOTES, 'UTF-8') . '</a></p>';
			$this->response->setOutput(\Opencart\System\Library\NovaPoshta\Printing::notice($title, $lang->get('error_print_pro'), $link));
			return;
		}

		$items = \Opencart\System\Library\NovaPoshta\Printing::collect($this->db, $source, $ids);

		if ($doc === 'invoice') {
			$orderIds = [];
			$ttn      = [];
			foreach ($items as $item) {
				$orderIds[] = $item['order_id'];
				if ($item['number'] !== '') {
					$ttn[$item['order_id']] = $item['number'];
				}
			}
			$currency = $this->currency;
			$money = static function ($value, $code, $rate) use ($currency) {
				return $currency->format((float)$value, (string)$code, (float)$rate);
			};
			$docs = \Opencart\System\Library\NovaPoshta\Printing::invoices($this->db, $this->config, array_values(array_unique($orderIds)));
			$this->response->setOutput($docs ? \Opencart\System\Library\NovaPoshta\Printing::renderInvoices($docs, $lang, $money, $ttn) : \Opencart\System\Library\NovaPoshta\Printing::notice($title, $lang->get('error_print_none')));
			return;
		}

		$printable = [];
		$rest      = [];
		$skipped   = [];
		foreach ($items as $item) {
			if ($item['number'] !== '') {
				$printable[] = $item;
				$rest[]      = $item['id'];
			} else {
				$skipped[] = '#' . $item['order_id'];
			}
		}
		if (!$printable) {
			$this->response->setOutput(\Opencart\System\Library\NovaPoshta\Printing::notice($title, $lang->get('error_print_no_ttn')));
			return;
		}
		if ($skipped) {
			$form = \Opencart\System\Library\NovaPoshta\Printing::repeatForm($this->url->link('extension/nova_poshta_premium/shipment.printDocs', $base), $source, $doc, $rest, sprintf($lang->get('button_print_rest'), count($rest)));
			$this->response->setOutput(\Opencart\System\Library\NovaPoshta\Printing::notice($title, sprintf($lang->get('text_print_skipped'), implode(', ', $skipped)), $form));
			return;
		}

		$key = $this->apiKey();
		if ($key === '') {
			$this->response->setOutput(\Opencart\System\Library\NovaPoshta\Printing::notice($title, $lang->get('error_print_key')));
			return;
		}
		$file = \Opencart\System\Library\NovaPoshta\Printing::fetch(\Opencart\System\Library\NovaPoshta\Printing::url($doc, $printable, $key));
		if (isset($file['error'])) {
			$this->response->setOutput(\Opencart\System\Library\NovaPoshta\Printing::notice($title, $lang->get('error_print_' . $file['error'])));
			return;
		}
		if (ob_get_level() > 0) { ob_clean(); }
		$this->response->addHeader('Content-Type: application/pdf');
		$this->response->addHeader('Content-Disposition: inline; filename="' . \Opencart\System\Library\NovaPoshta\Printing::filename($doc) . '"');
		$this->response->setOutput($file['pdf']);
	}

	public function createReturn(): void {
		$json = [];
		// Pro feature: programmatic Return TTN creation via NP API.
		// Free users can still issue returns by hand from the NP cabinet.
		if (!\Opencart\System\Library\NovaPoshta\License::isPro($this->config)) {
			$json['error'] = 'Return TTN is a Pro feature. Activate a license to use it.';
			$this->jsonResponse($json);
			return;
		}
		$shipmentId = (int)($this->request->get['shipment_id'] ?? 0);
		$row = $this->db->query("SELECT int_doc_number FROM `" . DB_PREFIX . "np_shipment` WHERE shipment_id = " . $shipmentId)->row;
		if (!$row || empty($row['int_doc_number'])) {
			$json['error'] = 'Shipment has no TTN to return';
		} else {
			$key = $this->apiKey();
			$senderWh = (string)$this->config->get('shipping_nova_poshta_sender_warehouse_ref');
			if ($key === '' || $senderWh === '') {
				$json['error'] = 'API key or sender warehouse not configured';
			} else {
				$client = new \Opencart\System\Library\NovaPoshta\Client($key, $this->db);
				$check = $client->checkReturnPossible((string)$row['int_doc_number']);
				if (empty($check['success'])) {
					$json['error'] = 'Return not possible: ' . (is_array(isset($check['errors']) ? $check['errors'] : null) ? implode('; ', $check['errors']) : 'unknown');
					$this->jsonResponse($json);
					return;
				}
				$resp = $client->createReturn((string)$row['int_doc_number'], $senderWh);
				if (!empty($resp['success']) && !empty($resp['data'][0]['Number'])) {
					$ttn = (string)$resp['data'][0]['Number'];
					$ref = (string)($resp['data'][0]['Ref'] ?? '');
					$this->db->query("UPDATE `" . DB_PREFIX . "np_shipment` SET return_int_doc_number = '" . $this->db->escape($ttn) . "', return_int_doc_ref = '" . $this->db->escape($ref) . "' WHERE shipment_id = " . $shipmentId);
					$json['success'] = 'Return TTN created: ' . $ttn;
				} else {
					$json['error'] = 'Return failed: ' . (is_array($resp['errors'] ?? null) ? implode('; ', $resp['errors']) : 'unknown');
				}
			}
		}
		$this->jsonResponse($json);
	}

	public function syncCod(): void {
		$json = [];
		// Pro feature: manual COD reconciliation trigger from admin UI.
		if (!\Opencart\System\Library\NovaPoshta\License::isPro($this->config)) {
			$json['error'] = 'COD sync is a Pro feature. Activate a license to use it.';
			$this->jsonResponse($json);
			return;
		}
		$key = $this->apiKey();
		if ($key === '') {
			$json['error'] = 'API key not configured';
		} else {
			$client = new \Opencart\System\Library\NovaPoshta\Client($key, $this->db, 15);
			$updated = 0;
			$dateFrom = date('d.m.Y', strtotime('-90 days'));
			$dateTo   = date('d.m.Y');
			for ($page = 1; $page <= 10; $page++) {
				$resp = $client->getOwnShipments($dateFrom, $dateTo, $page);
				if (empty($resp['success']) || empty($resp['data'])) break;
				foreach ($resp['data'] as $row) {
					$num   = (string)($row['IntDocNumber'] ?? '');
					$bds   = (float)($row['BackwardDeliverySum'] ?? 0);
					if ($bds <= 0 && !empty($row['AfterpaymentOnGoodsCost'])) $bds = (float)$row['AfterpaymentOnGoodsCost']; // «Контроль оплати»
					$mtn   = (string)($row['MoneyTransferNumber'] ?? '');
					if ($num === '') continue;
					$this->db->query("UPDATE `" . DB_PREFIX . "np_shipment` SET cod_amount = " . $bds . ", money_transfer_number = '" . $this->db->escape($mtn) . "' WHERE int_doc_number = '" . $this->db->escape($num) . "'");
					$updated++;
				}
				if (count($resp['data']) < 100) break;
			}
			$json['success'] = 'Synced ' . $updated . ' shipments (range ' . $dateFrom . '–' . $dateTo . ')';
		}
		$this->jsonResponse($json);
	}
}
