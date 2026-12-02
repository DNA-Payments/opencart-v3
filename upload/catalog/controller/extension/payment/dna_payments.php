<?php
class ControllerExtensionPaymentDNAPayments extends Controller {
  const PLUGIN_VERSION = '2.0.2';
  const TELEMETRY_API_URL_PROD = 'https://telemetry-api.dnapayments.com/v1/cms-plugins-versions';
  const TELEMETRY_API_URL_TEST = 'https://test-telemetry-api.dnapayments.com/v1/cms-plugins-versions';
  const ANALYTICS_HASH_FILE = 'dna_payments_analytics_hash.txt';

  public function index() {
    $this->load->language('extension/payment/dna_payments');
    $this->load->model('checkout/order');
    $data = array();

    $data['text_loading'] = $this->language->get('text_loading');
    $data['button_confirm'] = $this->language->get('button_confirm');

    $is_test_mode = $this->config->get('payment_dna_payments_test_mode') == '1';
    $order_id = $this->session->data['order_id'];
    $order_info = $this->model_checkout_order->getOrder($order_id);
    $products = $this->model_checkout_order->getOrderProducts($order_id);
    $totals = $this->model_checkout_order->getOrderTotals($order_id);

    $has_shipping = !empty($order_info['shipping_code']);
    $invoiceId = strval($order_id);
    $terminal = $is_test_mode ? $this->config->get('payment_dna_payments_test_terminal') : $this->config->get('payment_dna_payments_terminal');
    $amount = $this->orderAmount($order_info['total'], $order_info);
    $currency = $order_info['currency_code'];

    $data['isTestMode'] = $is_test_mode;
    $data['isFullRedirect'] = $this->config->get('payment_dna_payments_type') == '1';

    $itemTotal = 0;
    $shippingTotal = 0;
    $taxTotal = 0;

    foreach ($totals as $t) {
      switch($t['code']) {
        case 'sub_total':
          $itemTotal += (float)$t['value'];
          break;
        case 'shipping':
          $shippingTotal += (float)$t['value'];
          break;
        case 'tax':
          $taxTotal += (float)$t['value'];
          break;
      }
    }

    $handlingTotal = (float)$order_info['total'] - ($itemTotal + $shippingTotal + $taxTotal);

    $orderLines = array();
    foreach($products as $p) {
      $orderLines[] = array(
        'reference' => $p['product_id'],
        'name' => $p['name'],
        'quantity' => (float)$p['quantity'],
        'unitPrice' => $this->orderAmount($p['price'], $order_info),
        'totalAmount' => $this->orderAmount($p['total'], $order_info)
      );
    }

    $response = $this->sendPost($this->getAuthUrl(), array(
      'grant_type' => 'client_credentials',
      'scope' => 'payment ' . ($data['isFullRedirect'] ? 'integration_hosted' : 'integration_embedded'),
      'client_id' => $is_test_mode ? $this->config->get('payment_dna_payments_test_client_id') : $this->config->get('payment_dna_payments_client_id'),
      'client_secret' => $this->getClientSecret(),
      'terminal' => $terminal,
      'invoiceId' => $invoiceId,
      'amount' => $amount,
      'currency' => $currency
    ));

    if ($response != null && $response['status'] >= 200 && $response['status'] < 400) {
      $data['result'] = 'success';
      $data['paymentData'] = array(
        'invoiceId' => $invoiceId,
        'backLink' => $this->url->link('checkout/success', '', true),
        'failureBackLink' => $this->url->link('checkout/failure', '', true),
        'postLink' => $this->getPostLink(),
        'failurePostLink' => $this->getPostLink(),
        'language' => 'eng', // $order_info['language_code'],
        'description' => $this->config->get('payment_dna_payments_description'),
        'accountId' => $order_info['customer_id'] ? $order_info['customer_id'] : '',
        'terminal' => $terminal,
        'amount' => $amount,
        'currency' => $currency,
        'accountCountry' => $order_info['payment_iso_code_2'],
        'accountCity' => $order_info['payment_city'],
        'accountStreet1' => $order_info['payment_address_1'],
        'accountEmail' => $order_info['email'],
        'accountFirstName' => $order_info['payment_firstname'],
        'accountLastName' => $order_info['payment_lastname'],
        'accountPostalCode' => $order_info['payment_postcode'],
        'shippingAddress' => $has_shipping ? array(
          'firstName' => !empty($order_info['shipping_firstname']) ? $order_info['shipping_firstname'] : $order_info['payment_firstname'],
          'lastName' => !empty($order_info['shipping_lastname']) ? $order_info['shipping_lastname'] : $order_info['payment_lastname'],
          'streetAddress1' => !empty($order_info['shipping_address_1']) ? $order_info['shipping_address_1'] : $order_info['payment_address_1'],
          'streetAddress2' => !empty($order_info['shipping_address_2']) ? $order_info['shipping_address_2'] : $order_info['payment_address_2'],
          'postalCode' => !empty($order_info['shipping_postcode']) ? $order_info['shipping_postcode'] : $order_info['payment_postcode'],
          'city' => !empty($order_info['shipping_city']) ? $order_info['shipping_city'] : $order_info['payment_city'],
          'phone' => $order_info['telephone'],
          'region' => !empty($order_info['shipping_zone']) ? $order_info['shipping_zone'] : $order_info['payment_zone'],
          'country' => !empty($order_info['shipping_iso_code_2']) ? $order_info['shipping_iso_code_2'] : $order_info['payment_iso_code_2']
        ) : null,
        'orderLines' => $orderLines,
        'amountBreakdown' => array(
          'itemTotal' => array('totalAmount' => $this->orderAmount($itemTotal, $order_info)),
          'shipping' => array('totalAmount' => $this->orderAmount($shippingTotal, $order_info)),
          'handling' => array('totalAmount' => $this->orderAmount($handlingTotal, $order_info)),
          'taxTotal' => array('totalAmount' => $this->orderAmount($taxTotal, $order_info))
        ),
        'shippingPreference' => $has_shipping ? '' : 'NO_SHIPPING',
        'auth' => $response['response']
      );
    } else {
      $data['result'] = 'failure';
      $data['messages'] = [$this->language->get('invalid_auth_data')];
    }
    return $this->load->view('extension/payment/dna_payments', $data);
  }

