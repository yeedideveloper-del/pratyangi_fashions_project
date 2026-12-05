<?php
declare(strict_types=1);

namespace Pratyangi\Orders;

use Pratyangi\Erp\ErpClient;
use Pratyangi\Erp\ErpException;
use Pratyangi\Erp\ErpNotConfiguredException;
use Pratyangi\Http\ApiException;

/**
 * EP4e/EP4f: returns for the signed-in customer (any sign-in: OTP, email, Google). The order must be this customer's (shop_orders.customer_id);
 * the phone sent to the ERP is that order's own delivery phone, never a form field. Customers only ever see the fixed texts below,
 * never the ERP's own message or an HTTP code.
 */
final class ReturnService
{
    private const REASONS = ['DAMAGED', 'DEFECTIVE', 'WRONG_ITEM'];
    public const MSG_WINDOW = 'The return window for this order has closed. Need help? Contact us on WhatsApp.';
    public const MSG_HELP = 'This order cannot be returned online. Need help? Contact us on WhatsApp.';
    public const MSG_OPEN = 'A return is already open for this item.';
    public const MSG_FAILED = 'We could not send your return request. Please try again in a few minutes.';
    public const STATUS_LABELS = ['REQUESTED' => 'Return requested', 'APPROVED' => 'Return approved', 'RECEIVED' => 'Return received',
        'EXCHANGED' => 'Exchanged', 'REFUNDED' => 'Refunded', 'REJECTED' => 'Return not accepted', 'CLOSED' => 'Return closed'];

    /** @param \Closure(int,string):?StoredOrder $findForCustomer OrderRepo::findForCustomer */
    public function __construct(private \Closure $findForCustomer, private ErpClient $erp) {}

    public static function fromRepo(OrderRepo $orders, ErpClient $erp): self
    {
        return new self(\Closure::fromCallable([$orders, 'findForCustomer']), $erp);
    }

    /** ERP refusal text -> the fixed customer text (anything unknown = the generic one). */
    public static function friendly(string $erpMessage): string
    {
        return match (true) {
            str_contains($erpMessage, 'window') => self::MSG_WINDOW,
            str_contains($erpMessage, 'WhatsApp'), str_contains($erpMessage, 'after delivery') => self::MSG_HELP,
            str_contains($erpMessage, 'open return') => self::MSG_OPEN,
            default => self::MSG_FAILED,
        };
    }

    /** @return array<string,mixed> */
    public function status(int $customerId, string $orderNo): array
    {
        $no = $this->own($customerId, $orderNo)->orderNo;
        try {
            return $this->erp->returnStatus($no);
        } catch (ErpException|ErpNotConfiguredException) {
            throw new ApiException(503, self::MSG_FAILED);
        }
    }

    /**
     * What My Orders shows for a delivered order: 'request' (button), 'open' (+ label of the latest open return) or 'help' (WhatsApp line).
     * @param array<string,mixed> $status from status()
     * @return array{0:string,1:string}
     */
    public static function state(array $status): array
    {
        $open = null;
        foreach (is_array($status['returns'] ?? null) ? $status['returns'] : [] as $r) {
            if (in_array($r['status'] ?? '', ['REQUESTED', 'APPROVED', 'RECEIVED'], true)) {
                $open = $r;
            }
        }
        $free = array_filter(is_array($status['items'] ?? null) ? $status['items'] : [], static fn ($i): bool => empty($i['in_return']));
        return match (true) {
            $open !== null && $free === [] => ['open', self::STATUS_LABELS[$open['status']] . ' (' . $open['return_no'] . ')'],
            ($status['can_request'] ?? false) === true && $free !== [] => ['request', ''],
            $open !== null => ['open', self::STATUS_LABELS[$open['status']] . ' (' . $open['return_no'] . ')'],
            default => ['help', ''],
        };
    }

    /**
     * @param mixed $itemIds from the request body
     * @return array{returnNo:string,status:string}
     */
    public function create(int $customerId, string $orderNo, mixed $itemIds, string $reason, string $note): array
    {
        $order = $this->own($customerId, $orderNo);
        $reason = strtoupper(trim($reason));
        if (!in_array($reason, self::REASONS, true)) {
            throw ApiException::badRequest('Pick a reason: damaged, defective or wrong item.', 'reason');
        }
        if (!is_array($itemIds) || $itemIds === [] || count($itemIds) > 50) {
            throw ApiException::badRequest('Pick at least one item.', 'itemIds');
        }
        $ids = [];
        foreach ($itemIds as $id) {
            if (!is_int($id) || $id <= 0) {
                throw ApiException::badRequest('Pick at least one item.', 'itemIds');
            }
            $ids[] = $id;
        }
        try {
            $r = $this->erp->createReturn($order->orderNo, (string) ($order->shipTo['phone'] ?? ''), array_values(array_unique($ids)), $reason, mb_substr(trim($note), 0, 500));
        } catch (ErpException|ErpNotConfiguredException) {
            throw new ApiException(503, self::MSG_FAILED);
        }
        if (!$r['ok']) {
            throw ApiException::conflict(self::friendly((string) $r['error']));
        }
        return ['returnNo' => (string) $r['returnNo'], 'status' => (string) $r['status']];
    }

    private function own(int $customerId, string $orderNo): StoredOrder
    {
        // the same answer for "not yours" and "no such order": says nothing about other customers' orders
        $o = $customerId > 0 ? ($this->findForCustomer)($customerId, $orderNo) : null;
        if ($o === null) {
            throw ApiException::notFound('Order not found.');
        }
        return $o;
    }
}
