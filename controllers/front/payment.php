<?php
class Jooim_GpwebpayPaymentModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public function postProcess()
    {
        $cart = $this->context->cart;
        if (!$cart || !$cart->id || !$cart->id_customer || !$this->module->active) { Tools::redirect('index.php?controller=order&step=1'); }
        if (!$this->module->checkCurrency($cart)) { Tools::redirect('index.php?controller=order&step=3'); }
        $customer = new Customer((int)$cart->id_customer);
        if (!Validate::isLoadedObject($customer)) { Tools::redirect('index.php?controller=order&step=1'); }
        $currency = new Currency((int)$cart->id_currency);
        $total = (float)$cart->getOrderTotal(true, Cart::BOTH);
        $pending = (int)Configuration::get('DM_GPWEBPAY_OS_PENDING');
        if (!$this->module->validateOrder((int)$cart->id, $pending, $total, $this->module->displayName, null, array(), (int)$currency->id, false, $customer->secure_key)) {
            http_response_code(503);
            return;
        }
        $order = new Order((int)$this->module->currentOrder);
        try {
            $gateway = GpwebpayGatewayRequest::create($this->module, $this->context->link, $order, $customer, $currency,
                $this->module->amountToMinor($total, $currency), $this->module->createOrderNumber((int) $cart->id), $this->context->language);
        } catch (Exception $exception) {
            http_response_code(503);
            return;
        }
        $this->context->smarty->assign($gateway);
        $this->setTemplate('module:jooim_gpwebpay/views/templates/front/redirect.tpl');
    }
}
