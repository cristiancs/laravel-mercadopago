<?php

namespace SantiGraviano\LaravelMercadoPago;

use Exception;

/**
 * MercadoPago Integration Library
 * Access MercadoPago for payments integration
 * 
 * @author hcasatti
 *
 */
$GLOBALS["LIB_LOCATION"] = dirname(__FILE__);

class MP
{

    const version = "0.5.2";

    private $client_id;
    private $client_secret;
    private $ll_access_token;
    private $access_data;
    private $sandbox = FALSE;

    function __construct()
    {
        $i = func_num_args();

        if ($i > 2 || $i < 1) {
            throw new MercadoPagoException("Invalid arguments. Use CLIENT_ID and CLIENT SECRET, or ACCESS_TOKEN");
        }

        $this->access_data = null;

        if ($i == 1) {
            $this->ll_access_token = func_get_arg(0);
        }

        if ($i == 2) {
            $this->client_id = func_get_arg(0);
            $this->client_secret = func_get_arg(1);
        }
    }

    public function __clone()
    {
        $this->access_data = null;
    }

    public function __wakeup()
    {
        $this->access_data = null;
    }

    public function sandbox_mode($enable = NULL)
    {
        if (!is_null($enable)) {
            $this->sandbox = $enable === TRUE;
        }

        return $this->sandbox;
    }

    /**
     * Get Access Token for API use
     */
    public function get_access_token()
    {
        if (isset($this->ll_access_token) && !is_null($this->ll_access_token)) {
            return $this->ll_access_token;
        }

        $now = time();
        if (isset($this->access_data)) {
            $age = $now - $this->access_data['requested_at'];
            if ($age >= 0 && $age < $this->access_data['reuse_for']) {
                return $this->access_data['access_token'];
            }
            $this->access_data = null;
        }

        $app_client_values = array(
            'client_id' => $this->client_id,
            'client_secret' => $this->client_secret,
            'grant_type' => 'client_credentials'
        );

        $access_data = MPRestClient::post(array(
            "uri" => "/oauth/token",
            "data" => $app_client_values,
            "headers" => array(
                "content-type" => "application/x-www-form-urlencoded"
            )
        ));

        if ($access_data["status"] != 200) {
            throw new MercadoPagoException($access_data['response']['message'], $access_data['status']);
        }

        $token = $access_data['response']['access_token'];
        $expires_in = $access_data['response']['expires_in'] ?? null;

        // Count from request start, leave 30 seconds for expiry and limit revocation exposure.
        if (is_string($token) && $token !== '' && !preg_match('/\s/', $token)
            && is_int($expires_in) && $expires_in > 30) {
            $this->access_data = array(
                'access_token' => $token,
                'requested_at' => $now,
                'reuse_for' => min(60, $expires_in - 30)
            );
        }

        return $token;
    }

    private function request($method, $request)
    {
        $params = isset($request["params"]) && is_array($request["params"]) ? $request["params"] : array();
        $authenticate = ($request["authenticate"] ?? true) !== false;
        // PHP array copies can retain references to both params and its token.
        if ($authenticate) {
            $params = array_replace($params, array("access_token" => $this->get_access_token()));
        }
        $request = array_replace($request, array("params" => $params));

        try {
            return MPRestClient::$method($request);
        } catch (MercadoPagoException $e) {
            if ($authenticate && ($e->getCode() === 401 || $e->getCode() === 403)) {
                $this->access_data = null;
            }
            throw $e;
        }
    }

    /**
     * Get information for specific payment
     * @param int $id
     * @return array(json)
     */
    public function get_payment($id)
    {
        $uri_prefix = $this->sandbox ? "/sandbox" : "";

        $request = array(
            "uri" => $uri_prefix . "/v1/payments/{$id}"
        );

        return $this->request('get', $request);
    }
    public function get_payment_info($id)
    {
        return $this->get_payment($id);
    }

    /**
     * Get information for specific authorized payment
     * @param id
     * @return array(json)
     */
    public function get_authorized_payment($id)
    {
        $request = array(
            "uri" => "/authorized_payments/{$id}"
        );

        return $this->request('get', $request);
    }

    /**
     * Refund accredited payment
     * @param int $id
     * @return array(json)
     */
    public function refund_payment($id)
    {
        $request = array(
            "uri" => "/collections/{$id}",
            "data" => array(
                "status" => "refunded"
            )
        );

        return $this->request('put', $request);
    }

    /**
     * Cancel pending payment
     * @param int $id
     * @return array(json)
     */
    public function cancel_payment($id)
    {
        $request = array(
            "uri" => "/collections/{$id}",
            "data" => array(
                "status" => "cancelled"
            )
        );

        return $this->request('put', $request);
    }

