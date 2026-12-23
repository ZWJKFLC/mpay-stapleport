<?php
declare(strict_types=1);

namespace app\common\payment;

use app\common\base\BasePayment;
use app\common\dto\payment\PaymentConfirmation;
use app\common\dto\payment\PaymentRequest;
use app\common\dto\payment\PaymentResult;
use app\common\interface\PaymentInterface;
use app\common\interface\PaymentOrderInterface;
use app\common\sdk\stapleport\Store;
use app\common\util\Money;
use app\exception\PaymentUncertainException;
use app\exception\ReceiptMessageException;
use think\Request;

final class StapleportPayment extends BasePayment implements PaymentInterface
{
    protected array $paymentInfo = [
        'code'=>'stapleport',
        'name'=>'Stapleport Collect',
        'version'=>'0.1.1',
        'pay_types'=>['sp_collect'],
        'description'=>'人民币计价。测试模式只演示，不发货。正式模式仅接受 BSC USDT。',
        'config_schema'=>[[
            'type'=>'input', 'field'=>'treasury', 'title'=>'收款钱包地址',
            'validate'=>['require','regex'=>'/^0x[0-9a-fA-F]{40}$/D'],
            'help'=>'填写自己控制的 EVM 地址，请勿填写私钥或交易所充值地址。',
        ]],
    ];

    public function requiresReceipt(): bool
    {
        return false;
    }

    private function store(): Store
    {
        [, $db, $test] = Store::settings();
        return new Store($db, strtolower(trim((string)$this->getConfig('treasury'))), $test);
    }

    public function pay(PaymentRequest $order, PaymentOrderInterface $access): PaymentResult
    {
        $deadline = strtotime($order->expireAt);
        if ($order->payType !== 'sp_collect' || !preg_match('/^P[0-9]{19}$/D', $order->payNo) || $deadline <= time()) {
            throw new \InvalidArgumentException('支付单无效或已到期');
        }
        try {
            [$origin] = Store::settings();
            $store = $this->store();
            if ($order->isRetry && !$store->transaction($order->payNo)) {
                throw new \RuntimeException();
            }
            $row = $store->order([
                'transactionId'=>$order->payNo, 'currency'=>'CNY', 'total'=>Money::format($order->orderAmount),
                'biz'=>$order->bizNo, 'channel'=>$order->channelId, 'deadline'=>$deadline, 'cents'=>$order->orderAmount
            ], null);
        } catch (\Throwable) {
            throw new PaymentUncertainException('请核对收款配置、汇率和原支付单，勿重复支付');
        }
        return PaymentResult::pending($order->payNo, 'sp_collect', 'stapleport', 'checkout', [
            'pay_page'=>'jump', 'pay_params'=>['url'=>$origin.'/stapleport/checkout/'.$row['key'].'/']
        ], $row['invoice']['id']);
    }

    public function notify(Request|array $payload, array $context, ?PaymentOrderInterface $access): array
    {
        [, , $test] = Store::settings();
        $txn = $context['pay_no'] ?? '';
        $proof = $payload instanceof Request && $payload->isPost() ? $payload->post('proof') : null;
        if ($test || !is_string($proof) || !preg_match('/^[a-f0-9]{64}$/D', $proof)
            || !preg_match('/^P[0-9]{19}$/D', $txn)) {
            throw new ReceiptMessageException('authentication_failed');
        }
        $row = $this->store()->transaction($txn);
        if (!$row || !hash_equals($row['proof'], $proof) || $row['state'] !== 'paid'
            || $row['terms']['channel'] !== (string)($context['channel_id'] ?? '')
            || $row['checked'] <= 0 || $row['checked'] >= min($row['terms']['deadline'], $row['invoice']['expires'])) {
            throw new ReceiptMessageException('authentication_failed');
        }
        $cents = $row['terms']['cents'];
        $id = $row['invoice']['id'];
        return [new PaymentConfirmation(
            $txn, 'sp_collect', $cents, $cents, date('Y-m-d H:i:s', $row['checked']),
            $id, null, null, ['ref'=>$id]
        )];
    }

    public function notifySuccess(): string
    {
        return 'success';
    }

    public function notifyFail(string $message): string
    {
        return 'fail';
    }
}
