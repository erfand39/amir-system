<?php
declare(strict_types=1);

trait RecordsPayments
{
    public function submitTransferReceipt(string $oid, array $d, array $s): array
    {
        $reference = en(txt($d["reference"] ?? "", 5, 100));
        return $this->db->tx(function () use ($oid, $reference, $s) {
            $o = $this->db->lock("SELECT * FROM orders WHERE id=?", [$oid]);
            $this->requireOrderAccess($o, $s);
            $old = $this->db->get("SELECT reference FROM order_transfer_receipts WHERE order_id=?", [$oid]);
            if ($old && $old["reference"] === $reference) {
                return $this->order($oid, $s);
            }
            need($o["payment_method"] === "transfer" && $o["payment_status"] === "unpaid" &&
                in_array($o["status"], ["pending_payment", "confirmed"], true) &&
                ($o["expires_at"] === null || $o["expires_at"] > dt()), "مهلت ثبت رسید این سفارش پایان یافته یا وضعیت آن تغییر کرده است.", 409);
            if ($old) {
                $this->db->run("UPDATE order_transfer_receipts SET reference=?,submitted_at=? WHERE order_id=?", [$reference, dt(), $oid]);
            } else {
                $this->db->run("INSERT INTO order_transfer_receipts(order_id,reference,submitted_at) VALUES(?,?,?)", [$oid, $reference, dt()]);
                $this->db->run("UPDATE orders SET expires_at=?,updated_at=? WHERE id=?", [later(86400), dt(), $oid]);
            }
            $this->audit($s["user"] ?? null, "payment.transfer_submitted", $oid);
            return $this->order($oid, $s);
        });
    }
    public function ledger(
        string $oid,
        string $event,
        string $description,
        int $amount,
        bool $refund = false,
    ): void {
        need($amount > 0);
        if (
            $this->db->get("SELECT id FROM ledger_entries WHERE event_key=?", [
                $event,
            ])
        ) {
            return;
        }
        $id = uid("ledger-");
        $this->db->run(
            "INSERT INTO ledger_entries(id,order_id,event_key,description,created_at) VALUES(?,?,?,?,?)",
            [$id, $oid, $event, $description, dt()],
        );
        $this->db->run(
            "INSERT INTO ledger_lines(id,entry_id,account,debit,credit) VALUES(?,?,?,?,?)",
            [uid("line-"), $id, $refund ? "sales_returns" : "cash", $amount, 0],
        );
        $this->db->run(
            "INSERT INTO ledger_lines(id,entry_id,account,debit,credit) VALUES(?,?,?,?,?)",
            [uid("line-"), $id, $refund ? "cash" : "sales", 0, $amount],
        );
        $s = $this->db->get(
            "SELECT SUM(debit) debit,SUM(credit) credit FROM ledger_lines WHERE entry_id=?",
            [$id],
        );
        need(
            (int) $s["debit"] === (int) $s["credit"],
            "سند مالی نامتوازن است.",
            500,
        );
    }
    public function recordPayment(string $oid, array $d, array $s): array
    {
        $actor = $this->admin($s, true);
        $ref = en(txt($d["reference"] ?? "", 5, 100));
        return $this->db->tx(function () use ($oid, $ref, $s, $actor) {
            $o = $this->db->lock("SELECT * FROM orders WHERE id=?", [$oid]);
            need($o, "سفارش پیدا نشد.", 404);
            need(
                $o["payment_method"] !== "online",
                "پرداخت آنلاین فقط با تأیید درگاه ثبت می‌شود.",
            );
            need(
                $o["payment_method"] === "transfer" || !in_array($o["status"], ["cancelled", "expired"], true),
                "سفارش بسته شده است.",
                409,
            );
            if ($o["payment_status"] === "paid") {
                $prev = $this->db->get(
                    "SELECT reference FROM payments WHERE order_id=? AND status='paid'",
                    [$oid],
                );
                need(
                    $prev && $prev["reference"] === $ref,
                    "پرداخت با مرجع دیگری ثبت شده است.",
                    409,
                );
                return $this->order($oid, $s, true);
            }
            need($o["payment_status"] === "unpaid", "سفارش قابل دریافت مجدد نیست.", 409);
            need($o["payment_method"] !== "cod" || $o["expires_at"] === null || $o["expires_at"] > dt(),
                "مهلت رزرو این سفارش پرداخت در محل پایان یافته است.", 409);
            if (!$o["stock_released"] && $o["expires_at"] !== null && $o["expires_at"] <= dt()) {
                $this->cancelLockedOrder($o, "expired", null);
                $o["stock_released"] = 1;
            }
            $next = $o["stock_released"] ? "payment_review" :
                ($o["status"] === "pending_payment" ? "confirmed" : $o["status"]);
            need(
                !$this->db->get("SELECT id FROM payments WHERE reference=?", [
                    $ref,
                ]),
                "مرجع پرداخت قبلاً ثبت شده است.",
                409,
            );
            $this->db->run(
                "INSERT INTO payments(id,order_id,reference,amount,status,method,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)",
                [
                    uid("pay-"),
                    $oid,
                    $ref,
                    $o["total_amount"],
                    "paid",
                    $o["payment_method"],
                    dt(),
                    dt(),
                ],
            );
            $this->db->run(
                "UPDATE orders SET payment_status='paid',status=?,updated_at=? WHERE id=?",
                [$next, dt(), $oid],
            );
            $this->ledger(
                $oid,
                "paid:" . $oid,
                "دریافت تأییدشده سفارش",
                (int) $o["total_amount"],
            );
            $this->audit($actor, "payment.manual", $oid, [
                "reference" => $ref,
                "amount" => $o["total_amount"],
                "late" => $next === "payment_review",
            ]);
            return $this->order($oid, $s, true);
        });
    }
}
