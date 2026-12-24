<?php

class jeepay_plugin
{
	static public $info = [
		'name'        => 'jeepay', //支付插件英文名称，需和目录名称一致，不能有重复
		'showname'    => 'Jeepay聚合支付', //支付插件显示名称
		'author'      => 'Jeepay', //支付插件作者
		'link'        => 'https://www.jeequan.com/', //支付插件作者链接
		'types'       => ['alipay','wxpay','bank'], //支付插件支持的支付方式，可选的有alipay,qqpay,wxpay,bank
		'transtypes'  => ['alipay','wxpay','bank'], //支付插件支持的转账方式，可选的有alipay,qqpay,wxpay,bank
		'inputs' => [ //支付插件要求传入的参数以及参数显示名称，可选的有appid,appkey,appsecret,appurl,appmchid
			'appurl' => [
				'name' => '接口地址',
				'type' => 'input',
				'note' => '必须以http://或https://开头，以/结尾',
			],
			'appmchid' => [
				'name' => '商户号',
				'type' => 'input',
				'note' => '',
			],
			'appid' => [
				'name' => '应用AppId',
				'type' => 'input',
				'note' => '',
			],
			'appkey' => [
				'name' => '私钥AppSecret',
				'type' => 'textarea',
				'note' => '',
			],
		],
		'select_alipay' => [
			'1' => '支付宝扫码',
			'2' => '支付宝PC网站',
			'3' => '支付宝WAP',
			'7' => '支付宝APP',
			'4' => '支付宝生活号',
			'5' => '聚合扫码',
			'6' => 'WEB收银台',
		],
		'select_wxpay' => [
			'1' => '微信扫码',
			'2' => '微信H5',
			'7' => '微信APP',
			'3' => '微信公众号',
			'4' => '微信小程序',
			'5' => '聚合扫码',
			'6' => 'WEB收银台',
		],
		'select_bank' => [
			'1' => '云闪付扫码',
			'5' => '聚合扫码',
			'6' => 'WEB收银台',
		],
		'note' => '', //支付密钥填写说明
		'bindwxmp' => true, //是否支持绑定微信公众号
		'bindwxa' => true, //是否支持绑定微信小程序
	];

	static public function submit(){
		global $siteurl, $channel, $order, $sitename;

		if($order['typename']=='alipay'){
			return ['type'=>'jump','url'=>'/pay/alipay/'.TRADE_NO.'/'];
		}elseif($order['typename']=='wxpay'){
			if(self::usesWechatCashier($channel)){
				return ['type'=>'jump','url'=>'/pay/wxpay/'.TRADE_NO.'/'];
			}elseif(checkmobile()){
				return ['type'=>'jump','url'=>'/pay/wxwappay/'.TRADE_NO.'/'];
			}else{
				return ['type'=>'jump','url'=>'/pay/wxpay/'.TRADE_NO.'/'];
			}
		}elseif($order['typename']=='bank'){
			return ['type'=>'jump','url'=>'/pay/bank/'.TRADE_NO.'/'];
		}
	}

	static public function mapi(){
		global $siteurl, $channel, $order, $conf, $device, $mdevice;

		if($order['typename']=='alipay'){
			return self::alipay();
		}elseif($order['typename']=='wxpay'){
			if(self::usesWechatCashier($channel)){
				return ['type'=>'jump','url'=>$siteurl.'pay/wxpay/'.TRADE_NO.'/'];
			}elseif($device=='mobile'){
				return self::wxwappay();
			}else{
				return self::wxpay();
			}
		}elseif($order['typename']=='bank'){
			return self::bank();
		}
	}

	static private function make_sign($param, $key){
		ksort($param);
		$signstr = '';
	
		foreach($param as $k => $v){
			if($k != "sign" && $v!=''){
				$signstr .= $k.'='.$v.'&';
			}
		}
		$signstr .= 'key=' . $key;
		$sign = strtoupper(md5($signstr));
		return $sign;
	}

	static private function getMillisecond()
	{
		list($s1, $s2) = explode(' ', microtime());
		return (float)sprintf('%.0f', (floatval($s1) + floatval($s2)) * 1000);
	}

	static private function providerResponseSummary($raw, $result = null)
	{
		if(is_array($result)){
			$summary = [];
			foreach(['code', 'msg', 'errCode', 'errMsg', 'error', 'message', 'subCode', 'subMsg'] as $key){
				if(isset($result[$key]) && is_scalar($result[$key])) $summary[$key] = (string)$result[$key];
			}
			if(isset($result['data']) && is_array($result['data'])){
				foreach(['errCode', 'errMsg', 'error', 'message', 'payDataType'] as $key){
					if(isset($result['data'][$key]) && is_scalar($result['data'][$key])){
						$summary['data.'.$key] = (string)$result['data'][$key];
					}
				}
			}
			if($summary) return json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}

		$text = is_string($raw) ? trim(strip_tags($raw)) : '';
		$text = preg_replace('/\s+/u', ' ', $text) ?? $text;
		$text = preg_replace('/((?:sign|appkey|token|pass_ticket)\s*[=:]\s*)[^&\s,}]+/iu', '$1[redacted]', $text) ?? $text;
		if($text === '') return '空响应';
		return function_exists('mb_substr') ? mb_substr($text, 0, 500, 'UTF-8') : substr($text, 0, 500);
	}

	// 收银台入口有效期与订单创建时间绑定。
	static private function cashierExpiresAt()
	{
		global $order;
		$createdAt = strtotime((string)($order['addtime'] ?? ''));
		return ($createdAt !== false ? $createdAt : time()) + 1800;
	}

	static private function cashierSignature($purpose, $tradeNo, $expiresAt, $domain, $buyer = '')
	{
		global $order;
		if(!defined('SYS_KEY')) throw new Exception('系统签名密钥未加载');
		$payload = 'jeepay|'.$purpose.'|'.$tradeNo.'|'.(int)$order['channel'];
		$payload .= '|'.(int)$expiresAt.'|'.$domain;
		if($buyer !== '') $payload .= '|'.$buyer;
		return hash_hmac('sha256', $payload, SYS_KEY);
	}

