<?php

/*
 * Since 2007 PayPal
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 *  versions in the future. If you wish to customize PrestaShop for your
 *  needs please refer to http://www.prestashop.com for more information.
 *
 *  @author Since 2007 PayPal
 *  @author 202 ecommerce <tech@202-ecommerce.com>
 *  @license http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 *  @copyright PayPal
 *
 */

namespace PaypalAddons\classes;

use Customer;
use PaypalAddons\classes\API\Model\VaultInfo;
use PaypalAddons\classes\API\Model\WebhookPatch;
use PaypalAddons\classes\API\PaypalApiManager;
use PaypalAddons\classes\API\PaypalVaultApiManagerInterface;
use PaypalAddons\classes\API\Response\Error;
use PaypalAddons\classes\API\Response\Response;
use PaypalAddons\classes\API\Response\ResponseGenerateIdToken;
use PaypalAddons\classes\API\Response\ResponseOrderCapture;
use PaypalAddons\classes\API\Response\ResponseOrderGet;
use PaypalAddons\classes\API\Response\ResponseOrderRefund;
use PaypalAddons\classes\API\Response\ResponseVaultPaymentToken;
use PaypalAddons\classes\Constants\Vaulting;
use PaypalAddons\classes\Exception\PayerActionRequired;
use PaypalAddons\classes\PUI\SignupLink;
use PaypalAddons\classes\Shortcut\ShortcutCart;
use PaypalAddons\classes\Shortcut\ShortcutConfiguration;
use PaypalAddons\classes\Shortcut\ShortcutProduct;
use PaypalAddons\classes\Shortcut\ShortcutSignup;
use PaypalAddons\classes\Vaulting\VaultingFunctionality;
use PaypalAddons\classes\Webhook\WebhookOption;
use PaypalAddons\services\Checker;
use PaypalAddons\services\Order\RefundAmountCalculator;
use PaypalAddons\services\PaypalContext;
use PaypalAddons\services\ServicePaypalVaulting;
use PaypalAddons\services\StatusMapping;
use PaypalPPBTlib\AbstractMethod;

if (!defined('_PS_VERSION_')) {
    exit;
}

abstract class AbstractMethodPaypal extends AbstractMethod
{
    const AUTHORIZE = 'AUTHORIZE';
    const SALE = 'CAPTURE';
    /** @var bool */
    protected $isSandbox;

    /** @var array */
    public $errors = [];

    /** @var WhiteList\WhiteListService */
    protected $whiteListService;

    /** @var PaypalApiManager */
    protected $paypalApiManager;

    /** @var string */
    protected $cartTrace;
    /** @var \PayPal */
    protected $module;

    public function __construct()
    {
        /* @phpstan-ignore-next-line */
        $this->module = \Module::getInstanceByName('paypal');
    }

    /**
     * @param string $method
     *
     * @return \MethodEC|\MethodPPP|\MethodMB
     *
     * @throws \Exception
     */
    public static function load($method = null)
    {
        if ($method == null) {
            $countryDefault = new \Country((int) \Configuration::get('PS_COUNTRY_DEFAULT'));

            switch ($countryDefault->iso_code) {
                case 'DE':
                    $method = 'PPP';
                    break;
                case 'BR':
                    $method = 'MB';
                    break;
                case 'MX':
                    $method = 'MB';
                    break;
                default:
                    $method = 'EC';
            }
        }

        if (preg_match('/^[a-zA-Z0-9_-]+$/', $method) && file_exists(_PS_MODULE_DIR_ . 'paypal/classes/Method' . $method . '.php')) {
            include_once _PS_MODULE_DIR_ . 'paypal/classes/Method' . $method . '.php';
            $method_class = 'Method' . $method;

            return new $method_class();
        }

        throw new \Exception('Invalid method: ' . $method);
    }

    /**
     * @return bool
     */
    public function isSandbox()
    {
        if ($this->isSandbox !== null) {
            return $this->isSandbox;
        }

        $this->isSandbox = (bool) \Configuration::get('PAYPAL_SANDBOX');

        return $this->isSandbox;
    }

    public function setSandbox($isSandbox)
    {
        $this->isSandbox = (bool) $isSandbox;

        return $this;
    }

    /**
     * @return API\Response\ResponseOrderCreate
     *
     * @throws \Exception
     */
    public function init()
    {
        if ($this->isConfigured() == false) {
            throw new \Exception('Module is not configured');
        }

        /** @var API\Response\ResponseOrderCreate $response */
        $response = $this->paypalApiManager->getOrderRequest()->execute();

        if ($response->isSuccess() == false) {
            throw new \Exception($response->getError()->getMessage());
        }

        $this->setPaymentId($response->getPaymentId());
        $this->updateCartTrace(\Context::getContext()->cart, $response->getPaymentId());

        return $response;
    }

