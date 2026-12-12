<?php

/**
 * 有赞支付开放平台客户端。
 *
 * 参考 Pro 版协议实现，适配易支付经典版的 PHP 插件运行环境。
 */
class YouzanClient
{
    const GATEWAY = 'https://open.gaohuitong.com/api/auth_exempt/';
    const SIGN_TYPE = 'SHA256withRSA';

    private $merchantId;
    private $merchantPrivateKey;
    private $platformPublicKey;
    private $publicKeyId;

    public function __construct($merchantId, $merchantPrivateKey, $platformPublicKey, $publicKeyId)
    {
        $this->merchantId = trim((string)$merchantId);
        $this->merchantPrivateKey = trim((string)$merchantPrivateKey);
        $this->platformPublicKey = trim((string)$platformPublicKey);
        $this->publicKeyId = trim((string)$publicKeyId);

        if ($this->merchantId === '' || $this->merchantPrivateKey === ''
            || $this->platformPublicKey === '' || $this->publicKeyId === '') {
            throw new Exception('请完整配置有赞商户号、商户私钥、平台公钥和公钥唯一标识');
        }
    }

    public function execute($service, array $params)
    {
        if (!preg_match('/^[a-z][a-z0-9_.]+\/[0-9]+\.[0-9]+\.[0-9]+$/iD', (string)$service)) {
            throw new Exception('有赞接口名称格式无效');
        }

        $timestamp = (string)time();
        $nonce = bin2hex(random_bytes(16));
        $body = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            throw new Exception('有赞请求数据编码失败');
        }

