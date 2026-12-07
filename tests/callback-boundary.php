<?php
$mode = $argv[1] ?? 'invalid';
define('_PS_VERSION_', '8.2.0');
define('_COOKIE_KEY_', 'synthetic-only');
define('_PS_MODULE_DIR_', dirname(__DIR__, 2) . '/');

class ModuleFrontController
{
    public $context, $module, $template;
    public function initContent() {}
    public function setTemplate($template) { $this->template = $template; }
}
class Tools
{
    public static $input = [];
    public static function getValue($key) { return self::$input[$key] ?? null; }
    public static function redirect($url) { throw new RuntimeException('fixture redirect'); }
    public static function substr($value, $start, $length) { return substr($value, $start, $length); }
}
class Link
{
    public function getModuleLink($name, $action, $params, $ssl, $language = null, $shop = null)
    {
        return 'https://example.invalid/' . $action . '?' . http_build_query($params);
    }
    public function getPageLink(...$args) { return 'https://example.invalid/order-confirmation'; }
}
class Context
{
    public $shop, $link, $smarty, $cart, $cookie;
}
class Configuration
{
    public static function get($key, ...$args)
    {
        return [
            'DM_GPWEBPAY_OS_FAILED' => 8, 'DM_GPWEBPAY_OS_PAID' => 2,
            'DM_GPWEBPAY_DEPOSIT_FLAG' => 1, 'PS_OS_CANCELED' => 6, 'PS_OS_REFUND' => 7,
        ][$key] ?? '';
    }
}
class Order
{
    public static $state = 1, $language = 1, $paid = false, $totalPaid = 0.0;
    public $id, $id_cart=2, $id_customer=3, $id_currency=1, $id_shop=1, $id_lang, $current_state,
        $module='jooim_gpwebpay', $total_paid_tax_incl=1.0, $reference='TEST', $secure_key='synthetic-order-key';
    public function __construct($id) { $this->id = $id; $this->current_state = self::$state; $this->id_lang = self::$language; }
    public function hasBeenPaid() { return self::$paid; }
    public function getTotalPaid() { return self::$totalPaid; }
}
class Customer
{
    public $id, $email = 'buyer@example.invalid';
    public function __construct($id) { $this->id = $id; }
}
class Currency
{
    public $id, $iso_code = 'EUR', $numeric_iso_code = '978';
    public function __construct($id) { $this->id = $id; }
}
class Language
{
    public $iso_code;
    public function __construct($id) { $this->iso_code = self::getIsoById($id); }
    public static function getIsoById($id) { return [1 => 'sk', 2 => 'cs', 3 => 'en', 4 => 'de'][$id] ?? ''; }
    public static function getIdByIso($locale) { return $locale === 'en' ? 3 : 0; }
}
class Mail
{
    public static $sent = [], $fail = false;
    public static function Send(...$args)
    {
        if (self::$fail) { return false; }
        self::$sent[] = $args;
        return true;
    }
}
class Validate
{
    public static function isLoadedObject($object) { return (bool) $object->id; }
    public static function isEmail($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false; }
}
class GpwebpayRepository
{
    public static $rows = [], $writes = 0, $mail = [];
    public static function withOrderLock($order, callable $work) { return $work(); }
    public static function getByOrderNumber($number) { return self::$rows[$number] ?? false; }
    public static function getByOrderId($id) { return end(self::$rows); }
    public static function upsertPayment($data)
    {
        self::$writes++;
        self::$rows[$data['order_number']] = $data + self::$rows[$data['order_number']];
        return true;
    }
    public static function insertPayment($data)
    {
        self::$writes++;
        self::$rows[$data['order_number']] = $data;
        return true;
    }
    public static function retryEmailSent($id, $shop, $number) { return isset(self::$mail[$number]); }
    public static function log($level, $message, $context = [], $id = null, $number = null)
    {
        if ($message === 'Payment retry email sent') { self::$mail[$number] = true; }
    }
}
class GpwebpayClient
{
    public function __construct($module) {}
    public function verifyHttpResponseDetailed(...$args)
    {
        global $mode;
        return ['verified' => $mode !== 'invalid'];
    }
    public function getHttpEndpoint() { return 'https://gateway.example.invalid/'; }
    public function createDigest($params, $order) { return 'synthetic-signature'; }
}

require __DIR__ . '/../classes/GpwebpayRetry.php';
require __DIR__ . '/../classes/GpwebpayResult.php';
require __DIR__ . '/../classes/GpwebpayGatewayRequest.php';
require __DIR__ . '/../controllers/front/validation.php';
require __DIR__ . '/../controllers/front/repeat.php';

function check($ok, string $test): void
{
    if (!$ok) { throw new RuntimeException($test); }
}

$context = new Context();
$context->shop = (object) ['id' => 1];
$context->link = new Link();
$context->smarty = new class {
    public $vars = [];
    public function assign($vars) { $this->vars = $vars; }
};
$module = new class {
    public $name = 'jooim_gpwebpay', $id = 3, $active = true;
    public $writes = 0;
    public function setOrderState($order, $state) { $this->writes++; Order::$state = $state; }
    public function amountToMinor($value, $currency) { return (int) round($value * 100); }
    public function canRepeatPayment($order) { return true; }
};
GpwebpayRepository::$rows[123] = [
    'order_number' => '123', 'id_order' => 1, 'id_cart' => 2, 'id_shop' => $mode === 'foreign' ? 2 : 1,
    'amount' => $mode === 'amount' ? 105 : 100, 'currency' => $mode === 'currency' ? 'USD' : 'EUR', 'status' => 'created',
];

