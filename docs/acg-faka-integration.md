# ACG-Faka 发卡网对接说明

本文档描述 xianyu-pilot-pro 自动发货与 ACG-Faka 发卡网之间的对接方式，包含两端配置、接口协议、鉴权算法与排障方法。

## 1. 总体结构

```text
闲鱼买家付款
    │
    ▼
xianyu-pilot-pro（Java 调度 / Python 实时 WS）
    │  按商品绑定的“卡密组”判断来源
    │
    ├─ 本地卡密组：走原有 card_item 认领逻辑（不变）
    │
    └─ 外部卡密组：调用 ACG-Faka 插件接口
            │  POST /plugin/AcgFakaBridge/Api/claim
            │  RSA-SHA256 签名 + 可选 AES-GCM 载荷加密
            ▼
        ACG-Faka（PHP）
            │  card 表行锁 + 幂等提卡
            ▼
        返回卡密 secret → 闲鱼侧发送给买家
            │
            ├─ 发送成功：finalize（确认消耗，禁止回滚）
            └─ 发送失败：release（归还库存，允许下次重试）
```

设计要点：

- **外部卡密组**仍然是 `card_group` 表的一行，因此自动发货规则、货源库、手动发货的卡密组选择器无需改动。
- 外部对接配置存放在独立表 `acg_faka_source`，按 `tenant_id + card_group_id` 唯一绑定，私钥加密落库。
- 提卡是**幂等**的：同一个 `clientOrderId` 重复请求只会返回同一批卡，不会重复扣库存。
- 发送失败会 `release` 归还卡密；发送成功会 `finalize` 锁定消耗。
- 卡密组库存计数会按插件返回的 `stockAfter` 同步到 `card_group`，前端卡密仓库能直接看到远程库存。

## 2. ACG-Faka 插件安装

插件目录：`integrations/acg-faka/AcgFakaBridge/`（本仓库交付物），部署时复制到 ACG-Faka 站点的 `app/Plugin/AcgFakaBridge/`。如果你直接在 ACG-Faka 工程内开发，对应目录是 `acg-faka-main/app/Plugin/AcgFakaBridge/`。

1. 将整个 `AcgFakaBridge` 目录放到 ACG-Faka 站点的 `app/Plugin/` 下。
2. 进入后台「通用插件」页，找到 **ACG-Faka 发卡网对接**，点击「配置」。
3. 首次启用/启动时插件会自动：
   - 创建 `bridge_claim` 提卡记录表；
   - 生成服务端 RSA-2048 密钥对（私钥只保存在 `Config/Config.php`）；
   - 在插件日志中写入初始化记录。
4. 复制配置页中的 **服务端公钥**，填写到闲鱼侧货源的「服务端公钥」字段（或点击测试连接自动获取）。
5. 在闲鱼侧「卡密仓库 → 发卡网对接」里保存货源后，会显示 **客户端公钥**；把它粘贴到插件配置页的「客户端公钥」字段，保存并启用插件。同一个发卡网站需要对接多个闲鱼租户/货源时，可以把多个客户端 PEM 依次粘贴到该字段（每行一个），插件会逐个尝试验签。
6. 插件配置项：

| 配置键 | 说明 |
| --- | --- |
| `key_id` | 可选的密钥标识；填写后请求头必须一致。多站点共用一个闲鱼实例时建议每个站点不同 |
| `client_public_key` | 闲鱼侧生成的客户端公钥（PEM） |
| `server_private_key` | 服务端签名私钥（自动生成，勿手改） |
| `server_public_key` | 服务端公钥（自动生成，复制给闲鱼侧） |
| `timestamp_tolerance` | 请求时间戳允许偏差（秒），默认 300 |
| `max_quantity` | 单次提卡数量上限，默认 10 |
| `allowed_commodities` | 允许提卡的商品 ID 列表，逗号分隔；留空表示不限制 |
| `allowed_ips` | 可选 IP 白名单，逗号分隔；留空表示不限制 |
| `require_encryption` | 是否强制要求载荷加密（1=是） |
| `enable_claims` | 提卡总开关（1=允许） |
| `debug` | 调试日志开关 |

> 插件接口地址形如 `https://你的发卡网/plugin/AcgFakaBridge/Api/claim`。站点部署在子目录时请把子目录包含在 `base_url` 中。

## 3. 闲鱼侧配置

入口：用户端「卡密仓库」页面，对目标卡密组点击「发卡网」按钮。

字段说明：

