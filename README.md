# epaympay

PHP 聚合支付平台源码。

## 运行环境

- PHP 8.1 或更新版本，64 位
- MySQL 5.6 或更新版本
- Web 服务器按 `.htaccess`、`nginx.txt` 或 `IIS.txt` 配置伪静态规则

## 安装

1. 将源码部署到站点目录，并配置数据库连接。
2. 访问 `/install/` 完成安装。
3. 安装完成后确认 `install/install.lock` 已生成，并限制或移除安装目录。
4. 立即更换安装生成的默认管理员密码和支付密码。
5. 生产环境启用 HTTPS。

已有站点从旧代码升级时，请按 [v1.6.10 发布说明](CHANGELOG.md) 处理系统密钥。