    /**
     * @return API\Response\ResponseConfirmationPaymentSource
     *
     * @throws \Exception
     */
    public function initApm($method)
    {
        PaypalContext::getContext()->set('processing_instruction', 'ORDER_COMPLETE_ON_PAYMENT_APPROVAL');
        $response = $this->init();
        $confirmation = $this->paypalApiManager->getConfirmPaymentSourceRequest($response->getPaymentId(), $method)->execute();

        if ($confirmation->isSuccess() == false) {
            throw new \Exception($response->getError()->getMessage());
        }

        return $confirmation;
    }

    public function getVaultPaymentToken($vaultId)
    {
        /** @var ResponseVaultPaymentToken $response */
        $response = $this->paypalApiManager->getVaultPaymentTokenRequest($vaultId)->execute();

        if (false === $response->isSuccess()) {
            return null;
        }

        return $response;
    }

    public function deleteVaultPaymentToken($vaultId)
    {
        /** @var Response $response */
        $response = $this->paypalApiManager->getDeleteVaultPaymentTokenRequest($vaultId)->execute();

        return $response->isSuccess();
    }

    public function generateVaultUserIdToken($paypalCustomerId)
    {
        /** @var ResponseGenerateIdToken $response */
        $response = $this->paypalApiManager->getGenerateIdTokenRequest($paypalCustomerId)->execute();

        if (false === $response->isSuccess()) {
            return null;
        }

        return $response->getIdToken();
    }

    /**
     * @return void
     *
     * @throws \Exception
     */
    public function validation()
    {
        $context = \Context::getContext();
        $cart = $context->cart;
        /* @phpstan-ignore-next-line */
        $customer = new \Customer($cart->id_customer);
        $vaultingFunctionality = $this->initVaultingFunctionality();
        $module = \Module::getInstanceByName('paypal');

        if (!\Validate::isLoadedObject($customer)) {
            throw new PaypalException(PaypalException::INVALID_CUSTOMER, $module->l('Customer is not found', 'AbstractMethodPaypal'));
        }
        if (empty($this->getPaymentId())) {
            throw new PaypalException(PaypalException::ARGUMENT_MISSING, $module->l('Payment ID isn\'t setted', 'AbstractMethodPaypal'));
        }
        if (false === $this->isCorrectCart($cart, $this->getPaymentId())) {
            throw new PaypalException(PaypalException::CART_CHANGED, $module->l('The elements in the shopping cart were changed. Please try to pay again.', 'AbstractMethodPaypal'));
        }
        if (\PaypalOrder::paymentExists($this->getPaymentId())) {
            throw new PaypalException(PaypalException::PAYMENT_EXISTS, $module->l('Payment exists.', 'AbstractMethodPaypal'));
        }
        if (false === $this->initChecker()->isProductsAvailable($cart)) {
            throw new PaypalException(PaypalException::PRODUCT_UNAVAILABLE, sprintf($module->l('Cart with id %d contains products unavailable. Cannot capture the order.', 'AbstractMethodPaypal'), (int) $cart->id));
        }

        $response = $this->completePayment();

        if ($response->isSuccess() === false) {
            if ($response->getError()->getCode() === PaypalException::PAYER_ACTION_REQUIRED) {
                if ($response->getPayerAction()) {
                    throw new PayerActionRequired($response->getPayerAction(), 'Payer action required', PaypalException::PAYER_ACTION_REQUIRED);
                }
            }
            throw new \Exception($response->getError()->getMessage(), $response->getError()->getCode());
        }

        if ($vaultingFunctionality->isAvailable() && $vaultingFunctionality->isEnabled()) {
            if ($response->getVaultInfo()) {
                $this->saveVault((int) $customer->id, $response->getVaultInfo());
            }
        }

        $this->setDetailsTransaction($response);
        $currency = $context->currency;
        $total = $response->getTotalPaid();
        /** @var \PayPal $paypal */
        $paypal = \Module::getInstanceByName($this->name);
        $order_state = $this->getOrderStatus($response->getStatus());
        $paypal->validateOrder(
            $cart->id,
            $order_state,
            $total,
            $this->getPaymentMethod(),
            null,
            $this->getDetailsTransaction(),
            (int) $currency->id,
            false,
            $customer->secure_key
        );
    }

