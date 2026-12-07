"""ACG-Faka 发卡网对接客户端与外部卡密组配置。

协议与两端配置见 docs/acg-faka-integration.md。
所有明文/密文签名都基于原始请求体字节，响应签名基于原始响应体字节。
"""
from __future__ import annotations

import base64
import json
import logging
import os
import re
import secrets
import time
from dataclasses import dataclass
from typing import Any, Optional
from urllib.parse import urlparse

import httpx
from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import padding, rsa
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from sqlalchemy import text
from sqlalchemy.exc import OperationalError, ProgrammingError
from sqlalchemy.ext.asyncio import AsyncSession

from ..core.cookie_crypto import decrypt_cookie_if_needed, encrypt_cookie_for_storage

logger = logging.getLogger(__name__)

SCHEME = "acg-faka-bridge/v1"
ENCRYPT_ALG = "aes-256-gcm"
DEFAULT_TIMEOUT_MS = 15_000
MAX_RESPONSE_BYTES = 2 * 1024 * 1024


class AcgFakaError(Exception):
    """可直接展示给用户的发卡网对接异常。"""

    def __init__(self, message: str, code: int = 502, error_key: str = "acg_faka_error", detail: Any = None):
        super().__init__(message)
        self.message = message
        self.code = code
        self.error_key = error_key
        self.detail = detail


@dataclass
class AcgFakaSource:
    id: int
    tenant_id: int
    card_group_id: int
    name: str
    base_url: str
    commodity_id: int
    race: Optional[str]
    sku: dict[str, str]
    key_id: str
    client_private_key: str
    client_public_key: str
    server_public_key: Optional[str]
    encrypt_payload: bool
    timeout_ms: int
    status: int
    last_check_time: Optional[str] = None
    last_check_result: Optional[str] = None
    last_stock: Optional[int] = None


# ───────────────────────────── PEM / 密钥 ─────────────────────────────


def normalize_pem(pem: str) -> str:
    """规范化 PEM，并兼容后台表单把 '+' 变成空格的情况。"""
    value = (pem or "").strip()
    if not value:
        return ""
    value = value.replace("\\r\\n", "\n").replace("\\n", "\n").replace("\\r", "\n")
    match = re.search(r"-----BEGIN ([A-Z0-9 ]+)-----(.*?)-----END \1-----", value, re.S)
    if not match:
        return value
    label = match.group(1).strip()
    body = re.sub(r"[\r\n]", "", match.group(2))
    body = body.replace(" ", "+")
    body = re.sub(r"[^A-Za-z0-9+/=]", "", body)
    if not body:
        return ""
    wrapped = "\n".join(body[i:i + 64] for i in range(0, len(body), 64))
    return f"-----BEGIN {label}-----\n{wrapped}\n-----END {label}-----\n"


def generate_keypair() -> tuple[str, str]:
    private_key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
    private_pem = private_key.private_bytes(
        encoding=serialization.Encoding.PEM,
        format=serialization.PrivateFormat.PKCS8,
        encryption_algorithm=serialization.NoEncryption(),
    ).decode("utf-8")
    public_pem = private_key.public_key().public_bytes(
        encoding=serialization.Encoding.PEM,
        format=serialization.PublicFormat.SubjectPublicKeyInfo,
    ).decode("utf-8")
    return normalize_pem(private_pem), normalize_pem(public_pem)


def _load_private_key(pem: str):
    value = normalize_pem(pem)
    if not value:
        raise AcgFakaError("客户端私钥为空，请重新生成密钥", 500, "client_key_missing")
    try:
        return serialization.load_pem_private_key(value.encode("utf-8"), password=None)
    except Exception as exc:
        raise AcgFakaError("客户端私钥格式无效，请重新生成密钥", 500, "client_key_invalid") from exc


def _load_public_key(pem: str):
    value = normalize_pem(pem)
    if not value:
        raise AcgFakaError("服务端公钥为空", 409, "server_key_missing")
    try:
        return serialization.load_pem_public_key(value.encode("utf-8"))
    except Exception as exc:
        raise AcgFakaError("服务端公钥格式无效", 409, "server_key_invalid") from exc


def _b64e(data: bytes) -> str:
    return base64.b64encode(data).decode("ascii")


def _b64d(data: str) -> bytes:
    try:
        return base64.b64decode(data, validate=True)
    except Exception as exc:
        raise AcgFakaError("Base64 数据无效", 502, "invalid_base64") from exc


def _request_signing_text(action: str, timestamp: str, nonce: str, body: bytes) -> str:
    import hashlib

    return f"{SCHEME}\n{action.lower()}\n{timestamp}\n{nonce}\n{hashlib.sha256(body).hexdigest()}"