  public function confirm() {
    if ($this->session->data['payment_method']['code'] == 'dna_payments') {
      $this->load->model('checkout/order');
    }
  }

  public function callback() {
    $content = file_get_contents('php://input');
    $response = json_decode($content, TRUE);

    // Log only what is needed to trace the callback: no card or 3-D Secure data (PCI DSS).
    $this->log('notification', $this->callbackSummary($response));

    if (!$response) {
      return $this->log('error', 'No JSON response');
    }

    // Authenticate before looking up an order or invoking any CMS update hooks.
    if (!$this->isValidSignature($response, $this->getClientSecret())) {
      return $this->log('error', 'not valid signature');
    }

    // This integration uses an existing OpenCart order as its payment attempt.
    // Do not let OpenCart's integer cast alias a different signed invoice.
    $invoice = $response['invoiceId'];
    if (!is_string($invoice) || !preg_match('/^[1-9][0-9]*$/D', $invoice)
      || (string)(int)$invoice !== $invoice) {
      return $this->log('error', 'Invalid invoice reference');
    }
    $order_id = (int)$invoice;
    $this->load->model('checkout/order');
    $order_info = $this->model_checkout_order->getOrder($order_id);
    if (!$order_info || $order_info['payment_code'] !== 'dna_payments'
      || (int)$order_info['store_id'] !== (int)$this->config->get('config_store_id')) {
      return $this->log('error', 'Unknown DNA Payments order');
    }

    // A repeated or late callback must not touch an order that has already been
    // processed (paid, cancelled, refunded, ...): only orders still awaiting payment.
    if (!in_array((int)$order_info['order_status_id'], array(0, (int)$this->config->get('config_order_status_id')), true)) {
      return $this->log('notification', 'Order ' . $order_id . ' already processed (status ' . $order_info['order_status_id'] . '), callback ignored');
    }

    if ($response['success'] === false) {
      return $this->log('error', 'Payment failed for order ' . $order_id);
    }
    if (!isset($response['id']) || !is_string($response['id']) || trim($response['id']) === '') {
      return $this->log('error', 'Missing transaction ID');
    }
    if (!$this->matchesOrder($response, $order_info)) {
      return $this->log('error', 'Payment amount or currency mismatch');
    }

    // settled and transactionState are NOT included in the callback HMAC.
    $transaction = $this->getTransaction($response['id']);
    if ($transaction === false) {
      // DNA API unreachable or failing: answer with an error so DNA retries the callback.
      $this->response->addHeader($this->request->server['SERVER_PROTOCOL'] . ' 503 Service Unavailable');
      return $this->log('error', 'DNA API unavailable, order ' . $order_id . ' left pending for retry');
    }
    if (!is_array($transaction) || !isset($transaction['invoiceId'], $transaction['transactionState'], $transaction['payoutAmount'])
      || $transaction['invoiceId'] !== $invoice
      || $transaction['transactionState'] !== 'CHARGE'
      || !$this->matchesOrder($transaction, $order_info)
      || !$this->matchesOrder(array('amount' => $transaction['payoutAmount'], 'currency' => $transaction['currency']), $order_info)) {
      return $this->log('error', 'Capture not verified; order left pending');
    }

    $this->model_checkout_order->addOrderHistory($order_id, $this->config->get('payment_dna_payments_order_status_paid_id'), '', TRUE);

    // After the order is processed, so telemetry can never delay or break it.
    $this->sendAnalytics();
  }