    /**
     * @return ResponseOrderCapture
     */
    protected function completePayment()
    {
        /** @var ResponseOrderGet $getOrderResponse */
        $getOrderResponse = $this->paypalApiManager->getOrderGetRequest($this->getPaymentId())->execute();
        $response = new ResponseOrderCapture();
        $scaState = null;

        if ($getOrderResponse->isSuccess() === false) {
            $error = new Error();
            $error
                ->setErrorCode(PaypalException::PAYMENT_ID_INVALID)
                ->setMessage('Payment ID is invalid');
            $response->setError($error)->setSuccess(false);
            $response->setScaState(\PayPal::SCA_STATE_FAILED);

            return $response;
        }
        if ($getOrderResponse->getStatus() === \PayPal::PAYPAL_ISSUE_PAYER_ACTION_REQUIRED) {
            $response->setPayerAction($getOrderResponse->getLink('payer-action'));
            $response->setError(
                (new Error())->setErrorCode(PaypalException::PAYER_ACTION_REQUIRED)
            );
            $response->setSuccess(false);

            return $response;
        }
        // Make sure that the order is eligible for capture when the buyer was passed by security customer authentication
        if (!empty($getOrderResponse->getData()->result->payment_source->card->authentication_result)) {
            $authResult = $getOrderResponse->getData()->result->payment_source->card->authentication_result;
            $isSuccessSCA = false;

            if (!empty($authResult->liability_shift)) {
                if ($authResult->liability_shift === \PayPal::SCA_LIABILITY_SHIFT_POSSIBLE) {
                    $isSuccessSCA = true;
                    $scaState = \PayPal::SCA_STATE_SUCCESS;
                    $response->setScaState(\PayPal::SCA_STATE_SUCCESS);
                }
                if ($authResult->liability_shift === \PayPal::SCA_LIABILITY_SHIFT_NO) {
                    /* @phpstan-ignore-next-line */
                    if (!empty($authResult->three_d_secure->enrollment_status)) {
                        $isSuccessSCA = in_array(
                            $authResult->three_d_secure->enrollment_status,
                            [
                                \PayPal::SCA_BANK_NOT_READY,
                                \PayPal::SCA_UNAVAILABLE,
                                \PayPal::SCA_BYPASSED,
                            ]
                        );

                        if ($isSuccessSCA) {
                            $scaState = \PayPal::SCA_STATE_NOT_PASSED;
                            $response->setScaState(\PayPal::SCA_STATE_NOT_PASSED);
                        }
                    }
                }
            }

            if ($isSuccessSCA === false) {
                $error = new Error();
                $error
                    ->setErrorCode(PaypalException::SCA_FAIL)
                    ->setMessage('3DS verification is failed');
                $response->setError($error)->setSuccess(false);
                $response->setScaState(\PayPal::SCA_STATE_FAILED);

                return $response;
            }
        } else {
            $scaState = \PayPal::SCA_STATE_UNKNOWN;
        }

        if ($this instanceof \MethodMB || $getOrderResponse->getStatus() !== 'COMPLETED') {
            if ($this->getIntent() == 'CAPTURE') {
                $response = $this->paypalApiManager->getOrderCaptureRequest($this->getPaymentId())->execute();
            } else {
                $response = $this->paypalApiManager->getOrderAuthorizeRequest($this->getPaymentId())->execute();
            }

            if ($response->isSuccess() === false) {
                $getOrderResponse = $this->paypalApiManager->getOrderGetRequest($this->getPaymentId())->execute();

                if ($getOrderResponse->isSuccess() && $getOrderResponse->getStatus() === 'COMPLETED') {
                    $response = $this->getResponseFromCompletedOrder($getOrderResponse);
                }
            }
        } else {
            $response = $this->getResponseFromCompletedOrder($getOrderResponse);
        }
        if ($response->isSuccess() === false) {
            return $response;
        }

        $response->setScaState($scaState);

        if ($this->getIntent() == self::SALE) {
            if (empty($response->getData()->result->purchase_units[0]->payments->captures)) {
                $error = new Error();
                $error
                    ->setErrorCode(PaypalException::CAPTURE_FAIL)
                    ->setMessage('Failed to capture payment');
                $response->setError($error)->setSuccess(false);

                return $response;
            }

            foreach ($response->getData()->result->purchase_units[0]->payments->captures as $capture) {
                if (false === in_array($capture->status, [\PayPal::CAPTURE_STATUS_COMPLETED, \PayPal::CAPTURE_STATUS_PENDING])) {
                    $error = new Error();
                    $error
                        ->setErrorCode(PaypalException::CAPTURE_FAIL)
                        ->setMessage('Failed to capture payment');
                    $response->setError($error)->setSuccess(false);

                    return $response;
                }
                if ($capture->status === \PayPal::CAPTURE_STATUS_PENDING) {
                    $response->setStatus(\PayPal::CAPTURE_STATUS_PENDING);
                }
            }
        }

        return $response;
    }

