<?php
// Sensor kinds and usage groups for the interface's filters.

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\Sensors;

$kind = fn (string $tipo, bool $psr = false): string => Sensors::kind(['tipo' => $tipo, 'psr' => $psr]);
eq(Sensors::MODE_S, $kind('ModeS'), 'ModeS');
eq(Sensors::MODE_S, $kind('primary/ModeS'), 'secondary of a primary/ModeS .rdb');
eq(Sensors::PRIMARY, $kind('primary/ModeS', true), 'primary of a primary/ModeS .rdb');
eq(Sensors::SECONDARY, $kind('secondary'), 'secondary');
eq(Sensors::SECONDARY, $kind('primary/secondary'), 'secondary of a primary/secondary .rdb');
eq(Sensors::PRIMARY, $kind('primary/secondary', true), 'primary of a primary/secondary .rdb');
eq(Sensors::PRIMARY, $kind('primary'), 'an .rdb with only a primary');
eq(Sensors::PRIMARY, $kind('primary', true), 'its -psr');

eq(Sensors::CIVIL, Sensors::usageGroup('civil en-route'), 'civil en-route');
eq(Sensors::CIVIL, Sensors::usageGroup('civil approach'), 'civil approach');
eq(Sensors::CIVIL, Sensors::usageGroup('Civil'), 'Civil');
eq(Sensors::MILITARY, Sensors::usageGroup('military'), 'military');
eq(Sensors::OTHER, Sensors::usageGroup('simulated'), 'simulated');
eq(Sensors::OTHER, Sensors::usageGroup(''), 'empty');
eq(Sensors::OTHER, Sensors::usageGroup(null), 'no usage line');

// Read from the sample .rdb files.
$app = testApp();
$s = $app->sensors->sassc();
foreach ($s as $name => $sensor) {
    check(array_key_exists('usage', $sensor), "usage read for $name");
}
eq('civil', $s['barajas']['usage'], 'barajas usage from its .rdb');
eq('civil en-route', $s['paracuellos1']['usage'], 'paracuellos1 usage from its .rdb');
eq($s['paracuellos1']['usage'], $s['paracuellos1-psr']['usage'], 'x and x-psr share the usage of their .rdb');

finish();
