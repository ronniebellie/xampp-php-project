'use strict';
/**
 * Independent 2026 federal income-tax calculator.
 *
 * This file does not import roth-conv/engine.js, js/lib/federal-tax-2026.js,
 * or any other production tax module. Figures are taken from:
 * - IRS Rev. Proc. 2025-32, https://www.irs.gov/pub/irs-drop/rp-25-32.pdf
 * - IRS IR-2025-102 / IRB 2025-45
 * - IRS Tax Tip 2026-89 (age 65 additional standard deduction)
 * - IRC §151(d)(5)(C) and IRS senior-deduction guidance ($6,000, 6% MAGI phaseout)
 * - IRS Publication 915 (2026 Social Security taxation worksheet)
 * - IRS Publication 590-B Table III (Uniform Lifetime), age 73 factor 26.5
 *
 * No credits, itemizing, AMT, or state tax.
 */

const ORDINARY_BRACKETS = {
  single: [
    [12400, 0.10], [50400, 0.12], [105700, 0.22], [201775, 0.24],
    [256225, 0.32], [640600, 0.35], [Infinity, 0.37]
  ],
  married: [
    [24800, 0.10], [100800, 0.12], [211400, 0.22], [403550, 0.24],
    [512450, 0.32], [768700, 0.35], [Infinity, 0.37]
  ]
};

const STANDARD_DEDUCTION = { single: 16100, married: 32200 };
const ADDITIONAL_65 = { single: 2050, married: 1650 };
const LTCG = {
  single: { zero: 49450, fifteen: 545500 },
  married: { zero: 98900, fifteen: 613700 }
};
const SS_BASE = { single: 25000, married: 32000 };
const SS_UPPER = { single: 34000, married: 44000 };
const UNIFORM_LIFETIME_73 = 26.5;

function statusKey(status) {
  return status === 'married' ? 'married' : 'single';
}

function progressiveTax(taxableIncome, filingStatus) {
  const income = Math.max(0, taxableIncome);
  let tax = 0;
  let floor = 0;
  for (const [ceiling, rate] of ORDINARY_BRACKETS[statusKey(filingStatus)]) {
    const slice = Math.max(0, Math.min(income, ceiling) - floor);
    tax += slice * rate;
    if (income <= ceiling) break;
    floor = ceiling;
  }
  return tax;
}

function taxableSocialSecurity(benefits, otherIncome, taxExemptInterest, filingStatus) {
  const ss = Math.max(0, benefits);
  if (!ss) return 0;
  const status = statusKey(filingStatus);
  const provisional = Math.max(0, otherIncome) + Math.max(0, taxExemptInterest) + ss * 0.5;
  if (provisional <= SS_BASE[status]) return 0;
  if (provisional <= SS_UPPER[status]) {
    return Math.min(ss * 0.5, (provisional - SS_BASE[status]) * 0.5);
  }
  const baseTaxable = Math.min(ss * 0.5, status === 'married' ? 6000 : 4500);
  return Math.min(ss * 0.85, baseTaxable + (provisional - SS_UPPER[status]) * 0.85);
}

function deductionFor(filingStatus, ages, magi) {
  const status = statusKey(filingStatus);
  const seniors = (ages || []).filter((age) => age >= 65).length;
  const base = STANDARD_DEDUCTION[status];
  const regularSenior = seniors * ADDITIONAL_65[status];
  let enhancedSenior = 0;
  if (seniors) {
    const threshold = status === 'married' ? 150000 : 75000;
    const reduction = Math.max(0, magi - threshold) * 0.06;
    enhancedSenior = seniors * Math.max(0, 6000 - reduction);
  }
  return { base, regularSenior, enhancedSenior, total: base + regularSenior + enhancedSenior, seniors };
}

function capitalGainsTax(ordinaryTaxable, taxableGains, filingStatus) {
  const bands = LTCG[statusKey(filingStatus)];
  const zeroGain = Math.min(taxableGains, Math.max(0, bands.zero - ordinaryTaxable));
  const fifteenGain = Math.min(taxableGains - zeroGain, Math.max(0, bands.fifteen - ordinaryTaxable - zeroGain));
  const twentyGain = Math.max(0, taxableGains - zeroGain - fifteenGain);
  return fifteenGain * 0.15 + twentyGain * 0.20;
}

function federalTax(input) {
  const status = statusKey(input.filingStatus);
  const ordinary = Math.max(0, input.ordinaryIncome || 0);
  const ltcg = Math.max(0, input.longTermCapitalGains || 0);
  const ssBenefits = Math.max(0, input.socialSecurity || 0);
  const taxExempt = Math.max(0, input.taxExemptInterest || 0);
  const taxableSS = taxableSocialSecurity(ssBenefits, ordinary + ltcg, taxExempt, status);
  const agi = ordinary + taxableSS + ltcg;
  const magi = agi + taxExempt;
  const deduction = deductionFor(status, input.ages || [], magi);
  const ordinaryTaxable = Math.max(0, ordinary + taxableSS - deduction.total);
  const taxableGains = Math.max(0, Math.min(ltcg, agi - deduction.total - ordinaryTaxable));
  const ordinaryTax = progressiveTax(ordinaryTaxable, status);
  const gainsTax = capitalGainsTax(ordinaryTaxable, taxableGains, status);
  return {
    federalTax: ordinaryTax + gainsTax,
    ordinaryTax,
    capitalGainsTax: gainsTax,
    taxableSocialSecurity: taxableSS,
    ordinaryTaxableIncome: ordinaryTaxable,
    taxableIncome: ordinaryTaxable + taxableGains,
    magi,
    deduction
  };
}

function rmdAmount(priorYearEndBalance, age) {
  if (age !== 73) throw new RangeError('This independent fixture currently tabulates only the age-73 Uniform Lifetime factor.');
  return Math.max(0, priorYearEndBalance) / UNIFORM_LIFETIME_73;
}

/**
 * Closed-form tax when a $0-basis brokerage sale funds the tax and every
 * realized dollar of gain is taxed at 15%. Ordinary conversion tax T0 is
 * independent of the sale; sale G must equal T0 + 0.15*G, so G = T0/0.85.
 */
function brokerageGainGrossUp(ordinaryTax) {
  return ordinaryTax / 0.85;
}

/**
 * Older funding assumption: convert a net amount, then withdraw extra
 * Traditional dollars to pay the tax, and those extra dollars are themselves
 * taxed at the 22% marginal rate. W = T0 / (1-0.22).
 */
function traditionalGrossUp22(ordinaryTax) {
  return ordinaryTax / 0.78;
}

module.exports = {
  ORDINARY_BRACKETS,
  STANDARD_DEDUCTION,
  ADDITIONAL_65,
  LTCG,
  UNIFORM_LIFETIME_73,
  progressiveTax,
  taxableSocialSecurity,
  deductionFor,
  federalTax,
  rmdAmount,
  brokerageGainGrossUp,
  traditionalGrossUp22
};