	static private function cashierEntryUrl($tradeNo, $expiresAt, $domain)
	{
		$query = http_build_query([
			'cashier' => 'scan',
			'expires' => $expiresAt,
			'token' => self::cashierSignature('entry', $tradeNo, $expiresAt, $domain),
		], '', '&', PHP_QUERY_RFC3986);
		return rtrim($domain, '/').'/pay/wxjspay/'.rawurlencode($tradeNo).'/?'.$query;
	}

	static private function verifyCashierRequest($tradeNo)
	{
		global $order;
		$expiresAt = $_GET['expires'] ?? '';
		$token = $_GET['token'] ?? '';
		if(!is_scalar($expiresAt) || !ctype_digit((string)$expiresAt)
			|| !is_string($token) || $token === '') return false;

		$expiresAt = (int)$expiresAt;
		if($expiresAt <= time() || $expiresAt > self::cashierExpiresAt()) return false;
		try{
			$domain = select_cashier_domain($tradeNo, $expiresAt);
		}catch(Throwable $e){
			return false;
		}

		$scheme = function_exists('is_https') && is_https() ? 'https' : 'http';
		$host = isset($_SERVER['HTTP_HOST']) ? trim((string)$_SERVER['HTTP_HOST']) : '';
		$currentDomains = parse_cashier_domains($scheme.'://'.$host.'/');
		if(!$currentDomains || !hash_equals($domain, $currentDomains[0])) return false;

		$expected = self::cashierSignature('entry', $tradeNo, $expiresAt, $domain);
		if(!hash_equals($expected, $token)) return false;
		return [
			'expires' => $expiresAt,
			'domain' => $domain,
		];
	}

	static private function usesWechatCashier($channel)
	{
		$ways = $channel['apptype'];
		if(in_array('3', $ways, true)) return true;

		return self::usesWechatLiteCashier($channel);
	}

	static private function usesWechatLiteCashier($channel)
	{
		$ways = $channel['apptype'] ?? [];
		if(is_string($ways)) $ways = explode(',', $ways);
		if(!is_array($ways)) return false;
		$ways = array_map('strval', $ways);
		if($ways === ['4'] && (int)($channel['appwxa'] ?? 0) === 0
			&& (int)($channel['appwxmp'] ?? 0) === 0) return true;
		if(!in_array('6', $ways, true)) return false;

		// Unbound WX_LITE channels and option 6 use the relay page. Its button requests WX_LITE.
		return !array_intersect(['1', '4', '5', '7'], $ways);
	}

	static private function isCashierUrl($url)
	{
		$parts = is_string($url) ? parse_url($url) : false;
		return $parts && filter_var($url, FILTER_VALIDATE_URL)
			&& in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
			&& !empty($parts['host']);
	}

	static private function extractCashierUrl($payData)
	{
		if(is_string($payData)){
			$payData = trim($payData);
			if(self::isCashierUrl($payData)) return $payData;
			$decoded = json_decode($payData, true);
			if(!is_array($decoded)) return null;
			$payData = $decoded;
		}
		if(!is_array($payData)) return null;

		foreach(['cashier_url', 'cashierUrl', 'pay_url', 'payUrl', 'awake_pay_url', 'url', 'urllink'] as $key){
			if(isset($payData[$key]) && self::isCashierUrl($payData[$key])) return $payData[$key];
		}
		foreach(['data', 'payData', 'pay_data', 'result'] as $key){
			if(isset($payData[$key])){
				$url = self::extractCashierUrl($payData[$key]);
				if($url) return $url;
			}
		}
		return null;
	}

	static private function wechatLaunchUrl($cashierUrl, $cashierDomain)
	{
		$parts = parse_url($cashierUrl);
		if(!is_array($parts) || strtolower($parts['host'] ?? '') !== 'wxmpurl.cn') return $cashierUrl;

		$pathToken = trim((string)($parts['path'] ?? ''), '/');
		if(!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $pathToken)) return $cashierUrl;
		$domainHost = parse_url($cashierDomain, PHP_URL_HOST);
		if(!is_string($domainHost) || !preg_match('/^[A-Za-z0-9.-]+$/D', $domainHost)){
			throw new Exception('微信跳转域名无效');
		}

