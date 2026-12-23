# Stapleport Collect for MPAY V1

适配 [MPAY V1.4.0](https://github.com/techhaha/mpay/tree/8e1ceb25bb701d8a68ce4f7e532e883a67b91f38) 的第三方支付插件。站长安装后，通道表单只填自己的 EVM 收款地址。无需提供私钥或助记词。使用独立支付方式 `sp_collect`，不要复用内置 TRC20 的 `usdt`。不兼容 mpay_v2 的数组接口。

| 收银台功能 | 测试 | 正式 |
|---|---|---|
| MPAY 人民币原价、自动折算并锁定报价 | USDSP | BSC USDT |
| 钱包连接、切换或添加网络、直接转账 | Stapleport Testnet 78756 | BNB Smart Chain 56 |
| 地址二维码、复制、倒计时、自动验款、浏览器链接 | 支持 | 支持 |
| 填地址领取测试币、免钱包自动付款 | 支持 | 关闭 |
| 向 MPAY 提交付款确认 | 永不提交 | 服务端核验后提交 |

测试到账只显示在收银页。MPAY 单保持待付，按原规则到期。正式发货和扣库存由商户系统收到 MPAY 有效通知后自行幂等处理。插件没有退款、主动关单或后台查询接口。

## 0.1.2 升级和预检

请替换新版 `public/stapleport/checkout.html`，清理缓存并刷新旧标签页。收银台会在请求发送前复核订单、账号和网络。明确拒绝后重新查单。钱包超时、结果不明或已返回交易哈希时，请先查交易和原单，切勿清除浏览器记录重付。同一浏览器、配置和站点的标签页共享付款保护。请只用一个设备、一个页面操作。浏览器需允许本地存储，并支持 Web Locks 或 IndexedDB 才能通过按钮发款。

截止时按原单再查款。查询失败保留原状态供重查。确认无款才记过期，有到账迹象的过期单转 `review`，不会按成功入账。核对时在私有库 `sp_orders` 按支付单号 `txn` 查 `ref`、`checked` 和 `state`，再比对宿主流水与原网络到账，记录处理人及处理结果。过期后新收到的迟款需人工对账。请勿公开 `secret` 和完整记录。

1. 先在隔离站升级，暂停新开 Stapleport 订单，备份插件和整个私有目录。保留原配置、SQLite、订单记录和其他支付渠道。把新版 `app/`、`public/` 中的 Stapleport 文件和根目录两个 `stapleport-*.php` 一起更新，刷新插件目录并重载相关进程。
2. 收银页使用 MPAY 的 Composer 依赖与原有 MySQL 配置，只读核对商户订单、当前支付单和渠道。确认 PHP-FPM 可加载相同的环境配置、`config/database.php` 和 PDO MySQL，数据库时间按宿主默认的上海时区处理。无需另填密码。
3. 在 MPAY 根目录用收银服务用户运行 `php stapleport-preflight.php`。核对输出的网络和 `preflight OK`。此命令不创建订单或转账。失败时先核对 PHP 扩展、目录权限、环境配置和未结订单。切网前需处理原网络未结单，误切后请恢复原模式并对账。测试站和正式站分开部署。
4. 测试模式下新建一个订单，确认能看到二维码。在宿主中关闭订单或换用其他渠道，旧页应在下次核对后隐藏地址并拒绝付款。再用新订单验证测试币到账不发货，确认其他渠道仍按原流程工作。无法核验时切勿继续付款。
5. 更换收款钱包只影响新订单，旧单按原地址核验。任一路检测到入账后都不会重新开放付款。部分到账、迟到或收款状态冲突请人工核对，切勿按原金额重付。已复制或截图的链上地址无法撤销。

本版用上游原表结构在隔离的 MariaDB 验证预检、有效支付单和换单拦截。收款与通知使用本地模拟，历史测试链记录见下文。未做主网实付。

## 站长安装

1. 使用单机部署、独立测试站点和 HTTPS 域名根目录。需 MPAY 原有依赖、PHP 8.2+、cURL、PDO SQLite、mbstring。Web 根目录必须指向 MPAY 的 public。先审查 [发行包](https://github.com/ZWJKFLC/mpay-stapleport/releases)。将包内 app 和 public 按层级合并到 MPAY，复制 stapleport-scan.php 和 stapleport-preflight.php 至 MPAY 根目录。不要覆盖同名文件。
2. 在 MPAY 根目录用 PHP 服务用户创建私有配置。仅首次安装执行。编辑 settings.php，将 origin 改成自己的固定 HTTPS 根地址，末尾无斜杠。保持 mode 为 test。后台、PHP-FPM 和扫描进程必须共享目录，绝不对公网开放。备份数据库和配置。

```sh
umask 077
mkdir stapleport-private
cp -n settings.example.php stapleport-private/settings.php
touch stapleport-private/test.sqlite
```

3. 在站点的 Nginx server 中增加下列规则，替换 PHP-FPM 套接字。保留原有 MPAY 的 API 路由。关闭这两条路径的访问日志与缓存，避免记录临时付款链接。PHP 需保留原始 REQUEST_URI。

```nginx
location ~ ^/stapleport/(checkout|status)/[a-f0-9]+/$ {
    access_log off;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/stapleport/index.php;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}
```

4. 后台登记支付方式 sp_collect，标明“SP 测试币，仅演示”。刷新支付插件目录，选择 Stapleport Collect，填写自己的 0x 钱包地址，启用通道并配置测试路由，重启常驻进程。测试站不连接生产商户。用该方式下一个人民币订单，在跳转收银台点击免钱包测试付款，核对页面和区块浏览器。钱包手动转账与自动付款二选一。
5. 用同一服务用户每分钟运行一次 `php /绝对路径/MPAY/stapleport-scan.php`。监控退出码及积压，单轮最多 100 单。即使买家关闭页面，扫描器仍会验款。线上回调固定发往本站 /api/pay/{支付号}/notify，禁止重定向。地址令牌与回调凭证分离。回调查本地已验记录，检查支付号、通道、地址、网络、金额和时限。返回 success 才停止重试。重复通知由 MPAY 生命周期去重。
6. 正式部署需另建独立环境并完成商户通知与对账验收。使用 mode 为 bsc 的配置，预建私有 bsc.sqlite，支付方式明确写“USDT · BSC BEP20”。不要在有未完成订单的站点切换模式。不要将配置、数据库、订单链接或日志提交到仓库。

## 结算边界

MPAY 传入人民币分。插件使用 [Frankfurter 的 ECB 参考汇率](https://frankfurter.dev/)折算美元，向上取到美分，按美元与支付币 1:1 报价。二维码只含订单地址。正式模式仅接受 [BSC 上的 USDT](https://bscscan.com/token/0x55d398326f99059ff775485246999027b3197955)，付款人需备 BNB。服务端对比 Collect 订单、链上记录和创建时基线。订单地址到账与[归集到收款钱包](https://collect.stapleport.com/developers/guides/sweep-costs/)分开，启用前核实归集成本、最低可用金额和对账流程。

按 MPAY 和 Collect 两者较早的截止时间执行。请预留扫描和链上确认时间。超额、异常、到期后才验到的款项、商户取消及回调失败需人工对账。不要根据前端展示、回跳、用户提交的交易哈希或请求金额发货。

## 验收范围

使用 MPAY 原版插件工厂、支付请求与结果校验器，隔离 SQLite 和移动尺寸 Chromium。6.66 CNY 折算 1.00 USDSP，[测试链区块 916 的交易](https://blockscan-test.stapleport.com/tx/0xe88363ac862a98491af56a161542b5c692d75a6c01d6bb2d9232825d389b8fa9)到账后仅记录模拟成功。支付方式从通用名称调整为独立编码后，使用原单重试核对同一收银页。正式回调仅用模拟记录和 ThinkPHP 请求验证。未运行完整 MPAY 商户站点或主网实付。

<img src="./test-paid.png" width="240" alt="手机端测试到账">

离线测试使用原版 MPAY 类、模拟网络和隔离数据库。构建收银页基于 [Collect Checkout](https://github.com/ZWJKFLC/collect-checkout)，许可见 THIRD_PARTY.txt。

```sh
MPAY_ROOT=/absolute/path/to/mpay-v1 sh tests/check.sh
cd ui && npm ci --ignore-scripts && npm test && npm run build
```

Need help with setup or a test payment? Use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep keys, checkout links and customer details private.
