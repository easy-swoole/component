# EasySwoole Component 3.x

Component 提供容器、依赖注入、事件、协程工具、共享内存和定时器。自定义进程已迁至独立的 `easyswoole/process` 包。

## 运行与测试

需要 PHP `^8.2` 和 Swoole `>= 6.2.0`。仅在使用 MessagePack 序列化时需要 `ext-msgpack`。

在本分支源码目录安装开发依赖并运行测试。

```bash
composer install
composer test
```

以下示例均假设已加载 `vendor/autoload.php`。协程示例使用 `Swoole\Coroutine\run` 创建独立运行环境。在已有协程中直接执行回调内的代码即可。

## 容器和事件

### Container

简单的键值容器。

```php
use EasySwoole\Component\Container\Container;

$container = new Container(['name', 'logger']); // null 表示不限制键名
$container->set('name', 'demo');
echo $container->get('name');

$all = $container->all();
$container->delete('name');
$container->clear();
```

当设置的键不在 `allowKeys` 中时，`set()` 返回 `false`。成功时返回容器实例。

### MultiContainer

一个键可以保存多个值。

```php
use EasySwoole\Component\Container\MultiContainer;

$container = new MultiContainer();
$container->add('middleware', 'auth');
$container->add('middleware', 'trace');
$items = $container->get('middleware'); // ['auth', 'trace']
$container->set('middleware', 'cors');  // 覆盖为 ['cors']
```

### Di

`set()` 直接保存值、对象和 callable。传入类名时，首次读取才会实例化并缓存。未传构造参数时，容器按类名查找对象依赖，其他参数按参数名查找，缺失时尝试默认值或允许的 `null`。

```php
use EasySwoole\Component\Container\Di;

$di = new Di();
$di->set('config', ['debug' => true]);
$di->set('start', DateTimeImmutable::class, '2026-01-01');
$di->alias('startedAt', 'start');
$di->factory('request', static fn (Di $di) => (object) $di->get('config'));
$di->singleton('cache', static fn () => new ArrayObject());
$start = $di->get('startedAt');
```

`factory()` 注册的工厂每次读取都会执行，`singleton()` 只缓存首次成功的结果。两个工厂都接收当前容器。共享工厂尚未完成时再次解析同一服务会抛出 `LogicException`。`setOnKeyMiss()` 设置未命中回调，`clear()` 会清空值、工厂、别名和未命中回调。

### Event

一个事件只保存一个 callable。

```php
use EasySwoole\Component\Event\Event;

$events = new Event();
$events->set('created', fn (int $id) => "created:{$id}");
$result = $events->hook('created', 1001);
```

传入非 callable 时 `set()` 返回 `false`。事件不存在时 `hook()` 返回 `null`。

### MultiEvent

一个事件可以注册多个 callable，并按注册顺序执行。

```php
use EasySwoole\Component\Event\MultiEvent;

$events = new MultiEvent();
$events->add('saved', fn (int $id) => "log:{$id}");
$events->add('saved', fn (int $id) => "notify:{$id}");
$results = $events->hook('saved', 1001);
```

`set()` 会覆盖该事件已有的监听器，`add()` 会追加监听器。监听器抛出的异常会继续向上传递。

## 单例和协程上下文

### Singleton

为类提供进程内单例。首次调用 `getInstance()` 时传入的参数用于构造实例，后续调用不会重新构造。

```php
use EasySwoole\Component\Singleton;

class ConfigCenter
{
    use Singleton;

    public function __construct(public array $config = []) {}
}

$config = ConfigCenter::getInstance(['debug' => true]);
```

单例只在当前 PHP 进程内有效，多个 Worker/子进程之间不共享实例。与进程绑定的资源（例如数据库连接和 Socket）应在进程创建完成后初始化。

### CoroutineSingleton

在 Swoole 原生协程上下文中保存实例，同一协程内返回同一实例，不同协程互相隔离。协程结束时会自动清理。

```php
use EasySwoole\Component\Coroutine\CoroutineSingleton;

class RequestScope
{
    use CoroutineSingleton;
    public array $data = [];
}

Swoole\Coroutine\run(function () {
    RequestScope::getInstance()->data['requestId'] = 'req-1';
});
```

在非协程环境中，协程 ID 通常为 `-1`，此时实例不会被自动清理，可调用 `destroy()` 手动销毁。

### Context

按协程保存上下文数据，适合保存请求 ID、用户信息等协程局部状态。当前协程结束时自动销毁上下文。

