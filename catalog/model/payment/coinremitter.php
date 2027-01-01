<?php

namespace Opencart\Catalog\Model\Extension\Coinremitter\Payment;

use function PHPSTORM_META\type;

class Coinremitter extends \Opencart\System\Engine\Model
{
	public const STATUS_PENDING = 0;
	public const STATUS_PAID = 1;
	public const STATUS_UNDER_PAID = 2;
	public const STATUS_OVER_PAID = 3;
	public const STATUS_EXPIRED = 4;
	public const STATUS_CANCELLED = 5;
	public const TRUNCATION_USD = 0.05;

	public function getMethods($address, $total = 0)
	{
		$this->load->language('extension/coinremitter/payment/coinremitter');

		if ($total <= 0.00) {
			$status = true;
		} else {
			$status = false;
		}
		$status = true;

		$method_data = array();

		if ($status) {
			$option_data['coinremitter'] = [
				'code' => 'coinremitter.coinremitter',
				'name' => $this->config->get('payment_coinremitter_title')
			];
			if (version_compare(VERSION, '4.0.1.1', '>')) {
				$method_data = array(
					'code'       => 'coinremitter',
					'title'      => $this->config->get('payment_coinremitter_title'),
					'name'       => $this->config->get('payment_coinremitter_title'),
					'terms'      => '',
					'option'     => $option_data,
					'sort_order' => 15
				);
			} else {
				$method_data = array(
					'code'       => 'coinremitter',
					'title'      => $this->config->get('payment_coinremitter_title'),
					'terms'      => '',
					'sort_order' => 15,
				);
			}
		}

		return $method_data;
	}

	/** getAllWallets method is to get wallets without pagination ***/
	public function getAllWallets()
	{
		$query = $this->db->query("SELECT * FROM " . DB_PREFIX . "coinremitter_wallets");
		return $query->rows;
	}

	/** getWallet method is to retrieve the wallet data which is called from controller like $wallet_info = $this->model_extension_payment_coinremitter->getWallet($coin);. Only one wallet with that coin is returned  ***/
	public function getWalletByCoin($coin_symbol)
	{
		$query = $this->db->query("SELECT * FROM " . DB_PREFIX . "coinremitter_wallets WHERE `coin_symbol` = '" . $this->db->escape($coin_symbol) . "' LIMIT 1");
		return $query->row;
	}

	/** getWallet method is to retrieve the wallet data which is called from controller like $wallet_info = $this->model_extension_payment_coinremitter->getWallet($coin);. Only one wallet with that coin is returned  ***/
	public function getWalletById($id)
	{
		$query = $this->db->query("SELECT * FROM " . DB_PREFIX . "coinremitter_wallets WHERE `id` = '" . (int)$id . "' LIMIT 1");
		return $query->row;
	}

	/** addOrder method is to add order detail which is called from controller like $this->model_extension_payment_coinremitter->addOrder($order_data);. Data is inserted in the oc_coinremitter_orders table and cache is cleared for the coinremitter_orders variable ***/
	public function addOrder($data)
	{
		$this->ensureAccessNonceColumn();
		$this->ensureOrderTotalColumn();

		$access_nonce = !empty($data['access_nonce']) ? (string)$data['access_nonce'] : '';
		$order_total = isset($data['order_total']) ? (float)$data['order_total'] : null;
		$order_total_sql = $order_total !== null ? "'" . $this->db->escape(number_format($order_total, 4, '.', '')) . "'" : "NULL";

		$this->db->query("INSERT INTO " . DB_PREFIX . "coinremitter_orders SET order_id = '" . $this->db->escape($data['order_id']) . "', user_id = '" . $this->db->escape($data['user_id']) . "', coin_symbol = '" . $this->db->escape($data['coin_symbol']) . "', coin_name = '" . $this->db->escape($data['coin_name']) . "', crypto_amount = '" . $this->db->escape($data['crypto_amount']) . "', fiat_amount = '" . $this->db->escape($data['fiat_amount']) . "', fiat_symbol = '" . $this->db->escape($data['fiat_symbol']) . "', order_total = " . $order_total_sql . ", payment_address = '" . $this->db->escape($data['payment_address']) . "', expiry_date = '" . $this->db->escape($data['expiry_date']) . "', qr_code = '" . $this->db->escape($data['qr_code']) . "', access_nonce = '" . $this->db->escape($access_nonce) . "'");
		$last_inserted_id = $this->db->getLastId();

		$this->cache->delete('coinremitter_orders');
		return $last_inserted_id;
	}

