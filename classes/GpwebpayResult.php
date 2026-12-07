<?php
if (!defined('_PS_VERSION_')) { exit; }

final class GpwebpayResult
{
    /** Apply a result only after the caller has verified its origin. */
    public static function apply($module, Context $context, int $idOrder, string $number, string $status, array $response = []): ?bool
    {
        return GpwebpayRepository::withOrderLock($idOrder, static function () use ($module, $context, $idOrder, $number, $status, $response) {
            $current = GpwebpayRepository::getByOrderId($idOrder);
            if (!$current || $current['order_number'] !== $number) {
                return false;
            }
            $order = new Order($idOrder);
            $shop = (int) $context->shop->id;
            if (!GpwebpayRetry::matches($module, $order, new Currency((int) $order->id_currency), $current, $shop)
                || GpwebpayRetry::closed($order, $shop)) {
                return false;
            }
            $previous = $current['status'];
            $repeatedFailure = $previous === 'failed' && $status === 'failed';
            if (!$repeatedFailure && !in_array($previous, ['created', 'pending'], true)
                && !($previous === 'authorized' && $status === 'paid')) {
                return false;
            }
            if ($status === 'failed' && $order->hasBeenPaid()) {
                return false;
            }
            if (!$repeatedFailure) {
                if ($status !== 'pending') {
                    $state = (int) Configuration::get('DM_GPWEBPAY_OS_' . strtoupper($status), null, null, $shop);
                    $module->setOrderState($order, $state);
                }
                if (!GpwebpayRepository::upsertPayment(['order_number' => $number, 'status' => $status] + $response)) {
                    return null;
                }
            }
            if ($status === 'failed') {
                GpwebpayRetry::notify($module, $context->link, $order, $number);
            }
            return !$repeatedFailure;
        });
    }
}
