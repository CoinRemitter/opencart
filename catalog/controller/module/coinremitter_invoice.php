<?php

namespace Opencart\Catalog\Controller\Extension\Coinremitter\Module;

define('ORDER_STATUS', array(
	'pending' => 0,
	'paid' => 1,
	'under_paid' => 2,
	'over_paid' => 3,
	'expired' => 4,
	'cancelled' => 5,
));
define('ORDER_STATUS_CODE', array('Pending', 'Paid', 'Under Paid', 'Over Paid', 'Expired', 'Cancelled'));
define('TRUNCATION_VALUE', 0.05); // in USD
class CoinremitterInvoice extends \Opencart\System\Engine\Controller
{

	private $obj_curl;
	public function __construct($registry)
	{
		parent::__construct($registry);

		$this->load->model('extension/coinremitter/payment/coinremitter_api');
		$this->obj_curl = $this->model_extension_coinremitter_payment_coinremitter_api->get_instance($this->registry);
	}

	private function hasValidCustomerOrderAccess($order_id, $enc_order_id = '')
	{
		$this->load->model('checkout/order');
		$order_info = $this->model_checkout_order->getOrder((int)$order_id);

		if (!$order_info) {
			return false;
		}

		$order_customer_id = (int)$order_info['customer_id'];

		// Registered customer: login and customer_id ownership are mandatory.
		if ($order_customer_id > 0) {
			return $this->customer->isLogged()
				&& $order_customer_id === (int)$this->customer->getId();
		}

		// Guest: public access requires the nonce and encrypted order ID.
		if ($this->customer->isLogged()) {
			return false;
		}

		if (empty($enc_order_id)) {
			return false;
		}

		$cache_key = 'cr_invoice_fail_' . (int)$order_id;
		$max_attempts = 15;
		$lockout_seconds = 900;
		$fail_count = 0;
		if (isset($this->cache)) {
			$fail_count = (int)$this->cache->get($cache_key);
			if ($fail_count >= $max_attempts) {
				return false;
			}
		}

		$nonce = isset($this->request->get['nonce'])
			? (string)$this->request->get['nonce']
			: (isset($this->request->post['nonce']) ? (string)$this->request->post['nonce'] : '');

		if (!preg_match('/^[a-f0-9]{32,64}$/', $nonce)) {
			if (isset($this->cache)) {
				$this->cache->set($cache_key, $fail_count + 1, $lockout_seconds);
			}
			return false;
		}

		$decrypted_id = $this->obj_curl->decrypt($enc_order_id);
		if ($decrypted_id === false || (int)$decrypted_id !== (int)$order_id) {
			if (isset($this->cache)) {
				$this->cache->set($cache_key, $fail_count + 1, $lockout_seconds);
			}
			return false;
		}

		$this->load->model('extension/coinremitter/payment/coinremitter');
		$coinremitter_order = $this->model_extension_coinremitter_payment_coinremitter->getOrder((int)$order_id);
		$stored_nonce = !empty($coinremitter_order['access_nonce']) ? (string)$coinremitter_order['access_nonce'] : '';

		if ($stored_nonce === '' || !hash_equals($stored_nonce, $nonce)) {
			if (isset($this->cache)) {
				$this->cache->set($cache_key, $fail_count + 1, $lockout_seconds);
			}
			return false;
		}

		if (isset($this->cache) && $fail_count > 0) {
			$this->cache->delete($cache_key);
		}

		return true;
	}

	public function detail()
	{

		$enc_order_id = isset($this->request->get['order_id']) ? $this->request->get['order_id'] : '';
		$order_id = $this->obj_curl->decrypt($enc_order_id);
		if ($order_id == '') {
			return new \Opencart\System\Engine\Action('error/not_found');
		}

		$this->load->model('checkout/order');
		$order_info = $this->model_checkout_order->getOrder((int)$order_id);
		if (!$order_info) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}

		if ((int)$order_info['customer_id'] > 0 && !$this->customer->isLogged()) {
			return new \Opencart\System\Engine\Action('account/login');
		}

