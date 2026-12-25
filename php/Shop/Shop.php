<?php
declare(strict_types=1);

require_once __DIR__ . "/InitializesStore.php";
require_once __DIR__ . "/ManagesAccounts.php";
require_once __DIR__ . "/ManagesCatalog.php";
require_once __DIR__ . "/QuotesCart.php";
require_once __DIR__ . "/PlacesOrders.php";
require_once __DIR__ . "/ManagesOrders.php";
require_once __DIR__ . "/ManagesShipments.php";
require_once __DIR__ . "/RecordsPayments.php";
require_once __DIR__ . "/HandlesReturns.php";

final class Shop
{
    use InitializesStore;
    use ManagesAccounts;
    use ManagesCatalog;
    use QuotesCart;
    use PlacesOrders;
    use ManagesOrders;
    use ManagesShipments;
    use RecordsPayments;
    use HandlesReturns;

    public DB $db;
    public array $cfg;
    public SmsService $sms;
    public function __construct(DB $db, array $cfg, ?Closure $smsTransport = null)
    {
        $this->db = $db;
        if ($db->driver === "sqlite") self::registerCatalogFunctions($db->pdo);
        $this->cfg = $cfg;
        $this->sms = new SmsService($db, $cfg["sms"], $smsTransport);
    }
    public function setting(string $id, $fallback = [])
    {
        $r = $this->db->get("SELECT value FROM settings WHERE id=?", [$id]);
        return $r ? decode_json($r["value"], $fallback) : $fallback;
    }
    public function settingSave(string $id, $value): void
    {
        if ($this->db->get("SELECT id FROM settings WHERE id=?", [$id])) {
            $this->db->run("UPDATE settings SET value=? WHERE id=?", [
                encode_json($value),
                $id,
            ]);
        } else {
            $this->db->run("INSERT INTO settings(id,value) VALUES(?,?)", [
                $id,
                encode_json($value),
            ]);
        }
    }
    public function recordServerError(string $requestId): void
    {
        $this->db->tx(function () use ($requestId) {
            $row = $this->db->lock("SELECT value FROM settings WHERE id=?", ["recent_errors"]);
            $recent = $row ? decode_json($row["value"]) : [];
            array_unshift($recent, ["at" => dt(), "request" => $requestId]);
            $this->settingSave("recent_errors", array_slice($recent, 0, 10));
        });
    }

    public function audit(
        $actor,
        string $action,
        string $entity,
        array $details = [],
    ): void {
        $this->db->run(
            "INSERT INTO audit_logs(id,actor_id,action,entity_id,details_json,created_at) VALUES(?,?,?,?,?,?)",
            [
                uid("audit-"),
                $actor["id"] ?? null,
                $action,
                $entity,
                encode_json($details),
                dt(),
            ],
        );
        $this->sms->record($action, $entity, $details);
    }
}