  private function callbackSummary($response)
  {
    if (!is_array($response)) {
      return 'invalid JSON';
    }
    $summary = array();
    foreach (array('id', 'invoiceId', 'amount', 'currency', 'success', 'errorCode', 'paymentMethod') as $field) {
      if (isset($response[$field]) && is_scalar($response[$field])) {
        $summary[$field] = $response[$field];
      }
    }
    return json_encode($summary);
  }

  private function orderAmount($amount, $order)
  {
    return $this->currency->format($amount, $order['currency_code'], $order['currency_value'], false);
  }

  private function matchesOrder($payment, $order)
  {
    if (!isset($payment['currency'], $payment['amount']) || $payment['currency'] !== $order['currency_code']
      || !$this->currency->has($order['currency_code'])) {
      return false;
    }
    $precision = (int)$this->currency->getDecimalPlace($order['currency_code']);
    $expected = $this->moneyValue($this->orderAmount($order['total'], $order), $precision);
    return $expected !== false && $this->moneyValue($payment['amount'], $precision) === $expected;
  }

  // Compare decimal strings, rejecting fractional minor units instead of rounding
  // an underpayment up. JSON numbers and decimal strings are both supported.
  private function moneyValue($amount, $precision)
  {
    if ((!is_string($amount) && !is_int($amount) && !is_float($amount))
      || !preg_match('/^([0-9]+)(?:\.([0-9]+))?$/D', (string)$amount, $parts)) {
      return false;
    }
    $fraction = isset($parts[2]) ? $parts[2] : '';
    if (trim(substr($fraction, $precision), '0') !== '') {
      return false;
    }
    return (ltrim($parts[1], '0') ?: '0') . '.' . str_pad(substr($fraction, 0, $precision), $precision, '0');
  }

  // Returns the transaction, null when DNA has no matching transaction,
  // or false when the DNA API could not be reached.
  private function getTransaction($id)
  {
    $token = $this->getApiToken();
    if ($token === null) {
      return false;
    }
    $is_test_mode = $this->config->get('payment_dna_payments_test_mode') == '1';
    $url = ($is_test_mode ? 'https://test-api.dnapayments.com' : 'https://api.dnapayments.com')
      . '/transaction/' . rawurlencode($id) . '/search';
    $result = $this->sendGet($url, $token);
    if ($result['error'] || $result['status'] >= 500) {
      return false;
    }
    return $result['status'] >= 200 && $result['status'] < 300 && is_array($result['body']) ? $result['body'] : null;
  }

  // Access token for the DNA web API (transaction lookup, telemetry).
  private function getApiToken()
  {
    $is_test_mode = $this->config->get('payment_dna_payments_test_mode') == '1';
    $auth = $this->sendPost($this->getAuthUrl(), array(
      'grant_type' => 'client_credentials',
      'scope' => 'webapi',
      'client_id' => $this->config->get($is_test_mode ? 'payment_dna_payments_test_client_id' : 'payment_dna_payments_client_id'),
      'client_secret' => $this->getClientSecret()
    ));
    if (!$auth || $auth['status'] < 200 || $auth['status'] >= 300
      || empty($auth['response']['access_token']) || !is_string($auth['response']['access_token'])) {
      return null;
    }
    return $auth['response']['access_token'];
  }

