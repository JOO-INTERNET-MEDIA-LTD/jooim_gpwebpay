<?php
if (!defined('_PS_VERSION_')) { exit; }

final class GpwebpayRetry
{
    public static function token(Order $order): string
    {
        return hash_hmac('sha256', 'gpwebpay-repeat:' . (int) $order->id_shop . ':' . (int) $order->id . ':' . $order->secure_key, _COOKIE_KEY_);
    }

    public static function link(Link $link, string $module, Order $order, ?int $languageId = null): string
    {
        return $link->getModuleLink($module, 'repeat', [
            'id_order' => (int) $order->id, 'key' => self::token($order),
        ], true, $languageId ?: (int) $order->id_lang, (int) $order->id_shop);
    }

    public static function hasAccess(Order $order, string $token): bool
    {
        return $order->secure_key !== '' && $token !== ''
            && (hash_equals(self::token($order), $token) || hash_equals((string) $order->secure_key, $token));
    }

    public static function matches($module, Order $order, Currency $currency, array $payment, int $shop): bool
    {
        return Validate::isLoadedObject($order) && Validate::isLoadedObject($currency)
            && (int) $order->id_shop === $shop && (int) $payment['id_shop'] === $shop
            && (int) $payment['id_order'] === (int) $order->id && (int) $payment['id_cart'] === (int) $order->id_cart
            && $order->module === $module->name && $payment['currency'] === $currency->iso_code
            && (int) $payment['amount'] > 0
            && $module->amountToMinor($order->total_paid_tax_incl, $currency) === (int) $payment['amount'];
    }

    public static function closed(Order $order, int $shop): bool
    {
        $state = (int) $order->current_state;
        return $state > 0 && in_array($state, [
            (int) Configuration::get('PS_OS_CANCELED', null, null, $shop),
            (int) Configuration::get('PS_OS_REFUND', null, null, $shop),
        ], true);
    }

    public static function failedPayment($module, Order $order, Currency $currency, int $shop): ?array
    {
        $payment = GpwebpayRepository::getByOrderId((int) $order->id);
        $failedState = (int) Configuration::get('DM_GPWEBPAY_OS_FAILED', null, null, $shop);
        if (!$payment || $payment['status'] !== 'failed' || !$failedState
            || (int) $order->current_state !== $failedState || self::closed($order, $shop)
            || $order->hasBeenPaid() || (float) $order->getTotalPaid() > 0
            || !self::matches($module, $order, $currency, $payment, $shop)) {
            return null;
        }
        return $payment;
    }

    public static function newNumber(): string
    {
        for ($i = 0; $i < 5; $i++) {
            // Reserve a distinct numeric range from the legacy timestamp-based numbers.
            $number = '9';
            for ($digit = 0; $digit < 14; $digit++) {
                $number .= random_int(0, 9);
            }
            if (!GpwebpayRepository::getByOrderNumber($number)) {
                return $number;
            }
        }
        throw new RuntimeException('GP webpay order number could not be allocated.');
    }

    public static function notify($module, Link $link, Order $order, string $number): void
    {
        if (GpwebpayRepository::retryEmailSent((int) $order->id, (int) $order->id_shop, $number)) {
            return;
        }
        $customer = new Customer((int) $order->id_customer);
        if (!Validate::isLoadedObject($customer) || !Validate::isEmail($customer->email)) {
            return;
        }
        $language = new Language((int) $order->id_lang);
        $subjects = [
            'sk' => 'Platba neprešla - zaplatiť za objednávku',
            'cs' => 'Platba se nezdařila - zaplatit za objednávku',
            'en' => 'Payment unsuccessful - pay for your order',
        ];
        $iso = strtolower((string) $language->iso_code);
        $mailLanguage = (int) $order->id_lang;
        if (!isset($subjects[$iso])) {
            $mailLanguage = (int) Language::getIdByIso('en')
                ?: (int) Configuration::get('PS_LANG_DEFAULT', null, null, (int) $order->id_shop);
            $fallback = strtolower((string) Language::getIsoById($mailLanguage));
            $iso = isset($subjects[$fallback]) ? $fallback : 'en';
        }
        $url = self::link($link, $module->name, $order);
        $sent = false;
        try {
            $sent = Mail::Send(
                $mailLanguage, 'gpwebpay_retry_failed', $subjects[$iso],
                ['{payment_link}' => $url, '{payment_link_html}' => htmlspecialchars($url, ENT_QUOTES, 'UTF-8'),
                    '{order_reference}' => htmlspecialchars((string) $order->reference, ENT_QUOTES, 'UTF-8')],
                $customer->email, null, null, null, null, null, _PS_MODULE_DIR_ . $module->name . '/mails/',
                false, (int) $order->id_shop
            );
        } catch (Exception $exception) {
            // A mail transport error must not roll back an authenticated payment result.
        }
        GpwebpayRepository::log($sent ? 'info' : 'warning', $sent ? 'Payment retry email sent' : 'Payment retry email could not be sent',
            [], (int) $order->id, $number);
    }
}
