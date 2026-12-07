<?php
class Jooim_GpwebpayCronModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    public function initContent()
    {
        header('Content-Type: application/json');
        if (Tools::getValue('token') !== Configuration::get('DM_GPWEBPAY_CRON_TOKEN')) { http_response_code(403); die(json_encode(array('error'=>'forbidden'))); }
        $client = new GpwebpayClient($this->module); $checked = 0; $updated = 0; $errors = array();
        foreach (GpwebpayRepository::getPending(20, (int) $this->context->shop->id) as $payment) {
            try {
                $r = $client->getPaymentStatus($payment['order_number']); $checked++;
                if ($client->isWsSuccessful($r)) {
                    $state = (int) $r['parsed']['state'];
                    $status = in_array($state, [7, 8, 9], true) ? 'paid'
                        : (in_array($state, [5, 6, 10], true) ? 'failed' : 'pending');
                    if (GpwebpayResult::apply($this->module, $this->context, (int) $payment['id_order'], $payment['order_number'], $status)) {
                        $updated++;
                    }
                }
            } catch (Exception $e) { $errors[] = 'Payment reconciliation failed.'; GpwebpayRepository::log('error', 'Payment reconciliation failed', [],(int)$payment['id_order'],$payment['order_number']); }
        }
        die(json_encode(array('checked'=>$checked,'updated'=>$updated,'errors'=>$errors)));
    }
}
