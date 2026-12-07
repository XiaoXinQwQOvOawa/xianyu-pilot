# ACG-Faka 发卡网对接插件

为闲鱼助手（xianyu-pilot-pro）自动发货提供提卡接口。接口使用 RSA-SHA256 非对称签名鉴权，可选 RSA-OAEP + AES-256-GCM 载荷加密，提卡幂等、发送失败可释放、发送成功可确认。

## 一、安装

1. 把 `AcgFakaBridge` 整个目录放进 ACG-Faka 的 `app/Plugin/`。
2. 后台「通用插件」→ 找到「ACG-Faka 发卡网对接」→ 配置。
3. 首次启用会自动创建 `bridge_claim` 表并生成服务端 RSA-2048 密钥对。
4. 把配置页里的**服务端公钥**复制到闲鱼侧货源的「服务端公钥」字段。
5. 在闲鱼侧卡密仓库保存货源后，复制显示的**客户端公钥**，粘贴到本插件配置页的「客户端公钥」，保存并启用。
   一个发卡网站对接多个闲鱼租户/货源时，可把多个客户端 PEM 依次粘贴到同一个输入框（每行一个），插件会逐个尝试验签。

接口基地址：

```text
https://你的站点/plugin/AcgFakaBridge/Api/
```

## 二、接口

| action | 用途 |
| --- | --- |
| `ping` | 连通性与服务端公钥 |
| `stock` | 查询商品可售库存 |
| `claim` | 幂等提卡 |
| `release` | 发送失败时归还卡密 |
| `finalize` | 发送成功后确认消耗 |
| `commodities` | 商品列表（含库存） |

全部为 `POST` JSON。请求头：

```text
X-AcgFaka-Timestamp: 1765000000
X-AcgFaka-Nonce: 9f1c2d...（16~64 位随机串）
X-AcgFaka-Signature: Base64(RSA-SHA256 签名)
X-AcgFaka-Key-Id: xianyu-pilot（可选，填写了插件 key_id 才需要）
X-AcgFaka-Encrypted: aes-256-gcm（可选）
```

签名串（5 行，`\n` 分隔）：

```text
acg-faka-bridge/v1
claim
1765000000
9f1c2d...
sha256(原始请求体字节)
```

响应同样带 `X-AcgFaka-Signature`，签名串：

```text
acg-faka-bridge/v1
claim
请求 timestamp
请求 nonce
sha256(原始响应体字节)
```

业务响应统一为：

```json
{"code":200,"msg":"ok","data":{}}
```

HTTP 状态码固定 200，业务错误看 `code`（400/401/403/404/409/500/503）。

## 三、载荷加密（可选）

请求头 `X-AcgFaka-Encrypted: aes-256-gcm` 时，请求体为：

```json
{
  "v": 1,
  "alg": "RSA-OAEP-SHA1+A256GCM",
  "key": "Base64(RSA-OAEP 包裹的 32 字节 AES key)",
  "iv": "Base64(12 字节 IV)",
  "data": "Base64(密文)",
  "tag": "Base64(GCM tag)"
}
```

先对信封原始字节验签，再用服务端私钥 RSA-OAEP 解出 AES key，最后 AES-256-GCM 解密。响应使用同一 AES key、新 IV 加密，信封省略 `key` 字段。

插件配置 `require_encryption=1` 时，明文请求会被拒绝。

## 四、幂等与状态机

```text
（无记录） --claim--> claimed --finalize--> finalized
                         │
                         └--release--> released --claim(同一 client_order_id)--> claimed
```

- 同一个 `key_id + client_order_id` 只会有一行记录、最多一批卡。
- `claimed`/`finalized` 重复 `claim` 会返回同一批卡（`reused=true`），不会重复扣库存。
- `released` 后用同一 `client_order_id` 再 `claim` 会重新选卡，`attempts` 递增。
- `finalized` 后不能 `release`。
- `claim` 选卡使用 `SELECT ... FOR UPDATE`，不会把同一张卡发给两个订单。
- 只认领 `card.status=0` 且 `secret` 非空的卡；认领后置为 `status=1`、`order_id=0`、写入 `purchase_time`。

## 五、配置项

见 `Config/Submit.php`。重点：

- `client_public_key`：闲鱼侧公钥；
- `key_id`：多站点隔离用；
- `allowed_commodities`：商品白名单，强烈建议配置；
- `allowed_ips`：可选 IP 白名单（取 `REMOTE_ADDR`，有反代时请配置为反代出口 IP）；
- `require_encryption`：强制加密；
- `enable_claims`：提卡总开关；
- `max_quantity`：单次上限。

## 六、排障

- 查看插件日志：后台「通用插件」→ 日志。
- `signature_invalid`：公钥不匹配、PEM 不完整、签名串不一致。
- `timestamp_expired`：服务器与闲鱼主机时间不同步。
- `nonce_replayed`：客户端复用了 nonce。
- `key_id_mismatch`：闲鱼侧 Key ID 与插件不一致。
- `stock_insufficient`：商品没有可售卡密。
- `commodity_not_card_delivery`：该商品在发卡网不是“卡密发货”方式。
- `claim_unavailable`：幂等命中的卡已被后台删除/手工改动，需人工对账。

后台审计接口：

```text
GET  /plugin/AcgFakaBridge/Manage/claims?status=claimed&commodity_id=12&page=1&page_size=20
POST /plugin/AcgFakaBridge/Manage/release   claim_id=88
POST /plugin/AcgFakaBridge/Manage/finalize  claim_id=88
```

## 七、安全建议

- 必须使用 HTTPS；不开启载荷加密时，卡密内容在传输层之外是明文。
- `Config/Config.php` 中的服务端私钥不要泄露、不要提交到版本库。
- 建议配置商品白名单与 IP 白名单。
- 定期轮换客户端密钥：闲鱼侧重新生成后，及时更新本插件 `client_public_key`。轮换会使旧幂等键作用域变化，请先确认没有未完成的 `claimed` 记录；旧记录可在后台审计接口手动 `release` 或 `finalize`。
- 提卡记录 `bridge_claim` 是幂等与对账依据，不要随意清空。