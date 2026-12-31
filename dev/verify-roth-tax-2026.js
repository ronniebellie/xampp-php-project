'use strict';
/**
 * Independent verification of 2026 Roth/federal tax cases.
 * Uses dev/independent-federal-tax-2026.js; compares with the production engine
 * only after the independent figures are computed.
 */
const assert = require('node:assert/strict');
const independent = require('./independent-federal-tax-2026');
const engine = require('../roth-conv/engine.js');

function close(a, b, label, tol = 1e-6) {
  assert.ok(Number.isFinite(a) && Math.abs(a - b) <= tol, `${label}: independent/engine ${a} != ${b}`);
}

const cases = [];

function addCase(row) {
  cases.push(row);
}

// --- Direct tax cases (no cash-flow solver) ---
const failing = independent.federalTax({
  filingStatus: 'single', ages: [60], ordinaryIncome: 100000
});
addCase({
  name: 'Failing fixture: single age 60, $100,000 conversion, no other income',
  inputs: 'single, age 60, ordinary $100,000, std deduction $16,100',
  independent: failing.federalTax,
  engine: engine.federalTax({ year: 2026, filingStatus: 'single', ages: [60], ordinaryIncome: 100000 }).federalTax,
  notes: 'Taxable income $83,900. Tax = 1,240 + 4,560 + 7,370 = 13,170. Source: Rev. Proc. 2025-32.'
});

const singleTop12 = independent.progressiveTax(50400, 'single');
addCase({
  name: 'Single 12% bracket ceiling (taxable income $50,400)',
  inputs: 'single taxable income $50,400',
  independent: singleTop12,
  engine: engine.progressiveTax(50400, engine.bracketsFor(2026, 'single', 0)),
  notes: 'Rev. Proc. 2025-32 Table 3: over $12,400 but not over $50,400 → $1,240 + 12% of excess.'
});

const singleInto22 = independent.progressiveTax(50401, 'single');
addCase({
  name: 'Single first dollar of 22% bracket (taxable income $50,401)',
  inputs: 'single taxable income $50,401',
  independent: singleInto22,
  engine: engine.progressiveTax(50401, engine.bracketsFor(2026, 'single', 0)),
  notes: 'Tax = $5,800 + 22% of $1.'
});

const single24 = independent.federalTax({
  filingStatus: 'single', ages: [60], ordinaryIncome: 140000
});
addCase({
  name: 'Single 24% case: $140,000 ordinary income, age 60',
  inputs: 'single, age 60, ordinary $140,000',
  independent: single24.federalTax,
  engine: engine.federalTax({ year: 2026, filingStatus: 'single', ages: [60], ordinaryIncome: 140000 }).federalTax,
  notes: 'Taxable income $123,900. Into the 24% band that starts at $105,700.'
});

const mfjTop12 = independent.progressiveTax(100800, 'married');
addCase({
  name: 'MFJ 12% bracket ceiling (taxable income $100,800)',
  inputs: 'married taxable income $100,800',
  independent: mfjTop12,
  engine: engine.progressiveTax(100800, engine.bracketsFor(2026, 'married', 0)),
  notes: 'Rev. Proc. 2025-32 Table 1: tax at $100,800 is $11,600.'
});

const mfj22 = independent.federalTax({
  filingStatus: 'married', ages: [60, 60], ordinaryIncome: 160000
});
addCase({
  name: 'MFJ 22% case: $160,000 ordinary income, both age 60',
  inputs: 'married, ages 60/60, ordinary $160,000, std deduction $32,200',
  independent: mfj22.federalTax,
  engine: engine.federalTax({ year: 2026, filingStatus: 'married', ages: [60, 60], ordinaryIncome: 160000 }).federalTax,
  notes: 'Taxable income $127,800. 22% band is $100,800–$211,400.'
});

const mfj24 = independent.federalTax({
  filingStatus: 'married', ages: [60, 60], ordinaryIncome: 260000
});
addCase({
  name: 'MFJ 24% case: $260,000 ordinary income, both age 60',
  inputs: 'married, ages 60/60, ordinary $260,000',
  independent: mfj24.federalTax,
  engine: engine.federalTax({ year: 2026, filingStatus: 'married', ages: [60, 60], ordinaryIncome: 260000 }).federalTax,
  notes: 'Taxable income $227,800. 24% band is $211,400–$403,550.'
});

