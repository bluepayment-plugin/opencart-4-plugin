<?php

namespace Opencart\Catalog\Controller\Extension\BluePayment\Payment;

require_once DIR_EXTENSION . 'bluepayment/system/library/bluemedia-sdk-php/index.php';

use BlueMedia\OnlinePayments\Action\ITN\Transformer;
use BlueMedia\OnlinePayments\Model\ItnIn;
use Opencart\System\Library\BluePayment\Builder\ItnDataBuilder;
use Opencart\System\Library\BluePayment\Builder\TransactionBuilder;
use Opencart\System\Library\BluePayment\Dictionary\BluepaymentDictionary;
use Opencart\System\Library\BluePayment\Helper\LibraryLoader;
use Opencart\System\Library\BluePayment\Helper\Logger;
use Opencart\System\Library\BluePayment\Helper\ParamSuffixer;
use Opencart\System\Library\BluePayment\Provider\ServiceCredentialsProvider;
use Opencart\System\Library\BluePayment\Service\Itn\Itn;
use BlueMedia\OnlinePayments\Util\Formatter;
use Psr\Log\LogLevel;
use BlueMedia\OnlinePayments\Gateway;

class Bluepayment extends \Opencart\System\Engine\Controller
{
	protected BluepaymentDictionary $dictionary;
	protected ServiceCredentialsProvider $serviceCredentialsProvider;
	protected Logger $logger;
	protected ParamSuffixer $paramSuffixer;

	public function __construct($registry)
	{
		parent::__construct($registry);

		require_once DIR_EXTENSION . 'bluepayment/system/library/bluepayment/index.php';
		require_once DIR_EXTENSION . 'bluepayment/system/library/bluemedia-sdk-php/index.php';

		$this->dictionary = LibraryLoader::loadBluepaymentLibrary($this->registry, 'BluePayment/Dictionary/BluepaymentDictionary', $registry);
		$this->serviceCredentialsProvider = LibraryLoader::loadBluepaymentLibrary($this->registry, 'BluePayment/Provider/ServiceCredentialsProvider', $registry);
		$this->logger = LibraryLoader::loadBluepaymentLibrary($this->registry, 'BluePayment/Helper/Logger', $registry);
		$this->paramSuffixer = LibraryLoader::loadBluepaymentLibrary($this->registry, 'BluePayment/Helper/ParamSuffixer', $registry);

		$this->load->language('extension/bluepayment/payment/bluepayment');
		$this->load->model('checkout/order');
	}

	public function index(): string
	{
		$viewData = [
			'text_button_checkout' => $this->language->get('text_button_checkout'),
			'text_information_redirect' => $this->language->get('text_information_redirect'),
			'text_information_payment_regulations' => $this->language->get('text_information_payment_regulations'),
			'start_transaction_uri' => $this->dictionary->getStartTransactionUri(),
			'language' => $this->config->get('config_language'),
		];

		if (isset($this->session->data['payment_method'])) {
			$paymentMethod = explode('.', $this->session->data['payment_method']['code'] ?? '');
			if (count($paymentMethod) === 2) {
				$gatewayName = $paymentMethod[1];

				$gatewayId = false;
				switch ($gatewayName) {
					case 'bluepayment_visa':
						$gatewayId = \BlueMedia\OnlinePayments\Model\Gateway::GATEWAY_ID_VISA_MOBILE;
						break;
				}

				if ($gatewayId) {
					$viewData['gateway_id'] = $gatewayId;
				}
			}
		}

		return $this->load->view('extension/bluepayment/payment/bluepayment', $viewData);
	}

