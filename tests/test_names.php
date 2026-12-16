<?php

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\InvalidRequest;
use BertaWeb\Names;

foreach (['barajas', 'paracuellos1-psr', 'exp_le_sesolles', 'a', 'x.y-z_1', str_repeat('a', 64), 'barajas-psr'] as $name) {
    check(Names::isValid($name), "valid: $name");
}
foreach (['', 'Barajas', '-x', '.x', '_x', 'a b', 'a/b', '..', '../etc', 'ñandú', str_repeat('a', 65), "a\n"] as $name) {
    check(!Names::isValid($name), 'invalid: ' . json_encode($name));
}
eq('barajas', Names::validate('barajas'), 'validate returns the name');
throws(fn () => Names::validate('../x', 'sensor'), InvalidRequest::class, 'validate throws', 'Invalid sensor');

eq('exp_le_sesolles', Names::fromSite('EXP_LE_SESOLLES'), 'Site normalised like BERTA');
eq('la_muela_2', Names::fromSite('La Muela 2'), 'spaces become _');
eq('a_b_c', Names::fromSite('a/b(c'), 'other characters become _');

check(Names::validateJobId('20261216-004126-205145-fb58') === '20261216-004126-205145-fb58', 'job id accepted');
throws(fn () => Names::validateJobId('../20261216'), InvalidRequest::class, 'bad job id rejected');

finish();