```php
use EasySwoole\Component\Coroutine\Context;

Swoole\Coroutine\run(function () {
    $context = Context::getInstance();
    $context->set('requestId', 'req-1001');
    echo $context->get('requestId');
    $data = $context->getContextArray();
    $context->unset('requestId');
});
```

这些方法也能接收指定协程 ID。常规业务建议使用默认的当前协程，避免误操作其他协程的上下文。

`destroy()` 删除指定协程在当前 `Context` 实例中的数据，`destroyAll()` 清空该实例的全部数据。它们保留其他实例和业务直接写入原生上下文的内容。

## 协程并发

### ChannelLock

基于容量为 1 的 Channel 实现协程锁，并支持同一协程内重复加锁。

```php
use EasySwoole\Component\Coroutine\ChannelLock;

Swoole\Coroutine\run(function () {
    $lock = ChannelLock::getInstance();
    if ($lock->deferLock('order:1001', 1.0)) {
        // 协程退出时自动释放锁
    }
});
```

锁的作用域是当前进程。持有者重复加锁只需解锁一次，其他协程无法解锁。同一次持锁期间，重复调用 `deferLock()` 只注册一次延迟释放。也可以先调用 `lock()`，再调用 `deferLock()`。手动管理锁时请在 `finally` 中释放。

### WaitGroup

`EasySwoole\Component\Coroutine\WaitGroup` 用于等待一批任务完成。`add($callback)` 只登记回调，`start()` 为每个回调创建协程。省略 `start()` 时，`wait()` 会自动启动这批任务。

```php
use EasySwoole\Component\Coroutine\WaitGroup;
use Swoole\Coroutine;

Coroutine\run(function () {
    $group = new WaitGroup();
    $group->add(static fn () => Coroutine::sleep(0.01));
    $group->add(static fn () => Coroutine::sleep(0.02));
    $group->start();

    $completed = $group->wait(1.0);
    $finished = $group->successNum(); // 等待期间确认完成的任务数
    $pending = $group->count();       // 尚未完成的任务数
});
```

- 回调协程执行完业务 `defer` 后，组件自动调用 `done()`。无参数的 `add()` 登记手动任务，启动后由调用者为每个手动任务调用一次 `done()`。
- 每个实例只处理一批任务。启动后不能继续添加任务，`start()` 和 `wait()` 各最多调用一次。
- `wait()` 默认等待 15 秒，传入 `null` 或非正数表示不限时。全部完成返回 `true`，超时返回 `false`。超时后任务可以继续执行，`count()` 会随之更新，`successNum()` 保留等待结束时的计数。
- 构造参数 `size` 设置内部通知通道的初始容量。需要限制并发数或按任务名收集结果时，请使用 `Parallel`。

### Parallel

已知所有任务时，使用 `Parallel` 限制同时执行的任务数。每个任务在独立协程中运行，同名任务在启动前可以覆盖。

```php
use EasySwoole\Component\Coroutine\Parallel;
use Swoole\Coroutine;

Coroutine\run(function () {
    $tasks = new Parallel(concurrency: 2);
    $tasks->add('user', static function () {
        Coroutine::sleep(0.01);
        return ['id' => 42];
    });
    $tasks->add('enabled', static fn () => false);
    $results = $tasks->wait(1.0);
    // ['user' => ['id' => 42], 'enabled' => false]
});
```

任务协程执行完业务 `defer` 后才释放并发名额。`wait()` 按注册顺序返回结果，等待期间收到的任务异常会在调用协程中重新抛出。

超时会停止派发，只返回期限内完成清理的任务结果，`timedOut()` 返回 `true`。等待协程被取消时也会停止派发并返回已有结果，此时 `timedOut()` 返回 `false`。两种情况下已启动的任务都可以继续执行。

### Pipeline

`Pipeline` 通过组件的 `WaitGroup` 统一启动和等待一个生产者及固定数量的消费者。队列容量限制等待处理的任务数，队列满时生产者会等待。`run()` 默认不限时。

```php
use EasySwoole\Component\Coroutine\Pipeline;
use Swoole\Coroutine;

Coroutine\run(function () {
    $jobs = [0, false, '', [], 42];
    $pipe = new Pipeline(concurrency: 2, capacity: 4);
    $pipe->producer(static function () use (&$jobs) {
        return array_shift($jobs);
    });
    $pipe->consumer(static function (mixed $job) {
        Coroutine::sleep(0.01);
        var_dump($job);
    });
    $completed = $pipe->run(1.0);
});
```