    /**
     * @param ResponseOrderGet $getOrderResponse
     *
     * @return ResponseOrderCapture
     */
    protected function getResponseFromCompletedOrder(ResponseOrderGet $getOrderResponse)
    {
        $response = new ResponseOrderCapture();
        $response->setSuccess(true)
            ->setData($getOrderResponse->getData())
            ->setPaymentId($this->getPaymentId())
            ->setTransactionId($getOrderResponse->getTransactionId())
            ->setCurrency($getOrderResponse->getPurchaseUnit()->getCurrency())
            ->setCapture($this->getIntent() !== 'CAPTURE')
            ->setTotalPaid($getOrderResponse->getPurchaseUnit()->getAmount())
            ->setStatus($getOrderResponse->getStatus())
            ->setPaymentMethod($getOrderResponse->getPaymentMethod())
            ->setPaymentTool($getOrderResponse->getPaymentTool())
            ->setMethod($getOrderResponse->getMethod())
            ->setDateTransaction($getOrderResponse->getDateTransaction());

        return $response;
    }

    /**
     * @param ResponseOrderCapture $data
     *
     * @return void
     */
    public function setDetailsTransaction($data)
    {
        $transaction_detail = [
            'method' => $data->getMethod(),
            'currency' => $data->getCurrency(),
            'payment_status' => $data->getStatus(),
            'payment_method' => $data->getPaymentMethod(),
            'id_payment' => pSQL($data->getPaymentId()),
            'payment_tool' => $data->getPaymentTool(),
            'date_transaction' => $data->getDateTransaction()->format('Y-m-d H:i:s'),
            'transaction_id' => $data->getTransactionId(),
            'capture' => $data->isCapture(),
            'intent' => $this->getIntent(),
            'scaState' => $data->getScaState(),
        ];

        $this->transaction_detail = $transaction_detail;
    }

    /**
     * @param \PaypalOrder $orderPaypal
     *
     * @return ResponseOrderRefund
     */
    public function refund($orderPaypal)
    {
        /** @var ResponseOrderRefund $response */
        $response = $this->paypalApiManager->getOrderRefundRequest($orderPaypal)->execute();

        return $response;
    }

    /**
     * @param mixed $params
     *
     * @return ResponseOrderRefund
     */
    public function partialRefund($params)
    {
        $paypalOrder = \PaypalOrder::loadByOrderId($params['order']->id);
        $amount = $this->getRefundAmountCalculator()->calculate($params);

        return $response = $this->paypalApiManager->getOrderPartialRefundRequest($paypalOrder, $amount)->execute();
    }

    public function getRefundAmountCalculator()
    {
        return new RefundAmountCalculator();
    }

    /**
     * @return Response|bool
     */
    public function doOrderPatch()
    {
        if ($this->isConfigured() == false) {
            return false;
        }

        $this->updateCartTrace(\Context::getContext()->cart, $this->getPaymentId());

        return $this->paypalApiManager->getOrderPatchRequest($this->getPaymentId())->execute();
    }

    /**
     * @return ResponseOrderGet
     */
    public function getInfo($paymentId = null)
    {
        if ($paymentId === null) {
            $paymentId = $this->getPaymentId();
        }

        $response = $this->paypalApiManager->getOrderGetRequest($paymentId)->execute();

        return $response;
    }

    /**
     * Convert and format price
     *
     * @param float $price
     *
     * @return float|int|string
     */
    public function formatPrice($price, $isoCurrency = null, $convert = true)
    {
        $context = \Context::getContext();
        $context_currency = $context->currency;
        /** @var \PayPal $paypal */
        $paypal = \Module::getInstanceByName($this->name);
        /* @phpstan-ignore-next-line */
        if (\Validate::isLoadedObject($context_currency) && (!property_exists($context_currency, 'precision') || !is_null($context_currency->precision)) && $convert && $id_currency_to = $paypal->needConvert()) {
            /* @phpstan-ignore-next-line */
            $currency_to_convert = new \Currency($id_currency_to);
            $price = \Tools::convertPriceFull($price, $context_currency, $currency_to_convert);
        }

        return number_format($price, \PayPal::getDecimal($isoCurrency), '.', '');
    }

    /**
     * @param \PaypalLog $log
     *
     * @return string
     */
    public function getLinkToTransaction($log)
    {
        if ($log->sandbox) {
            $url = 'https://www.sandbox.paypal.com/activity/payment/';
        } else {
            $url = 'https://www.paypal.com/activity/payment/';
        }

        return $url . $log->id_transaction;
    }