		if (!$this->hasValidCustomerOrderAccess($order_id, $enc_order_id)) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}
		
		//check if order id exists in coinremitter_order or not
		$this->load->model('extension/coinremitter/payment/coinremitter');
		$coinremitter_order_info = $this->model_extension_coinremitter_payment_coinremitter->getOrder($order_id);
		if (empty($coinremitter_order_info)) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}

		$this->load->language('extension/coinremitter/payment/coinremitter');

		/*** clear cart and unset session only if order is of coinremitter's order  ***/

		if (isset($this->session->data['order_id']) && $this->session->data['order_id'] == $order_id) {
			$this->cart->clear();

			unset($this->session->data['shipping_method']);
			unset($this->session->data['shipping_methods']);
			unset($this->session->data['payment_method']);
			unset($this->session->data['payment_methods']);
			unset($this->session->data['guest']);
			unset($this->session->data['comment']);
			unset($this->session->data['order_id']);
			unset($this->session->data['coupon']);
			unset($this->session->data['reward']);
			unset($this->session->data['voucher']);
			unset($this->session->data['vouchers']);
			unset($this->session->data['totals']);
		}

		$data['coinremitter_order_info'] = $coinremitter_order_info;

		$this->load->model('checkout/order');
		$order_info = $this->model_checkout_order->getOrder($order_id);
		
		if (!$order_info) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}
		$data['order_id'] = $order_id;
		$data['enc_order_id'] = $enc_order_id;
		$data['nonce'] = isset($this->request->get['nonce']) ? (string)$this->request->get['nonce'] : '';
		$data['date_added'] = date($this->language->get('date_format_short'), strtotime($order_info['date_added']));
		if ($order_info['payment_address_format']) {
			$format = $order_info['payment_address_format'];
		} else {
			$format = '{firstname} {lastname}' . "\n" . '{company}' . "\n" . '{address_1}' . "\n" . '{address_2}' . "\n" . '{city} {postcode}' . "\n" . '{zone}' . "\n" . '{country}';
		}

		$find = array(
			'{firstname}',
			'{lastname}',
			'{company}',
			'{address_1}',
			'{address_2}',
			'{city}',
			'{postcode}',
			'{zone}',
			'{zone_code}',
			'{country}'
		);

		$replace = array(
			'firstname' => $order_info['payment_firstname'],
			'lastname'  => $order_info['payment_lastname'],
			'company'   => $order_info['payment_company'],
			'address_1' => $order_info['payment_address_1'],
			'address_2' => $order_info['payment_address_2'],
			'city'      => $order_info['payment_city'],
			'postcode'  => $order_info['payment_postcode'],
			'zone'      => $order_info['payment_zone'],
			'zone_code' => $order_info['payment_zone_code'],
			'country'   => $order_info['payment_country']
		);

		$data['payment_address'] = str_replace(array("\r\n", "\r", "\n"), '<br />', preg_replace(array("/\s\s+/", "/\r\r+/", "/\n\n+/"), '<br />', trim(str_replace($find, $replace, $format))));

		$data['payment_method'] = $order_info['payment_method'];

		if ($order_info['shipping_address_format']) {
			$format = $order_info['shipping_address_format'];
		} else {
			$format = '{firstname} {lastname}' . "\n" . '{company}' . "\n" . '{address_1}' . "\n" . '{address_2}' . "\n" . '{city} {postcode}' . "\n" . '{zone}' . "\n" . '{country}';
		}

		$find = array(
			'{firstname}',
			'{lastname}',
			'{company}',
			'{address_1}',
			'{address_2}',
			'{city}',
			'{postcode}',
			'{zone}',
			'{zone_code}',
			'{country}'
		);

		$replace = array(
			'firstname' => $order_info['shipping_firstname'],
			'lastname'  => $order_info['shipping_lastname'],
			'company'   => $order_info['shipping_company'],
			'address_1' => $order_info['shipping_address_1'],
			'address_2' => $order_info['shipping_address_2'],
			'city'      => $order_info['shipping_city'],
			'postcode'  => $order_info['shipping_postcode'],
			'zone'      => $order_info['shipping_zone'],
			'zone_code' => $order_info['shipping_zone_code'],
			'country'   => $order_info['shipping_country']
		);

		$data['shipping_address'] = str_replace(array("\r\n", "\r", "\n"), '<br />', preg_replace(array("/\s\s+/", "/\r\r+/", "/\n\n+/"), '<br />', trim(str_replace($find, $replace, $format))));

		if ($data['payment_address'] == '') {
			$data['payment_address'] = $data['shipping_address'];
		}
		$data['shipping_method'] = $order_info['shipping_method'];

		$this->load->model('catalog/product');
		$this->load->model('tool/upload');
		$this->load->model('tool/image');

		// Products
		$data['products'] = array();

		$products = $this->model_checkout_order->getProducts($order_id);

		foreach ($products as $product) {
			$option_data = array();

			$options = $this->model_checkout_order->getOptions($order_id, $product['order_product_id']);

			foreach ($options as $option) {
				if ($option['type'] != 'file') {
					$value = $option['value'];
				} else {
					$upload_info = $this->model_tool_upload->getUploadByCode($option['value']);

					if ($upload_info) {
						$value = $upload_info['name'];
					} else {
						$value = '';
					}
				}

				$option_data[] = array(
					'name'  => $option['name'],
					'value' => (strlen($value) > 20 ? substr($value, 0, 20) . '...' : $value)
				);
			}

			$product_info = $this->model_catalog_product->getProduct($product['product_id']);

			if (!empty($product_info) && is_file(DIR_IMAGE . $product_info['image'])) {
				$thumb = $this->model_tool_image->resize($product_info['image'], 100, 100);
			} else {
				$thumb = $this->model_tool_image->resize('no_image.png', 100, 100);
			}

			$data['products'][] = array(
				'name'     => $product['name'],
				'model'    => $product['model'],
				'option'   => $option_data,
				'quantity' => $product['quantity'],
				'thumb'    => $thumb,
				'price'    => $this->currency->format($product['price'] + ($this->config->get('config_tax') ? $product['tax'] : 0), $order_info['currency_code'], $order_info['currency_value']),
				'total'    => $this->currency->format($product['total'] + ($this->config->get('config_tax') ? ($product['tax'] * $product['quantity']) : 0), $order_info['currency_code'], $order_info['currency_value'])
			);
		}

		// Totals
		$data['totals'] = array();

		$totals = $this->model_checkout_order->getTotals($order_id);

		foreach ($totals as $total) {
			$data['totals'][] = array(
				'title' => $total['title'],
				'text'  => $this->currency->format($total['value'], $order_info['currency_code'], $order_info['currency_value']),
			);
		}
		$this->document->setTitle($this->language->get('invoice_title'));

		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$this->document->addStyle('extension/coinremitter/catalog/view/javascript/coinremitter/css/coinremitter_invoice.css');
		$this->document->addScript('extension/coinremitter/catalog/view/javascript/coinremitter/js/coinremitter_invoice.js');
		$data['header'] = $this->load->controller('common/header');
		$data['footer'] = $this->load->controller('common/footer');
		if ($order_info['order_status_id'] == 1) {
			$data['order_status'] = '';
		} else {
			$data['order_status'] = $order_info['order_status'];
		}

		$this->response->setOutput($this->load->view('extension/coinremitter/module/coinremitter_invoice', $data));
	}


	public function check_payment()
	{


		if (!isset($this->request->post['address']) || $this->request->post['address'] == '') {
			$json['flag'] = 0;
			$json['msg'] = 'Invalid Address';
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return false;
		}
		$address = $this->request->post['address'];
		$enc_order_id = isset($this->request->post['enc_order_id']) ? $this->request->post['enc_order_id'] : '';
		$this->load->model('extension/coinremitter/payment/coinremitter');
		$this->load->model('checkout/order');
		$order_info = $this->model_extension_coinremitter_payment_coinremitter->getOrderByAddress($address);
		if (
			empty($order_info)
			|| !$this->hasValidCustomerOrderAccess((int)$order_info['order_id'], $enc_order_id)
		) {
			$json['flag'] = 0;
			$json['msg'] = 'Unauthorized access';
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($json));
			return false;
		}
		$address = $order_info['payment_address'];
		$pendingCryptoAmount = $order_info['crypto_amount'] - $order_info['paid_crypto_amount'];
		$expire_on = null;
		if (!empty($order_info['expiry_date']) && $order_info['expiry_date'] !== '0000-00-00 00:00:00') {
			$expire_on = date('M d, Y H:i:s', strtotime($order_info['expiry_date']));
		}
		$order_info['transaction_meta'] = $order_info['transaction_meta'] ? json_decode($order_info['transaction_meta'], true) : [];
		$order_cart = $this->model_checkout_order->getOrder((int)$order_info['order_id']);
		$isOrderCanceled = empty($order_cart)
			|| (int)($order_cart['order_status_id'] ?? 0) === 7
			|| in_array(strtolower((string)($order_cart['order_status'] ?? '')), ['canceled', 'cancelled'], true);

		$effectiveStatus = $isOrderCanceled ? ORDER_STATUS['cancelled'] : $order_info['order_status'];
		$returnData = array(
			'flag' => 1,
			'msg' => 'Success',
			'data' => [
				"enc_order_id" => urlencode($this->obj_curl->encrypt($order_info['order_id'])),
				"nonce" => isset($this->request->post['nonce']) ? (string)$this->request->post['nonce'] : '',
				"now_time" => date('Y-m-d, H:i:s'),
				"coin_symbol" => $order_info['coin_symbol'],
				"status" => ORDER_STATUS_CODE[$effectiveStatus],
				"status_code" => $effectiveStatus,
				"transactions" => $order_info['transaction_meta'],
				"paid_amount" => number_format($order_info['paid_crypto_amount'], 8, '.', ''),
				"pending_amount" => number_format($pendingCryptoAmount, 8, '.', ''),
				"expire_on" => $expire_on,
			]
		);
		if ($isOrderCanceled || ($order_info['order_status'] != ORDER_STATUS['pending'] && $order_info['order_status'] != ORDER_STATUS['under_paid'])) {
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($returnData));
			return false;
		}
		$coinSymbol = $order_info['coin_symbol'];
		$wallet_info = $this->model_extension_coinremitter_payment_coinremitter->getWalletByCoin($coinSymbol);

		if (empty($wallet_info)) {
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($returnData));
			return false;
		}

		/*** Now get all transactions by address from api ***/
		$trxParam = array(
			'api_key'	=>	$wallet_info['api_key'],
			'password'	=>	$wallet_info['password'],
			'address'	=> 	$address
		);

		$getTransactionByAddressRes = $this->obj_curl->apiCall('/wallet/address/transactions', $trxParam);
		if (!$getTransactionByAddressRes || !$getTransactionByAddressRes['success']) {
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($returnData));
			return false;
		}
		$trxByAddressData = $getTransactionByAddressRes['data'];
		$allTrx = isset($trxByAddressData['transactions']) && is_array($trxByAddressData['transactions']) ? $trxByAddressData['transactions'] : [];

		$order_info = $this->model_extension_coinremitter_payment_coinremitter->getOrderByAddress($address);
		$order_info['transaction_meta'] = $order_info['transaction_meta'] ? json_decode($order_info['transaction_meta'], true) : [];
		if (!is_array($order_info['transaction_meta'])) {
			$order_info['transaction_meta'] = [];
		}

		if ((float)$order_info['crypto_amount'] <= 0) {
			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($returnData));
			return false;
		}

		$expireTimestamp = $this->model_extension_coinremitter_payment_coinremitter->getExpiryTimestamp($order_info['expiry_date'] ?? null);
		$isExpiredByTime = $expireTimestamp > 0 && time() >= $expireTimestamp;
		$synced = $this->model_extension_coinremitter_payment_coinremitter->syncAddressTransactions($order_info, $allTrx, $expireTimestamp);

		foreach ($synced['new_transactions'] as $newTrx) {
			$this->add_order_history($order_info['order_id'], $newTrx);
		}

		$trxMeta = $synced['trx_meta'];
		$total_paid = $synced['total_paid'];
		$total_fiat_paid = $synced['total_fiat_paid'];
		$status = $synced['status'];
		$updateOrderRequired = $synced['update_required'];
		$hasUnconfirmedPreExpiry = $this->model_extension_coinremitter_payment_coinremitter->hasUnconfirmedPreExpiryTransaction($trxMeta, $expireTimestamp);

		if (
			$isExpiredByTime
			&& $this->model_extension_coinremitter_payment_coinremitter->isInvoiceExpirable($status)
			&& !$hasUnconfirmedPreExpiry
		) {
			if ($updateOrderRequired) {
				$update_arr = array(
					'transaction_meta' => json_encode($trxMeta),
					'paid_crypto_amount' => $total_paid,
					'paid_fiat_amount' => $total_fiat_paid,
					'order_status' => ORDER_STATUS['expired']
				);
				$this->model_extension_coinremitter_payment_coinremitter->updateOrder($order_info['order_id'], $update_arr);
			} else {
				$this->model_extension_coinremitter_payment_coinremitter->updateOrderStatus($order_info['order_id'], ORDER_STATUS['expired']);
			}
			$comments = 'Order #' . $order_info['order_id'];
			$this->model_checkout_order->addHistory($order_info['order_id'], 7, $comments, true);  // 7 = Canceled
			$returnData['data']['status'] = ORDER_STATUS_CODE[ORDER_STATUS['expired']];
			$returnData['data']['status_code'] = ORDER_STATUS['expired'];
			$returnData['data']['transactions'] = $trxMeta;
			$returnData['data']['paid_amount'] = number_format($total_paid, 8, '.', '');
			$returnData['data']['pending_amount'] = number_format(max(0, (float)$order_info['crypto_amount'] - $total_paid), 8, '.', '');

			$this->response->addHeader('Content-Type: application/json');
			$this->response->setOutput(json_encode($returnData));
			return false;
		}

		if ($updateOrderRequired) {
			$update_arr = array(
				'transaction_meta' => json_encode($trxMeta),
				'paid_crypto_amount' => $total_paid,
				'paid_fiat_amount' => $total_fiat_paid,
				'order_status' => $status
			);
			$this->model_extension_coinremitter_payment_coinremitter->updateOrder($order_info['order_id'], $update_arr);
			if ($status == ORDER_STATUS['paid'] || $status == ORDER_STATUS['over_paid']) {
				$this->load->model('checkout/order');
				$fresh_order = $this->model_checkout_order->getOrder($order_info['order_id']);
				if (
					isset($order_info['order_total'])
					&& $order_info['order_total'] !== null
					&& $order_info['order_total'] !== ''
					&& (empty($fresh_order) || round((float)$fresh_order['total'], 4) !== round((float)$order_info['order_total'], 4))
				) {
					$returnData['flag'] = 0;
					$returnData['msg'] = 'Order total mismatch.';
					$this->response->addHeader('Content-Type: application/json');
					$this->response->setOutput(json_encode($returnData));
					return false;
				}
				$this->add_paid_order_history($order_info['order_id']);
			}

			$returnData['data']['status'] = ORDER_STATUS_CODE[$status];
			$returnData['data']['status_code'] = $status;
			$returnData['data']['transactions'] = $trxMeta;
			$returnData['data']['paid_amount'] = number_format($total_paid, 8, '.', '');
			$returnData['data']['pending_amount'] = number_format($order_info['crypto_amount'] - $total_paid, 8, '.', '');
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($returnData));
		return false;
	}

	public function expired()
	{

		$enc_order_id = isset($this->request->get['order_id']) ? $this->request->get['order_id'] : '';
		$orderId = $this->obj_curl->decrypt($enc_order_id);

		if ($orderId == '') {
			return new \Opencart\System\Engine\Action('error/not_found');
		}

		$this->load->model('checkout/order');
		$order_cart = $this->model_checkout_order->getOrder((int)$orderId);
		if (!$order_cart) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}

		if ((int)$order_cart['customer_id'] > 0 && !$this->customer->isLogged()) {
			return new \Opencart\System\Engine\Action('account/login');
		}

		if (!$this->hasValidCustomerOrderAccess($orderId, $enc_order_id)) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}
		//check if order id exists in coinremitter_order or not
		$this->load->model('extension/coinremitter/payment/coinremitter');
		$order_info = $this->model_extension_coinremitter_payment_coinremitter->getOrder($orderId);

		if (empty($order_info)) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}

		if ($this->model_extension_coinremitter_payment_coinremitter->isOpenCartOrderCanceled($order_cart)) {
			return new \Opencart\System\Engine\Action('checkout/failure');
		}
		$order_info['transaction_meta'] = $order_info['transaction_meta'] ? json_decode($order_info['transaction_meta'], true) : [];
		if (!is_array($order_info['transaction_meta'])) {
			$order_info['transaction_meta'] = [];
		}
		if (!$this->model_extension_coinremitter_payment_coinremitter->isInvoiceExpirable($order_info['order_status'])) {
			if (
				($order_info['order_status'] == ORDER_STATUS['paid'] || $order_info['order_status'] == ORDER_STATUS['over_paid'])
				&& !empty($order_info['transaction_meta'])
			) {
				return new \Opencart\System\Engine\Action('checkout/success');
			}
			return new \Opencart\System\Engine\Action('checkout/failure');
		}

		$expireTimestamp = $this->model_extension_coinremitter_payment_coinremitter->getExpiryTimestamp($order_info['expiry_date'] ?? null);
		if ($expireTimestamp <= 0 || time() < $expireTimestamp) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}

		$coin = $order_info['coin_symbol'];
		$address = $order_info['payment_address'];
		$wallet_info = $this->model_extension_coinremitter_payment_coinremitter->getWalletByCoin($coin);
		if (empty($wallet_info)) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}

		$get_trx_params = array(
			'api_key'	=>	$wallet_info['api_key'],
			'password'	=>	$wallet_info['password'],
			'address'	=> $address
		);

		$getTransactionByAddressRes = $this->obj_curl->apiCall('/wallet/address/transactions', $get_trx_params);
		if (!$getTransactionByAddressRes || !$getTransactionByAddressRes['success']) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}
		$getTrxByAddData = $getTransactionByAddressRes['data'];
		$allTrx = isset($getTrxByAddData['transactions']) && is_array($getTrxByAddData['transactions']) ? $getTrxByAddData['transactions'] : [];
		$synced = $this->model_extension_coinremitter_payment_coinremitter->syncAddressTransactions($order_info, $allTrx, $expireTimestamp);

		foreach ($synced['new_transactions'] as $newTrx) {
			$this->add_order_history($order_info['order_id'], $newTrx);
		}

		$hasUnconfirmedPreExpiry = $this->model_extension_coinremitter_payment_coinremitter->hasUnconfirmedPreExpiryTransaction($synced['trx_meta'], $expireTimestamp);
		if ($hasUnconfirmedPreExpiry) {
			if ($synced['update_required']) {
				$update_arr = array(
					'transaction_meta' => json_encode($synced['trx_meta']),
					'paid_crypto_amount' => $synced['total_paid'],
					'paid_fiat_amount' => $synced['total_fiat_paid'],
					'order_status' => $synced['status']
				);
				$this->model_extension_coinremitter_payment_coinremitter->updateOrder($order_info['order_id'], $update_arr);
			}
			$this->response->redirect($this->buildInvoiceDetailUrl($order_info));
			return null;
		}

		if ($synced['status'] == ORDER_STATUS['paid'] || $synced['status'] == ORDER_STATUS['over_paid']) {
			$update_arr = array(
				'transaction_meta' => json_encode($synced['trx_meta']),
				'paid_crypto_amount' => $synced['total_paid'],
				'paid_fiat_amount' => $synced['total_fiat_paid'],
				'order_status' => $synced['status']
			);
			$this->model_extension_coinremitter_payment_coinremitter->updateOrder($order_info['order_id'], $update_arr);

			$fresh_order = $this->model_checkout_order->getOrder($order_info['order_id']);
			if (
				isset($order_info['order_total'])
				&& $order_info['order_total'] !== null
				&& $order_info['order_total'] !== ''
				&& (empty($fresh_order) || round((float)$fresh_order['total'], 4) !== round((float)$order_info['order_total'], 4))
			) {
				return new \Opencart\System\Engine\Action('checkout/failure');
			}
			$this->add_paid_order_history($order_info['order_id']);
			return new \Opencart\System\Engine\Action('checkout/success');
		}

		$update_arr = array(
			'transaction_meta' => json_encode($synced['trx_meta']),
			'paid_crypto_amount' => $synced['total_paid'],
			'paid_fiat_amount' => $synced['total_fiat_paid'],
			'order_status' => ORDER_STATUS['expired']
		);
		$this->model_extension_coinremitter_payment_coinremitter->updateOrder($order_info['order_id'], $update_arr);
		$this->model_checkout_order->addHistory($orderId, 7, 'Order #' . $orderId, true);  // 7 = Canceled
		return new \Opencart\System\Engine\Action('checkout/failure');
	}


	public function success()
	{

		$enc_order_id = isset($this->request->get['order_id']) ? $this->request->get['order_id'] : '';
		$orderId = $this->obj_curl->decrypt($enc_order_id);
		if ($orderId == '') {
			return new \Opencart\System\Engine\Action('error/not_found');
		}

		$this->load->model('checkout/order');
		$order_cart = $this->model_checkout_order->getOrder((int)$orderId);
		if (!$order_cart) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}

		if ((int)$order_cart['customer_id'] > 0 && !$this->customer->isLogged()) {
			return new \Opencart\System\Engine\Action('account/login');
		}

		if (!$this->hasValidCustomerOrderAccess($orderId, $enc_order_id)) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}
		
		//check if order id exists in coinremitter_order or not
		$this->load->model('extension/coinremitter/payment/coinremitter');
		$order_info = $this->model_extension_coinremitter_payment_coinremitter->getOrder($orderId);

		if (empty($order_info)) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}
		if ($this->model_extension_coinremitter_payment_coinremitter->isOpenCartOrderCanceled($order_cart)) {
			return new \Opencart\System\Engine\Action('error/not_found');
		}
		$order_info['transaction_meta'] = $order_info['transaction_meta'] ? json_decode($order_info['transaction_meta'], true) : [];
		if (($order_info['order_status'] == ORDER_STATUS['paid'] || $order_info['order_status'] == ORDER_STATUS['over_paid']) && !empty($order_info['transaction_meta'])) {
			return new \Opencart\System\Engine\Action('checkout/success');
		} else {
			return new \Opencart\System\Engine\Action('error/not_found');
		}
	}


	private function buildInvoiceDetailUrl(array $order_info, bool $js = false): string
	{
		$enc_order_id = urlencode($this->obj_curl->encrypt($order_info['order_id']));
		$query = 'order_id=' . $enc_order_id;
		if (!empty($order_info['access_nonce'])) {
			$query .= '&nonce=' . rawurlencode((string)$order_info['access_nonce']);
		}

		return $this->url->link('extension/coinremitter/module/coinremitter_invoice|detail', $query, $js);
	}

	private function add_paid_order_history($orderId)
	{

		$this->load->model('extension/coinremitter/payment/coinremitter');
		$this->load->model('checkout/order');
		$order_info = $this->model_extension_coinremitter_payment_coinremitter->getOrder($orderId);

		if (empty($order_info)) {
			return false;
		}
		$order_url = $this->buildInvoiceDetailUrl($order_info);
		$transaction_ids = '';
		$order_info['transaction_meta'] = $order_info['transaction_meta'] ? json_decode($order_info['transaction_meta'], true) : [];
		foreach ($order_info['transaction_meta'] as $trx) {
			$safe_url = $this->sanitizeExplorerUrl($trx['explorer_url'] ?? '');
			$safe_txid = htmlspecialchars((string)($trx['txid'] ?? ''), ENT_QUOTES, 'UTF-8');
			$safe_amount = htmlspecialchars((string)($trx['amount'] ?? ''), ENT_QUOTES, 'UTF-8');
			$safe_date = htmlspecialchars((string)($trx['date'] ?? ''), ENT_QUOTES, 'UTF-8');
			$safe_coin = htmlspecialchars((string)$order_info['coin_symbol'], ENT_QUOTES, 'UTF-8');
			$transaction_ids .= '<a href="' . $safe_url . '" target="_blank" rel="noopener noreferrer">' . $safe_txid . '</a> - ' . $safe_amount . ' ' . $safe_coin . '<br />Date : ' . $safe_date . '<br /><br />';
		}
		$total_amount = $order_info['crypto_amount'];
		$paid_amount = number_format($order_info['paid_crypto_amount'], 8, '.', '');
		$pending = number_format($total_amount - $paid_amount, 8, '.', '');

		$comments = '';
		$comments .= 'Coinremitter Order - <a href="' . $order_url . '" target="_blank">#' . $order_info['order_id'] . '</a><br /><br />';
		$comments .= 'Fiat Currency : ' . $order_info['fiat_symbol'] . '<br />';
		$comments .= 'Coin : ' . $order_info['coin_symbol'] . '<br />';
		$comments .= 'Created Date : ' . $order_info['created_at'] . ' (UTC) <br />';
		$comments .= 'Expiry Date : ' . $order_info['expiry_date'] . ' (UTC) <br />';

		$comments .= 'Transaction :<br />';
		$comments .= $transaction_ids;

		$comments .= '<br />Order Amount:<br />';
		$comments .= $total_amount . ' ' . $order_info['coin_symbol'];

		$comments .= '<br /><br /> Paid Amount:<br />';
		$comments .= $paid_amount . ' ' . $order_info['coin_symbol'];

		$comments .= '<br /><br /> Pending Amount:<br />';
		$comments .= $pending . ' ' . $order_info['coin_symbol'];


		$this->load->model('checkout/order');

		$this->model_checkout_order->addHistory($orderId, 5, $comments, true);
	}
	private function add_order_history($orderId, $trxData)
	{

		$this->load->model('extension/coinremitter/payment/coinremitter');
		$this->load->model('checkout/order');
		$order_cart = $this->model_checkout_order->getOrder($orderId);
		$order_info = $this->model_extension_coinremitter_payment_coinremitter->getOrder($orderId);
		if (empty($order_info)) {
			return false;
		}
		if (!empty($trxData)) {

			$safe_url = $this->sanitizeExplorerUrl($trxData['explorer_url'] ?? '');
			$safe_txid = htmlspecialchars((string)($trxData['txid'] ?? ''), ENT_QUOTES, 'UTF-8');
			$safe_amount = htmlspecialchars((string)($trxData['amount'] ?? ''), ENT_QUOTES, 'UTF-8');
			$safe_date = htmlspecialchars((string)($trxData['date'] ?? ''), ENT_QUOTES, 'UTF-8');
			$safe_coin = htmlspecialchars((string)$order_info['coin_symbol'], ENT_QUOTES, 'UTF-8');
			$transaction = '<a href="' . $safe_url . '" target="_blank" rel="noopener noreferrer">' . $safe_txid . '</a> - ' . $safe_amount . ' ' . $safe_coin . '<br />Date : ' . $safe_date . '<br /><br />';

			$order_url = $this->buildInvoiceDetailUrl($order_info);

			$comments = '';
			$comments .= 'Coinremitter Order - <a href="' . $order_url . '" target="_blank">#' . $order_info['order_id'] . '</a><br /><br />';
			$comments .= 'Fiat Currency : ' . $order_info['fiat_symbol'] . '<br />';
			$comments .= 'Coin : ' . $order_info['coin_symbol'] . '<br />';
			$comments .= 'Created Date : ' . $order_info['created_at'] . ' (UTC) <br />';
			$comments .= 'Expiry Date : ' . $order_info['expiry_date'] . ' (UTC) <br />';

			$comments .= 'Transaction :<br />';
			$comments .= $transaction;


			$this->load->model('checkout/order');

			if ($order_cart['order_status'] == 'Pending') {
				if ($order_info['order_status'] == ORDER_STATUS['over_paid'] || $order_info['order_status'] == ORDER_STATUS['paid']) {
					$status =  ($this->config->get('payment_coinremitter_order_status') == 0) ? 1 : 5;
					$this->model_checkout_order->addHistory($orderId, $status, $comments);  // 5 = Complete
				} else {
					$this->model_checkout_order->addHistory($orderId, 1, $comments);  // 1 = pending
				}
			} else {
				$status_id = $this->db->query("SELECT *  FROM " . DB_PREFIX . "order_status where name LIKE '%" . $this->db->escape($order_cart['order_status']) . "%'");

				$this->model_checkout_order->addHistory($orderId, $status_id->row['order_status_id'], $comments);
			}
		}
	}

	private function sanitizeExplorerUrl(string $url): string
	{
		$url = trim($url);
		if ($url === '' || !preg_match('#^https?://#i', $url)) {
			return '#';
		}
		return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
	}
}
