<?php
if (!defined('IN_PLUGIN')) exit();

// 页面只负责展示，身份校验和支付操作由调用它的插件处理。
if (!isset($cashier_stage) || !in_array($cashier_stage, ['cashier', 'confirm'], true)) exit();
$isConfirmPage = $cashier_stage === 'confirm';
$escape = static function ($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
$merchantName = !empty($sitename) ? $sitename : ($conf['sitename'] ?? '');
$amount = number_format((float)($order['realmoney'] ?? $order['money'] ?? 0), 2, '.', '');
$itemName = $order['name'] ?? '微信支付订单';
$tradeNo = $order['trade_no'] ?? '';
$createdAt = $order['addtime'] ?? '';
$remainingSeconds = isset($expires_in) && is_numeric($expires_in) ? max(0, (int)$expires_in) : 0;
$pageTitle = $isConfirmPage ? '确认支付' : '微信收银台';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="format-detection" content="telephone=no">
    <title><?php echo $pageTitle; ?> - <?php echo $escape($merchantName); ?></title>
    <style>
        :root {
            color-scheme: light;
            --wechat-cashier-green: #07c160;
            --wechat-cashier-green-dark: #06a957;
            --wechat-cashier-green-soft: #eaf8ef;
            --wechat-cashier-ink: #17231d;
            --wechat-cashier-muted: #758179;
            --wechat-cashier-line: #e9efeb;
            --wechat-cashier-canvas: #f3f7f4;
        }

        * { box-sizing: border-box; }
        html, body { min-height: 100%; }
        body {
            margin: 0;
            color: var(--wechat-cashier-ink);
            background:
                radial-gradient(ellipse at 50% 0, rgb(7 193 96 / 8%), transparent 37rem),
                var(--wechat-cashier-canvas);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif;
            font-size: 15px;
            line-height: 1.55;
            -webkit-font-smoothing: antialiased;
        }

        a { font: inherit; }
        .wechat-cashier-shell {
            display: flex;
            min-height: 100vh;
            min-height: 100svh;
            flex-direction: column;
            padding: max(24px, env(safe-area-inset-top)) 20px max(18px, env(safe-area-inset-bottom));
        }
        .wechat-cashier-brand {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            margin: 0 auto 22px;
            color: #283a30;
            font-size: 15px;
            font-weight: 650;
            letter-spacing: .01em;
        }
        .wechat-cashier-brand-mark {
            display: grid;
            width: 36px;
            height: 36px;
            place-items: center;
            border-radius: 12px;
            color: #fff;
            background: var(--wechat-cashier-green);
            box-shadow: 0 5px 13px rgb(7 193 96 / 21%);
        }
        .wechat-cashier-brand-mark svg { width: 20px; height: 20px; }
        .wechat-cashier-main {
            display: flex;
            width: 100%;
            flex: 1;
            align-items: center;
            justify-content: center;
        }
        .wechat-cashier-page { width: min(100%, 500px); margin: 0 auto; }
        .wechat-cashier-card {
            overflow: hidden;
            border: 1px solid rgb(32 66 45 / 6%);
            border-radius: 24px;
            background: #fff;
            box-shadow: 0 22px 70px rgb(36 69 47 / 9%), 0 2px 8px rgb(36 69 47 / 3%);
        }
        .wechat-cashier-card-head {
            padding: 28px 28px 25px;
            border-bottom: 1px solid var(--wechat-cashier-line);
            text-align: center;
        }
        .wechat-cashier-payment-label {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            margin: 0 auto 13px;
            color: #328152;
            font-size: 13px;
            font-weight: 600;
        }
        .wechat-cashier-payment-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: var(--wechat-cashier-green);
            box-shadow: 0 0 0 4px var(--wechat-cashier-green-soft);
        }
        .wechat-cashier-amount-caption { margin: 0; color: var(--wechat-cashier-muted); font-size: 13px; }
        .wechat-cashier-amount {
            display: flex;
            align-items: baseline;
            justify-content: center;
            gap: 4px;
            margin: 2px 0 0;
            color: #15231a;
            font-size: 19px;
            font-weight: 620;
            font-variant-numeric: tabular-nums;
        }
        .wechat-cashier-amount strong {
            font-size: clamp(42px, 11vw, 50px);
            font-weight: 680;
            letter-spacing: -1.8px;
            line-height: 1.2;
        }
        .wechat-cashier-card-body { padding: 25px 28px 27px; text-align: center; }
        .wechat-cashier-heading { margin: 0; font-size: 19px; font-weight: 660; letter-spacing: -.02em; }
        .wechat-cashier-description { margin: 5px 0 19px; color: var(--wechat-cashier-muted); font-size: 14px; }
        .wechat-cashier-qr-frame {
            position: relative;
            display: grid;
            width: 244px;
            height: 244px;
            place-items: center;
            margin: 0 auto;
            padding: 11px;
            border: 1px solid #e8eee9;
            border-radius: 19px;
            background: #fff;
            box-shadow: 0 5px 18px rgb(28 54 37 / 5%);
        }
        .wechat-cashier-qr-frame canvas, .wechat-cashier-qr-frame img { display: block; width: 220px; height: 220px; }
        .wechat-cashier-qr-loading { color: #89948c; font-size: 13px; }
        .wechat-cashier-qr-expired {
            position: absolute;
            display: none;
            width: 220px;
            height: 220px;
            align-items: center;
            justify-content: center;
            flex-direction: column;
            border-radius: 10px;
            color: #fff;
            background: rgb(23 35 29 / 78%);
            font-size: 15px;
            font-weight: 600;
        }
        .wechat-cashier-qr-expired span { margin-top: 4px; font-size: 12px; font-weight: 400; }
        .wechat-cashier-qr-expired.is-visible { display: flex; }
        .wechat-cashier-scan-hint {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin: 14px 0 0;
            color: #506057;
            font-size: 14px;
            font-weight: 550;
        }
        .wechat-cashier-scan-hint svg { width: 18px; height: 18px; color: var(--wechat-cashier-green-dark); }
        .wechat-cashier-countdown {
            margin: 4px 0 0;
            color: #89948c;
            font-size: 12px;
            font-variant-numeric: tabular-nums;
        }
        .wechat-cashier-order-details {
            margin: 22px 0 0;
            padding: 13px 16px;
            border-radius: 14px;
            background: #f7f9f7;
            text-align: left;
        }
        .wechat-cashier-order-row {
            display: flex;
            justify-content: space-between;
            gap: 18px;
            padding: 5px 0;
            font-size: 13px;
        }
        .wechat-cashier-order-row dt { flex: 0 0 auto; color: var(--wechat-cashier-muted); }
        .wechat-cashier-order-row dd {
            min-width: 0;
            margin: 0;
            overflow-wrap: anywhere;
            color: #39473e;
            text-align: right;
        }
        .wechat-cashier-service-button, .wechat-cashier-pay-button {
            display: flex;
            min-height: 52px;
            width: 100%;
            align-items: center;
            justify-content: center;
            gap: 9px;
            margin-top: 17px;
            border-radius: 14px;
            font-size: 16px;
            font-weight: 650;
            text-align: center;
            text-decoration: none;
            transition: background-color .18s ease, box-shadow .18s ease, transform .18s ease;
            touch-action: manipulation;
            cursor: pointer;
        }
        .wechat-cashier-service-button {
            border: 1px solid #c4e8d1;
            color: #167a42;
            background: #f7fcf8;
        }
        .wechat-cashier-pay-button {
            border: 1px solid var(--wechat-cashier-green);
            color: #fff;
            background: var(--wechat-cashier-green);
            box-shadow: 0 7px 18px rgb(7 193 96 / 18%);
            font-family: inherit;
        }
        .wechat-cashier-service-button svg, .wechat-cashier-pay-button svg { width: 19px; height: 19px; }
        .wechat-cashier-service-button:hover {
            color: #fff;
            border-color: var(--wechat-cashier-green-dark);
            background: var(--wechat-cashier-green-dark);
        }
        .wechat-cashier-pay-button:hover {
            color: #fff;
            border-color: var(--wechat-cashier-green-dark);
            background: var(--wechat-cashier-green-dark);
            box-shadow: 0 9px 22px rgb(7 193 96 / 24%);
        }
        .wechat-cashier-service-button:active, .wechat-cashier-pay-button:active { transform: scale(.99); }
        .wechat-cashier-pay-button:disabled { opacity: .65; cursor: wait; }
        .wechat-cashier-service-button:focus-visible,
        .wechat-cashier-pay-button:focus-visible {
            outline: 3px solid #176c43;
            outline-offset: 3px;
        }
        .wechat-cashier-confirm-icon {
            display: grid;
            width: 50px;
            height: 50px;
            place-items: center;
            margin: 0 auto 12px;
            border-radius: 17px;
            color: #078846;
            background: var(--wechat-cashier-green-soft);
        }
        .wechat-cashier-confirm-icon svg { width: 25px; height: 25px; }
        .wechat-cashier-confirm-card .wechat-cashier-card-head { padding-bottom: 23px; }
        .wechat-cashier-confirm-card .wechat-cashier-card-body { padding-top: 27px; }
        .wechat-cashier-confirm-card .wechat-cashier-order-details { margin-top: 21px; }
        .wechat-cashier-pay-button { margin-top: 20px; }
        .wechat-cashier-pay-note { margin: 10px 0 0; color: #89948c; font-size: 12px; }
        .wechat-cashier-footer { margin: 17px 0 0; color: #89948c; font-size: 12px; text-align: center; }

        @media (max-width: 480px) {
            .wechat-cashier-shell { padding-right: 14px; padding-left: 14px; }
            .wechat-cashier-brand { margin-bottom: 17px; }
            .wechat-cashier-card { border-radius: 21px; }
            .wechat-cashier-card-head { padding: 23px 20px 20px; }
            .wechat-cashier-card-body { padding: 22px 20px; }
            .wechat-cashier-qr-frame { width: 228px; height: 228px; padding: 10px; }
            .wechat-cashier-qr-frame canvas,
            .wechat-cashier-qr-frame img,
            .wechat-cashier-qr-expired {
                width: 206px;
                height: 206px;
            }
        }
        @media (max-height: 720px) {
            .wechat-cashier-shell { padding-top: max(14px, env(safe-area-inset-top)); }
            .wechat-cashier-brand { margin-bottom: 12px; }
            .wechat-cashier-card-head { padding-top: 20px; padding-bottom: 18px; }
            .wechat-cashier-card-body { padding-top: 18px; padding-bottom: 19px; }
            .wechat-cashier-description { margin-bottom: 13px; }
            .wechat-cashier-qr-frame { width: 214px; height: 214px; }
            .wechat-cashier-qr-frame canvas,
            .wechat-cashier-qr-frame img,
            .wechat-cashier-qr-expired {
                width: 192px;
                height: 192px;
            }
            .wechat-cashier-order-details { margin-top: 16px; }
        }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
                scroll-behavior: auto !important;
                transition-duration: .01ms !important;
                animation-duration: .01ms !important;
                animation-iteration-count: 1 !important;
            }
        }
    </style>
</head>
<body>
<div class="wechat-cashier-shell">
    <header class="wechat-cashier-brand" aria-label="微信收银台">
        <span class="wechat-cashier-brand-mark" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none">
                <path d="M5 5.5h14v10H11l-4.5 3v-3H5v-10Z"
                      stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>
                <path d="M9 9.5h6M9 12.5h4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
            </svg>
        </span>
        <span><?php echo $escape($merchantName !== '' ? $merchantName : '微信收银台'); ?></span>
    </header>

    <main class="wechat-cashier-main">
        <section class="wechat-cashier-page" aria-labelledby="cashier-title">
            <div class="wechat-cashier-card<?php echo $isConfirmPage ? ' wechat-cashier-confirm-card' : ''; ?>">
                <div class="wechat-cashier-card-head">
                    <p class="wechat-cashier-payment-label"><span class="wechat-cashier-payment-dot"></span>微信支付</p>
                    <p class="wechat-cashier-amount-caption">订单金额</p>
                    <p class="wechat-cashier-amount"><span>¥</span><strong><?php echo $escape($amount); ?></strong></p>
                </div>

                <div class="wechat-cashier-card-body">
                    <?php if ($isConfirmPage) { ?>
                    <span class="wechat-cashier-confirm-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none">
                            <path d="m5 12.5 4.4 4.2L19 7.5"
                                  stroke="currentColor" stroke-width="2.1"
                                  stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </span>
                    <h1 class="wechat-cashier-heading" id="cashier-title">确认订单</h1>
                    <?php } else { ?>
                    <h1 class="wechat-cashier-heading" id="cashier-title">微信收银台</h1>
                    <p class="wechat-cashier-description">请使用微信扫一扫，确认订单后继续支付</p>
                    <div class="wechat-cashier-qr-frame" id="wechat-cashier-qr-frame" role="img" aria-label="微信订单确认二维码">
                        <span class="wechat-cashier-qr-loading" id="wechat-cashier-qr-loading">二维码加载中</span>
                        <div class="wechat-cashier-qr-expired" id="wechat-cashier-qr-expired" aria-live="polite">
                            二维码已过期
                            <span>请返回重新发起订单</span>
                        </div>
                    </div>
                    <?php if (!empty($cashier_wechat_jump_url)) { ?>
                    <button class="wechat-cashier-pay-button" id="wechat-cashier-wechat-button"
                            type="button">
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <path d="M12 3v12m0 0 4-4m-4 4-4-4M5 14v4a3 3 0 0 0 3 3h8a3 3 0 0 0 3-3v-4"
                                  stroke="currentColor" stroke-width="1.8"
                                  stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        跳转微信
                    </button>
                    <?php } ?>
                    <p class="wechat-cashier-scan-hint">
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <path d="M4 8V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v3
                                     M20 16v3a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-3"
                                  stroke="currentColor" stroke-width="1.8"
                                  stroke-linecap="round"/>
                            <path d="M8 8h3v3H8zM14 8h2v2h-2zM8 14h2v2H8zM13 13h3v3h-3z" fill="currentColor"/>
                        </svg>
                        <?php echo !empty($cashier_wechat_jump_url)
                            ? '扫码或点击按钮进入微信支付'
                            : '扫码后进入订单确认页'; ?>
                    </p>
                    <p class="wechat-cashier-countdown" id="wechat-cashier-countdown" aria-live="polite"></p>
                    <?php } ?>

                    <dl class="wechat-cashier-order-details">
                        <div class="wechat-cashier-order-row">
                            <dt>商品</dt>
                            <dd><?php echo $escape($itemName); ?></dd>
                        </div>
                        <div class="wechat-cashier-order-row">
                            <dt>订单号</dt>
                            <dd><?php echo $escape($tradeNo); ?></dd>
                        </div>
                        <?php if ($createdAt !== '') { ?>
                        <div class="wechat-cashier-order-row">
                            <dt>创建时间</dt>
                            <dd><?php echo $escape($createdAt); ?></dd>
                        </div>
                        <?php } ?>
                    </dl>

                    <?php if ($isConfirmPage && !empty($cashier_jsapi_url)) { ?>
                    <button class="wechat-cashier-pay-button" id="wechat-cashier-jsapi-button" type="button">
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <path d="M7 10V7a5 5 0 0 1 10 0v3M6 10h12v10H6V10Z"
                                  stroke="currentColor" stroke-width="1.8"
                                  stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M12 14v2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                        </svg>
                        立即支付
                    </button>
                    <p class="wechat-cashier-pay-note" id="wechat-cashier-jsapi-status" aria-live="polite">
                        点击后将在当前页面唤起微信支付
                    </p>
                    <?php } elseif ($isConfirmPage && !empty($cashier_submit_url)) { ?>
                    <a class="wechat-cashier-pay-button"
                       href="<?php echo $escape($cashier_submit_url ?? ''); ?>">
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <path d="M7 10V7a5 5 0 0 1 10 0v3M6 10h12v10H6V10Z"
                                  stroke="currentColor" stroke-width="1.8"
                                  stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M12 14v2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                        </svg>
                        立即支付
                    </a>
                    <p class="wechat-cashier-pay-note">点击后将跳转到支付收银台</p>
                    <?php } elseif ($isConfirmPage) { ?>
                    <p class="wechat-cashier-pay-note" role="alert">支付链接不可用，请返回收银台重新扫码</p>
                    <?php } elseif (!empty($cashier_service_url)) { ?>
                    <a class="wechat-cashier-service-button" id="wechat-cashier-service-button"
                       href="<?php echo $escape($cashier_service_url); ?>">
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <path d="M5 5.5h14v10H11l-4.5 3v-3H5v-10Z"
                                  stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>
                            <path d="M9 9.5h6M9 12.5h4"
                                  stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
                        </svg>
                        跳转微信客服
                    </a>
                    <?php } ?>
                </div>
            </div>
            <p class="wechat-cashier-footer">安全支付 · 请核对订单金额与商品信息</p>
        </section>
    </main>
</div>

<?php if ($isConfirmPage && !empty($cashier_jsapi_url)) { ?>
<script>
(function () {
    var button = document.getElementById('wechat-cashier-jsapi-button');
    var status = document.getElementById('wechat-cashier-jsapi-status');
    var requestUrl = <?php echo json_encode(
        (string)$cashier_jsapi_url,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    ); ?>;
    var tradeNo = <?php echo json_encode(
        (string)$tradeNo,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    ); ?>;

    function showError(message) {
        button.disabled = false;
        status.textContent = message;
    }

    function checkOrderStatus() {
        var query = new URLSearchParams({type: 'wxpay', trade_no: tradeNo});
        fetch('/getshop.php?' + query.toString(), {
            credentials: 'same-origin',
            cache: 'no-store'
        }).then(function (response) {
            return response.json();
        }).then(function (result) {
            if (result && Number(result.code) === 1 && result.backurl) {
                window.location.replace(result.backurl);
                return;
            }
            window.setTimeout(checkOrderStatus, 1200);
        }).catch(function () {
            window.setTimeout(checkOrderStatus, 2000);
        });
    }

    function invokeWechatPay(parameters) {
        function invoke() {
            window.WeixinJSBridge.invoke(
                'getBrandWCPayRequest',
                parameters,
                function (result) {
                    if (result.err_msg === 'get_brand_wcpay_request:ok') {
                        status.textContent = '支付结果确认中…';
                        checkOrderStatus();
                        return;
                    }
                    if (result.err_msg === 'get_brand_wcpay_request:cancel') {
                        showError('已取消支付，可再次点击立即支付');
                        return;
                    }
                    showError('微信支付未完成，请重试');
                }
            );
        }

        if (typeof window.WeixinJSBridge === 'undefined') {
            document.addEventListener('WeixinJSBridgeReady', invoke, {once: true});
            return;
        }
        invoke();
    }

    button.addEventListener('click', function () {
        if (button.disabled) return;
        button.disabled = true;
        status.textContent = '正在准备微信支付…';

        fetch(requestUrl, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {'Accept': 'application/json'}
        }).then(function (response) {
            return response.text().then(function (raw) {
                var result;
                try {
                    result = JSON.parse(raw);
                } catch (parseError) {
                    var plain = raw.replace(/<[^>]+>/g, ' ')
                        .replace(/\s+/g, ' ')
                        .trim();
                    throw new Error(
                        '支付接口返回非 JSON（HTTP ' + response.status + '）：'
                        + (plain ? plain.slice(0, 300) : '空响应')
                    );
                }
                if (!response.ok && (!result || Number(result.code) === 0)) {
                    throw new Error('支付接口请求失败（HTTP ' + response.status + '）');
                }
                return result;
            });
        }).then(function (result) {
            if (result && Number(result.code) === 0 && result.payurl) {
                window.location.replace(result.payurl);
                return;
            }
            if (!result || Number(result.code) !== 0 || !result.data) {
                throw new Error(result && result.msg ? result.msg : '未获取到微信支付参数');
            }
            invokeWechatPay(result.data);
        }).catch(function (error) {
            showError(error.message || '微信支付请求失败，请重试');
        });
    });
}());
</script>
<?php } ?>

