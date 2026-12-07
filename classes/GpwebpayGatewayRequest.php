<?php
if (!defined('_PS_VERSION_')) { exit; }

final class GpwebpayGatewayRequest
{
    public static function create($module, Link $link, Order $order, Customer $customer, Currency $currency, int $amount, string $orderNumber, $language): array
    {
        $client = new GpwebpayClient($module);
        $returnUrl = $link->getModuleLink($module->name, 'validation', [], true, (int) $order->id_lang, (int) $order->id_shop);
        $params = array(
            'MERCHANTNUMBER'=>(string)Configuration::get('DM_GPWEBPAY_MERCHANT_NUMBER'),
            'OPERATION'=>'CREATE_ORDER',
            'ORDERNUMBER'=>$orderNumber,
            'AMOUNT'=>$amount,
            'CURRENCY'=>$currency->numeric_iso_code ?: self::isoToNumeric($currency->iso_code),
            'DEPOSITFLAG'=>(int)Configuration::get('DM_GPWEBPAY_DEPOSIT_FLAG'),
            'MERORDERNUM'=>$orderNumber,
            'URL'=>$returnUrl,
            'DESCRIPTION'=>self::ascii(Tools::substr('Order '.$order->reference, 0, 255)),
            'EMAIL'=>$customer->email,
            'REFERENCENUMBER'=>self::ascii(Tools::substr($order->reference, 0, 20)),
        );
        $payMethods = trim((string)Configuration::get('DM_GPWEBPAY_PAYMETHODS'));
        if ($payMethods !== '') { $params['PAYMETHODS'] = $payMethods; }
        $digestOrder = array('MERCHANTNUMBER','OPERATION','ORDERNUMBER','AMOUNT','CURRENCY','DEPOSITFLAG','MERORDERNUM','URL','DESCRIPTION','MD','PAYMETHOD','PAYMETHODS','EMAIL','REFERENCENUMBER','PANPATTERN','TOKEN','FASTTOKEN');
        $params['DIGEST'] = $client->createDigest($params, $digestOrder);
        $params['LANG'] = self::gatewayLanguage($language);
        $payment = [
            'id_shop' => (int) $order->id_shop,
            'id_cart' => (int) $order->id_cart,
            'id_order' => (int) $order->id,
            'order_number' => $orderNumber,
            'amount' => $amount,
            'currency' => $currency->iso_code,
            'status' => 'created',
            'raw_request' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if (!GpwebpayRepository::insertPayment($payment)) {
            throw new RuntimeException('GP webpay payment attempt could not be saved.');
        }
        GpwebpayRepository::log('info', 'Payment created', [], (int) $order->id, $orderNumber);
        return ['endpoint' => $client->getHttpEndpoint(), 'params' => $params];
    }

    private static function gatewayLanguage($language)
    {
        $iso = strtolower((string) ($language->iso_code ?? 'en'));
        $allowed = array('cs','en','de','sk','fr','it','pl','es','hu','ro');
        return in_array($iso, $allowed) ? $iso : 'en';
    }

    private static function ascii($value)
    {
        $value = trim((string) $value);
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if ($converted !== false) { $value = $converted; }
        }
        $value = preg_replace('/[^\x20-\x7E]/', '', $value);
        return trim($value);
    }

    private static function isoToNumeric($iso)
    {
        $map = array('EUR'=>'978','CZK'=>'203','USD'=>'840','GBP'=>'826','PLN'=>'985','HUF'=>'348','RON'=>'946');
        return isset($map[strtoupper($iso)]) ? $map[strtoupper($iso)] : '';
    }
}