    public function getBrandName()
    {
        return empty(\Configuration::get('PAYPAL_CONFIG_BRAND')) == false ? \Configuration::get('PAYPAL_CONFIG_BRAND') : \Configuration::get('PS_SHOP_NAME');
    }

    protected function getUrlOnboarding($sandbox = null)
    {
        if (is_null($sandbox)) {
            $sandbox = $this->isSandbox();
        }

        $urlLink = '';
        $vaultingFunctionality = $this->initVaultingFunctionality();

        if ($sandbox) {
            $urlLink .= 'https://www.sandbox.paypal.com/bizsignup/partner/entry?';
        } else {
            $urlLink .= 'https://www.paypal.com/bizsignup/partner/entry?';
        }

        $params = [
            'partnerClientId' => $sandbox ? \PayPal::PAYPAL_PARTNER_CLIENT_ID_SANDBOX : \PayPal::PAYPAL_PARTNER_CLIENT_ID_LIVE,
            'partnerId' => $sandbox ? \PayPal::PAYPAL_PARTNER_ID_SANDBOX : \PayPal::PAYPAL_PARTNER_ID_LIVE,
            'integrationType' => 'FO',
            'features' => 'PAYMENT,REFUND',
            'displayMode' => 'minibrowser',
            'sellerNonce' => $this->getSellerNonce($sandbox),
        ];
        $params['returnToPartnerUrl'] = \Context::getContext()->link->getAdminLink(
            'AdminPaypalConfiguration',
            true,
            [],
            [
                'action' => 'onboarding-completed',
                'sandbox' => $sandbox ? 1 : 0,
            ]
        );

        if ($vaultingFunctionality->isAvailable()) {
            $params['features'] = 'PAYMENT,REFUND,VAULT,BILLING_AGREEMENT';
            $params['product'] = 'EXPRESS_CHECKOUT';
            $params['secondaryProducts'] = 'advanced_vaulting';
            $params['capabilities'] = 'PAYPAL_WALLET_VAULTING_ADVANCED';
        }

        return $urlLink . http_build_query($params);
    }

    /**
     * @return string
     */
    public function getSellerNonce($isSandbox = null)
    {
        if (is_null($isSandbox)) {
            $isSandbox = $this->isSandbox();
        }

        if ($isSandbox) {
            $id = \PayPal::PAYPAL_PARTNER_ID_SANDBOX;
        } else {
            $id = \PayPal::PAYPAL_PARTNER_ID_LIVE;
        }

        $employeeMail = \Context::getContext()->employee->email;

        return hash('sha256', $id . $employeeMail);
    }

    /**
     * @return string
     */
    public function getUrlJsSdkLib($parameters = null)
    {
        /** @var \PayPal $paypal */
        $paypal = \Module::getInstanceByName($this->name);

        $params = [
            'client-id' => $this->getClientId($this->isSandbox()),
            'intent' => \Tools::strtolower($this->getIntent()),
            'currency' => $paypal->getPaymentCurrencyIso(),
            'locale' => str_replace('-', '_', \Context::getContext()->language->locale),
            'components' => 'buttons',
        ];

        if (false === empty($parameters)) {
            $params = array_merge($params, $parameters);
        }

        return 'https://www.paypal.com/sdk/js?' . http_build_query($params);
    }

    /** @return  string*/
    public function getLandingPage()
    {
        return 'LOGIN';
    }

    /**
     * @param int $sourcePage
     *
     * @return string
     */
    public function renderExpressCheckoutShortCut($sourcePage, $isWidget = false)
    {
        if ($sourcePage === ShortcutConfiguration::SOURCE_PAGE_PRODUCT) {
            $Shortcut = new ShortcutProduct(
                (int) \Tools::getValue('id_product'),
                (int) \Tools::getValue('id_product_attribute')
            );
        } elseif ($sourcePage === ShortcutConfiguration::SOURCE_PAGE_CART) {
            $Shortcut = new ShortcutCart();
        } elseif ($sourcePage === ShortcutConfiguration::SOURCE_PAGE_SIGNUP) {
            $Shortcut = new ShortcutSignup();
            $Shortcut->setIsWidget($isWidget);
        } else {
            return '';
        }

        return $Shortcut->render();
    }

    /**
     * @return bool
     */
    public function isCredentialsSetted($sandbox = null)
    {
        return $this->getClientId($sandbox) && $this->getSecret($sandbox);
    }