  protected function sendGet($url, $token)
  {
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
      CURLOPT_RETURNTRANSFER => TRUE,
      CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_TIMEOUT => 30,
      CURLOPT_HTTPHEADER => array('Accept: application/json', 'Authorization: Bearer ' . $token)
    ));
    $body = curl_exec($ch);
    $result = array(
      'error' => curl_errno($ch) !== 0,
      'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
      'body' => json_decode((string)$body, TRUE)
    );
    curl_close($ch);
    return $result;
  }

  protected function sendPost($url, array $data)
  {
    // Setup cURL
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
      CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
      CURLOPT_POST => TRUE,
      CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_TIMEOUT => 30,
      CURLOPT_RETURNTRANSFER => TRUE,
      CURLOPT_HTTPHEADER => array(
        'Content-Type: application/x-www-form-urlencoded'
      ),
      CURLOPT_POSTFIELDS => http_build_query($data)
    ));

    // Send the request
    $response = curl_exec($ch);

    // Check for errors
    $result = null;
  
    if (!curl_errno($ch)) {
      $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
      // Decode the response
      $body = json_decode($response, TRUE);

      $result = [
        'status' => $http_code,
        'response' => $body
      ];
    }

    curl_close($ch);
    return $result;
  }

  /**
   * Sends plugin and platform versions to the DNA telemetry API, the same way the
   * WooCommerce, Magento 2 and PrestaShop plugins do. Data is sent only when it
   * changed since the last successful send; errors are logged and never break the callback.
   */
  private function sendAnalytics()
  {
    try {
      $is_test_mode = $this->config->get('payment_dna_payments_test_mode') == '1';
      $client_id = $this->config->get($is_test_mode ? 'payment_dna_payments_test_client_id' : 'payment_dna_payments_client_id');
      $client_secret = $this->getClientSecret();
      if (empty($client_id) || empty($client_secret)) {
        return;
      }

      $data = $this->getAnalyticsData($is_test_mode);
      $hash = hash('sha256', json_encode($data));
      $hash_file = $this->getAnalyticsHashFile();

      if (is_file($hash_file) && file_get_contents($hash_file) === $hash) {
        return;
      }

      $token = $this->getApiToken();
      if ($token === null) {
        throw new \Exception('Could not get DNA access token');
      }

      $this->sendTelemetry($token, $data, $is_test_mode);

      if (file_put_contents($hash_file, $hash) === false) {
        $this->log('analytics error', 'Could not write ' . $hash_file);
      }
    } catch (\Throwable $e) {
      $this->log('analytics error', $e->getMessage());
    }
  }

  private function getAnalyticsData($is_test_mode)
  {
    // From the store configuration, not from the request's Host header.
    $host = parse_url(HTTPS_SERVER, PHP_URL_HOST);

    return array(
      'integrationType' => $this->config->get('payment_dna_payments_type') == '1' ? 'hosted' : 'embedded',
      'terminalId' => $this->config->get($is_test_mode ? 'payment_dna_payments_test_terminal' : 'payment_dna_payments_terminal'),
      'phpVersion' => phpversion(),
      'domainName' => $host,
      'pluginVersion' => self::PLUGIN_VERSION,
      'cmsPlatformName' => 'OpenCart',
      'cmsPlatformVersion' => VERSION
    );
  }

  private function getAnalyticsHashFile()
  {
    return (defined('DIR_STORAGE') ? DIR_STORAGE : DIR_CACHE) . self::ANALYTICS_HASH_FILE;
  }

  private function sendTelemetry($token, array $data, $is_test_mode)
  {
    $ch = curl_init($is_test_mode ? self::TELEMETRY_API_URL_TEST : self::TELEMETRY_API_URL_PROD);
    curl_setopt_array($ch, array(
      CURLOPT_POST => TRUE,
      CURLOPT_RETURNTRANSFER => TRUE,
      CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_TIMEOUT => 10,
      CURLOPT_HTTPHEADER => array(
        'Content-Type: application/json',
        'Authorization: Bearer ' . $token
      ),
      CURLOPT_POSTFIELDS => json_encode($data)
    ));
    $body = curl_exec($ch);
    $error = curl_errno($ch) ? curl_error($ch) : null;
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($error !== null) {
      throw new \Exception('Telemetry request failed: ' . $error);
    }
    if ($status !== 200) {
      throw new \Exception('Telemetry API Error [' . $status . ']: ' . $body);
    }
  }

  private function log($method, $message) {
    $this->log->write('dna_payments ' . $method . '. ' . print_r($message, true));
  }

  private function getPostLink()
  {
    return $this->url->link('extension/payment/dna_payments/callback', '', true);
  }

  private function isValidSignature($result, $secret)
  {
    if (!is_array($result) || !is_string($secret) || $secret === ''
      || !isset($result['signature']) || !is_string($result['signature'])
      || $result['signature'] === ''
      || !isset($result['success']) || !is_bool($result['success'])) {
      return false;
    }

    foreach (array('id', 'amount', 'currency', 'invoiceId', 'errorCode') as $field) {
      if (isset($result[$field]) && !is_scalar($result[$field])) {
        return false;
      }
    }
    if (!isset($result['invoiceId'])) {
      return false;
    }

    $string = ($result['id'] ?? '') . ($result['amount'] ?? '') . ($result['currency'] ?? '')
        . ($result['invoiceId'] ?? '') . ($result['errorCode'] ?? '') . json_encode($result['success'] ?? null);
    $expected = base64_encode(hash_hmac('sha256', $string, $secret, true));

    return hash_equals($expected, $result['signature']);
  }

  private function getClientSecret() {
    $is_test_mode = $this->config->get('payment_dna_payments_test_mode') == '1';
    return $is_test_mode ? $this->config->get('payment_dna_payments_test_client_secret') : $this->config->get('payment_dna_payments_client_secret');
  }

  private function getAuthUrl() {
    $is_test_mode = $this->config->get('payment_dna_payments_test_mode') == '1';
    return $is_test_mode ? 'https://test-oauth.dnapayments.com/oauth2/token' : 'https://oauth.dnapayments.com/oauth2/token';
  }
}
