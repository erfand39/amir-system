<?php
declare(strict_types=1);

trait HandlesReturns
{
    private function hasItemReturns(string $oid): bool
    {
        return (bool)$this->db->get(
            "SELECT r.id FROM order_item_returns r JOIN order_items i ON i.id=r.order_item_id WHERE i.order_id=? LIMIT 1",
            [$oid],
        );
    }

    private function refundedAmount(string $oid): int
    {
        return (int)$this->db->get(
            "SELECT COALESCE(SUM(amount),0) n FROM payments WHERE order_id=? AND method='refund'",
            [$oid],
        )["n"];
    }

    public function refund(string $oid, array $d, array $s): array
    {
        $actor = $this->admin($s, true);
        $ref = en(txt($d["reference"] ?? "", 5, 100));
        need(
            ($d["confirmed"] ?? false) === true,
            "برگشت فقط پس از بازپرداخت واقعی قابل ثبت است.",
        );
        return $this->db->tx(function () use ($oid, $d, $s, $actor, $ref) {
            $o = $this->db->lock("SELECT * FROM orders WHERE id=?", [$oid]);
            need($o, "سفارش پیدا نشد.", 404);
            if ($o["payment_status"] === "refunded") {
                $prior = $this->db->get(
                    "SELECT p.reference,p.amount FROM payments p LEFT JOIN order_item_returns r ON r.refund_payment_id=p.id
                     WHERE p.order_id=? AND p.method='refund' AND r.id IS NULL",
                    [$oid],
                );
                need(
                    $prior && $prior["reference"] === $ref && (!isset($d["amount"]) || integer_value($d["amount"]) === (int)$prior["amount"]),
                    "برگشت با مرجع دیگری قبلاً ثبت شده است.",
                    409,
                );
                return $this->order($oid, $s, true);
            }
            need(
                $o["payment_status"] === "paid",
                "فقط وجه دریافت‌شده قابل برگشت است.",
                409,
            );
            $itemized = $this->hasItemReturns($oid);
            $balance = (int)$o["total_amount"] - $this->refundedAmount($oid);
            need($balance > 0 && (!$itemized || empty($d["restock"])) &&
                ((!$itemized && !isset($d["amount"])) || integer_value($d["amount"] ?? 0) === $balance),
                "مانده بازپرداخت را دوباره بررسی کنید. انبار مرجوعی اقلام جداگانه ثبت می‌شود.", 409);
            need(
                !$this->db->get("SELECT id FROM payments WHERE reference=?", [
                    $ref,
                ]),
                "مرجع تکراری است.",
                409,
            );
            $this->db->run(
                "INSERT INTO payments(id,order_id,reference,amount,status,method,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)",
                [
                    uid("refund-"),
                    $oid,
                    $ref,
                    $balance,
                    "refunded",
                    "refund",
                    dt(),
                    dt(),
                ],
            );
            $restock = !$itemized && !$o["stock_released"] &&
                (!in_array($o["status"], ["shipped", "delivered"], true) || ($d["restock"] ?? false) === true);
            if ($restock) {
                $this->release($o, "refund_returned", $actor);
            }
            $this->db->run(
                "UPDATE orders SET payment_status='refunded',status='refunded',updated_at=? WHERE id=?",
                [dt(), $oid],
            );
            $this->ledger(
                $oid,
                "refund:" . $oid,
                "برگشت وجه تأییدشده",
                $balance,
                true,
            );
            $this->audit($actor, "payment.refunded", $oid, [
                "reference" => $ref,
                "restock" => $restock, "amount" => $balance,
            ]);
            return $this->order($oid, $s, true);
        });
    }
    public function receiveReturn(string $oid, array $d, array $s): array
    {
        $actor = $this->admin($s);
        need(($d["confirmed"] ?? false) === true, "دریافت و بررسی همه اقلام را تأیید کنید.");
        return $this->db->tx(function () use ($oid, $s, $actor) {
            $o = $this->db->lock("SELECT * FROM orders WHERE id=?", [$oid]);
            need($o, "سفارش پیدا نشد.", 404);
            need($o["status"] === "refunded", "ثبت مرجوعی برای این سفارش مجاز نیست.", 409);
            need(!$this->hasItemReturns($oid), "دریافت انبار را برای هر قلم جداگانه ثبت کنید.", 409);
            if (!$o["stock_released"]) {
                $this->release($o, "refund_returned", $actor);
                $this->db->run("UPDATE orders SET updated_at=? WHERE id=?", [dt(), $oid]);
                $this->audit($actor, "order.return_received", $oid);
            }
            return $this->order($oid, $s, true);
        });
    }

