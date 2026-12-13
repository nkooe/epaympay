<?php
/**
 * 支付限额拦截记录
 */
include('../includes/common.php');
$title = '支付限制记录';
include './head.php';
if ($islogin != 1) {
    exit("<script>window.location.href='./login.php';</script>");
}
?>
<link href="../assets/css/datepicker.css" rel="stylesheet">
<div class="container-fluid" style="padding-top:70px;">
    <div class="col-md-12 center-block" style="float:none;">
        <form onsubmit="return searchSubmit()" method="GET" class="form-inline" id="searchToolbar">
            <div class="form-group">
                <label>拦截类型</label>
                <select name="limit_type" class="form-control">
                    <option value="">全部类型</option>
                    <option value="1">IP 每日笔数</option>
                    <option value="2">账号每日笔数</option>
                    <option value="3">账号每日金额</option>
                </select>
            </div>
            <div class="form-group">
                <input type="text" name="uid" class="form-control" placeholder="商户号">
            </div>
            <div class="form-group">
                <select name="column" class="form-control">
                    <option value="trade_no">系统订单号</option>
                    <option value="out_trade_no">商户订单号</option>
                    <option value="ip">支付 IP</option>
                    <option value="buyer">支付账号</option>
                    <option value="domain">网站域名</option>
                    <option value="source">请求入口</option>
                </select>
                <input type="text" name="value" class="form-control" placeholder="搜索内容">
            </div>
            <div class="form-group">
                <input type="date" name="starttime" class="form-control" title="开始日期">
                <input type="date" name="endtime" class="form-control" title="结束日期">
            </div>
            <button type="submit" class="btn btn-primary">搜索</button>
            <a href="javascript:searchClear()" class="btn btn-default" title="刷新记录">
                <i class="fa fa-refresh"></i>
            </a>
            <button type="button" class="btn btn-danger" id="deleteSelected">删除所选</button>
        </form>

        <table id="listTable"></table>
    </div>
</div>
<script src="<?php echo $cdnpublic?>layer/3.1.1/layer.js"></script>
<script src="../assets/js/bootstrap-table.min.js"></script>
<script src="../assets/js/bootstrap-table-page-jump-to.min.js"></script>
<script src="../assets/js/custom.js"></script>
<script>
$(document).ready(function(){
    updateToolbar();

    const defaultPageSize = 30;
    const pageNumber = typeof window.$_GET['pageNumber'] !== 'undefined'
        ? parseInt(window.$_GET['pageNumber'])
        : 1;
    const pageSize = typeof window.$_GET['pageSize'] !== 'undefined'
        ? parseInt(window.$_GET['pageSize'])
        : defaultPageSize;

    function safeText(value){
        return value === null || value === '' || typeof value === 'undefined'
            ? '-'
            : escapeHtml(String(value));
    }

    function formatLimitType(value){
        if (value == 1) return 'IP 每日笔数';
        if (value == 2) return '账号每日笔数';
        if (value == 3) return '账号每日金额';
        return '未知类型';
    }

    function formatLimitValue(row){
        if (row.limit_type == 3) {
            return safeText(row.used_amount) + ' / '
                + safeText(row.limit_amount) + ' 元';
        }
        return safeText(row.used_count) + ' / '
            + safeText(row.limit_count) + ' 笔';
    }

    function formatOrderNumbers(row){
        const tradeNo = safeText(row.trade_no);
        const outTradeNo = safeText(row.out_trade_no);
        return tradeNo + '<br/>' + outTradeNo;
    }

    $('#listTable').bootstrapTable({
        url: 'ajax_order.php?act=payLimitList',
        pageNumber: pageNumber,
        pageSize: pageSize,
        classes: 'table table-striped table-hover table-bordered',
        columns: [
            {field: '', checkbox: true},
            {field: 'id', title: '记录号'},
            {field: 'created_at', title: '拦截时间'},
            {
                field: 'limit_type',
                title: '拦截类型',
                formatter: function(value){ return formatLimitType(value); }
            },
            {field: 'uid', title: '商户号'},
            {
                field: 'trade_no',
                title: '系统订单号<br/>商户订单号',
                formatter: function(value, row){ return formatOrderNumbers(row); }
            },
            {field: 'order_money', title: '本次金额'},
            {
                field: 'used_count',
                title: '已用 / 限额',
                formatter: function(value, row){ return formatLimitValue(row); }
            },
            {field: 'ip', title: '支付 IP', formatter: safeText},
            {field: 'buyer', title: '支付账号', formatter: safeText},
            {field: 'source', title: '请求入口', formatter: safeText},
            {field: 'reason', title: '拦截原因', formatter: safeText},
            {field: 'domain', title: '网站域名', formatter: safeText}
        ]
    });

    $('#deleteSelected').on('click', function(){
        const selectedRows = $('#listTable').bootstrapTable('getSelections');
        if (!selectedRows.length) {
            layer.msg('请先勾选要删除的记录', {time: 1500});
            return;
        }

        const ids = selectedRows.map(function(row){ return row.id; });
        if (!window.confirm('确定删除选中的 ' + ids.length + ' 条支付限制记录吗？')) return;

        const button = $(this).prop('disabled', true);
        $.ajax({
            type: 'POST',
            url: 'ajax_order.php?act=payLimitDeleteSelected',
            data: {ids: ids},
            dataType: 'json',
            success: function(result){
                if (result.code === 0) {
                    layer.msg(result.msg, {icon: 1, time: 1200});
                    $('#listTable').bootstrapTable('refresh');
                    return;
                }
                layer.alert(result.msg || '删除失败', {icon: 2});
            },
            error: function(){
                layer.alert('删除请求失败，请重试', {icon: 2});
            },
            complete: function(){
                button.prop('disabled', false);
            }
        });
    });
});
</script>
