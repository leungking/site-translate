# leungking/site-translate — 全站翻译

社区论坛一键三语：**简体｜繁體｜EN**，右下角胶囊为唯一入口，同时切换 Flarum 界面语言与帖子内容。

## 原理

- **EN**：浏览器只连本站，服务器代理 Google 翻译，访客无需直连 Google。术语保护：站点配置的专名（设置 `leungking-site-translate.protected_terms`，逗号分隔，存数据库不入仓库）永不译成英文（占位符往返校验，丢失则回退原文不缓存）。
- **繁體**：服务器本地 OpenCC（`s2twp`）转换 + Flarum 繁体语言包（`flarum-lang/chinese-traditional`），不外发。
- **自研插件页**（我的房屋 / 房贷计算 / 报修 / 选举 / 投诉助手）：英文走前端本地词典（`js/forum.js` 内 `DICT_EN`，含下拉选项、占位符与投诉生成文本的固定模板；小区名与用户自填简述原样保留），房号、金额、面积、日期、昵称等动态值**绝不**送翻译接口；繁體走本地 OpenCC。
- **EN 备选引擎**（Google 非官方端点无公开配额、按 IP 限流，429/不可用时自动切换，成功结果同样进缓存）：① DeepL，设置 `leungking-site-translate.deepl_key`（Free 旧计划 50 万字/月，新 Developer 计划为一次性额度，以账号为准）；② 自建 LibreTranslate，设置 `leungking-site-translate.libretranslate_url`（可选 `.libretranslate_key`），无配额、受主机 CPU/内存限制；③ MyMemory，无需 key，匿名 5,000 字/天（按服务器 IP），设置 `leungking-site-translate.mymemory_email` 后 50,000 字/天，单次请求 500 字节上限，超长串自动按句/分句切成 ≤450 字节分段逐段翻译再拼接（任一段失败整串回退下一引擎，不展示半译文）。
- **昵称/用户名**永不翻译。
- 缓存：SQLite `storage/translate-cache/cache.sqlite`（与旧 `public/translate-api.php` 同位置，升级不丢缓存）。限流 90 次/分钟/IP；上游不可用时回退原文，不白屏。
- 接口：`POST /api/site-translate`（扩展路由，替代旧散文件 `public/translate-api.php` 与 `custom_footer` 注入）。

## 后台设置

后台 → 扩展 → 全站翻译：Google / DeepL / LibreTranslate / MyMemory 四家各有开关与优先级（1–4，数字越小越先用；默认 Google → DeepL → LibreTranslate → MyMemory，默认开启 Google + MyMemory），各自配置（DeepL key、LibreTranslate 地址及可选 key、MyMemory 联系邮箱）与不翻译的专名均可直接填写保存、立即生效。

## 依赖

- 服务器需安装 `opencc`（`apt install opencc`）。
- 繁体界面语言包：`composer require flarum-lang/chinese-traditional`。

## 升级 Flarum 主程序时怎么做

翻译已是标准扩展，和 locked-tags / chinese-search 同级管理，`composer update` 不会覆盖它。升级流程：

1. **备份**：`backup-flarum.sh` 全量备份（DB + config + extend + composer + storage），确认备份包生成。
2. **看兼容**：各 leungking 扩展 `composer.json` 的 `flarum/core` 约束（如 `^2.1`）；大版本升级（如 2.x→3.x）先逐个改约束并在本地/测试环境验证，不要直接在生产硬升。
3. **升级**：`composer update flarum/core -W`（或按官方升级说明），然后 `php flarum migrate && php flarum cache:clear`。
4. **回归**：首页、帖子页、搜索、我的房屋、房贷计算、三语切换、深浅两态各看一遍；`php flarum info` 确认扩展都在。
5. **回滚**：出问题用备份包 `restore.sh` 恢复，或 `composer require flarum/core:<旧版本> -W` 后清缓存。

注意：不要再往 `public/` 放散文件、不要用 `custom_footer` 注入脚本——新功能一律做成扩展或写进现有扩展，否则升级/迁移时容易丢失且无版本管理。`custom_less`（后台自定义样式）存在数据库里，升级不丢，但改它前先备份设置。