        $headers = [
            'signtype' => self::SIGN_TYPE,
            'publickeyid' => $this->publicKeyId,
            'timestamp' => $timestamp,
            'noncestr' => $nonce,
            'sign' => $this->signRequest($service, $timestamp, $nonce, $body),
            'mchid' => $this->merchantId,
        ];
        list($responseHeaders, $responseBody, $statusCode) = $this->post(
            self::GATEWAY . $service,
            $body,
            $headers
        );

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new Exception('有赞接口返回 HTTP ' . $statusCode);
        }
        $result = json_decode($responseBody, true);
        if (!is_array($result)) {
            throw new Exception('有赞接口返回数据格式无效');
        }
        if (isset($result['success']) && $result['success'] === true) {
            if (!$this->verifyResponse($responseHeaders, $responseBody)) {
                throw new Exception('有赞接口返回数据验签失败');
            }
            return is_array($result['data'] ?? null) ? $result['data'] : $result;
        }
        $message = isset($result['message']) && is_string($result['message'])
            ? trim($result['message']) : '';
        throw new Exception($message !== '' ? mb_substr($message, 0, 240, 'UTF-8') : '有赞接口请求失败');
    }

    public function verifyNotify($body, array $headers = null)
    {
        $headers = $headers === null ? self::requestHeaders() : $headers;
        $headers = self::normalizeHeaders($headers);
        $signature = $headers['youzan-sign'] ?? '';
        $timestamp = $headers['youzan-timestamp'] ?? '';
        $nonce = $headers['youzan-noncestr'] ?? '';
        if (!is_string($body) || $body === '' || $signature === '' || $timestamp === '' || $nonce === '') {
            return false;
        }
        return $this->verifySign($body, $timestamp, $nonce, $signature);
    }

    public function verifyResponse($headers, $body)
    {
        if (is_string($headers)) {
            $headers = self::parseHeaderBlock($headers);
        }
        if (!is_array($headers)) {
            return false;
        }
        $headers = self::normalizeHeaders($headers);
        $signature = $headers['youzan-sign'] ?? '';
        $timestamp = $headers['youzan-timestamp'] ?? '';
        $nonce = $headers['youzan-noncestr'] ?? '';
        if ($signature === '' || $timestamp === '' || $nonce === '' || !is_string($body)) {
            return false;
        }
        return $this->verifySign($body, $timestamp, $nonce, $signature);
    }

    private function signRequest($service, $timestamp, $nonce, $body)
    {
        $parts = explode('/', $service, 2);
        if (count($parts) !== 2 || strpos($parts[0], '.') === false) {
            throw new Exception('有赞接口签名参数无效');
        }
        $lastDot = strrpos($parts[0], '.');
        $canonicalService = substr_replace($parts[0], '_', $lastDot, 1) . '_' . $parts[1];
        $canonical = $canonicalService . "\n" . $timestamp . "\n" . $nonce . "\n"
            . $body . "\n" . $this->merchantId . "\n";
        $key = openssl_pkey_get_private($this->privateKeyPem());
        if (!$key) {
            throw new Exception('有赞商户私钥无效');
        }
        $ok = openssl_sign($canonical, $signature, $key, OPENSSL_ALGO_SHA256);
        if (is_resource($key)) {
            openssl_free_key($key);
        }
        if (!$ok) {
            throw new Exception('有赞请求签名失败');
        }
        return base64_encode($signature);
    }

    private function verifySign($body, $timestamp, $nonce, $signature)
    {
        if (!is_string($timestamp) || !ctype_digit($timestamp)
            || !is_string($nonce) || $nonce === ''
            || !is_string($signature) || base64_decode($signature, true) === false) {
            return false;
        }
        $canonical = $body . "\n" . $timestamp . "\n" . $nonce . "\n";
        $key = openssl_pkey_get_public($this->publicKeyPem());
        if (!$key) {
            throw new Exception('有赞平台公钥无效');
        }
        $verified = openssl_verify($canonical, base64_decode($signature, true), $key, OPENSSL_ALGO_SHA256);
        if (is_resource($key)) {
            openssl_free_key($key);
        }
        return $verified === 1;
    }

    private function privateKeyPem()
    {
        if (strpos($this->merchantPrivateKey, '-----BEGIN ') !== false) {
            return $this->merchantPrivateKey;
        }
        $key = preg_replace('/\s+/', '', $this->merchantPrivateKey);
        return "-----BEGIN RSA PRIVATE KEY-----\n"
            . chunk_split($key, 64, "\n")
            . "-----END RSA PRIVATE KEY-----\n";
    }

    private function publicKeyPem()
    {
        if (strpos($this->platformPublicKey, '-----BEGIN ') !== false) {
            return $this->platformPublicKey;
        }
        $key = preg_replace('/\s+/', '', $this->platformPublicKey);
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split($key, 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private function post($url, $body, array $headers)
    {
        if (!function_exists('curl_init')) {
            throw new Exception('PHP 未启用 cURL 扩展');
        }
        $requestHeaders = [];
        foreach ($headers as $name => $value) {
            $requestHeaders[] = $name . ': ' . $value;
        }
        $requestHeaders[] = 'Content-Type: application/json; charset=utf-8';
        $requestHeaders[] = 'Accept: application/json';

        $responseHeaders = [];
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => function($curl, $line) use (&$responseHeaders) {
                $length = strlen($line);
                $trimmed = trim($line);
                if ($trimmed === '') {
                    return $length;
                }
                if (stripos($trimmed, 'HTTP/') === 0) {
                    $responseHeaders = [];
                    return $length;
                }
                $separator = strpos($line, ':');
                if ($separator !== false) {
                    $name = strtolower(trim(substr($line, 0, $separator)));
                    $responseHeaders[$name] = trim(substr($line, $separator + 1));
                }
                return $length;
            },
        ]);
        $responseBody = curl_exec($curl);
        $curlError = curl_error($curl);
        $statusCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($responseBody === false) {
            throw new Exception('有赞接口连接失败：' . ($curlError ?: '网络错误'));
        }
        if (strlen($responseBody) > 1048576) {
            throw new Exception('有赞接口返回数据过大');
        }
        return [$responseHeaders, $responseBody, $statusCode];
    }

    private static function requestHeaders()
    {
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        if (!is_array($headers)) {
            $headers = [];
        }
        foreach ($_SERVER as $name => $value) {
            if (strpos($name, 'HTTP_') === 0) {
                $headerName = str_replace('_', '-', strtolower(substr($name, 5)));
                if (!isset($headers[$headerName])) {
                    $headers[$headerName] = $value;
                }
            }
        }
        return $headers;
    }

    private static function normalizeHeaders(array $headers)
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $normalized[strtolower(trim($name))] = trim((string)$value);
            }
        }
        return $normalized;
    }

    private static function parseHeaderBlock($headers)
    {
        $normalized = [];
        foreach (preg_split('/\r\n|\n|\r/', (string)$headers) as $line) {
            $separator = strpos($line, ':');
            if ($separator !== false) {
                $normalized[strtolower(trim(substr($line, 0, $separator)))] = trim(substr($line, $separator + 1));
            }
        }
        return $normalized;
    }
}
