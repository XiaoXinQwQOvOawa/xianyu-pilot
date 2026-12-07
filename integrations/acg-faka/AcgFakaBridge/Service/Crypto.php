<?php
declare(strict_types=1);

namespace App\Plugin\AcgFakaBridge\Service;

use RuntimeException;

/**
 * RSA 签名 / OAEP 密钥包裹 / AES-256-GCM 载荷加密。
 *
 * 签名串与信封格式见 docs/acg-faka-integration.md 与插件 Wiki。
 */
final class Crypto
{
    public const SCHEME = 'acg-faka-bridge/v1';
    public const ENCRYPT_ALG = 'aes-256-gcm';

    /**
     * 规范化 PEM：兼容后台表单二次 urldecode 把 '+' 变成空格的情况。
     */
    public static function normalizePem(string $pem): string
    {
        $pem = trim($pem);
        if ($pem === '') {
            return '';
        }
        //兼容配置里写成字面量 \n 的单行 PEM
        $pem = str_replace(["\\r\\n", "\\n", "\\r"], ["\n", "\n", "\n"], $pem);
        if (!preg_match('/-----BEGIN ([A-Z0-9 ]+)-----(.*?)-----END \1-----/s', $pem, $match)) {
            return $pem;
        }
        $label = trim($match[1]);
        //先去掉真正的换行，再把残留空格还原成 '+'（PEM base64 正文不允许空格）
        $body = str_replace(["\r\n", "\r", "\n"], '', $match[2]);
        $body = str_replace(' ', '+', trim($body));
        $body = (string)preg_replace('/[^A-Za-z0-9+\/=]/', '', $body);
        if ($body === '') {
            return '';
        }
        $wrapped = chunk_split($body, 64, "\n");
        return "-----BEGIN {$label}-----\n{$wrapped}-----END {$label}-----\n";
    }

    /**
     * @return array{0:string,1:string} [privatePem, publicPem]
     */
    public static function generateKeyPair(): array
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if ($resource === false) {
            throw new RuntimeException('OpenSSL 生成 RSA 密钥失败，请检查 PHP openssl 扩展配置');
        }
        $privatePem = '';
        if (!openssl_pkey_export($resource, $privatePem)) {
            throw new RuntimeException('OpenSSL 导出 RSA 私钥失败');
        }
        $details = openssl_pkey_get_details($resource);
        if (!is_array($details) || empty($details['key'])) {
            throw new RuntimeException('OpenSSL 读取 RSA 公钥失败');
        }
        return [self::normalizePem($privatePem), self::normalizePem((string)$details['key'])];
    }

    public static function publicKeyFromPrivate(string $privatePem): string
    {
        $key = openssl_pkey_get_private(self::normalizePem($privatePem));
        if ($key === false) {
            return '';
        }
        $details = openssl_pkey_get_details($key);
        return is_array($details) && !empty($details['key']) ? self::normalizePem((string)$details['key']) : '';
    }

    public static function sign(string $data, string $privatePem): string
    {
        $key = openssl_pkey_get_private(self::normalizePem($privatePem));
        if ($key === false) {
            throw new RuntimeException('服务端私钥无效');
        }
        $signature = '';
        if (!openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('RSA 签名失败');
        }
        return base64_encode($signature);
    }

    public static function verify(string $data, string $signatureBase64, string $publicPem): bool
    {
        $key = openssl_pkey_get_public(self::normalizePem($publicPem));
        if ($key === false) {
            return false;
        }
        $signature = base64_decode($signatureBase64, true);
        if ($signature === false || $signature === '') {
            return false;
        }
        return openssl_verify($data, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public static function requestSigningText(string $action, string $timestamp, string $nonce, string $rawBody): string
    {
        return self::SCHEME . "\n" . strtolower($action) . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $rawBody);
    }

    public static function responseSigningText(string $action, string $requestTimestamp, string $requestNonce, string $rawBody): string
    {
        return self::SCHEME . "\n" . strtolower($action) . "\n" . $requestTimestamp . "\n" . $requestNonce . "\n" . hash('sha256', $rawBody);
    }

    /**
     * 解开请求信封，返回 [明文 JSON, AES 密钥]。
     * @return array{0:string,1:string}
     */
    public static function decryptEnvelope(string $rawBody, string $serverPrivatePem): array
    {
        $outer = json_decode($rawBody, true);
        if (!is_array($outer)) {
            throw new RuntimeException('加密信封不是合法 JSON');
        }
        $keyB64 = (string)($outer['key'] ?? '');
        $ivB64 = (string)($outer['iv'] ?? '');
        $dataB64 = (string)($outer['data'] ?? '');
        $tagB64 = (string)($outer['tag'] ?? '');
        if ($keyB64 === '' || $ivB64 === '' || $dataB64 === '' || $tagB64 === '') {
            throw new RuntimeException('加密信封缺少 key/iv/data/tag');
        }
        $privateKey = openssl_pkey_get_private(self::normalizePem($serverPrivatePem));
        if ($privateKey === false) {
            throw new RuntimeException('服务端私钥无效，无法解封载荷');
        }
        $wrapped = base64_decode($keyB64, true);
        if ($wrapped === false || $wrapped === '') {
            throw new RuntimeException('加密信封 key 不是合法 Base64');
        }
        $aesKey = '';
        if (!openssl_private_decrypt($wrapped, $aesKey, $privateKey, OPENSSL_PKCS1_OAEP_PADDING)) {
            throw new RuntimeException('RSA-OAEP 解封 AES 密钥失败');
        }
        if (strlen($aesKey) !== 32) {
            throw new RuntimeException('解出的 AES 密钥长度不是 32 字节');
        }
        $iv = base64_decode($ivB64, true);
        $cipher = base64_decode($dataB64, true);
        $tag = base64_decode($tagB64, true);
        if ($iv === false || $cipher === false || $tag === false) {
            throw new RuntimeException('加密信封 iv/data/tag 不是合法 Base64');
        }
        $plain = openssl_decrypt($cipher, self::ENCRYPT_ALG, $aesKey, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new RuntimeException('AES-256-GCM 解密失败');
        }
        return [$plain, $aesKey];
    }

    /**
     * 用请求里协商的 AES 密钥加密响应，返回信封 JSON。
     */
    public static function encryptEnvelope(string $plain, string $aesKey): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::ENCRYPT_ALG, $aesKey, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('AES-256-GCM 加密失败');
        }
        $outer = [
            'v' => 1,
            'alg' => 'RSA-OAEP-SHA1+A256GCM',
            'iv' => base64_encode($iv),
            'data' => base64_encode($cipher),
            'tag' => base64_encode($tag),
        ];
        return (string)json_encode($outer, JSON_UNESCAPED_SLASHES);
    }
}