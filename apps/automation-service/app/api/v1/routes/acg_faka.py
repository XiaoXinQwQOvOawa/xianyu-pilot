"""ACG-Faka 发卡网对接路由。

用户端（经 Java 网关）：
- /api/acg-faka/source/get|save|delete
- /api/acg-faka/test|stock|commodities

Java → Python 内部（仅内部令牌）：
- /api/acg-faka/internal/claim|release|finalize
"""
from __future__ import annotations

import logging
from typing import Any, Optional

from fastapi import APIRouter, Depends
from pydantic import Field
from sqlalchemy.ext.asyncio import AsyncSession

from ....core.camel import CamelModel
from ....core.database import get_db
from ....core.http_failures import safe_route_failure
from ....core.response import ResultObject
from ....services import acg_faka
from ....services.acg_faka import AcgFakaError
from ..deps import get_current_user, get_internal_service_identity

logger = logging.getLogger(__name__)

router = APIRouter(prefix="/acg-faka", tags=["acgFaka"])


def _fail(exc: AcgFakaError) -> ResultObject:
    return ResultObject.failed(exc.message, exc.code, {"error": exc.error_key, "detail": exc.detail})


class SourceGetRequest(CamelModel):
    group_id: int = Field(..., gt=0, description="本地卡密组ID")


class SourceSaveRequest(CamelModel):
    group_id: int = Field(..., gt=0)
    name: str = ""
    base_url: str = Field(..., min_length=1, max_length=500)
    commodity_id: int = Field(..., gt=0)
    race: str = ""
    sku: dict[str, Any] = Field(default_factory=dict)
    key_id: str = ""
    encrypt_payload: bool = False
    timeout_ms: int = 15000
    status: Optional[bool] = True
    rotate_key: bool = False
    server_public_key: str = ""


class SourceDeleteRequest(CamelModel):
    group_id: int = Field(..., gt=0)


class SourceActionRequest(CamelModel):
    group_id: int = Field(..., gt=0)


class InternalClaimRequest(CamelModel):
    group_id: int = Field(..., gt=0)
    client_order_id: str = Field(..., min_length=8, max_length=128)
    quantity: int = Field(default=1, ge=1, le=100)
    order_ref: str = ""
    order_id: Optional[int] = None
    record_id: Optional[int] = None


class InternalClaimActionRequest(CamelModel):
    group_id: int = Field(..., gt=0)
    claim_id: int = 0
    client_order_id: str = ""


@router.post("/source/get")
async def get_source(
    req: SourceGetRequest,
    db: AsyncSession = Depends(get_db),
    current_user: dict = Depends(get_current_user),
):
    try:
        tenant_id = int(current_user.get("tenant_id") or 0)
        if tenant_id <= 0:
            return ResultObject.failed("缺少租户上下文", 400)
        source = await acg_faka.get_source_public(db, tenant_id, req.group_id)
        return ResultObject.success({"source": source})
    except AcgFakaError as exc:
        return _fail(exc)
    except Exception as exc:
        return safe_route_failure(logger, exc, operation="get acg faka source", user_message="读取发卡网货源配置失败，请稍后重试")


@router.post("/source/save")
async def save_source(
    req: SourceSaveRequest,
    db: AsyncSession = Depends(get_db),
    current_user: dict = Depends(get_current_user),
):
    try:
        tenant_id = int(current_user.get("tenant_id") or 0)
        user_id = int(current_user.get("user_id") or 0)
        if tenant_id <= 0:
            return ResultObject.failed("缺少租户上下文", 400)
        payload = req.model_dump()
        data = await acg_faka.save_source(db, tenant_id, user_id, req.group_id, payload)
        return ResultObject.success(data, "保存成功，请把客户端公钥粘贴到发卡网插件配置")
    except AcgFakaError as exc:
        return _fail(exc)
    except Exception as exc:
        return safe_route_failure(logger, exc, operation="save acg faka source", user_message="保存发卡网货源配置失败，请稍后重试")


@router.post("/source/delete")
async def delete_source(
    req: SourceDeleteRequest,
    db: AsyncSession = Depends(get_db),
    current_user: dict = Depends(get_current_user),
):
    try:
        tenant_id = int(current_user.get("tenant_id") or 0)
        if tenant_id <= 0:
            return ResultObject.failed("缺少租户上下文", 400)
        await acg_faka.delete_source(db, tenant_id, req.group_id)
        return ResultObject.success(None, "已解除绑定")
    except AcgFakaError as exc:
        return _fail(exc)
    except Exception as exc:
        return safe_route_failure(logger, exc, operation="delete acg faka source", user_message="解除发卡网绑定失败，请稍后重试")


