<?php
declare(strict_types=1);

trait ManagesShipments
{
    private function shipmentData(array $d): array
    {
        $carrier = txt($d["carrier"] ?? "", 2, 120);
        $tracking = en(txt($d["tracking_code"] ?? "", 3, 100));
        need(preg_match('/^[A-Za-z0-9][A-Za-z0-9 _-]{2,99}$/D', $tracking), "کد رهگیری ارسال معتبر نیست.");
        return [$carrier, $tracking];
    }
    public function updateShipmentException(string $oid, array $data, array $session): array
    {
        $actor = $this->admin($session);
        $state = $data["state"] ?? "";
        need(in_array($state, ["failed", "returned", "resumed"], true), "وضعیت حمل معتبر نیست.");
        $notes = txt($data["notes"] ?? "", 2, 500);
        return $this->db->tx(function () use ($oid, $state, $notes, $session, $actor) {
            $order = $this->db->lock("SELECT status FROM orders WHERE id=?", [$oid]);
            need($order, "سفارش پیدا نشد.", 404);
            need($order["status"] === "shipped" &&
                $this->db->get("SELECT order_id FROM order_shipments WHERE order_id=?", [$oid]),
                "وضعیت حمل فقط برای مرسوله در راه قابل ثبت است.", 409);
            $previous = $this->db->get("SELECT state,notes FROM shipment_exceptions WHERE order_id=?", [$oid]);
            if ($previous && $previous["state"] === $state && $previous["notes"] === $notes) {
                return $this->order($oid, $session, true);
            }
            need($state !== "resumed" || in_array($previous["state"] ?? "", ["failed", "returned"], true),
                "برای ارسال مجدد باید ابتدا مشکل تحویل یا برگشت از حمل ثبت شده باشد.", 409);
            if ($previous) {
                $this->db->run("UPDATE shipment_exceptions SET state=?,notes=?,updated_at=? WHERE order_id=?",
                    [$state, $notes, dt(), $oid]);
            } else {
                $this->db->run("INSERT INTO shipment_exceptions(state,notes,updated_at,order_id) VALUES(?,?,?,?)",
                    [$state, $notes, dt(), $oid]);
            }
            $this->db->run("UPDATE orders SET updated_at=? WHERE id=?", [dt(), $oid]);
            $this->audit($actor, "shipment.exception", $oid, ["state" => $state, "notes" => $notes]);
            return $this->order($oid, $session, true);
        });
    }
    public function updateShipment(string $oid, array $d, array $s): array
    {
        $actor = $this->admin($s);
        [$carrier, $tracking] = $this->shipmentData($d);
        return $this->db->tx(function () use ($oid, $carrier, $tracking, $d, $s, $actor) {
            $o = $this->db->lock("SELECT * FROM orders WHERE id=?", [$oid]);
            need($o, "سفارش پیدا نشد.", 404);
            $ship = $this->db->get("SELECT * FROM order_shipments WHERE order_id=?", [$oid]);
            need($o["status"] === "shipped" || $o["status"] === "delivered",
                "تکمیل رهگیری برای این وضعیت سفارش مجاز نیست.", 409);
            if ($o["status"] === "delivered") {
                $deliveredAt = calendar_stamp($d["delivered_at"] ?? null);
                if ($ship && $ship["delivered_at"] === $deliveredAt &&
                    $ship["carrier"] === $carrier && $ship["tracking_code"] === $tracking) {
                    return $this->order($oid, $s, true);
                }
                need(!$ship || $ship["delivered_at"] === null,
                    "اطلاعات ارسال و تحویل قبلاً تکمیل شده است.", 409);
            } else {
                $deliveredAt = null;
            }
            $shippedAt = $ship["shipped_at"] ?? null;
            if (!$ship) {
                foreach ($this->db->all("SELECT details_json,created_at FROM audit_logs WHERE entity_id=? AND action='order.status' ORDER BY created_at DESC", [$oid]) as $event) {
                    if ((decode_json($event["details_json"])["to"] ?? null) === "shipped") {
                        $shippedAt = $event["created_at"];
                        break;
                    }
                }
            }
            if ($deliveredAt !== null) {
                need($deliveredAt <= dt() && ($shippedAt === null || $deliveredAt >= $shippedAt),
                    "تاریخ تحویل باید پس از ارسال و تا امروز باشد.");
            }
            if (!$ship) {
                $this->db->run("INSERT INTO order_shipments(order_id,carrier,tracking_code,shipped_at,delivered_at) VALUES(?,?,?,?,?)",
                    [$oid, $carrier, $tracking, $shippedAt, $deliveredAt]);
            } elseif (!$deliveredAt && $ship["carrier"] === $carrier && $ship["tracking_code"] === $tracking) {
                return $this->order($oid, $s, true);
            } else {
                $this->db->run("UPDATE order_shipments SET carrier=?,tracking_code=?,delivered_at=? WHERE order_id=?", [$carrier, $tracking, $deliveredAt, $oid]);
            }
            $this->db->run("UPDATE orders SET updated_at=? WHERE id=?", [dt(), $oid]);
            $this->audit($actor, "order.shipment_updated", $oid);
            return $this->order($oid, $s, true);
        });
    }
    public function updateOrderAddress(string $oid, array $d, array $s): array
    {
        $actor = $this->admin($s);
        $a = $this->address($d);
        return $this->db->tx(function () use ($oid, $a, $s, $actor) {
            $o = $this->db->lock("SELECT * FROM orders WHERE id=?", [$oid]);
            need($o, "سفارش پیدا نشد.", 404);
            need(in_array($o["status"], ["pending_payment", "confirmed", "processing"], true),
                "نشانی سفارش فقط پیش از ارسال قابل اصلاح است.", 409);
            $mode = decode_json($o["quote_json"])["shipping"]["mode"] ?? "";
            if ($mode === "kerman") {
                need($a["province"] === $o["province"] && $a["city"] === $o["city"],
                    "برای تغییر شهر یا استان سفارش جدید ثبت کنید.", 409);
            }
            if ($mode === "weight") {
                need($a["province"] === Freight::province($o["province"]), "برای تغییر استان و محاسبه مجدد هزینه ارسال، سفارش جدید ثبت کنید.", 409);
            }
            if (array_diff_assoc($a, $o)) {
                $this->db->run(
                    "UPDATE orders SET customer_name=?,mobile=?,province=?,city=?,address=?,postal_code=?,updated_at=? WHERE id=?",
                    [...array_values($a), dt(), $oid],
                );
                $this->audit($actor, "order.address_updated", $oid);
            }
            return $this->order($oid, $s, true);
        });
    }
}
