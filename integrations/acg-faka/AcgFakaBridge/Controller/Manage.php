<?php
declare(strict_types=1);

namespace App\Plugin\AcgFakaBridge\Controller;

use App\Controller\Base\API\ManagePlugin;
use App\Plugin\AcgFakaBridge\Service\Bridge;
use App\Plugin\AcgFakaBridge\Service\ProtocolException;
use Kernel\Annotation\Interceptor;

/**
 * 后台审计接口（需要管理员会话）。
 *
 * 路由示例：
 *   /plugin/AcgFakaBridge/Manage/claims?status=claimed&commodity_id=12&page=1&page_size=20
 *   /plugin/AcgFakaBridge/Manage/release  POST claim_id=xx
 *   /plugin/AcgFakaBridge/Manage/finalize POST claim_id=xx
 */
#[Interceptor(\App\Interceptor\ManageSession::class)]
class Manage extends ManagePlugin
{
    public function claims(): array
    {
        $status = is_scalar($_GET['status'] ?? null) ? trim((string)$_GET['status']) : '';
        $commodityId = is_scalar($_GET['commodity_id'] ?? null) ? (int)$_GET['commodity_id'] : 0;
        $page = is_scalar($_GET['page'] ?? null) ? (int)$_GET['page'] : 1;
        $pageSize = is_scalar($_GET['page_size'] ?? null) ? (int)$_GET['page_size'] : 20;
        try {
            $data = Bridge::adminClaims(
                $status === '' ? null : $status,
                $commodityId > 0 ? $commodityId : null,
                $page,
                $pageSize
            );
            return $this->json(200, 'ok', $data);
        } catch (\Throwable $e) {
            \App\Util\Plugin::log('AcgFakaBridge', '后台查询提卡记录失败: ' . $e->getMessage());
            return $this->json(500, '查询提卡记录失败，请查看插件日志');
        }
    }

    public function release(): array
    {
        $claimId = is_scalar($_POST['claim_id'] ?? null) ? (int)$_POST['claim_id'] : 0;
        if ($claimId <= 0) {
            return $this->json(400, 'claim_id 无效');
        }
        try {
            return $this->json(200, '已释放', Bridge::adminRelease($claimId));
        } catch (ProtocolException $e) {
            return $this->json($e->bizCode, $e->getMessage(), ['error' => $e->errorKey]);
        } catch (\Throwable $e) {
            \App\Util\Plugin::log('AcgFakaBridge', '后台释放提卡记录失败: ' . $e->getMessage());
            return $this->json(500, '释放失败，请查看插件日志');
        }
    }

    public function finalize(): array
    {
        $claimId = is_scalar($_POST['claim_id'] ?? null) ? (int)$_POST['claim_id'] : 0;
        if ($claimId <= 0) {
            return $this->json(400, 'claim_id 无效');
        }
        try {
            return $this->json(200, '已确认消耗', Bridge::adminFinalize($claimId));
        } catch (ProtocolException $e) {
            return $this->json($e->bizCode, $e->getMessage(), ['error' => $e->errorKey]);
        } catch (\Throwable $e) {
            \App\Util\Plugin::log('AcgFakaBridge', '后台确认提卡记录失败: ' . $e->getMessage());
            return $this->json(500, '确认失败，请查看插件日志');
        }
    }
}