@router.post("/test")
async def test_source(
    req: SourceActionRequest,
    db: AsyncSession = Depends(get_db),
    current_user: dict = Depends(get_current_user),
):
    try:
        tenant_id = int(current_user.get("tenant_id") or 0)
        if tenant_id <= 0:
            return ResultObject.failed("缺少租户上下文", 400)
        return ResultObject.success(await acg_faka.test_source(db, tenant_id, req.group_id), "连接成功")
    except AcgFakaError as exc:
        return _fail(exc)
    except Exception as exc:
        return safe_route_failure(logger, exc, operation="test acg faka source", user_message="测试发卡网连接失败，请稍后重试")


@router.post("/stock")
async def sync_stock(
    req: SourceActionRequest,
    db: AsyncSession = Depends(get_db),
    current_user: dict = Depends(get_current_user),
):
    try:
        tenant_id = int(current_user.get("tenant_id") or 0)
        if tenant_id <= 0:
            return ResultObject.failed("缺少租户上下文", 400)
        return ResultObject.success(await acg_faka.sync_stock(db, tenant_id, req.group_id), "库存已同步")
    except AcgFakaError as exc:
        return _fail(exc)
    except Exception as exc:
        return safe_route_failure(logger, exc, operation="sync acg faka stock", user_message="同步发卡网库存失败，请稍后重试")


@router.post("/commodities")
async def list_commodities(
    req: SourceActionRequest,
    db: AsyncSession = Depends(get_db),
    current_user: dict = Depends(get_current_user),
):
    try:
        tenant_id = int(current_user.get("tenant_id") or 0)
        if tenant_id <= 0:
            return ResultObject.failed("缺少租户上下文", 400)
        return ResultObject.success(await acg_faka.list_commodities(db, tenant_id, req.group_id))
    except AcgFakaError as exc:
        return _fail(exc)
    except Exception as exc:
        return safe_route_failure(logger, exc, operation="list acg faka commodities", user_message="获取发卡网商品列表失败，请稍后重试")


@router.post("/internal/claim")
async def internal_claim(
    req: InternalClaimRequest,
    db: AsyncSession = Depends(get_db),
    current_user: dict = Depends(get_internal_service_identity),
):
    tenant_id = int(current_user.get("tenant_id") or 0)
    try:
        data = await acg_faka.claim_for_delivery(
            db,
            tenant_id,
            req.group_id,
            req.client_order_id,
            req.quantity,
            req.order_ref,
        )
        cards = data.get("cards") or []
        secrets = [str(card.get("secret") or "") for card in cards if isinstance(card, dict)]
        content = "\n---\n".join(secret for secret in secrets if secret)
        if not content:
            return ResultObject.success({"success": False, "error": "empty_card", "message": "发卡网返回的卡密内容为空"})
        return ResultObject.success({
            "success": True,
            "claimId": int(data.get("claimId") or 0),
            "clientOrderId": req.client_order_id,
            "content": content,
            "cards": secrets,
            "stockAfter": int(data.get("stockAfter") or 0),
            "reused": bool(data.get("reused")),
        })
    except AcgFakaError as exc:
        logger.warning(
            "发卡网内部提卡失败 tenantId=%s groupId=%s error=%s code=%s",
            tenant_id, req.group_id, exc.error_key, exc.code,
        )
        return ResultObject.success({
            "success": False,
            "error": exc.error_key,
            "message": exc.message,
            "code": exc.code,
        })
    except Exception as exc:
        logger.error("发卡网内部提卡异常 tenantId=%s groupId=%s errorType=%s", tenant_id, req.group_id, type(exc).__name__)
        return ResultObject.success({
            "success": False,
            "error": "internal_error",
            "message": "发卡网提卡失败，请稍后重试",
            "code": 500,
        })


@router.post("/internal/release")
async def internal_release(
    req: InternalClaimActionRequest,
    db: AsyncSession = Depends(get_db),
    current_user: dict = Depends(get_internal_service_identity),
):
    tenant_id = int(current_user.get("tenant_id") or 0)
    await acg_faka.release_for_delivery(
        db, tenant_id, req.group_id,
        claim_id=req.claim_id, client_order_id=req.client_order_id,
    )
    return ResultObject.success({"success": True})


@router.post("/internal/finalize")
async def internal_finalize(
    req: InternalClaimActionRequest,
    db: AsyncSession = Depends(get_db),
    current_user: dict = Depends(get_internal_service_identity),
):
    tenant_id = int(current_user.get("tenant_id") or 0)
    await acg_faka.finalize_for_delivery(
        db, tenant_id, req.group_id,
        claim_id=req.claim_id, client_order_id=req.client_order_id,
    )
    return ResultObject.success({"success": True})


@router.post("/internal/source-status")
async def internal_source_status(
    req: SourceActionRequest,
    db: AsyncSession = Depends(get_db),
    current_user: dict = Depends(get_internal_service_identity),
):
    tenant_id = int(current_user.get("tenant_id") or 0)
    source = await acg_faka.load_source(db, tenant_id, req.group_id, require_enabled=False)
    return ResultObject.success({
        "bound": source is not None,
        "enabled": bool(source and source.status == 1),
        "name": source.name if source else "",
    })