| 字段 | 说明 |
| --- | --- |
| 站点地址 | ACG-Faka 站点根地址，如 `https://faka.example.com` |
| 商品 ID | 发卡网 `commodity.id`，可在发卡网后台商品编辑页 URL 或商品列表中查看 |
| 种类 / 规格 | 可选，用于只提某个 `race` 或某个 SKU 的卡 |
| Key ID | 可选，必须与插件 `key_id` 一致 |
| 载荷加密 | 开启后请求/响应使用 RSA-OAEP + AES-256-GCM 加密 |
| 服务端公钥 | 用于校验插件响应签名；建议点击「测试连接」自动获取 |
| 超时 | 单次请求超时毫秒数，默认 15000 |

保存后会生成客户端 RSA-2048 密钥对：

- **客户端公钥**：显示在弹窗中，复制到发卡网插件配置；
- **客户端私钥**：使用 `COOKIE_CRYPTO_SECRET` 派生的 AES-256-GCM 加密后保存在 `acg_faka_source.client_private_key`，不会返回前端。

建议流程：

1. 闲鱼侧先保存货源，复制客户端公钥；
2. 在发卡网插件配置里粘贴客户端公钥并启用插件；
3. 回到闲鱼侧点击「测试连接」，确认返回库存与商品名；
4. 在自动发货规则/货源库里像普通卡密组一样选择该卡密组。

## 4. 接口协议

### 4.1 通用约定

- 所有接口均为 `POST`，请求/响应体为 UTF-8 JSON。
- 路径：`/plugin/AcgFakaBridge/Api/<action>`，`action` 为 `ping`、`stock`、`claim`、`release`、`finalize`、`commodities` 之一。
- 成功响应：`{"code":200,"msg":"ok","data":{...}}`；业务失败也返回 HTTP 200，通过 `code` 区分（400/401/403/404/409/500/503）。
- 请求头：

| Header | 必填 | 说明 |
| --- | --- | --- |
| `X-AcgFaka-Timestamp` | 是 | Unix 秒级时间戳 |
| `X-AcgFaka-Nonce` | 是 | 16~64 位随机串，10 分钟内不可重复 |
| `X-AcgFaka-Signature` | 是 | Base64(RSA-SHA256 签名) |
| `X-AcgFaka-Key-Id` | 否 | 多站点密钥标识 |
| `X-AcgFaka-Encrypted` | 否 | 固定为 `aes-256-gcm` 时表示载荷已加密 |

### 4.2 签名串

对**原始请求体字节**计算 SHA-256，签名串固定为 5 行（换行符 `\n`，结尾不额外加换行）：

```text
acg-faka-bridge/v1
<action 小写>
<timestamp>
<nonce>
<sha256(raw_body) 小写十六进制>
```

客户端用私钥做 `RSASSA-PKCS1-v1_5 + SHA-256` 签名，Base64 放入 `X-AcgFaka-Signature`。

服务端响应同样使用 `X-AcgFaka-Signature` 签名，签名串为：

```text
acg-faka-bridge/v1
<action 小写>
<请求 timestamp>
<请求 nonce>
<sha256(raw_response_body) 小写十六进制>
```

闲鱼侧配置了「服务端公钥」时校验响应签名；未配置则跳过（建议配置）。

### 4.3 防重放

- 时间戳与服务器时间偏差超过 `timestamp_tolerance` 秒直接拒绝。
- `nonce` 在有效期内只能使用一次，插件用 `runtime` 私有缓存记录；重复使用返回 401。
- `clientOrderId` 做业务幂等，与 nonce 防重放互补。

### 4.4 载荷加密（可选）

请求头带 `X-AcgFaka-Encrypted: aes-256-gcm` 时，请求体是如下信封：

```json
{
  "v": 1,
  "alg": "RSA-OAEP-SHA1+A256GCM",
  "key": "<Base64(RSA-OAEP(SHA-1) 加密的 32 字节 AES 密钥)>",
  "iv": "<Base64(12 字节随机 IV)>",
  "data": "<Base64(AES-256-GCM 密文，不含 tag)>",
  "tag": "<Base64(16 字节 GCM tag)>"
}
```

- AES 密钥每次请求随机生成，用插件服务端公钥做 RSA-OAEP（MGF1-SHA1）包裹。
- **签名仍然对信封原始字节计算**，先验签、后解密。
- 插件响应使用同一 AES 密钥、新的 IV 加密，响应信封格式相同但省略 `key` 字段，并带 `X-AcgFaka-Encrypted: aes-256-gcm`。
- 插件配置 `require_encryption=1` 时，明文请求会被拒绝。

### 4.5 接口明细

#### ping

请求：`{}`

响应 `data`：

