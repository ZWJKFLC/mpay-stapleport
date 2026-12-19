<?php
declare(strict_types=1);

use app\common\interface\PaymentOrderInterface;
use app\common\payment\StapleportPayment;
use app\common\dto\payment\PaymentRequest;

if (PHP_SAPI !== 'cli') exit;
date_default_timezone_set('Asia/Shanghai');
spl_autoload_register(static function (string $class) {
    if (!str_starts_with($class, 'app\\')) return;
    foreach ([dirname(__DIR__), getenv('MPAY_ROOT')] as $root) {
        $file = $root.'/'.str_replace('\\', '/', $class).'.php';
        if (is_file($file)) {
            require $file;
            return;
        }
    }
});
$plugin = new StapleportPayment();
$access = new class implements PaymentOrderInterface {
    public function prepare(callable $allocate): array { throw new LogicException(); }
    public function savePluginData(array $data): void { throw new LogicException(); }
    public function receiptCandidates(int $amount, string $paidAt, ?string $paidUntil = null): iterable { return []; }
    public function successfulForEvent(string $eventKey): ?array { return null; }
};
function payment(string $no, int $expires, int $amount = 666, bool $retry = false, string $type = 'sp_collect'): PaymentRequest
{
    return new PaymentRequest($no,'biz','1',$type,$amount,'Test',date('Y-m-d H:i:s',$expires),
        'https://pay.example.org/api/pay/'.$no.'/notify','https://pay.example.org/',null,'pc','page',[],[],$retry);
}