def _encrypt_request(plain: bytes, server_public_key) -> tuple[bytes, bytes]:
    aes_key = os.urandom(32)
    iv = os.urandom(12)
    encrypted = AESGCM(aes_key).encrypt(iv, plain, None)
    data, tag = encrypted[:-16], encrypted[-16:]
    wrapped = server_public_key.encrypt(
        aes_key,
        padding.OAEP(mgf=padding.MGF1(hashes.SHA1()), algorithm=hashes.SHA1(), label=None),
    )
    envelope = {
        "v": 1,
        "alg": "RSA-OAEP-SHA1+A256GCM",
        "key": _b64e(wrapped),
        "iv": _b64e(iv),
        "data": _b64e(data),
        "tag": _b64e(tag),
    }
    return json.dumps(envelope, ensure_ascii=False, separators=(",", ":")).encode("utf-8"), aes_key


def _decrypt_response(raw: bytes, aes_key: bytes) -> bytes:
    try:
        envelope = json.loads(raw.decode("utf-8"))
        iv = _b64d(str(envelope["iv"]))
        data = _b64d(str(envelope["data"]))
        tag = _b64d(str(envelope["tag"]))
        return AESGCM(aes_key).decrypt(iv, data + tag, None)
    except AcgFakaError:
        raise
    except Exception as exc:
        raise AcgFakaError("发卡网响应解密失败", 502, "response_decrypt_failed") from exc


# ───────────────────────────── 客户端 ─────────────────────────────