	private function ensureOrderTotalColumn()
	{
		try {
			$table_name = DB_PREFIX . 'coinremitter_orders';
			$col_query = $this->db->query("SHOW COLUMNS FROM `" . $table_name . "` LIKE 'order_total'");
			if ($col_query && $col_query->num_rows === 0) {
				$this->db->query("ALTER TABLE `" . $table_name . "` ADD COLUMN `order_total` decimal(15,4) DEFAULT NULL COMMENT 'Snapshot of OpenCart order total at invoice creation'");
			}
		} catch (\Throwable $e) {}
	}

	private function ensureAccessNonceColumn()
	{
		try {
			$table_name = DB_PREFIX . 'coinremitter_orders';
			$nonce_query = $this->db->query("SHOW COLUMNS FROM `" . $table_name . "` LIKE 'access_nonce'");
			if ($nonce_query && $nonce_query->num_rows === 0) {
				$this->db->query("ALTER TABLE `" . $table_name . "` ADD COLUMN `access_nonce` varchar(64) DEFAULT NULL COMMENT 'Random public invoice nonce'");
			}
		} catch (\Throwable $e) {}
	}

	/** getOrder method is to retrieve the order data which is called from controller like $order_detail = $this->model_extension_payment_coinremitter->getOrder($order_id);.Only one order with that order_id is returned  ***/
	public function getOrder($id)
	{
		$query = $this->db->query("SELECT * FROM " . DB_PREFIX . "coinremitter_orders WHERE `order_id` = '" . $this->db->escape($id) . "'");
		return $query->row;
	}

	/** 
	 * getOrderByAddress method is to retrieve the order data which is called from controller like $order_detail = $this->model_extension_payment_coinremitter->getOrderByAddress($address);.Only one order with that order_id is returned
	 **/
	public function getOrderByAddress($address)
	{
		$query = $this->db->query("SELECT * FROM " . DB_PREFIX . "coinremitter_orders WHERE `payment_address` = '" . $this->db->escape($address) . "' LIMIT 1");
		if ($query->num_rows > 0) {
			$order_id = $query->row['order_id'];
			$order = $this->getOrder($order_id);
			return $order;
		} else {
			return [];
		}
	}

	/** updateOrder method is to update the order which is called from controller like $this->model_extension_payment_coinremitter->updateOrder($id,$order_data);. Data is updated in the oc_coinremitter_orders table and cache is cleared for the coniremitter_order variable ***/
	public function updateOrderStatus($order_id, $status)
	{
		$this->db->query("UPDATE " . DB_PREFIX . "coinremitter_orders SET order_status = '" . (int)$status . "' WHERE order_id = '" . $this->db->escape($order_id) . "'");

		$this->cache->delete('coinremitter_orders');
	}

	/** updateInvoiceOrder method is to update the order which is called from controller like $this->model_extension_payment_coinremitter->updateInvoiceOrder($id,$order_data);. Data is updated in the oc_coinremitter_orders table and cache is cleared for the coniremitter_order variable ***/
	public function updateOrder($order_id, $data)
	{
		$this->db->query("UPDATE " . DB_PREFIX . "coinremitter_orders SET `order_status` = " . (int)$data['order_status'] . ", `transaction_meta` = '" . $this->db->escape($data['transaction_meta']) . "', `paid_crypto_amount` = '" . $this->db->escape($data['paid_crypto_amount']) . "', `paid_fiat_amount` = '" . $this->db->escape($data['paid_fiat_amount']) . "' WHERE `order_id` = '" . $this->db->escape($order_id) . "'");

		$this->cache->delete('coinremitter_orders');
	}

