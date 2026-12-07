<?php
declare(strict_types=1);

namespace App\Plugin\AcgFakaBridge\Service;

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

/**
 * 发卡网对接核心：鉴权、提卡、释放、确认、库存与商品查询。
 */
final class Bridge
{
    public const PLUGIN_NAME = 'AcgFakaBridge';
    public const VERSION = '1.0.0';

    /**
     * 插件安装/启用时调用：建表 + 生成服务端密钥。
     */
    public static function provision(bool $generateKeys = true): void
    {
        $configFile = BASE_PATH . '/app/Plugin/' . self::PLUGIN_NAME . '/Config/Config.php';
        try {
            ClaimStore::ensureTable();
        } catch (Throwable $e) {
            self::log('创建提卡记录表失败: ' . $e->getMessage());
            return;
        }

        self::repairKeyConfig();
        $cfg = self::config();
        $private = trim((string)($cfg['server_private_key'] ?? ''));
        $public = trim((string)($cfg['server_public_key'] ?? ''));
        $derived = $private !== '' ? Crypto::publicKeyFromPrivate($private) : '';
        if ($derived !== '' && trim($public) !== trim($derived)) {
            setConfig(['server_public_key' => $derived], $configFile);
            $public = $derived;
            self::log('已校正服务端公钥');
        }

        $privateValid = $derived !== '';
        if ($generateKeys && (!$privateValid || $public === '')) {
            try {
                [$newPrivate, $newPublic] = Crypto::generateKeyPair();
                setConfig([
                    'server_private_key' => $newPrivate,
                    'server_public_key' => $newPublic,
                ], $configFile);
                self::log('已生成服务端 RSA-2048 密钥对，请把服务端公钥复制到闲鱼侧货源配置');
            } catch (Throwable $e) {
                self::log('生成服务端密钥失败: ' . $e->getMessage());
            }
        }

        self::log('插件初始化完成，提卡记录表已就绪');
    }

    /**
     * 修复后台表单二次 urldecode 造成的 PEM 损坏（'+' 被存成空格）。
     */
    public static function repairKeyConfig(): void
    {
        $configFile = BASE_PATH . '/app/Plugin/' . self::PLUGIN_NAME . '/Config/Config.php';
        $cfg = self::config();
        $updates = [];
        foreach (['server_public_key', 'server_private_key'] as $key) {
            $raw = trim((string)($cfg[$key] ?? ''));
            if ($raw === '') {
                continue;
            }
            $normalized = Crypto::normalizePem($raw);
            if ($normalized !== '' && trim($normalized) !== trim($raw)) {
                $updates[$key] = $normalized;
            }
        }
        if ($updates) {
            try {
                setConfig($updates, $configFile);
                self::log('已修复 PEM 配置格式');
            } catch (Throwable $e) {
                self::log('修复 PEM 配置失败: ' . $e->getMessage());
            }
        }
    }

    /**
     * 插件 HTTP 入口。所有接口共用同一套鉴权/签名/响应逻辑。
     */
    public static function serve(string $action): void
    {
        $action = strtolower($action);
        $request = \Kernel\Util\Context::get(\Kernel\Context\Interface\Request::class);
        $rawBody = $request instanceof \Kernel\Context\Interface\Request
            ? $request->raw()
            : (string)file_get_contents('php://input');
        $timestamp = self::header('X-AcgFaka-Timestamp') ?? '';
        $nonce = self::header('X-AcgFaka-Nonce') ?? '';
        $signature = self::header('X-AcgFaka-Signature') ?? '';
        $keyId = self::header('X-AcgFaka-Key-Id') ?? '';
        $encryptedHeader = strtolower(self::header('X-AcgFaka-Encrypted') ?? '');
        $cfg = self::config();
        $aesKey = null;

        try {
            if (strlen($rawBody) > 1048576) {
                throw new ProtocolException('请求体过大', 413, 'body_too_large');
            }
            if ((int)($cfg['STATUS'] ?? 0) !== 1) {
                throw new ProtocolException('插件未启用', 503, 'plugin_disabled');
            }
            if (!self::checkIp($cfg)) {
                throw new ProtocolException('IP 不在白名单内', 403, 'ip_not_allowed');
            }
            $tolerance = max(30, (int)($cfg['timestamp_tolerance'] ?? 300));
            if ($timestamp === '' || !ctype_digit($timestamp)) {
                throw new ProtocolException('缺少或非法的时间戳', 401, 'timestamp_invalid');
            }
            if (abs(time() - (int)$timestamp) > $tolerance) {
                throw new ProtocolException('请求时间戳已过期', 401, 'timestamp_expired');
            }
            if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $nonce)) {
                throw new ProtocolException('非法或缺失的 nonce', 401, 'nonce_invalid');
            }