class AcgFakaClient:
    def __init__(self, source: AcgFakaSource):
        self.source = source
        try:
            private_pem = decrypt_cookie_if_needed(source.client_private_key or "") or ""
        except Exception as exc:
            raise AcgFakaError(
                "客户端私钥解密失败，请检查 COOKIE_CRYPTO_SECRET 是否与保存时一致，或重新生成密钥",
                500,
                "client_key_decrypt_failed",
            ) from exc
        self.private_key = _load_private_key(private_pem)
        self.server_public_key = _load_public_key(source.server_public_key) if source.server_public_key else None

    @property
    def url_base(self) -> str:
        return source_base_url(self.source.base_url) + "/plugin/AcgFakaBridge/Api/"

    async def call(
        self,
        action: str,
        payload: dict[str, Any],
        *,
        allow_plain: bool = False,
        verify_response: bool = True,
    ) -> dict[str, Any]:
        action = action.lower()
        plain = json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
        aes_key: Optional[bytes] = None
        encrypted = bool(self.source.encrypt_payload) and not allow_plain
        if encrypted:
            if self.server_public_key is None:
                raise AcgFakaError(
                    "已开启载荷加密，但尚未配置服务端公钥；请先关闭加密完成一次测试连接",
                    409,
                    "server_key_missing",
                )
            body, aes_key = _encrypt_request(plain, self.server_public_key)
        else:
            body = plain

        timestamp = str(int(time.time()))
        nonce = secrets.token_hex(16)
        signing_text = _request_signing_text(action, timestamp, nonce, body)
        signature = self.private_key.sign(signing_text.encode("utf-8"), padding.PKCS1v15(), hashes.SHA256())
        headers = {
            "Content-Type": "application/json",
            "X-AcgFaka-Timestamp": timestamp,
            "X-AcgFaka-Nonce": nonce,
            "X-AcgFaka-Signature": _b64e(signature),
            "Accept": "application/json",
            "User-Agent": "xianyu-pilot-pro/acg-faka-bridge",
        }
        if self.source.key_id:
            headers["X-AcgFaka-Key-Id"] = self.source.key_id
        if encrypted:
            headers["X-AcgFaka-Encrypted"] = ENCRYPT_ALG

        timeout = max(1.0, min(60.0, (self.source.timeout_ms or DEFAULT_TIMEOUT_MS) / 1000.0))
        try:
            async with httpx.AsyncClient(timeout=timeout, follow_redirects=False, trust_env=False) as client:
                response = await client.post(self.url_base + action, content=body, headers=headers)
        except httpx.TimeoutException as exc:
            raise AcgFakaError("发卡网接口超时，请稍后重试", 504, "timeout") from exc
        except httpx.ConnectError as exc:
            raise AcgFakaError("无法连接发卡网，请检查站点地址与网络", 503, "connect_failed") from exc
        except httpx.HTTPError as exc:
            raise AcgFakaError("发卡网接口请求失败，请稍后重试", 503, "http_failed") from exc

        if response.status_code >= 400:
            raise AcgFakaError(
                f"发卡网接口返回 HTTP {response.status_code}，请检查伪静态/插件路由",
                502,
                "http_status_error",
            )
        if 300 <= response.status_code < 400:
            raise AcgFakaError(
                "发卡网接口发生重定向，请检查站点地址/HTTPS/伪静态配置",
                502,
                "http_redirect",
            )
        if len(response.content) > MAX_RESPONSE_BYTES:
            raise AcgFakaError("发卡网响应过大，已拒绝处理", 502, "response_too_large")

        raw = response.content
        # 先验签（原始响应字节），再解密
        if verify_response and self.server_public_key is not None:
            signature_header = response.headers.get("x-acgfaka-signature", "")
            if not signature_header:
                raise AcgFakaError("发卡网响应缺少签名，请检查插件是否正常生成服务端密钥", 502, "response_signature_missing")
            verify_text = _request_signing_text(action, timestamp, nonce, raw)
            try:
                self.server_public_key.verify(
                    _b64d(signature_header),
                    verify_text.encode("utf-8"),
                    padding.PKCS1v15(),
                    hashes.SHA256(),
                )
            except (InvalidSignature, ValueError) as exc:
                raise AcgFakaError("发卡网响应签名校验失败，请核对服务端公钥", 401, "response_signature_invalid") from exc

        response_is_encrypted = response.headers.get("x-acgfaka-encrypted", "").lower() == ENCRYPT_ALG
        if response_is_encrypted:
            if aes_key is None:
                raise AcgFakaError("发卡网返回了加密响应，但请求未协商加密", 502, "unexpected_encryption")
            raw = _decrypt_response(raw, aes_key)

        try:
            parsed = json.loads(raw.decode("utf-8"))
        except Exception as exc:
            preview = raw[:64].lstrip()
            if preview.startswith(b"<"):
                raise AcgFakaError(
                    "发卡网返回了 HTML 页面，请检查插件是否启用、插件路由与伪静态配置",
                    502,
                    "invalid_json_html",
                ) from exc
            raise AcgFakaError("发卡网响应不是合法 JSON", 502, "invalid_json") from exc
        if not isinstance(parsed, dict):
            raise AcgFakaError("发卡网响应格式异常", 502, "invalid_response")
        code = int(parsed.get("code") or 0)
        if code != 200:
            data = parsed.get("data")
            raise AcgFakaError(
                str(parsed.get("msg") or "发卡网接口返回失败"),
                code or 502,
                str((data or {}).get("error") if isinstance(data, dict) else "acg_faka_error"),
                data,
            )
        data = parsed.get("data")
        return data if isinstance(data, dict) else {}

    async def ping(self, *, allow_plain: bool = False, verify_response: bool = True) -> dict[str, Any]:
        return await self.call("ping", {}, allow_plain=allow_plain, verify_response=verify_response)

    async def stock(self, *, allow_plain: bool = False) -> dict[str, Any]:
        return await self.call(
            "stock",
            {
                "commodity_id": int(self.source.commodity_id),
                "race": self.source.race or "",
                "sku": self.source.sku or {},
            },
            allow_plain=allow_plain,
        )

    async def claim(
        self,
        *,
        client_order_id: str,
        quantity: int,
        order_ref: str = "",
        attribution: str = "xianyu-pilot-pro",
    ) -> dict[str, Any]:
        return await self.call(
            "claim",
            {
                "commodity_id": int(self.source.commodity_id),
                "quantity": int(quantity),
                "client_order_id": client_order_id,
                "race": self.source.race or "",
                "sku": self.source.sku or {},
                "order_ref": order_ref,
                "attribution": attribution,
            },
        )

    async def release(self, *, claim_id: int = 0, client_order_id: str = "") -> dict[str, Any]:
        payload: dict[str, Any] = {}
        if claim_id > 0:
            payload["claim_id"] = int(claim_id)
        if client_order_id:
            payload["client_order_id"] = client_order_id
        return await self.call("release", payload)

    async def finalize(self, *, claim_id: int = 0, client_order_id: str = "") -> dict[str, Any]:
        payload: dict[str, Any] = {}
        if claim_id > 0:
            payload["claim_id"] = int(claim_id)
        if client_order_id:
            payload["client_order_id"] = client_order_id
        return await self.call("finalize", payload)

    async def commodities(self) -> dict[str, Any]:
        return await self.call("commodities", {})


def source_base_url(value: str) -> str:
    raw = (value or "").strip().rstrip("/")
    parsed = urlparse(raw)
    if parsed.scheme not in ("http", "https") or not parsed.netloc:
        raise AcgFakaError("站点地址必须是 http(s):// 开头的完整 URL", 400, "base_url_invalid")
    if parsed.username or parsed.password:
        raise AcgFakaError("站点地址不能包含用户名/密码", 400, "base_url_invalid")
    if parsed.query or parsed.fragment:
        raise AcgFakaError("站点地址不能包含查询参数或锚点", 400, "base_url_invalid")
    return raw


