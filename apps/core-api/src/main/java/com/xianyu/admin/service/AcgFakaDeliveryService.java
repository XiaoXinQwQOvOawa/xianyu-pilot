package com.xianyu.admin.service;

import com.xianyu.admin.common.BizException;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.stereotype.Service;

import java.util.LinkedHashMap;
import java.util.Map;

/**
 * ACG-Faka 外部卡密组对接。
 *
 * <p>协议实现全部在 Python automation-service（app/services/acg_faka.py），
 * Java 只负责：判断卡密组是否绑定外部货源、通过内部接口提卡/确认/释放。</p>
 *
 * <p>卡密组绑定关系存放在 acg_faka_source 表（tenant_id + card_group_id 唯一）。</p>
 */
@Service
public class AcgFakaDeliveryService {
    private static final Logger log = LoggerFactory.getLogger(AcgFakaDeliveryService.class);

    private final AutomationClient automationClient;
    private final JdbcTemplate jdbcTemplate;

    public AcgFakaDeliveryService(AutomationClient automationClient, JdbcTemplate jdbcTemplate) {
        this.automationClient = automationClient;
        this.jdbcTemplate = jdbcTemplate;
    }

    /**
     * 卡密组是否绑定了发卡网外部货源。
     * 表未迁移/查询失败时返回 false，保持旧版本本地卡密逻辑可用。
     */
    public boolean isExternalGroup(Long tenantId, Long cardGroupId) {
        if (tenantId == null || cardGroupId == null || cardGroupId <= 0) {
            return false;
        }
        try {
            Integer count = jdbcTemplate.queryForObject(
                    "SELECT COUNT(*) FROM acg_faka_source " +
                            "WHERE tenant_id=? AND card_group_id=? AND deleted=0 LIMIT 1",
                    Integer.class, tenantId, cardGroupId
            );
            return count != null && count > 0;
        } catch (Exception e) {
            log.debug("检查发卡网外部卡密组失败 tenantId={} groupId={} errorType={}",
                    tenantId, cardGroupId, e.getClass().getSimpleName());
            return false;
        }
    }

    /**
     * 提卡。clientOrderId 必须稳定，同一订单重试会命中同一批卡。
     */
    public Claim claim(Long tenantId, Long cardGroupId, String clientOrderId, int quantity,
                       Long orderId, Long recordId) {
        Map<String, Object> body = new LinkedHashMap<>();
        body.put("groupId", cardGroupId);
        body.put("clientOrderId", clientOrderId);
        body.put("quantity", Math.max(1, quantity));
        body.put("orderRef", orderId == null ? "" : String.valueOf(orderId));
        body.put("orderId", orderId);
        body.put("recordId", recordId);

        Map<String, Object> data;
        try {
            data = automationClient.postInternalForData("/api/acg-faka/internal/claim", body, 30, tenantId);
        } catch (BizException e) {
            throw e;
        } catch (Exception e) {
            log.warn("调用发卡网内部提卡接口失败 tenantId={} groupId={} errorType={}",
                    tenantId, cardGroupId, e.getClass().getSimpleName());
            throw new BizException(503, "发卡网对接服务暂时不可用，请稍后重试");
        }
        if (data == null) {
            throw new BizException(503, "发卡网提卡接口返回为空");
        }
        boolean success = Boolean.TRUE.equals(data.get("success"))
                || "true".equalsIgnoreCase(String.valueOf(data.get("success")));
        if (!success) {
            String message = data.get("message") == null ? "发卡网提卡失败" : String.valueOf(data.get("message"));
            int code = toInt(data.get("code"), 409);
            if (code <= 0) code = 409;
            throw new BizException(code, message);
        }
        String content = data.get("content") == null ? "" : String.valueOf(data.get("content"));
        if (content.isBlank()) {
            throw new BizException(409, "发卡网返回的卡密内容为空");
        }
        return new Claim(
                content,
                toLong(data.get("claimId")),
                toInt(data.get("stockAfter"), 0),
                Boolean.TRUE.equals(data.get("reused")) || "true".equalsIgnoreCase(String.valueOf(data.get("reused")))
        );
    }

    /**
     * 发送成功后确认消耗，禁止后续释放。
     */
    public void finalizeClaim(Long tenantId, Long cardGroupId, String clientOrderId) {
        finalizeClaim(tenantId, cardGroupId, 0L, clientOrderId);
    }

    public void finalizeClaim(Long tenantId, Long cardGroupId, long claimId, String clientOrderId) {
        sendClaimAction("/api/acg-faka/internal/finalize", tenantId, cardGroupId, claimId, clientOrderId);
    }

    /**
     * 发送失败后释放卡密，允许下次重试重新提卡。
     */
    public void releaseClaim(Long tenantId, Long cardGroupId, String clientOrderId) {
        releaseClaim(tenantId, cardGroupId, 0L, clientOrderId);
    }

    public void releaseClaim(Long tenantId, Long cardGroupId, long claimId, String clientOrderId) {
        sendClaimAction("/api/acg-faka/internal/release", tenantId, cardGroupId, claimId, clientOrderId);
    }

    private void sendClaimAction(String path, Long tenantId, Long cardGroupId, long claimId, String clientOrderId) {
        if (tenantId == null || cardGroupId == null || clientOrderId == null || clientOrderId.isBlank()) {
            return;
        }
        Map<String, Object> body = new LinkedHashMap<>();
        body.put("groupId", cardGroupId);
        body.put("clientOrderId", clientOrderId == null ? "" : clientOrderId);
        body.put("claimId", Math.max(0L, claimId));
        try {
            automationClient.postInternalForData(path, body, 20, tenantId);
        } catch (Exception e) {
            // 卡密已经发出/已经失败，最终状态不能因为补偿接口失败而反向破坏
            log.warn("发卡网补偿动作失败 path={} tenantId={} groupId={} claimId={} clientOrderId={} errorType={}",
                    path, tenantId, cardGroupId, claimId, clientOrderId, e.getClass().getSimpleName());
        }
    }

    public String autoClientOrderId(Long recordId) {
        return "xy-auto-" + recordId;
    }

    public String manualClientOrderId(Long orderId, Long cardGroupId) {
        return "xy-manual-" + orderId + "-" + cardGroupId;
    }

    private static Long toLong(Object value) {
        if (value instanceof Number number) {
            return number.longValue();
        }
        try {
            return value == null ? 0L : Long.parseLong(String.valueOf(value));
        } catch (Exception e) {
            return 0L;
        }
    }

    private static int toInt(Object value, int defaultValue) {
        if (value instanceof Number number) {
            return number.intValue();
        }
        try {
            return value == null ? defaultValue : Integer.parseInt(String.valueOf(value));
        } catch (Exception e) {
            return defaultValue;
        }
    }

    public record Claim(String content, long claimId, int stockAfter, boolean reused) {
    }
}