            $expectedKeyId = trim((string)($cfg['key_id'] ?? ''));
            if ($expectedKeyId !== '' && !hash_equals($expectedKeyId, trim($keyId))) {
                throw new ProtocolException('Key ID 不匹配', 403, 'key_id_mismatch');
            }

            $clientPublicKeys = self::clientPublicKeys((string)($cfg['client_public_key'] ?? ''));
            if (!$clientPublicKeys) {
                throw new ProtocolException('插件尚未配置有效的客户端公钥', 403, 'client_key_missing');
            }
            $signingText = Crypto::requestSigningText($action, $timestamp, $nonce, $rawBody);
            $signatureValid = false;
            foreach ($clientPublicKeys as $clientPublicKey) {
                if (Crypto::verify($signingText, $signature, $clientPublicKey)) {
                    $signatureValid = true;
                    break;
                }
            }
            if (!$signatureValid) {
                self::debug($cfg, '签名校验失败 action=' . $action . ' ip=' . self::clientIp());
                throw new ProtocolException('签名校验失败', 401, 'signature_invalid');
            }

            $nonceKey = 'n_' . substr(hash('sha256', ($expectedKeyId ?: '-') . '|' . $nonce), 0, 40);
            if (\App\Util\Plugin::getCache(self::PLUGIN_NAME, 'nonce', $nonceKey, true) !== null) {
                throw new ProtocolException('nonce 已被使用', 401, 'nonce_replayed');
            }
            \App\Util\Plugin::setCache(self::PLUGIN_NAME, 'nonce', $nonceKey, 1, max(600, $tolerance * 2), true);

            if ($encryptedHeader === Crypto::ENCRYPT_ALG) {
                $serverPrivateKey = trim((string)($cfg['server_private_key'] ?? ''));
                if ($serverPrivateKey === '') {
                    throw new ProtocolException('服务端私钥未配置，无法解密载荷', 503, 'server_key_missing');
                }
                [$plainBody, $aesKey] = Crypto::decryptEnvelope($rawBody, $serverPrivateKey);
                $rawBody = $plainBody;
            } elseif ($encryptedHeader !== '') {
                throw new ProtocolException('不支持的加密算法', 400, 'unsupported_encryption');
            } elseif ((int)($cfg['require_encryption'] ?? 0) === 1) {
                throw new ProtocolException('该接口要求载荷加密', 401, 'encryption_required');
            }

            $payload = json_decode($rawBody, true);
            if (!is_array($payload)) {
                throw new ProtocolException('请求体不是合法 JSON 对象', 400, 'invalid_json');
            }