	public function processCheckout(): void
	{
		/** @var TransactionBuilder $transactionBuilder */
		$transactionBuilder = LibraryLoader::loadBluepaymentLibrary($this->registry, 'BluePayment/Builder/TransactionBuilder', $this->registry);

		$json = [];

		if (isset($this->session->data['order_id'])) {
			$this->load->model('checkout/order');

			$orderInfo = $this->model_checkout_order->getOrder($this->session->data['order_id']);

			if (!$orderInfo) {
				$json['redirect'] = $this->url->link('checkout/failure', 'language=' . $this->config->get('config_language'), true);

				unset($this->session->data['order_id']);
			}
		} else {
			$json['error'] = $this->language->get('error_order');
		}

		if (!isset($this->session->data['payment_method']) || strstr($orderInfo['payment_method']['code'], '.', true) != 'bluepayment') {
			$json['error'] = $this->language->get('error_payment_method');
		}

		if (!$json) {
			try {
				$credentials = $this->serviceCredentialsProvider->getCurrencyServiceCredentials();

				$gateway = new Gateway(
					$credentials->getServiceId(),
					$credentials->getSharedKey(),
					$this->getGatewayMode()
				);

				$transactionData = $transactionBuilder->build(
					$orderInfo,
					$credentials->getServiceId(),
					$this->request->post
				);

				$this->model_checkout_order->addHistory(
					$this->session->data['order_id'],
					$this->config->get('payment_bluepayment_status_pending'),
					$this->language->get('text_history_payment_pending')
				);

				$result = $gateway->doInitTransaction($transactionData);

				$redirectUrl = property_exists($result, 'redirecturl') ? (string)$result->redirecturl : null;

				// Clear cart and session data if correctly initialized transaction - user not always returning to TYP page, so we need to remove on this step
				if (isset($this->session->data['order_id'])) {
					$this->cart->clear();

					unset($this->session->data['order_id']);
					unset($this->session->data['payment_method']);
					unset($this->session->data['payment_methods']);
					unset($this->session->data['shipping_method']);
					unset($this->session->data['shipping_methods']);
					unset($this->session->data['comment']);
					unset($this->session->data['agree']);
					unset($this->session->data['coupon']);
					unset($this->session->data['reward']);
				}

				$json['redirect'] = $redirectUrl;
			} catch (\Throwable $e) {
				$this->logger->log(
					LogLevel::WARNING,
					'Exception in ' . __METHOD__,
					[
						'Order ID' => $this->session->data['order_id'],
						'data' => $e
					]
				);

				$json['redirect'] = $this->url->link('checkout/failure', 'language=' . $this->config->get('config_language'), true);
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function paymentReturn(): void
	{
		$this->response->redirect($this->url->link('checkout/success', '', true));
	}

	private function getGatewayMode(): string
	{
		return (int) $this->config->get('payment_bluepayment_test_mode') === 1
			? Gateway::MODE_SANDBOX
			: Gateway::MODE_LIVE;
	}

	public function processItn(): void
	{
		$orderId = null;

		try {
			/** @var ItnDataBuilder $builder */
			$builder = LibraryLoader::loadBluepaymentLibrary($this->registry, 'BluePayment/Builder/ItnDataBuilder', $this->registry);
			$xml = $builder->parse($_POST['transactions'] ?? null);
			$signedFields = $builder->build($xml);
			$transaction = Transformer::toModel($xml);
			$gateway = $this->createItnGateway($transaction->getCurrency(), (string)$xml->serviceID);

			// The SDK verifies the signature here. Send the confirmation only after handling the order.
			$response = $gateway->doItnInResponse($transaction, true, $signedFields);

			$orderId = $this->paramSuffixer->removeSuffix($transaction->getOrderId());
			$order = $this->getValidatedOrder($orderId, $transaction);
			$this->handlePaymentStatus($transaction->getPaymentStatus(), $order);

			$this->logger->log(LogLevel::INFO, 'ITN response in ' . __METHOD__, ['Order ID' => $orderId]);
			$this->response->addHeader('Content-Type: application/xml');
			$this->response->setOutput($response);
		} catch (\Throwable $e) {
			$this->logger->log(LogLevel::WARNING, 'Exception in ' . __METHOD__, [
				'Order ID' => $orderId,
				'reason' => $e->getMessage()
			]);
			http_response_code(400);
			$this->response->setOutput('');
		}
	}

	private function createItnGateway($currency, $serviceId): Gateway
	{
		if ($currency === '') {
			throw new \InvalidArgumentException('Missing ITN currency.');
		}

		$credentials = $this->serviceCredentialsProvider->getCurrencyServiceCredentials($currency);
		if ((string)$credentials->getServiceId() !== $serviceId) {
			throw new \InvalidArgumentException('Invalid ITN service.');
		}

		return new Gateway($credentials->getServiceId(), $credentials->getSharedKey(), $this->getGatewayMode());
	}

	private function getValidatedOrder($orderId, ItnIn $transaction): array
	{
		$order = $this->model_checkout_order->getOrder($orderId);
		if (!$order || (int)$order['order_status_id'] <= 0 || (string)$order['order_id'] !== $orderId) {
			throw new \InvalidArgumentException('Invalid ITN order.');
		}

		if ($order['currency_code'] !== $transaction->getCurrency() || $order['currency_value'] <= 0) {
			throw new \InvalidArgumentException('ITN currency mismatch.');
		}

		$amount = $this->currency->format($order['total'], $order['currency_code'], $order['currency_value'], false);
		if ($amount <= 0 || Formatter::formatAmount($amount) !== $transaction->getAmount()) {
			throw new \InvalidArgumentException('ITN amount mismatch.');
		}

		return $order;
	}

	private function handlePaymentStatus($status, array $order): void
	{
		LibraryLoader::loadBluepaymentLibrary($this->registry, 'BluePayment/Service/Itn/Result/Result', $this->registry);
		/** @var Itn $itn */
		$itn = LibraryLoader::loadBluepaymentLibrary($this->registry, 'BluePayment/Service/Itn/Itn', $this->registry);

		foreach (['Failure', 'Success', 'Pending'] as $name) {
			$itn->addResult(LibraryLoader::loadBluepaymentLibrary($this->registry, 'BluePayment/Service/Itn/Result/' . $name, $this->registry));
		}

		$itn->handle($status, (int)$order['order_id'], (int)$order['order_status_id']);
	}
}
