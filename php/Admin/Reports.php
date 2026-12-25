<?php
declare(strict_types=1);

trait Reports
{
    private const EXPECTED_RETURNS = "o.status='refunded' AND o.stock_released=0 AND EXISTS (
        SELECT 1 FROM order_items i WHERE i.order_id=o.id AND i.qty >
        (SELECT COALESCE(SUM(r.quantity),0) FROM order_item_returns r WHERE r.order_item_id=i.id AND r.received_at IS NOT NULL))";

    public function overview(array $s): array
    {
        $this->shop->admin($s);
        $out = [];
        foreach (
            [
                "products" => "SELECT COUNT(*) n FROM products",
                "orders" => "SELECT COUNT(*) n FROM orders",
                "ready_to_pack" => "SELECT COUNT(*) n FROM orders WHERE status IN ('confirmed','processing') AND (payment_status='paid' OR payment_method='cod') AND stock_released=0",
                "transfer_review" => "SELECT COUNT(*) n FROM order_transfer_receipts t JOIN orders o ON o.id=t.order_id WHERE o.payment_status='unpaid' AND o.status IN ('pending_payment','confirmed','processing')",
                "payment_review" => "SELECT COUNT(*) n FROM orders WHERE status='payment_review'",
                "unknown_payments" => "SELECT COUNT(*) n FROM orders o WHERE o.payment_status='unpaid' AND EXISTS (
                    SELECT 1 FROM payments p WHERE p.order_id=o.id AND p.authority IS NULL
                    AND (p.status='unknown' OR (p.status='requesting' AND p.updated_at<=?)))",
                "returns_expected" => "SELECT COUNT(*) n FROM orders o WHERE " . self::EXPECTED_RETURNS,
                "shipping_exceptions" => "SELECT COUNT(*) n FROM shipment_exceptions x JOIN orders o ON o.id=x.order_id
                    WHERE o.status='shipped' AND x.state IN ('failed','returned')",
                "low_stock" =>
                    "SELECT COUNT(*) n FROM products p LEFT JOIN product_inventory m ON m.product_id=p.id
                     WHERE p.active=1 AND p.stock<COALESCE(m.reorder_level,3)",
                "paid_amount" =>
                    "SELECT COALESCE(SUM(total_amount),0) n FROM orders WHERE payment_status='paid'",
                "new_messages" =>
                    "SELECT COUNT(*) n FROM contacts WHERE status='new'",
                "pending_reviews" =>
                    "SELECT COUNT(*) n FROM reviews WHERE status='pending'",
            ]
            as $key => $sql
        ) {
            $out[$key] = (int) $this->db->get($sql, $key === "unknown_payments" ? [later(-120)] : [])["n"];
        }
        $out["engine"] = $this->db->driver;
        $out["checkout_paused"] = !empty($this->shop->setting("store")["checkout_paused"]);
        return $out;
    }
    public function list(string $kind, array $s, array $q = []): array
    {
        $this->shop->admin($s);
        if ($kind === "products") {
            $result = $this->shop->products($q, true);
            $ids = array_column($result["items"], "id");
            if ($ids) {
                $slots = implode(",", array_fill(0, count($ids), "?"));
                $reserved = array_column($this->db->all(
                    "SELECT i.product_id,SUM(i.qty) qty FROM order_items i JOIN orders o ON o.id=i.order_id
                     WHERE i.product_id IN ($slots) AND o.stock_released=0 AND o.status IN ('pending_payment','confirmed','processing')
                     GROUP BY i.product_id", $ids,
                ), "qty", "product_id");
                foreach ($result["items"] as &$product) {
                    $product["reserved"] = (int) ($reserved[$product["id"]] ?? 0);
                }
            }
            return $result;
        }
        $allowed = [
            "categories" => "title",
            "brands" => "title",
            "vehicles" => "title",
            "bundles" => "title",
            "coupons" => "code",
            "services" => "title",
            "contacts" => "created_at DESC",
            "reviews" => "created_at DESC",
            "warranties" => "starts_at DESC",
            "articles" => "created_at DESC",
            "audit_logs" => "created_at DESC",
            "ledger_entries" => "created_at DESC",
            "payments" => "created_at DESC",
        ];
        if ($kind === "users") {
            $this->shop->admin($s, true);
        }
        if (in_array($kind, ["orders", "users", "stock_movements"], true)) {
            return $this->operationalList($kind, $q);
        }
        need(isset($allowed[$kind]), "بخش پیدا نشد.", 404);
        $rows = $this->db->all(
            "SELECT * FROM " .
                $kind .
                " ORDER BY " .
                $allowed[$kind] .
                " LIMIT 500",
        );
        foreach ($rows as &$r) {
            unset($r["quote_json"], $r["guest_session_id"]);
            if (isset($r["meta_json"])) {
                $r["meta"] = decode_json($r["meta_json"]);
                unset($r["meta_json"]);
            }
            if ($kind === "bundles") {
                $r["items"] = $this->db->all(
                    "SELECT product_id,qty FROM bundle_items WHERE bundle_id=?",
                    [$r["id"]],
                );
            }
            if ($kind === "ledger_entries") {
                $r["lines"] = $this->db->all(
                    "SELECT account,debit,credit FROM ledger_lines WHERE entry_id=?",
                    [$r["id"]],
                );
            }
        }
        return $rows;
    }
    public function finance(array $session, array $query): array
    {
        $this->shop->admin($session, true);
        $zone = new DateTimeZone("Asia/Tehran");
        $utc = new DateTimeZone("UTC");
        $today = new DateTimeImmutable("today", $zone);
        $days = [];
        foreach (["from" => $today->modify("-29 days"), "to" => $today] as $key => $default) {
            $value = $query[$key] ?? $default->format("Y-m-d");
            need(is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value), "قالب تاریخ معتبر نیست.");
            calendar_stamp($value);
            $days[$key] = new DateTimeImmutable($value, $zone);
        }
        need($days["from"] <= $days["to"] && $days["from"]->diff($days["to"])->days <= 365,
            "بازهٔ گزارش باید حداکثر ۳۶۶ روز باشد.");
        // Bucket the same payments by method and Tehran day in one pass.
        $empty = ["received" => 0, "refunded" => 0, "payment_count" => 0, "refund_count" => 0, "net" => 0];
        $daily = $methods = [];
        for ($date = $days["from"]; $date <= $days["to"]; $date = $date->modify("+1 day")) {
            $key = $date->format("Y-m-d");
            $daily[$key] = ["day" => $key] + $empty;
        }
        $stmt = $this->db->pdo->prepare(
            "SELECT CASE WHEN p.method='refund' THEN o.payment_method ELSE p.method END AS method,
                    p.status,p.amount,p.updated_at FROM payments p JOIN orders o ON o.id=p.order_id
             WHERE p.status IN ('paid','refunded') AND p.updated_at>=? AND p.updated_at<?"
        );
        $stmt->execute([
            $days["from"]->setTimezone($utc)->format("Y-m-d H:i:s"),
            $days["to"]->modify("+1 day")->setTimezone($utc)->format("Y-m-d H:i:s"),
        ]);
        $add = static function (array &$bucket, bool $paid, int $amount): void {
            $bucket[$paid ? "payment_count" : "refund_count"]++;
            $bucket[$paid ? "received" : "refunded"] += $amount;
            $bucket["net"] += $paid ? $amount : -$amount;
        };
        while ($row = $stmt->fetch()) {
            $date = (new DateTimeImmutable($row["updated_at"], $utc))->setTimezone($zone)->format("Y-m-d");
            $method = $row["method"];
            $methods[$method] ??= ["method" => $method] + $empty;
            $add($daily[$date], $row["status"] === "paid", (int) $row["amount"]);
            $add($methods[$method], $row["status"] === "paid", (int) $row["amount"]);
        }
        ksort($methods);
        return [
            "from" => array_key_first($daily), "to" => array_key_last($daily),
            "items" => array_values($methods), "daily" => array_values($daily),
        ];
    }

    private function operationalList(string $kind, array $q): array
    {
        $page = integer_value($q["page"] ?? 1, 1, 1000000);
        $limit = 30;
        $filters = [];
        $args = [];
        $search = en(txt($q["q"] ?? "", 0, 120));
        $status = txt($q["status"] ?? "", 0, 40);
        $pattern = "%" . strtr($search, ["!" => "!!", "%" => "!%", "_" => "!_"]) . "%";
        switch ($kind) {
            case "orders":
                $from = "orders o LEFT JOIN order_shipments sh ON sh.order_id=o.id
                    LEFT JOIN order_transfer_receipts tr ON tr.order_id=o.id";
                $select = "o.id,o.tracking_code,o.customer_name,o.mobile,o.status,o.payment_method,o.payment_status,o.total_amount,o.created_at,
                    sh.tracking_code shipment_tracking,tr.reference transfer_reference";
                $sort = "o.created_at DESC,o.id DESC";
                if ($search !== "") {
                    $filters[] = "(o.tracking_code LIKE ? ESCAPE '!' OR o.mobile LIKE ? ESCAPE '!' OR o.customer_name LIKE ? ESCAPE '!' OR sh.tracking_code LIKE ? ESCAPE '!')";
                    $args = [$pattern, $pattern, $pattern, $pattern];
                }
                if ($status === "transfer_review") {
                    $filters[] = "tr.order_id IS NOT NULL AND o.payment_status='unpaid' AND o.status IN ('pending_payment','confirmed','processing')";
                } elseif ($status === "ready_to_pack") {
                    $filters[] = "o.status IN ('confirmed','processing') AND (o.payment_status='paid' OR o.payment_method='cod') AND o.stock_released=0";
                } elseif ($status === "shipping_exceptions") {
                    $filters[] = "o.status='shipped' AND EXISTS (SELECT 1 FROM shipment_exceptions x WHERE x.order_id=o.id AND x.state IN ('failed','returned'))";
                } elseif ($status === "unknown_payments") {
                    $filters[] = "o.payment_status='unpaid' AND EXISTS (SELECT 1 FROM payments p
                        WHERE p.order_id=o.id AND p.authority IS NULL
                        AND (p.status='unknown' OR (p.status='requesting' AND p.updated_at<=?)))";
                    $args[] = later(-120);
                } elseif ($status === "return_expected") {
                    $filters[] = self::EXPECTED_RETURNS;
                } elseif ($status !== "") {
                    $filters[] = "o.status=?";
                    $args[] = $status;
                }
                if (!empty($q["user_id"])) {
                    $filters[] = "o.user_id=?";
                    $args[] = txt($q["user_id"], 1, 64);
                }
                break;
            case "users":
                $from = "users u";
                $select = "u.id,u.name,u.phone,u.role,u.active,u.created_at,(SELECT COUNT(*) FROM orders o WHERE o.user_id=u.id) order_count";
                $sort = "u.created_at DESC,u.id DESC";
                if ($search !== "") {
                    $filters[] = "(u.phone LIKE ? ESCAPE '!' OR u.name LIKE ? ESCAPE '!')";
                    $args = [$pattern, $pattern];
                }
                if ($status !== "") {
                    need(in_array($status, ["admin", "manager", "customer", "inactive"], true), "فیلتر کاربران معتبر نیست.");
                    $filters[] = $status === "inactive" ? "u.active=0" : "u.role=?";
                    if ($status !== "inactive") {
                        $args[] = $status;
                    }
                }
                break;
            case "stock_movements":
                $from = "stock_movements m JOIN products p ON p.id=m.product_id
                    LEFT JOIN users u ON u.id=m.actor_id LEFT JOIN orders o ON o.id=m.order_id
                    LEFT JOIN stock_receipt_details d ON d.event_key=m.event_key";
                $select = "m.id,m.product_id,m.delta,m.balance,m.reason,m.created_at,m.order_id,
                    p.title product_title,u.name actor,o.tracking_code order_tracking,d.notes";
                $sort = "m.created_at DESC,m.id DESC";
                if ($search !== "") {
                    $filters[] = "(p.title LIKE ? ESCAPE '!' OR p.id LIKE ? ESCAPE '!' OR o.tracking_code LIKE ? ESCAPE '!')";
                    $args = [$pattern, $pattern, $pattern];
                }
                if ($status !== "") {
                    $filters[] = "m.reason=?";
                    $args[] = $status;
                }
                break;
            default:
                throw new HttpError("بخش پیدا نشد.", 404);
        }
        $where = $filters ? " WHERE " . implode(" AND ", $filters) : "";
        $total = (int) $this->db->get("SELECT COUNT(*) n FROM $from$where", $args)["n"];
        $pages = max(1, (int) ceil($total / $limit));
        $page = min($page, $pages);
        $offset = ($page - 1) * $limit;
        $items = $this->db->all("SELECT $select FROM $from$where ORDER BY $sort LIMIT $limit OFFSET $offset", $args);
        return ["items" => $items, "page" => $page, "pages" => $pages, "total" => $total];
    }
}