    /**
     * Cancel preapproval payment
     * @param int $id
     * @return array(json)
     */
    public function cancel_preapproval_payment($id)
    {
        $request = array(
            "uri" => "/preapproval/{$id}",
            "data" => array(
                "status" => "cancelled"
            )
        );

        return $this->request('put', $request);
    }

    /**
     * Search payments according to filters, with pagination
     * @param array $filters
     * @param int $offset
     * @param int $limit
     * @return array(json)
     */
    public function search_payment($filters, $offset = 0, $limit = 0)
    {
        $filters["offset"] = $offset;
        $filters["limit"] = $limit;

        $uri_prefix = $this->sandbox ? "/sandbox" : "";

        $request = array(
            "uri" => $uri_prefix . "/collections/search",
            // Replace any caller reference before request() assigns the SDK token.
            "params" => array_merge($filters, array("access_token" => null))
        );

        return $this->request('get', $request);
    }

    /**
     * Create a checkout preference
     * @param array $preference
     * @return array(json)
     */
    public function create_preference($preference)
    {
        $request = array(
            "uri" => "/checkout/preferences",
            "data" => $preference
        );

        return $this->request('post', $request);
    }

    /**
     * Update a checkout preference
     * @param string $id
     * @param array $preference
     * @return array(json)
     */
    public function update_preference($id, $preference)
    {
        $request = array(
            "uri" => "/checkout/preferences/{$id}",
            "data" => $preference
        );

        return $this->request('put', $request);
    }

    /**
     * Get a checkout preference
     * @param string $id
     * @return array(json)
     */
    public function get_preference($id)
    {
        $request = array(
            "uri" => "/checkout/preferences/{$id}"
        );

        return $this->request('get', $request);
    }

    /**
     * Create a preapproval payment
     * @param array $preapproval_payment
     * @return array(json)
     */
    public function create_preapproval_payment($preapproval_payment)
    {
        $request = array(
            "uri" => "/preapproval",
            "data" => $preapproval_payment
        );

        return $this->request('post', $request);
    }

    /**
     * Get a preapproval payment
     * @param string $id
     * @return array(json)
     */
    public function get_preapproval_payment($id)
    {
        $request = array(
            "uri" => "/preapproval/{$id}"
        );

        return $this->request('get', $request);
    }

    /**
     * Update a preapproval payment
     * @param string $preapproval_payment, $id
     * @return array(json)
     */

    public function update_preapproval_payment($id, $preapproval_payment)
    {
        $request = array(
            "uri" => "/preapproval/{$id}",
            "data" => $preapproval_payment
        );

        return $this->request('put', $request);
    }

    /* Generic resource call methods */

    /**
     * Generic resource get
     * @param request
     * @param params (deprecated)
     * @param authenticate = true (deprecated)
     */
    public function get($request, $params = null, $authenticate = true)
    {
        if (is_string($request)) {
            $request = array(
                "uri" => $request,
                "params" => $params,
                "authenticate" => $authenticate
            );
        }

        return $this->request('get', $request);
    }

    /**
     * Generic resource post
     * @param request
     * @param data (deprecated)
     * @param params (deprecated)
     */
    public function post($request, $data = null, $params = null)
    {
        if (is_string($request)) {
            $request = array(
                "uri" => $request,
                "data" => $data,
                "params" => $params
            );
        }

        return $this->request('post', $request);
    }

    /**
     * Generic resource put
     * @param request
     * @param data (deprecated)
     * @param params (deprecated)
     */
    public function put($request, $data = null, $params = null)
    {
        if (is_string($request)) {
            $request = array(
                "uri" => $request,
                "data" => $data,
                "params" => $params
            );
        }

        return $this->request('put', $request);
    }

    /**
     * Generic resource delete
     * @param request
     * @param data (deprecated)
     * @param params (deprecated)
     */
    public function delete($request, $params = null)
    {
        if (is_string($request)) {
            $request = array(
                "uri" => $request,
                "params" => $params
            );
        }

        return $this->request('delete', $request);
    }

    /* **************************************************************************************** */
}

/**
 * MercadoPago cURL RestClient
 */
class MPRestClient
{
    const API_BASE_URL = "https://api.mercadopago.com";