    /**
     * @param \Cart $cart
     * @param string $paymentId
     *
     * @return string
     */
    public function buildCartTrace(\Cart $cart, $paymentId)
    {
        $key = [];
        $products = $cart->getProducts();

        if (empty($products) === false) {
            foreach ($products as $product) {
                $key[] = implode(
                    '-',
                    [
                        $product['id_product'],
                        $product['id_product_attribute'],
                        $product['quantity'],
                    ]
                );
            }
        }

        if ($cart->id_carrier) {
            $key[] = $cart->id_carrier;
        }

        $key[] = $cart->id;

        try {
            $key[] = $cart->getOrderTotal(true, \Cart::BOTH);
        } catch (\Throwable $e) {
            \PrestaShopLogger::addLog('[PayPal] AbstractMethodPaypal::buildCartTrace(). Error: ' . $e->getMessage());
        }

        return hash('sha256', implode('_', $key));
    }

    /**
     * @param string $cartTrace
     *
     * @return AbstractMethodPaypal
     */
    public function setCartTrace($cartTrace)
    {
        $this->cartTrace = (string) $cartTrace;

        return $this;
    }

    /**
     * @return string
     */
    public function getCartTrace()
    {
        if ($this->cartTrace) {
            return $this->cartTrace;
        }

        return isset(\Context::getContext()->cookie->paypal_cart_trace) ? \Context::getContext()->cookie->paypal_cart_trace : '';
    }

    /**
     * @param \Cart $cart
     * @param string $paymentId
     *
     * @return void
     */
    public function updateCartTrace(\Cart $cart, $paymentId)
    {
        $cartTrace = $this->buildCartTrace($cart, $paymentId);
        $this->setCartTrace($cartTrace);
        \Context::getContext()->cookie->__set('paypal_cart_trace', $cartTrace);
        \Context::getContext()->cookie->write();
    }

    /**
     * @param \Cart $cart
     * @param string $paymentId
     *
     * @return bool
     */
    public function isCorrectCart(\Cart $cart, $paymentId)
    {
        return $this->getCartTrace() == $this->buildCartTrace($cart, $paymentId);
    }

    /**
     * @return int id of the order status
     **/
    public function getOrderStatus($captureState = \PayPal::CAPTURE_STATUS_PENDING)
    {
        if ($this->getStatusMapping()->isModeSale() == false) {
            return $this->getStatusMapping()->getWaitValidationStatus();
        }

        if ($captureState === \PayPal::CAPTURE_STATUS_COMPLETED) {
            return $this->getStatusMapping()->getAcceptedStatus();
        }

        return $this->getStatusMapping()->getWaitValidationStatus();
    }

    public function updateOrderTrackingInfo(\PaypalOrder $paypalOrder)
    {
        return $this->paypalApiManager->getUpdateTrackingInfoRequest($paypalOrder)->execute();
    }

    public function addOrderTrackingInfo(\PaypalOrder $paypalOrder)
    {
        return $this->paypalApiManager->getAddTrackingInfoRequest($paypalOrder)->execute();
    }

    protected function getWebhookOption()
    {
        return new WebhookOption();
    }

    protected function getStatusMapping()
    {
        return new StatusMapping();
    }

    public function getVarsForAccountForm()
    {
        $tplVars = [];
        $countryDefault = new \Country((int) \Configuration::get('PS_COUNTRY_DEFAULT'), \Context::getContext()->language->id);
        $actualSandboxMode = $this->isSandbox();

        $tplVars['mode'] = $actualSandboxMode ? 'SANDBOX' : 'LIVE';
        $tplVars['country_iso'] = strtoupper($countryDefault->iso_code);
        // Assign values for sandbox mode
        $this->setSandbox(true);
        $tplVars['paypal_clientid_sandbox'] = $this->getClientId();
        // The secret is never sent back to the browser; an empty field on save keeps the stored value
        $tplVars['paypal_secret_sandbox'] = '';
        $tplVars['has_secret_sandbox'] = (string) $this->getSecret() !== '';
        $tplVars['is_configured_sandbox'] = (int) $this->isConfigured();
        $tplVars['merchant_id_sandbox'] = $this->getMerchantId();

        if ($this instanceof PuiMethodInterface) {
            $tplVars['urlOnboarding_sandbox'] = $this->initSignUpLink()->get();
        } else {
            $tplVars['urlOnboarding_sandbox'] = $this->getUrlOnboarding();
        }
        // Assign values for live
        $this->setSandbox(false);
        $tplVars['paypal_clientid_live'] = $this->getClientId();
        // The secret is never sent back to the browser; an empty field on save keeps the stored value
        $tplVars['paypal_secret_live'] = '';
        $tplVars['has_secret_live'] = (string) $this->getSecret() !== '';
        $tplVars['is_configured_live'] = (int) $this->isConfigured();
        $tplVars['merchant_id_live'] = $this->getMerchantId();

        if ($this instanceof PuiMethodInterface) {
            $tplVars['urlOnboarding_live'] = $this->initSignUpLink()->get();
        } else {
            $tplVars['urlOnboarding_live'] = $this->getUrlOnboarding();
        }
        // Return actual mode
        $this->setSandbox($actualSandboxMode);

        return $tplVars;
    }