```json
{
  "ok": true,
  "pluginVersion": "1.0.0",
  "serverTime": 1765000000,
  "serverPublicKey": "-----BEGIN PUBLIC KEY-----\n...",
  "keyId": "xianyu-pilot",
  "requireEncryption": false,
  "enableClaims": true
}
```

#### stock

请求：

```json
{"commodityId": 12, "race": "", "sku": {}}
```

响应 `data`：`{"commodityId":12,"stock":43,"total":120,"used":77,"locked":0,"race":"","sku":{}}`

#### claim

请求：

```json
{
  "commodityId": 12,
  "quantity": 1,
  "clientOrderId": "xy-ws-3f2a...",
  "race": "",
  "sku": {},
  "orderRef": "200000000001",
  "attribution": "xianyu-pilot-pro"
}
```

响应 `data`：

```json
{
  "claimId": 88,
  "claimNo": "AFB20261207...",
  "status": "claimed",
  "reused": false,
  "commodityId": 12,
  "quantity": 1,
  "cards": [{"cardId": 1001, "secret": "CARD-XXXX", "race": "", "sku": null, "note": ""}],
  "stockAfter": 42
}
```

错误码：

- `409` + `stock_insufficient`：库存不足（不会部分发卡）。
- `409` + `claim_unavailable`：幂等命中但历史卡密已被改动/删除。
- `403` + `commodity_not_allowed`：商品不在白名单。
- `409` + `commodity_not_card_delivery`：商品不是卡密发货方式。

#### release

请求（二选一）：`{"claimId":88}` 或 `{"clientOrderId":"xy-..."}`

响应 `data`：`{"claimId":88,"status":"released","released":1,"stockAfter":43}`

已 `finalized` 的记录拒绝释放；已 `released` 幂等成功。

#### finalize

请求同 release。

响应 `data`：`{"claimId":88,"status":"finalized"}`

#### commodities

请求：`{}`，响应 `data`：

```json
{"records":[{"id":12,"name":"月卡","price":"9.90","status":1,"deliveryWay":0,"stock":43}],"total":1}
```

## 5. 数据表

### 5.1 ACG-Faka：`bridge_claim`

由插件自动创建（实际表名带站点前缀，如 `acg_bridge_claim`）：

| 字段 | 说明 |
| --- | --- |
| `claim_no` | 提卡流水号 |
| `key_id` / `client_order_id` | 幂等唯一键 |
| `commodity_id` / `quantity` | 商品与数量 |
| `card_ids` | JSON 数组，本次认领的 `card.id` |
| `status` | `claimed` / `finalized` / `released` |
| `order_ref` / `attribution` | 闲鱼订单号/来源 |
| `attempts` | 同一 clientOrderId 重新提卡次数 |

### 5.2 闲鱼侧：`acg_faka_source`

见迁移 `apps/automation-service/migrations/V1.35__create_acg_faka_source.sql`。`client_private_key` 为 `enc:v1:` 前缀的 AES-GCM 密文，密钥由 `COOKIE_CRYPTO_SECRET` 派生。

## 6. 排障

| 现象 | 排查 |
| --- | --- |
| `401 签名校验失败` | 检查服务端/客户端公钥是否配对；PEM 是否完整；系统时间是否准确 |
| `401 nonce_replayed` | 客户端不要复用 nonce；检查是否有多实例共用固定 nonce |
| `403 key_id_mismatch` | 闲鱼侧 Key ID 与插件配置不一致 |
| `409 stock_insufficient` | 发卡网对应商品没有 `status=0` 的可售卡密 |
| `503 claims_disabled` | 插件配置 `enable_claims=0` |
| 闲鱼侧提示“发卡网接口不可用” | 检查 `base_url`、站点是否允许插件路由、PHP 是否启用 openssl 扩展 |
| 卡密组显示 0 库存 | 在闲鱼侧点击「同步库存」或重新测试连接 |

## 7. 安全注意事项

- 必须使用 HTTPS。签名只保证鉴权与完整性，不隐藏明文（除非开启载荷加密）。
- 插件私钥只保存在发卡网服务器；闲鱼侧私钥加密落库。不要提交到 Git。
- 建议为发卡网插件配置 `allowed_commodities` 白名单，缩小提卡范围。
- 定期轮换密钥：闲鱼侧「重新生成密钥」后，把新客户端公钥更新到插件配置；插件服务端密钥可手动重新生成并同步服务端公钥。轮换前请确认没有未完成的 `claimed` 记录（轮换会改变幂等键作用域），旧记录可在插件后台审计接口手动释放/确认。
- 提卡记录保留 `bridge_claim` 表，便于对账；不要直接删除 `card` 行，否则幂等重试会返回 `claim_unavailable`。