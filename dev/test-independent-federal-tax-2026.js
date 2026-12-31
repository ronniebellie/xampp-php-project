'use strict';
/**
 * Independent 2026 federal-tax fixtures. Expected values are computed in
 * dev/independent-federal-tax-2026.js from IRS Rev. Proc. 2025-32 and related
 * IRS/IRC sources. The production Roth engine is the system under test only.
 */
const assert = require('node:assert/strict');
const independent = require('./independent-federal-tax-2026');
const engine = require('../roth-conv/engine.js');

let checks = 0;
function close(actual, expected, label, tolerance = 1e-6) {
  checks++;
  assert.ok(Number.isFinite(actual) && Math.abs(actual - expected) <= tolerance,
    `${label}: ${actual} != ${expected}`);
}

function engineTax(input) {
  return engine.federalTax({ year: 2026, inflationRate: 0, includeNiit: false, ...input });
}

// Rev. Proc. 2025-32: single $100,000 conversion, age 60, standard deduction $16,100.
// Taxable income $83,900. Tax = $1,240 + $4,560 + $7,370 = $13,170.
const conversionTax = independent.federalTax({ filingStatus: 'single', ages: [60], ordinaryIncome: 100000 });
close(conversionTax.ordinaryTaxableIncome, 83900, 'conversion taxable income');
close(conversionTax.federalTax, 1240 + 4560 + 7370, 'conversion tax 1240+4560+7370');
close(engineTax({ filingStatus: 'single', ages: [60], ordinaryIncome: 100000 }).federalTax, conversionTax.federalTax, 'engine conversion tax');

close(independent.progressiveTax(50400, 'single'), 5800, 'single 12% ceiling');
close(engine.progressiveTax(50400, engine.bracketsFor(2026, 'single', 0)), 5800, 'engine single 12% ceiling');
close(independent.progressiveTax(50401, 'single'), 5800.22, 'single first 22% dollar');
close(independent.progressiveTax(100800, 'married'), 11600, 'MFJ 12% ceiling');
close(engine.progressiveTax(100800, engine.bracketsFor(2026, 'married', 0)), 11600, 'engine MFJ 12% ceiling');

const single24 = independent.federalTax({ filingStatus: 'single', ages: [60], ordinaryIncome: 140000 });
close(single24.ordinaryTaxableIncome, 123900, 'single 24% taxable income');
close(engineTax({ filingStatus: 'single', ages: [60], ordinaryIncome: 140000 }).federalTax, single24.federalTax, 'engine single 24%');

const mfj22 = independent.federalTax({ filingStatus: 'married', ages: [60, 60], ordinaryIncome: 160000 });
close(mfj22.ordinaryTaxableIncome, 127800, 'MFJ 22% taxable income');
close(engineTax({ filingStatus: 'married', ages: [60, 60], ordinaryIncome: 160000 }).federalTax, mfj22.federalTax, 'engine MFJ 22%');

const mfj24 = independent.federalTax({ filingStatus: 'married', ages: [60, 60], ordinaryIncome: 260000 });
close(mfj24.ordinaryTaxableIncome, 227800, 'MFJ 24% taxable income');
close(engineTax({ filingStatus: 'married', ages: [60, 60], ordinaryIncome: 260000 }).federalTax, mfj24.federalTax, 'engine MFJ 24%');

const senior = independent.deductionFor('single', [66], 40000);
close(senior.total, 16100 + 2050 + 6000, 'full senior deduction');
close(engine.deductionFor(2026, 'single', [66], 40000, 0).total, senior.total, 'engine full senior deduction');
const seniorPhase = independent.deductionFor('single', [66], 100000);
close(seniorPhase.enhancedSenior, 4500, 'senior phaseout at MAGI 100000');
close(engine.deductionFor(2026, 'single', [66], 100000, 0).enhancedSenior, 4500, 'engine senior phaseout');

close(independent.taxableSocialSecurity(40000, 0, 0, 'married'), 0, 'MFJ SS below base');
close(engine.taxableSocialSecurity(40000, 0, 0, 'married'), 0, 'engine MFJ SS below base');
close(independent.taxableSocialSecurity(40000, 100000, 0, 'married'), 34000, 'MFJ SS 85% cap');
close(engine.taxableSocialSecurity(40000, 100000, 0, 'married'), 34000, 'engine MFJ SS 85% cap');

const ssCase = independent.federalTax({
  filingStatus: 'single', ages: [67], ordinaryIncome: 20000, socialSecurity: 24000
});
close(engineTax({
  filingStatus: 'single', ages: [67], ordinaryIncome: 20000, socialSecurity: 24000
}).federalTax, ssCase.federalTax, 'engine SS tax case');
close(engineTax({
  filingStatus: 'single', ages: [67], ordinaryIncome: 20000, socialSecurity: 24000
}).taxableSocialSecurity, ssCase.taxableSocialSecurity, 'engine taxable SS');

const rmd = independent.rmdAmount(1180000, 73);
close(rmd, 1180000 / 26.5, 'age 73 RMD');
close(engine.RMD[73], 26.5, 'engine Uniform Lifetime age 73');
const rmdTax = independent.federalTax({ filingStatus: 'single', ages: [73], ordinaryIncome: rmd });
close(engineTax({ filingStatus: 'single', ages: [73], ordinaryIncome: rmd }).federalTax, rmdTax.federalTax, 'engine RMD tax');

console.log(`Independent 2026 federal tax tests passed (${checks} checks).`);
