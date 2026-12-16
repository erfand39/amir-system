<?php
declare(strict_types=1);

final class SmsService
{
    public readonly SmsGateway $gateway;
    private ?bool $installed = null;

    public function __construct(private DB $db, private array $config, ?Closure $transport = null)
    {
        $this->gateway = new SmsGateway($config, $transport);
    }

    public function installed(): bool
    {
        if ($this->installed === null) {
            try {
                $this->db->get("SELECT c.digest, o.seq FROM sms_codes c, sms_outbox o WHERE 1=0");
                $this->installed = true;
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) != 1146 && !str_contains($e->getMessage(), "no such table")) {
                    throw $e;
                }
                $this->installed = false;
            }
        }
        return $this->installed;
    }

    public function authReady(): bool
    {
        return $this->config["auth"] && strlen($this->config["secret"]) >= 32
            && $this->gateway->configured() && $this->installed();
    }

    public function revokeCodes(string $phone): void
    {
        if ($this->installed()) {
            $this->db->run("DELETE FROM sms_codes WHERE id IN (?,?,?)", array_map(
                fn($purpose) => hash("sha256", "$phone:$purpose"), ["login", "reset", "register"],
            ));
        }
    }

    private const MESSAGES = [
        "created" => "ثبت شد",
        "paid" => "پرداخت شد",
        "payment_review" => "برای بررسی پرداخت به پشتیبانی ارجاع شد",
        "processing" => "در حال آماده‌سازی است",
        "shipped" => "ارسال شد",
        "delivered" => "تحویل شد",
        "cancelled" => "لغو شد",
        "expired" => "به پایان مهلت رزرو رسید",
        "refunded" => "بازپرداخت شد",
    ];

    // Runs in the same transaction as the corresponding order event. No network I/O.
    public function record(string $action, string $order, array $details): void
    {
        if (!$this->config["orders"]) {
            return;
        }
        $event = match ($action) {
            "order.created" => "created",
            "order.status" => $details["to"] ?? "",
            "payment.verified", "payment.manual" => !empty($details["late"]) ? "payment_review" : "paid",
            "payment.refunded" => "refunded",
            default => "",
        };
        if (!isset(self::MESSAGES[$event]) || !$this->installed()) {
            return;
        }
        $id = hash("sha256", "$order:$event");
        if (!$this->db->get("SELECT id FROM sms_outbox WHERE id=?", [$id])) {
            $this->db->run("INSERT INTO sms_outbox(id,order_id,event_name,due_at,created_at) VALUES(?,?,?,?,?)",
                [$id, $order, $event, dt(), dt()]);
        }
    }

    private function claim(): ?array
    {
        return $this->db->tx(function () {
            $row = $this->db->lock(
                "SELECT o.* FROM sms_outbox o WHERE o.status IN ('pending','sending') AND o.due_at<=?
                 AND NOT EXISTS (SELECT 1 FROM sms_outbox prev WHERE prev.order_id=o.order_id
                    AND prev.seq<o.seq AND prev.status IN ('pending','sending'))
                 ORDER BY o.seq LIMIT 1", [dt()]);
            if (!$row) {
                return null;
            }
            $this->db->run("UPDATE sms_outbox SET status='sending',attempts=attempts+1,due_at=? WHERE id=?",
                [later(120), $row["id"]]);
            return $row;
        });
    }

    private function deliver(array $row): bool
    {
        $event = $row["event_name"];
        $order = $this->db->get(
            "SELECT o.mobile,o.tracking_code,s.carrier,s.tracking_code parcel
             FROM orders o LEFT JOIN order_shipments s ON s.order_id=o.id WHERE o.id=?", [$row["order_id"]]);
        $vars = ["order" => $order["tracking_code"]];
        $message = "امیر سیستم\nسفارش " . $vars["order"] . " " . self::MESSAGES[$event] . ".";
        if ($event === "shipped" && $order["parcel"]) {
            $vars["carrier"] = $order["carrier"];
            $vars["tracking"] = $order["parcel"];
            $message .= "\n" . $vars["carrier"] . "، کد رهگیری " . $vars["tracking"];
        }
        return $this->gateway->send($row["id"], "order.$event", $order["mobile"], $vars, $message);
    }

    public function drain(int $limit = 25): int
    {
        if (!$this->config["orders"] || !$this->gateway->configured() || !$this->installed()) {
            return 0;
        }
        // A worker that exited during the last attempt must not retry indefinitely.
        $this->db->run(
            "UPDATE sms_outbox SET status='failed' WHERE status IN ('pending','sending')
             AND (created_at<? OR (attempts>=4 AND due_at<=?))",
            [later(-86400), dt()],
        );
        $accepted = 0;
        $until = time() + 45;
        for ($i = 0; $i < $limit && time() < $until && ($row = $this->claim()); $i++) {
            try {
                $ok = $this->deliver($row);
            } catch (Throwable $e) {
                $ok = false;
            }
            $attempt = (int) $row["attempts"] + 1;
            $status = $ok ? "accepted" : ($attempt >= 4 ? "failed" : "pending");
            $delay = [1 => 60, 2 => 300, 3 => 900][$attempt] ?? 0;
            $this->db->run("UPDATE sms_outbox SET status=?,due_at=? WHERE id=? AND status='sending' AND attempts=?",
                [$status, later($delay), $row["id"], $attempt]);
            $accepted += (int) $ok;
        }
        return $accepted;
    }

    public function health(): array
    {
        $ready = $this->installed();
        $counts = $ready ? $this->db->get(
            "SELECT SUM(CASE WHEN status IN ('pending','sending') THEN 1 ELSE 0 END) waiting,
                    SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END) failed FROM sms_outbox") : [];
        return [
            "installed" => $ready,
            "auth" => $this->config["auth"],
            "auth_ready" => $this->authReady(),
            "orders" => $this->config["orders"],
            "gateway" => $this->gateway->configured(),
            "waiting" => (int) ($counts["waiting"] ?? 0),
            "failed" => (int) ($counts["failed"] ?? 0),
        ];
    }
}
