<?php
declare(strict_types=1);

namespace App\Plugin\AcgFakaBridge\Hook;

use App\Plugin\AcgFakaBridge\Service\Bridge;
use Kernel\Annotation\Plugin;

/**
 * 插件生命周期：安装/启动/升级时确保记录表与服务端密钥就绪。
 */
class Main
{
    #[Plugin(state: \Kernel\Annotation\Plugin::INSTALL)]
    public function onInstall(): void
    {
        Bridge::provision();
    }

    #[Plugin(state: \Kernel\Annotation\Plugin::START)]
    public function onStart(): void
    {
        Bridge::provision();
    }

    #[Plugin(state: \Kernel\Annotation\Plugin::UPGRADE)]
    public function onUpgrade(): void
    {
        Bridge::provision();
    }
}