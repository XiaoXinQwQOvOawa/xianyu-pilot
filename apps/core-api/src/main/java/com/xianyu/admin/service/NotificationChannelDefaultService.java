package com.xianyu.admin.service;

import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.xianyu.admin.common.BizException;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.stereotype.Service;
import org.springframework.util.StringUtils;

import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Set;

/**
 * 全局默认通知渠道：用户未配置任何渠道时，通知派发器回退到这里的渠道。
 * 敏感字段（secret / pushplus receiver）与用户级配置一致，使用 CookieCryptoService 加密存储。
 */
@Service
public class NotificationChannelDefaultService {
    private static final Logger log = LoggerFactory.getLogger(NotificationChannelDefaultService.class);
    private static final Set<String> WEBHOOK_TYPES = Set.of("webhook", "feishu", "dingtalk", "wechat_work");

    private final JdbcTemplate jdbcTemplate;
    private final CookieCryptoService cryptoService;
    private final OutboundNotificationPolicy outboundNotificationPolicy;
    private final ObjectMapper objectMapper = new ObjectMapper();

    public NotificationChannelDefaultService(JdbcTemplate jdbcTemplate,
                                             CookieCryptoService cryptoService,
                                             OutboundNotificationPolicy outboundNotificationPolicy) {
        this.jdbcTemplate = jdbcTemplate;
        this.cryptoService = cryptoService;
        this.outboundNotificationPolicy = outboundNotificationPolicy;
    }

    public List<Map<String, Object>> list() {
        List<Map<String, Object>> rows = jdbcTemplate.queryForList(
                "SELECT id, channel_key, name, channel_type, enabled, config_json, updated_time " +
                        "FROM notification_channel_default WHERE deleted=0 ORDER BY id ASC");
        List<Map<String, Object>> result = new ArrayList<>(rows.size());
        for (Map<String, Object> row : rows) {
            Map<String, Object> item = new LinkedHashMap<>();
            item.put("id", row.get("id"));
            item.put("channelKey", row.get("channel_key"));
            item.put("channelType", row.get("channel_type"));
            item.put("name", row.get("name"));
            item.put("enabled", row.get("enabled"));
            item.put("updatedTime", row.get("updated_time"));
            Map<String, Object> config = parseConfig(row.get("config_json"));
            String secret = text(config.get("secret"));
            String receiver = text(config.get("receiver"));
            item.put("webhookUrl", text(config.get("webhookUrl")));
            item.put("template", text(config.get("template")));
            item.put("timeoutSeconds", config.getOrDefault("timeoutSeconds", 10));
            item.put("retryCount", config.getOrDefault("retryCount", 3));
            item.put("secretConfigured", StringUtils.hasText(secret));
            item.put("receiverConfigured", StringUtils.hasText(receiver));
            item.put("secret", "");
            item.put("receiver", "");
            result.add(item);
        }
        return result;
    }

    public Map<String, Object> save(Map<String, Object> data) {
        if (data == null) throw new BizException(400, "通知渠道参数不能为空");
        long id = parseId(data.get("id"));
        String channelType = text(first(data, "channelType", "channel_type", "type")).toLowerCase(Locale.ROOT);
        if (!WEBHOOK_TYPES.contains(channelType) && !"pushplus".equals(channelType)) {
            throw new BizException(400, "不支持的通知渠道类型");
        }
        Map<String, Object> row = id > 0 ? rowById(id) : null;
        if (id > 0 && row == null) throw new BizException(404, "通知渠道不存在");
        Map<String, Object> existing = row == null ? new LinkedHashMap<>() : parseConfig(row.get("config_json"));

        String name = text(first(data, "name", "channelName"));
        if (!StringUtils.hasText(name)) name = row == null ? channelType : text(row.get("name"));
        int enabled = enabledValue(first(data, "enabled"), 0);
        String webhookUrl = text(first(data, "webhookUrl", "webhook_url"));
        if (!StringUtils.hasText(webhookUrl)) webhookUrl = text(existing.get("webhookUrl"));

        String submittedSecret = text(first(data, "secret"));
        String storedSecret = text(existing.get("secret"));
        if (Boolean.TRUE.equals(first(data, "clearSecret"))) {
            storedSecret = "";
        } else if (StringUtils.hasText(submittedSecret) && !"******".equals(submittedSecret)) {
            storedSecret = cryptoService.encrypt(submittedSecret);
        }

        String submittedReceiver = text(first(data, "receiver"));
        String storedReceiver = text(existing.get("receiver"));
        if (Boolean.TRUE.equals(first(data, "clearReceiver"))) {
            storedReceiver = "";
        } else if (StringUtils.hasText(submittedReceiver) && !"******".equals(submittedReceiver)) {
            storedReceiver = cryptoService.encrypt(submittedReceiver);
        }

        String template = text(first(data, "template"));
        if (!StringUtils.hasText(template)) template = text(existing.get("template"));
        if (!StringUtils.hasText(template)) template = "{title}\n{content}";
        int timeoutSeconds = clamp(intValue(first(data, "timeoutSeconds"), intValue(existing.get("timeoutSeconds"), 10)), 1, 120);
        int retryCount = clamp(intValue(first(data, "retryCount"), intValue(existing.get("retryCount"), 3)), 0, 10);

        if (enabled == 1) {
            if ("pushplus".equals(channelType)) {
                if (!StringUtils.hasText(storedReceiver)) {
                    throw new BizException(400, "启用 PushPlus 前必须填写接收 Token");
                }
            } else {
                if (!StringUtils.hasText(webhookUrl)) {
                    throw new BizException(400, "启用该渠道前必须填写 Webhook 地址");
                }
                try {
                    outboundNotificationPolicy.validateWebhook(channelType, webhookUrl);
                } catch (IllegalArgumentException e) {
                    throw new BizException(400, e.getMessage());
                }
            }
        }

        Map<String, Object> config = new LinkedHashMap<>();
        config.put("key", row == null ? channelType : text(row.get("channel_key")));
        config.put("name", name);
        config.put("type", channelType);
        config.put("enabled", enabled == 1);
        config.put("method", "POST");
        config.put("contentType", "application/json");
        config.put("webhookUrl", webhookUrl);
        config.put("secret", storedSecret);
        config.put("receiver", storedReceiver);
        config.put("timeoutSeconds", timeoutSeconds);
        config.put("retryCount", retryCount);
        config.put("template", template);
        String json;
        try {
            json = objectMapper.writeValueAsString(config);
        } catch (Exception e) {
            throw new BizException(500, "通知渠道配置序列化失败");
        }

        if (row == null) {
            jdbcTemplate.update(
                    "INSERT INTO notification_channel_default(channel_key, name, channel_type, enabled, config_json, created_time, updated_time, deleted) " +
                            "VALUES(?,?,?,?,?,NOW(),NOW(),0) ON DUPLICATE KEY UPDATE name=VALUES(name), channel_type=VALUES(channel_type), " +
                            "enabled=VALUES(enabled), config_json=VALUES(config_json), updated_time=NOW(), deleted=0",
                    channelType, name, channelType, enabled, json);
        } else {
            jdbcTemplate.update(
                    "UPDATE notification_channel_default SET name=?, channel_type=?, enabled=?, config_json=?, updated_time=NOW() WHERE id=? AND deleted=0",
                    name, channelType, enabled, json, id);
        }
        log.info("全局通知渠道已保存: type={}, enabled={}", channelType, enabled);
        return list().stream().filter(item -> String.valueOf(item.get("channelType")).equals(channelType))
                .findFirst().orElse(Map.of());
    }

