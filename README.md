# WP Offload GitHub (v2.0.0 升级修复版)

把 WordPress 媒体库附件转存到 GitHub 仓库，并输出 CDN 外链。

原版：[joaogsleite/wp-offload-github](https://github.com/joaogsleite/wp-offload-github)（GPL2，最后更新 2023-03）
本版在其基础上重写修复并补齐企业级功能，协议保持 GPL2。

## 相对原版修了什么

原版是 213 行的最小实现，读代码确认存在以下问题，本版全部修复：

| 原版问题 | 后果 | 本版做法 |
|---|---|---|
| 上传后无条件 `unlink()` 本地文件 | 任何失败图就没了 | 先 `HEAD` 确认远端 200 才删（可开关，默认保留） |
| `disable_all_image_sizes` 禁用全部缩略图 | 响应式图片全废 | 原图 + 全部缩略图都上传，元数据记录每个尺寸 URL |
| `$reply->data->error` 访问不存在属性 | 失败被吞，PHP warning | 检查 HTTP 状态码，返回 GitHub 原始错误信息，记录日志 |
| 外链是 `站点/wp-content/uploads/xxx`，靠插件在加载时拦截路径实时回源 raw | 多数 web 服务器对不存在的本地文件直接 404，走不到插件；每张图都实时请求 GitHub、无缓存 | `wp_get_attachment_url` / `image_src` / `srcset` 过滤器直接输出 CDN URL；代理模式改走 `/?wogh_img=ID` + 本地缓存 |
| 无后台设置页，只能写 wp-config | 改配置要登服务器 | 设置 → WP Offload GitHub（仍兼容原版 `WP_OFFLOAD_GITHUB_*` 常量） |
| 无 CDN 域名、批量转存、失败重试、日志、检测 | 功能缺失 | 已补齐（见下） |
| 上传在 `wp_handle_upload` 阶段做、先改文件名再依赖元数据后删文件 | 流程脆弱，与缩略图生成冲突 | 改在 `wp_generate_attachment_metadata` 完成后统一转存 |

## 功能

- 上传自动转存：原图 + 所有缩略图尺寸，按内容 md5 路径去重（同图不重传）
- 全站 URL 替换：`wp_get_attachment_url` / `wp_get_attachment_image_src` / `wp_calculate_image_srcset`（按尺寸映射）
- 文章内容本地 URL 批量改写为 CDN URL（可关）
- 转存后删本地：确认远端 200 才删（可关）
- 存量图片批量转存、失败队列一键重试、并发锁、上传失败自动重试
- 媒体库「图床」状态列、最近 100 条日志、外链健康检测
- 外链方式：自定义域名（Cloudflare Worker 反代，推荐）/ jsDelivr / raw / 本站代理
- 测试连接、测试上传（显示真实外链、HTTP 状态、失败原文）
- WP-CLI：`wp wogh offload`、`wp wogh status`

## 安装配置

1. 上传本目录 zip 到 WordPress，启用插件
2. GitHub 新建**公开**仓库，生成 fine-grained PAT（仅该仓库 Contents: Read and write）
3. （推荐，国内访问用）Cloudflare 部署 `cloudflare-worker/worker.js`（改 USER / REPO / BRANCH），绑定自定义域 `img.你的域名`
4. 后台「设置 → WP Offload GitHub」填 owner / repo / branch / token，外链方式选自定义域名并填 `https://img.你的域名`，保存
5. 点「测试 GitHub 连接」→「测试上传」验证；之后媒体库上传图片即自动转存
6. 存量图片点「批量转存未转存图片」

## 文件结构

```
wp-offload-github/
├── wp-offload-github.php          # 入口 + 选项
├── src/github.php                 # GitHub API（上传/检查/URL）
├── src/offload.php                # 转存核心、URL 过滤、内容改写、批量、日志、CLI
├── src/public-endpoint.php        # 本站代理模式（带缓存）
├── src/settings.php               # 后台设置页 + AJAX
├── assets/admin.js
├── cloudflare-worker/worker.js    # Cloudflare Worker 反代脚本
└── README.md
```

## 测试说明

- 33 项 PHP 桩测试（`/root/app/test-wogh.php`）全绿：设置读写、连接检查（401/404/私有/只读）、原图+缩略图双上传、去重幂等、URL/srcset 映射、代理模式、删本地安全门、页面渲染、URL 生成
- PHP 语法检查、JS 语法检查通过
- **未实测**：真实 GitHub 上传需你的 token 和仓库；填好配置后点「测试上传」即可验证

## v2.1.0 更新

- **批量转存提速**：一次 AJAX 批次（12 张）内把所有附件原图+缩略图收集起来，走 GitHub Git Data API 一次提交（ref → commit → tree → commit → PATCH ref，4 次 API 往返处理 N 个文件），不再每个文件一次 PUT/commit；单文件或批量失败自动回退逐文件 PUT
- **修「刷新页面报网络错误」**：页面卸载/刷新中断在途 AJAX 时不再弹错误提示；真实失败会显示 HTTP 状态码 + 服务器返回内容摘要，不再只有「网络错误」；锁在请求中断时通过 shutdown 释放，不会卡 90 秒

## v2.2.1 更新

- 修复「批量转存总是重复报同一批附件失败」：本地文件不存在的附件标记永久跳过（99），批量转存查询排除失败过的附件
- 可重试失败最多尝试 3 次，超过转永久跳过，不再无限重复累加失败数；旧数据（时间戳形式的失败标记）自动迁移为 1 次
- 状态栏新增「已跳过(缺文件等)」计数

## v2.2.2 更新

- 后台设置页移除原插件作者推广链接，界面仅保留本站推广位与作者信息 YG

## v2.2.3 更新

- **修复批量转存写入 base64 文本的严重 bug**：Git Data API `createTree` 的 `content` 字段只接受原始文本，改为先 `POST /git/blobs`（encoding=base64，GitHub 自动解码为二进制）再 `createTree` 引用 blob sha（WP 自带 Requests 并发创建 blob）
- 外链统一：输出 URL 时按当前外链配置动态重建（jsDelivr/raw/自定义域名切换后旧附件自动跟着变）
- 新增「统一为当前外链域名」按钮：把已发布文章内容里写死的旧 jsDelivr/raw 链接批量改写为当前域名

## v2.2.4 更新

- **后台任务**：批量转存/重试失败改为服务端 WP-Cron 链式任务，点一次后关闭浏览器、电脑都不影响，服务器自己跑完；设置页可查看进度与取消
- **统一外链扩展到主题图片**：「统一外链（文章 + 主题/分类图片）」现在同时改写文章内容、主题/插件 options（zibll_options、theme_mods、小工具等，序列化安全）、postmeta（分类/封面/页面构建器）、termmeta；旧 jsDelivr/raw 域名和本地 uploads 地址都会替换为当前 CDN 域名
- 新增 cron 兜底看门狗（5 分钟）防链中途中断

## v2.2.5 更新

- 设置页新增「立即检查更新」按钮：清除 WordPress update_plugins 缓存并强制检查，直接显示「当前版本 / Release 最新版本 / 是否有更新」，不再等 12 小时缓存；同时显示当前版本号