# ───────────────────────────── 数据读取 ─────────────────────────────


def _row_to_source(row: dict[str, Any]) -> AcgFakaSource:
    sku_raw = row.get("sku_json")
    if isinstance(sku_raw, str):
        try:
            sku_raw = json.loads(sku_raw)
        except Exception:
            sku_raw = {}
    sku = {str(k): str(v) for k, v in (sku_raw or {}).items()} if isinstance(sku_raw, dict) else {}
    # 私钥保持密文，由 AcgFakaClient 在真正请求时解密，避免读取配置阶段就抛错
    private_key = str(row.get("client_private_key") or "")
    return AcgFakaSource(
        id=int(row.get("id") or 0),
        tenant_id=int(row.get("tenant_id") or 0),
        card_group_id=int(row.get("card_group_id") or 0),
        name=str(row.get("name") or ""),
        base_url=str(row.get("base_url") or ""),
        commodity_id=int(row.get("commodity_id") or 0),
        race=(str(row.get("race")) if row.get("race") else None),
        sku=sku,
        key_id=str(row.get("key_id") or ""),
        client_private_key=private_key,
        client_public_key=str(row.get("client_public_key") or ""),
        server_public_key=(str(row.get("server_public_key")) if row.get("server_public_key") else None),
        encrypt_payload=bool(row.get("encrypt_payload")),
        timeout_ms=int(row.get("timeout_ms") or DEFAULT_TIMEOUT_MS),
        status=int(row.get("status") or 0),
        last_check_time=str(row.get("last_check_time")) if row.get("last_check_time") else None,
        last_check_result=(str(row.get("last_check_result")) if row.get("last_check_result") else None),
        last_stock=(int(row.get("last_stock")) if row.get("last_stock") is not None else None),
    )


async def _fetch_source_row(
    db: AsyncSession,
    tenant_id: int,
    card_group_id: int,
    *,
    include_deleted: bool = False,
) -> Optional[dict[str, Any]]:
    try:
        deleted_clause = "" if include_deleted else " AND deleted = 0"
        row = (await db.execute(
            text(f"""
                SELECT * FROM acg_faka_source
                WHERE tenant_id = :tenant_id AND card_group_id = :card_group_id{deleted_clause}
                LIMIT 1
            """),
            {"tenant_id": tenant_id, "card_group_id": card_group_id},
        )).mappings().first()
    except (ProgrammingError, OperationalError):
        # 迁移尚未执行时按“未绑定外部货源”处理，自动发货继续走本地卡密逻辑
        return None
    return dict(row) if row else None


async def load_source(db: AsyncSession, tenant_id: int, card_group_id: int, *, require_enabled: bool = True) -> Optional[AcgFakaSource]:
    try:
        group_id = int(card_group_id)
    except (TypeError, ValueError):
        return None
    if group_id <= 0:
        return None
    row = await _fetch_source_row(db, tenant_id, group_id)
    if not row:
        return None
    source = _row_to_source(row)
    if require_enabled and source.status != 1:
        return None
    return source


def source_to_public_dict(source: AcgFakaSource) -> dict[str, Any]:
    return {
        "id": source.id,
        "cardGroupId": source.card_group_id,
        "name": source.name,
        "baseUrl": source.base_url,
        "commodityId": source.commodity_id,
        "race": source.race or "",
        "sku": source.sku,
        "keyId": source.key_id,
        "clientPublicKey": normalize_pem(source.client_public_key),
        "serverPublicKey": normalize_pem(source.server_public_key) if source.server_public_key else "",
        "encryptPayload": source.encrypt_payload,
        "timeoutMs": source.timeout_ms,
        "status": source.status,
        "lastCheckTime": source.last_check_time,
        "lastCheckResult": source.last_check_result,
        "lastStock": source.last_stock,
    }


async def get_source_public(db: AsyncSession, tenant_id: int, card_group_id: int) -> Optional[dict[str, Any]]:
    row = await _fetch_source_row(db, tenant_id, card_group_id)
    return source_to_public_dict(_row_to_source(row)) if row else None


# ───────────────────────────── 配置写入 ─────────────────────────────


def _validate_sku(value: Any) -> dict[str, str]:
    if value in (None, "", {}):
        return {}
    if not isinstance(value, dict):
        raise AcgFakaError("SKU 必须是对象", 400, "sku_invalid")
    result: dict[str, str] = {}
    for key, item in value.items():
        key = str(key)
        # 与 ACG-Faka Sku::isValidKey 保持一致：允许中文等字符，但禁止 JSON 路径注入字符
        if (not key or len(key) > 64 or "->" in key
                or re.search(r"[\x00-\x1F\x7F\"'`\\\[\]]", key)):
            raise AcgFakaError("SKU 键名非法", 400, "sku_invalid")
        if isinstance(item, (dict, list)):
            raise AcgFakaError("SKU 值必须是标量", 400, "sku_invalid")
        result[key] = str(item)
    return result