const seniorFull = independent.federalTax({
  filingStatus: 'single', ages: [66], ordinaryIncome: 40000
});
addCase({
  name: 'Single age 66, MAGI under senior phaseout',
  inputs: 'single, age 66, ordinary $40,000',
  independent: seniorFull.federalTax,
  engine: engine.federalTax({ year: 2026, filingStatus: 'single', ages: [66], ordinaryIncome: 40000 }).federalTax,
  notes: 'Deduction $16,100 + $2,050 + $6,000 = $24,150. Sources: Rev. Proc. 2025-32 §4.14; IRC §151(d)(5)(C); IRS Tax Tip 2026-89.'
});

const seniorPhase = independent.deductionFor('single', [66], 100000);
addCase({
  name: 'Single age 66 senior deduction at MAGI $100,000',
  inputs: 'single, age 66, MAGI $100,000',
  independent: seniorPhase.total,
  engine: engine.deductionFor(2026, 'single', [66], 100000, 0).total,
  notes: 'Enhanced senior = $6,000 − 6% × ($100,000 − $75,000) = $4,500. Total deduction $22,650.'
});

const ssZero = independent.taxableSocialSecurity(40000, 0, 0, 'married');
addCase({
  name: 'MFJ Social Security below base amount',
  inputs: 'married, SS $40,000, other income $0',
  independent: ssZero,
  engine: engine.taxableSocialSecurity(40000, 0, 0, 'married'),
  notes: 'Pub. 915: provisional income $20,000 ≤ $32,000 base → taxable SS $0.'
});

const ssCap = independent.taxableSocialSecurity(40000, 100000, 0, 'married');
addCase({
  name: 'MFJ Social Security at 85% cap',
  inputs: 'married, SS $40,000, other income $100,000',
  independent: ssCap,
  engine: engine.taxableSocialSecurity(40000, 100000, 0, 'married'),
  notes: 'Pub. 915: provisional income $120,000 → taxable SS min(85% × $40,000, …) = $34,000.'
});

const ssTax = independent.federalTax({
  filingStatus: 'single', ages: [67], ordinaryIncome: 20000, socialSecurity: 24000
});
addCase({
  name: 'Single age 67 with taxable Social Security',
  inputs: 'single, age 67, ordinary $20,000, SS $24,000',
  independent: ssTax.federalTax,
  engine: engine.federalTax({
    year: 2026, filingStatus: 'single', ages: [67], ordinaryIncome: 20000, socialSecurity: 24000
  }).federalTax,
  notes: 'Pub. 915 worksheet plus 2026 senior deductions. Independent taxable SS = ' + ssTax.taxableSocialSecurity
});

const rmd = independent.rmdAmount(1180000, 73);
addCase({
  name: 'Age 73 RMD on $1,180,000 prior-year balance',
  inputs: 'Uniform Lifetime Table III age 73 factor 26.5',
  independent: rmd,
  engine: 1180000 / engine.RMD[73],
  notes: 'Pub. 590-B Table III: age 73 factor 26.5. $1,180,000 / 26.5.'
});

const rmdTax = independent.federalTax({
  filingStatus: 'single', ages: [73], ordinaryIncome: rmd
});
addCase({
  name: 'Tax on that age-73 RMD, single, no other income',
  inputs: 'single, age 73, ordinary income = RMD only',
  independent: rmdTax.federalTax,
  engine: engine.federalTax({
    year: 2026, filingStatus: 'single', ages: [73], ordinaryIncome: rmd
  }).federalTax,
  notes: 'Age-73 single deduction is $16,100 + $2,050 + $6,000 = $24,150. Taxable income ≈ $20,378.30, still in the 12% band, tax ≈ $2,197.40.'
});

// --- Cash-flow / funding semantics using the production engine only as the system under test ---
const rBase = {
  currentAge: 60, lifeExpectancy: 60, filingStatus: 'single', traditionalIRA: 200000, rothIRA: 0,
  taxableAccount: 100000, taxableCostBasis: 100000, otherOrdinaryIncome: 0, socialSecuritySelf: 0,
  conversionAmount: 100000, conversionYears: 1, targetAfterTaxSpending: 0, withdrawalMode: 'target_after_tax',
  returnRate: 0, taxableReturnRate: 0, inflationRate: 0, includeIrmaa: false, includeNiit: false,
  taxPaymentSource: 'taxable'
};
function rRow(overrides) {
  return engine.runRothAnalysis({ ...rBase, ...overrides }).withConversion.yearlyData[0];
}

