<?php
namespace Opencart\System\Library\NovaPoshta;

require_once __DIR__ . '/license.php';

/**
 * Who may create and print waybills.
 *
 * Waybills (automatic on an order status and from a status change in the
 * order), the shipments log and printing are part of Pro.
 *
 * A shop that had already created waybills with the module, or had automatic
 * waybills switched on, keeps them without a licence: the flag
 * `shipping_nova_poshta_ttn_legacy` is worked out once, on the first run of
 * this version, from what the shop had before (waybills or queued waybills in
 * np_shipment, a trigger status in the settings) and is never recomputed.
 * A fresh install gets 0 on its first settings page, before anything exists.
 */
final class Gate {
	public const KEY  = 'shipping_nova_poshta_ttn_legacy';
	private const CODE = 'shipping_nova_poshta';
	// Own settings group: uninstalling the shipping extension (the OpenCart 4
	// update path) deletes the `shipping_nova_poshta` group, the flag must stay.
	private const STORE = 'shipping_nova_poshta_gate';

	/** Waybills, the shipments log and printing are open. */
	public static function ttn($db, $config): bool {
		// The flag first: it must reflect the shop before this version, also on
		// a shop that is on Pro (or a trial) at that moment.
		$legacy = self::legacy($db, $config);
		return $legacy || License::isPro($config);
	}

	/** The shop used waybills before they became Pro. */
	public static function legacy($db, $config): bool {
		$value = (string)$config->get(self::KEY);
		if ($value === '') {
			$value = self::stored($db);
			if ($value === '') {
				$value = self::detect($db) ? '1' : '0';
				self::write($db, $value);
			}
			$config->set(self::KEY, $value);
		}
		return $value === '1';
	}

	private static function stored($db): string {
		try {
			$row = $db->query("SELECT `value` FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `key` = '" . self::KEY . "' LIMIT 1")->row;
			return isset($row['value']) ? (string)$row['value'] : '';
		} catch (\Throwable $e) {
			return '';
		}
	}

	private static function detect($db): bool {
		try {
			if ($db->query("SHOW TABLES LIKE '" . DB_PREFIX . "np_shipment'")->num_rows) {
				$row = $db->query("SELECT COUNT(*) AS cnt FROM `" . DB_PREFIX . "np_shipment` WHERE (int_doc_number IS NOT NULL AND int_doc_number <> '') OR status_code = -1")->row;
				if ((int)($row['cnt'] ?? 0) > 0) {
					return true;
				}
			}
			$row = $db->query("SELECT `value` FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `key` = '" . self::CODE . "_auto_ttn_status_id' LIMIT 1")->row;
			return (int)($row['value'] ?? 0) > 0;
		} catch (\Throwable $e) {
			return false;
		}
	}

	private static function write($db, string $value): void {
		try {
			$db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE `store_id` = '0' AND `key` = '" . self::KEY . "'");
			$db->query("INSERT INTO `" . DB_PREFIX . "setting` SET `store_id` = '0', `code` = '" . self::STORE . "', `key` = '" . self::KEY . "', `value` = '" . ($value === '1' ? '1' : '0') . "', `serialized` = '0'");
		} catch (\Throwable $e) {
			// Read again on the next request.
		}
	}
}