async def save_source(
    db: AsyncSession,
    tenant_id: int,
    user_id: int,
    card_group_id: int,
    payload: dict[str, Any],
) -> dict[str, Any]:
    group = (await db.execute(
        text("""
            SELECT id, group_name FROM card_group
            WHERE id = :group_id AND tenant_id = :tenant_id AND deleted = 0
            LIMIT 1
        """),
        {"group_id": card_group_id, "tenant_id": tenant_id},
    )).mappings().first()
    if not group:
        raise AcgFakaError("卡密组不存在或无权操作", 404, "group_not_found")

    base_url = source_base_url(str(payload.get("baseUrl") or payload.get("base_url") or ""))
    commodity_id = int(payload.get("commodityId") or payload.get("commodity_id") or 0)
    if commodity_id <= 0:
        raise AcgFakaError("商品 ID 必须大于 0", 400, "commodity_invalid")
    name = str(payload.get("name") or "").strip()[:200] or f"发卡网货源 - {group['group_name']}"
    race = str(payload.get("race") or "").strip()
    if len(race) > 32:
        raise AcgFakaError("种类长度不能超过 32", 400, "race_invalid")
    sku = _validate_sku(payload.get("sku"))
    key_id = str(payload.get("keyId") or payload.get("key_id") or "").strip()[:100]
    encrypt_payload = 1 if payload.get("encryptPayload") in (True, 1, "1", "true", "True") else 0
    try:
        timeout_ms = int(payload.get("timeoutMs") or payload.get("timeout_ms") or DEFAULT_TIMEOUT_MS)
    except (TypeError, ValueError):
        timeout_ms = DEFAULT_TIMEOUT_MS
    timeout_ms = max(1000, min(60000, timeout_ms))
    status = 1 if payload.get("status") in (None, True, 1, "1", "true", "True") else 0
    rotate_key = bool(payload.get("rotateKey") or payload.get("rotate_key"))

    existing = await _fetch_source_row(db, tenant_id, card_group_id, include_deleted=True)
    server_public_key = str(payload.get("serverPublicKey") or payload.get("server_public_key") or "").strip()
    if server_public_key:
        normalize_pem(server_public_key)
        try:
            serialization.load_pem_public_key(normalize_pem(server_public_key).encode("utf-8"))
        except Exception as exc:
            raise AcgFakaError("服务端公钥格式无效", 400, "server_key_invalid") from exc

    if existing:
        decrypted_private = ""
        if not rotate_key:
            # 加密密钥轮换/公私钥不匹配时自动重新生成，避免货源永久不可用
            try:
                decrypted_private = decrypt_cookie_if_needed(str(existing.get("client_private_key") or "") or "") or ""
                key = serialization.load_pem_private_key(normalize_pem(decrypted_private).encode("utf-8"), password=None)
                derived_public = normalize_pem(key.public_key().public_bytes(
                    encoding=serialization.Encoding.PEM,
                    format=serialization.PublicFormat.SubjectPublicKeyInfo,
                ).decode("utf-8"))
                if derived_public != normalize_pem(str(existing.get("client_public_key") or "")):
                    rotate_key = True
            except Exception:
                rotate_key = True
        if rotate_key or not existing.get("client_private_key") or not existing.get("client_public_key"):
            if existing and rotate_key:
                logger.warning("发卡网客户端密钥不可用或需轮换，已重新生成 tenantId=%s groupId=%s", tenant_id, card_group_id)
            private_pem, public_pem = generate_keypair()
            encrypted_private = encrypt_cookie_for_storage(private_pem)
        else:
            # 兼容历史明文私钥：保存时统一重新加密落库，并把公钥规范化为派生值
            encrypted_private = encrypt_cookie_for_storage(decrypted_private) or str(existing.get("client_private_key") or "")
            public_pem = derived_public
        await db.execute(
            text("""
                UPDATE acg_faka_source SET
                    user_id = :user_id,
                    name = :name,
                    base_url = :base_url,
                    commodity_id = :commodity_id,
                    race = :race,
                    sku_json = :sku_json,
                    key_id = :key_id,
                    client_private_key = :client_private_key,
                    client_public_key = :client_public_key,
                    server_public_key = :server_public_key,
                    encrypt_payload = :encrypt_payload,
                    timeout_ms = :timeout_ms,
                    status = :status,
                    deleted = 0,
                    updated_time = NOW()
                WHERE tenant_id = :tenant_id AND card_group_id = :card_group_id
            """),
            {
                "user_id": user_id,
                "name": name,
                "base_url": base_url,
                "commodity_id": commodity_id,
                "race": race or None,
                "sku_json": json.dumps(sku, ensure_ascii=False) if sku else None,
                "key_id": key_id,
                "client_private_key": encrypted_private,
                "client_public_key": public_pem,
                "server_public_key": normalize_pem(server_public_key) if server_public_key else (existing.get("server_public_key") or None),
                "encrypt_payload": encrypt_payload,
                "timeout_ms": timeout_ms,
                "status": status,
                "tenant_id": tenant_id,
                "card_group_id": card_group_id,
            },
        )
    else:
        private_pem, public_pem = generate_keypair()
        encrypted_private = encrypt_cookie_for_storage(private_pem)
        await db.execute(
            text("""
                INSERT INTO acg_faka_source(
                    tenant_id, user_id, card_group_id, name, base_url, commodity_id, race, sku_json,
                    key_id, client_private_key, client_public_key, server_public_key,
                    encrypt_payload, timeout_ms, status, deleted, created_time, updated_time
                ) VALUES(
                    :tenant_id, :user_id, :card_group_id, :name, :base_url, :commodity_id, :race, :sku_json,
                    :key_id, :client_private_key, :client_public_key, :server_public_key,
                    :encrypt_payload, :timeout_ms, :status, 0, NOW(), NOW()
                )
            """),
            {
                "tenant_id": tenant_id,
                "user_id": user_id,
                "card_group_id": card_group_id,
                "name": name,
                "base_url": base_url,
                "commodity_id": commodity_id,
                "race": race or None,
                "sku_json": json.dumps(sku, ensure_ascii=False) if sku else None,
                "key_id": key_id,
                "client_private_key": encrypted_private,
                "client_public_key": public_pem,
                "server_public_key": normalize_pem(server_public_key) if server_public_key else None,
                "encrypt_payload": encrypt_payload,
                "timeout_ms": timeout_ms,
                "status": status,
            },
        )
    await db.commit()
    saved = await get_source_public(db, tenant_id, card_group_id)
    return {"source": saved, "clientPublicKey": saved.get("clientPublicKey") if saved else ""}


