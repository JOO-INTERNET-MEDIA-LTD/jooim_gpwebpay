<?php
class Jooim_GpwebpayRepeatModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function initContent()
    {
        parent::initContent();
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');

        $id = Tools::getValue('id_order');
        $key = Tools::getValue('key');
        $shop = (int) $this->context->shop->id;
        if (!$this->module->active || !is_scalar($id) || !ctype_digit((string) $id) || !is_string($key)) {
            $this->showUnavailable();
            return;
        }
        $order = new Order((int) $id);
        if (!Validate::isLoadedObject($order) || (int) $order->id_shop !== $shop
            || $order->module !== $this->module->name || !GpwebpayRetry::hasAccess($order, $key)) {
            $this->showUnavailable();
            return;
        }
        $currency = new Currency((int) $order->id_currency);
        $latest = GpwebpayRetry::failedPayment($this->module, $order, $currency, $shop);
        if (!$latest || !$this->module->canRepeatPayment($order)) {
            $this->showUnavailable();
            return;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->context->smarty->assign([
                'repeat_url' => GpwebpayRetry::link($this->context->link, $this->module->name, $order),
                'repeat_attempt' => $latest['order_number'],
            ]);
            $this->setTemplate('module:jooim_gpwebpay/views/templates/front/repeat.tpl');
            return;
        }
        $attempt = $_POST['gpwebpay_attempt'] ?? null;
        try {
            $gateway = GpwebpayRepository::withOrderLock((int) $order->id, function () use ($order, $currency, $shop, $attempt) {
                $current = new Order((int) $order->id);
                $previous = GpwebpayRetry::failedPayment($this->module, $current, $currency, $shop);
                if (!$previous || $attempt !== $previous['order_number'] || !$this->module->canRepeatPayment($current)) {
                    return null;
                }
                $customer = new Customer((int) $current->id_customer);
                if (!Validate::isLoadedObject($customer)) {
                    return null;
                }
                return GpwebpayGatewayRequest::create($this->module, $this->context->link, $current, $customer, $currency,
                    (int) $previous['amount'], GpwebpayRetry::newNumber(), new Language((int) $current->id_lang));
            });
        } catch (Exception $exception) {
            GpwebpayRepository::log('warning', 'Payment retry could not be started', [], (int) $order->id);
            $gateway = null;
        }
        if (!$gateway) {
            $this->showUnavailable();
            return;
        }
        $this->context->smarty->assign($gateway);
        $this->setTemplate('module:jooim_gpwebpay/views/templates/front/redirect.tpl');
    }

    private function showUnavailable(): void
    {
        http_response_code(404);
        $this->setTemplate('module:jooim_gpwebpay/views/templates/front/repeat.tpl');
    }
}
