import assert from 'node:assert/strict';
import { toMinorUnit, toQuantity } from '../../resources/js/utils/format.ts';

// Nominal harus selalu bilangan bulat minor agar lolos validasi `integer`.
assert.equal(toMinorUnit(2.3 * 50000), 115000);
assert.equal(toMinorUnit(114999.99999999999), 115000);
assert.equal(toMinorUnit('45.000'), 45000);
assert.equal(toMinorUnit('1.500,75'), 1501);
assert.equal(toMinorUnit('Rp 45.000'), 45000);
assert.equal(toMinorUnit(''), 0);
assert.equal(toMinorUnit(null), 0);

// Kuantitas menerima koma desimal dan tidak pernah nol/negatif.
assert.equal(toQuantity('1,5'), 1.5);
assert.equal(toQuantity(2), 2);
assert.equal(toQuantity('0'), 1);
assert.equal(toQuantity(undefined), 1);

console.log('format: ok');
