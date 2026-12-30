# ip2region 离线查询

来源为 [lionsoul2014/ip2region](https://github.com/lionsoul2014/ip2region/tree/e31db9f94e883f7c3e6bfa1da5215a7e002d0704)，授权见 LICENSE.md。

- `Searcher.class.php` 来自 `binding/php/xdb/`，仅清理行尾空白。
- `ip2region_v4.xdb` 和 `ip2region_v6.xdb` 来自 `data/`，按国家或地区、省、市、运营商、国家代码的顺序解析。

三份离线数据库统一存放在 `storage/app/ipdb/`。本目录保留 PHP 读取器和授权文件。IPinfo Lite 默认文件名为 `ipinfo_lite.mmdb`，可通过 `RISK_MMDB_PATH` 覆盖。

更新时请同时检查两种地址的数据格式及读取器兼容性。IPinfo Lite 继续用于 ASN 和缺失字段补充。历史记录显示查询时的归属地和节点名称。