async def delete_source(db: AsyncSession, tenant_id: int, card_group_id: int) -> None:
    result = await db.execute(
        text("""
            UPDATE acg_faka_source SET deleted = 1, updated_time = NOW()
            WHERE tenant_id = :tenant_id AND card_group_id = :card_group_id AND deleted = 0
        """),
        {"tenant_id": tenant_id, "card_group_id": card_group_id},
    )
    if not result.rowcount:
        raise AcgFakaError("该卡密组未绑定发卡网货源", 404, "source_not_found")
    # 解绑后恢复为本地卡密的真实计数，避免页面继续显示远程库存
    try:
        await db.execute(
            text("""
                UPDATE card_group g SET
                    total_count = (SELECT COUNT(*) FROM card_item i WHERE i.group_id = g.id AND i.tenant_id = g.tenant_id AND i.deleted = 0),
                    used_count = (SELECT COUNT(*) FROM card_item i WHERE i.group_id = g.id AND i.tenant_id = g.tenant_id AND i.deleted = 0 AND i.status = 2),
                    remain_count = (SELECT COUNT(*) FROM card_item i WHERE i.group_id = g.id AND i.tenant_id = g.tenant_id AND i.deleted = 0 AND i.status = 0),
                    available_count = (SELECT COUNT(*) FROM card_item i WHERE i.group_id = g.id AND i.tenant_id = g.tenant_id AND i.deleted = 0 AND i.status = 0),
                    updated_time = NOW()
                WHERE g.id = :group_id AND g.tenant_id = :tenant_id
            """),
            {"group_id": card_group_id, "tenant_id": tenant_id},
        )
    except Exception as exc:
        logger.warning("解绑后恢复本地卡密计数失败 tenantId=%s groupId=%s errorType=%s",
                       tenant_id, card_group_id, type(exc).__name__)
    await db.commit()


async def update_group_counts(
    db: AsyncSession,
    tenant_id: int,
    card_group_id: int,
    stock_after: Optional[int],
    used_delta: int = 0,
) -> None:
    if stock_after is None:
        stock_after = 0
    try:
        await db.execute(
            text("""
                UPDATE card_group SET
                    used_count = GREATEST(COALESCE(used_count, 0) + :used_delta, 0),
                    remain_count = :stock_after,
                    available_count = :stock_after,
                    total_count = :stock_after + GREATEST(COALESCE(used_count, 0) + :used_delta, 0),
                    updated_time = NOW()
                WHERE id = :group_id AND tenant_id = :tenant_id AND deleted = 0
            """),
            {
                "used_delta": int(used_delta),
                "stock_after": int(stock_after),
                "group_id": card_group_id,
                "tenant_id": tenant_id,
            },
        )
    except Exception as exc:
        logger.warning("同步外部卡密组库存失败 tenantId=%s groupId=%s errorType=%s", tenant_id, card_group_id, type(exc).__name__)
        try:
            await db.rollback()
        except Exception:
            pass


