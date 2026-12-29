<img src="https://avatars.githubusercontent.com/u/56885001?s=200&v=4" alt="logo" width="130" height="130" align="right"/>

[![](https://img.shields.io/badge/TgChat-@UnOfficialV2board讨论-blue.svg)](https://t.me/unofficialV2board)

## 本分支支持的后端
 - [修改版V2bX](https://github.com/wyx2685/V2bX)
 - [v2node](https://github.com/wyx2685/v2node)

## 从原版迁移到 Cyan 分支

迁移前请备份数据库和 `.env`，并处理工作区中尚未提交的源码改动。

    su root
    cd /www/wwwroot/站点
    git remote set-url origin https://github.com/Cyan9110/v2board.git
    git fetch origin Cyan
    git checkout Cyan
    git pull --ff-only origin Cyan
    composer update
    php artisan v2board:update

当前的 `update.sh` 固定同步 `origin/master`，迁移到 `Cyan` 时请使用上述命令。

按以下步骤配置缓存驱动为redis，然后刷新设置缓存，重启队列:

    sed -i 's/^CACHE_DRIVER=.*/CACHE_DRIVER=redis/' .env
    php artisan config:clear
    php artisan config:cache
    php artisan horizon:terminate

最后进入后台重新保存主题： 主题配置-选择default主题-主题设置-确定保存

## 用户连接 IP 历史记录

已有站点更新代码后，在项目根目录执行以下迁移，创建 `v2_user_ip_log` 表。

```bash
php artisan migrate --force --path=database/migrations/2026_12_29_000000_create_user_ip_log_table.php
```

如果已通过旧版 `update.sql` 建表，也可执行此命令补登记迁移。已有表和历史记录会保留，回滚迁移也不会删除该表。全新安装由 `database/install.sql` 建表。

确认 Laravel 调度器每分钟运行 `php artisan schedule:run`。系统每 5 分钟批量入库，每日零点按「系统配置 → 节点 → 用户连接 IP 记录保存期限」清理过期记录，默认保留 30 天。

## 节点下发范围

升级后在项目根目录执行节点授权迁移：

```bash
php artisan migrate --force --path=database/migrations/2026_11_29_010000_create_node_access_policies.php
```

在「节点管理 → 编辑节点 → 下发范围」选择「按节点组下发」或「仅指定用户」。指定模式支持每行填写一个邮箱或用户 ID，预览通过后可单独保存下发范围。用户还须满足节点组和现有订阅条件。空名单表示无人获准。别名节点继承源节点的名单。

权限同时用于订阅下发和节点用户同步。变更后，客户端在下次刷新订阅时看到新的节点列表，节点后端在下次拉取用户列表时更新连接权限。

## 订阅风控（纯 PHP）

风控只应用于管理后台配置的订阅入口。订阅路径设置为 `/vc` 时，地址为 `/vc?vc=<凭证>`。留空时使用 `/api/v1/client/subscribe?vc=<凭证>`。数据库保存 IP 信誉分和封禁记录，Redis 保存 Token 短窗口计数和 IP 归属缓存。

IP 归属数据由 [IPinfo Lite](https://ipinfo.io/lite) 提供，随项目分发的 MMDB 文件按 [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/) 授权。

### 部署与升级

在 V2Board 项目根目录执行以下操作：

1. 覆盖升级前备份数据库和站点配置，再按项目相对路径覆盖文件。
2. 执行风控数据库迁移。首次启用时按顺序执行以下命令。覆盖升级时执行尚未应用的迁移。

   ```bash
   php artisan migrate --force --path=database/migrations/2026_11_28_000000_create_risk_control_tables.php
   php artisan migrate --force --path=database/migrations/2026_11_28_010000_add_dynamic_risk_scoring.php
   php artisan migrate --force --path=database/migrations/2026_11_29_000000_add_deleted_at_to_risk_bans.php
   ```

3. 启用机房 IP 识别时，将 `ipinfo_lite.mmdb` 放到 `storage/app/risk/ipinfo_lite.mmdb`，或者通过 `RISK_MMDB_PATH` 指定路径。确保 PHP 运行账号可以读取文件。站点有 `composer.lock` 时，可定向安装 Reader。

   ```bash
   composer update maxmind-db/reader --with-dependencies --no-dev
   ```

   站点缺少 `composer.lock` 时，用有写权限的部署账号独立安装。应用会自动加载独立目录中的 Reader。

   ```bash
   mkdir -p storage/app/risk/reader
   composer --working-dir=storage/app/risk/reader require 'maxmind-db/reader:^1.11' --no-plugins --no-scripts
   ```

4. 在 `.env` 设置 `RISK_ENABLED=true`，确认 Redis 可连接，再刷新配置和视图缓存。

   ```bash
   php artisan config:cache
   php artisan view:clear
   ```

   使用常驻 PHP 进程时，按站点现有方式重启进程。反向代理部署时，确认 Laravel 获取的是客户端实际 IP。
5. 确认站点的 Laravel 调度器 `php artisan schedule:run` 每分钟运行一次。调度器会每小时整点运行 `risk:recover-scores`，恢复分数并清理到期的 IP 分数记录。

### 后台配置

进入「用户 → 订阅风控」。启用机房 IP 识别后，在「订阅规则」确认「机房 IP 数据库」显示「文件可读」。新实例默认进入观察模式，UA 规则从空白开始，「仅允许白名单」默认关闭。

- **观察模式**记录新请求的判定，已有 IP 和 Token 封禁继续生效。**执行模式**应用 UA 拦截、实时评分和自动封禁。
- **仅拦截 UA**用于停用指定客户端。执行模式会在生成订阅前拦截，优先于 UA 白名单。命中后跳过 IP 评分、冷却更新和 Token 计数，并保留一次性订阅凭证。
- **扫描器 UA、浏览器 UA、额外拦截 UA**依次匹配。额外拦截按非白名单类型计分。开启「仅允许白名单」后，未匹配放行规则的请求也可按非白名单处理。
- **UA 白名单**可配置排除项。**机房扣分豁免 UA**只免除机房扣分。**IP 特赦名单**每行填写一个 IP，命中时跳过 IP 评分、冷却更新和低分拦截。UA 规则、已有封禁检查和 Token 风控照常执行。
- 可以在「订阅规则」输入 UA 和 IP 测试归类、ASN 和分值。在「封禁记录」可查看 IP 评分与当前匹配的明文订阅 Token，并手动封禁、解封或删除已解除和已到期的记录。删除会将记录从列表移除，数据库保留记录用于封禁历史和计数。

### 评分、封禁与恢复

命中有效 IP 或 Token 封禁时，订阅请求返回 `404`。普通 UA 拦截或低分拦截返回 `403`。

| 条件 | IP 分数变化 |
| --- | ---: |
| 扫描器 UA、浏览器 UA、非白名单类型 | 分别扣 80、20、40 分 |
| 机房 IP 且 UA 未获豁免 | 额外扣 15 分 |
| 请求新触发 Token 封禁 | 额外扣 40 分 |
| 凭证有效、UA 符合白名单放行规则、来源为非机房且未命中已有封禁 | 加 10 分 |
| 凭证有效、未命中已有封禁、本次净变化为 0 且信誉低于 70 | 加 1 分 |

IP 初始为 70 分，范围为 −100 至 200 分。执行模式下低于 40 分的请求会被拦截，降到 0 分及以下会自动封禁。命中已有封禁时，通过 UA 白名单校验的请求保持原分数，其他请求按分类扣分。封禁期间的计分流程会重置两小时冷却。冷却结束后每小时恢复 1 至 3 分，动态封禁在分数达到 40 时自动解除，后续可继续恢复至 70 分。

Token 计数只处理因 UA 规则被拒绝、且凭证能关联到用户的请求。扫描器、浏览器和非白名单分别计数。达到同一 Token 的不同 IP 数或同一 IP 访问次数阈值时，自动封禁 90 至 180 天。手动解封后重新计数，旧 Redis 键按原 TTL 过期。

手动封禁按设定时间生效。已解除或到期的封禁历史可在后台查询。暂停风控时，设置 `RISK_ENABLED=false` 并刷新配置缓存。

# **V2Board**

- PHP7.3+
- Composer
- MySQL5.5+
- Redis
- Laravel

## Document
[Click](https://v2board.com)

## Sponsors
Thanks to the open source project license provided by [Jetbrains](https://www.jetbrains.com/)

## Community
🔔Telegram Group: [@unofficialV2board](https://t.me/unofficialV2board)  

## How to Feedback
Follow the template in the issue to submit your question correctly, and we will have someone follow up with you.
