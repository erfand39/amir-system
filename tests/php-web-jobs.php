<?php
declare(strict_types=1);
require dirname(__DIR__) . "/php/core.php";
require dirname(__DIR__) . "/php/Operations/WebJobs.php";

$key = bin2hex(random_bytes(32));
$cfg = ["origin" => "https://shop.example", "web_jobs" => true, "job_key" => $key];
$server = ["HTTPS" => "on", "HTTP_HOST" => "shop.example", "REQUEST_METHOD" => "POST", "HTTP_X_AMIR_JOB_KEY" => $key];
foreach (["files", "backup", "maintenance", "sms", "monitor", "preflight"] as $job) {
    if (!WebJobs::authorized($cfg, $job, $server)) throw new RuntimeException("Expected authorization");
}
foreach ([
    ["REQUEST_METHOD" => "GET"], ["HTTPS" => "off", "HTTP_X_FORWARDED_PROTO" => "https"],
    ["HTTP_HOST" => "other.example"], ["HTTP_X_AMIR_JOB_KEY" => "bad"],
    ["HTTP_X_AMIR_JOB_KEY" => "", "QUERY_STRING" => "token=$key"], ["QUERY_STRING" => "db=test"],
] as $change) {
    if (WebJobs::authorized($cfg, "backup", $change + $server)) throw new RuntimeException("Invalid request");
}
foreach ([["web_jobs" => false], ["job_key" => ""], ["job_key" => "short"]] as $change) {
    if (WebJobs::authorized($change + $cfg, "backup", $server)) throw new RuntimeException("Unsafe configuration");
}
if (WebJobs::authorized($cfg, "../backup", $server)) throw new RuntimeException("Invalid job");
echo "Web job authorization checks passed\n";