async def _set_check_result(
    db: AsyncSession,
    tenant_id: int,
    card_group_id: int,
    result: str,
    stock: Optional[int] = None,
    server_public_key: Optional[str] = None,
) -> None:
    try:
        await db.execute(
            text("""
                UPDATE acg_faka_source SET
                    last_check_time = NOW(),
                    last_check_result = :result,
                    last_stock = :stock,
                    server_public_key = COALESCE(:server_public_key, server_public_key),
                    updated_time = NOW()
                WHERE tenant_id = :tenant_id AND card_group_id = :card_group_id AND deleted = 0
            """),
            {
                "result": result[:500],
                "stock": stock,
                "server_public_key": normalize_pem(server_public_key) if server_public_key else None,
                "tenant_id": tenant_id,
                "card_group_id": card_group_id,
            },
        )
    except Exception as exc:
        logger.warning("写入发卡网检查结果失败 tenantId=%s groupId=%s errorType=%s", tenant_id, card_group_id, type(exc).__name__)
        try:
            await db.rollback()
        except Exception:
            pass


async def test_source(db: AsyncSession, tenant_id: int, card_group_id: int) -> dict[str, Any]:
    source = await load_source(db, tenant_id, card_group_id, require_enabled=False)
    if not source:
        raise AcgFakaError("该卡密组未绑定发卡网货源", 404, "source_not_found")
    started = time.monotonic()
    try:
        client = AcgFakaClient(source)
        # 未配置服务端公钥时先用明文 ping 完成 TOFU（插件未强制加密的前提下）
        try:
            ping_data = await client.ping(allow_plain=not bool(source.server_public_key))
        except AcgFakaError as ping_exc:
            if ping_exc.error_key in ("response_signature_invalid", "response_signature_missing") and source.server_public_key:
                # 发卡网轮换了服务端密钥：用未验签的明文 ping 重新获取公钥
                ping_data = await client.ping(allow_plain=True, verify_response=False)
            else:
                raise
        server_public_key = str(ping_data.get("serverPublicKey") or "").strip()
        normalized_server_key = normalize_pem(server_public_key) if server_public_key else ""
        if normalized_server_key and normalize_pem(source.server_public_key or "") != normalized_server_key:
            source.server_public_key = normalized_server_key
            client = AcgFakaClient(source)
        stock_data = await client.stock()
    except AcgFakaError as exc:
        await _set_check_result(db, tenant_id, card_group_id, f"{exc.error_key}: {exc.message}")
        await db.commit()
        raise
    latency_ms = int((time.monotonic() - started) * 1000)
    stock = int(stock_data.get("stock") or 0)
    await _set_check_result(db, tenant_id, card_group_id, "ok", stock, server_public_key or None)
    await update_group_counts(db, tenant_id, card_group_id, stock, 0)
    await db.commit()
    return {
        "ok": True,
        "latencyMs": latency_ms,
        "pluginVersion": str(ping_data.get("pluginVersion") or ""),
        "serverPublicKey": normalize_pem(str(ping_data.get("serverPublicKey") or "")),
        "requireEncryption": bool(ping_data.get("requireEncryption")),
        "enableClaims": bool(ping_data.get("enableClaims")),
        "stock": stock,
        "commodityId": source.commodity_id,
    }


async def sync_stock(db: AsyncSession, tenant_id: int, card_group_id: int) -> dict[str, Any]:
    source = await load_source(db, tenant_id, card_group_id, require_enabled=False)
    if not source:
        raise AcgFakaError("该卡密组未绑定发卡网货源", 404, "source_not_found")
    try:
        stock_data = await AcgFakaClient(source).stock()
    except AcgFakaError as exc:
        await _set_check_result(db, tenant_id, card_group_id, f"{exc.error_key}: {exc.message}")
        await db.commit()
        raise
    stock = int(stock_data.get("stock") or 0)
    await _set_check_result(db, tenant_id, card_group_id, "ok", stock)
    await update_group_counts(db, tenant_id, card_group_id, stock, 0)
    await db.commit()
    return {"stock": stock, "total": int(stock_data.get("total") or 0), "used": int(stock_data.get("used") or 0)}