    private static function build_request($request)
    {
        if (!extension_loaded("curl")) {
            throw new MercadoPagoException("cURL extension not found. You need to enable cURL in your php.ini or another configuration you have.");
        }

        if (!isset($request["method"])) {
            throw new MercadoPagoException("No HTTP METHOD specified");
        }

        if (!isset($request["uri"])) {
            throw new MercadoPagoException("No URI specified");
        }

        // Set headers
        $headers = array("accept: application/json");
        $json_content = true;
        $form_content = false;
        $default_content_type = true;

        if (isset($request["headers"]) && is_array($request["headers"])) {
            foreach ($request["headers"] as $h => $v) {
                $h = strtolower($h);
                $v = strtolower($v);

                if ($h == "content-type") {
                    $default_content_type = false;
                    $json_content = $v == "application/json";
                    $form_content = $v == "application/x-www-form-urlencoded";
                }

                array_push($headers, $h . ": " . $v);
            }
        }
        if ($default_content_type) {
            array_push($headers, "content-type: application/json");
        }

        // Build $connect
        $connect = curl_init();

        curl_setopt($connect, CURLOPT_USERAGENT, "MercadoPago PHP SDK v" . MP::version);
        curl_setopt($connect, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($connect, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($connect, CURLOPT_CAINFO, $GLOBALS["LIB_LOCATION"] . "/cacert.pem");
        curl_setopt($connect, CURLOPT_CUSTOMREQUEST, $request["method"]);
        curl_setopt($connect, CURLOPT_HTTPHEADER, $headers);

        // Build the authenticated URL locally in case the caller passed uri by reference.
        $uri = $request["uri"];
        if (isset($request["params"]) && is_array($request["params"]) && count($request["params"]) > 0) {
            $uri .= (strpos($uri, "?") === false) ? "?" : "&";
            $uri .= self::build_query($request["params"]);
        }
        curl_setopt($connect, CURLOPT_URL, self::API_BASE_URL . $uri);

        // Set data
        if (isset($request["data"])) {
            if ($json_content) {
                if (gettype($request["data"]) == "string") {
                    json_decode($request["data"], true);
                } else {
                    $request["data"] = json_encode($request["data"]);
                }

                if (function_exists('json_last_error')) {
                    $json_error = json_last_error();
                    if ($json_error != JSON_ERROR_NONE) {
                        throw new MercadoPagoException("JSON Error [{$json_error}] - Data: " . $request["data"]);
                    }
                }
            } else if ($form_content) {
                $request["data"] = self::build_query($request["data"]);
            }

            curl_setopt($connect, CURLOPT_POSTFIELDS, $request["data"]);
        }

        return $connect;
    }

    private static function exec($request)
    {
        $connect = self::build_request($request);

        $api_result = curl_exec($connect);
        $api_http_code = curl_getinfo($connect, CURLINFO_HTTP_CODE);

        if ($api_result === FALSE) {
            throw new MercadoPagoException(curl_error($connect));
        }

        $response = array(
            "status" => $api_http_code,
            "response" => json_decode($api_result, true)
        );

        $message = "";
        if ($response['status'] >= 400) {
            if (isset($response['response']['message']))
                $message = $response['response']['message'];
            if (isset($response['response']['ErrorMessage']))
                $message = $response['response']['ErrorMessage'];

            if (isset($response['response']['ErrorCause'])) {
                if (isset($response['response']['ErrorCause']['ErrorCode']) && isset($response['response']['cause']['description'])) {
                    $message .= " - " . $response['response']['ErrorCause']['ErrorCode'] . ': ' . $response['response']['cause']['description'];
                } else if (is_array($response['response']['ErrorCause'])) {
                    foreach ($response['response']['ErrorCause'] as $cause) {
                        $message .= " - " . $cause['ErrorCode'] . ': ' . $cause['description'] ?? null;
                    }
                }
            }

            throw new MercadoPagoException($message, $response['status']);
        }

        curl_close($connect);

        return $response;
    }

    private static function build_query($params)
    {
        if (function_exists("http_build_query")) {
            return http_build_query($params, "", "&");
        } else {
            foreach ($params as $name => $value) {
                $elements[] = "{$name}=" . urlencode($value);
            }

            return implode("&", $elements);
        }
    }

    public static function get($request)
    {
        $request["method"] = "GET";

        return self::exec($request);
    }

    public static function post($request)
    {
        $request["method"] = "POST";

        return self::exec($request);
    }

    public static function put($request)
    {
        $request["method"] = "PUT";

        return self::exec($request);
    }

    public static function delete($request)
    {
        $request["method"] = "DELETE";

        return self::exec($request);
    }
}

class MercadoPagoException extends Exception
{
    public function __construct($message, $code = 500, Exception $previous = null)
    {
        // Default code 500
        parent::__construct($message, $code, $previous);
    }
}
