<?php
declare(strict_types=1);

function enrollFixture(Shop $shop, array $session, string $password): array
{
    if (!AdminFactor::ready()) putenv("AMIR_MFA_KEY=" . bin2hex(random_bytes(32)));
    $factor = new AdminFactor($shop);
    $key = $factor->manage(["action" => "begin", "password" => $password], $session)["secret"];
    return $factor->manage(["action" => "confirm", "code" => AdminFactor::code($key, intdiv(time(), 30))], $session)["codes"];
}