	/** updateInvoiceOrder method is to update the order which is called from controller like $this->model_extension_payment_coinremitter->checkTransactionExists($transactions, $trxId). ***/
	public function checkTransactionExists($transactions, $trxId)
	{
		if (empty($transactions)) {
			return [];
		}
		if (isset($transactions[$trxId])) {
			return $transactions[$trxId];
		}
		return [];
	}

	/**
	 * Determine whether a coinremitter_orders status can transition to expired.
	 */
	public function isInvoiceExpirable($orderStatus): bool
	{
		return in_array((int)$orderStatus, [self::STATUS_PENDING, self::STATUS_UNDER_PAID], true);
	}

	/**
	 * Determine whether an OpenCart order is already canceled/voided.
	 */
	public function isOpenCartOrderCanceled(?array $orderCart): bool
	{
		return empty($orderCart)
			|| (int)($orderCart['order_status_id'] ?? 0) === 7
			|| in_array(strtolower((string)($orderCart['order_status'] ?? '')), ['canceled', 'cancelled'], true);
	}

	/**
	 * Parse an invoice expiry datetime string into a Unix timestamp, or 0 if unset.
	 */
	public function getExpiryTimestamp(?string $expiryDate): int
	{
		if (empty($expiryDate) || $expiryDate === '0000-00-00 00:00:00') {
			return 0;
		}
		$ts = strtotime($expiryDate);
		return ($ts !== false && $ts > 0) ? $ts : 0;
	}

	/**
	 * Parse a CoinRemitter API transaction timestamp into a Unix timestamp.
	 */
	public function getTransactionTimestamp(array $trx): int
	{
		if (!empty($trx['date'])) {
			$ts = strtotime((string)$trx['date']);
			if ($ts !== false && $ts > 0) {
				return $ts;
			}
		}
		if (!empty($trx['transaction_timestamp'])) {
			return (int)floor(((float)$trx['transaction_timestamp']) / 1000);
		}
		return 0;
	}

	/**
	 * Return true if the transaction occurred at or before the expiry timestamp.
	 */
	public function isTransactionPreExpiry(array $trx, int $expireTimestamp): bool
	{
		if ($expireTimestamp <= 0) {
			return true;
		}
		$txTimestamp = $this->getTransactionTimestamp($trx);
		return $txTimestamp > 0 && $txTimestamp <= $expireTimestamp;
	}

