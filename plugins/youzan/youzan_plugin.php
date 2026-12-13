<?php

class youzan_plugin
{
    public static $info = [
        'name' => 'youzan',
        'showname' => '有赞支付',
        'version' => '1.0.0',
        'author' => '有赞',
        'link' => 'https://www.youzan.com/',
        'types' => ['alipay', 'wxpay'],
        'transtypes' => [],
        'inputs' => [
            'reqtype' => [
                'name' => '商户模式',
                'type' => 'select',
                'options' => [0 => '普通商户', 1 => '服务商'],
                'value' => '0',
            ],
            'appid' => ['name' => '商户号', 'type' => 'input', 'note' => '有赞支付商户号 mch_id'],
            'appkey' => ['name' => '商户私钥', 'type' => 'textarea', 'note' => 'RSA 私钥，可粘贴 PEM 或纯密钥'],
            'appsecret' => ['name' => '有赞支付公钥', 'type' => 'textarea', 'note' => '平台 RSA 公钥，可粘贴 PEM 或纯密钥'],
            'publickeyid' => ['name' => '公钥唯一标识', 'type' => 'input', 'note' => '有赞平台提供的 publickeyid'],
            'appmchid' => ['name' => '二级商户号', 'type' => 'input', 'note' => '仅服务商模式填写'],
        ],
        'select_alipay' => [
            '1' => '支付宝生活号 JSAPI',
            '2' => '支付宝收银台',
        ],
        'select_wxpay' => [
            '1' => '微信公众号 JSAPI',
            '2' => '微信收银台',
            '3' => '微信小程序',
            '4' => '微信 H5',
        ],
        'note' => '请在渠道配置中填写有赞商户号、RSA 密钥和公钥唯一标识；微信公众号或小程序支付需绑定对应的微信应用。'
            . '<br><br><strong>主动查单监控</strong>'
            . '<br>启动命令：php server.php'
            . '<br>进程目录：/www/wwwroot/mpay/plugins/youzan'
            . '<br>监控本插件所有通道：php server.php'
            . '<br>监控指定通道：php server.php 通道ID',
        'bindwxmp' => true,
        'bindwxa' => true,
    ];

    private static function configValue($key, $default = '')
    {
        global $channel;
        return isset($channel[$key]) && is_scalar($channel[$key]) ? trim((string)$channel[$key]) : $default;
    }

    private static function getClient()
    {
        require_once PAY_ROOT . 'YouzanClient.php';
        return new YouzanClient(
            self::configValue('appid'),
            self::configValue('appkey'),
            self::configValue('appsecret'),
            self::configValue('publickeyid')
        );
    }

    private static function isPartner()
    {
        return self::configValue('reqtype', '0') === '1';
    }

    private static function merchantParams()
    {
        global $channel;
        if (self::isPartner()) {
            $subMerchant = self::configValue('appmchid');
            if ($subMerchant === '') {
                throw new Exception('服务商模式需要填写二级商户号');
            }
            return ['sub_mch_id' => $subMerchant];
        }
        return ['mch_id' => self::configValue('appid')];
    }

