<?php
declare(strict_types=1);

namespace App\Plugin\AcgFakaBridge\Service;

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Schema\Blueprint;

/**
 * 提卡记录存储。表名 bridge_claim，实际表名会带站点前缀（如 acg_bridge_claim）。
 */
final class ClaimStore
{
    private static bool $ensured = false;

    public static function ensureTable(): void
    {
        if (self::$ensured) {
            return;
        }
        $schema = DB::schema();
        if (!$schema->hasTable('bridge_claim')) {
            try {
                $schema->create('bridge_claim', static function (Blueprint $table): void {
                    $table->bigIncrements('id');
                    $table->char('claim_key', 64)->unique('uk_bridge_claim_key');
                    $table->string('claim_no', 40)->default('');
                    $table->string('key_id', 128)->default('');
                    $table->string('client_order_id', 128);
                    $table->unsignedInteger('commodity_id');
                    $table->unsignedInteger('quantity')->default(1);
                    $table->longText('card_ids');
                    $table->string('status', 16)->default('claimed');
                    $table->string('order_ref', 128)->default('');
                    $table->string('attribution', 64)->default('');
                    $table->string('request_ip', 64)->default('');
                    $table->unsignedInteger('attempts')->default(1);
                    $table->dateTime('created_time');
                    $table->dateTime('updated_time');
                    $table->dateTime('finalized_time')->nullable();
                    $table->dateTime('released_time')->nullable();
                    $table->index(['commodity_id', 'status'], 'idx_bridge_commodity_status');
                    $table->index('created_time', 'idx_bridge_created');
                });
            } catch (\Throwable $e) {
                //并发首次请求可能同时尝试建表，建表失败后表已存在则视为成功
                if (!$schema->hasTable('bridge_claim')) {
                    throw $e;
                }
            }
        }
        self::$ensured = true;
    }

    public static function claimKey(string $keyId, string $clientOrderId): string
    {
        return hash('sha256', $keyId . "\0" . $clientOrderId);
    }

    /**
     * @return object|null
     */
    public static function findByClaimKey(string $claimKey, bool $lock = false)
    {
        $query = DB::table('bridge_claim')->where('claim_key', $claimKey);
        if ($lock) {
            $query->lockForUpdate();
        }
        return $query->first();
    }

    public static function findById(int $claimId, bool $lock = false)
    {
        $query = DB::table('bridge_claim')->where('id', $claimId);
        if ($lock) {
            $query->lockForUpdate();
        }
        return $query->first();
    }

    /**
     * @return int[]
     */
    public static function cardIds(object $claim): array
    {
        $decoded = json_decode((string)($claim->card_ids ?? '[]'), true);
        if (!is_array($decoded)) {
            return [];
        }
        $ids = [];
        foreach ($decoded as $id) {
            $value = (int)$id;
            if ($value > 0) {
                $ids[] = $value;
            }
        }
        return $ids;
    }

    public static function insert(array $row): int
    {
        return (int)DB::table('bridge_claim')->insertGetId($row);
    }

    public static function updateByKey(string $claimKey, array $data): int
    {
        return (int)DB::table('bridge_claim')->where('claim_key', $claimKey)->update($data);
    }

    public static function updateById(int $claimId, array $data): int
    {
        return (int)DB::table('bridge_claim')->where('id', $claimId)->update($data);
    }

    public static function paginate(?string $status, ?int $commodityId, int $page, int $pageSize): array
    {
        $filter = static function () use ($status, $commodityId) {
            $query = DB::table('bridge_claim');
            if ($status !== null && $status !== '') {
                $query->where('status', $status);
            }
            if ($commodityId !== null && $commodityId > 0) {
                $query->where('commodity_id', $commodityId);
            }
            return $query;
        };
        $total = (int)$filter()->count();
        $rows = $filter()->orderBy('id', 'desc')
            ->offset(max(0, ($page - 1) * $pageSize))
            ->limit($pageSize)
            ->get();
        return [$rows->all(), $total];
    }
}