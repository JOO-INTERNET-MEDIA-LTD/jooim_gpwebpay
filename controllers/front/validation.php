<?php
class Jooim_GpwebpayValidationModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function postProcess()
    {
        $params = $this->getGatewayParams();
        $number = $params['ORDERNUMBER'] ?? null;
        if (!is_string($number) || !preg_match('/\A[0-9]{1,15}\z/', $number)
            || !is_string($params['PRCODE'] ?? null) || !is_string($params['SRCODE'] ?? null)) {
            http_response_code(400);
            return;
        }
        $payment = GpwebpayRepository::getByOrderNumber($number);
        if (!$payment || (int) $payment['id_shop'] !== (int) $this->context->shop->id) {
            http_response_code(400);
            return;
        }
        $order = new Order((int) $payment['id_order']);
        $currency = new Currency((int) $order->id_currency);
        if (!GpwebpayRetry::matches($this->module, $order, $currency, $payment, (int) $this->context->shop->id)) {
            http_response_code(400);
            return;
        }
        $client = new GpwebpayClient($this->module);
        $verification = $client->verifyHttpResponseDetailed($params, (string) Configuration::get('DM_GPWEBPAY_MERCHANT_NUMBER'));
        if (!$verification['verified']) {
            GpwebpayRepository::log('warning', 'Return signature verification failed', [], (int) $order->id, $number);
            http_response_code(400);
            return;
        }

        if ($params['PRCODE'] === '0' && $params['SRCODE'] === '0') {
            $status = (int) Configuration::get('DM_GPWEBPAY_DEPOSIT_FLAG') === 1 ? 'paid' : 'authorized';
        } elseif (in_array($params['PRCODE'], ['14', '20'], true)) {
            // Duplicate or out-of-state CREATE_ORDER responses do not confirm a declined payment.
            $status = 'pending';
        } else {
            $status = 'failed';
        }
        if (GpwebpayResult::apply($this->module, $this->context, (int) $order->id, $number, $status, [
            'prcode' => substr($params['PRCODE'], 0, 16),
            'srcode' => substr($params['SRCODE'], 0, 16),
            'result_text' => isset($params['RESULTTEXT']) ? Tools::substr((string) $params['RESULTTEXT'], 0, 255) : null,
        ]) === null) {
            http_response_code(503);
            return;
        }
        Tools::redirect($this->context->link->getPageLink('order-confirmation', true, (int) $order->id_lang, [
            'id_cart' => (int) $order->id_cart, 'id_module' => (int) $this->module->id,
            'id_order' => (int) $order->id, 'key' => $order->secure_key,
        ]));
    }

    private function getGatewayParams(): array
    {
        $params = [];
        if (!empty($_SERVER['QUERY_STRING'])) {
            parse_str($_SERVER['QUERY_STRING'], $params);
        }
        $params = array_merge($params, $_POST);
        foreach (['DIGEST', 'DIGEST1'] as $field) {
            if (is_string($params[$field] ?? null)) {
                $params[$field] = str_replace(' ', '+', $params[$field]);
            }
        }
        return $params;
    }
}
