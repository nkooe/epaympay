<?php
/** 有赞主动查单：php server.php [通道ID] [--interval=3] [--minutes=35] [--once] [--dry-run] */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('仅允许通过命令行运行');
}

final class YouzanQueryWorker
{
    private $channelId;
    private $minutes;
    private $dryRun;
    private $cursor = '';

    public function __construct($channelId = 0, $minutes = 35, $dryRun = false)
    {
        $this->channelId = max(0, (int)$channelId);
        $this->minutes = max(1, min(1440, (int)$minutes));
        $this->dryRun = (bool)$dryRun;
    }

    public function runOnce()
    {
        global $DB, $CACHE, $conf, $channel, $order, $clientip, $siteurl, $userrow;
        $stats = ['checked' => 0, 'paid' => 0, 'confirmed' => 0, 'rejected' => 0, 'errors' => 0, 'busy' => false];
        $locked = $DB->getColumn('SELECT GET_LOCK(:name, 0)', [':name' => 'youzan_query_worker']);
        if ($locked === false || $locked === null) throw new RuntimeException('Worker lock query failed');
        if ((int)$locked !== 1) {
            $stats['busy'] = true;
            return $stats;
        }
        $baseConf = $conf;
        $stage = '载入站点配置';
        try {
            $conf = $CACHE->pre_fetch();
            $baseConf = $conf;
            $params = [':cursor' => $this->cursor];
            $filter = '';
            if ($this->channelId > 0) {
                $filter = ' AND O.channel=:channel';
                $params[':channel'] = $this->channelId;
            }
            $sql = "SELECT O.trade_no FROM pre_order O INNER JOIN pre_channel C ON C.id=O.channel
                    WHERE C.plugin='youzan' AND O.status=0 AND O.api_trade_no IS NOT NULL AND O.api_trade_no<>''
                    AND O.addtime>=DATE_SUB(NOW(), INTERVAL " . $this->minutes . " MINUTE)
                    AND O.trade_no>:cursor" . $filter . ' ORDER BY O.trade_no ASC LIMIT 20';
            $rows = $DB->getAll($sql, $params);
            if ($rows === false) throw new RuntimeException('Pending order query failed');
            if (!$rows && $this->cursor !== '') {
                $this->cursor = '';
                $params[':cursor'] = '';
                $rows = $DB->getAll($sql, $params);
                if ($rows === false) throw new RuntimeException('Pending order query failed');
            }
            foreach ($rows as $row) {
                $this->cursor = (string)$row['trade_no'];
                $stage = '载入订单和通道';
                try {
                    $order = $this->loadOrder($this->cursor);
                    if (!$order || (int)$order['status'] !== 0) continue;
                    $userrow = $DB->find('user', 'gid,channelinfo', ['uid' => $order['uid']]);
                    if (!$userrow) throw new RuntimeException('Order merchant missing');
                    $conf = array_merge($baseConf, getGroupConfig($userrow['gid']));
                    $channel = (int)$order['subchannel'] > 0
                        ? \lib\Channel::getSub((int)$order['subchannel'])
                        : \lib\Channel::get((int)$order['channel'], $userrow['channelinfo']);
                    if (!$channel || $channel['plugin'] !== 'youzan' || (int)$channel['id'] !== (int)$order['channel']) {
                        throw new RuntimeException('Order channel mismatch');
                    }
                    $order['plugin'] = 'youzan';
                    $clientip = $order['ip'];
                    $siteurl = !empty($conf['apiurl']) ? $conf['apiurl'] : ($conf['localurl'] ?? '');
                    if (!empty($conf['apiurl']) && empty($baseConf['localurl'])) $conf['localurl'] = $conf['apiurl'];
                    $stage = '查询有赞订单';
                    $stats['checked']++;
                    $result = youzan_plugin::query($channel, $order);
                    if ((int)($result['code'] ?? 0) !== 0) throw new RuntimeException('Provider query failed');
                    if ((int)($result['status'] ?? 0) !== 1) continue;
                    $stats['paid']++;
                    // A real notification or another worker may have completed this order during the query.
                    $order = $this->loadOrder($this->cursor);
                    if (!$order || (int)$order['status'] !== 0) continue;
                    $order['plugin'] = 'youzan';
                    $stage = '校验并确认订单';
                    if (!youzan_plugin::processQueryResult($order, $result, true, $this->dryRun)) {
                        $stats['rejected']++;
                        continue;
                    }
                    if ($this->dryRun) continue;
                    if ((int)$DB->getColumn('SELECT status FROM pre_order WHERE trade_no=:trade', [':trade' => $order['trade_no']]) !== 1) {
                        throw new RuntimeException('Order confirmation did not persist');
                    }
                    $stats['confirmed']++;
                    echo '[' . date('Y-m-d H:i:s') . '] 已确认订单：' . $order['trade_no'] . PHP_EOL;
                } catch (Throwable $e) {
                    $stats['errors']++;
                    echo '[' . date('Y-m-d H:i:s') . '] 查单失败，阶段：' . $stage
                        . '，订单号：' . $this->cursor . '，异常类型：' . get_class($e)
                        . '，位置：' . basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL;
                } finally {
                    $conf = $baseConf;
                }
            }
            return $stats;
        } finally {
            $conf = $baseConf;
            $DB->getColumn('SELECT RELEASE_LOCK(:name)', [':name' => 'youzan_query_worker']);
        }
    }