async def list_commodities(db: AsyncSession, tenant_id: int, card_group_id: int) -> dict[str, Any]:
    source = await load_source(db, tenant_id, card_group_id, require_enabled=False)
    if not source:
        raise AcgFakaError("该卡密组未绑定发卡网货源", 404, "source_not_found")
    return await AcgFakaClient(source).commodities()


# ───────────────────────────── 发货链路 ─────────────────────────────


def build_delivery_client_order_id(tenant_id: int, account_id: int, order_id: str, s_id: str, goods_id: str, group_id: int) -> str:
    """生成稳定、短的幂等键，同一订单重试时命中同一批卡。"""
    import hashlib

    raw = f"{tenant_id}|{account_id}|{order_id or ''}|{s_id or ''}|{goods_id or ''}|{group_id or 0}"
    return "xy-ws-" + hashlib.sha256(raw.encode("utf-8")).hexdigest()[:48]


def _client_key_fingerprint(source: AcgFakaSource) -> str:
    import hashlib

    normalized = normalize_pem(source.client_public_key or "")
    return hashlib.sha256(normalized.encode("utf-8")).hexdigest()[:12]


def scoped_client_order_id(source: AcgFakaSource, client_order_id: str) -> str:
    """把客户端公钥指纹并入幂等键，避免同一个发卡网站对接多个闲鱼实例时 ID 撞车。"""
    raw = str(client_order_id or "")
    return f"{_client_key_fingerprint(source)}-{raw}"[:128]


async def claim_for_delivery(
    db: AsyncSession,
    tenant_id: int,
    card_group_id: int,
    client_order_id: str,
    quantity: int,
    order_ref: str = "",
) -> dict[str, Any]:
    source = await load_source(db, tenant_id, card_group_id, require_enabled=False)
    if not source:
        raise AcgFakaError("该卡密组未绑定可用的发卡网货源", 404, "source_not_found")
    if source.status != 1:
        raise AcgFakaError("该卡密组绑定的发卡网货源已停用", 503, "source_disabled")
    quantity = max(1, int(quantity))
    scoped_order_id = scoped_client_order_id(source, client_order_id)
    data = await AcgFakaClient(source).claim(
        client_order_id=scoped_order_id,
        quantity=quantity,
        order_ref=order_ref,
    )
    cards = data.get("cards") or []
    if len(cards) < quantity:
        # 插件正常不会部分发卡；出现异常时主动归还，避免卡密被锁死
        try:
            await AcgFakaClient(source).release(client_order_id=scoped_order_id)
        except Exception as release_exc:
            logger.warning("发卡网部分发卡后释放失败 tenantId=%s groupId=%s errorType=%s",
                           tenant_id, card_group_id, type(release_exc).__name__)
        raise AcgFakaError("发卡网返回的卡密数量不足", 502, "cards_incomplete", data)
    if not data.get("reused"):
        # 重试命中同一批卡时不重复累加已用数量；库存以首次提卡后的值为准
        await update_group_counts(db, tenant_id, card_group_id, int(data.get("stockAfter") or 0), len(cards))
    await db.commit()
    return data


async def finalize_for_delivery(
    db: AsyncSession,
    tenant_id: int,
    card_group_id: int,
    *,
    claim_id: int = 0,
    client_order_id: str = "",
) -> None:
    source = await load_source(db, tenant_id, card_group_id, require_enabled=False)
    if not source:
        return
    if client_order_id:
        client_order_id = scoped_client_order_id(source, client_order_id)
    try:
        await AcgFakaClient(source).finalize(claim_id=claim_id, client_order_id=client_order_id)
    except Exception as exc:
        # 卡密已经发给买家时，finalize 失败只记录，不能回滚
        logger.warning("发卡网 finalize 失败 tenantId=%s groupId=%s claimId=%s errorType=%s",
                       tenant_id, card_group_id, claim_id, type(exc).__name__)


async def release_for_delivery(
    db: AsyncSession,
    tenant_id: int,
    card_group_id: int,
    *,
    claim_id: int = 0,
    client_order_id: str = "",
) -> None:
    source = await load_source(db, tenant_id, card_group_id, require_enabled=False)
    if not source:
        return
    if client_order_id:
        client_order_id = scoped_client_order_id(source, client_order_id)
    try:
        data = await AcgFakaClient(source).release(claim_id=claim_id, client_order_id=client_order_id)
        await update_group_counts(
            db,
            tenant_id,
            card_group_id,
            int(data.get("stockAfter") or 0),
            -int(data.get("released") or 0),
        )
        await db.commit()
    except Exception as exc:
        logger.warning("发卡网 release 失败 tenantId=%s groupId=%s claimId=%s errorType=%s",
                       tenant_id, card_group_id, claim_id, type(exc).__name__)