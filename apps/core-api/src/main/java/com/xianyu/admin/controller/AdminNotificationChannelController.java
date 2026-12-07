package com.xianyu.admin.controller;

import com.xianyu.admin.common.Result;
import com.xianyu.admin.security.AdminContext;
import com.xianyu.admin.service.NotificationChannelDefaultService;
import org.springframework.web.bind.annotation.DeleteMapping;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.PutMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;

import java.util.List;
import java.util.Map;

/**
 * 全局默认通知渠道管理（用户未配置渠道时由通知派发器继承）。
 */
@RestController
@RequestMapping("/admin-api/notification-channels")
public class AdminNotificationChannelController {

    private final NotificationChannelDefaultService service;

    public AdminNotificationChannelController(NotificationChannelDefaultService service) {
        this.service = service;
    }

    @GetMapping
    public Result<List<Map<String, Object>>> list() {
        requireSuperAdmin();
        return Result.ok(service.list());
    }

    @PostMapping
    public Result<Map<String, Object>> save(@RequestBody Map<String, Object> data) {
        requireSuperAdmin();
        return Result.ok(service.save(data));
    }

    @PutMapping("/{id}/enabled")
    public Result<Void> toggle(@PathVariable long id,
                               @RequestParam int enabled) {
        requireSuperAdmin();
        service.toggle(id, enabled == 1);
        return Result.ok(null);
    }

    @DeleteMapping("/{id}")
    public Result<Void> delete(@PathVariable long id) {
        requireSuperAdmin();
        service.delete(id);
        return Result.ok(null);
    }

    private void requireSuperAdmin() {
        if (AdminContext.userId() == null) {
            throw new com.xianyu.admin.common.BizException(401, "管理员登录状态已失效");
        }
        if (!AdminContext.hasRole("R_SUPER")) {
            throw new com.xianyu.admin.common.BizException(403, "无权限操作全局通知渠道");
        }
    }
}