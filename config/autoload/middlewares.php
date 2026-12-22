<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */
return [
    'http' => [
        Goletter\Observability\Middleware\TraceMiddleware::class,
        Goletter\Observability\Middleware\AccessLogMiddleware::class,
        Goletter\Server\Middleware\RateLimitMiddleware::class,
        App\Middleware\CorsMiddleware::class,
        // 加密通道：解密请求 / 加密响应 data（须在 Cors 之后、ResponseFormat 之前）
        Goletter\Secure\Middleware\SecureChannelMiddleware::class,

        Goletter\Server\Middleware\RequestDecryptMiddleware::class,
        Goletter\Server\Middleware\HeaderMiddleware::class,
        Goletter\Server\Middleware\LocaleMiddleware::class,
        Goletter\Server\Middleware\ResponseFormatMiddleware::class,
        // Goletter\Server\Middleware\IdempotencyMiddleware::class,
        Goletter\Server\Middleware\ModelBindingMiddleware::class,
        // 其它项目访问本子模块：向平台校验 Token / 应用凭证
        // App\Middleware\PlatformAuthMiddleware::class,
        // 本模块 Admin：/api/admin/*
        App\Middleware\AuthMiddleWare::class,
        // 加密通道会话首次绑定 门户:用户（须在鉴权之后）
        Goletter\Secure\Middleware\SecureChannelBindMiddleware::class,
    ],
];

