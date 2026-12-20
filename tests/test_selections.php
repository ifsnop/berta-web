<?php
// Saved sensor selections: global, one file each, names free text and unique ignoring case.

declare(strict_types=1);

require __DIR__ . '/helpers.php';

use BertaWeb\InvalidRequest;

$app = testApp();
$selections = $app->selections;

eq([], $selections->all(), 'no selections at first');

$drna = $selections->create('  DRNA   centro ', ['paracuellos1', 'barajas', 'alcolea', 'barajas', 'madrid', 'paracuellos2']);
eq('DRNA centro', $drna['name'], 'name trimmed, inner spaces collapsed');
eq(['alcolea', 'barajas', 'madrid', 'paracuellos1', 'paracuellos2'], $drna['sensors'], 'sensors sorted, no repeats');
check(1 === preg_match('/^[0-9a-f]{12}$/', $drna['id']), 'random id');
check(is_file($app->paths->selections() . "/{$drna['id']}.json"), 'one file per selection');
eq($drna, $selections->get($drna['id']), 'read back');

$empty = $selections->create('Aeropuertos — sur');
eq([], $empty['sensors'], 'a selection may start empty');
eq(['Aeropuertos — sur', 'DRNA centro'], array_column($selections->all(), 'name'), 'listed by name, ignoring case');

throws(fn () => $selections->create('drna CENTRO'), InvalidRequest::class, 'name taken, ignoring case', 'already exists');
throws(fn () => $selections->create(''), InvalidRequest::class, 'empty name rejected', '1 to 60');
throws(fn () => $selections->create(str_repeat('x', 61)), InvalidRequest::class, 'name over 60 rejected');
throws(fn () => $selections->create("a\tb\x07"), InvalidRequest::class, 'control characters rejected');
throws(fn () => $selections->create('x', ['../etc']), InvalidRequest::class, 'invalid sensor name rejected', 'Invalid sensor');
throws(fn () => $selections->create('x', 'barajas'), InvalidRequest::class, 'sensors must be a list');
throws(fn () => $selections->create('x', ['a' => 'barajas']), InvalidRequest::class, 'sensors must be a list, not a map');
throws(fn () => $selections->create('x', [3]), InvalidRequest::class, 'sensor names are strings');
eq(2, count($selections->all()), 'rejected selections leave no file');

$renamed = $selections->update($drna['id'], 'DRNA Centro', null);
eq('DRNA Centro', $renamed['name'], 'renamed (its own name in another case is fine)');
eq($drna['sensors'], $renamed['sensors'], 'renaming keeps the sensors');
throws(fn () => $selections->update($empty['id'], 'drna centro', null), InvalidRequest::class, 'rename to a taken name', 'already exists');
$changed = $selections->update($empty['id'], null, ['malaga', 'sevilla']);
eq(['malaga', 'sevilla'], $changed['sensors'], 'sensors replaced');
eq('Aeropuertos — sur', $changed['name'], 'replacing the sensors keeps the name');

throws(fn () => $selections->get('0123456789ab'), InvalidRequest::class, 'unknown id: 404', 'not found');
throws(fn () => $selections->get('../../x'), InvalidRequest::class, 'invalid id rejected', 'Invalid selection id');
throws(fn () => $selections->update('0123456789ab', 'x', null), InvalidRequest::class, 'updating an unknown id: 404', 'not found');

// The selection that gives some sensors (the name of a job's ZIP).
$five = $drna['sensors'];
$nameFor = fn (array $sensors, ?array $available = []): ?string => $selections->forSensors($sensors, [],
    fn () => null === $available ? null : array_fill_keys($available, []))['name'] ?? null;
eq('DRNA Centro', $nameFor(array_reverse($five), null), 'same sensors in any order');
eq(null, $nameFor(['barajas', 'erillas'], $five), 'sensors of no selection');
eq(null, $nameFor(['alcolea', 'barajas'], $five), 'part of a selection that the project has whole: not it');
eq('DRNA Centro', $nameFor(['alcolea', 'barajas'], ['alcolea', 'barajas', 'erillas']), 'the project lacks the rest of the selection: it');
eq(null, $nameFor(['alcolea', 'barajas'], null), 'the project is gone: only the same sensors count');
eq('Aeropuertos_sur', $selections::fileName('Aeropuertos — sur'), 'file name: spaces and signs');
eq('Málaga_y_o_Coruña', $selections::fileName('Málaga y/o: Coruña'), 'file name: accents kept');
eq('', $selections::fileName('../'), 'file name: nothing left');

$selections->delete($empty['id']);
eq(['DRNA Centro'], array_column($selections->all(), 'name'), 'deleted');
throws(fn () => $selections->get($empty['id']), InvalidRequest::class, 'a deleted selection is gone', 'not found');

finish();
