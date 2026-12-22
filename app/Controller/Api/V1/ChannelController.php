<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Controller\AbstractController;
use Goletter\Secure\Controller\ChannelController as SecureChannelController;
use Hyperf\HttpServer\Contract\RequestInterface;

/**
 * 加密通道握手入口，实现见 goletter/hyperf-secure。
 *
 * 资源网关只认本类自身声明的方法，因此这里转发到包内控制器。
 */
class ChannelController extends AbstractController
{
    public function __construct(protected SecureChannelController $channel)
    {
    }

    public function handshake()
    {
        return $this->success($this->channel->handshake());
    }

    public function exchange(RequestInterface $request)
    {
        return $this->success($this->channel->exchange($request));
    }
}