<?php if (!$isConfirmPage) { ?>
<script src="/assets/vendor/jquery/1.12.4/jquery.min.js"></script>
<script src="/assets/vendor/jquery.qrcode/1.0/jquery.qrcode.min.js"></script>
<script>
(function () {
    // 该二维码只进入身份确认页，不会在此处创建支付单。
    var entryUrl = <?php echo json_encode(
        (string)($cashier_entry_url ?? ''),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    ); ?>;
    var remaining = <?php echo (int)$remainingSeconds; ?>;
    var frame = document.getElementById('wechat-cashier-qr-frame');
    var loading = document.getElementById('wechat-cashier-qr-loading');
    var expired = document.getElementById('wechat-cashier-qr-expired');
    var countdown = document.getElementById('wechat-cashier-countdown');
    var wechatButton = document.getElementById('wechat-cashier-wechat-button');
    var wechatJumpUrl = <?php echo json_encode(
        (string)($cashier_wechat_jump_url ?? ''),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    ); ?>;
    var tradeNo = <?php echo json_encode(
        (string)$tradeNo,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    ); ?>;

    if (wechatButton && wechatJumpUrl) {
        wechatButton.addEventListener('click', function () {
            if (wechatButton.disabled) return;
            window.location.assign(wechatJumpUrl);
        });
    }

    // 查询系统订单状态，支付成功后跳转到系统返回页。
    function pollOrderStatus() {
        jQuery.ajax({
            url: '/getshop.php',
            dataType: 'json',
            cache: false,
            data: {type: 'wxpay', trade_no: tradeNo},
            success: function (result) {
                if (result && Number(result.code) === 1 && result.backurl) {
                    window.location.replace(result.backurl);
                    return;
                }
                window.setTimeout(pollOrderStatus, 2000);
            },
            error: function () {
                window.setTimeout(pollOrderStatus, 3000);
            }
        });
    }

    window.setTimeout(pollOrderStatus, 2000);

    function showExpired() {
        expired.classList.add('is-visible');
        countdown.textContent = '订单有效时间已结束';
        ['wechat-cashier-service-button', 'wechat-cashier-wechat-button'].forEach(function (id) {
            var button = document.getElementById(id);
            if (!button) return;
            button.setAttribute('aria-disabled', 'true');
            if ('disabled' in button) button.disabled = true;
            button.style.opacity = '.55';
            button.style.pointerEvents = 'none';
        });
    }

    if (entryUrl && window.jQuery && jQuery.fn.qrcode) {
        jQuery(frame).qrcode({
            text: entryUrl,
            width: 220,
            height: 220,
            foreground: '#17231d',
            background: '#ffffff',
            typeNumber: -1
        });
        loading.remove();
        if (/MicroMessenger/i.test(navigator.userAgent)) {
            var canvas = frame.querySelector('canvas');
            if (canvas) {
                var image = new Image();
                image.alt = '微信订单确认二维码';
                image.src = canvas.toDataURL('image/png');
                canvas.replaceWith(image);
            }
        }
    } else {
        loading.textContent = '二维码暂时无法显示，请刷新页面';
    }

    if (remaining <= 0) {
        showExpired();
        return;
    }

    function updateCountdown() {
        var minutes = Math.floor(remaining / 60);
        var seconds = remaining % 60;
        countdown.textContent = '请在 ' + minutes + ' 分 ' + String(seconds).padStart(2, '0') + ' 秒内完成';
        if (remaining <= 0) {
            window.clearInterval(timer);
            showExpired();
            return;
        }
        remaining -= 1;
    }

    updateCountdown();
    var timer = window.setInterval(updateCountdown, 1000);
}());
</script>
<?php } ?>
</body>
</html>
