<?php
declare(strict_types=1);

return [
    [
        'name' => 'client_public_key',
        'title' => '客户端公钥（可粘贴多个，每行一个 PEM）',
        'type' => 'textarea',
        'height' => 180,
        'placeholder' => '-----BEGIN PUBLIC KEY-----...',
    ],
    [
        'name' => 'key_id',
        'title' => 'Key ID',
        'type' => 'input',
        'placeholder' => '例如 xianyu-pilot；留空表示不校验',
    ],
    [
        'name' => 'server_public_key',
        'title' => '服务端公钥（复制到闲鱼侧）',
        'type' => 'textarea',
        'height' => 180,
        'placeholder' => '首次启用插件后自动生成，请勿修改',
    ],
    [
        'name' => 'allowed_commodities',
        'title' => '允许提卡的商品ID',
        'type' => 'input',
        'placeholder' => '逗号分隔，例如 12,15；留空=不限制',
    ],
    [
        'name' => 'allowed_ips',
        'title' => 'IP 白名单',
        'type' => 'input',
        'placeholder' => '逗号分隔；留空=不限制',
    ],
    [
        'name' => 'max_quantity',
        'title' => '单次最大提卡数量',
        'type' => 'input',
        'placeholder' => '默认 10',
    ],
    [
        'name' => 'timestamp_tolerance',
        'title' => '时间戳容差（秒）',
        'type' => 'input',
        'placeholder' => '默认 300',
    ],
    [
        'name' => 'require_encryption',
        'title' => '强制载荷加密',
        'type' => 'switch',
        'placeholder' => '开启|关闭',
    ],
    [
        'name' => 'enable_claims',
        'title' => '允许提卡',
        'type' => 'switch',
        'placeholder' => '开启|关闭',
    ],
    [
        'name' => 'debug',
        'title' => '调试日志',
        'type' => 'switch',
        'placeholder' => '开启|关闭',
    ],
];