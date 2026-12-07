# xianyu-pilot-pro（闲鱼助手 · 二改版）

面向闲鱼平台的个人/商户自动化运营助手：多账号 Cookie 管理、即时消息监控、AI 客服自动回复、商品批量管理、商机挖掘、滑块自动求解、自动发货与通知等。

## 📌 来源说明

本项目是 **二次开发版本（衍生版）**，并非原仓库官方发行版：

- 原仓库：[dameng2026/xianyu-pilot-pro](https://github.com/dameng2026/xianyu-pilot-pro)
- 更早的前身：[dameng2026/xianyu-pilot](https://github.com/dameng2026/xianyu-pilot)

本仓库在上游代码基础上做了本地化改造与维护，功能增删、配置默认值、部署脚本与依赖版本均以本仓库实际代码为准。上游后续如有更新，可自行比对后合并：

```bash
git remote add upstream https://github.com/dameng2026/xianyu-pilot-pro.git
git fetch upstream
git diff upstream/main --stat
```

原项目按 [Apache License 2.0](LICENSE) 发布，本仓库沿用同一许可证并保留原始版权声明。使用、分发或再修改时请遵守许可证要求。

> 本项目仅供学习研究与实践交流使用。使用前请阅读并遵守闲鱼平台服务协议及相关法律法规，勿用于任何违反平台规则或法律的目的。

---

## ✨ 功能概览

- **多账号管理**：Cookie 加密存储、账号健康状态探测、WebSocket 保活、Cookie 失效自动检测
- **消息监控与自动回复**：实时接收买家消息，前端 SSE 推送；AI / 关键词 / 规则多策略自动回复
- **AI 客服**：知识库学习（RAG）与多模型接入，支持润色关键词、禁用词与用量计费
- **商品管理**：批量上下架、改价、图文生成、发货信息同步
- **商机挖掘**：按关键词 / 类目 / 对标店铺搜索热门商品，支持快速（MTOP 直调）、慢速（浏览器）、智能（自动降级）三种模式
- **滑块求解**：多浏览器后端（Playwright / patchright / CloakBrowser）、冷却与成败记录、代理池与 x5sec 缓存
- **自动发货与通知**：短信 / 邮件 / Webhook / 飞书等多渠道，规则模板可配置
- **ACG-Faka 发卡网对接**：卡密组可绑定发卡网外部货源，自动提卡、失败归还、成功确认，RSA-SHA256 非对称鉴权，可选载荷加密
- **运营分析**：仪表盘、订单统计、商品数据分析、增长合伙人体系
- **双端界面**：管理后台（admin-web）与用户端（user-web）

## 🏗️ 技术架构

Docker Compose 单栈部署，共 10 个服务：

| 服务 | 说明 | 技术栈 |
|------|------|--------|
| `mysql` | 主业务数据库（MySQL 8.4 LTS） | MySQL |
| `redis` | 缓存 / x5sec 缓存 / 队列 | Redis 7 |
| `crawler-postgres` | 爬虫服务数据库 | PostgreSQL 16 |
| `backend` | 管理端与用户端 API（端口 18080） | Java 17 / Spring Boot |
| `automation` | 闲鱼自动化核心服务（WS 保活、消息监控、滑块触发） | Python 3.12 / FastAPI |
| `automation-worker` | 自动化后台任务（定时回复、数据同步） | Python 3.12 |
| `crawler-service` | 浏览器自动化服务（滑块求解、店铺爬取、商机搜索，端口 3001） | Node.js / TypeScript / Playwright |
| `crawler-worker` | 爬虫后台任务（xvfb 有头窗口降低风控） | Node.js |
| `admin-web` | 管理后台（本机 HTTP 3006） | Vue 3 / Vite |
| `user-web` | 用户端（本机 HTTP 5174） | Vue 3 / Vite |

## 🚀 快速开始（本地 / Docker Compose）

### 环境要求

- Docker Engine 24+（含 Docker Compose v2）
- 内存建议 ≥ 8 GB（浏览器自动化较吃资源）

### 第一步：准备配置

```bash
cp .env.example .env
```

`.env.example` 是本地开发示例，默认值可直接运行，仅用于本机体验。至少确认以下三项（生产环境必须替换为高强度随机值）：

```bash
ADMIN_JWT_SECRET=...
JWT_SECRET=...
COOKIE_CRYPTO_SECRET=...
```

生成随机密钥：

```bash
openssl rand -base64 48
# 或
python -c "import secrets; print(secrets.token_urlsafe(48))"
```

首次本地体验需保持：

```bash
ADMIN_SEED_ENABLED=true
```

### 第二步：启动

```bash
docker compose up -d --build
```

### 第三步：访问

| 入口 | 地址 | 说明 |
|------|------|------|
| 管理后台 | http://localhost:3006 | 首次启动 seed 生成 `admin` 账号 |
| 用户端 | http://localhost:5174 | 注册或使用 seed 账号 |
| 后端健康检查 | http://localhost:18080/api/health | - |

首次启动会通过 Flyway 执行数据库迁移并初始化基础数据。`ADMIN_SEED_ENABLED=true` 时默认管理员密码为 `123456`，**登录后请立即修改**；体验完毕后建议改回 `false` 并重启 `backend`。

> 本地开发也可以直接运行 `dev-start.ps1`（Windows）：它会读取 `.env`、启动基础设施容器，并在本机以热重载方式运行各服务。

## ⚙️ 配置说明

仓库提供两份配置模板，均受版本控制；真实配置不会上传：

| 文件 | 用途 | 是否会提交 |
|------|------|-----------|
| `.env.example` | 本地开发示例（弱默认值） | 是 |
| `.env.production.example` | 生产环境模板（占位符） | 是 |
| `.env` / `.env.production` | 真实配置 | **否**（已被 `.gitignore` 排除） |

生产模板同时是部署预检的变量白名单：`.env.production` 中出现的每个键都必须先在 `.env.production.example` 中声明。`scripts/production-preflight.sh` 会校验密钥长度、占位符、必填项与资源限额；任何 `replace-with-*` 占位符都会导致预检失败。

关键配置分组：

- **数据库**：`MYSQL_*`、`REDIS_*`、`CRAWLER_DB_*`
- **安全密钥**：`*_SECRET`、`*_TOKEN`、`*_PASSWORD`（≥ 32 位 URL 安全字符）
- **端口与跨域**：`BACKEND_PORT`、`ADMIN_WEB_PORT`、`USER_WEB_PORT`、`*_CORS_ALLOWED_ORIGINS`
- **代理与滑块**：`USE_RESIDENTIAL_PROXY`、`RESIDENTIAL_PROXY_*`、`SLIDER_BROWSER_BACKEND`
- **监控**：`MONITORING_ENABLED` 及 `MONITORING_*`（默认关闭）

## 🔗 ACG-Faka 发卡网对接

卡密仓库里的任意卡密组都可以额外绑定一个 ACG-Faka 发卡网外部货源：

1. 发卡网侧：把本仓库 `integrations/acg-faka/AcgFakaBridge/` 整个目录放入 ACG-Faka 站点 `app/Plugin/`，后台启用；
2. 闲鱼侧：卡密仓库 → 目标卡密组 →「发卡网」→ 保存货源，复制生成的**客户端公钥**；
3. 发卡网侧：把客户端公钥粘贴到插件配置，保存并启用；复制插件的**服务端公钥**回填到闲鱼侧（或测试连接自动获取）；
4. 闲鱼侧「测试连接」通过后，像普通卡密组一样在自动发货规则/货源库中选择即可。

接口使用 RSA-2048 + SHA-256 非对称签名、时间戳 + nonce 防重放、`clientOrderId` 幂等提卡；可选 RSA-OAEP + AES-256-GCM 载荷加密。完整协议与排障见 [docs/acg-faka-integration.md](docs/acg-faka-integration.md)。

> 升级到本功能时需要执行 automation-service 迁移 `V1.35__create_acg_faka_source.sql`（已登记在 `db/migrations-manifest.json`），否则“保存发卡网货源”会因缺少 `acg_faka_source` 表失败。

## 🔐 生产部署

生产 compose 与部署脚本：`docker-compose.prod.yml`、`scripts/production-preflight.sh`、`scripts/prod_deploy.py`。

上线前必须满足：

- 复制 `.env.production.example` 为 `.env.production`，替换全部 `replace-with-*` 占位符
- `ADMIN_SEED_ENABLED=false`、`SCHEMA_RUNTIME_MUTATIONS_ENABLED=false`
- 资源限额（`*_MEMORY_LIMIT_BYTES`、`*_CPUS`、`*_PIDS_LIMIT`）按实际压测结果填写
- 完成三套数据库（core / automation / crawler）的备份与迁移验证
- 通过 `bash scripts/production-preflight.sh` 后再执行发布

> 部署文档仅供参考。部署环境差异较大，遇到问题需自行排查；本项目不提供技术服务。

## 📁 目录结构

```
apps/
  admin-web/           # 管理后台前端（Vue 3）
  user-web/            # 用户端前端（Vue 3）
  core-api/            # 核心后端（Java Spring Boot，管理/用户 API、计费、同步）
  automation-service/  # 自动化服务（Python，WS 保活、消息监控、滑块触发、AI 回复）
  crawler-service/     # 爬虫服务（Node/Playwright，滑块求解、店铺爬取、搜索）
scripts/               # 发布、预检与契约测试脚本
deploy/                # Nginx / systemd 部署模板
db/                    # 迁移清单与发布凭证模板（migrations-manifest.json）
monitoring/            # Prometheus / Grafana / Alertmanager 配置
```

## 🧪 测试与质量

```bash
python -m pytest scripts/tests/ apps/automation-service/tests/ -q
```

前端契约测试位于 `apps/user-web/scripts`、`apps/admin-web/scripts` 下的 `*.test.mjs`。

## 📄 许可证

本项目沿用上游的 [Apache License 2.0](LICENSE)。使用或分发时请保留版权声明与修改文件标注等许可证要求，完整条款见 [LICENSE](LICENSE)。

## ⚖️ 免责声明

1. 本项目与闲鱼/淘宝平台无任何隶属关系。项目通过用户自有 Cookie 与 Web 界面接口实现自动化，请自行承担账号使用风险。
2. 请勿将本项目用于批量注册、恶意营销、刷单等违反平台规则的行为。
3. 使用本项目即表示您知悉并同意自行承担由此产生的一切后果。