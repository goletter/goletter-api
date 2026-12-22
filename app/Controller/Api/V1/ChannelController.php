<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Controller\AbstractController;
use App\Middleware\SecureChannelMiddleware;
use App\SecureChannel\Cipher;
use App\SecureChannel\RsaKeyring;
use App\SecureChannel\SecureChannelException;
use App\SecureChannel\Session;
use App\SecureChannel\SessionStore;
use Goletter\Resource\Resource;
use Hyperf\HttpServer\Contract\RequestInterface;

use function Hyperf\Support\env;

/**
 * 加密通道握手：
 * - POST /api/channel/handshake     获取 RSA 公钥
 * - POST /api/channel/exchange      提交 RSA 包裹的 reqKey / resKey，换取 sid
 * - POST /api/channel/echo          联调回显（非生产环境）
 * - POST /api/channel/mock-keys     模拟前端生成 req_key / res_key（非生产环境）
 * - POST /api/channel/mock-encrypt  按 sid 加密明文请求体（非生产环境）
 * - POST /api/channel/mock-decrypt  按 sid 解密响应 data（非生产环境）
 */
class ChannelController extends AbstractController
{
    public function __construct(
        protected RsaKeyring $keyring,
        protected SessionStore $sessions,
    ) {
    }

    public function handshake(): Resource
    {
        return $this->success([
            'key_id' => $this->keyring->keyId(),
            'public_key' => $this->keyring->publicKeyDer(),
            'wrap_alg' => 'RSA-OAEP-SHA1',
            'cipher' => 'AES-256-GCM',
        ]);
    }

    public function exchange(RequestInterface $request): Resource
    {
        $this->validate($request->all(), [
            'key_id' => 'required|string',
            'req_key' => 'required|string',
            'res_key' => 'required|string',
        ]);

        if (! hash_equals($this->keyring->keyId(), (string) $request->input('key_id'))) {
            $this->fail(428, 'Public key rotated, handshake again');
        }

        try {
            $reqKey = $this->keyring->unwrap((string) $request->input('req_key'));
            $resKey = $this->keyring->unwrap((string) $request->input('res_key'));
        } catch (SecureChannelException) {
            $this->fail(400, 'Key unwrap failed');
        }

        if (strlen($reqKey) !== Cipher::KEY_BYTES || strlen($resKey) !== Cipher::KEY_BYTES || hash_equals($reqKey, $resKey)) {
            $this->fail(400, 'reqKey and resKey must be two distinct 32-byte keys');
        }

        $session = $this->sessions->create($reqKey, $resKey);

        return $this->success([
            'sid' => $session->sid,
            'expires_at' => $session->expiresAt,
            'ttl' => $this->sessions->ttl(),
        ]);
    }

    /**
     * 联调用：回显后端解密后的请求与会话状态，响应 data 经 resKey 加密返回。仅非生产环境可用。
     */
    public function echo(RequestInterface $request): Resource
    {
        if (! in_array(env('APP_ENV', 'dev'), ['dev', 'local', 'test', 'testing'], true)) {
            $this->fail(404, 'Not Found');
        }

        $attached = $request->getAttribute(SecureChannelMiddleware::ATTRIBUTE);
        $session = $attached instanceof Session ? $this->sessions->find($attached->sid) : null;

        return $this->success([
            'secure' => $session !== null,
            'sid' => $session?->sid,
            'binding' => $session?->binding,
            'expires_at' => $session?->expiresAt,
            'method' => $request->getMethod(),
            'query' => $request->getQueryParams(),
            'body' => $request->getParsedBody(),
            'server_time' => time(),
        ]);
    }

    /**
     * 联调用：传入 /api/channel/handshake 返回的 public_key，模拟前端生成 req_key / res_key。
     * 仅非生产环境可用。
     */
    public function mockKeys(RequestInterface $request): Resource
    {
        if (! in_array(env('APP_ENV', 'dev'), ['dev', 'local', 'test', 'testing'], true)) {
            $this->fail(404, 'Not Found');
        }

        $this->validate($request->all(), [
            'public_key' => 'required|string',
        ]);

        $rawPublicKey = trim((string) $request->input('public_key'));
        $publicKeyPem = str_contains($rawPublicKey, '-----BEGIN')
            ? str_replace('\n', "\n", $rawPublicKey)
            : "-----BEGIN PUBLIC KEY-----\n" . chunk_split($rawPublicKey, 64, "\n") . "-----END PUBLIC KEY-----\n";

        $pub = openssl_pkey_get_public($publicKeyPem);
        if ($pub === false) {
            $this->fail(400, 'Invalid public_key');
        }

        $reqRaw = random_bytes(Cipher::KEY_BYTES);
        $resRaw = random_bytes(Cipher::KEY_BYTES);

        if (
            ! openssl_public_encrypt($reqRaw, $wrappedReq, $pub, OPENSSL_PKCS1_OAEP_PADDING)
            || ! openssl_public_encrypt($resRaw, $wrappedRes, $pub, OPENSSL_PKCS1_OAEP_PADDING)
        ) {
            $this->fail(500, 'Mock key wrap failed');
        }

        return $this->success([
            'key_id' => RsaKeyring::keyIdFor($publicKeyPem),
            'req_key' => base64_encode($wrappedReq),
            'res_key' => base64_encode($wrappedRes),
            'req_raw' => base64_encode($reqRaw),
            'res_raw' => base64_encode($resRaw),
        ]);
    }

    /**
     * 联调用：按 sid 用会话的 reqKey 加密明文 body，返回可直接发给业务接口的 {iv, ct}。
     * 仅非生产环境可用。
     */
    public function mockEncrypt(RequestInterface $request): Resource
    {
        if (! in_array(env('APP_ENV', 'dev'), ['dev', 'local', 'test', 'testing'], true)) {
            $this->fail(404, 'Not Found');
        }

        $this->validate($request->all(), [
            'sid' => 'required|string',
            'body' => 'required|array',
        ]);

        $session = $this->sessions->find((string) $request->input('sid'));
        if ($session === null) {
            $this->fail(428, 'Session not found or expired');
        }

        return $this->success(
            Cipher::encrypt(
                json_encode($request->input('body'), JSON_UNESCAPED_UNICODE),
                $session->reqKey,
                $session->sid
            )
        );
    }

    /**
     * 联调用：按 sid 用会话的 resKey 解密响应中的 data（{iv, ct}）。
     * 仅非生产环境可用。
     */
    public function mockDecrypt(RequestInterface $request): Resource
    {
        if (! in_array(env('APP_ENV', 'dev'), ['dev', 'local', 'test', 'testing'], true)) {
            $this->fail(404, 'Not Found');
        }

        $this->validate($request->all(), [
            'sid' => 'required|string',
            'iv' => 'required|string',
            'ct' => 'required|string',
        ]);

        $session = $this->sessions->find((string) $request->input('sid'));
        if ($session === null) {
            $this->fail(428, 'Session not found or expired');
        }

        try {
            $plain = Cipher::decrypt(
                (string) $request->input('iv'),
                (string) $request->input('ct'),
                $session->resKey,
                $session->sid
            );
        } catch (SecureChannelException) {
            $this->fail(400, 'Decrypt failed');
        }

        return $this->success(json_decode($plain, true));
    }
}