    private static function payToolEnabled($tool)
    {
        global $channel;
        $value = isset($channel['apptype']) ? $channel['apptype'] : [];
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return false;
        }
        return in_array((string)$tool, array_map('strval', $value), true);
    }

    private static function customerServiceEnabled()
    {
        global $conf;
        return !empty($conf['wework_payopen']) || !empty($conf['wxappkf_payopen']);
    }

    private static function cashierExpiresAt()
    {
        global $order;
        $createdAt = !empty($order['addtime']) ? strtotime((string)$order['addtime']) : false;
        return ($createdAt !== false ? $createdAt : time()) + 1800;
    }

    private static function cashierToken($tradeNo, $expiresAt, $cashierDomain)
    {
        global $order;
        if (!defined('SYS_KEY')) throw new Exception('系统签名密钥未加载');
        $data = $tradeNo . '|' . (int)$order['channel'] . '|' . (int)$expiresAt;
        $data .= '|' . $cashierDomain;
        return hash_hmac('sha256', $data, SYS_KEY);
    }

    private static function cashierIdentityCookieName($tradeNo)
    {
        return 'youzan_cashier_' . substr(hash('sha256', $tradeNo), 0, 16);
    }

    private static function cashierIdentityToken($tradeNo, $expiresAt, $openid, $cashierDomain)
    {
        global $order;
        if (!defined('SYS_KEY')) throw new Exception('系统签名密钥未加载');
        $data = $tradeNo . '|' . (int)$order['channel'] . '|' . (int)$expiresAt;
        $data .= '|' . $openid . '|' . $cashierDomain;
        return hash_hmac('sha256', $data, SYS_KEY);
    }

    private static function verifyCashierRequest($tradeNo)
    {
        $token = $_GET['token'] ?? '';
        $expiresAt = $_GET['expires'] ?? '';
        if (!is_string($token) || $token === '' || !is_scalar($expiresAt)
            || !ctype_digit((string)$expiresAt)) return false;
        $expiresAt = (int)$expiresAt;
        if ($expiresAt <= time() || $expiresAt > self::cashierExpiresAt()) return false;
        try {
            $cashierDomain = select_cashier_domain($tradeNo, $expiresAt);
            return hash_equals(self::cashierToken($tradeNo, $expiresAt, $cashierDomain), $token)
                && hash_equals($cashierDomain, self::currentCashierDomain());
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function cashierEntryUrl($tradeNo, $cashierDomain)
    {
        $expiresAt = self::cashierExpiresAt();
        $query = http_build_query([
            'cashier' => '1',
            'expires' => $expiresAt,
            'token' => self::cashierToken($tradeNo, $expiresAt, $cashierDomain),
        ], '', '&', PHP_QUERY_RFC3986);
        $path = 'pay/oauth/' . rawurlencode($tradeNo) . '/?' . $query;
        return self::siteUrl($path, $cashierDomain);
    }

    private static function customerServiceUrl($tradeNo, $entryUrl)
    {
        global $conf, $order;
        try {
            if (!empty($conf['wework_payopen'])) {
                return (string)\lib\Payment::getWxkfPayUrl($entryUrl);
            }
            if (!empty($conf['wxappkf_payopen']) && (int)($conf['wxappkf_applet'] ?? 0) > 0) {
                \lib\Payment::updateOrderPayUrl($tradeNo, $entryUrl);
                $path = !empty($conf['wxappkf_path']) ? $conf['wxappkf_path'] : 'pages/kefupay/pay';
                $query = http_build_query([
                    'orderid' => $tradeNo,
                    'money' => $order['realmoney'],
                ], '', '&', PHP_QUERY_RFC3986);
                $wechat = new \lib\wechat\WechatAPI((int)$conf['wxappkf_applet']);
                return (string)$wechat->generate_scheme($path, $query);
            }
        } catch (Throwable $e) {
            return '';
        }
        return '';
    }

    private static function cashierPage()
    {
        global $channel, $order;
        $orderStatus = (int)($order['status'] ?? -1);
        if ($orderStatus === 1) {
            $callback = creat_callback($order);
            return ['type' => 'return', 'url' => $callback['return']];
        }
        if ($orderStatus !== 0) {
            return ['type' => 'error', 'msg' => '订单已完成，请勿重复支付'];
        }
        if (self::cashierExpiresAt() <= time()) {
            return ['type' => 'error', 'msg' => '订单已过期，请重新发起支付'];
        }
        if (empty($channel['appwxmp']) || !\lib\Channel::getWeixin((int)$channel['appwxmp'])) {
            return ['type' => 'error', 'msg' => '当前有赞通道未配置微信扫码所需的公众号'];
        }
        $tradeNo = self::getTradeNo();
        try {
            $cashierDomain = select_cashier_domain($tradeNo, self::cashierExpiresAt());
        } catch (Throwable $e) {
            return ['type' => 'error', 'msg' => '收银台域名配置无效或暂时无法分配'];
        }
        $entryUrl = self::cashierEntryUrl($tradeNo, $cashierDomain);
        // 共用页面只负责展示，有赞身份和支付流程仍由当前插件处理。
        return [
            'type' => 'page',
            'page' => 'wechat_coco',
            'expire' => self::cashierExpiresAt(),
            'data' => [
                'cashier_stage' => 'cashier',
                'cashier_entry_url' => $entryUrl,
                'cashier_service_url' => self::customerServiceEnabled()
                    ? self::customerServiceUrl($tradeNo, $entryUrl) : '',
            ],
        ];
    }

    private static function wechatCashierConfirm()
    {
        global $DB, $channel, $order;
        $tradeNo = self::getTradeNo();
        if (!self::verifyCashierRequest($tradeNo) || !checkwechat()
            || (int)($order['status'] ?? -1) !== 0
            || (int)($order['channel'] ?? 0) !== (int)($channel['id'] ?? 0)) {
            return ['type' => 'error', 'msg' => '收银台链接已失效，请重新打开订单'];
        }
        $wxInfo = !empty($channel['appwxmp'])
            ? \lib\Channel::getWeixin((int)$channel['appwxmp']) : null;
        if (!$wxInfo || empty($wxInfo['appid'])) {
            return ['type' => 'error', 'msg' => '当前有赞通道未配置微信扫码所需的公众号'];
        }
        try {
            $cashierDomain = select_cashier_domain($tradeNo, (int)$_GET['expires']);
            // 扫码后静默取用户标识，并在显示确认页前写入订单。
            $openid = wechat_oauth($wxInfo);
            if (!is_string($openid) || $openid === '') throw new RuntimeException('微信身份获取失败');
            $blocks = checkBlockUser($openid, $tradeNo);
            if ($blocks) return $blocks;
            $stored = $DB->getRow(
                'SELECT buyer,status,channel FROM pre_order WHERE trade_no=:trade LIMIT 1',
                [':trade' => $tradeNo]
            );
            if (!$stored || (int)$stored['status'] !== 0 || (int)$stored['channel'] !== (int)$channel['id']) {
                return ['type' => 'error', 'msg' => '订单已完成或支付通道不匹配'];
            }
            if (!empty($stored['buyer']) && !hash_equals((string)$stored['buyer'], $openid)) {
                return ['type' => 'error', 'msg' => '此订单已绑定其他微信用户'];
            }
            if (empty($stored['buyer'])) {
                $DB->exec(
                    "UPDATE pre_order SET buyer=:buyer WHERE trade_no=:trade AND channel=:channel
                     AND status=0 AND (buyer IS NULL OR buyer='')",
                    [':buyer' => $openid, ':trade' => $tradeNo, ':channel' => (int)$channel['id']]
                );
            }
            $stored = $DB->getRow(
                'SELECT buyer,status,channel FROM pre_order WHERE trade_no=:trade LIMIT 1',
                [':trade' => $tradeNo]
            );
            if (!$stored || (int)$stored['status'] !== 0 || (int)$stored['channel'] !== (int)$channel['id']
                || !is_string($stored['buyer']) || !hash_equals($stored['buyer'], $openid)) {
                return ['type' => 'error', 'msg' => '微信身份保存失败，请重新扫码'];
            }
            $cookieName = self::cashierIdentityCookieName($tradeNo);
            $cookieOptions = [
                'expires' => (int)$_GET['expires'],
                'path' => '/',
                'secure' => function_exists('is_https') && is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ];
            if (!setcookie(
                $cookieName,
                self::cashierIdentityToken(
                    $tradeNo,
                    (int)$_GET['expires'],
                    $openid,
                    $cashierDomain
                ),
                $cookieOptions
            )) {
                return ['type' => 'error', 'msg' => '微信身份确认失败，请重新扫码'];
            }
            $order['buyer'] = $openid;
            $query = http_build_query([
                'cashier' => '1',
                'expires' => $_GET['expires'],
                'token' => $_GET['token'],
            ], '', '&', PHP_QUERY_RFC3986);
            return [
                'type' => 'page',
                'page' => 'wechat_coco',
                'expire' => self::cashierExpiresAt(),
                'data' => [
                    'cashier_stage' => 'confirm',
                    'cashier_submit_url' => self::siteUrl(
                        'pay/wxjspay/' . rawurlencode($tradeNo) . '/?' . $query,
                        $cashierDomain
                    ),
                ],
            ];
        } catch (Throwable $e) {
            return ['type' => 'error', 'msg' => '微信身份校验失败，请重新扫描收银台二维码'];
        }
    }

    private static function siteUrl($path, $base = null)
    {
        global $conf;
        if ($base === null) {
            $base = isset($conf['localurl']) ? trim((string)$conf['localurl']) : '';
            if ($base === '') {
                $https = function_exists('is_https') && is_https();
                $base = ($https ? 'https://' : 'http://')
                    . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/';
            }
        }
        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }

    private static function currentCashierDomain()
    {
        $scheme = function_exists('is_https') && is_https() ? 'https' : 'http';
        $host = isset($_SERVER['HTTP_HOST']) ? trim((string)$_SERVER['HTTP_HOST']) : '';
        $domains = parse_cashier_domains($scheme . '://' . $host . '/');
        if (!$domains) throw new Exception('当前收银台域名无效');
        return $domains[0];
    }

    private static function notifyUrl($path)
    {
        global $conf;
        $base = isset($conf['apiurl']) ? trim((string)$conf['apiurl']) : '';
        $parts = $base !== '' ? parse_url($base) : false;
        if ($parts && ($parts['scheme'] ?? '') === 'https'
            && !empty($parts['host'])
            && filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && !isset($parts['user'], $parts['pass'], $parts['query'], $parts['fragment'])
            && in_array($parts['path'] ?? '', ['', '/'], true)) {
            return rtrim($base, '/') . '/' . ltrim($path, '/');
        }
        return self::siteUrl($path);
    }

    private static function getTradeNo()
    {
        if (defined('TRADE_NO')) return (string)TRADE_NO;
        global $order;
        return isset($order['trade_no']) ? (string)$order['trade_no'] : '';
    }

    private static function addOrder($payTool, array $extra = [])
    {
        global $channel, $order, $ordername, $clientip;
        $tradeNo = self::getTradeNo();
        if ($tradeNo === '' || empty($order)) {
            throw new Exception('易支付订单信息不完整');
        }
        $merchantId = self::configValue('appid');
        $params = [
            'outer_trade_no' => $tradeNo,
            'trade_desc' => function_exists('mb_substr')
                ? mb_substr((string)$ordername, 0, 128, 'UTF-8')
                : substr((string)$ordername, 0, 128),
            'pay_amount' => (int)round((float)$order['realmoney'] * 100),
            'currency' => 'CNY',
            'mch_id' => $merchantId,
            'pay_tool' => $payTool,
            'user_ip' => (string)$clientip,
            'pay_notify_url' => self::notifyUrl('pay/notify/' . rawurlencode($tradeNo) . '/'),
            'expire_time' => date('Y-m-d H:i:s', time() + 1800),
        ];
        if (self::isPartner()) {
            $subMerchant = self::configValue('appmchid');
            if ($subMerchant === '') throw new Exception('服务商模式需要填写二级商户号');
            $params['sub_mch_id'] = $subMerchant;
        }
        if ($extra) $params['ext'] = $extra;

        return \lib\Payment::lockPayData($tradeNo, static function() use ($params, $tradeNo) {
            $client = self::getClient();
            $service = self::isPartner()
                ? 'youzan.pay.unified.partner.payopen.apply/1.0.0'
                : 'youzan.pay.unified.payopen.apply/1.0.0';
            $result = $client->execute($service, $params);
            $apiTradeNo = $result['acquire_no'] ?? ($result['trade_no'] ?? '');
            if (is_scalar($apiTradeNo) && (string)$apiTradeNo !== '') {
                global $DB;
                $DB->update('order', ['api_trade_no' => (string)$apiTradeNo], ['trade_no' => $tradeNo]);
            }
            return $result;
        });
    }

    private static function getPaymentUrl(array $result, $keys)
    {
        foreach ((array)$keys as $key) {
            if (isset($result[$key]) && is_string($result[$key]) && filter_var($result[$key], FILTER_VALIDATE_URL)) {
                return $result[$key];
            }
        }
        if (isset($result['deeplink']) && is_array($result['deeplink'])) {
            return self::getPaymentUrl($result['deeplink'], $keys);
        }
        return null;
    }

    public static function submit()
    {
        global $order, $mdevice;
        $tradeNo = self::getTradeNo();
        if (empty($order['typename'])) return ['type' => 'error', 'msg' => '订单支付方式不存在'];

        if ($order['typename'] === 'alipay') {
            if ($mdevice === 'alipay' && self::payToolEnabled('1')) {
                return ['type' => 'jump', 'url' => '/pay/alipayjs/' . rawurlencode($tradeNo) . '/?d=1'];
            }
            return ['type' => 'jump', 'url' => '/pay/alipay/' . rawurlencode($tradeNo) . '/'];
        }
        if ($order['typename'] === 'wxpay') {
            return ['type' => 'jump', 'url' => '/pay/wxpay/' . rawurlencode($tradeNo) . '/'];
        }
        return ['type' => 'error', 'msg' => '有赞插件不支持此支付方式'];
    }

    public static function mapi()
    {
        global $order, $method, $mdevice, $device, $channel;
        if (empty($order['typename'])) return ['type' => 'error', 'msg' => '订单支付方式不存在'];

        if ($order['typename'] === 'alipay') {
            if ($method === 'jsapi' || ($mdevice === 'alipay' && self::payToolEnabled('1'))) {
                return self::alipayjs();
            }
            return self::alipay();
        }
        if ($order['typename'] === 'wxpay') {
            $tradeNo = self::getTradeNo();
            return ['type' => 'jump', 'url' => self::siteUrl(
                'pay/wxpay/' . rawurlencode($tradeNo) . '/'
            )];
        }
        return ['type' => 'error', 'msg' => '有赞插件不支持此支付方式'];
    }

    public static function oauth()
    {
        global $order;
        if (empty($order['typename'])) return ['type' => 'error', 'msg' => '订单支付方式不存在'];
        if ($order['typename'] === 'wxpay') {
            if (isset($_GET['cashier']) && $_GET['cashier'] === '1') return self::wechatCashierConfirm();
            return self::cashierPage();
        }
        if ($order['typename'] === 'alipay') return self::alipayjs();
        return ['type' => 'error', 'msg' => '有赞插件不支持此支付方式'];
    }

    public static function alipay()
    {
        global $mdevice;
        if (!self::payToolEnabled('2')) {
            if (self::payToolEnabled('1')) return self::alipayjs();
            return ['type' => 'error', 'msg' => '当前有赞通道未开启支付宝支付方式'];
        }
        try {
            $result = self::addOrder('ALIPAY_JS');
            $url = self::getPaymentUrl($result, ['awake_pay_url', 'deeplink', 'pay_url']);
        } catch (Exception $e) {
            return ['type' => 'error', 'msg' => '支付宝下单失败：' . $e->getMessage()];
        }
        if (!$url) return ['type' => 'error', 'msg' => '有赞未返回支付宝收银台链接'];
        if ($mdevice === 'alipay' || (function_exists('checkalipay') && checkalipay())) {
            return ['type' => 'jump', 'url' => $url];
        }
        return ['type' => 'qrcode', 'page' => 'alipay_qrcode', 'url' => $url];
    }

    public static function alipayjs()
    {
        global $order, $method, $mdevice;
        try {
            if (!empty($order['sub_openid'])) {
                $buyerId = $order['sub_openid'];
            } else {
                $buyer = alipay_oauth();
                $buyerId = is_array($buyer) ? ($buyer[1] ?? '') : '';
            }
            if (!is_string($buyerId) || $buyerId === '') {
                return ['type' => 'error', 'msg' => '未获取到支付宝用户标识'];
            }
            $blocks = checkBlockUser($buyerId, self::getTradeNo());
            if ($blocks) return $blocks;
            $result = self::addOrder('ALIPAY_JS', ['buyer_id' => $buyerId]);
        } catch (Exception $e) {
            return ['type' => 'error', 'msg' => '支付宝下单失败：' . $e->getMessage()];
        }
        if ($method === 'jsapi') {
            $data = $result['trade_no'] ?? ($result['jsapi_params'] ?? null);
            if (is_array($data)) {
                return [
                    'type' => 'jsapi',
                    'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ];
            }
            if (is_string($data) && $data !== '') return ['type' => 'jsapi', 'data' => $data];
            $url = self::getPaymentUrl($result, ['awake_pay_url', 'deeplink', 'pay_url']);
            return $url ? ['type' => 'jump', 'url' => $url] : ['type' => 'error', 'msg' => '有赞未返回支付宝支付参数'];
        }
        $url = self::getPaymentUrl($result, ['awake_pay_url', 'deeplink', 'pay_url']);
        if ($url) return ['type' => 'jump', 'url' => $url];
        $tradeData = $result['trade_no'] ?? ($result['jsapi_params'] ?? null);
        if (is_string($tradeData)) {
            $decoded = json_decode($tradeData, true);
            if (is_array($decoded)) $tradeData = $decoded;
        }
        if (!is_array($tradeData)) return ['type' => 'error', 'msg' => '有赞未返回支付宝支付参数'];
        $redirect = isset($_GET['d']) && $_GET['d'] == '1' ? 'data.backurl' : '\'/pay/ok/' . self::getTradeNo() . '/\'';
        return ['type' => 'page', 'page' => 'alipay_jspay', 'data' => [
            'alipay_trade_no' => $tradeData['trade_no'] ?? $tradeData['tradeNo'] ?? '',
            'redirect_url' => $redirect,
        ]];
    }

    public static function wxpay()
    {
        try {
            return self::cashierPage();
        } catch (Exception $e) {
            return ['type' => 'error', 'msg' => '微信下单失败：' . $e->getMessage()];
        }
    }

    public static function wxjspay()
    {
        global $DB, $channel, $order, $method;
        if (!isset($_GET['cashier']) || $_GET['cashier'] !== '1') {
            return self::cashierPage();
        }

        try {
            $tradeNo = self::getTradeNo();
            if (!self::verifyCashierRequest($tradeNo) || !checkwechat()) {
                return ['type' => 'error', 'msg' => '请重新扫描收银台二维码'];
            }
            $cashierDomain = select_cashier_domain($tradeNo, (int)$_GET['expires']);
            $stored = $DB->getRow(
                'SELECT buyer,status,channel FROM pre_order WHERE trade_no=:trade LIMIT 1',
                [':trade' => $tradeNo]
            );
            if (!$stored || (int)$stored['status'] !== 0 || (int)$stored['channel'] !== (int)$order['channel']
                || empty($stored['buyer']) || empty($order['buyer'])
                || !hash_equals((string)$stored['buyer'], (string)$order['buyer'])) {
                return ['type' => 'error', 'msg' => '微信身份校验已失效，请重新扫描收银台二维码'];
            }
            $cookieName = self::cashierIdentityCookieName($tradeNo);
            $identityCookie = $_COOKIE[$cookieName] ?? '';
            if (!is_string($identityCookie) || !hash_equals(
                self::cashierIdentityToken(
                    $tradeNo,
                    (int)$_GET['expires'],
                    (string)$stored['buyer'],
                    $cashierDomain
                ),
                $identityCookie
            )) {
                return ['type' => 'error', 'msg' => '微信身份已失效，请重新扫描收银台二维码'];
            }
            $wxInfo = !empty($channel['appwxmp'])
                ? \lib\Channel::getWeixin((int)$channel['appwxmp']) : null;
            $openid = (string)$stored['buyer'];
            $appId = $wxInfo['appid'] ?? '';
            if (!is_string($openid) || $openid === '' || !is_string($appId) || $appId === '') {
                return ['type' => 'error', 'msg' => '未获取到匹配的微信公众号支付身份'];
            }
            $blocks = checkBlockUser($openid, self::getTradeNo());
            if ($blocks) return $blocks;

            $returnUrl = self::siteUrl('pay/return/' . rawurlencode($tradeNo) . '/');
            if (self::payToolEnabled('2')) {
                $result = self::addOrder('WX_JS', ['return_url' => $returnUrl]);
                $url = self::getPaymentUrl($result, ['awake_pay_url', 'deeplink', 'pay_url']);
                return $url
                    ? ['type' => 'jump', 'url' => $url]
                    : ['type' => 'error', 'msg' => '有赞未返回微信收银台链接'];
            }
            if (self::payToolEnabled('3')) {
                $result = self::addOrder('WX_APPLET', ['return_url' => $returnUrl]);
                $url = self::getPaymentUrl($result, ['urllink', 'deeplink', 'pay_url']);
                return $url
                    ? ['type' => 'jump', 'url' => $url]
                    : ['type' => 'error', 'msg' => '有赞未返回微信小程序收银台链接'];
            }
            if (self::payToolEnabled('4')) {
                $result = self::addOrder('WX_H5', ['type' => 'WAP', 'return_url' => $returnUrl]);
                $url = self::getPaymentUrl($result, ['awake_pay_url', 'deeplink', 'pay_url']);
                return $url
                    ? ['type' => 'jump', 'url' => $url]
                    : ['type' => 'error', 'msg' => '有赞未返回微信 H5 支付链接'];
            }
            if (!self::payToolEnabled('1')) {
                return ['type' => 'error', 'msg' => '当前有赞通道未开启微信支付方式'];
            }

            // 只有确认页按钮携带有效身份后才会执行到此处创建支付单。
            $result = self::addOrder('WX_JS', [
                'open_id' => $openid,
                'app_id' => $appId,
                'return_url' => $returnUrl,
            ]);
        } catch (Exception $e) {
            return ['type' => 'error', 'msg' => '微信公众号下单失败：' . $e->getMessage()];
        }

        if ($method === 'jsapi') {
            $data = $result['trade_no'] ?? ($result['jsapi_params'] ?? null);
            if (is_array($data)) $data = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($data) && $data !== '') return ['type' => 'jsapi', 'data' => $data];
        }
        $url = self::getPaymentUrl($result, ['awake_pay_url', 'deeplink', 'pay_url']);
        if ($url) return ['type' => 'jump', 'url' => $url];
        $params = $result['trade_no'] ?? ($result['jsapi_params'] ?? null);
        if (is_string($params)) {
            $decoded = json_decode($params, true);
            if (is_array($decoded)) $params = $decoded;
        }
        if (!is_array($params)) return ['type' => 'error', 'msg' => '有赞未返回微信 JSAPI 支付参数'];
        $redirect = isset($_GET['d']) && $_GET['d'] == '1' ? 'data.backurl' : '\'/pay/ok/' . self::getTradeNo() . '/\'';
        return ['type' => 'page', 'page' => 'wxpay_jspay', 'data' => [
            'jsApiParameters' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'redirect_url' => $redirect,
        ]];
    }

    public static function wxminipay()
    {
        global $channel, $order;
        $code = isset($_GET['code']) && is_string($_GET['code']) ? trim($_GET['code']) : '';
        if ($code === '') return ['type' => 'json', 'data' => ['code' => -1, 'msg' => 'code不能为空']];
        try {
            $wxInfo = \lib\Channel::getWeixin($channel['appwxa'] ?? 0);
            if (!$wxInfo) throw new Exception('请在通道配置中绑定微信小程序');
            $openid = wechat_applet_oauth($code, $wxInfo);
            if (!is_string($openid) || $openid === '') throw new Exception('未获取到微信小程序用户标识');
            $blocks = checkBlockUser($openid, self::getTradeNo());
            if ($blocks) return ['type' => 'json', 'data' => ['code' => -1, 'msg' => $blocks['msg']]];
            $result = self::addOrder('WX_APPLET', ['open_id' => $openid, 'app_id' => $wxInfo['appid']]);
            return ['type' => 'json', 'data' => ['code' => 0, 'data' => $result['trade_no'] ?? $result]];
        } catch (Exception $e) {
            return ['type' => 'json', 'data' => ['code' => -1, 'msg' => '微信小程序下单失败：' . $e->getMessage()]];
        }
    }

    public static function wxwappay()
    {
        return self::cashierPage();
    }

    public static function notify()
    {
        global $order;
        $body = file_get_contents('php://input');
        $result = ['type' => 'json', 'data' => ['success' => false, 'message' => 'sign fail']];
        try {
            $client = self::getClient();
            $data = json_decode($body, true);
            if (!is_array($data) || !$client->verifyNotify($body)) return $result;
            $tradeNo = self::getTradeNo();
            if (($data['outer_trade_no'] ?? null) !== $tradeNo) return $result;
            if (self::isSuccessfulNotify($data, $order)) {
                $endTime = self::formatEndTime($data['external_completed_at'] ?? ($data['completed_at'] ?? null));
                processNotify(
                    $order,
                    $data['trade_no'] ?? '',
                    isset($data['buyer_id']) && is_string($data['buyer_id']) ? $data['buyer_id'] : null,
                    $data['external_payment_no'] ?? '',
                    $data['external_out_payment_no'] ?? '',
                    $endTime
                );
            }
            return ['type' => 'json', 'data' => ['success' => true]];
        } catch (Exception $e) {
            return ['type' => 'json', 'data' => ['success' => false, 'message' => 'notify processing failed']];
        }
    }

    private static function isSuccessfulNotify(array $data, array $order)
    {
        return ($data['status'] ?? '') === 'SUCCESS'
            && (string)($data['outer_trade_no'] ?? '') === (string)($order['trade_no'] ?? '')
            && isset($data['trade_no']) && is_scalar($data['trade_no'])
            && trim((string)$data['trade_no']) !== '';
    }

    public static function return()
    {
        return ['type' => 'page', 'page' => 'return'];
    }

    public static function query($channel, $bizParam)
    {
        $tradeNo = isset($bizParam['trade_no']) ? (string)$bizParam['trade_no'] : '';
        if ($tradeNo === '') return ['code' => -1, 'msg' => '系统订单号不能为空'];
        $params = ['outer_trade_no' => $tradeNo];
        if ((string)($channel['reqtype'] ?? '0') === '1') {
            $params['sub_mch_id'] = (string)($channel['appmchid'] ?? '');
        } else {
            $params['mch_id'] = (string)($channel['appid'] ?? '');
        }
        try {
            $client = self::clientForChannel($channel);
            $service = (string)($channel['reqtype'] ?? '0') === '1'
                ? 'youzan.pay.unified.partner.payopen.query/1.0.0'
                : 'youzan.pay.unified.payopen.query/1.0.0';
            $data = $client->execute($service, $params);
            return self::normalizeQueryResult($bizParam, $data, $channel);
        } catch (Exception $e) {
            return ['code' => -1, 'msg' => $e->getMessage()];
        }
    }

    public static function refund($order)
    {
        global $channel;
        if (empty($order['api_trade_no'])) return ['code' => -1, 'msg' => '有赞订单号不存在，无法退款'];
        try {
            $params = [
                'out_refund_no' => (string)$order['refund_no'],
                'trade_no' => (string)$order['api_trade_no'],
                'refund_fee' => (int)round((float)$order['refundmoney'] * 100),
                'notify_url' => self::siteUrl('pay/refundnotify/' . rawurlencode((string)$order['trade_no']) . '/'),
            ] + self::merchantParams();
            $service = self::isPartner()
                ? 'youzan.pay.unified.partner.refundopen.apply/1.0.0'
                : 'youzan.pay.unified.refundopen.apply/1.0.0';
            $result = self::getClient()->execute($service, $params);
            $refundStatus = $result['refund_status'] ?? ($result['status'] ?? '');
            if ($refundStatus === 'APPLY_FAIL') return ['code' => -1, 'msg' => '有赞退款申请失败'];
            return [
                'code' => 0,
                'trade_no' => $result['trade_no'] ?? '',
                'refund_fee' => isset($result['refund_fee']) ? round(((float)$result['refund_fee']) / 100, 2) : $order['refundmoney'],
            ];
        } catch (Exception $e) {
            return ['code' => -1, 'msg' => $e->getMessage()];
        }
    }

    public static function refundnotify()
    {
        $body = file_get_contents('php://input');
        try {
            if (!self::getClient()->verifyNotify($body)) {
                return ['type' => 'json', 'data' => ['success' => false, 'message' => 'sign fail']];
            }
            return ['type' => 'json', 'data' => ['success' => true]];
        } catch (Exception $e) {
            return ['type' => 'json', 'data' => ['success' => false, 'message' => 'refund notify verification failed']];
        }
    }

    public static function _cron($channel)
    {
        global $DB, $CACHE;
        $channelId = (int)($channel['id'] ?? 0);
        if ($channelId <= 0) return '有赞通道编号无效';
        $lockName = 'youzan_query_' . $channelId;
        if ((int)$DB->getColumn('SELECT GET_LOCK(:name, 0)', [':name' => $lockName]) !== 1) {
            return self::cronMessage('有赞订单查询任务正在运行');
        }
        $count = 0;
        try {
            $cursorKey = 'yzq_batch_cursor_' . $channelId;
            $cursor = (string)$CACHE->read($cursorKey);
            $orders = $DB->getAll(
                "SELECT O.trade_no,O.realmoney,O.addtime,O.buyer,O.api_trade_no
                 FROM pre_order O
                 WHERE O.channel=:channel AND O.status=0
                   AND O.addtime>=DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                   AND O.trade_no>:cursor
                 ORDER BY O.trade_no ASC LIMIT 20",
                [':channel' => $channelId, ':cursor' => $cursor]
            );
            if (empty($orders) && $cursor !== '') {
                if (method_exists($CACHE, 'delete')) {
                    $CACHE->delete($cursorKey);
                } else {
                    $CACHE->save($cursorKey, '');
                }
                $orders = $DB->getAll(
                    "SELECT O.trade_no,O.realmoney,O.addtime,O.buyer,O.api_trade_no
                     FROM pre_order O
                     WHERE O.channel=:channel AND O.status=0
                       AND O.addtime>=DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                       AND O.trade_no>:cursor
                     ORDER BY O.trade_no ASC LIMIT 20",
                    [':channel' => $channelId, ':cursor' => '']
                );
            }
            if (empty($orders)) return self::cronMessage('有赞订单查询完成，检查 0 笔');
            foreach ($orders as $order) {
                try {
                    $result = self::query($channel, $order);
                    if (empty($result['code']) || (int)$result['code'] === 0) {
                        self::processQueryResult($order, $result, true);
                    }
                } catch (Exception $e) {
                    // One transient upstream error must not block later orders in the batch.
                }
                self::rememberBuyer($order['trade_no'], $order['buyer'] ?? '');
                $CACHE->save($cursorKey, (string)$order['trade_no']);
                $count++;
            }
            return self::cronMessage('有赞订单查询完成，检查 ' . $count . ' 笔');
        } finally {
            $DB->getColumn('SELECT RELEASE_LOCK(:name)', [':name' => $lockName]);
        }
    }

    private static function cronMessage($message)
    {
        echo $message . PHP_EOL;
        return $message;
    }

    private static function normalizeQueryResult($order, array $result, array $channel = [])
    {
        $amount = $result['pay_amount'] ?? null;
        if ((!is_int($amount) && !is_string($amount)) || !preg_match('/^[0-9]{1,12}$/D', (string)$amount)
            || (int)$amount <= 0) throw new Exception('有赞查询返回的支付金额无效');
        if (!is_string($result['outer_trade_no'] ?? null) || $result['outer_trade_no'] !== (string)$order['trade_no']) {
            throw new Exception('有赞查询返回的订单号不匹配');
        }
        if (!is_string($result['trade_no'] ?? null) || $result['trade_no'] === ''
            || (!empty($order['api_trade_no']) && $result['trade_no'] !== (string)$order['api_trade_no'])) {
            throw new Exception('有赞查询返回的支付单号不匹配');
        }
        if ((string)($channel['reqtype'] ?? '0') === '1'
            && (!is_string($result['sub_mch_id'] ?? null) || $result['sub_mch_id'] !== (string)($channel['appmchid'] ?? ''))) {
            throw new Exception('有赞查询返回的二级商户号不匹配');
        }
        if (isset($result['mch_id']) && (!is_string($result['mch_id']) || $result['mch_id'] !== (string)($channel['appid'] ?? ''))) {
            throw new Exception('有赞查询返回的商户号不匹配');
        }
        $paid = ($result['status'] ?? null) === 'SUCCESS';
        if ($paid && ($result['currency'] ?? null) !== 'CNY') throw new Exception('有赞查询返回的币种不匹配');
        return [
            'status' => $paid ? 1 : 0,
            'provider_status' => $result['status'] ?? '',
            'outer_trade_no' => $result['outer_trade_no'],
            'api_trade_no' => $result['trade_no'],
            'pay_amount' => (int)$amount,
            'money' => round((int)$amount / 100, 2),
            'bill_trade_no' => $result['external_payment_no'] ?? '',
            'bill_mch_trade_no' => $result['external_out_payment_no'] ?? '',
            'completed_at' => $result['external_completed_at'] ?? ($result['success_time'] ?? null),
        ];
    }

    public static function processQueryResult($order, array $result, $notify = true, $dryRun = false)
    {
        if ((int)($result['status'] ?? 0) !== 1
            || ($result['provider_status'] ?? null) !== 'SUCCESS'
            || (string)($result['outer_trade_no'] ?? '') !== (string)($order['trade_no'] ?? '')
            || !isset($result['pay_amount']) || !is_int($result['pay_amount'])
            || $result['pay_amount'] !== (int)round((float)$order['realmoney'] * 100)
            || (!empty($order['api_trade_no']) && (string)($result['api_trade_no'] ?? '') !== (string)$order['api_trade_no'])) {
            return false;
        }
        $endTime = self::formatEndTime($result['completed_at'] ?? null);
        if ($endTime === null) return false;
        if (empty($result['api_trade_no'])) return false;
        if ($dryRun) return true;
        $buyer = self::rememberBuyer((string)$order['trade_no'], (string)($order['buyer'] ?? ''));
        if ($notify) {
            processNotify(
                $order,
                $result['api_trade_no'],
                $buyer !== '' ? $buyer : null,
                $result['bill_trade_no'] ?? '',
                $result['bill_mch_trade_no'] ?? '',
                $endTime
            );
        } else {
            processReturn(
                $order,
                $result['api_trade_no'],
                $buyer !== '' ? $buyer : null,
                $result['bill_trade_no'] ?? '',
                $result['bill_mch_trade_no'] ?? '',
                $endTime
            );
        }
        return true;
    }

    private static function rememberBuyer($tradeNo, $buyer)
    {
        global $DB, $order;
        $buyer = is_string($buyer) ? trim($buyer) : '';
        if (!isset($DB) || !is_object($DB)) {
            if (isset($order['trade_no']) && (string)$order['trade_no'] === (string)$tradeNo && $buyer !== '') {
                $order['buyer'] = $buyer;
            }
            return $buyer;
        }
        if ($buyer !== '') {
            $stored = $DB->getColumn('SELECT buyer FROM pre_order WHERE trade_no=:trade', [':trade' => $tradeNo]);
            if (empty($stored)) {
                $DB->exec('UPDATE pre_order SET buyer=:buyer WHERE trade_no=:trade AND (buyer IS NULL OR buyer=\'\')', [
                    ':buyer' => $buyer,
                    ':trade' => $tradeNo,
                ]);
                $stored = $DB->getColumn('SELECT buyer FROM pre_order WHERE trade_no=:trade', [':trade' => $tradeNo]);
            }
            $buyer = $stored ? (string)$stored : $buyer;
        }
        if (isset($order['trade_no']) && (string)$order['trade_no'] === (string)$tradeNo && $buyer !== '') {
            $order['buyer'] = $buyer;
        }
        return $buyer;
    }

    private static function formatEndTime($value)
    {
        if (is_numeric($value)) {
            $seconds = (float)$value > 99999999999 ? (int)floor((float)$value / 1000) : (int)$value;
            return $seconds > 0 ? date('Y-m-d H:i:s', $seconds) : null;
        }
        if (!is_string($value) || trim($value) === '') return null;
        $timestamp = strtotime($value);
        return $timestamp !== false ? date('Y-m-d H:i:s', $timestamp) : null;
    }

    private static function clientForChannel($channel)
    {
        require_once __DIR__ . '/YouzanClient.php';
        $channel = (array)$channel;
        return new YouzanClient(
            $channel['appid'] ?? '',
            $channel['appkey'] ?? '',
            $channel['appsecret'] ?? '',
            $channel['publickeyid'] ?? ''
        );
    }

}