		// WeChat wraps this scheme in servicewechat.com/wxascheme/jump_wxa and adds its session pass_ticket.
		return 'weixin://dl/business/?'.http_build_query([
			't' => $pathToken,
			'domain' => $domainHost,
		], '', '&', PHP_QUERY_RFC3986);
	}

	static private function createWxLiteLaunchUrl($tradeNo, $cashierDomain)
	{
		self::clearCachedWebCashier($tradeNo);
		list($type, $payData) = self::addOrder('WX_LITE');
		$cashierUrl = self::extractCashierUrl($payData);
		if(!$cashierUrl){
			$returnedType = is_string($type) ? strtoupper($type) : 'UNKNOWN';
			throw new Exception('WX_LITE 返回 '.$returnedType.' 数据，但未包含有效收银台 URL');
		}
		return self::wechatLaunchUrl($cashierUrl, $cashierDomain);
	}

	// Discard only a legacy WEB_CASHIER response before creating the WX_LITE order.
	static private function clearCachedWebCashier($tradeNo)
	{
		global $DB, $order;
		$ext = $order['ext'] ?? '';
		if(!is_string($ext) || $ext === '') return;

		$cached = @unserialize($ext, ['allowed_classes' => false]);
		if(!is_array($cached) || ($cached[0] ?? null) !== 'payurl'
			|| !is_string($cached[1] ?? null)) return;

		$parts = parse_url($cached[1]);
		$path = is_array($parts) ? ($parts['path'] ?? '') : '';
		if(!is_string($path) || stripos($path, '/api/webCashier/') === false) return;

		if($DB->update('order', ['ext' => null], ['trade_no' => $tradeNo, 'ext' => $ext]) === false){
			throw new Exception('旧 WEB_CASHIER 缓存清理失败，请重新发起订单');
		}
		$order['ext'] = null;
	}

	static private function cashierPage()
	{
		global $channel, $order;
		$status = (int)($order['status'] ?? -1);
		if($status === 1){
			$callback = creat_callback($order);
			return ['type'=>'return', 'url'=>$callback['return']];
		}
		if($status !== 0) return ['type'=>'error', 'msg'=>'订单已完成，请勿重复支付'];
		if(!self::usesWechatCashier($channel)){
			return ['type'=>'error', 'msg'=>'Jeepay通道未开启微信收银台支付'];
		}

		$expiresAt = self::cashierExpiresAt();
		if($expiresAt <= time()) return ['type'=>'error', 'msg'=>'订单已过期，请重新发起支付'];
		try{
			$domain = select_cashier_domain(TRADE_NO, $expiresAt);
			$pageData = [
				'cashier_stage' => 'cashier',
				'cashier_entry_url' => self::cashierEntryUrl(TRADE_NO, $expiresAt, $domain),
			];
			if($channel['apptype'] === ['4'] && self::usesWechatLiteCashier($channel)){
				// 仅选微信小程序时，跳转按钮直达 WX_LITE，扫码入口负责采集用户标识。
				try{
					$pageData['cashier_wechat_jump_url'] = self::createWxLiteLaunchUrl(TRADE_NO, $domain);
				}catch(Throwable){
					// 保留二维码入口，扫码后可重试生成支付链接。
				}
			}
			return [
				'type' => 'page',
				'page' => 'wechat_coco',
				'expire' => $expiresAt,
				'data' => $pageData,
			];
		}catch(Throwable $e){
			return ['type'=>'error', 'msg'=>'收银台域名配置无效或暂时无法分配'];
		}
	}

	static private function cashierScan()
	{
		global $DB, $channel, $order;
		$tradeNo = TRADE_NO;
		$request = self::verifyCashierRequest($tradeNo);
		if(!$request){
			return ['type'=>'error', 'msg'=>'收银台链接已失效，请重新打开订单'];
		}
		if(!checkwechat()){
			return ['type'=>'error', 'msg'=>'请使用微信扫一扫，打开收银台二维码'];
		}
		if((int)($order['status'] ?? -1) !== 0 || (int)$order['channel'] !== (int)$channel['id']){
			return ['type'=>'error', 'msg'=>'订单已完成或支付通道不匹配'];
		}

		try{
			if((int)($channel['appwxmp'] ?? 0) > 0){
				$wxinfo = \lib\Channel::getWeixin((int)$channel['appwxmp']);
				if(!$wxinfo) return ['type'=>'error', 'msg'=>'支付通道绑定的微信公众号不存在'];
				$buyer = wechat_oauth($wxinfo);
			}else{
				$buyer = $_GET['channelUserId'] ?? '';
				if(!is_string($buyer) || $buyer === ''){
					$redirectUrl = self::cashierEntryUrl($tradeNo, $request['expires'], $request['domain']);
					$param = [
						'mchNo' => $channel['appmchid'],
						'appId' => $channel['appid'],
						'ifCode' => 'AUTO',
						'redirectUrl' => $redirectUrl,
						'reqTime' => self::getMillisecond(),
						'version' => '1.0',
						'signType' => 'MD5',
					];
					$param['sign'] = self::make_sign($param, $channel['appkey']);
					$jumpUrl = $channel['appurl'].'api/channelUserId/jump?'.http_build_query($param);
					return ['type'=>'jump', 'url'=>$jumpUrl];
				}
			}

			if(!is_string($buyer) || $buyer === '' || strlen($buyer) > 128){
				throw new Exception('微信用户标识获取失败');
			}
			$blocks = checkBlockUser($buyer, $tradeNo);
			if($blocks) return $blocks;

			$stored = $DB->getRow(
				'SELECT buyer,status,channel FROM pre_order WHERE trade_no=:trade LIMIT 1',
				[':trade' => $tradeNo]
			);
			if(!$stored || (int)$stored['status'] !== 0
				|| (int)$stored['channel'] !== (int)$channel['id']){
				return ['type'=>'error', 'msg'=>'订单已完成或支付通道不匹配'];
			}
			if(!empty($stored['buyer']) && !hash_equals((string)$stored['buyer'], $buyer)){
				return ['type'=>'error', 'msg'=>'此订单已绑定其他微信用户'];
			}
			if(empty($stored['buyer'])){
				$DB->exec(
					"UPDATE pre_order SET buyer=:buyer WHERE trade_no=:trade AND channel=:channel
					 AND status=0 AND (buyer IS NULL OR buyer='')",
					[':buyer'=>$buyer, ':trade'=>$tradeNo, ':channel'=>(int)$channel['id']]
				);
			}
			$stored = $DB->getRow(
				'SELECT buyer,status,channel FROM pre_order WHERE trade_no=:trade LIMIT 1',
				[':trade' => $tradeNo]
			);
			if(!$stored || (int)$stored['status'] !== 0
				|| (int)$stored['channel'] !== (int)$channel['id']
				|| !is_string($stored['buyer']) || !hash_equals($stored['buyer'], $buyer)){
				return ['type'=>'error', 'msg'=>'微信身份保存失败，请重新扫码'];
			}

			$cookieName = 'jeepay_cashier_'.substr(hash('sha256', $tradeNo), 0, 16);
			$cookieToken = self::cashierSignature(
				'identity', $tradeNo, $request['expires'], $request['domain'], $buyer
			);
			$cookieOptions = [
				'expires' => $request['expires'],
				'path' => '/',
				'secure' => function_exists('is_https') && is_https(),
				'httponly' => true,
				'samesite' => 'Lax',
			];
			if(!setcookie($cookieName, $cookieToken, $cookieOptions)){
				return ['type'=>'error', 'msg'=>'微信身份确认失败，请重新扫描收银台二维码'];
			}
			$order['buyer'] = $buyer;

			if(self::usesWechatLiteCashier($channel)){
				try{
					$launchUrl = self::createWxLiteLaunchUrl($tradeNo, $request['domain']);
				}catch(Throwable $e){
					return ['type'=>'error', 'msg'=>'WX_LITE 收银台生成失败：'.$e->getMessage()];
				}
				return [
					'type' => 'page',
					'page' => 'wechat_coco',
					'expire' => $request['expires'],
					'data' => [
						'cashier_stage' => 'confirm',
						'cashier_submit_url' => $launchUrl,
					],
				];
			}

			$payQuery = http_build_query([
				'cashier' => 'pay',
				'expires' => $request['expires'],
				'token' => $_GET['token'],
				'ajax' => '1',
			], '', '&', PHP_QUERY_RFC3986);
			$jsapiUrl = rtrim($request['domain'], '/').'/pay/wxjspay/'
				.rawurlencode($tradeNo).'/?'.$payQuery;
			return [
				'type' => 'page',
				'page' => 'wechat_coco',
				'expire' => $request['expires'],
				'data' => [
					'cashier_stage' => 'confirm',
					'cashier_jsapi_url' => $jsapiUrl,
				],
			];
		}catch(Throwable $e){
			return ['type'=>'error', 'msg'=>'微信身份校验失败，请重新扫描收银台二维码'];
		}
	}

	// 确认支付时校验订单绑定身份及当前浏览器的签名 Cookie。
	static private function cashierBuyer($tradeNo)
	{
		global $DB, $channel, $order;
		$request = self::verifyCashierRequest($tradeNo);
		if(!$request || !checkwechat() || (int)($order['status'] ?? -1) !== 0
			|| (int)$order['channel'] !== (int)$channel['id']) return false;

		$stored = $DB->getRow(
			'SELECT buyer,status,channel FROM pre_order WHERE trade_no=:trade LIMIT 1',
			[':trade' => $tradeNo]
		);
		if(!$stored || (int)$stored['status'] !== 0
			|| (int)$stored['channel'] !== (int)$channel['id'] || empty($stored['buyer'])) return false;

		$buyer = (string)$stored['buyer'];
		$cookieName = 'jeepay_cashier_'.substr(hash('sha256', $tradeNo), 0, 16);
		$cookie = $_COOKIE[$cookieName] ?? '';
		$expected = self::cashierSignature(
			'identity', $tradeNo, $request['expires'], $request['domain'], $buyer
		);
		return is_string($cookie) && hash_equals($expected, $cookie) ? $buyer : false;
	}

	static private function cashierResponseError($message)
	{
		if(($_GET['cashier'] ?? '') === 'pay' && (string)($_GET['ajax'] ?? '') === '1'){
			return ['type'=>'json', 'data'=>[
				'code'=>-1,
				'msg'=>(string)$message,
			]];
		}
		return ['type'=>'error', 'msg'=>$message];
	}

	//下单通用
	static private function addOrder($wayCode, $channelExtra = null){
		global $siteurl, $channel, $order, $ordername, $conf, $clientip;

		if(($_GET['r'] ?? null) == 1){
			$returnUrl = $siteurl.'pay/ok/'.TRADE_NO.'/';
		}else{
			$returnUrl = $siteurl.'pay/return/'.TRADE_NO.'/';
		}
		$apiurl = $channel['appurl'].'api/pay/unifiedOrder';
		$param = [
			'mchNo' => $channel['appmchid'],
			'appId' => $channel['appid'],
			'mchOrderNo' => TRADE_NO,
			'wayCode' => $wayCode,
			'amount' => round($order['realmoney']*100),
			'currency' => 'cny',
			'clientIp' => $clientip,
			'subject' => $ordername,
			'body' => $ordername,
			'notifyUrl' => $conf['localurl'].'pay/notify/'.TRADE_NO.'/',
			'returnUrl' => $returnUrl,
			'reqTime' => self::getMillisecond(),
			'version' => '1.0',
			'signType' => 'MD5',
		];
		if($channelExtra) $param['channelExtra'] = $channelExtra;

		$param['sign'] = self::make_sign($param, $channel['appkey']);

		return \lib\Payment::lockPayData(TRADE_NO, function() use($apiurl, $param) {
			$data = get_curl($apiurl, json_encode($param), 0, 0, 0, 0, 0, ['Content-Type: application/json']);
			$result = is_string($data) ? json_decode($data, true) : null;
			$responseSummary = self::providerResponseSummary($data, $result);
			if(!isset($result['code']) || $result['code'] != 0){
				$message = $result['msg'] ?? '';
				if(!is_array($result)){
					throw new Exception('Jeepay接口返回非JSON：'.$responseSummary);
				}
				$message = is_string($message) && $message !== '' ? $message : '返回数据解析失败';
				$code = isset($result['code']) && is_scalar($result['code']) ? '['.$result['code'].']' : '';
				throw new Exception('Jeepay下单失败'.$code.$message.'；原始摘要：'.$responseSummary);
			}

			$payment = $result['data'] ?? [];
			if(!empty($payment['errMsg']) && is_string($payment['errMsg'])){
				throw new Exception('['.($payment['errCode'] ?? '').']'.$payment['errMsg'].'；原始摘要：'.$responseSummary);
			}
			if(!empty($payment['error']) && is_string($payment['error'])){
				throw new Exception($payment['error'].'；原始摘要：'.$responseSummary);
			}
			$type = $payment['payDataType'] ?? '';
			if(!is_string($type)){
				throw new Exception('Jeepay 支付数据类型无效；原始摘要：'.$responseSummary);
			}
			return [strtolower($type), $payment['payData'] ?? null];
		});
	}

	//支付宝扫码支付
	static public function alipay(){
		global $channel, $device, $mdevice, $siteurl;
		if(in_array('3',$channel['apptype']) && ($device=='mobile' || checkmobile())){
			$wayCode = 'ALI_WAP';
		}elseif(in_array('2',$channel['apptype']) && ($device=='pc' || !checkmobile())){
			$wayCode = 'ALI_PC';
		}elseif(in_array('1',$channel['apptype'])){
			$wayCode = 'ALI_QR';
		}elseif(in_array('7',$channel['apptype'])){
			$wayCode = 'ALI_APP';
		}elseif(in_array('4',$channel['apptype'])){
			$qrcode_url = $siteurl.'pay/alipayjs/'.TRADE_NO.'/';
			return ['type'=>'qrcode','page'=>'alipay_qrcode','url'=>$qrcode_url];
		}elseif(in_array('5',$channel['apptype'])){
			$wayCode = 'QR_CASHIER';
		}elseif(in_array('6',$channel['apptype'])){
			$wayCode = 'WEB_CASHIER';
		}elseif(in_array('3',$channel['apptype'])){
			$qrcode_url = $siteurl.'pay/alipay/'.TRADE_NO.'/?r=1';
			return ['type'=>'qrcode','page'=>'alipay_qrcode','url'=>$qrcode_url];
		}else{
			return ['type'=>'error','msg'=>'当前支付通道没有开启的支付方式'];
		}

		try{
			list($type, $payData) = self::addOrder($wayCode);
		}catch(Exception $ex){
			return ['type'=>'error','msg'=>'支付宝下单失败！'.$ex->getMessage()];
		}

		if($wayCode == 'QR_CASHIER' && strpos($_SERVER['HTTP_USER_AGENT'], 'AlipayClient')===false && $mdevice!='alipay'){
			$type = 'codeurl';
		}

		if($type == 'payurl'){
			if(checkwechat()){
				return ['type'=>'page','page'=>'wxopen'];
			}
			return ['type'=>'jump','url'=>$payData];
		}elseif($type == 'form'){
			return ['type'=>'html','url'=>$payData];
		}else{
			return ['type'=>'qrcode','page'=>'alipay_qrcode','url'=>$payData];
		}
	}

	//支付宝生活号支付
	static public function alipayjs(){
		global $channel;

		if (!isset($_GET['channelUserId'])) {
			$apiurl = $channel['appurl'].'api/channelUserId/jump';
			$redirect_url = (is_https() ? 'https://' : 'http://').$_SERVER['HTTP_HOST'].$_SERVER['REQUEST_URI'];
			$param = [
				'mchNo' => $channel['appmchid'],
				'appId' => $channel['appid'],
				'ifCode' => 'AUTO',
				'redirectUrl' => $redirect_url,
				'reqTime' => self::getMillisecond(),
				'version' => '1.0',
				'signType' => 'MD5',
			];
			$param['sign'] = self::make_sign($param, $channel['appkey']);
			$jump_url = $apiurl.'?'.http_build_query($param);
			return ['type'=>'jump','url'=>$jump_url];
		}else{
			$openId = $_GET['channelUserId'];
		}

		$blocks = checkBlockUser($openId, TRADE_NO);
		if($blocks) return $blocks;

		try{
			$extra = json_encode(['buyerUserId' => $openId]);
			list($type, $payData) = self::addOrder('ALI_JSAPI', $extra);
		}catch(Exception $ex){
			return ['type'=>'error','msg'=>'支付宝下单失败！'.$ex->getMessage()];
		}

		if($type == 'payurl'){
			return ['type'=>'jump','url'=>$payData];
		}elseif($type == 'form'){
			return ['type'=>'html','url'=>$payData];
		}else{
			if($_GET['d']=='1'){
				$redirect_url='data.backurl';
			}else{
				$redirect_url='\'/pay/ok/'.TRADE_NO.'/\'';
			}
			$arr = json_decode($payData, true);
			return ['type'=>'page','page'=>'alipay_jspay','data'=>['alipay_trade_no'=>$arr['alipayTradeNo'], 'redirect_url'=>$redirect_url]];
		}
	}

	//微信扫码支付
	static public function wxpay(){
		global $channel, $device, $mdevice, $siteurl;
		if(self::usesWechatCashier($channel)){
			return self::cashierPage();
		}elseif(in_array('1',$channel['apptype'])){
			$wayCode = 'WX_NATIVE';
		}elseif(in_array('4',$channel['apptype']) || in_array('7',$channel['apptype'])){
			$qrcode_url = $siteurl.'pay/wxwappay/'.TRADE_NO.'/';
			return ['type'=>'qrcode','page'=>'wxpay_qrcode','url'=>$qrcode_url];
		}elseif(in_array('5',$channel['apptype'])){
			$wayCode = 'QR_CASHIER';
		}elseif(in_array('6',$channel['apptype'])){
			$wayCode = 'WEB_CASHIER';
		}else{
			return ['type'=>'error','msg'=>'当前支付通道没有开启的支付方式'];
		}
		try{
			list($type, $payData) = self::addOrder($wayCode);
		}catch(Exception $ex){
			return ['type'=>'error','msg'=>'微信支付下单失败！'.$ex->getMessage()];
		}

		if($wayCode == 'QR_CASHIER' && !checkwechat() && $mdevice!='wechat'){
			$type = 'codeurl';
		}
		if($type == 'payurl'){
			return ['type'=>'jump','url'=>$payData];
		}elseif($type == 'form'){
			return ['type'=>'html','url'=>$payData];
		}elseif (checkmobile() || $device=='mobile') {
			return ['type'=>'qrcode','page'=>'wxpay_wap','url'=>$payData];
		} else {
			return ['type'=>'qrcode','page'=>'wxpay_qrcode','url'=>$payData];
		}
	}

	//云闪付扫码支付
	static public function bank(){
		global $channel;
		if(in_array('1',$channel['apptype'])){
			$wayCode = 'YSF_NATIVE';
		}elseif(in_array('5',$channel['apptype'])){
			$wayCode = 'QR_CASHIER';
		}elseif(in_array('6',$channel['apptype'])){
			$wayCode = 'WEB_CASHIER';
		}else{
			return ['type'=>'error','msg'=>'当前支付通道没有开启的支付方式'];
		}

		try{
			list($type, $payData) = self::addOrder($wayCode);
		}catch(Exception $ex){
			return ['type'=>'error','msg'=>'云闪付下单失败！'.$ex->getMessage()];
		}

		if($type == 'payurl'){
			return ['type'=>'jump','url'=>$payData];
		}elseif($type == 'form'){
			return ['type'=>'html','url'=>$payData];
		}else{
			return ['type'=>'qrcode','page'=>'bank_qrcode','url'=>$payData];
		}
	}

	// The scanned user opens the cashier URL returned by the WX_LITE request.
	static private function cashierCheckout()
	{
		global $channel, $order;
		$tradeNo = TRADE_NO;
		$request = self::verifyCashierRequest($tradeNo);
		if(!$request || !checkwechat() || (int)($order['status'] ?? -1) !== 0
			|| (int)$order['channel'] !== (int)$channel['id']
			|| !self::usesWechatLiteCashier($channel)){
			return ['type'=>'error', 'msg'=>'收银台链接已失效，请重新打开订单'];
		}
		if(!self::cashierBuyer($tradeNo)){
			return ['type'=>'error', 'msg'=>'用户标识已失效，请返回中转页重新扫码'];
		}

		try{
			$launchUrl = self::createWxLiteLaunchUrl($tradeNo, $request['domain']);
		}catch(Exception $ex){
			return ['type'=>'error', 'msg'=>'WX_LITE 下单失败！'.$ex->getMessage()];
		}
		return ['type'=>'jump', 'url'=>$launchUrl];
	}

	//微信公众号支付
	static public function wxjspay(){
		global $siteurl, $channel, $order, $ordername, $conf, $method;
		$tradeNo = TRADE_NO;
		$cashierStage = $_GET['cashier'] ?? '';
		if($cashierStage === 'scan') return self::cashierScan();
		if($cashierStage === 'checkout') return self::cashierCheckout();
		if($cashierStage !== '' && $cashierStage !== 'pay'){
			return ['type'=>'error','msg'=>'收银台链接已失效，请重新发起订单'];
		}
		if($cashierStage === '' && (string)($_GET['d'] ?? '') !== '1'
			&& self::usesWechatCashier($channel)){
			return self::cashierPage();
		}

		if($cashierStage === 'pay'){
			if(($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
				|| (string)($_GET['ajax'] ?? '') !== '1'){
				return self::cashierResponseError('支付请求无效，请返回确认页重试');
			}
			$openid = self::cashierBuyer($tradeNo);
			if(!is_string($openid) || $openid === ''){
				return self::cashierResponseError('微信身份已失效，请重新扫描收银台二维码');
			}
		}else{
			// 普通微信公众号入口仍按现有方式直接获取支付身份。
			if((int)($channel['appwxmp'] ?? 0) > 0){
				$wxinfo = \lib\Channel::getWeixin((int)$channel['appwxmp']);
				if(!$wxinfo) return ['type'=>'error','msg'=>'支付通道绑定的微信公众号不存在'];
				$openid = wechat_oauth($wxinfo);
			}else{
				if (!isset($_GET['channelUserId'])) {
					$apiurl = $channel['appurl'].'api/channelUserId/jump';
					$redirect_url = (is_https() ? 'https://' : 'http://').$_SERVER['HTTP_HOST'].$_SERVER['REQUEST_URI'];
					$param = [
						'mchNo' => $channel['appmchid'],
						'appId' => $channel['appid'],
						'ifCode' => 'AUTO',
						'redirectUrl' => $redirect_url,
						'reqTime' => self::getMillisecond(),
						'version' => '1.0',
						'signType' => 'MD5',
					];
					$param['sign'] = self::make_sign($param, $channel['appkey']);
					$jump_url = $apiurl.'?'.http_build_query($param);
					return ['type'=>'jump','url'=>$jump_url];
				}else{
					$openid = $_GET['channelUserId'];
				}
			}
		}

		$blocks = checkBlockUser($openid, TRADE_NO);
		if($blocks) return self::cashierResponseError($blocks['msg'] ?? '支付账号被限制');
		
		//②、统一下单
		try{
			$extra = json_encode(['openid' => $openid]);
			list($type, $jsApiParameters) = self::addOrder('WX_JSAPI', $extra);
		}catch(Exception $ex){
			return self::cashierResponseError('微信支付下单失败！'.$ex->getMessage());
		}

		if($type === 'payurl'){
			$redirectData = json_decode((string)$jsApiParameters, true);
			$payUrl = is_array($redirectData)
				? ($redirectData['awake_pay_url'] ?? ($redirectData['pay_url'] ?? ($redirectData['payUrl'] ?? '')))
				: '';
			$urlParts = is_string($payUrl) ? parse_url($payUrl) : false;
			if(!$urlParts || !filter_var($payUrl, FILTER_VALIDATE_URL)
				|| !in_array(strtolower($urlParts['scheme'] ?? ''), ['http', 'https'], true)
				|| empty($urlParts['host'])){
				return self::cashierResponseError('Jeepay返回的微信支付链接无效');
			}
			if($cashierStage === 'pay'){
				return ['type'=>'json', 'data'=>['code'=>0, 'payurl'=>$payUrl]];
			}
			return ['type'=>'jump', 'url'=>$payUrl];
		}
		if($type !== 'wxapp'){
			return self::cashierResponseError('Jeepay微信下单返回了非JSAPI支付数据');
		}

		$paymentData = json_decode((string)$jsApiParameters, true);
		if(!is_array($paymentData)){
			return self::cashierResponseError('Jeepay未返回有效的微信JSAPI参数');
		}
		if(empty($paymentData['appId']) && !empty($paymentData['appid'])){
			$paymentData['appId'] = $paymentData['appid'];
			unset($paymentData['appid']);
		}
		if(empty($paymentData['appId']) && (int)($channel['appwxmp'] ?? 0) > 0){
			$wxinfo = \lib\Channel::getWeixin((int)$channel['appwxmp']);
			$paymentData['appId'] = $wxinfo['appid'] ?? '';
		}
		if(empty($paymentData['appId'])){
			return self::cashierResponseError('Jeepay支付参数缺少微信公众号AppId，请核对通道绑定');
		}
		if($cashierStage === 'pay'){
			return [
				'type' => 'json',
				'data' => ['code' => 0, 'data' => $paymentData],
			];
		}
		$jsApiParameters = json_encode($paymentData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if(!is_string($jsApiParameters)) return ['type'=>'error','msg'=>'微信JSAPI参数编码失败'];
		
		if((string)($_GET['d'] ?? '') === '1'){
			$redirect_url='data.backurl';
		}else{
			$redirect_url='\'/pay/ok/'.$tradeNo.'/\'';
		}
		return ['type'=>'page','page'=>'wxpay_jspay','data'=>['jsApiParameters'=>$jsApiParameters, 'redirect_url'=>$redirect_url]];
	}

	//微信小程序支付
	static public function wxminipay(){
		global $channel;

		header('Content-Type: application/json; charset=UTF-8');
		try{
			$code = $_GET['code'] ?? '';
			if(!is_string($code) || trim($code) === ''){
				throw new Exception('code不能为空');
			}

			$wxinfo = \lib\Channel::getWeixin((int)($channel['appwxa'] ?? 0));
			if(!$wxinfo){
				throw new Exception('支付通道绑定的微信小程序不存在');
			}
			$openid = wechat_applet_oauth(trim($code), $wxinfo);
			$blocks = checkBlockUser($openid, TRADE_NO);
			if($blocks){
				throw new Exception($blocks['msg']);
			}

			try{
				$extra = json_encode(['openid' => $openid]);
				list($type, $payData) = self::addOrder('WX_LITE', $extra);
			}catch(Exception $e){
				throw new Exception('微信支付下单失败！'.$e->getMessage(), 0, $e);
			}
			if($type !== 'wxapp'){
				throw new Exception('Jeepay 未返回小程序支付参数');
			}

			$payment = is_string($payData) ? json_decode($payData, true) : $payData;
			if(!is_array($payment)){
				throw new Exception('Jeepay 返回的小程序支付参数无法解析');
			}
			if(is_int($payment['timeStamp'] ?? null)){
				$payment['timeStamp'] = (string)$payment['timeStamp'];
			}
			foreach(['timeStamp', 'nonceStr', 'package', 'paySign'] as $field){
				if(!isset($payment[$field]) || !is_string($payment[$field]) || trim($payment[$field]) === ''){
					throw new Exception('Jeepay 小程序支付参数缺失或无效：'.$field);
				}
			}
			if(!ctype_digit($payment['timeStamp']) || (int)$payment['timeStamp'] <= 0){
				throw new Exception('Jeepay 小程序支付参数无效：timeStamp');
			}
			if(strpos($payment['package'], 'prepay_id=') !== 0 || trim(substr($payment['package'], 10)) === ''){
				throw new Exception('Jeepay 小程序支付参数无效：package');
			}
			$result = ['code'=>0, 'data'=>$payment];
		}catch(Exception $e){
			$result = ['code'=>-1, 'msg'=>$e->getMessage()];
		}

		exit(json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
	}

	//微信手机支付
	static public function wxwappay(){
		global $siteurl,$channel, $order, $ordername, $conf, $clientip;

		if(self::usesWechatCashier($channel)){
			return self::cashierPage();
		}elseif(in_array('2',$channel['apptype'])){ //H5支付
			try{
				list($type,$jump_url) = self::addOrder('WX_H5');
				return ['type'=>'jump','url'=>$jump_url];
			}catch(Exception $ex){
				return ['type'=>'error','msg'=>'微信H5支付下单失败！'.$ex->getMessage()];
			}
		}elseif(in_array('7',$channel['apptype'])){ //APP支付
			try{
				list($type,$code_url) = self::addOrder('WX_APP');
			}catch(Exception $ex){
				return ['type'=>'error','msg'=>'微信H5支付下单失败！'.$ex->getMessage()];
			}
			return ['type'=>'qrcode','page'=>'wxpay_h5','url'=>$code_url];
		}elseif(in_array('4',$channel['apptype']) && $channel['appwxa']>0){ //小程序支付
			$wxinfo = \lib\Channel::getWeixin($channel['appwxa']);
			if(!$wxinfo) return ['type'=>'error','msg'=>'支付通道绑定的微信小程序不存在'];
			try{
				$code_url = wxminipay_jump_scheme($wxinfo['id'], TRADE_NO);
			}catch(Exception $e){
				return ['type'=>'error','msg'=>$e->getMessage()];
			}
			return ['type'=>'scheme','page'=>'wxpay_mini','url'=>$code_url];
		}else{
			return self::wxpay();
		}
	}

	//异步回调
	static public function notify(){
		global $channel, $order;

		if(strpos($_SERVER['CONTENT_TYPE'], 'application/json')!==false){
			$data = file_get_contents('php://input');
			$arr = json_decode($data, true);
		}elseif(isset($_POST['sign'])){
			$arr = $_POST;
		}elseif(isset($_GET['sign'])){
			$arr = $_GET;
		}else{
			return ['type'=>'html','data'=>'no data'];
		}

		$sign = self::make_sign($arr,$channel['appkey']);

		if($sign===$arr["sign"]){
			if($arr['state'] == '2'){
				$out_trade_no = $arr['mchOrderNo'];
				$api_trade_no = $arr['payOrderId'];
				$money = $arr['amount'];
				$bill_trade_no = $arr['channelOrderNo'];

				if ($out_trade_no == TRADE_NO && $money==strval($order['realmoney']*100)) {
					processNotify($order, $api_trade_no, null, $bill_trade_no);
				}
				return ['type'=>'html','data'=>'success'];
			}else{
				return ['type'=>'html','data'=>'state='.$arr['state']];
			}
		}else{
			return ['type'=>'html','data'=>'fail'];
		}
	}

	//支付返回页面
	static public function return(){
		global $channel, $order;
		
		$sign = self::make_sign($_GET,$channel['appkey']);

		if($sign===$_GET["sign"]){
			if($_GET['state'] == '2'){
				$out_trade_no = daddslashes($_GET['mchOrderNo']);
				$api_trade_no = daddslashes($_GET['payOrderId']);
				$money = $_GET['amount'];

				if ($out_trade_no == TRADE_NO && $money==strval($order['realmoney']*100)) {
					processReturn($order, $api_trade_no);
				}else{
					return ['type'=>'error','msg'=>'订单信息校验失败'];
				}
			}else{
				return ['type'=>'page','page'=>'return'];
			}
		}else{
			return ['type'=>'error','msg'=>'签名验证失败'];
		}
	}

	//退款
	static public function refund($order){
		global $channel;
		if(empty($order))exit();

		$apiurl = $channel['appurl'].'api/refund/refundOrder';
		$param = [
			'mchNo' => $channel['appmchid'],
			'appId' => $channel['appid'],
			'payOrderId' => $order['api_trade_no'],
			'mchRefundNo' => $order['refund_no'],
			'refundAmount' => round($order['refundmoney']*100),
			'currency' => 'cny',
			'refundReason' => '申请退款',
			'reqTime' => self::getMillisecond(),
			'version' => '1.0',
			'signType' => 'MD5',
		];

		$param['sign'] = self::make_sign($param, $channel['appkey']);

		$data = get_curl($apiurl, json_encode($param), 0, 0, 0, 0, 0, ['Content-Type: application/json']);

		$result = json_decode($data, true);

		if (isset($result['code']) && $result['code'] == 0) {
			if($result['data']['errMsg']){
				return ['code'=>-1, 'msg'=>'['.$result['data']['errCode'].']'.$result['data']['errMsg']];
			}elseif($result['data']['error']){
				return ['code'=>-1, 'msg'=>$result['data']['error']];
			}
			return ['code'=>0, 'trade_no'=>$result['data']['refundOrderId'], 'refund_fee'=>$order['refundmoney']];
		} else {
			return ['code'=>-1, 'msg'=>$result['msg']?$result['msg']:'返回数据解析失败'];
		}
	}

	//转账
	static public function transfer($channel, $bizParam){
		global $clientip, $conf;
		if(empty($channel) || empty($bizParam))exit();
		$type = $bizParam['type'];
		if($type == 'alipay'){
			$entryType = 'ALIPAY_CASH';
		}elseif($type == 'wxpay'){
			$entryType = 'WX_CASH';
		}elseif($type == 'bank'){
			$entryType = 'BANK_CARD';
		}

		$apiurl = $channel['appurl'].'api/transferOrder';
		$param = [
			'mchNo' => $channel['appmchid'],
			'appId' => $channel['appid'],
			'mchOrderNo' => $bizParam['out_biz_no'],
			'ifCode' => $type,
			'entryType' => $entryType,
			'amount' => round($bizParam['money']*100),
			'currency' => 'cny',
			'accountNo' => $bizParam['payee_account'],
			'accountName' => $bizParam['payee_real_name'],
			'clientIp' => $clientip,
			'transferDesc' => $bizParam['transfer_desc'],
			'notifyUrl' => $conf['localurl'].'pay/transfernotify/'.$channel['id'].'/',
			'reqTime' => self::getMillisecond(),
			'version' => '1.0',
			'signType' => 'MD5',
		];

		$param['sign'] = self::make_sign($param, $channel['appkey']);

		$data = get_curl($apiurl, json_encode($param), 0, 0, 0, 0, 0, ['Content-Type: application/json']);

		$result = json_decode($data, true);

		if (isset($result['code']) && $result['code'] == 0) {
			if($result['data']['errMsg']){
				return ['code'=>-1, 'errcode'=>$result['data']['errCode'], 'msg'=>'['.$result['data']['errCode'].']'.$result['data']['errMsg']];
			}elseif($result['data']['error']){
				return ['code'=>-1, 'msg'=>$result['data']['error']];
			}
			if($result['data']['state'] == 2){
				$status = 1;
			}else{
				$status = 0;
			}
			return ['code'=>0, 'status'=>$status, 'orderid'=>$result['data']['transferId'], 'paydate'=>date('Y-m-d H:i:s')];
		} else {
			return ['code'=>-1, 'msg'=>$result['msg']?$result['msg']:'返回数据解析失败'];
		}
	}

	//转账查询
	static public function transfer_query($channel, $bizParam){
		if(empty($channel) || empty($bizParam))exit();

		$apiurl = $channel['appurl'].'api/transfer/query';
		$param = [
			'mchNo' => $channel['appmchid'],
			'appId' => $channel['appid'],
			'transferId' => $bizParam['orderid'],
			'reqTime' => self::getMillisecond(),
			'version' => '1.0',
			'signType' => 'MD5',
		];

		$param['sign'] = self::make_sign($param, $channel['appkey']);

		$data = get_curl($apiurl, json_encode($param), 0, 0, 0, 0, 0, ['Content-Type: application/json']);

		$result = json_decode($data, true);

		if (isset($result['code']) && $result['code'] == 0) {
			if($result['data']['state'] == 2){
				$status = 1;
			}elseif($result['data']['state'] == 1){
				$status = 0;
			}else{
				$status = 2;
			}
			$paydate = date('Y-m-d H:i:s', intval($result['data']['successTime']/1000));
			if($result['data']['errCode'] && $result['data']['errMsg']){
				$errmsg = '['.$result['data']['errCode'].']'.$result['data']['errMsg'];
			}
			return ['code'=>0, 'status'=>$status, 'amount'=>$result['data']['amount'], 'paydate'=>$paydate, 'errmsg'=>$errmsg];
		} else {
			return ['code'=>-1, 'msg'=>$result['msg']?$result['msg']:'返回数据解析失败'];
		}
	}

	static public function transfernotify(){
		global $channel;

		if(isset($_POST['sign'])){
			$arr = $_POST;
		}elseif(isset($_GET['sign'])){
			$arr = $_GET;
		}else{
			return ['type'=>'html','data'=>'no data'];
		}

		$sign = self::make_sign($arr,$channel['appkey']);

		if($sign===$arr["sign"]){
			if($arr['state'] == 2){
				$status = 1;
			}elseif($arr['state'] == 1){
				$status = 0;
			}else{
				$status = 2;
			}
			if($arr['errCode'] && $arr['errMsg']){
				$errmsg = '['.$arr['errCode'].']'.$arr['errMsg'];
			}
			processTransfer($arr['mchOrderNo'], $status, $errmsg);
			return ['type'=>'html','data'=>'success'];
		}else{
			return ['type'=>'html','data'=>'fail'];
		}
	}

	//支付成功页面
	static public function ok(){
		return ['type'=>'page','page'=>'ok'];
	}

}
