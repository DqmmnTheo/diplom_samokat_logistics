<?php
function formatAddr($o) {
    if (!$o) return '';
    $street = trim($o['street'] ?? '');
    $streetLower = function_exists('mb_strtolower') ? mb_strtolower($street, 'UTF-8') : strtolower($street);
    $streetHasType = preg_match('/(проспект|пр-т|шоссе|площадь|бульвар|проезд|переулок|набережная|тракт|аллея)/u', $streetLower);
    $a = "г. " . ($o['city'] ?? 'Ярославль') . ", " . ($streetHasType ? $street : "ул. " . $street);
    if (!empty($o['house'])) $a .= ", д. " . $o['house'];
    if (!empty($o['building'])) $a .= ", корп. " . $o['building'];
    if (!empty($o['entrance'])) $a .= ", под. " . $o['entrance'];
    if (!empty($o['floor'])) $a .= ", эт. " . $o['floor'];
    if (!empty($o['apartment'])) $a .= ", кв. " . $o['apartment'];
    return $a;
}
