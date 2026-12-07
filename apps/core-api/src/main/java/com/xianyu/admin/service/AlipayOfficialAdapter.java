package com.xianyu.admin.service;

import com.xianyu.admin.common.BizException;
import org.springframework.stereotype.Component;

import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.security.KeyFactory;
import java.security.PrivateKey;
import java.security.PublicKey;
import java.security.Signature;
import java.security.spec.PKCS8EncodedKeySpec;
import java.security.spec.X509EncodedKeySpec;
import java.time.LocalDateTime;
import java.time.ZoneId;
import java.time.format.DateTimeFormatter;
import java.util.Base64;
import java.util.Map;
import java.util.TreeMap;

/**
 * 支付宝官方「电脑网站支付」(alipay.trade.page.pay) 适配器。
 *
 * <p>只做两件事：按支付宝开放平台 RSA2 规则拼装下单 URL，以及校验异步通知签名。
 * 不依赖支付宝 SDK，直接用 JDK 的 RSA/SHA256withRSA 实现，便于离线构建。</p>
 */
@Component
public class AlipayOfficialAdapter {

    public static final String DEFAULT_GATEWAY = "https://openapi.alipay.com/gateway.do";

    private static final DateTimeFormatter TIMESTAMP_FORMAT =
            DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");
    private static final ZoneId ALIPAY_ZONE = ZoneId.of("Asia/Shanghai");

    /**
     * 组装电脑网站支付跳转地址。参数值在签名时保持原文，写入 URL 时才做百分号编码。
     */
    public String buildPagePayUrl(String gatewayUrl,
                                  String appId,
                                  String privateKey,
                                  String notifyUrl,
                                  String returnUrl,
                                  String outTradeNo,
                                  String subject,
                                  String totalAmount) {
        String gateway = (gatewayUrl == null || gatewayUrl.isBlank()) ? DEFAULT_GATEWAY : gatewayUrl.trim();
        Map<String, String> params = new TreeMap<>();
        params.put("app_id", appId);
        params.put("method", "alipay.trade.page.pay");
        params.put("format", "JSON");
        params.put("charset", "utf-8");
        params.put("sign_type", "RSA2");
        params.put("timestamp", LocalDateTime.now(ALIPAY_ZONE).format(TIMESTAMP_FORMAT));
        params.put("version", "1.0");
        if (notifyUrl != null && !notifyUrl.isBlank()) {
            params.put("notify_url", notifyUrl);
        }
        if (returnUrl != null && !returnUrl.isBlank()) {
            params.put("return_url", returnUrl);
        }
        String bizContent = "{\"out_trade_no\":\"" + jsonEscape(outTradeNo)
                + "\",\"product_code\":\"FAST_INSTANT_TRADE_PAY\""
                + ",\"total_amount\":\"" + jsonEscape(totalAmount)
                + "\",\"subject\":\"" + jsonEscape(subject) + "\"}";
        params.put("biz_content", bizContent);

        String signContent = canonical(params);
        String sign;
        try {
            sign = sign(signContent, privateKey);
        } catch (RuntimeException e) {
            throw new BizException(503, "支付宝私钥格式不正确，无法生成支付请求");
        }
        params.put("sign", sign);

        StringBuilder url = new StringBuilder(gateway);
        url.append(gateway.contains("?") ? '&' : '?');
        boolean first = true;
        for (Map.Entry<String, String> entry : params.entrySet()) {
            if (!first) {
                url.append('&');
            }
            first = false;
            url.append(encode(entry.getKey())).append('=').append(encode(entry.getValue()));
        }
        return url.toString();
    }

    /**
     * 校验支付宝异步通知签名（排除 sign、sign_type，按参数名升序拼接后做 RSA2 验签）。
     */
    public boolean verifyNotifySignature(Map<String, Object> payload, String alipayPublicKey) {
        if (payload == null || payload.isEmpty()
                || alipayPublicKey == null || alipayPublicKey.isBlank()) {
            return false;
        }
        Object signValue = payload.get("sign");
        if (signValue == null || String.valueOf(signValue).isBlank()) {
            return false;
        }
        Map<String, String> sorted = new TreeMap<>();
        for (Map.Entry<String, Object> entry : payload.entrySet()) {
            String key = entry.getKey();
            if ("sign".equals(key) || "sign_type".equals(key)) {
                continue;
            }
            Object value = entry.getValue();
            if (value == null) {
                continue;
            }
            String text = String.valueOf(value);
            if (text.isEmpty()) {
                continue;
            }
            sorted.put(key, text);
        }
        try {
            return verify(canonical(sorted), String.valueOf(signValue), alipayPublicKey);
        } catch (RuntimeException e) {
            return false;
        }
    }

    public boolean isTradeSuccess(Map<String, Object> payload) {
        if (payload == null) {
            return false;
        }
        Object status = payload.get("trade_status");
        String value = status == null ? "" : String.valueOf(status);
        return "TRADE_SUCCESS".equalsIgnoreCase(value) || "TRADE_FINISHED".equalsIgnoreCase(value);
    }

    private static String canonical(Map<String, String> params) {
        StringBuilder builder = new StringBuilder();
        boolean first = true;
        for (Map.Entry<String, String> entry : params.entrySet()) {
            String value = entry.getValue();
            if (value == null || value.isEmpty()) {
                continue;
            }
            if (!first) {
                builder.append('&');
            }
            first = false;
            builder.append(entry.getKey()).append('=').append(value);
        }
        return builder.toString();
    }

    private static String sign(String content, String privateKey) {
        try {
            Signature signature = Signature.getInstance("SHA256withRSA");
            signature.initSign(parsePrivateKey(privateKey));
            signature.update(content.getBytes(StandardCharsets.UTF_8));
            return Base64.getEncoder().encodeToString(signature.sign());
        } catch (Exception e) {
            throw new IllegalStateException("alipay sign failed", e);
        }
    }

    private static boolean verify(String content, String sign, String publicKey) {
        try {
            Signature signature = Signature.getInstance("SHA256withRSA");
            signature.initVerify(parsePublicKey(publicKey));
            signature.update(content.getBytes(StandardCharsets.UTF_8));
            return signature.verify(Base64.getDecoder().decode(sign.replaceAll("\\s", "")));
        } catch (Exception e) {
            return false;
        }
    }

    private static PrivateKey parsePrivateKey(String raw) throws Exception {
        byte[] der = Base64.getDecoder().decode(stripPem(raw));
        return KeyFactory.getInstance("RSA").generatePrivate(new PKCS8EncodedKeySpec(der));
    }

    private static PublicKey parsePublicKey(String raw) throws Exception {
        byte[] der = Base64.getDecoder().decode(stripPem(raw));
        return KeyFactory.getInstance("RSA").generatePublic(new X509EncodedKeySpec(der));
    }

    /** 去掉 PEM 头尾与所有空白，只保留 Base64 正文；支付宝控制台给的多为裸 Base64。 */
    private static String stripPem(String raw) {
        if (raw == null) {
            return "";
        }
        String value = raw.replaceAll("-----BEGIN [A-Z ]+-----", "")
                .replaceAll("-----END [A-Z ]+-----", "");
        return value.replaceAll("\\s", "");
    }

    private static String encode(String value) {
        return URLEncoder.encode(value == null ? "" : value, StandardCharsets.UTF_8);
    }

    private static String jsonEscape(String value) {
        if (value == null) {
            return "";
        }
        return value.replace("\\", "\\\\").replace("\"", "\\\"");
    }
}