    protected function initSignUpLink()
    {
        return new SignupLink($this);
    }

    public function saveAccountForm($data = null)
    {
        if (isset($data['mode'])) {
            \Configuration::updateValue('PAYPAL_SANDBOX', $data['mode'] == 'SANDBOX');
        }

        foreach (['live' => false, 'sandbox' => true] as $suffix => $isSandbox) {
            if (!isset($data['paypal_clientid_' . $suffix]) || !isset($data['paypal_secret_' . $suffix])) {
                continue;
            }

            $this->setConfig([
                'clientId' => pSQL($data['paypal_clientid_' . $suffix]),
                'secret' => pSQL($this->resolvePostedSecret(
                    (string) $data['paypal_clientid_' . $suffix],
                    (string) $data['paypal_secret_' . $suffix],
                    $isSandbox
                )),
                'merchantId' => pSQL(isset($data['merchant_id_' . $suffix]) ? $data['merchant_id_' . $suffix] : ''),
                'isSandbox' => $isSandbox,
            ]);
        }

        // credentials may have changed without changing the client ID (e.g. a new secret), so always check them
        $this->refreshConnectionState(true, true);
        $this->refreshConnectionState(false, true);
    }

    /**
     * The secret is not rendered in the account form: an empty posted secret
     * means "keep the stored one", as long as the client ID is unchanged.
     *
     * @param string $postedClientId
     * @param string $postedSecret
     * @param bool $isSandbox
     *
     * @return string
     */
    protected function resolvePostedSecret($postedClientId, $postedSecret, $isSandbox)
    {
        if ($postedSecret !== '' || $postedClientId === '') {
            return $postedSecret;
        }

        if ($postedClientId !== (string) $this->getClientId($isSandbox)) {
            return '';
        }

        return (string) $this->getSecret($isSandbox);
    }

    protected function initVaultingFunctionality()
    {
        return new VaultingFunctionality();
    }

    protected function initPaypalVaultingService()
    {
        return new ServicePaypalVaulting();
    }

    /**
     * @return \PaypalVaulting|null
     */
    protected function saveVault($idCustomer, VaultInfo $vaultInfo)
    {
        $paypalVaultingService = $this->initPaypalVaultingService();

        if ($vaultInfo->getStatus() === Vaulting::STATUS_VAULTED) {
            return $paypalVaultingService->addVault((int) $idCustomer, $vaultInfo);
        }

        if ($vaultInfo->getStatus() !== Vaulting::STATUS_APPROVED) {
            return null;
        }

        if ($this->paypalApiManager instanceof PaypalVaultApiManagerInterface) {
            /** @var ResponseVaultPaymentToken $response */
            $response = $this->paypalApiManager->getGenerateVaultPaymentTokenRequest($vaultInfo->getSetupToken())->execute();

            if ($response->getVaultInfo() instanceof VaultInfo) {
                return $paypalVaultingService->addVault($idCustomer, $response->getVaultInfo());
            }
        }

        return null;
    }

    public function getWebhookEventList($params = [])
    {
        return $this->paypalApiManager->getWebhookEventList($params)->execute();
    }

    public function getWebhookEventDetail($id)
    {
        return $this->paypalApiManager->getWebhookEventDetail($id)->execute();
    }

    public function getWebhookList()
    {
        return $this->paypalApiManager->getWebhookList()->execute();
    }

    public function createWebhook($webhook = null)
    {
        return $this->paypalApiManager->createWebhook($webhook)->execute();
    }

    public function patchWebhook(WebhookPatch $patch)
    {
        return $this->paypalApiManager->patchWebhook($patch)->execute();
    }

    public function deleteWebhook($id)
    {
        return $this->paypalApiManager->deleteWebhook($id)->execute();
    }

    protected function initChecker()
    {
        return new Checker();
    }

    /** @return  string*/
    abstract public function getMerchantId();

    abstract public function setPaymentId($paymentId);

    /** @return  string*/
    abstract public function getPaymentId();

    /** @return  string*/
    abstract public function getClientId($sandbox = null);

    /** @return  string*/
    abstract public function getSecret($sandbox = null);

    /** @return  string*/
    abstract public function getReturnUrl();

    /** @return  string*/
    abstract public function getCancelUrl();

    /** @return  string*/
    abstract public function getPaypalPartnerId();

