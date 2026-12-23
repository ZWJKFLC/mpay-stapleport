<?php
declare(strict_types=1);

namespace think;

final class Request
{
    public function __construct(private string $proof) {}
    public function isPost(): bool { return true; }
    public function post(string $key): string { return $key === 'proof' ? $this->proof : ''; }
}

namespace app\common\sdk\stapleport;

use app\exception\PaymentUncertainException;
use app\exception\ReceiptMessageException;
use app\service\payment\plugin\PluginDefinition;
use think\Request;

if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/host.php';

final class Quote
{
    public static function fetch(string $currency, string $total): array
    {
        return ['amount'=>'1.00','label'=>$total.' '.$currency];
    }
}

final class Collect
{
    public static string $state = 'pending';
    public static int $creates = 0;
    public int $chain;
    public function __construct(private bool $test)
    {
        $this->chain = $this->test ? 78756 : 56;
    }

    public static function valid_treasury(string $address): bool
    {
        return (bool)preg_match('/^0x[a-f0-9]{40}$/D', $address);
    }

    public function create(string $treasury, string $channel, string $amount): array
    {
        return compact('treasury','channel','amount') + [
            'id'=>'test'.++self::$creates, 'chain'=>$this->chain, 'expires'=>time()+900, 'wallet'=>'0x'.str_repeat('a',40)
        ];
    }

    public function check(array $invoice, ?callable $observed = null): string
    {
        if (self::$state === 'partial-outage') {
            $observed();
            throw new \RuntimeException('One provider unavailable');
        }
        return self::$state;
    }
}

function ok(bool $test): void
{
    if (!$test) throw new \LogicException('Assertion failed');
    $GLOBALS['passed']++;
}

function rejects(callable $action, string $type = ReceiptMessageException::class): void
{
    try {
        $action();
    } catch (\Throwable $e) {
        if (!$e instanceof $type) throw $e;
        ok(true);
        return;
    }
    throw new \LogicException('Accepted invalid input');
}

$passed = 0;
$dir = __DIR__.'/../stapleport-private';
if (!mkdir($dir, 0700)) throw new \RuntimeException('Use a fresh temporary copy');
ok(PluginDefinition::fromPlugin($plugin)->code === 'stapleport');
ok($plugin->getEnabledPayTypes() === ['sp_collect'] && !$plugin->requiresReceipt());
$wallet = '0x'.str_repeat('a', 40);
$plugin->init(['treasury'=>$wallet]);
$no = 'P1234567891234567890';
$other = 'P1234567891234567891';
$expiry = time()+300;
$ctx = ['pay_no'=>$no,'channel_id'=>'1'];
foreach (['test','bsc'] as $mode) {
    file_put_contents($dir.'/settings.php',"<?php return ['mode'=>'$mode','origin'=>'https://pay.example.org'];");
    $file = $dir.'/'.$mode.'.sqlite';
    touch($file);
    $test = $mode === 'test';
    $store = new Store($file, $wallet, $test);
    $result = $plugin->pay(payment($no,$expiry),$access);
    $row = $store->transaction($no);
    ok($result->confirmation === null && $result->presentation['pay_page'] === 'jump');
    ok($result->presentation['pay_params']['url'] === 'https://pay.example.org/stapleport/checkout/'.$row['key'].'/');
    ok($plugin->pay(payment($no,$expiry,666,true),$access)->channelOrderNo === $result->channelOrderNo);
    rejects(fn()=>$plugin->pay(payment($other,$expiry,666,true),$access), PaymentUncertainException::class);
    rejects(fn()=>$plugin->pay(payment($no,$expiry,777),$access), PaymentUncertainException::class);
    rejects(fn()=>$plugin->pay(payment($no,time()-1),$access), \InvalidArgumentException::class);
    rejects(fn()=>$plugin->pay(payment($no,$expiry,666,false,'alipay'),$access), \InvalidArgumentException::class);
    $request = new Request($row['proof']);
    rejects(fn()=>$plugin->notify($request,$ctx,null));
    require __DIR__.'/host-state.php';
    $view = Store::resume($row['key'])->view($row['key'], $host);
    ok(!str_contains(json_encode($view), $row['proof']));
    ok($view['invoice']['expiresAt'] === $expiry*1000);
    $rotated = new Store($file, '0x'.str_repeat('d',40), $test);
    ok($rotated->transaction($no)['invoice']['treasury'] === $wallet);
    ok((new Store($file, '', $test))->transaction($no)['invoice']['treasury'] === $wallet);
    $original = file_get_contents($dir.'/settings.php');
    file_put_contents($dir.'/settings.php', str_replace($mode, $test ? 'bsc' : 'test', $original));
    rejects(fn()=>Store::settings(), \RuntimeException::class);
    file_put_contents($dir.'/settings.php', $original);
    Collect::$state = 'partial-outage';
    rejects(fn()=>$store->view($row['key'], $host), \RuntimeException::class);
    Collect::$state = 'pending';
    ok($store->status($row) === 'confirming');
    ok($store->view($row['key'], $host) === ['state'=>'confirming','test'=>$test]);
    Collect::$state = $test ? 'paid' : 'simulated';
    rejects(fn()=>$store->status($row), \RuntimeException::class);
    $plugin->init(['treasury'=>'0x'.str_repeat('d',40)]);
    Collect::$state = $test ? 'simulated' : 'paid';
    ok($store->status($row) === Collect::$state);
    rejects(fn()=>$plugin->notify(new Request(str_repeat('a',64)),$ctx,null));
    rejects(fn()=>$plugin->notify($request,['channel_id'=>'2']+$ctx,null));
    rejects(fn()=>$plugin->notify($request,['pay_no'=>$other]+$ctx,null));
    rejects(fn()=>$plugin->notify(['proof'=>$row['proof']],$ctx,null));
    if ($test) {
        rejects(fn()=>$plugin->notify($request,$ctx,null));
        ok($store->view($row['key'])['state'] === 'test_paid');
        ok(Store::scan() === 0);
    } else {
        $accepted = $plugin->notify($request,$ctx,null)[0];
        ok($accepted->payNo === $no && $accepted->orderAmount === 666 && $accepted->receivedAmount === 666);
        ok($accepted->channelOrderNo === $result->channelOrderNo);
        ok($plugin->notify($request,$ctx,null)[0] == $accepted);
        $db = new \PDO('sqlite:'.$file);
        $db->exec('UPDATE sp_orders SET checked='.(int)$expiry);
        rejects(fn()=>$plugin->notify($request,$ctx,null));
    }
    $late = $store->order(['transactionId'=>$other,'currency'=>'CNY','total'=>'6.66','deadline'=>time()-1],null);
    ok($store->status($late) === 'review');
    $terms = $late['terms'];
    $terms['transactionId'] = $other.'a';
    $empty = $store->order($terms,null);
    Collect::$state = 'pending';
    ok($store->status($empty) === 'expired');
    $terms['transactionId'] = $other.'b';
    $partial = $store->order($terms,null);
    Collect::$state = 'partial-outage';
    rejects(fn()=>$store->status($partial), \RuntimeException::class);
    Collect::$state = 'pending';
    ok($store->status($partial) === 'review');
    $plugin->init(['treasury'=>$wallet]);
    Collect::$state = 'pending';
}
ok(Collect::$creates === 8);
echo "$passed checks passed\n";