    public function itemReturn(string $oid, string $operation, array $data, array $session): array
    {
        $actor = $this->admin($session, $operation === "refund-item-return");
        $id = txt($data["return_id"] ?? "", 16, 64);
        need(preg_match('/^[A-Za-z0-9_-]+$/D', $id), "شناسه مرجوعی معتبر نیست.");
        return $this->db->tx(function () use ($oid, $operation, $data, $session, $actor, $id) {
            $order = $this->db->lock("SELECT * FROM orders WHERE id=?", [$oid]);
            need($order, "سفارش پیدا نشد.", 404);
            $paid = $order["status"] === "delivered" && $order["payment_status"] === "paid";
            $settled = $order["status"] === "refunded" && $this->hasItemReturns($oid);
            need(($paid || $settled) && !$order["stock_released"],
                "مرجوعی قلم فقط برای سفارش تحویل‌شده و پرداخت‌شده قابل ثبت است.", 409);
            $case = $this->db->get(
                "SELECT r.*,i.product_id,i.qty ordered_quantity,i.line_total
                 FROM order_item_returns r JOIN order_items i ON i.id=r.order_item_id
                 WHERE r.id=? AND i.order_id=?", [$id, $oid],
            );
            if ($operation === "create-item-return") {
                $item = txt($data["item_id"] ?? "", 1, 100);
                $quantity = integer_value($data["quantity"] ?? null, 1, 1000000);
                $reason = txt($data["reason"] ?? "", 2, 500);
                if ($case) {
                    need($case["order_item_id"] === $item && (int)$case["quantity"] === $quantity && $case["reason"] === $reason,
                        "این شناسه برای مرجوعی دیگری ثبت شده است.", 409);
                    return $this->order($oid, $session, true);
                }
                $line = $this->db->get("SELECT qty FROM order_items WHERE id=? AND order_id=?", [$item, $oid]);
                need($line, "قلم سفارش پیدا نشد.", 404);
                $reserved = (int)$this->db->get(
                    "SELECT COALESCE(SUM(quantity),0) n FROM order_item_returns WHERE order_item_id=?", [$item],
                )["n"];
                need($reserved + $quantity <= (int)$line["qty"], "تعداد مرجوعی از تعداد خرید بیشتر است.", 409);
                $this->db->run("INSERT INTO order_item_returns(id,order_item_id,quantity,reason,created_at) VALUES(?,?,?,?,?)",
                    [$id, $item, $quantity, $reason, dt()]);
            } else {
                need($case, "مرجوعی پیدا نشد.", 404);
                if ($operation === "receive-item-return") {
                    $condition = $data["condition"] ?? "";
                    need(in_array($condition, ["sellable", "damaged"], true), "وضعیت سلامت کالا را مشخص کنید.");
                    if ($case["received_at"] !== null) {
                        need($case["item_condition"] === $condition, "وضعیت دریافت قبلاً ثبت شده است.", 409);
                        return $this->order($oid, $session, true);
                    }
                    if ($condition === "sellable") {
                        $product = $this->db->lock("SELECT stock FROM products WHERE id=?", [$case["product_id"]]);
                        $balance = (int)$product["stock"] + (int)$case["quantity"];
                        need($balance <= 2147483647, "موجودی از سقف قابل ثبت بیشتر است.", 409);
                        $this->db->run("UPDATE products SET stock=?,version=version+1,updated_at=? WHERE id=?",
                            [$balance, dt(), $case["product_id"]]);
                        $this->movement($case["product_id"], (int)$case["quantity"], $balance,
                            "item_returned", "item-return:" . $id, $oid, $actor);
                    }
                    $this->db->run("UPDATE order_item_returns SET item_condition=?,received_at=? WHERE id=?",
                        [$condition, dt(), $id]);
                } elseif ($operation === "refund-item-return") {
                    if (!$this->recordItemRefund($order, $case, $data, $actor)) {
                        return $this->order($oid, $session, true);
                    }
                } else {
                    throw new HttpError("عملیات پشتیبانی نمی‌شود.", 404);
                }
            }
            $this->audit($actor, $operation, $oid, ["return_id" => $id]);
            return $this->order($oid, $session, true);
        });
    }

    private function recordItemRefund(array $order, array $case, array $data, array $actor): bool
    {
        need($case["received_at"] !== null && ($data["confirmed"] ?? false) === true,
            "پس از دریافت کالا، بازپرداخت واقعی را تأیید کنید.", 409);
        $amount = integer_value($data["amount"] ?? null, 1);
        $reference = en(txt($data["reference"] ?? "", 5, 100));
        if ($case["refund_payment_id"]) {
            $prior = $this->db->get("SELECT amount,reference FROM payments WHERE id=?", [$case["refund_payment_id"]]);
            need($prior && (int)$prior["amount"] === $amount && $prior["reference"] === $reference,
                "بازپرداخت قبلاً با اطلاعات دیگری ثبت شده است.", 409);
            return false;
        }
        $totalPreviouslyRefunded = $this->refundedAmount($order["id"]);
        need(!$this->db->get("SELECT id FROM payments WHERE reference=?", [$reference]), "مرجع تکراری است.", 409);
        $lineLimit = intdiv((int)$case["line_total"] * (int)$case["quantity"], (int)$case["ordered_quantity"]);
        $max = min((int)$order["subtotal"] - (int)$order["coupon_amount"], (int)$order["total_amount"]);
        need($amount <= $lineLimit && $totalPreviouslyRefunded + $amount <= $max,
            "مبلغ بیشتر از سقف بازپرداخت قلم یا مانده سفارش است.", 409);
        $payment = uid("refund-");
        $this->db->run(
            "INSERT INTO payments(id,order_id,reference,amount,status,method,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)",
            [$payment, $order["id"], $reference, $amount, "refunded", "refund", dt(), dt()],
        );
        $this->db->run("UPDATE order_item_returns SET refund_payment_id=? WHERE id=?", [$payment, $case["id"]]);
        $this->ledger($order["id"], "item-refund:" . $case["id"], "برگشت وجه قلم سفارش", $amount, true);
        if ($totalPreviouslyRefunded + $amount === (int)$order["total_amount"]) {
            $this->db->run("UPDATE orders SET payment_status='refunded',status='refunded',updated_at=? WHERE id=?",
                [dt(), $order["id"]]);
            $this->audit($actor, "payment.refunded", $order["id"], [
                "reference" => $reference, "amount" => $amount, "restock" => false,
            ]);
        }
        return true;
    }
}