    private function loadOrder($tradeNo)
    {
        global $DB;
        return $DB->getRow('SELECT O.*,T.name typename,T.showname typeshowname FROM pre_order O
            LEFT JOIN pre_type T ON T.id=O.type WHERE O.trade_no=:trade LIMIT 1', [':trade' => $tradeNo]);
    }
}

// Tests may load the runner without connecting to a site or entering the loop.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
if (in_array('--help', $argv, true)) {
    echo "有赞主动查单监控\n";
    echo "启动命令：php server.php\n";
    echo "进程目录：/www/wwwroot/mpay/plugins/youzan\n";
    echo "监控本插件所有通道：php server.php\n";
    echo "监控指定通道：php server.php 通道ID\n";
    echo "可选参数：--interval=3 设置检查间隔；--minutes=35 设置查询时间范围；--once 运行一轮；--dry-run 仅查询、不入账。\n";
    exit;
}
$channelId = 0;
$interval = 3;
$minutes = 35;
$once = false;
$dryRun = false;
foreach (array_slice($argv, 1) as $arg) {
    if (ctype_digit($arg)) $channelId = (int)$arg;
    elseif ($arg === '--once') $once = true;
    elseif ($arg === '--dry-run') $dryRun = true;
    elseif (preg_match('/^--interval=([0-9]+)$/D', $arg, $m)) $interval = max(3, min(300, (int)$m[1]));
    elseif (preg_match('/^--minutes=([0-9]+)$/D', $arg, $m)) $minutes = max(1, min(1440, (int)$m[1]));
    else { fwrite(STDERR, "参数无效，请使用 --help\n"); exit(1); }
}
chdir(__DIR__);
$_SERVER += ['HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'CLI', 'REMOTE_ADDR' => '127.0.0.1'];
$nosession = true;
require __DIR__ . '/../../includes/common.php';
require_once __DIR__ . '/youzan_plugin.php';
set_time_limit(0);
$running = true;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$running) { $running = false; });
    pcntl_signal(SIGINT, static function () use (&$running) { $running = false; });
}
$worker = new YouzanQueryWorker($channelId, $minutes, $dryRun);
$lastLog = 0;
$channelLabel = $channelId > 0 ? (string)$channelId : '全部';
echo '[' . date('Y-m-d H:i:s') . '] 有赞查单监控已启动，检查间隔：' . $interval . ' 秒，查询范围：近 ' . $minutes . ' 分钟，通道：' . $channelLabel . '，试运行：' . ($dryRun ? '是' : '否') . PHP_EOL;
do {
    $started = microtime(true);
    try {
        $stats = $worker->runOnce();
        if ($once || $stats['checked'] > 0 || time() - $lastLog >= 60) {
            $displayStats = [
                '已检查' => $stats['checked'],
                '查询到已支付' => $stats['paid'],
                '已确认入账' => $stats['confirmed'],
                '校验拒绝' => $stats['rejected'],
                '异常' => $stats['errors'],
                '其他进程占用' => $stats['busy'] ? '是' : '否',
            ];
            echo '[' . date('Y-m-d H:i:s') . '] ' . json_encode($displayStats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            $lastLog = time();
        }
    } catch (Throwable $e) {
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] 监控进程异常，异常类型：' . get_class($e) . PHP_EOL);
        exit(1); // Supervisor restarts with a fresh database connection and configuration.
    }
    if ($once) break;
    while ($running && microtime(true) - $started < $interval) usleep(200000);
} while ($running);
echo '[' . date('Y-m-d H:i:s') . '] 有赞查单监控已停止' . PHP_EOL;
