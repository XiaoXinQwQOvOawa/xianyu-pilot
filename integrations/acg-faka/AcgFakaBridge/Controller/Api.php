<?php
declare(strict_types=1);

namespace App\Plugin\AcgFakaBridge\Controller;

use App\Controller\Base\API\Shared;
use App\Plugin\AcgFakaBridge\Service\Bridge;

/**
 * 对外提卡接口。
 *
 * 路由：/plugin/AcgFakaBridge/Api/<action>
 * 鉴权、签名、加密与响应格式全部由 Bridge::serve 处理。
 */
class Api extends Shared
{
    public function ping(): void
    {
        Bridge::serve('ping');
    }

    public function stock(): void
    {
        Bridge::serve('stock');
    }

    public function claim(): void
    {
        Bridge::serve('claim');
    }

    public function release(): void
    {
        Bridge::serve('release');
    }

    public function finalize(): void
    {
        Bridge::serve('finalize');
    }

    public function commodities(): void
    {
        Bridge::serve('commodities');
    }
}