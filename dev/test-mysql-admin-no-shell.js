'use strict';
/**
 * Prove the Node MySQL admin helper does not enable a shell.
 */
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const { adminSql, parseAdminArgv } = require('./mysql-admin');

const source = fs.readFileSync(path.join(__dirname, 'mysql-admin.js'), 'utf8');
assert.ok(!source.includes('shell: true') && !source.includes('shell:true'), 'mysql-admin.js still enables a shell');
assert.ok(source.includes('execFileSync(argv[0], argv.slice(1)'), 'mysql-admin.js does not run argument arrays');

assert.deepStrictEqual(parseAdminArgv('mysql --protocol=socket'), ['mysql', '--protocol=socket']);
assert.deepStrictEqual(parseAdminArgv('["sudo","-n","mysql"]'), ['sudo', '-n', 'mysql']);
assert.throws(() => parseAdminArgv('mysql; id'), /shell operators/);

adminSql('SELECT 1');
console.log('MySQL admin helper tests passed');