const taxableFunded = rRow();
addCase({
  name: 'Cash-flow: $100k conversion, tax paid from taxable brokerage (basis = value)',
  inputs: 'taxPaymentSource=taxable, cost basis $100,000',
  independent: failing.federalTax,
  engine: taxableFunded.federalTax,
  notes: 'Outside funding: conversion stays $100,000; tax $13,170 is paid from brokerage. No gross-up.'
});

const withheld = rRow({ taxPaymentSource: 'traditional' });
addCase({
  name: 'Cash-flow: $100k conversion, withhold tax from IRA (current product semantics)',
  inputs: 'taxPaymentSource=traditional; UI label "Withhold From IRA (net conversion)"',
  independent: failing.federalTax,
  engine: withheld.federalTax,
  notes: 'Withholding is part of the $100,000 taxable conversion, so tax stays $13,170 and Roth receives $86,830. Old test expected $13,170/0.78 = $16,884.615 under a different extra-withdrawal gross-up assumption.'
});

const oldGrossUp = independent.traditionalGrossUp22(failing.federalTax);
addCase({
  name: 'Historical extra Traditional withdrawal gross-up at 22% (not current product)',
  inputs: 'convert $100,000 net; extra Traditional withdrawal taxed at 22%',
  independent: oldGrossUp,
  engine: withheld.federalTax,
  notes: 'Valid under the pre-30c8023 funding model. Current UI/MODELING.md specify withholding, so this is not the expected engine output.'
});

const gains = rRow({ taxableCostBasis: 0 });
const gainsIndependent = independent.brokerageGainGrossUp(failing.federalTax);
addCase({
  name: 'Cash-flow: $100k conversion, $0-basis brokerage pays the tax',
  inputs: 'taxPaymentSource=taxable, taxableCostBasis=0',
  independent: gainsIndependent,
  engine: gains.taxesPaid,
  notes: 'Ordinary taxable income $83,900 exceeds the $49,450 0% LTCG ceiling, so sale gains are taxed at 15%. Taxes paid = 13,170 / 0.85.'
});

let mismatches = 0;
console.log('Independent 2026 federal tax verification');
console.log('Sources: IRS Rev. Proc. 2025-32; Pub. 915; Pub. 590-B; IRC §151(d)(5)(C); IRS Tax Tip 2026-89');
console.log('');
for (const row of cases) {
  const match = Math.abs(row.independent - row.engine) <= 1e-4
    || row.name.startsWith('Historical extra');
  if (!match) mismatches++;
  console.log((match ? 'MATCH' : 'DIFF ') + ' | ' + row.name);
  console.log('  inputs: ' + row.inputs);
  console.log('  independent: ' + row.independent);
  console.log('  engine:      ' + row.engine);
  console.log('  notes: ' + row.notes);
}

assert.strictEqual(failing.federalTax, 13170);
assert.strictEqual(failing.ordinaryTaxableIncome, 83900);
close(singleTop12, 5800, 'single 12% ceiling tax');
close(mfjTop12, 11600, 'MFJ 12% ceiling tax');
close(oldGrossUp, 13170 / 0.78, 'historical gross-up');
close(gainsIndependent, 13170 / 0.85, 'gains gross-up');
close(withheld.federalTax, 13170, 'withholding tax');
close(withheld.conversionWithheld, 13170, 'withheld amount');
close(withheld.rothBalance, 86830, 'net Roth deposit');
close(withheld.traditionalBalance, 100000, 'traditional after $100k conversion');
close(gains.taxesPaid, 13170 / 0.85, 'engine capital-gains gross-up');
close(taxableFunded.taxableBalance, 86830, 'brokerage after paying $13,170');

if (mismatches) {
  console.error('\n' + mismatches + ' independent/engine comparison(s) differed.');
  process.exit(1);
}
console.log('\nAll independent verification cases matched the engine, except the historical gross-up row which is intentionally a different funding model.');