- 生产者返回 `null` 表示结束。`false`、`0`、空字符串和空数组均会交给消费者。
- 正常结束时，`run()` 等待队列排空、生产者和消费者协程完成 `defer` 后返回 `true`。同一个消费者协程会处理多笔任务，单笔任务的资源请在该回调的 `finally` 中释放。
- `interrupt()` 停止调度，丢弃尚未开始的任务，等待在途回调完成后 `run()` 返回 `false`。生产或消费异常也会停止调度，清理后向调用者抛出首个异常。
- 超时会结束等待，已进入的业务回调及其清理逻辑可继续运行。业务回调中的阻塞操作需要自行设置超时。

`Parallel` 和 `Pipeline` 实例均只能运行一次。超时单位为秒，省略或传入非正数表示不限时。协程调度无法抢占阻塞的业务代码。

## 共享内存

### AtomicManager

管理命名的 `Swoole\Atomic` 和 `Swoole\Atomic\Long`。

```php
use EasySwoole\Component\SharedMemory\AtomicManager;

$manager = AtomicManager::getInstance();
$manager->add('request-count', 0);
$manager->get('request-count')?->add(1);

$manager->addLong('bytes', 0);
$manager->getLong('bytes')?->add(1024);
```

应在创建 Worker/子进程之前初始化，使底层共享内存能被派生进程继承。重复添加同名项不会覆盖原对象。

### TableManager

管理命名的 `Swoole\Table`。

```php
use EasySwoole\Component\SharedMemory\TableManager;
use Swoole\Table;

$manager = TableManager::getInstance();
$manager->add('users', [
    'name' => ['type' => Table::TYPE_STRING, 'size' => 64],
    'score' => ['type' => Table::TYPE_INT, 'size' => 8],
], 1024);

$table = $manager->get('users');
$table?->set('1001', ['name' => 'Alice', 'score' => 10]);
$manager->del('users');
```

跨进程使用的 Table 应在创建子进程前完成 `add()`。`del()` 会销毁底层 Table，请确保其他代码不再持有或使用它。

### TableStorage

`TableStorage` 在 `Swoole\Table` 上增加序列化能力，可直接跨进程存取数组、标量等结构化数据。

```php
use EasySwoole\Component\SharedMemory\TableStorage;
use Swoole\Process;

// 必须在 fork 子进程或启动 Swoole Server 之前创建共享表。
$shm = new TableStorage(
    maxRows: 64,
    serializer: TableStorage::SERIALIZER_PHP,
    columnSize: 1024
);

$process = new Process(function () use ($shm) {
    $shm->set('worker-status', [
        'pid' => getmypid(),
        'status' => 'ready',
    ]);
});

$process->start();
Process::wait();

$status = $shm->get('worker-status');
$exists = $shm->exists('worker-status');
$shm->delete('worker-status');
$shm->clear();
```

默认使用 PHP 序列化，请只读取可信进程写入的数据。`SERIALIZER_JSON` 会把对象读为关联数组。使用 `SERIALIZER_MSGPACK` 请安装 `ext-msgpack`。

构造时不检测序列化类型和扩展。实际编解码时，未知类型由 PHP 抛出 `UnhandledMatchError`，缺少 MessagePack 函数会触发原生 `Error`。序列化后的数据超过 `columnSize` 时，`set()` 会抛出 `LengthException`。

键不存在与存储值为 `null` 时，`get()` 都返回 `null`，可用 `exists()` 区分。`clear()` 按键逐行删除并保留表本身，并发写入期间不保证原子性。

## Timer

```php
use EasySwoole\Component\Timer;
use Swoole\Coroutine;

Coroutine\run(function () {
    $timers = new Timer();
    $timers->loop(10, static function (int $id) {
        echo "tick $id\n";
    }, 'heartbeat');
    $timers->after(35, static fn () => $timers->clear('heartbeat'));
});
```

时间单位为毫秒。`loop()` 创建循环定时器，同名注册会替换之前的定时器。`after()` 创建一次性定时器。`clear()` 的整数参数表示 ID，字符串表示名称，整数名称请使用 `clearByName()`。

`list()` 和 `clearAll()` 使用当前实例的注册记录。请通过创建定时器的 `Timer` 实例清理，直接调用原生 `Swoole\Timer::clear()` 会留下旧记录。跨事件循环复用实例前，请在原事件循环中清理剩余定时器。

## License

[Apache-2.0](LICENSE)