    /** @return  string*/
    abstract public function getIntent();

    /**
     * Tells whether credentials of the current mode (sandbox/live) were successfully checked.
     * Never calls the PayPal API: it only reads the result stored by checkCredentials(),
     * which is bound to the client ID it was made with.
     * Checks are performed from the back office only (see refreshConnectionState()).
     *
     * @return bool
     */
    public function isConfigured()
    {
        if (false == $this->whiteListService->isEligibleContext()) {
            return false;
        }

        if ($this->isCredentialsSetted() === false) {
            return false;
        }

        $state = $this->getConnectionState();

        if ($state !== null) {
            return (bool) $state['status'];
        }

        return $this->isConfiguredLegacy();
    }

    /**
     * Requests an access token with credentials of the current mode and stores the result.
     * Credentials are never removed on failure: a failed check may be caused by a network error or a rate limit.
     * Must be called from the back office only.
     *
     * @return bool
     */
    public function checkCredentials()
    {
        if ($this->isCredentialsSetted() === false) {
            $this->resetConnectionState();

            return false;
        }

        $response = $this->paypalApiManager->getAccessTokenRequest()->execute();
        $this->saveConnectionState($response->isSuccess());

        if ($response->isSuccess() === false && $response->getError()) {
            $this->errors[] = $response->getError()->getMessage();
        }

        return (bool) $response->isSuccess();
    }

    /**
     * Checks credentials of the given mode unless they were already successfully checked.
     * Must be called from the back office only.
     *
     * @param bool $sandbox
     * @param bool $force check even if the credentials were already successfully checked
     *
     * @return bool
     */
    public function refreshConnectionState($sandbox, $force = false)
    {
        $actualSandboxMode = $this->isSandbox();
        $this->setSandbox($sandbox);

        try {
            if ($this->isCredentialsSetted() === false) {
                $this->resetConnectionState();
                $result = false;
            } else {
                $state = $this->getConnectionState();
                $result = !$force && $state !== null && $state['status'] ? true : $this->checkCredentials();
            }
        } finally {
            $this->setSandbox($actualSandboxMode);
        }

        return $result;
    }

    /**
     * Status stored by module versions which had one connection flag for both modes.
     * Used until the first check made by this version, so a module upgrade does not disable payments.
     *
     * @return bool
     */
    protected function isConfiguredLegacy()
    {
        return (bool) \Configuration::get($this->getLegacyConnectionConfigKey());
    }

    /**
     * @return string
     */
    protected function getLegacyConnectionConfigKey()
    {
        return 'PAYPAL_CONNECTION_' . $this->getConnectionMethodCode() . '_CONFIGURED';
    }

    /**
     * @return string EC, MB, PPP
     */
    protected function getConnectionMethodCode()
    {
        $reflection = new \ReflectionClass($this);

        return strtoupper(preg_replace('/^Method/', '', $reflection->getShortName()));
    }

    /**
     * @param bool|null $sandbox
     *
     * @return string
     */
    protected function getConnectionConfigKey($sandbox = null)
    {
        if ($sandbox === null) {
            $sandbox = $this->isSandbox();
        }

        return 'PAYPAL_CONN_' . $this->getConnectionMethodCode() . ($sandbox ? '_SANDBOX' : '_LIVE');
    }

    /**
     * @param bool|null $sandbox
     *
     * @return array|null null if there is no check result for the actual client ID
     */
    protected function getConnectionState($sandbox = null)
    {
        $state = json_decode((string) \Configuration::get($this->getConnectionConfigKey($sandbox)), true);

        if (!is_array($state) || !isset($state['status'], $state['client_id'], $state['date'])) {
            return null;
        }

        if ((string) $state['client_id'] !== (string) $this->getClientId($sandbox)) {
            return null;
        }

        return $state;
    }

    /**
     * @param bool $status
     * @param bool|null $sandbox
     */
    protected function saveConnectionState($status, $sandbox = null)
    {
        \Configuration::updateValue(
            $this->getConnectionConfigKey($sandbox),
            json_encode([
                'status' => (bool) $status,
                'client_id' => (string) $this->getClientId($sandbox),
                'date' => time(),
            ])
        );
        // the shared flag of previous versions is replaced by per-mode results from now on
        \Configuration::deleteByName($this->getLegacyConnectionConfigKey());
    }

    /**
     * @param bool|null $sandbox
     */
    protected function resetConnectionState($sandbox = null)
    {
        \Configuration::deleteByName($this->getConnectionConfigKey($sandbox));
        \Configuration::deleteByName($this->getLegacyConnectionConfigKey());
    }

    abstract public function logOut($sandbox = null);
}