if (in_array($mode, ['retry', 'retry-existing-cart'], true)) {
    if ($mode === 'retry-existing-cart') {
        $context->cart = (object) ['id' => 42];
        $context->cookie = new class {
            public $id_cart = 42;

            public function write()
            {
                throw new LogicException('Retry must not persist a storefront cookie');
            }
        };
    }
    $originalCart = $context->cart;
    $originalCookie = $context->cookie;
    $assertSessionUnchanged = static function () use ($context, $originalCart, $originalCookie): void {
        check($context->cart === $originalCart && $context->cookie === $originalCookie,
            'Retry must preserve the visitor cart and cookie objects');
        if ($originalCart !== null) {
            check($context->cart->id === 42 && $context->cookie->id_cart === 42,
                'Retry must preserve the visitor cart ID');
        }
    };
    $order = new Order(1);
    Order::$state = 8;
    GpwebpayRepository::$rows[123]['status'] = 'failed';
    $controller = new Jooim_GpwebpayRepeatModuleFrontController();
    $controller->context = $context;
    $controller->module = $module;
    Tools::$input = ['id_order' => '1', 'key' => 'wrong'];
    $controller->initContent();
    check(http_response_code() === 404 && GpwebpayRepository::$writes === 0, 'wrong key denied');
    $assertSessionUnchanged();
    Tools::$input['key'] = $order->secure_key;
    Order::$totalPaid = 0.5;
    $controller->initContent();
    check($context->smarty->vars === [], 'order with a partial payment must not be retried');
    Order::$totalPaid = 0;
    $controller->initContent();
    check(isset($context->smarty->vars['repeat_url']) && GpwebpayRepository::$writes === 0, 'legacy GET renders confirmation');
    $assertSessionUnchanged();
    Tools::$input['key'] = GpwebpayRetry::token($order);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST['gpwebpay_attempt'] = '123';
    $controller->initContent();
    $payment = GpwebpayRepository::getByOrderId(1);
    check(GpwebpayRepository::$writes === 1 && count(GpwebpayRepository::$rows) === 2, 'one new gateway attempt');
    check($payment['id_order'] === 1 && $payment['id_cart'] === 2 && $payment['amount'] === 100
        && preg_match('/\A9[0-9]{14}\z/', $payment['order_number']), 'same native order, cart and amount with a new gateway number');
    check($context->smarty->vars['params']['ORDERNUMBER'] === $payment['order_number'], 'gateway request matches stored attempt');
    $controller->initContent();
    check(GpwebpayRepository::$writes === 1, 'concurrent resubmission would not create another attempt');
    $assertSessionUnchanged();
    check(GpwebpayResult::apply($module, $context, 1, '123', 'failed') === false && Mail::$sent === [], 'stale failure ignored');
    echo "PASS: $mode uses the original order and preserves the visitor session\n";
    exit;
}

if ($mode === 'cancelled') { Order::$state = 6; }
if ($mode === 'paid') {
    GpwebpayRepository::$rows[123]['status'] = 'paid';
    Order::$paid = true;
}
$failure = preg_match('/\Afailure(?:-(?:cs|en|de|mail-retry))?\z/', $mode) === 1;
if ($mode === 'failure-cs') { Order::$language = 2; }
if ($mode === 'failure-en') { Order::$language = 3; }
if ($mode === 'failure-de') { Order::$language = 4; }
if ($mode === 'failure-mail-retry') { Mail::$fail = true; }
$code = ($failure || $mode === 'paid') ? 30 : ($mode === 'duplicate' ? 14 : 0);
$_SERVER['QUERY_STRING'] = 'ORDERNUMBER=123&PRCODE=' . $code . '&SRCODE=0';
$_POST = [];
$controller = new Jooim_GpwebpayValidationModuleFrontController();
$controller->context = $context;
$controller->module = $module;
$run = static function () use ($controller): bool {
    try {
        $controller->postProcess();
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() !== 'fixture redirect') { throw $exception; }
        return true;
    }
    return false;
};
$redirected = $run();
if ($failure) {
    Mail::$fail = false;
    $run();
    $run();
    check($module->writes === 1 && GpwebpayRepository::$writes === 1 && count(Mail::$sent) === 1, 'email and order transition are idempotent');
    $mail = Mail::$sent[0];
    check($mail[0] === (Order::$language === 4 ? 3 : Order::$language) && $mail[1] === 'gpwebpay_retry_failed', 'order language used for mail');
    $subjects = [
        1 => 'Platba neprešla - zaplatiť za objednávku',
        2 => 'Platba se nezdařila - zaplatit za objednávku',
        3 => 'Payment unsuccessful - pay for your order',
    ];
    check($mail[2] === $subjects[$mail[0]], 'subject is localized to the email language');
    check(str_contains($mail[3]['{payment_link_html}'], '&amp;key=') && !str_contains($mail[3]['{payment_link}'], 'synthetic-order-key'), 'email link is escaped and order-specific');
    check(GpwebpayRepository::$rows[123]['status'] === 'failed' && Order::$state === 8, 'signed decline creates payment error');
} elseif ($mode === 'valid' || $mode === 'duplicate') {
    check($redirected && GpwebpayRepository::$writes === 1, 'verified result stored');
    check($module->writes === ($mode === 'valid' ? 1 : 0) && Mail::$sent === [], 'successful or duplicate response does not send retry mail');
} else {
    check(GpwebpayRepository::$writes === 0 && $module->writes === 0 && Mail::$sent === [], 'untrusted or obsolete gateway response cannot mutate or email');
    check(in_array($mode, ['paid', 'cancelled'], true) || !$redirected, 'untrusted response does not disclose confirmation key');
}
echo "PASS: $mode callback boundary\n";