    public void toggle(long id, boolean enabled) {
        Map<String, Object> row = id > 0 ? rowById(id) : null;
        if (row == null) throw new BizException(404, "通知渠道不存在");
        Map<String, Object> config = parseConfig(row.get("config_json"));
        if (enabled) {
            String type = text(row.get("channel_type")).toLowerCase(Locale.ROOT);
            if ("pushplus".equals(type)) {
                if (!StringUtils.hasText(text(config.get("receiver")))) {
                    throw new BizException(400, "启用 PushPlus 前必须填写接收 Token");
                }
            } else {
                try {
                    outboundNotificationPolicy.validateWebhook(type, text(config.get("webhookUrl")));
                } catch (IllegalArgumentException e) {
                    throw new BizException(400, e.getMessage());
                }
            }
        }
        jdbcTemplate.update(
                "UPDATE notification_channel_default SET enabled=?, updated_time=NOW() WHERE id=? AND deleted=0",
                enabled ? 1 : 0, id);
    }

    public void delete(long id) {
        jdbcTemplate.update(
                "UPDATE notification_channel_default SET deleted=1, enabled=0, updated_time=NOW() WHERE id=? AND deleted=0",
                id);
    }

    private Map<String, Object> rowById(long id) {
        List<Map<String, Object>> rows = jdbcTemplate.queryForList(
                "SELECT id, channel_key, name, channel_type, enabled, config_json FROM notification_channel_default WHERE id=? AND deleted=0",
                id);
        return rows.isEmpty() ? null : rows.get(0);
    }

    private Map<String, Object> parseConfig(Object raw) {
        if (raw == null) return new LinkedHashMap<>();
        try {
            if (raw instanceof Map<?, ?> map) {
                Map<String, Object> copy = new LinkedHashMap<>();
                map.forEach((k, v) -> copy.put(String.valueOf(k), v));
                return copy;
            }
            return objectMapper.readValue(String.valueOf(raw), new TypeReference<LinkedHashMap<String, Object>>() {});
        } catch (Exception e) {
            return new LinkedHashMap<>();
        }
    }

    private long parseId(Object value) {
        if (value == null || String.valueOf(value).isBlank()) return 0L;
        try {
            long id = Long.parseLong(String.valueOf(value));
            return id > 0 ? id : 0L;
        } catch (NumberFormatException e) {
            throw new BizException(400, "通知渠道 ID 格式不正确");
        }
    }

    private int enabledValue(Object value, int fallback) {
        if (value == null) return fallback;
        if (value instanceof Boolean b) return b ? 1 : 0;
        String text = String.valueOf(value).trim();
        if ("true".equalsIgnoreCase(text) || "1".equals(text)) return 1;
        if ("false".equalsIgnoreCase(text) || "0".equals(text)) return 0;
        return fallback;
    }

    private int intValue(Object value, int fallback) {
        if (value == null) return fallback;
        try {
            return Integer.parseInt(String.valueOf(value).trim());
        } catch (NumberFormatException e) {
            return fallback;
        }
    }

    private int clamp(int value, int min, int max) {
        return Math.max(min, Math.min(max, value));
    }

    private Object first(Map<String, Object> data, String... keys) {
        if (data == null) return null;
        for (String key : keys) {
            if (data.containsKey(key) && data.get(key) != null) return data.get(key);
        }
        return null;
    }

    private String text(Object value) {
        return value == null ? "" : String.valueOf(value).trim();
    }
}