            if (in_array($action, ['claim', 'release', 'finalize'], true)) {
                ClaimStore::ensureTable();
            }
            $data = self::dispatch($action, $payload, $cfg);
            self::respond($action, 200, 'ok', $data, $cfg, $timestamp, $nonce, $aesKey);
        } catch (ProtocolException $e) {
            self::respond(
                $action,
                $e->bizCode,
                $e->getMessage(),
                ['error' => $e->errorKey] + $e->extra,
                $cfg,
                $timestamp,
                $nonce,
                $aesKey,
                $e->httpStatus
            );
        } catch (Throwable $e) {
            self::log('接口异常 action=' . $action . ' error=' . $e->getMessage());
            self::respond($action, 500, '服务器内部错误', ['error' => 'internal_error'], $cfg, $timestamp, $nonce, $aesKey);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function dispatch(string $action, array $payload, array $cfg): array
    {
        return match ($action) {
            'ping' => self::ping($cfg),
            'stock' => self::stock($payload),
            'claim' => self::claim($payload, $cfg),
            'release' => self::release($payload, $cfg),
            'finalize' => self::finalize($payload, $cfg),
            'commodities' => self::commodities(),
            default => throw new ProtocolException('未知接口: ' . $action, 404, 'unknown_action'),
        };
    }

    /**
     * @return array<string,mixed>
     */
    private static function ping(array $cfg): array
    {
        return [
            'ok' => true,
            'pluginVersion' => self::VERSION,
            'serverTime' => time(),
            'serverPublicKey' => self::serverPublicKey($cfg),
            'keyId' => trim((string)($cfg['key_id'] ?? '')),
            'requireEncryption' => (int)($cfg['require_encryption'] ?? 0) === 1,
            'enableClaims' => (int)($cfg['enable_claims'] ?? 1) === 1,
            'maxQuantity' => max(1, (int)($cfg['max_quantity'] ?? 10)),
        ];
    }

    /**
     * 支持一次配置多个客户端公钥（每行一个 PEM），便于一个发卡网站对接多个闲鱼租户/货源。
     * @return string[]
     */
    private static function clientPublicKeys(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $keys = [];
        if (preg_match_all('/-----BEGIN (?:RSA )?PUBLIC KEY-----.*?-----END (?:RSA )?PUBLIC KEY-----/s', $raw, $matches)) {
            foreach ($matches[0] as $pem) {
                $normalized = Crypto::normalizePem($pem);
                if ($normalized !== '') {
                    $keys[] = $normalized;
                }
            }
        }
        if (!$keys) {
            $normalized = Crypto::normalizePem($raw);
            if ($normalized !== '') {
                $keys[] = $normalized;
            }
        }
        return $keys;
    }

    /**
     * 返回可用的服务端公钥：配置损坏时从私钥实时推导，避免 ping 无法完成公钥引导。
     */
    private static function serverPublicKey(array $cfg): string
    {
        $public = Crypto::normalizePem((string)($cfg['server_public_key'] ?? ''));
        $derived = Crypto::publicKeyFromPrivate((string)($cfg['server_private_key'] ?? ''));
        if ($public !== '' && $derived !== '' && trim($public) === trim($derived)
            && openssl_pkey_get_public($public) !== false) {
            return $public;
        }
        return $derived;
    }

    /**
     * @return array<string,mixed>
     */
    private static function stock(array $payload): array
    {
        $commodity = self::assertCommodity($payload, self::config());
        [$race, $sku] = self::normalizeFilters($payload);
        return self::stockData((int)$commodity->id, $race, $sku);
    }

    /**
     * @return array<string,mixed>
     */
    private static function claim(array $payload, array $cfg): array
    {
        if ((int)($cfg['enable_claims'] ?? 1) !== 1) {
            throw new ProtocolException('提卡功能已关闭', 503, 'claims_disabled');
        }
        $commodity = self::assertCommodity($payload, $cfg);
        $commodityId = (int)$commodity->id;
        $quantity = (int)($payload['quantity'] ?? 1);
        $maxQuantity = max(1, (int)($cfg['max_quantity'] ?? 10));
        if ($quantity < 1 || $quantity > $maxQuantity) {
            throw new ProtocolException('提卡数量必须在 1~' . $maxQuantity . ' 之间', 400, 'quantity_invalid');
        }
        $clientOrderId = self::requireClientOrderId($payload);
        $orderRef = substr(trim((string)($payload['order_ref'] ?? '')), 0, 128);
        $attribution = substr(trim((string)($payload['attribution'] ?? '')), 0, 64);
        $requestIp = self::clientIp();
        [$race, $sku] = self::normalizeFilters($payload);
        $keyId = trim((string)($cfg['key_id'] ?? ''));
        $claimKey = ClaimStore::claimKey($keyId, $clientOrderId);
        $now = self::now();

        try {
            return DB::transaction(static function () use (
                $commodityId,
                $quantity,
                $clientOrderId,
                $claimKey,
                $keyId,
                $orderRef,
                $attribution,
                $requestIp,
                $race,
                $sku,
                $now
            ): array {
                $existing = ClaimStore::findByClaimKey($claimKey, true);
                if ($existing && $existing->status !== 'released') {
                    return self::existingClaimData($existing);
                }

                $rows = self::selectAvailableCards($commodityId, $quantity, $race, $sku);
                if (count($rows) < $quantity) {
                    throw new ProtocolException('发卡网库存不足', 409, 'stock_insufficient', [
                        'available' => count($rows),
                        'requested' => $quantity,
                    ]);
                }
                $ids = array_map(static fn($row): int => (int)$row->id, $rows);
                $affected = DB::table('card')
                    ->whereIn('id', $ids)
                    ->where('status', 0)
                    ->update([
                        'status' => 1,
                        'purchase_time' => $now,
                        'order_id' => 0,
                    ]);
                if ($affected !== $quantity) {
                    throw new ProtocolException('卡密正被其他订单占用，请重试', 409, 'stock_conflict');
                }

                if ($existing) {
                    $claimNo = self::claimNo();
                    ClaimStore::updateByKey($claimKey, [
                        'claim_no' => $claimNo,
                        'commodity_id' => $commodityId,
                        'quantity' => $quantity,
                        'card_ids' => json_encode($ids, JSON_UNESCAPED_SLASHES),
                        'status' => 'claimed',
                        'order_ref' => $orderRef,
                        'attribution' => $attribution,
                        'request_ip' => $requestIp,
                        'attempts' => (int)$existing->attempts + 1,
                        'updated_time' => $now,
                        'finalized_time' => null,
                        'released_time' => null,
                    ]);
                    $claimId = (int)$existing->id;
                } else {
                    $claimNo = self::claimNo();
                    $claimId = ClaimStore::insert([
                        'claim_key' => $claimKey,
                        'claim_no' => $claimNo,
                        'key_id' => $keyId,
                        'client_order_id' => $clientOrderId,
                        'commodity_id' => $commodityId,
                        'quantity' => $quantity,
                        'card_ids' => json_encode($ids, JSON_UNESCAPED_SLASHES),
                        'status' => 'claimed',
                        'order_ref' => $orderRef,
                        'attribution' => $attribution,
                        'request_ip' => $requestIp,
                        'attempts' => 1,
                        'created_time' => $now,
                        'updated_time' => $now,
                        'finalized_time' => null,
                        'released_time' => null,
                    ]);
                }

                return [
                    'claimId' => $claimId,
                    'claimNo' => $claimNo,
                    'status' => 'claimed',
                    'reused' => false,
                    'commodityId' => $commodityId,
                    'quantity' => $quantity,
                    'cards' => self::cardsFromRows($rows),
                    'stockAfter' => self::availableStock($commodityId, $race, $sku),
                ];
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000' || str_contains($e->getMessage(), 'uk_bridge_claim_key')) {
                $existing = ClaimStore::findByClaimKey($claimKey);
                if ($existing) {
                    return self::existingClaimData($existing);
                }
            }
            throw $e;
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function release(array $payload, array $cfg, bool $allowClaimId = false): array
    {
        $now = self::now();
        return DB::transaction(static function () use ($payload, $cfg, $now, $allowClaimId): array {
            $claim = self::resolveClaim($payload, $cfg, true, $allowClaimId);
            if ($claim->status === 'finalized') {
                throw new ProtocolException('该提卡记录已确认消耗，不能释放', 409, 'claim_finalized');
            }
            $commodityId = (int)$claim->commodity_id;
            if ($claim->status === 'released') {
                return [
                    'claimId' => (int)$claim->id,
                    'status' => 'released',
                    'released' => 0,
                    'stockAfter' => self::availableStock($commodityId, null, []),
                ];
            }
            $ids = ClaimStore::cardIds($claim);
            $affected = 0;
            if ($ids) {
                $affected = DB::table('card')
                    ->whereIn('id', $ids)
                    ->where('status', 1)
                    ->where('order_id', 0)
                    ->update([
                        'status' => 0,
                        'purchase_time' => null,
                    ]);
            }
            ClaimStore::updateById((int)$claim->id, [
                'status' => 'released',
                'released_time' => $now,
                'updated_time' => $now,
            ]);
            self::log('释放提卡记录 claimId=' . (int)$claim->id . ' released=' . $affected);
            return [
                'claimId' => (int)$claim->id,
                'status' => 'released',
                'released' => $affected,
                'stockAfter' => self::availableStock($commodityId, null, []),
            ];
        });
    }

    /**
     * @return array<string,mixed>
     */
    private static function finalize(array $payload, array $cfg, bool $allowClaimId = false): array
    {
        $now = self::now();
        return DB::transaction(static function () use ($payload, $cfg, $now, $allowClaimId): array {
            $claim = self::resolveClaim($payload, $cfg, true, $allowClaimId);
            if ($claim->status === 'released') {
                throw new ProtocolException('该提卡记录已释放，不能确认消耗', 409, 'claim_released');
            }
            if ($claim->status !== 'finalized') {
                ClaimStore::updateById((int)$claim->id, [
                    'status' => 'finalized',
                    'finalized_time' => $now,
                    'updated_time' => $now,
                ]);
                self::log('确认提卡记录 claimId=' . (int)$claim->id);
            }
            return [
                'claimId' => (int)$claim->id,
                'status' => 'finalized',
            ];
        });
    }

    /**
     * @return array<string,mixed>
     */
    private static function commodities(): array
    {
        $rows = DB::table('commodity')
            ->where('status', 1)
            ->where('delivery_way', 0)
            ->orderBy('id', 'desc')
            ->limit(200)
            ->get(['id', 'name', 'price', 'status', 'delivery_way']);
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)$row->id;
        }
        $stockMap = [];
        if ($ids) {
            $counts = DB::table('card')
                ->select('commodity_id', DB::raw('COUNT(*) AS stock'))
                ->where('status', 0)
                ->whereIn('commodity_id', $ids)
                ->groupBy('commodity_id')
                ->pluck('stock', 'commodity_id');
            foreach ($counts as $commodityId => $count) {
                $stockMap[(int)$commodityId] = (int)$count;
            }
        }
        $records = [];
        foreach ($rows as $row) {
            $records[] = [
                'id' => (int)$row->id,
                'name' => (string)$row->name,
                'price' => (string)$row->price,
                'status' => (int)$row->status,
                'deliveryWay' => (int)$row->delivery_way,
                'stock' => $stockMap[(int)$row->id] ?? 0,
            ];
        }
        return ['records' => $records, 'total' => count($records)];
    }

    /**
     * 后台审计接口：分页查看提卡记录。
     * @return array{records:array<int,array<string,mixed>>,total:int}
     */
    public static function adminClaims(?string $status, ?int $commodityId, int $page, int $pageSize): array
    {
        ClaimStore::ensureTable();
        $page = max(1, $page);
        $pageSize = min(200, max(1, $pageSize));
        [$rows, $total] = ClaimStore::paginate($status, $commodityId, $page, $pageSize);
        $records = [];
        foreach ($rows as $row) {
            $records[] = [
                'id' => (int)$row->id,
                'claimNo' => (string)$row->claim_no,
                'keyId' => (string)$row->key_id,
                'clientOrderId' => (string)$row->client_order_id,
                'commodityId' => (int)$row->commodity_id,
                'quantity' => (int)$row->quantity,
                'cardIds' => ClaimStore::cardIds($row),
                'status' => (string)$row->status,
                'orderRef' => (string)$row->order_ref,
                'attribution' => (string)$row->attribution,
                'attempts' => (int)$row->attempts,
                'createdTime' => (string)$row->created_time,
                'updatedTime' => (string)$row->updated_time,
                'finalizedTime' => $row->finalized_time ? (string)$row->finalized_time : null,
                'releasedTime' => $row->released_time ? (string)$row->released_time : null,
            ];
        }
        return ['records' => $records, 'total' => $total];
    }

    /**
     * 后台手动释放。
     */
    public static function adminRelease(int $claimId): array
    {
        $cfg = self::config();
        return self::release(['claim_id' => $claimId], $cfg, true);
    }

    /**
     * 后台手动确认消耗。
     */
    public static function adminFinalize(int $claimId): array
    {
        $cfg = self::config();
        return self::finalize(['claim_id' => $claimId], $cfg, true);
    }

    /**
     * @return array<string,mixed>
     */
    private static function existingClaimData(object $claim): array
    {
        $ids = ClaimStore::cardIds($claim);
        $rows = $ids
            ? DB::table('card')->whereIn('id', $ids)->get(['id', 'secret', 'race', 'sku', 'note', 'status', 'order_id'])->all()
            : [];
        if (count($rows) !== count($ids)) {
            throw new ProtocolException('历史提卡记录中的卡密已被删除或改动', 409, 'claim_unavailable');
        }
        foreach ($rows as $row) {
            if ((int)$row->status !== 1 || (int)$row->order_id !== 0) {
                throw new ProtocolException('历史提卡记录中的卡密已被占用', 409, 'claim_unavailable');
            }
        }
        $commodityId = (int)$claim->commodity_id;
        return [
            'claimId' => (int)$claim->id,
            'claimNo' => (string)$claim->claim_no,
            'status' => (string)$claim->status,
            'reused' => true,
            'commodityId' => $commodityId,
            'quantity' => (int)$claim->quantity,
            'cards' => self::cardsFromRows($rows),
            'stockAfter' => self::availableStock($commodityId, null, []),
        ];
    }

    /**
     * @return object[]
     */
    private static function selectAvailableCards(int $commodityId, int $quantity, ?string $race, array $sku): array
    {
        $query = DB::table('card')
            ->where('commodity_id', $commodityId)
            ->where('status', 0)
            ->where('secret', '<>', '');
        if ($race !== null && $race !== '') {
            $query->where('race', $race);
        }
        foreach ($sku as $key => $value) {
            $query->where('sku->' . $key, $value);
        }
        return $query->orderBy('id', 'asc')
            ->limit($quantity)
            ->lockForUpdate()
            ->get(['id', 'secret', 'race', 'sku', 'note'])
            ->all();
    }

    /**
     * @param object[] $rows
     * @return array<int,array<string,mixed>>
     */
    private static function cardsFromRows(array $rows): array
    {
        $cards = [];
        foreach ($rows as $row) {
            $sku = $row->sku;
            $cards[] = [
                'cardId' => (int)$row->id,
                'secret' => (string)$row->secret,
                'race' => (string)($row->race ?? ''),
                'sku' => $sku !== null && $sku !== '' ? json_decode((string)$sku, true) : null,
                'note' => (string)($row->note ?? ''),
            ];
        }
        return $cards;
    }

    /**
     * @return array<string,mixed>
     */
    private static function stockData(int $commodityId, ?string $race, array $sku): array
    {
        $base = static function () use ($commodityId, $race, $sku) {
            $query = DB::table('card')->where('commodity_id', $commodityId);
            if ($race !== null && $race !== '') {
                $query->where('race', $race);
            }
            foreach ($sku as $key => $value) {
                $query->where('sku->' . $key, $value);
            }
            return $query;
        };
        $total = (int)$base()->count();
        $used = (int)$base()->where('status', 1)->count();
        $locked = (int)$base()->where('status', 2)->count();
        $available = (int)$base()->where('status', 0)->where('secret', '<>', '')->count();
        return [
            'commodityId' => $commodityId,
            'stock' => $available,
            'total' => $total,
            'used' => $used,
            'locked' => $locked,
            'race' => $race ?? '',
            'sku' => $sku,
        ];
    }

    private static function availableStock(int $commodityId, ?string $race, array $sku): int
    {
        return (int)self::stockData($commodityId, $race, $sku)['stock'];
    }

    private static function assertCommodity(array $payload, array $cfg): object
    {
        $commodityId = (int)($payload['commodity_id'] ?? 0);
        if ($commodityId <= 0) {
            throw new ProtocolException('commodity_id 无效', 400, 'commodity_id_invalid');
        }
        $commodity = DB::table('commodity')->where('id', $commodityId)->first();
        if (!$commodity) {
            throw new ProtocolException('商品不存在', 404, 'commodity_not_found');
        }
        $allowed = array_filter(array_map('intval', preg_split('/[\s,]+/', (string)($cfg['allowed_commodities'] ?? '')) ?: []));
        if ($allowed && !in_array($commodityId, $allowed, true)) {
            throw new ProtocolException('该商品未授权给闲鱼对接', 403, 'commodity_not_allowed');
        }
        if ((int)$commodity->delivery_way !== 0) {
            throw new ProtocolException('该商品不是卡密发货方式', 409, 'commodity_not_card_delivery');
        }
        return $commodity;
    }

    /**
     * @return array{0:?string,1:array<string,string>}
     */
    private static function normalizeFilters(array $payload): array
    {
        $race = trim((string)($payload['race'] ?? ''));
        if (mb_strlen($race) > 32) {
            throw new ProtocolException('race 过长', 400, 'race_invalid');
        }
        $rawSku = $payload['sku'] ?? [];
        if ($rawSku === null || $rawSku === '') {
            $rawSku = [];
        }
        if (!is_array($rawSku)) {
            throw new ProtocolException('sku 必须是对象', 400, 'sku_invalid');
        }
        $sku = [];
        foreach ($rawSku as $key => $value) {
            $key = (string)$key;
            //与 ACG-Faka Sku::isValidKey 保持一致：允许中文等字符，但禁止 JSON 路径注入字符
            if ($key === '' || mb_strlen($key) > 64 || str_contains($key, '->')
                || preg_match('/[\x00-\x1F\x7F"\'`\\\\\[\]]/u', $key) === 1) {
                throw new ProtocolException('sku 键名非法', 400, 'sku_invalid');
            }
            if (!is_scalar($value)) {
                throw new ProtocolException('sku 值必须是标量', 400, 'sku_invalid');
            }
            $sku[$key] = (string)$value;
        }
        return [$race === '' ? null : $race, $sku];
    }

    private static function requireClientOrderId(array $payload): string
    {
        $value = trim((string)($payload['client_order_id'] ?? ''));
        if (strlen($value) < 8 || strlen($value) > 128 || !preg_match('/^[A-Za-z0-9_.:\-]+$/D', $value)) {
            throw new ProtocolException('client_order_id 非法', 400, 'client_order_id_invalid');
        }
        return $value;
    }

    private static function resolveClaim(array $payload, array $cfg, bool $lock, bool $allowClaimId = false): object
    {
        $claimId = (int)($payload['claim_id'] ?? 0);
        $clientOrderId = trim((string)($payload['client_order_id'] ?? ''));
        $keyId = trim((string)($cfg['key_id'] ?? ''));
        $claim = null;
        if ($clientOrderId !== '') {
            // 客户端请求优先按作用域内 client_order_id 定位，避免持有合法密钥的其他客户端按 claim_id 越权操作
            $claim = ClaimStore::findByClaimKey(ClaimStore::claimKey($keyId, $clientOrderId), $lock);
            if ($claim && $claimId > 0 && (int)$claim->id !== $claimId) {
                $claim = null;
            }
        } elseif ($allowClaimId && $claimId > 0) {
            $claim = ClaimStore::findById($claimId, $lock);
        } else {
            throw new ProtocolException('缺少 client_order_id', 400, 'claim_ref_missing');
        }
        if (!$claim) {
            throw new ProtocolException('提卡记录不存在', 404, 'claim_not_found');
        }
        $expectedKeyId = trim((string)($cfg['key_id'] ?? ''));
        if ($expectedKeyId !== '' && (string)$claim->key_id !== $expectedKeyId) {
            throw new ProtocolException('提卡记录不属于当前 Key ID', 403, 'claim_key_mismatch');
        }
        return $claim;
    }

    private static function respond(
        string $action,
        int $code,
        string $message,
        array $data,
        array $cfg,
        string $requestTimestamp,
        string $requestNonce,
        ?string $aesKey,
        int $httpStatus = 200
    ): void {
        $payload = [
            'code' => $code,
            'msg' => $message,
            'data' => $data,
        ];
        $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('X-AcgFaka-Version: ' . self::VERSION);
            header('X-AcgFaka-Timestamp: ' . time());
        }
        if ($aesKey !== null) {
            try {
                $json = Crypto::encryptEnvelope($json, $aesKey);
                if (!headers_sent()) {
                    header('X-AcgFaka-Encrypted: ' . Crypto::ENCRYPT_ALG);
                }
            } catch (Throwable $e) {
                self::log('响应加密失败: ' . $e->getMessage());
            }
        }
        $serverPrivateKey = trim((string)($cfg['server_private_key'] ?? ''));
        if ($serverPrivateKey !== '') {
            try {
                $signature = Crypto::sign(
                    Crypto::responseSigningText($action, $requestTimestamp, $requestNonce, $json),
                    $serverPrivateKey
                );
                if (!headers_sent()) {
                    header('X-AcgFaka-Signature: ' . $signature);
                }
            } catch (Throwable $e) {
                self::log('响应签名失败: ' . $e->getMessage());
            }
        }
        if (!headers_sent()) {
            http_response_code($httpStatus);
        }
        echo $json;
    }

    private static function config(): array
    {
        $config = \App\Util\Plugin::getConfig(self::PLUGIN_NAME, false);
        return is_array($config) ? $config : [];
    }

    private static function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$key])) {
            return trim((string)$_SERVER[$key]);
        }
        if (function_exists('getallheaders')) {
            foreach ((array)getallheaders() as $headerName => $value) {
                if (strcasecmp((string)$headerName, $name) === 0) {
                    return trim((string)$value);
                }
            }
        }
        return null;
    }

    private static function clientIp(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '');
    }

    private static function checkIp(array $cfg): bool
    {
        $raw = trim((string)($cfg['allowed_ips'] ?? ''));
        if ($raw === '') {
            return true;
        }
        $ips = array_filter(array_map('trim', preg_split('/[\s,]+/', $raw) ?: []));
        return in_array(self::clientIp(), $ips, true);
    }

    private static function claimNo(): string
    {
        return 'AFB' . date('YmdHis') . strtoupper(bin2hex(random_bytes(4)));
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private static function log(string $message): void
    {
        \App\Util\Plugin::log(self::PLUGIN_NAME, $message);
    }

    private static function debug(array $cfg, string $message): void
    {
        if ((int)($cfg['debug'] ?? 0) === 1) {
            self::log('[debug] ' . $message);
        }
    }
}