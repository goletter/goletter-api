<?php

declare(strict_types=1);

namespace App\Amqp\Queue;

use Goletter\Amqp\Support\AbstractQueueRegistry;

/**
 * 分片队列注册表：消费进程与运维命令共用。
 *
 * 使用 amqp:make-queue 生成队列后会自动往 queues() 追加条目。
 */
final class QueueRegistry extends AbstractQueueRegistry
{
    protected function queues(): array
    {
        return [];
    }
}
