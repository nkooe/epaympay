<?php
/**
 * 商户订单查询扩展，供订单同步和对账使用。仅查询验签通过的商户自己的订单。
 *
 * POST /api/report/query 按 trade_no 或 out_trade_no 查询单笔订单。
 * POST /api/report/orders 按 date 查询单日，或用 start_time 和 end_time 查询时间区间。
 * 时间区间格式为 YYYY-MM-DD HH:MM:SS，包含起止时刻。按北京时间的订单创建时间筛选。
 * 可按 channel_id 筛选。每页最多 50 笔，下一页将 next_cursor 作为 cursor 传入。
 *
 * 两个接口都返回通道 ID、名称和插件，以及子通道 ID 和名称。
 * 请求采用表单编码，由现有 API 路由校验商户 MD5 或 RSA 签名。数据库仅作查询。
 */
namespace lib\api;

final class Report
{
    private const ORDER_FIELDS = 'o.trade_no, o.out_trade_no, o.api_trade_no,
                                   o.addtime, o.endtime, o.money, o.realmoney, o.status,
                                   t.name AS type, NULLIF(o.channel, 0) AS channel_id,
                                   c.name AS channel_name, c.plugin AS channel_plugin,
                                   NULLIF(o.subchannel, 0) AS subchannel_id,
                                   s.name AS subchannel_name';

    private const ORDER_TABLES = ' FROM pre_order o
                                   LEFT JOIN pre_type t ON t.id = o.type
                                   LEFT JOIN pre_channel c ON c.id = o.channel
                                   LEFT JOIN pre_subchannel s
                                       ON s.id = o.subchannel AND s.channel = o.channel AND s.uid = o.uid';

    public static function query(): array
    {
        global $DB, $userrow, $queryArr;

        $orderNumber = $queryArr['trade_no'] ?? '';
        $orderField = 'o.trade_no';
        if ($orderNumber === '') {
            $orderNumber = $queryArr['out_trade_no'] ?? '';
            $orderField = 'o.out_trade_no';
        }
        if (!is_string($orderNumber) || trim($orderNumber) === '') {
            throw new \Exception('请传入有效的 trade_no 或 out_trade_no');
        }

        $sql = 'SELECT ' . self::ORDER_FIELDS . ',
                       o.uid AS pid, o.bill_trade_no, o.bill_mch_trade_no,
                       o.name, o.param, o.buyer, o.ip AS clientip, o.refundmoney'
            . self::ORDER_TABLES . '
                WHERE o.uid = :uid AND ' . $orderField . ' = :order_number
                ORDER BY o.trade_no DESC
                LIMIT 1';
        $rows = $DB->getAll($sql, [
            ':uid' => (int)$userrow['uid'],
            ':order_number' => $orderNumber,
        ]);
        if ($rows === false) {
            throw new \Exception('查询订单失败');
        }
        if (!$rows) {
            throw new \Exception('订单号不存在');
        }

        return ['code' => 0] + $rows[0];
    }

    public static function orders(): array
    {
        global $DB, $userrow, $queryArr;

        $zone = new \DateTimeZone('Asia/Shanghai');
        $parseTime = static function (string $field, string $format, string $label) use ($queryArr, $zone): \DateTimeImmutable {
            $value = $queryArr[$field] ?? '';
            $time = is_string($value) && !str_contains($value, "\0")
                ? \DateTimeImmutable::createFromFormat('!' . $format, $value, $zone)
                : false;
            if (!$time || $time->format($format) !== $value) {
                throw new \Exception($field . ' 必须是有效的 ' . $label);
            }
            return $time;
        };

        $hasRange = isset($queryArr['start_time']) || isset($queryArr['end_time']);
        if ($hasRange) {
            if (isset($queryArr['date'])) {
                throw new \Exception('date 与 start_time、end_time 只能选一种查询方式');
            }
            $start = $parseTime('start_time', 'Y-m-d H:i:s', 'YYYY-MM-DD HH:MM:SS');
            $end = $parseTime('end_time', 'Y-m-d H:i:s', 'YYYY-MM-DD HH:MM:SS');
            if ($end < $start) {
                throw new \Exception('end_time 不能早于 start_time');
            }
        } else {
            $start = $parseTime('date', 'Y-m-d', 'YYYY-MM-DD');
            $end = $start->modify('+1 day');
        }

        $where = [
            'o.uid = :uid',
            'o.addtime >= :start_time',
            $hasRange ? 'o.addtime <= :end_time' : 'o.addtime < :end_time',
        ];
        $params = [
            ':uid' => (int)$userrow['uid'],
            ':start_time' => $start->format('Y-m-d H:i:s'),
            ':end_time' => $end->format('Y-m-d H:i:s'),
        ];

        if (isset($queryArr['channel_id'])) {
            $channel = filter_var($queryArr['channel_id'], FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            if ($channel === false) {
                throw new \Exception('channel_id 必须是正整数');
            }
            $where[] = 'o.channel = :channel';
            $params[':channel'] = $channel;
        }

        $cursor = $queryArr['cursor'] ?? '';
        if ($cursor !== '') {
            if (!is_string($cursor) || strlen($cursor) > 19) {
                throw new \Exception('cursor 无效');
            }
            $where[] = 'o.trade_no < :cursor';
            $params[':cursor'] = $cursor;
        }

        $sql = 'SELECT ' . self::ORDER_FIELDS . self::ORDER_TABLES . '
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY o.trade_no DESC
                LIMIT 51';

        $rows = $DB->getAll($sql, $params);
        if ($rows === false) {
            throw new \Exception('查询订单失败');
        }
        $hasMore = count($rows) > 50;
        if ($hasMore) {
            array_pop($rows);
        }

        return [
            'code' => 0,
            'data' => $rows,
            'next_cursor' => $hasMore ? (string)end($rows)['trade_no'] : null,
        ];
    }
}