	/**
	 * Return true if any receive transaction created at or before expiry is still unconfirmed.
	 */
	public function hasUnconfirmedPreExpiryTransaction(array $transactions, int $expireTimestamp): bool
	{
		foreach ($transactions as $trx) {
			if (!is_array($trx) || !isset($trx['type']) || $trx['type'] !== 'receive') {
				continue;
			}
			if (!$this->isTransactionPreExpiry($trx, $expireTimestamp)) {
				continue;
			}
			$isConfirmed = (isset($trx['status_code']) && (int)$trx['status_code'] === 1)
				|| (isset($trx['confirmations'], $trx['required_confirmations'])
					&& (int)$trx['confirmations'] >= (int)$trx['required_confirmations']);
			if (!$isConfirmed) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sync receive transactions for an invoice, excluding post-expiry transactions while
	 * pending or under_paid so late top-ups cannot settle an expired invoice.
	 */
	public function syncAddressTransactions(array $orderInfo, array $allTrx, int $expireTimestamp): array
	{
		$existingMeta = $orderInfo['transaction_meta'] ?? [];
		if (is_string($existingMeta)) {
			$existingMeta = $existingMeta !== '' ? json_decode($existingMeta, true) : [];
		}
		if (!is_array($existingMeta)) {
			$existingMeta = [];
		}

		$enforcePreExpiry = $expireTimestamp > 0 && $this->isInvoiceExpirable($orderInfo['order_status']);
		$trxMeta = $existingMeta;
		$newTransactions = [];
		$updateOrderRequired = false;
		$totalPaid = 0;

		foreach ($allTrx as $trx) {
			if (!is_array($trx) || !isset($trx['type']) || $trx['type'] !== 'receive') {
				continue;
			}
			if ($enforcePreExpiry && !$this->isTransactionPreExpiry($trx, $expireTimestamp)) {
				continue;
			}

			$isConfirmed = (isset($trx['status_code']) && (int)$trx['status_code'] === 1)
				|| (isset($trx['confirmations'], $trx['required_confirmations'])
					&& (int)$trx['confirmations'] >= (int)$trx['required_confirmations']);
			if ($isConfirmed) {
				$trx['status_code'] = 1;
			}

			$transactionInfo = $this->checkTransactionExists($existingMeta, $trx['txid']);
			if (empty($transactionInfo)) {
				$updateOrderRequired = true;
				$trxMeta[$trx['txid']] = $trx;
				$newTransactions[] = $trx;
			} elseif ((int)($transactionInfo['status_code'] ?? 0) !== (int)($trx['status_code'] ?? 0)) {
				$trxMeta[$trx['txid']] = $trx;
				$updateOrderRequired = true;
			}

			if ((int)($trxMeta[$trx['txid']]['status_code'] ?? 0) === 1) {
				$totalPaid += (float)$trxMeta[$trx['txid']]['amount'];
			}
		}

		$status = (int)$orderInfo['order_status'];
		$totalFiatPaid = (float)($orderInfo['paid_fiat_amount'] ?? 0);

		if ($updateOrderRequired && (float)$orderInfo['crypto_amount'] > 0) {
			$truncationValue = (float)$this->currency->convert(self::TRUNCATION_USD, 'USD', $orderInfo['fiat_symbol']);
			$truncationValue = (float)number_format($truncationValue, 4, '.', '');
			$totalFiatPaid = ($totalPaid * (float)$orderInfo['fiat_amount']) / (float)$orderInfo['crypto_amount'];
			$totalFiatPaidWithTruncation = $totalFiatPaid + $truncationValue;

			if ($totalPaid == (float)$orderInfo['crypto_amount']) {
				$status = self::STATUS_PAID;
			} elseif ($totalPaid > (float)$orderInfo['crypto_amount']) {
				$status = self::STATUS_OVER_PAID;
			} elseif ($totalPaid != 0 && $totalPaid < (float)$orderInfo['crypto_amount']) {
				$status = self::STATUS_UNDER_PAID;
				if ($totalFiatPaidWithTruncation >= (float)$orderInfo['fiat_amount']) {
					$status = self::STATUS_PAID;
				}
			}
		} else {
			$totalPaid = (float)($orderInfo['paid_crypto_amount'] ?? 0);
		}

		if ((int)$orderInfo['order_status'] === self::STATUS_EXPIRED) {
			$status = self::STATUS_EXPIRED;
		}

		return [
			'update_required' => $updateOrderRequired,
			'new_transactions' => $newTransactions,
			'trx_meta' => $trxMeta,
			'total_paid' => $totalPaid,
			'total_fiat_paid' => $totalFiatPaid,
			'status' => $status,
		];
	}

	/**
	 * Fetch pending and underpaid invoices whose expiry_date has passed.
	 */
	public function getExpirableOrdersPastExpiry(): array
	{
		$now = date('Y-m-d H:i:s');
		$query = $this->db->query(
			"SELECT * FROM `" . DB_PREFIX . "coinremitter_orders` "
			. "WHERE `order_status` IN (" . self::STATUS_PENDING . ", " . self::STATUS_UNDER_PAID . ") "
			. "AND `expiry_date` IS NOT NULL "
			. "AND `expiry_date` != '' "
			. "AND `expiry_date` != '0000-00-00 00:00:00' "
			. "AND `expiry_date` <= '" . $this->db->escape($now) . "'"
		);
		return $query ? $query->rows : [];
	}
}
