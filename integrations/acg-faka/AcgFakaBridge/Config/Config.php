<?php
declare(strict_types=1);

return [
    //1=启用，0=停止
    'STATUS' => 0,
    //1=列表置顶
    'top' => 0,
    //可选的密钥标识：填写后请求头 X-AcgFaka-Key-Id 必须一致；留空=不校验
    'key_id' => '',
    //闲鱼侧生成的客户端公钥（PEM）
    'client_public_key' => '',
    //服务端签名私钥（首次启用时自动生成，请勿手改）
    'server_private_key' => '',
    //服务端公钥（首次启用时自动生成，复制到闲鱼侧货源配置）
    'server_public_key' => '',
    //请求时间戳允许偏差（秒）
    'timestamp_tolerance' => 300,
    //单次提卡数量上限
    'max_quantity' => 10,
    //允许提卡的商品ID，逗号分隔；留空=不限制
    'allowed_commodities' => '',
    //可选IP白名单，逗号分隔；留空=不限制
    'allowed_ips' => '',
    //是否强制要求载荷加密：1=是
    'require_encryption' => 0,
    //提卡总开关：1=允许
    'enable_claims' => 1,
    //调试日志
    'debug' => 0,
];