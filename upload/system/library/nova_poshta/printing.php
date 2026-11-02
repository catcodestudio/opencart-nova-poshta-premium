<?php
namespace Opencart\System\Library\NovaPoshta;

/**
 * Print forms: Nova Poshta waybills and markings, and our own delivery note.
 *
 * Waybills and markings are PDF files built by Nova Poshta. The print address
 * carries the API key, so the file is fetched here and handed to the browser:
 * the key never reaches a page, a link or the browser history.
 *
 * Addresses are the ones from developers.novaposhta.ua, «Друковані форми»
 * (checked 31.10.2026).
 */
final class Printing {
	const HOST       = 'https://my.novaposhta.ua';
	const MAX_ITEMS  = 100;
	const TIMEOUT    = 45;
	const EVENT_CODE = 'nova_poshta_premium_order_list_print';

	/** The event appeared in an update, and an update does not run install(). */
	public static function ensureOrderListEvent($db) {
		try {
			$found = $db->query("SELECT event_id FROM `" . DB_PREFIX . "event` WHERE `code` = '" . self::EVENT_CODE . "'");
			if ($found->num_rows) {
				return;
			}
			$db->query("INSERT INTO `" . DB_PREFIX . "event` SET
				`code` = '" . self::EVENT_CODE . "',
				`description` = 'Nova Poshta Premium: print menu on the orders list',
				`trigger` = 'admin/view/sale/order/after',
				`action` = 'extension/nova_poshta_premium/shipment.orderListInject',
				`status` = 1,
				`sort_order` = 10");
		} catch (\Exception $e) {
			// The print menu on the orders list is not worth a broken page.
		}
	}

	public static function isDoc($doc) {
		return in_array($doc, array('ttn', 'marking', 'zebra', 'invoice'), true);
	}

	/** Checked rows as unique positive ids, in the order they came. */
	public static function ids($selected) {
		$ids = array();
		foreach ((array)$selected as $id) {
			$id = (int)$id;
			if ($id > 0 && !in_array($id, $ids, true)) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * One item per checked row: row id, order id and the waybill, when there is one.
	 * $source is `order` for the orders list and `shipment` for the shipments
	 * list. An order with several shipments gives its latest waybill.
	 */
	public static function collect($db, $source, array $ids) {
		if (!$ids) {
			return array();
		}
		$column = $source === 'order' ? 'order_id' : 'shipment_id';
		$rows = $db->query("SELECT shipment_id, order_id, int_doc_number, int_doc_ref FROM `" . DB_PREFIX . "np_shipment`"
			. " WHERE " . $column . " IN (" . implode(',', $ids) . ") ORDER BY shipment_id ASC")->rows;

		$byId = array();
		foreach ($rows as $row) {
			$item = array(
				'id'       => (int)$row[$column],
				'order_id' => (int)$row['order_id'],
				'number'   => self::cleanNumber($row['int_doc_number']),
				'ref'      => self::cleanRef($row['int_doc_ref']),
			);
			$id = (int)$row[$column];
			if (!isset($byId[$id]) || $item['number'] !== '') {
				$byId[$id] = $item;
			}
		}

		$items = array();
		foreach ($ids as $id) {
			if (isset($byId[$id])) {
				$items[] = $byId[$id];
			} elseif ($source === 'order') {
				$items[] = array('id' => $id, 'order_id' => $id, 'number' => '', 'ref' => '');
			}
		}
		return $items;
	}

	private static function cleanNumber($number) {
		$number = trim((string)$number);
		return preg_match('/^[0-9]{10,20}$/', $number) ? $number : '';
	}

	private static function cleanRef($ref) {
		$ref = trim((string)$ref);
		return preg_match('/^[0-9a-fA-F-]{36}$/', $ref) ? $ref : '';
	}

	/**
	 * Print address of a waybill or marking batch. Every item must have a number.
	 *
	 * The documentation gives a different form per case: a PDF of several
	 * waybills repeats `orders[]`, a batch of markings is a comma list plus
	 * `limit` / `page`. By default a request returns up to 100 markings, and a
	 * parcel of several seats has a marking per seat, so `limit` is raised.
	 */
	public static function url($doc, array $items, $apiKey) {
		$numbers = array();
		$values  = array();
		foreach ($items as $item) {
			$numbers[] = $item['number'];
			$values[]  = $item['ref'] !== '' ? $item['ref'] : $item['number'];
		}
		$key   = rawurlencode($apiKey);
		$one   = count($numbers) === 1;
		$limit = max(100, count($numbers) * 10);

		if ($doc === 'ttn') {
			$orders = '';
			foreach ($values as $value) {
				$orders .= 'orders[]/' . $value . '/';
			}
			return self::HOST . '/orders/printDocument/' . $orders . 'type/pdf/apiKey/' . $key;
		}
		if ($doc === 'marking') {
			return $one
				? self::HOST . '/orders/printMarking85x85/orders[]/' . $values[0] . '/type/pdf8/apiKey/' . $key
				: self::HOST . '/orders/printMarking85x85/orders/' . implode(',', $numbers) . '/type/pdf8/apiKey/' . $key . '/limit/' . $limit . '/page/1';
		}
		return $one
			? self::HOST . '/orders/printMarking100x100/orders[]/' . $values[0] . '/type/pdf/apiKey/' . $key . '/zebra'
			: self::HOST . '/orders/printMarking100x100/orders/' . implode(',', $numbers) . '/type/pdf/zebra/zebra/apiKey/' . $key . '/limit/' . $limit . '/page/1';
	}

	/**
	 * Returns array('pdf' => bytes) or array('error' => 'denied'|'network'|'format').
	 * Redirects stay off: a refused request goes to the cabinet login page.
	 */
	public static function fetch($url) {
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, self::TIMEOUT);
		curl_setopt($ch, CURLOPT_USERAGENT, 'OpenCart Nova Poshta Premium');
		$body = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if (PHP_VERSION_ID < 80000) {
			curl_close($ch);
		}

		if ($body === false || $code === 0 || $code >= 500) {
			return array('error' => 'network');
		}
		if ($code >= 300) {
			return array('error' => 'denied');
		}
		if (strpos(substr($body, 0, 1024), '%PDF') === false) {
			return array('error' => 'format');
		}
		return array('pdf' => $body);
	}

	public static function filename($doc) {
		return 'nova-poshta-' . $doc . '-' . date('Ymd-His') . '.pdf';
	}

	// --- our delivery note -----------------------------------------------------

	/** Delivery notes of the given orders, in the given order. */
	public static function invoices($db, $config, array $orderIds) {
		$docs    = array();
		$sellers = array();
		foreach ($orderIds as $orderId) {
			$orderId = (int)$orderId;
			$order = $db->query("SELECT * FROM `" . DB_PREFIX . "order` WHERE order_id = " . $orderId)->row;
			if (!$order) {
				continue;
			}
			$storeId = (int)$order['store_id'];
			if (!isset($sellers[$storeId])) {
				$sellers[$storeId] = self::seller($db, $config, $storeId);
			}
			$products = $db->query("SELECT * FROM `" . DB_PREFIX . "order_product` WHERE order_id = " . $orderId . " ORDER BY order_product_id ASC")->rows;
			foreach ($products as $i => $product) {
				$options = $db->query("SELECT name, value FROM `" . DB_PREFIX . "order_option` WHERE order_id = " . $orderId . " AND order_product_id = " . (int)$product['order_product_id'])->rows;
				$products[$i]['options'] = $options;
			}
			$docs[] = array(
				'order'    => $order,
				'seller'   => $sellers[$storeId],
				'products' => $products,
				'totals'   => $db->query("SELECT title, value FROM `" . DB_PREFIX . "order_total` WHERE order_id = " . $orderId . " ORDER BY sort_order ASC")->rows,
			);
		}
		return $docs;
	}

	/** Each store of a multi-store shop signs its own notes. */
	private static function seller($db, $config, $storeId) {
		$seller = array(
			'owner'     => (string)$config->get('config_owner'),
			'name'      => (string)$config->get('config_name'),
			'address'   => (string)$config->get('config_address'),
			'telephone' => (string)$config->get('config_telephone'),
		);
		if ($storeId > 0) {
			$rows = $db->query("SELECT `key`, `value` FROM `" . DB_PREFIX . "setting` WHERE store_id = " . (int)$storeId
				. " AND `key` IN ('config_owner', 'config_name', 'config_address', 'config_telephone')")->rows;
			foreach ($rows as $row) {
				$field = substr($row['key'], 7);
				if ((string)$row['value'] !== '') {
					$seller[$field] = (string)$row['value'];
				}
			}
		}
		return $seller;
	}

	/**
	 * @param array    $docs     from invoices()
	 * @param object   $language the admin language table, for the `inv_*` labels
	 * @param callable $money    function ($value, $currencyCode, $currencyValue)
	 * @param array    $ttnByOrder order id => waybill number
	 */
	public static function renderInvoices(array $docs, $language, $money, array $ttnByOrder) {
		$html = '<div class="np-bar"><button type="button" onclick="window.print()">' . self::esc($language->get('inv_print')) . '</button></div>';
		foreach ($docs as $doc) {
			$html .= self::renderInvoice($doc, $language, $money, $ttnByOrder);
		}
		$html .= '<script>window.addEventListener("load", function () { window.print(); });</script>';
		return self::page($language->get('button_print_invoice'), $html);
	}

	private static function renderInvoice(array $doc, $language, $money, array $ttnByOrder) {
		$order  = $doc['order'];
		$code   = $order['currency_code'];
		$rate   = $order['currency_value'];
		$seller = $doc['seller'];

		$recipient = trim($order['shipping_firstname'] . ' ' . $order['shipping_lastname']);
		if ($recipient === '') {
			$recipient = trim($order['firstname'] . ' ' . $order['lastname']);
		}
		$address = array();
		foreach (array($order['shipping_city'], $order['shipping_address_1'], $order['shipping_address_2']) as $part) {
			if (trim((string)$part) !== '') {
				$address[] = trim((string)$part);
			}
		}

		$html  = '<section class="np-doc">';
		$html .= '<h1>' . self::esc(sprintf($language->get('inv_title'), (int)$order['order_id'], date('d.m.Y', strtotime($order['date_added'])))) . '</h1>';
		$html .= '<table class="np-parties"><tr>';
		$html .= '<td><b>' . self::esc($language->get('inv_seller')) . '</b><br>' . self::esc($seller['owner'] !== '' ? $seller['owner'] : $seller['name']);
		$html .= $seller['address'] !== '' ? '<br>' . nl2br(self::esc($seller['address'])) : '';
		$html .= $seller['telephone'] !== '' ? '<br>' . self::esc($seller['telephone']) : '';
		$html .= '</td>';
		$html .= '<td><b>' . self::esc($language->get('inv_buyer')) . '</b><br>' . self::esc($recipient);
		$html .= $order['telephone'] !== '' ? '<br>' . self::esc($order['telephone']) : '';
		$html .= $address ? '<br>' . self::esc(implode(', ', $address)) : '';
		if (!empty($ttnByOrder[(int)$order['order_id']])) {
			$html .= '<br>' . self::esc($language->get('inv_ttn')) . ': ' . self::esc($ttnByOrder[(int)$order['order_id']]);
		}
		$html .= '</td></tr></table>';

		$html .= '<table class="np-lines"><thead><tr>';
		$html .= '<th>' . self::esc($language->get('inv_col_no')) . '</th>';
		$html .= '<th class="np-w">' . self::esc($language->get('inv_col_name')) . '</th>';
		$html .= '<th>' . self::esc($language->get('inv_col_model')) . '</th>';
		$html .= '<th class="np-n">' . self::esc($language->get('inv_col_qty')) . '</th>';
		$html .= '<th class="np-n">' . self::esc($language->get('inv_col_price')) . '</th>';
		$html .= '<th class="np-n">' . self::esc($language->get('inv_col_sum')) . '</th>';
		$html .= '</tr></thead><tbody>';
		$line = 0;
		foreach ($doc['products'] as $product) {
			$line++;
			$name = self::esc($product['name']);
			foreach ($product['options'] as $option) {
				$name .= '<br><small>' . self::esc($option['name']) . ': ' . self::esc($option['value']) . '</small>';
			}
			$html .= '<tr><td>' . $line . '</td><td>' . $name . '</td><td>' . self::esc($product['model']) . '</td>';
			$html .= '<td class="np-n">' . (int)$product['quantity'] . '</td>';
			$html .= '<td class="np-n">' . self::esc(call_user_func($money, $product['price'], $code, $rate)) . '</td>';
			$html .= '<td class="np-n">' . self::esc(call_user_func($money, $product['total'], $code, $rate)) . '</td></tr>';
		}
		$html .= '</tbody><tfoot>';
		foreach ($doc['totals'] as $total) {
			$html .= '<tr><td colspan="5" class="np-n">' . self::esc($total['title']) . '</td>';
			$html .= '<td class="np-n">' . self::esc(call_user_func($money, $total['value'], $code, $rate)) . '</td></tr>';
		}
		$html .= '</tfoot></table>';

		$html .= '<table class="np-signs"><tr>';
		$html .= '<td>' . self::esc($language->get('inv_sign_seller')) . '</td><td>' . self::esc($language->get('inv_sign_buyer')) . '</td>';
		$html .= '</tr></table></section>';
		return $html;
	}

	// --- plain pages -----------------------------------------------------------

	/** A short message in the tab the print button opened. */
	public static function notice($title, $text, $extraHtml = '') {
		$html  = '<div class="np-note"><h1>' . self::esc($title) . '</h1><p>' . self::esc($text) . '</p>' . $extraHtml . '</div>';
		return self::page($title, $html);
	}

	/** Button that repeats the request for the rows that can be printed. */
	public static function repeatForm($action, $source, $doc, array $ids, $label) {
		$html = '<form method="post" action="' . self::esc($action) . '">';
		$html .= '<input type="hidden" name="source" value="' . self::esc($source) . '">';
		$html .= '<input type="hidden" name="doc" value="' . self::esc($doc) . '">';
		foreach ($ids as $id) {
			$html .= '<input type="hidden" name="selected[]" value="' . (int)$id . '">';
		}
		return $html . '<button type="submit">' . self::esc($label) . '</button></form>';
	}

	private static function page($title, $body) {
		return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . self::esc($title) . '</title><style>'
			. 'body{margin:0;background:#fff;color:#111;font:14px/1.4 Arial,Helvetica,sans-serif}'
			. '.np-bar{padding:12px 16px;text-align:right}'
			. 'button{padding:10px 18px;border:0;border-radius:4px;background:#da291c;color:#fff;font-size:16px;cursor:pointer}'
			. '.np-note{max-width:560px;margin:48px auto;padding:0 16px}.np-note h1{font-size:20px}'
			. '.np-doc{max-width:800px;margin:0 auto 32px;padding:0 16px;page-break-after:always}.np-doc:last-of-type{page-break-after:auto}'
			. '.np-doc h1{font-size:18px;margin:16px 0;text-align:center}'
			. 'table{width:100%;border-collapse:collapse}.np-parties{margin-bottom:16px}.np-parties td{width:50%;vertical-align:top;padding:4px 8px 4px 0}'
			. '.np-lines th,.np-lines td{border:1px solid #444;padding:4px 6px;text-align:left;vertical-align:top}'
			. '.np-lines .np-n{text-align:right;white-space:nowrap}.np-w{width:50%}.np-lines td small{color:#444}'
			. '.np-signs{margin-top:40px}.np-signs td{width:50%;padding:0 8px 24px 0}.np-signs td:after{content:"";display:block;margin-top:32px;border-top:1px solid #444}'
			. '@media print{.np-bar{display:none}.np-doc{max-width:none;padding:0;margin:0}}'
			. '</style></head><body>' . $body . '</body></html>';
	}

	private static function esc($value) {
		return htmlspecialchars(html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
	}
}
